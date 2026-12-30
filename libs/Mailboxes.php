<?php
/**
 * RARL — the mailboxes connected in Admin → Inbox (info@, community@, …).
 * Mail stays on its own server; the site keeps only the connection details, with the
 * password encrypted (libs/Secrets.php), and reads and sends on the admin's behalf.
 */
const MAILBOX_MAX_FILES = 20 * 1048576;   // attachments of one message, as most mail servers allow

function mailboxesReady(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW TABLES LIKE 'mailboxes'")->fetchColumn() && db()->query("SHOW COLUMNS FROM email_queue LIKE 'mailbox_id'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function mailboxes(): array { return mailboxesReady() ? db()->query('SELECT * FROM mailboxes ORDER BY id')->fetchAll() : []; }
function mailbox(int $id): ?array {
    if (!mailboxesReady()) return null;
    $s = db()->prepare('SELECT * FROM mailboxes WHERE id = ?'); $s->execute([$id]);
    return $s->fetch() ?: null;
}
function mailboxPassword(array $b): string {
    $p = secretOpen($b['password_enc'], 'mailbox');
    if ($p === null) throw new RuntimeException("The saved password for {$b['email']} can't be read any more. Enter it again in the mailbox settings.");
    return $p;
}
function mailboxImap(array $b): ImapClient {
    $c = new ImapClient($b['imap_host'], (int)$b['imap_port'], $b['imap_secure']);
    $c->login($b['username'], mailboxPassword($b));
    return $c;
}
function mailboxSmtp(array $b): SmtpMailer {
    require_once __DIR__ . '/SmtpMailer.php';
    return new SmtpMailer($b['smtp_host'], (int)$b['smtp_port'], $b['username'], mailboxPassword($b), $b['smtp_secure'], 20);
}

// ── Connecting ─────────────────────────────────────────────

/** Server settings worth trying for an address when the admin gave none. */
function mailboxServers(string $domain): array {
    $known = [
        'gmail.com'   => ['imap.gmail.com', 'smtp.gmail.com', 465, 'ssl'], 'googlemail.com' => ['imap.gmail.com', 'smtp.gmail.com', 465, 'ssl'],
        'yahoo.com'   => ['imap.mail.yahoo.com', 'smtp.mail.yahoo.com', 465, 'ssl'], 'icloud.com' => ['imap.mail.me.com', 'smtp.mail.me.com', 587, 'tls'],
    ][$domain] ?? null;
    if ($known) return [$known];
    $host = "mail.{$domain}"; $out = [[$host, $host, 465, 'ssl']];
    // Shared hosting answers for mail.example.com with a certificate in its own name
    // (server12.host.com). Use that name, so the certificate can still be checked.
    $ip = gethostbyname($host);
    if ($ip !== $host && ($real = (string)gethostbyaddr($ip)) !== $ip && str_contains($real, '.') && gethostbyname($real) === $ip) $out[] = [$real, $real, 465, 'ssl'];
    return $out;
}
/**
 * Checks reading and sending with these details and returns the row to store.
 * $d: email, name, password, and optionally username, imap_host, imap_port, smtp_host, smtp_port.
 */
function mailboxCheck(array $d): array {
    require_once __DIR__ . '/SmtpMailer.php';
    $email = strtolower(trim($d['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter the mailbox\'s full email address.');
    if (($d['password'] ?? '') === '') throw new RuntimeException('Enter the mailbox password.');
    $user = trim($d['username'] ?? '') ?: $email;
    $host = function (string $h): string { $h = strtolower(trim($h)); if ($h !== '' && !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $h)) throw new RuntimeException('The server name should look like mail.example.com.'); return $h; };
    // Unencrypted connections only to this same machine (used by the tests).
    $sec = fn(string $h, int $port, int $ssl, int $tls) => $port === $ssl ? 'ssl' : ($port === $tls || !in_array($h, ['127.0.0.1', 'localhost'], true) ? 'tls' : 'none');
    if (($ih = $host($d['imap_host'] ?? '')) !== '') { $sh = $host($d['smtp_host'] ?? '') ?: $ih; $sp = (int)($d['smtp_port'] ?? 0) ?: 465; $try = [[$ih, $sh, $sp, $sec($sh, $sp, 465, 587)]]; }
    else $try = mailboxServers(substr(strrchr($email, '@'), 1));
    $ip = (int)($d['imap_port'] ?? 0) ?: 993; $last = null;
    foreach ($try as [$ih, $sh, $sp, $ss]) {
        $row = ['email' => $email, 'name' => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $d['name'] ?? '')), 0, 120), 'username' => $user, 'imap_host' => $ih, 'imap_port' => $ip, 'imap_secure' => $sec($ih, $ip, 993, 143),
                'smtp_host' => $sh, 'smtp_port' => $sp, 'smtp_secure' => $ss, 'password_enc' => secretSeal($d['password'], 'mailbox')];
        try { mailboxImap($row)->close(); } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'refused the sign-in')) throw $e;   // right server, wrong password
            $last = $e; continue;
        }
        try { mailboxSmtp($row)->check(); } catch (RuntimeException $e) { throw new RuntimeException('Reading mail works, but sending doesn\'t: ' . $e->getMessage()); }
        return $row;
    }
    throw new RuntimeException(($last ? $last->getMessage() . ' ' : '') . 'Open “Server settings” and enter the server names shown in cPanel under Email Accounts, Connect Devices.');
}

// ── Folders ────────────────────────────────────────────────

