<?php
/**
 * RARL Admin — everything assets/inbox.js asks for: folders, lists, one message,
 * moving, sending, drafts, attachments. Answers JSON (or a file). Mail is read
 * live from the mailbox's own server; nothing of it is stored here.
 */
if (!empty($_POST['quiet'])) define('ADMIN_PASSIVE', true);   // the once-a-minute check for new mail
require_once __DIR__ . '/auth.php';
$out = function (array $a, int $code = 200): never { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($a, JSON_INVALID_UTF8_SUBSTITUTE); exit; };
$get = $_SERVER['REQUEST_METHOD'] === 'GET';
if (!$get && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) $out(['error' => 'These attachments are too large for this server (' . ini_get('post_max_size') . ' in total).'], 413);
if (!$get && !adminCsrfOk()) $out(['error' => 'Your sign-in expired. Reload the page.'], 403);
session_write_close();
@set_time_limit(90);
$in = $get ? $_GET : $_POST;
$s = fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
$do = $s('do'); $folder = $s('folder') !== '' ? $s('folder') : 'INBOX'; $uid = (int)$s('uid'); $v = (int)$s('v');

/** Members behind these addresses: email => card. */
function inboxMembers(array $emails): array {
    $emails = array_slice(array_values(array_unique(array_map('strtolower', array_filter($emails)))), 0, 200);
    if (!$emails) return [];
    $q = implode(',', array_fill(0, count($emails), '?'));
    $st = db()->prepare("SELECT id, email, full_name, lab_name, type, status, member_code, institution FROM members WHERE email IN ($q)");
    $st->execute($emails); $o = [];
    foreach ($st->fetchAll() as $m) $o[strtolower($m['email'])] = ['id' => (int)$m['id'], 'name' => html_entity_decode((string)($m['type'] === 'lab' ? $m['lab_name'] : $m['full_name']), ENT_QUOTES), 'status' => $m['status'], 'code' => $m['member_code'], 'institution' => html_entity_decode((string)$m['institution'], ENT_QUOTES)];
    return $o;
}
/** Opens a message and takes it apart. */
function inboxMessage(ImapClient $c, string $folder, int $uid, int $v): array {
    $c->select($folder, $v);
    $m = $c->message($uid);
    if (!$m || !isset($m['raw'])) throw new RuntimeException('This message is no longer in this folder.');
    return ['flags' => $m['flags'], 'date' => $m['date']] + mailParse($m['raw']);
}
$first = fn(array $h, string $k): string => $h[$k][0] ?? '';
$when = fn(string $a, string $b): string => date('c', strtotime(preg_replace('/\s*\([^)]*\)\s*$/', '', $a)) ?: (strtotime($b) ?: time()));

