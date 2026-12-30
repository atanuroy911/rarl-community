<?php
/**
 * RARL — reading and writing email messages (MIME) for the admin inbox.
 * mailParse() takes a message apart, mailCleanHtml() makes its HTML safe to show,
 * mailBuild() writes a new one.
 */

/** Text in any charset → valid UTF-8. */
function mailUtf8(string $s, string $charset = ''): string {
    $charset = strtolower(trim($charset, " \"'"));
    if (($charset === '' || $charset === 'utf-8' || $charset === 'us-ascii' || $charset === 'utf8') && mb_check_encoding($s, 'UTF-8')) return $s;
    if ($charset !== '' && !in_array($charset, ['utf-8', 'us-ascii', 'utf8', 'unknown-8bit', 'default'], true)) {
        $o = @iconv($charset, 'UTF-8//IGNORE', $s);
        if ($o !== false && $o !== '') return $o;
    }
    return mb_convert_encoding($s, 'UTF-8', mb_check_encoding($s, 'UTF-8') ? 'UTF-8' : 'Windows-1252');
}
/** "=?UTF-8?B?…?=" → text. */
function mailHeaderText(string $s): string {
    $s = preg_replace('/\r?\n[ \t]+/', ' ', $s) ?? $s;
    // Neighbouring pieces of the same charset belong together: a character may be split between them.
    $s = preg_replace_callback('/=\?[^?\s]+\?[BQbq]\?[^?]*\?=(?:\s+=\?[^?\s]+\?[BQbq]\?[^?]*\?=)*/', function ($m) {
        preg_match_all('/=\?([^?\s*]+)(?:\*[^?]*)?\?([BQbq])\?([^?]*)\?=/', $m[0], $w, PREG_SET_ORDER);
        $out = ''; $bytes = ''; $cs = null;
        foreach ($w as [, $c, $e, $d]) {
            if ($cs !== null && strcasecmp($cs, $c)) { $out .= mailUtf8($bytes, $cs); $bytes = ''; }
            $cs = $c; $bytes .= strtoupper($e) === 'B' ? (string)base64_decode($d) : quoted_printable_decode(str_replace('_', ' ', $d));
        }
        return $out . mailUtf8($bytes, (string)$cs);
    }, $s) ?? $s;
    return trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', mailUtf8($s)) ?? '');
}
/** Raw header block → ['subject' => ['…'], …] (still encoded, unfolded). */
function mailHeaders(string $block): array {
    $out = [];
    foreach (preg_split('/\r?\n(?![ \t])/', $block) as $l) if (preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/s', $l, $m)) $out[strtolower($m[1])][] = trim(preg_replace('/\r?\n[ \t]+/', ' ', $m[2]));
    return $out;
}
/** 'attachment; filename="a.pdf"' → ['attachment', ['filename' => 'a.pdf']], including RFC 2231 names. */
function mailParams(string $v): array {
    $first = strtolower(trim(strtok($v, ';'))); $p = []; $ext = [];
    preg_match_all('/;\s*([^\s=;]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)/', $v, $m, PREG_SET_ORDER);
    foreach ($m as [, $k, $x]) {
        $k = strtolower($k); $x = trim($x);
        if (str_starts_with($x, '"')) $x = preg_replace('/\\\\(.)/', '$1', substr($x, 1, -1));
        if (preg_match('/^([^*]+)\*(?:(\d+)(\*)?)?$/', $k, $n)) $ext[$n[1]][(int)($n[2] ?? 0)] = [$x, ($n[2] ?? '') === '' || !empty($n[3])];
        else $p[$k] = $x;
    }
    foreach ($ext as $k => $parts) {
        ksort($parts); $s = ''; $cs = '';
        foreach ($parts as $i => [$x, $enc]) {
            if ($enc && $i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $x, $n)) [, $cs, $x] = $n;
            $s .= $enc ? rawurldecode($x) : $x;
        }
        $p[$k] = mailUtf8($s, $cs);
    }
    return [$first, $p];
}
/** 'Jane Doe <jane@x.org>, "Lab, RARL" <lab@x.org>' → [['name', 'email'], …] */
function mailAddresses(string $s): array {
    $parts = []; $cur = ''; $q = false; $deep = 0;
    foreach (str_split(preg_replace('/\r?\n/', ' ', $s)) as $i => $c) {
        if ($c === '"' && !str_ends_with($cur, '\\')) $q = !$q;
        if (!$q) { if ($c === '<' || $c === '(') $deep++; elseif ($c === '>' || $c === ')') $deep = max(0, $deep - 1); }
        if (!$q && !$deep && ($c === ',' || $c === ';')) { $parts[] = $cur; $cur = ''; } else $cur .= $c;
    }
    $parts[] = $cur; $out = [];
    foreach ($parts as $p) {
        $p = trim($p); if ($p === '') continue;
        if (preg_match('/^(.*)<\s*([^<>\s]+@[^<>\s]+)\s*>/s', $p, $m)) { $name = $m[1]; $mail = $m[2]; }
        elseif (preg_match('/([^\s<>()":,;]+@[^\s<>()":,;]+)\s*(?:\((.*)\))?/', $p, $m)) { $mail = $m[1]; $name = $m[2] ?? ''; }
        else continue;
        $name = trim(mailHeaderText(preg_replace('/\\\\(.)/', '$1', trim(trim($name), '"'))), " \"'");
        $out[] = ['name' => strcasecmp($name, $mail) ? $name : '', 'email' => $mail];
    }
    return $out;
}

