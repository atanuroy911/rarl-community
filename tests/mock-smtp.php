<?php
/** Stand-in outgoing mail server for tests/mail.php. Usage: php tests/mock-smtp.php <port> <folder>. Accepts any sign-in but the password "wrong"; refuses nobody@. */
[, $port, $dir] = $argv;
$srv = stream_socket_server("tcp://127.0.0.1:{$port}") ?: exit(1);
while ($c = @stream_socket_accept($srv, -1)) {
    stream_set_timeout($c, 10);
    $say = fn(string $s) => fwrite($c, $s . "\r\n"); $say('220 test'); $rcpt = [];
    while (($l = fgets($c)) !== false) {
        $l = rtrim($l); $u = strtoupper($l);
        if (str_starts_with($u, 'EHLO')) $say("250-test\r\n250 AUTH LOGIN");
        elseif ($u === 'AUTH LOGIN') { $say('334 VXNlcm5hbWU6'); fgets($c); $say('334 UGFzc3dvcmQ6'); $say(base64_decode(trim((string)fgets($c))) === 'wrong' ? '535 no' : '235 ok'); }
        elseif (str_starts_with($u, 'MAIL FROM')) { $rcpt = []; $say('250 ok'); }
        elseif (str_starts_with($u, 'RCPT TO')) { if (str_contains($l, 'nobody@')) $say('550 No such user'); else { $rcpt[] = trim(substr($l, 8), '<>'); $say('250 ok'); } }
        elseif ($u === 'DATA') {
            $say('354 go'); $d = '';
            while (($x = fgets($c)) !== false && $x !== ".\r\n") $d .= str_starts_with($x, '..') ? substr($x, 1) : $x;
            file_put_contents($dir . '/' . sprintf('%.6f', microtime(true)) . '.json', json_encode(['to' => $rcpt, 'raw' => $d])); $say('250 ok');
        }
        elseif ($u === 'QUIT') { $say('221 bye'); break; }
        else $say('250 ok');
    }
    fclose($c);
}
