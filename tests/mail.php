<?php
/**
 * CI: the admin inbox's mail code. Runs after tests/ci-db.php.
 * Reading, cleaning and writing messages is always checked. With MAIL_TEST_IMAP
 * (host:port, account info@rarl.test / pw1) a real IMAP server is used as well.
 */
require __DIR__ . '/../functions.php';
$bad = 0;
$ok = function (string $what, bool $pass, mixed $got = null) use (&$bad): void { echo ($pass ? '  ok   ' : '  FAIL ') . $what . ($pass || $got === null ? '' : ' → ' . json_encode($got, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)) . "\n"; if (!$pass) $bad++; };
$error = function (callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };

echo "Passwords\n";
$s = secretSeal('pässword', 'mailbox');
$ok('sealed password opens again, only for its own purpose', secretOpen($s, 'mailbox') === 'pässword' && secretOpen($s, 'blog-password') === null && !str_contains($s, 'ssword'));
$ok('a changed one does not open', secretOpen(substr($s, 0, -4) . 'AAAA', 'mailbox') === null);

echo "Reading\n";
$ok('split characters in a subject', mailHeaderText('=?UTF-8?B?4KaG4Kau4Ka+4Kaw?= =?UTF-8?Q?_caf=C3?= =?UTF-8?Q?=A9?=') === 'আমার café', mailHeaderText('=?UTF-8?B?4KaG4Kau4Ka+4Kaw?= =?UTF-8?Q?_caf=C3?= =?UTF-8?Q?=A9?='));
$ok('older charsets', mailHeaderText('=?iso-8859-1?Q?Jos=E9?=') === 'José' && mailUtf8("\x93hi\x94", 'windows-1252') === '“hi”');
$a = mailAddresses('"Doe, Jane" <jane@uni.test>, plain@x.org; =?UTF-8?B?w4RuZHk=?= <andy@x.org>, old@x.org (Old Style)');
$ok('address lists', array_column($a, 'email') === ['jane@uni.test', 'plain@x.org', 'andy@x.org', 'old@x.org'] && array_column($a, 'name') === ['Doe, Jane', '', 'Ändy', 'Old Style'], $a);
$ok('long file names', mailParams("attachment; filename*0*=UTF-8''r%C3%A9s; filename*1*=um%C3%A9.pdf")[1]['filename'] === 'résumé.pdf');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$raw = implode("\r\n", ['From: Jane Doe <jane@uni.test>', 'To: info@rarl.test', 'Subject: Workshop', 'Date: Tue, 01 Dec 2026 10:00:00 +0600 (BST)', 'Message-ID: <a1@uni.test>', 'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="M"', '', 'preamble',
    '--M', 'Content-Type: multipart/related; boundary=R', '', '--R', 'Content-Type: multipart/alternative; boundary="A"', '', '--A', 'Content-Type: text/plain; charset=utf-8', '', 'Plain words', '--A', 'Content-Type: text/html; charset=utf-8', 'Content-Transfer-Encoding: quoted-printable', '',
    '<p style=3D"color:red" onclick=3D"x()">Hello <b>there</b></p><img src=3D"cid:pic@1"><img src=3D"https://track=', 'er.test/p.gif"><script>alert(1)</script><a href=3D"javascript:alert(1)">bad</a><a href=3D"https://ok.test">good</a>', '--A--', '--R', 'Content-Type: image/png', 'Content-ID: <pic@1>', 'Content-Transfer-Encoding: base64', '', base64_encode($png), '--R--',
    '--M', 'Content-Type: application/pdf; name="=?UTF-8?B?csOpc3Vtw6kucGRm?="', 'Content-Disposition: attachment', 'Content-Transfer-Encoding: base64', '', base64_encode('%PDF-1.4 test'), '--M--', '']);