/** Whole message → ['headers', 'html', 'text', 'files' => [['name', 'mime', 'cid', 'inline', 'data'], …]]. */
function mailParse(string $raw): array {
    $out = ['headers' => [], 'html' => '', 'text' => '', 'files' => []]; $count = 0;
    $walk = function (string $raw, int $depth) use (&$walk, &$out, &$count): array {   // returns [html, text] of this part
        if (++$count > 300 || $depth > 15) return ['', ''];
        $cut = preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($raw);
        $h = str_starts_with($raw, "\n") || str_starts_with($raw, "\r\n") ? [] : mailHeaders(substr($raw, 0, $cut));
        $body = $h ? (string)substr($raw, $cut + strlen($m[0][0] ?? '')) : ltrim($raw, "\r\n");
        if ($depth === 0) $out['headers'] = $h;
        [$type, $tp] = mailParams($h['content-type'][0] ?? 'text/plain');
        [$disp, $dp] = mailParams($h['content-disposition'][0] ?? '');
        if (str_starts_with($type, 'multipart/') && ($tp['boundary'] ?? '') !== '') {
            $kids = preg_split('/(?:^|\r?\n)--' . preg_quote($tp['boundary'], '/') . '(?:--)?[ \t]*(?:\r?\n|$)/', $body);
            array_shift($kids); if (count($kids) > 1 && trim((string)end($kids)) === '') array_pop($kids);
            $html = $text = '';
            foreach ($kids as $k) {
                [$a, $b] = $walk($k, $depth + 1);
                if ($type === 'multipart/alternative') { $html = $a ?: $html; $text = $b ?: $text; continue; }
                // Mixed content reads top to bottom; when one side is HTML, bring the other along.
                if ($a !== '' && $html === '' && $text !== '') $html = mailTextToHtml($text);
                if ($a === '' && $b !== '' && $html !== '') $html .= '<br>' . mailTextToHtml($b);
                $html .= $a; $text .= ($text !== '' && $b !== '' ? "\n" : '') . $b;
            }
            return [$html, $text];
        }
        $data = match (strtolower(trim($h['content-transfer-encoding'][0] ?? ''))) {
            'base64' => (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode(preg_replace('/[ \t]+(\r?\n)/', '$1', $body)),
            default => $body,
        };
        $name = mailHeaderText($dp['filename'] ?? $tp['name'] ?? '');
        if ($disp !== 'attachment' && $name === '' && in_array($type, ['text/plain', 'text/html', ''], true)) {
            $s = str_replace("\r\n", "\n", mailUtf8($data, $tp['charset'] ?? ''));
            return $type === 'text/html' ? [$s, ''] : ['', $s];
        }
        if ($name === '') $name = ['message/rfc822' => 'message.eml', 'text/calendar' => 'invite.ics', 'image/png' => 'image.png', 'image/jpeg' => 'image.jpg', 'image/gif' => 'image.gif', 'application/pdf' => 'document.pdf'][$type] ?? 'attachment';
        $cid = trim($h['content-id'][0] ?? '', " <>");
        $out['files'][] = ['name' => preg_replace('~[/\\\\:*?"<>|\x00-\x1f]+~', '_', $name), 'mime' => preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~', $type) ? $type : 'application/octet-stream', 'cid' => $cid, 'inline' => $cid !== '' && $disp !== 'attachment', 'data' => $data];
        return ['', ''];
    };
    [$out['html'], $out['text']] = $walk($raw, 0);
    return $out;
}

function mailTextToHtml(string $t): string {
    $h = htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $h = preg_replace('~\bhttps?://[^\s<>"]+?(?=[.,;:!?)\]]*(?:\s|$|&gt;|&quot;))~', '<a href="$0">$0</a>', $h) ?? $h;
    return '<div>' . nl2br($h, false) . '</div>';
}
function mailHtmlToText(string $h): string {
    $h = preg_replace(['~<(script|style|head|title)\b.*?</\1>~is', '~<a\b[^>]*href="(https?://[^"]+)"[^>]*>(.*?)</a>~is', '~<li\b[^>]*>~i', '~<br\s*/?>|</(p|div|h[1-6]|li|tr|blockquote|table)>~i'], ['', '$2 ($1)', '- ', "\n"], $h) ?? $h;
    $t = html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('~(https?://\S+) \(\1\)~', '$1', str_replace("\u{a0}", ' ', $t)) ?? $t;
    return trim(preg_replace(["/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n\n"], $t) ?? $t);
}

/**
 * Email HTML → only harmless markup. Shown inside an isolated frame that runs no
 * scripts as well (assets/inbox.js); this is the first of the two locks.
 * $files: parsed attachments, to show pictures embedded in the message. $remote: number of pictures on other servers.
 */
function mailCleanHtml(string $html, array $files = [], ?int &$remote = 0, bool $keepStyles = true): string {
    static $drop = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'meta', 'base', 'link', 'title', 'svg', 'math', 'video', 'audio', 'source', 'track', 'noscript', 'template', 'textarea', 'select', 'input', 'button', 'dialog', 'portal', 'xml', 'canvas', 'map'];
    static $keep = ['a', 'abbr', 'address', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'div', 'dl', 'dt', 'em', 'figure', 'figcaption', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'li', 'mark', 'ol', 'p', 'pre', 'q', 's', 'section', 'article', 'header', 'footer', 'main', 'small', 'span', 'strike', 'strong', 'style', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'tt', 'u', 'ul', 'wbr'];
    static $attrs = ['style', 'class', 'align', 'valign', 'width', 'height', 'bgcolor', 'color', 'border', 'cellpadding', 'cellspacing', 'href', 'src', 'alt', 'title', 'colspan', 'rowspan', 'dir', 'lang', 'face', 'size', 'start', 'type', 'nowrap', 'hspace', 'vspace'];
    $remote = 0;
    if (trim($html) === '') return '';
    if (!class_exists('DOMDocument')) return mailTextToHtml(mailHtmlToText($html));   // PHP's dom extension is off: show the text
    $cids = []; $budget = 6 * 1048576;
    foreach ($files as $f) if ($f['cid'] !== '' && preg_match('~^image/(png|jpe?g|gif|webp|bmp)$~', $f['mime']) && ($budget -= strlen($f['data'])) > 0) $cids[strtolower($f['cid'])] = "data:{$f['mime']};base64," . base64_encode($f['data']);
    $dom = new DOMDocument(); $old = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><html><body>' . preg_replace('~<\?xml.*?\?>|<!--.*?-->|<!\[.*?\]>~s', '', $html) . '</body></html>', LIBXML_NONET | LIBXML_PARSEHUGE);
    libxml_clear_errors(); libxml_use_internal_errors($old);
    $clean = function (DOMNode $n) use (&$clean, $drop, $keep, $attrs, $cids, &$remote, $keepStyles, $dom): void {
        foreach (iterator_to_array($n->childNodes) as $c) {
            if ($c instanceof DOMText && !$c instanceof DOMCdataSection) continue;
            if (!$c instanceof DOMElement) {   // comments, instructions, raw data
                if ($c instanceof DOMCdataSection && $n->nodeName === 'style') continue;
                $n->removeChild($c); continue;
            }
            $tag = strtolower($c->nodeName);
            if (in_array($tag, $drop, true) || ($tag === 'style' && !$keepStyles)) { $n->removeChild($c); continue; }
            if ($tag === 'style') {
                $css = (string)$c->textContent;
                while ($c->attributes->length) $c->removeAttributeNode($c->attributes->item(0));
                if (preg_match('~@import|expression\s*\(|javascript:|</~i', $css)) $n->removeChild($c);
                else $remote += preg_match_all('~url\(\s*["\']?https?:~i', $css);
                continue;
            }
            $clean($c);
            if (!in_array($tag, $keep, true)) { while ($c->firstChild) $n->insertBefore($c->firstChild, $c); $n->removeChild($c); continue; }
            foreach (iterator_to_array($c->attributes) as $a) {
                $k = strtolower($a->nodeName); $v = trim($a->nodeValue);
                $ok = in_array($k, $attrs, true);
                if ($k === 'href') $ok = $tag === 'a' && preg_match('~^(https?://|mailto:|tel:)~i', $v);
                if ($k === 'src') {
                    $ok = $tag === 'img';
                    if (preg_match('~^cid:(.+)$~i', $v, $m)) { $d = $cids[strtolower(rawurldecode($m[1]))] ?? ''; if ($d !== '') $c->setAttribute('src', $d); else $ok = false; }
                    elseif (preg_match('~^https?://~i', $v)) $remote++;
                    elseif (!preg_match('~^data:image/(png|jpe?g|gif|webp|bmp);base64,[a-z0-9+/=\s]+$~i', $v)) $ok = false;
                }
                if ($k === 'style' && preg_match('~expression\s*\(|javascript:|behaviou?r\s*:|-moz-binding~i', $v)) $ok = false;
                if ($k === 'style' && $ok && preg_match('~url\(\s*["\']?https?:~i', $v)) $remote++;
                if (!$ok) $c->removeAttribute($a->nodeName);
            }
            if ($tag === 'a') { $c->setAttribute('target', '_blank'); $c->setAttribute('rel', 'noopener noreferrer nofollow'); }
        }
    };
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) return '';
    $clean($body);
    $out = '';
    foreach ($body->childNodes as $c) $out .= $dom->saveHTML($c);
    return $out;
}

