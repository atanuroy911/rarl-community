<?php
/**
 * RARL — serves the pages of a view-only talk to assets/viewer.js.
 *   slide.php?cover=<slug>            the small cover picture (public, cacheable)
 *   slide.php?d=<id>&p=<n>&t=<token>  one page, watermarked and scrambled
 *   …&s=1                             the small version, for the page overview
 * Pages need a signed token from talk.php and are useless when opened directly.
 */
require_once __DIR__ . '/functions.php';

$deny = function (int $code): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
    exit($code === 404 ? 'Not found' : 'These slides can only be read on the RARL website.');
};
if (!talksReady()) $deny(404);

if (isset($_GET['cover'])) {
    $t = talkBySlug((string)$_GET['cover']);
    // Hidden talks keep their cover private, except to a signed-in admin.
    if ($t && !$t['is_published']) { session_name(ADMIN_SESSION_NAME); session_start(['read_and_close' => true]); if (empty($_SESSION['admin_ok'])) $t = null; }
    $f = $t ? talkDir($t['storage_key']) . '/cover.jpg' : '';
    if (!$t || !is_file($f)) $deny(404);
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($f));
    header('Cache-Control: ' . ($t['is_published'] ? 'public, max-age=604800' : 'private, no-store'));
    readfile($f); exit;
}

$st = db()->prepare('SELECT * FROM talks WHERE id = ?');
$st->execute([(int)($_GET['d'] ?? 0)]);
$t = $st->fetch() ?: $deny(404);
$who = talkTokenCheck($t, (string)($_GET['t'] ?? ''));
// The custom header keeps the address from working in a tab, an <img> or a plain download.
$dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'empty';
if (!$who || ($_SERVER['HTTP_X_RARL_VIEWER'] ?? '') !== '1' || $dest !== 'empty') $deny(403);
if (!$t['is_published'] && !$who['admin']) $deny(404);

$mark = 'community.rarl-lab.com';
if ($h = parse_url(SITE_URL, PHP_URL_HOST)) $mark = $h;
if ($who['member']) {
    $m = db()->prepare('SELECT member_code FROM members WHERE id = ?'); $m->execute([$who['member']]);
    if ($code = $m->fetchColumn()) $mark = 'RARL member ' . $code;
}
$bytes = talkPageBytes($t, (int)($_GET['p'] ?? 0), !empty($_GET['s']), $mark) ?? $deny(404);
$key = talkCipherKey((string)$_GET['t']);
header('Content-Type: application/octet-stream');
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
echo $bytes ^ str_repeat($key, intdiv(strlen($bytes), 32) + 1);