$m = mailParse($raw);
$ok('text and HTML found', $m['text'] === 'Plain words' && str_contains($m['html'], 'Hello <b>there</b>'), [$m['text'], $m['html']]);
$ok('attachments found', count($m['files']) === 2 && $m['files'][1]['name'] === 'résumé.pdf' && $m['files'][1]['data'] === '%PDF-1.4 test' && $m['files'][0]['inline'] && !$m['files'][1]['inline'] && $m['files'][0]['data'] === $png, array_map(fn($f) => ['data' => ''] + $f, $m['files']));
$ok('a broken message is survived', is_array(mailParse("Content-Type: multipart/mixed; boundary=x\r\n\r\n--x\r\n")) && is_array(mailParse('')) && mailParse("\r\njust text")['text'] === 'just text');

echo "Cleaning\n";
$h = mailCleanHtml($m['html'], $m['files'], $n);
$ok('scripts, handlers and script links removed; formatting, pictures and links kept', !preg_match('/script|onclick|alert/i', $h) && str_contains($h, 'color:red') && str_contains($h, 'data:image/png;base64,') && str_contains($h, 'href="https://ok.test"') && str_contains($h, 'noopener'), $h);
$ok('outside pictures are counted', $n === 1, $n);
foreach (['<img src=x onerror=alert(1)>', '<svg/onload=alert(1)>', '<iframe src="https://e.test"></iframe>', '<form action="https://e.test"><input name=p></form>', '<a href="&#106;avascript:alert(1)">x</a>', "<a href=\"java\tscript:alert(1)\">x</a>", '<meta http-equiv="refresh" content="0;url=https://e.test">', '<base href="https://e.test">', '<math><mtext><style><img src=x onerror=alert(1)></style></math>',
          '<style>@import "https://e.test/x.css";</style>', '<div style="background:url(javascript:alert(1))">x</div>', '<img src="data:text/html,<script>alert(1)</script>">', '<noscript><p title="</noscript><img src=x onerror=alert(1)>">', '<!--><img src=x onerror=alert(1)>-->', '<object data="https://e.test"></object><embed src="https://e.test">', '<link rel=stylesheet href="https://e.test">', '<style></style><style>a{}</sty<b>le><img src=x onerror=alert(1)></style>'] as $x) {
    $c = mailCleanHtml($x); $d = new DOMDocument(); @$d->loadHTML('<body>' . $c . '</body>'); $hit = '';
    foreach ($d->getElementsByTagName('*') as $e) { if (preg_match('/^(script|iframe|form|input|meta|base|object|embed|link|svg|math)$/', $e->nodeName)) $hit = $e->nodeName; foreach ($e->attributes as $t) if (preg_match('/^on/i', $t->nodeName) || preg_match('/^\s*(java\s*script|data:text)/i', $t->nodeValue) || str_contains($t->nodeValue, 'javascript:')) $hit = $t->nodeName; }
    $ok('harmless: ' . strtok($x, "\n"), $hit === '' && !str_contains($c, '@import'), $c);
}
$big = 'data:image/png;base64,' . base64_encode(random_bytes(6 * 1048576));
$ok('a large pasted picture survives', strlen(mailCleanHtml('<p>x</p><img src="' . $big . '">')) > strlen($big));
$ok('text messages: escaped, with links', mailTextToHtml("<b>&\nsee https://a.test/x?y=1.") === '<div>&lt;b&gt;&amp;<br>' . "\n" . 'see <a href="https://a.test/x?y=1">https://a.test/x?y=1</a>.</div>', mailTextToHtml("<b>&\nsee https://a.test/x?y=1."));

echo "Writing\n";
$msg = ['from' => ['name' => "RARL\r\nBcc: evil@x.org", 'email' => 'info@rarl.test'], 'to' => [['name' => 'Jané', 'email' => 'jane@uni.test'], ['name' => 'A "B", C', 'email' => 'c@x.org']], 'subject' => "আমার প্রশ্ন about the workshop registration form\r\nX-Evil: 1", 'html' => '<p>Hi &amp; bye</p><img src="data:image/png;base64,' . base64_encode($png) . '">',
        'files' => [['name' => 'résumé "1".pdf', 'mime' => 'application/pdf', 'data' => 'PDF!']], 'in_reply_to' => '<a1@uni.test>', 'references' => '<a0@uni.test>'];
