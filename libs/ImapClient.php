<?php
/**
 * RARL — Minimal IMAP client (RFC 3501, plus UIDPLUS and MOVE when offered).
 * Plain sockets, so it doesn't depend on PHP's imap extension, which many hosts
 * and PHP 8.4 leave out. Messages are always addressed by UID.
 */
class ImapClient {
    private const MAX_LITERAL = 45 * 1048576;
    /** @var resource|null */
    private $sock = null;
    private int $n = 0;
    private array $lit = [];
    private array $caps = [];
    public int $uidValidity = 0;

    public function __construct(private string $host, private int $port, private string $secure = 'ssl', private int $timeout = 20) {}
    public function __destruct() { $this->close(); }

    public function login(string $user, string $pass): void {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $this->host]]);
        $this->sock = @stream_socket_client(($this->secure === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port, $no, $err, 10, STREAM_CLIENT_CONNECT, $ctx) ?: null;
        if (!$this->sock) throw new RuntimeException("Could not connect to {$this->host} on port {$this->port}.");
        stream_set_timeout($this->sock, $this->timeout);
        if (!str_starts_with($this->line(), '* OK')) throw new RuntimeException('The mail server is not accepting connections right now.');
        if ($this->secure === 'tls') {
            $this->run(['STARTTLS']);
            if (!@stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('A secure connection to the mail server could not be set up.');
        }
        try { $this->run(['LOGIN ', $this->str($user), ' ', $this->str($pass)]); }
        catch (ImapRefused $e) { throw new RuntimeException('The mail server refused the sign-in. Check the email address and password.'); }
        foreach ($this->run(['CAPABILITY'])['*'] as $r) if (str_starts_with($r, 'CAPABILITY')) $this->caps = explode(' ', strtoupper($r));
    }
    public function close(): void {
        if (!$this->sock) return;
        @fwrite($this->sock, "z LOGOUT\r\n"); @fclose($this->sock); $this->sock = null;
    }
    public function can(string $cap): bool { return in_array($cap, $this->caps, true); }

    // ── Folders ──

    /** [['id' => name on the server, 'name' => readable name, 'delim', 'flags' => ['\Sent', …]], …] that can hold messages. */
    public function folders(): array {
        $out = [];
        foreach ($this->run(['LIST "" "*"'])['*'] as $r) {
            if (!str_starts_with($r, 'LIST ')) continue;
            [, $flags, $delim, $id] = array_pad($this->parse($r), 4, null);
            if (!is_string($id) || in_array('\noselect', array_map('strtolower', (array)$flags), true)) continue;
            $out[] = ['id' => $id, 'name' => mb_convert_encoding($id, 'UTF-8', 'UTF7-IMAP'), 'delim' => (string)$delim, 'flags' => array_map('strtolower', (array)$flags)];
        }
        return $out;
    }
    public function status(string $folder): array {
        foreach ($this->run(['STATUS ', $this->str($folder), ' (MESSAGES UNSEEN)'])['*'] as $r) if (str_starts_with($r, 'STATUS ')) {
            $v = $this->pairs($this->parse($r)[2] ?? []);
            return ['total' => (int)($v['MESSAGES'] ?? 0), 'unread' => (int)($v['UNSEEN'] ?? 0)];
        }
        return ['total' => 0, 'unread' => 0];
    }
    public function create(string $folder): void { $this->run(['CREATE ', $this->str($folder)]); try { $this->run(['SUBSCRIBE ', $this->str($folder)]); } catch (ImapRefused) {} }

    /** Opens a folder. With $expect, refuses if the server has renumbered its messages since the page was loaded. */
    public function select(string $folder, int $expect = 0): void {
        $this->uidValidity = 0;
        foreach ($this->run(['SELECT ', $this->str($folder)])['*'] as $r) if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $r, $m)) $this->uidValidity = (int)$m[1];
        if ($expect && $expect !== $this->uidValidity) throw new RuntimeException('This folder has changed on the server. Reload it and try again.');
    }

    // ── Messages ──

    /** UIDs, newest first. $filter: '', UNSEEN or FLAGGED. */
    public function search(string $text = '', string $filter = ''): array {
        $q = ['UID SEARCH '];
        if ($text !== '' && !mb_check_encoding($text, 'ASCII')) $q[] = 'CHARSET UTF-8 ';
        $q[] = 'UNDELETED' . (in_array($filter, ['UNSEEN', 'FLAGGED'], true) ? ' ' . $filter : '');
        if ($text !== '') { $q[] = ' TEXT '; $q[] = $this->str($text); }
        $ids = [];
        foreach ($this->run($q)['*'] as $r) if (str_starts_with($r, 'SEARCH')) $ids = array_merge($ids, array_map('intval', preg_split('/\s+/', trim(substr($r, 6)), -1, PREG_SPLIT_NO_EMPTY)));
        rsort($ids);
        return $ids;
    }
    /** Headers and state for a list: uid => ['flags', 'date', 'size', 'headers' => raw]. */
    public function headers(array $uids): array {
        return $uids ? $this->fetch($uids, '(UID FLAGS INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE CONTENT-TYPE)])') : [];
    }
    public function size(int $uid): int { return $this->fetch([$uid], '(UID FLAGS RFC822.SIZE)')[$uid]['size'] ?? 0; }
    /** ['raw' => whole message, 'flags' => […]] or null when it is gone. Doesn't mark it as read. */
    public function message(int $uid): ?array { return $this->fetch([$uid], '(UID FLAGS INTERNALDATE BODY.PEEK[])')[$uid] ?? null; }

    private function fetch(array $uids, string $what): array {
        $out = [];
        foreach ($this->run(['UID FETCH ' . self::set($uids) . ' ' . $what])['*'] as $r) {
            if (!preg_match('/^\d+ FETCH /', $r)) continue;
            $v = $this->pairs($this->parse($r)[2] ?? []);
            if (!isset($v['UID'])) continue;
            $m = ['flags' => array_map('strtolower', (array)($v['FLAGS'] ?? [])), 'date' => (string)($v['INTERNALDATE'] ?? ''), 'size' => (int)($v['RFC822.SIZE'] ?? 0)];
            foreach ($v as $k => $x) if (str_starts_with($k, 'BODY[')) $m[$k === 'BODY[]' ? 'raw' : 'headers'] = (string)$x;
            $out[(int)$v['UID']] = $m;
        }
        return $out;
    }
    public function flag(array $uids, string $flag, bool $on): void {
        if ($uids) $this->run(['UID STORE ' . self::set($uids) . ' ' . ($on ? '+' : '-') . "FLAGS.SILENT ({$flag})"]);
    }
    /** Moves messages; returns their new UIDs when the server tells them. */
    public function move(array $uids, string $to): array {
        if (!$uids) return [];
        $set = self::set($uids);
        if ($this->can('MOVE')) $r = $this->run(["UID MOVE {$set} ", $this->str($to)]);
        else { $r = $this->run(["UID COPY {$set} ", $this->str($to)]); $this->remove($uids); }
        return preg_match('/\[COPYUID (\d+) \S+ ([\d:,]+)\]/i', implode("\n", $r['*']) . "\n" . $r['ok'], $m) ? ['v' => (int)$m[1], 'uids' => self::unset($m[2])] : [];
    }
    /** Deletes for good. Without UIDPLUS they stay marked as deleted (hidden here) instead of risking other messages. */
    public function remove(array $uids): void {
        if (!$uids) return;
        $this->flag($uids, '\Deleted', true);
        if ($this->can('UIDPLUS')) $this->run(['UID EXPUNGE ' . self::set($uids)]);
    }
    /** Stores a message in a folder; returns its UID, or 0 when the server doesn't say. */
    public function append(string $folder, string $raw, string $flags = '\Seen'): int {
        $r = $this->run(['APPEND ', $this->str($folder), " ({$flags}) ", ['lit' => $raw]]);
        return preg_match('/\[APPENDUID \d+ (\d+)\]/i', $r['ok'], $m) ? (int)$m[1] : 0;
    }

    // ── Protocol ──

    private static function set(array $uids): string { return implode(',', array_map('intval', $uids)); }
    private static function unset(string $set): array {
        $o = [];
        foreach (explode(',', $set) as $p) { [$a, $b] = array_pad(explode(':', $p), 2, null); $b ??= $a; foreach (range((int)$a, min((int)$b, (int)$a + 5000)) as $i) $o[] = $i; }
        return $o;
    }
    /** A text argument: quoted when simple, otherwise sent as a literal, so its content can never act as a command. */
    private function str(string $s): string|array {
        if (str_contains($s, "\0")) throw new RuntimeException('That text contains characters the mail server can\'t take.');
        return $s !== '' && !preg_match('/[^\x20-\x7e]|["\\\\]/', $s) ? '"' . $s . '"' : ($s === '' ? '""' : ['lit' => $s]);
    }
    private function write(string $s): void {
        for ($i = 0, $len = strlen($s); $i < $len; $i += $w) { $w = @fwrite($this->sock, substr($s, $i, 65536)); if (!$w) throw new RuntimeException('The connection to the mail server was lost.'); }
    }
    /** Runs one command. Returns ['*' => untagged answers, 'ok' => final line]. Throws ImapRefused on NO/BAD. */
    private function run(array $parts): array {
        if (!$this->sock) throw new RuntimeException('Not connected to the mail server.');
        $tag = 'r' . ++$this->n; $this->lit = []; $un = []; $buf = $tag . ' ';
        foreach ($parts as $p) {
            if (is_string($p)) { $buf .= $p; continue; }
            $this->write($buf . '{' . strlen($p['lit']) . "}\r\n");
            while (!str_starts_with($l = $this->line(), '+')) { if (str_starts_with($l, '* ')) $un[] = substr($l, 2); elseif (str_starts_with($l, $tag . ' ')) throw new ImapRefused($this->why($l)); }
            $this->write($p['lit']); $buf = '';
        }
        $this->write($buf . "\r\n");
        while (true) {
            $l = $this->line();
            if (str_starts_with($l, '* ')) { $un[] = substr($l, 2); continue; }
            if (!str_starts_with($l, $tag . ' ')) continue;
            if (!preg_match('/^\S+ OK/i', $l)) throw new ImapRefused($this->why($l));
            return ['*' => $un, 'ok' => $l];
        }
    }
    private function why(string $l): string { return 'The mail server said: ' . trim(preg_replace('/^\S+ (NO|BAD)\s*(\[[^\]]*\])?/i', '', $l)); }

    /** One answer line. Literals inside it are kept aside and appear as \0<number>\0. */
    private function line(): string {
        $out = '';
        while (true) {
            $l = '';
            do { $c = fgets($this->sock, 65536); if ($c === false) throw new RuntimeException('The mail server stopped answering.'); $l .= $c; if (strlen($l) > 8 * 1048576) throw new RuntimeException('The mail server sent too much at once.'); } while (!str_ends_with($l, "\n"));
            $l = str_replace("\0", '', rtrim($l, "\r\n"));
            if (!preg_match('/\{(\d+)\}$/', $l, $m)) return $out . $l;
            $n = (int)$m[1];
            if ($n > self::MAX_LITERAL) throw new RuntimeException('This message is too large to open here.');
            $d = '';
            while (strlen($d) < $n) { $c = fread($this->sock, min(65536, $n - strlen($d))); if ($c === false || $c === '') throw new RuntimeException('The mail server stopped answering.'); $d .= $c; }
            $this->lit[] = $d;
            $out .= substr($l, 0, -strlen($m[0])) . "\0" . (count($this->lit) - 1) . "\0";
        }
    }
    /** "FLAGS (\Seen) UID 5" → ['FLAGS', ['\Seen'], 'UID', '5'] */
    private function parse(string $s): array {
        $i = 0; $len = strlen($s);
        $list = function () use (&$list, &$i, $s, $len): array {
            $o = [];
            while ($i < $len) {
                $c = $s[$i];
                if ($c === ' ') { $i++; continue; }
                if ($c === ')') { $i++; return $o; }
                if ($c === '(') { $i++; $o[] = $list(); continue; }
                if ($c === '"') { $v = ''; for ($i++; $i < $len && $s[$i] !== '"'; $i++) { if ($s[$i] === '\\') $i++; $v .= $s[$i] ?? ''; } $i++; $o[] = $v; continue; }
                if ($c === "\0") { $e = strpos($s, "\0", $i + 1); $o[] = $this->lit[(int)substr($s, $i + 1, $e - $i - 1)] ?? ''; $i = $e + 1; continue; }
                $v = ''; $deep = 0;   // BODY[HEADER.FIELDS (FROM TO)] is one word
                for (; $i < $len; $i++) { $c = $s[$i]; if ($c === '[') $deep++; elseif ($c === ']') $deep--; elseif ($deep <= 0 && ($c === ' ' || $c === '(' || $c === ')')) break; $v .= $c; }
                $o[] = $v === 'NIL' ? null : $v;
            }
            return $o;
        };
        return $list();
    }
    private function pairs(mixed $l): array { $o = []; if (is_array($l)) for ($i = 0; $i + 1 < count($l); $i += 2) if (is_string($l[$i])) $o[strtoupper($l[$i])] = $l[$i + 1]; return $o; }
}
/** The server understood but said no. */
class ImapRefused extends RuntimeException {}