/** Folders with a role: inbox, drafts, sent, archive, spam, trash, or '' for the rest. In display order. */
function mailboxFolders(ImapClient $c): array {
    $byFlag = ['\sent' => 'sent', '\drafts' => 'drafts', '\trash' => 'trash', '\junk' => 'spam', '\archive' => 'archive', '\all' => 'archive'];
    $byName = ['sent' => 'sent', 'sent items' => 'sent', 'sent messages' => 'sent', 'sent mail' => 'sent', 'drafts' => 'drafts', 'draft' => 'drafts', 'trash' => 'trash', 'bin' => 'trash',
               'deleted items' => 'trash', 'deleted messages' => 'trash', 'spam' => 'spam', 'junk' => 'spam', 'junk e-mail' => 'spam', 'junk email' => 'spam', 'archive' => 'archive', 'archives' => 'archive'];
    $list = $c->folders(); $taken = [];
    foreach ($list as &$f) {
        $f['role'] = strtoupper($f['id']) === 'INBOX' ? 'inbox' : '';
        foreach ($f['flags'] as $x) if ($f['role'] === '' && isset($byFlag[$x]) && !isset($taken[$byFlag[$x]])) $f['role'] = $byFlag[$x];
        if ($f['role'] !== '') $taken[$f['role']] = true;
    }
    unset($f);
    foreach ($list as &$f) {
        $path = $f['delim'] !== '' ? explode($f['delim'], $f['name']) : [$f['name']];
        if (count($path) > 1 && strtoupper($path[0]) === 'INBOX') array_shift($path);
        $r = $byName[mb_strtolower(implode('/', $path))] ?? '';
        if ($f['role'] === '' && $r !== '' && !isset($taken[$r])) { $f['role'] = $r; $taken[$r] = true; }
        $f['label'] = ['inbox' => 'Inbox', 'drafts' => 'Drafts', 'sent' => 'Sent', 'archive' => 'Archive', 'spam' => 'Spam', 'trash' => 'Trash'][$f['role']] ?? implode(' / ', $path);
    }
    unset($f);
    $order = array_flip(['inbox', 'drafts', 'sent', 'archive', 'spam', 'trash', '']);
    usort($list, fn($a, $b) => [$order[$a['role']], mb_strtolower($a['label'])] <=> [$order[$b['role']], mb_strtolower($b['label'])]);
    return $list;
}
/** The server name of the folder with this role, made if the mailbox has none yet. */
function mailboxRoleFolder(ImapClient $c, string $role): string {
    $list = mailboxFolders($c);
    foreach ($list as $f) if ($f['role'] === $role) return $f['id'];
    $prefix = '';   // some servers keep every folder under INBOX
    foreach ($list as $f) if ($f['role'] !== 'inbox' && $f['delim'] !== '' && stripos($f['id'], 'INBOX' . $f['delim']) === 0) { $prefix = 'INBOX' . $f['delim']; break; }
    $id = $prefix . ucfirst($role);
    try { $c->create($id); } catch (ImapRefused $e) { if ($prefix !== '') throw $e; $id = 'INBOX.' . ucfirst($role); $c->create($id); }
    return $id;
}

// ── Sending ────────────────────────────────────────────────

/** Sends a message from a mailbox and keeps a copy in its Sent folder. $m as for mailBuild(), plus 'bcc'. */
function mailboxSend(array $b, array $m): array {
    $rcpt = [];
    foreach ([...$m['to'], ...($m['cc'] ?? []), ...($m['bcc'] ?? [])] as $a) $rcpt[strtolower($a['email'])] = $a['email'];
    if (!$rcpt) throw new RuntimeException('Add at least one recipient.');
    if (count($rcpt) > 50) throw new RuntimeException('That is more than 50 people. Use Send email instead, which sends in batches.');
    $hour = emailHourStatus();
    if ($hour['limit'] && $hour['used'] + count($rcpt) > $hour['limit']) throw new RuntimeException('Your host\'s hourly email limit is reached. Try again ' . ($hour['resume_at'] ? 'after ' . date('H:i', $hour['resume_at']) : 'later') . '.');
    $raw = mailBuild(['from' => ['name' => $b['name'], 'email' => $b['email']]] + $m);
    mailboxSmtp($b)->sendRaw($b['email'], array_values($rcpt), $raw);
    foreach ($rcpt as $_) emailLogSend();
    // The message has left; a problem with the copy must not look like a failed send.
    $saved = true;
    if (!str_contains($b['smtp_host'], 'gmail.com')) {   // Gmail files its own copy
        try { $c = mailboxImap($b); $c->append(mailboxRoleFolder($c, 'sent'), $raw); }
        catch (RuntimeException $e) { $saved = false; error_log("Sent copy for {$b['email']}: " . $e->getMessage()); }
    }
    return ['saved' => $saved];
}

/** The "From" menu of the bulk email pages. Nothing to choose from: nothing shown. */
function mailboxFromSelect(int $selected = 0): string {
    if (!$list = mailboxes()) return '';
    $o = '<option value="0">' . ex(MAIL_FROM_NAME . ' <' . MAIL_FROM_EMAIL . '>') . ' (site address)</option>';
    foreach ($list as $b) $o .= '<option value="' . (int)$b['id'] . '"' . ((int)$b['id'] === $selected ? ' selected' : '') . '>' . ex(($b['name'] !== '' ? $b['name'] . ' ' : '') . "<{$b['email']}>") . '</option>';
    return '<div><label class="rarl-label" for="mailbox_id">From</label><select id="mailbox_id" name="mailbox_id" class="rarl-input">' . $o . '</select></div>';
}