$raw2 = mailBuild($msg); $b = mailParse($raw2); $hd = $b['headers'];
$ok('no added headers', !isset($hd['bcc']) && !isset($hd['x-evil']), array_keys($hd));
$ok('subject and people survive the trip', mailHeaderText($hd['subject'][0]) === 'আমার প্রশ্ন about the workshop registration form X-Evil: 1' && array_column(mailAddresses($hd['to'][0]), 'name') === ['Jané', 'A "B", C'], [mailHeaderText($hd['subject'][0]), mailAddresses($hd['to'][0])]);
$ok('text, HTML, embedded picture and file', $b['text'] === 'Hi & bye' && preg_match('/src="cid:/', $b['html']) && $b['files'][0]['data'] === $png && $b['files'][0]['inline'] && $b['files'][1]['data'] === 'PDF!' && $b['files'][1]['name'] === 'résumé _1_.pdf', [$b['text'], array_column($b['files'], 'name')]);
$ok('threads', $hd['in-reply-to'][0] === '<a1@uni.test>' && $hd['references'][0] === '<a0@uni.test> <a1@uni.test>');
$ok('lines fit the mail standard', max(array_map('strlen', explode("\r\n", $raw2))) <= 998 && !preg_match('/(?<!\r)\n/', $raw2) && !preg_match('/[^\x00-\x7f]/', $raw2));