try {
    if ($do === 'people') {   // suggestions while typing a recipient
        $q = '%' . addcslashes(mb_substr($s('q'), 0, 60), '%_\\') . '%';
        $st = db()->prepare('SELECT email, full_name, lab_name, type FROM members WHERE ' . REAL_MEMBER_SQL . ' AND (email LIKE ? OR full_name LIKE ? OR lab_name LIKE ?) ORDER BY full_name LIMIT 8');
        $st->execute([$q, $q, $q]);
        $out(['people' => array_map(fn($m) => ['name' => html_entity_decode((string)($m['type'] === 'lab' ? $m['lab_name'] : $m['full_name']), ENT_QUOTES), 'email' => $m['email']], $st->fetchAll())]);
    }
    $box = mailbox((int)$s('box'));
    if (!$box) $out(['error' => 'This mailbox is no longer connected.'], 404);

    // ── Send, or keep as a draft ──
    if ($do === 'send' || $do === 'draft') {
        $m = ['subject' => mb_substr($s('subject'), 0, 500), 'to' => mailAddresses($s('to')), 'cc' => mailAddresses($s('cc')), 'bcc' => mailAddresses($s('bcc'))];
        if ($do === 'send') foreach (['to', 'cc', 'bcc'] as $k) foreach (preg_split('/[,;\n]+/', preg_replace('/"[^"]*"/', '', $s($k))) as $x)
            if (($x = trim(preg_replace('/^.*<|>.*$/s', '', trim($x)))) !== '' && !filter_var($x, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("“{$x}” is not an email address.");
        // Whatever ended up in the editor (quoted mail included) is cleaned again before it leaves.
        $m['html'] = mailCleanHtml($s('html'), [], $n, false);
        $size = strlen($m['html']); $files = [];
        foreach ((array)($_FILES['files']['error'] ?? []) as $i => $err) {
            if ($err !== UPLOAD_ERR_OK) throw new RuntimeException($err === UPLOAD_ERR_INI_SIZE ? 'An attachment is larger than this server allows (' . ini_get('upload_max_filesize') . ').' : 'An attachment did not arrive. Try again.');
            $files[] = ['name' => mb_substr(basename(str_replace('\\', '/', $_FILES['files']['name'][$i])), 0, 200), 'mime' => (string)$_FILES['files']['type'][$i], 'data' => (string)file_get_contents($_FILES['files']['tmp_name'][$i])];
        }
        // The message this answers, forwards or continues.
        $src = json_decode($s('src'), true); $srcBox = is_array($src) ? mailbox((int)($src['box'] ?? 0)) : null; $c = null;
        if ($srcBox && !empty($src['uid'])) {
            $c = mailboxImap($srcBox); $o = inboxMessage($c, (string)$src['folder'], (int)$src['uid'], (int)$src['v']);
            foreach ((array)($src['keep'] ?? []) as $i) if (isset($o['files'][(int)$i])) array_unshift($files, $o['files'][(int)$i]);
            if ($src['mode'] === 'reply') { $m['in_reply_to'] = $first($o['headers'], 'message-id'); $m['references'] = $first($o['headers'], 'references'); }
            if ($src['mode'] === 'draft') { $m['in_reply_to'] = $first($o['headers'], 'in-reply-to'); $m['references'] = $first($o['headers'], 'references'); }
        }
        foreach ($files as $f) $size += strlen($f['data']);
        if ($size > MAILBOX_MAX_FILES) throw new RuntimeException('Attachments can be 20 MB in total. Share larger files as a link.');
        $m['files'] = $files;
        $dropDraft = function () use (&$c, $src) { if ($c && $src['mode'] === 'draft') $c->remove([(int)$src['uid']]); };

        if ($do === 'draft') {
            if ($m['bcc']) $m['headers'] = ['Bcc: ' . implode(', ', array_map('mailEncodeAddress', $m['bcc']))];
            $raw = mailBuild(['from' => ['name' => $box['name'], 'email' => $box['email']]] + $m);
            $d = mailboxImap($box); $to = mailboxRoleFolder($d, 'drafts');
            $d->append($to, $raw, '\Draft \Seen');
            $dropDraft();
            $out(['ok' => true]);
        }
        $r = mailboxSend($box, $m);
        // Sent. Tidying up must not turn that into an error, or it would be sent twice.
        try { $dropDraft(); if ($c && $src['mode'] === 'reply') $c->flag([(int)$src['uid']], '\Answered', true); } catch (RuntimeException $e) { error_log('Inbox after sending: ' . $e->getMessage()); }
        $out(['ok' => true, 'saved' => $r['saved']]);
    }

    $c = mailboxImap($box);

    if ($do === 'folders') {
        $list = mailboxFolders($c);
        foreach ($list as $i => $f) {
            $st = $i < 40 && in_array($f['role'], ['inbox', 'spam', 'drafts', ''], true) ? $c->status($f['id']) : ['unread' => 0, 'total' => 0];
            $list[$i] = ['id' => $f['id'], 'label' => $f['label'], 'role' => $f['role'], 'count' => $f['role'] === 'drafts' ? $st['total'] : $st['unread']];
        }
        $out(['folders' => $list]);
    }

    if ($do === 'list') {
        $c->select($folder);
        $all = $c->search(mb_substr(trim($s('q')), 0, 200), ['unread' => 'UNSEEN', 'starred' => 'FLAGGED'][$s('filter')] ?? '');
        $per = 40; $page = max(0, (int)$s('page')); $ids = array_slice($all, $page * $per, $per);
        $rows = $c->headers($ids); $items = [];
        foreach ($ids as $id) if ($r = $rows[$id] ?? null) {
            $h = mailHeaders($r['headers'] ?? '');
            $items[] = ['uid' => $id, 'from' => mailAddresses($first($h, 'from'))[0] ?? ['name' => '', 'email' => ''], 'to' => array_slice(mailAddresses($first($h, 'to')), 0, 3), 'subject' => mailHeaderText($first($h, 'subject')),
                        'date' => $when($r['date'], $first($h, 'date')), 'seen' => in_array('\seen', $r['flags'], true), 'starred' => in_array('\flagged', $r['flags'], true), 'answered' => in_array('\answered', $r['flags'], true),
                        'files' => (bool)preg_match('~^multipart/mixed~i', $first($h, 'content-type'))];
        }
        $mem = inboxMembers(array_map(fn($i) => $i['from']['email'], $items));
        foreach ($items as &$i) $i['member'] = isset($mem[strtolower($i['from']['email'])]);
        unset($i);
        $out(['v' => $c->uidValidity, 'total' => count($all), 'more' => count($all) > ($page + 1) * $per, 'items' => $items]);
    }

    if ($do === 'read') {
        $m = inboxMessage($c, $folder, $uid, $v); $h = $m['headers'];
        if (!in_array('\seen', $m['flags'], true)) try { $c->flag([$uid], '\Seen', true); } catch (RuntimeException) {}   // read-only folders
        $remote = 0;
        $html = $m['html'] !== '' ? mailCleanHtml($m['html'], $m['files'], $remote) : mailTextToHtml($m['text']);
        $from = mailAddresses($first($h, 'from'))[0] ?? ['name' => '', 'email' => ''];
        $reply = mailAddresses($first($h, 'reply-to'));
        $files = [];
        foreach ($m['files'] as $i => $f) $files[] = ['i' => $i, 'name' => $f['name'], 'size' => strlen($f['data']), 'mime' => $f['mime'], 'inline' => $f['inline'] && stripos($m['html'], 'cid:' . $f['cid']) !== false];
        $out(['uid' => $uid, 'v' => $c->uidValidity, 'from' => $from, 'reply' => $reply ?: [$from], 'to' => mailAddresses(implode(', ', $h['to'] ?? [])), 'cc' => mailAddresses(implode(', ', $h['cc'] ?? [])), 'bcc' => mailAddresses($first($h, 'bcc')),
              'subject' => mailHeaderText($first($h, 'subject')), 'date' => $when($first($h, 'date'), $m['date']), 'starred' => in_array('\flagged', $m['flags'], true), 'html' => $html, 'remote' => $remote,
              'quote' => $m['html'] !== '' ? mailCleanHtml($m['html'], $m['files'], $n, false) : mailTextToHtml($m['text']), 'files' => $files, 'member' => inboxMembers([$from['email']])[strtolower($from['email'])] ?? null]);
    }

    if ($do === 'file' && $get) {
        $f = inboxMessage($c, $folder, $uid, $v)['files'][(int)$s('i')] ?? null;
        if (!$f) { http_response_code(404); exit('This attachment is no longer there.'); }
        // Always a download, never opened on this site's address.
        header('Content-Type: application/octet-stream'); header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; sandbox"); header('Cache-Control: private, no-store');
        header('Content-Length: ' . strlen($f['data']));
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|["\\\\%]/', '_', $f['name']) . "\"; filename*=UTF-8''" . rawurlencode($f['name']));
        echo $f['data']; exit;
    }

    if ($do === 'act' && !$get) {
        $uids = array_slice(array_values(array_filter(array_map('intval', explode(',', $s('uids'))))), 0, 500); $act = $s('act');
        if (!$uids) $out(['ok' => true]);
        $c->select($folder, $v);
        $flag = ['read' => ['\Seen', true], 'unread' => ['\Seen', false], 'star' => ['\Flagged', true], 'unstar' => ['\Flagged', false]][$act] ?? null;
        if ($flag) { $c->flag($uids, ...$flag); $out(['ok' => true]); }
        if ($act === 'erase') {   // only from Trash, Spam and Drafts, where the page asks first
            $role = ''; foreach (mailboxFolders($c) as $f) if ($f['id'] === $folder) $role = $f['role'];
            if (!in_array($role, ['trash', 'spam', 'drafts'], true)) $out(['error' => 'Move these messages to Trash first.'], 422);
            $c->remove($uids); $out(['ok' => true]);
        }
        $to = in_array($act, ['trash', 'archive', 'spam'], true) ? mailboxRoleFolder($c, $act) : ($act === 'inbox' ? 'INBOX' : ($act === 'move' ? $s('to') : ''));
        if ($to === '') $out(['error' => 'Unknown action.'], 400);
        if ($to === $folder) $out(['ok' => true]);
        $r = $c->move($uids, $to);
        $out(['ok' => true, 'undo' => $r ? ['folder' => $to, 'v' => $r['v'], 'uids' => $r['uids'], 'back' => $folder] : null]);
    }
    $out(['error' => 'Unknown request.'], 400);
} catch (RuntimeException $e) { $get ? (http_response_code(422) && print(ex($e->getMessage()))) : $out(['error' => $e->getMessage()], 422); }