// ── Writing ────────────────────────────────────────────────

function mailEncodeHeader(string $s): string {
    $s = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s) ?? '');
    return preg_match('/[^\x20-\x7e]/', $s) || str_contains($s, '=?') ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
}
function mailEncodeAddress(array $a): string {
    $mail = preg_replace('/[^\x21-\x7e]|[<>,;]/', '', $a['email']); $name = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $a['name'] ?? '') ?? '');
    if ($name === '') return "<{$mail}>";
    return (preg_match('/[^\x20-\x7e]/', $name) ? mailEncodeHeader($name) : '"' . addcslashes($name, '"\\') . '"') . " <{$mail}>";
}
/**
 * Writes a message. $m: from ['name','email'], to/cc (lists of those), subject, html,
 * files [['name','mime','data']], in_reply_to, references, headers (extra 'Name: value' lines).
 * Pictures pasted into the text become embedded attachments. Bcc never appears.
 */
function mailBuild(array $m): string {
    $wrap = fn(string $d) => rtrim(chunk_split(base64_encode($d), 76, "\r\n"));
    $inline = [];
    $html = preg_replace_callback('~(<img\b[^>]*\bsrc=")data:(image/[a-z]+);base64,([^"]+)"~i', function ($x) use (&$inline) {
        $id = bin2hex(random_bytes(8)) . '@rarl'; $ext = str_replace('jpeg', 'jpg', substr($x[2], 6));
        $inline[] = ['name' => 'image' . (count($inline) + 1) . '.' . $ext, 'mime' => strtolower($x[2]), 'data' => (string)base64_decode($x[3]), 'cid' => $id];
        return $x[1] . 'cid:' . $id . '"';
    }, $m['html']) ?? $m['html'];
    $multi = function (string $kind, array $parts): string {
        $b = 'rarl_' . bin2hex(random_bytes(14));
        return "Content-Type: multipart/{$kind}; boundary=\"{$b}\"\r\n\r\n--{$b}\r\n" . implode("\r\n--{$b}\r\n", $parts) . "\r\n--{$b}--\r\n";
    };
    $file = function (array $f, string $how) use ($wrap): string {
        $plain = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $f['name']);
        $name = $plain === $f['name'] ? "\"{$plain}\"" : "\"{$plain}\"; filename*=UTF-8''" . rawurlencode($f['name']);
        $mime = preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $f['mime']) && !str_starts_with($f['mime'], 'multipart/') && $f['mime'] !== 'message/rfc822' ? $f['mime'] : 'application/octet-stream';
        return "Content-Type: {$mime}\r\nContent-Transfer-Encoding: base64\r\n" . (isset($f['cid']) && $how === 'inline' ? "Content-ID: <{$f['cid']}>\r\n" : '') . "Content-Disposition: {$how}; filename={$name}\r\n\r\n" . $wrap($f['data']);
    };
    $page = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222">' . $html . '</body></html>';
    $body = $multi('alternative', ["Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $wrap(mailHtmlToText($m['html'])),
                                   "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $wrap($page)]);
    if ($inline) $body = $multi('related', [rtrim($body), ...array_map(fn($f) => $file($f, 'inline'), $inline)]);
    if (!empty($m['files'])) $body = $multi('mixed', [rtrim($body), ...array_map(fn($f) => $file($f, 'attachment'), $m['files'])]);

    $list = fn(array $l) => implode(",\r\n ", array_map('mailEncodeAddress', $l));
    $ids = fn(string $s) => preg_match_all('/<[^<>\s]+>/', $s, $x) ? $x[0] : [];
    $h = ['Date: ' . date('r'), 'From: ' . mailEncodeAddress($m['from'])];
    if (!empty($m['to'])) $h[] = 'To: ' . $list($m['to']);
    if (!empty($m['cc'])) $h[] = 'Cc: ' . $list($m['cc']);
    $h[] = 'Subject: ' . mailEncodeHeader($m['subject'] ?? '');
    $h[] = 'Message-ID: <' . bin2hex(random_bytes(14)) . '@' . (substr((string)strrchr($m['from']['email'], '@'), 1) ?: 'localhost') . '>';
    if ($r = $ids($m['in_reply_to'] ?? '')) $h[] = 'In-Reply-To: ' . $r[0];
    if ($r = array_unique([...$ids($m['references'] ?? ''), ...$ids($m['in_reply_to'] ?? '')])) $h[] = 'References: ' . implode("\r\n ", array_slice($r, -20));
    foreach ($m['headers'] ?? [] as $x) if (preg_match('/^[A-Za-z-]+: [^\r\n]+$/', $x)) $h[] = $x;
    $h[] = 'MIME-Version: 1.0';
    return implode("\r\n", $h) . "\r\n" . $body;
}