if ($at = getenv('MAIL_TEST_IMAP')) {
    echo "Mail server\n";
    [$host, $port] = explode(':', $at); $sink = sys_get_temp_dir() . '/rarl-smtp-' . bin2hex(random_bytes(4)); mkdir($sink); $sp = (int)(getenv('MAIL_TEST_SMTP_PORT') ?: 8197);
    $proc = proc_open([PHP_BINARY, __DIR__ . '/mock-smtp.php', (string)$sp, $sink], [1 => ['file', $sink . '/log', 'w'], 2 => ['file', $sink . '/log', 'a']], $pipes);
    register_shutdown_function(function () use ($proc, $sink) { proc_terminate($proc); array_map('unlink', glob($sink . '/*')); @rmdir($sink); });
    for ($i = 0; $i < 50 && !($f = @fsockopen('127.0.0.1', $sp)); $i++) usleep(100000);
    if ($f) fclose($f);
    $sent = function () use ($sink) { $f = glob($sink . '/*.json'); return $f ? json_decode(file_get_contents(end($f)), true) : null; };
    $in = ['email' => 'info@rarl.test', 'password' => 'pw1', 'name' => 'RARL', 'imap_host' => $host, 'imap_port' => $port, 'smtp_host' => $host, 'smtp_port' => (string)$sp];
    $ok('wrong password is explained', str_contains($e = $error(fn() => mailboxCheck(['password' => 'nope'] + $in)), 'refused the sign-in'), $e);
    $ok('a server that isn\'t there is explained', str_contains($e = $error(fn() => mailboxCheck(['imap_port' => '1'] + $in)), 'Could not connect'), $e);
    $ok('unencrypted connections elsewhere are not used', mb_strpos($error(fn() => mailboxCheck(['imap_host' => 'example.invalid', 'imap_port' => '3143'] + $in)), 'connect') !== false);
    $box = mailboxCheck($in); $ok('connects', $box['email'] === 'info@rarl.test' && !str_contains(json_encode($box), 'pw1'));
    $c = mailboxImap($box);
    foreach (mailboxFolders($c) as $f) { $c->select($f['id']); $c->remove($c->search()); }   // start empty
    $c->append('INBOX', str_replace('Subject: Workshop', 'Subject: First', $raw), ''); $c->append('INBOX', $raw, '');
    $c->select('INBOX'); $v = $c->uidValidity; $ids = $c->search();
    $ok('newest first, both unread', count($ids) === 2 && $ids[0] > $ids[1] && $c->status('INBOX')['unread'] === 2, [$ids, $c->status('INBOX')]);
    $l = $c->headers($ids); $ok('list shows who, what and when', str_contains($l[$ids[0]]['headers'], 'Workshop') && $l[$ids[0]]['date'] !== '' && $l[$ids[0]]['size'] > 500, $l[$ids[0]] ?? null);
    $ok('whole message arrives unchanged', $c->message($ids[0])['raw'] === $raw);
    $ok('looking doesn\'t mark it read', $c->status('INBOX')['unread'] === 2);
    $c->flag([$ids[0]], '\Seen', true); $c->flag([$ids[1]], '\Flagged', true);
    $ok('unread and starred lists', $c->search('', 'UNSEEN') === [$ids[1]] && $c->search('', 'FLAGGED') === [$ids[1]]);
    $ok('search', $c->search('First') === [$ids[1]] && $c->search('no such words') === [], [$c->search('First')]);
    $ok('search with quotes and other scripts can\'t break out', $error(fn() => $c->search("a\" DELETED \"\r\nz LOGOUT")) === '' && is_array($c->search('প্রশ্ন')));
    $trash = mailboxRoleFolder($c, 'trash'); $c->select('INBOX');
    $mv = $c->move([$ids[0]], $trash); $c->select('INBOX');
    $ok('move to Trash, made on demand', $c->search() === [$ids[1]]);
    $c->select($trash); $t = $c->search(); $ok('it is there, and the server says where', count($t) === 1 && (!$mv || $mv['uids'] === $t), [$mv, $t]);
    $c->move($t, 'INBOX'); $c->select('INBOX'); $ok('and back', count($c->search()) === 2);
    $ok('a renumbered folder is noticed', str_contains($error(fn() => $c->select('INBOX', $v + 1)), 'has changed'));
    $c->select('INBOX');
    $r = mailboxSend($box, ['bcc' => [['name' => '', 'email' => 'hidden@x.org']], 'html' => "<p>.dot</p>"] + array_diff_key($msg, ['from' => 1]));
    $got = $sent();
    $ok('sent to everyone, without naming the blind copy', $r['saved'] && $got['to'] === ['jane@uni.test', 'c@x.org', 'hidden@x.org'] && !str_contains($got['raw'], 'hidden@'), $got['to'] ?? null);
    $ok('from the chosen address', mailAddresses(mailParse($got['raw'])['headers']['from'][0])[0]['email'] === 'info@rarl.test');
    $c->select(mailboxRoleFolder($c, 'sent')); $ok('copy kept in Sent', count($c->search()) === 1);
    $ok('one bad address stops the whole email, and says which', str_contains($e = $error(fn() => mailboxSend($box, ['to' => [['name' => '', 'email' => 'nobody@x.org']], 'subject' => 'x', 'html' => 'x'])), 'nobody@x.org'), $e);
    $ok('nobody to send to', $error(fn() => mailboxSend($box, ['to' => [], 'subject' => 'x', 'html' => 'x'])) !== '');
    $c->select('INBOX'); $c->remove($c->search()); $ok('delete for good', $c->search() === []);
    // Queue: a bulk email chosen to go out from a mailbox really does
    $pdo = db(); $pdo->prepare('INSERT INTO mailboxes (`' . implode('`,`', array_keys($box)) . '`) VALUES (' . implode(',', array_fill(0, count($box), '?')) . ')')->execute(array_values($box)); $id = (int)$pdo->lastInsertId();
    $ok('Send email and Newsletter offer it', str_contains(mailboxFromSelect($id), 'info@rarl.test'));
    $ok('and send from it', sendEmail('member@x.org', 'Member', 'Bulk', '<p>Bulk</p>', [], $id) && mailAddresses(mailParse($sent()['raw'])['headers']['from'][0])[0]['email'] === 'info@rarl.test' && $sent()['to'] === ['member@x.org'], $sent()['to'] ?? null);
    $pdo->exec("DELETE FROM mailboxes WHERE id = {$id}");
}
echo $bad ? "Mail checks FAILED ({$bad}).\n" : "All mail checks passed.\n";
exit($bad ? 1 : 0);
