<?php
/**
 * RARL — view-only slides and documents ("talks").
 *
 * How a talk is protected:
 *   • The PDF never reaches the server. The admin's browser turns every page
 *     into a picture (admin/talks.php) and only the pictures are uploaded, so
 *     there is no file to download and no text to select or copy.
 *   • Pictures live in uploads/slides/<random>/, closed to the web, and are only
 *     handed out by slide.php against a signed link that expires.
 *   • slide.php stamps a faint watermark on each page and scrambles the bytes;
 *     assets/viewer.js unscrambles them onto a <canvas>, so there is no image to
 *     right-click, drag or save, and printing the page prints nothing.
 * Nothing shown on a screen can be made screenshot-proof; the watermark (with
 * the member number when signed in) is there for that case.
 */

const TALKS_DIR       = UPLOADS_PATH . '/slides';
const TALK_TOKEN_TTL  = 4 * 3600;   // how long an open viewer keeps working
const TALK_MAX_PAGES  = 300;

function talksReady(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW TABLES LIKE 'talks'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

// ── Storage ────────────────────────────────────────────────

/** Creates uploads/slides (closed to the web) and, with a key, the folder of one talk. */
function talkDir(string $key = ''): string {
    if (!is_dir(TALKS_DIR)) mkdir(TALKS_DIR, 0755, true);
    if (!is_file(TALKS_DIR . '/.htaccess')) file_put_contents(TALKS_DIR . '/.htaccess', "# Pages are served by slide.php only.\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    if ($key === '') return TALKS_DIR;
    if (!preg_match('/^[a-f0-9]{32}$/', $key)) throw new InvalidArgumentException('Bad storage key');
    return TALKS_DIR . '/' . $key;
}
function talkPagePath(string $key, int $page, bool $thumb = false): string {
    return talkDir($key) . '/' . ($thumb ? 't' : 'p') . sprintf('%03d', $page) . '.jpg';
}
/** Makes a page the cover picture used on cards, in shared links and on the blog. */
function talkSetCover(string $key, int $page): bool {
    $from = talkPagePath($key, $page); $to = talkDir($key) . '/cover.jpg';
    if (!is_file($from)) return false;
    $im = function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($from) : false;
    if (!$im) return copy($from, $to);
    $small = imagesx($im) > 1000 ? imagescale($im, 1000, -1, IMG_BICUBIC) : $im;
    return imagejpeg($small ?: $im, $to . '.tmp', 86) && rename($to . '.tmp', $to);
}
function talkDeleteFiles(string $key): void {
    $dir = talkDir($key);
    if (!is_dir($dir)) return;
    foreach (glob($dir . '/*.jpg') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}
/** Removes page folders of uploads that were started but never published (older than a day). */
function talkCleanAbandoned(): void {
    $used = array_flip(db()->query('SELECT storage_key FROM talks')->fetchAll(PDO::FETCH_COLUMN));
    foreach (glob(talkDir() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $k = basename($d);
        if (preg_match('/^[a-f0-9]{32}$/', $k) && !isset($used[$k]) && filemtime($d) < time() - 86400) talkDeleteFiles($k);
    }
}

// ── Reading ────────────────────────────────────────────────

const TALK_SELECT = 'SELECT t.*, e.title AS event_title, e.event_date, e.visibility AS event_visibility, e.is_active AS event_active, c.name AS category_name, c.slug AS category_slug
    FROM talks t LEFT JOIN events e ON e.id = t.event_id LEFT JOIN resource_categories c ON c.id = t.category_id';

/** Published talks, newest first. $f: event, category, q, limit, public_only. */
function talksList(array $f = []): array {
    if (!talksReady()) return [];
    $w = ['t.is_published = 1']; $a = [];
    if (!empty($f['event']))       { $w[] = 't.event_id = ?';    $a[] = (int)$f['event']; }
    if (!empty($f['category']))    { $w[] = 't.category_id = ?'; $a[] = (int)$f['category']; }
    if (!empty($f['public_only'])) $w[] = "t.access_level = 'public'";
    if (($f['q'] ?? '') !== '')    { $w[] = '(t.title LIKE ? OR t.speaker_name LIKE ? OR t.description LIKE ?)'; array_push($a, ...array_fill(0, 3, '%' . $f['q'] . '%')); }
    $st = db()->prepare(TALK_SELECT . ' WHERE ' . implode(' AND ', $w) . ' ORDER BY t.created_at DESC, t.id DESC LIMIT ' . max(1, (int)($f['limit'] ?? 500)));
    $st->execute($a);
    return $st->fetchAll();
}
function talkBySlug(string $slug): ?array {
    if (!talksReady() || $slug === '') return null;
    $st = db()->prepare(TALK_SELECT . ' WHERE t.slug = ?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}
function talkUniqueSlug(string $title, string $speaker = ''): string {
    $s = html_entity_decode(trim($speaker . ' ' . $title), ENT_QUOTES, 'UTF-8');
    if (function_exists('iconv')) $s = (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    $s = trim(substr($s, 0, 80), '-') ?: 'talk';
    $has = db()->prepare('SELECT 1 FROM talks WHERE slug = ?');
    for ($i = 1, $try = $s; ; $try = $s . '-' . (++$i)) { $has->execute([$try]); if (!$has->fetchColumn()) return $try; }
}
function talkUrl(array $t, bool $absolute = true): string {
    return ($absolute ? rtrim(SITE_URL, '/') . '/' : '') . 'talk.php?s=' . rawurlencode($t['slug']);
}
function talkCoverUrl(array $t, bool $absolute = false): string {
    return ($absolute ? rtrim(SITE_URL, '/') . '/' : '') . 'slide.php?cover=' . rawurlencode($t['slug']) . '&v=' . substr($t['storage_key'], 0, 8) . '-' . (int)($t['cover_page'] ?? 1);
}
/** The code to paste into a WordPress "Custom HTML" block. */
function talkEmbedCode(array $t): string {
    $ratio = $t['page_width'] > $t['page_height'] ? $t['page_width'] . '/' . ($t['page_height'] + round($t['page_width'] * .06)) : '4/5';
    return '<iframe src="' . ex(rtrim(SITE_URL, '/') . '/embed.php?s=' . rawurlencode($t['slug'])) . '" title="' . ex($t['title']) . '" style="width:100%;aspect-ratio:' . $ratio . ';border:0;border-radius:12px" allow="fullscreen" allowfullscreen loading="lazy"></iframe>';
}

// ── Signed page access ─────────────────────────────────────

function talkSign(array $t, int $memberId, int $exp, bool $admin): string {
    return substr(hash_hmac('sha256', "talk:{$t['id']}:{$t['storage_key']}:{$memberId}:{$exp}:" . (int)$admin, appSecret()), 0, 40);
}
function talkToken(array $t, int $memberId = 0, bool $admin = false): string {
    $exp = time() + TALK_TOKEN_TTL;
    return $exp . '.' . $memberId . '.' . (int)$admin . '.' . talkSign($t, $memberId, $exp, $admin);
}
/** ['member' => id, 'admin' => bool] for a valid, unexpired token of this talk; null otherwise. */
function talkTokenCheck(array $t, string $token): ?array {
    if (!preg_match('/^(\d{10})\.(\d{1,10})\.([01])\.([a-f0-9]{40})$/', $token, $m) || (int)$m[1] < time()) return null;
    if (!hash_equals(talkSign($t, (int)$m[2], (int)$m[1], $m[3] === '1'), $m[4])) return null;
    return ['member' => (int)$m[2], 'admin' => $m[3] === '1'];
}
/** The key slide.php scrambles page bytes with for this token (32 raw bytes). */
function talkCipherKey(string $token): string {
    return hash_hmac('sha256', 'talk-bytes:' . $token, appSecret(), true);
}

/** One page as JPEG bytes, with the faint watermark when the talk asks for it. */
function talkPageBytes(array $t, int $page, bool $thumb, string $mark): ?string {
    $path = talkPagePath($t['storage_key'], $page, $thumb);
    if (!is_file($path)) return null;
    $raw = (string)file_get_contents($path);
    if ($thumb || !$t['watermark'] || !function_exists('imagettftext') || !($im = @imagecreatefromstring($raw))) return $raw;
    $w = imagesx($im); $h = imagesy($im);
    $font = dirname(__DIR__) . '/assets/fonts/montserrat-600.ttf';
    $size = max(10, $w / 78);
    imagealphablending($im, true);
    // Mid-grey reads on light and dark slides alike without covering the content.
    $c = imagecolorallocatealpha($im, 128, 128, 128, 104);
    $box = imagettfbbox($size, 24, $font, $mark);
    $stepX = max(260, (int)(($box[2] - $box[0]) * 1.7)); $stepY = max(200, (int)($w / 4.2));
    for ($y = (int)($stepY * .75), $row = 0; $y < $h + $stepY; $y += $stepY, $row++)
        for ($x = -(int)($stepX * ($row % 2 ? .5 : .1)); $x < $w; $x += $stepX) imagettftext($im, $size, 24, $x, $y, $c, $font, $mark);
    ob_start(); imagejpeg($im, null, 86); $out = (string)ob_get_clean();
    imagedestroy($im);
    return $out ?: $raw;
}

// ── HTML pieces ────────────────────────────────────────────

/** A cover card. The whole card is one link; members-only talks say so. */
function talkCardHtml(array $t, bool $showEvent = true): string {
    $wide = $t['page_width'] >= $t['page_height'];
    $meta = array_filter([$t['speaker_name'] ? ex($t['speaker_name']) : '', $showEvent && $t['event_title'] ? ex($t['event_title']) : '']);
    return '<a href="' . ex(talkUrl($t, false)) . '" class="rarl-media group">'
        . '<span class="rarl-media-cover"><img src="' . ex(talkCoverUrl($t)) . '" alt="" loading="lazy" draggable="false" class="' . ($wide ? 'object-cover' : 'object-cover object-top') . '"/>'
        . '<span class="rarl-media-tag">' . ($t['access_level'] === 'member' ? '<i class="fa-solid fa-lock"></i> Members · ' : '') . (int)$t['page_count'] . ($t['kind'] === 'document' ? ' page' : ' slide') . ($t['page_count'] == 1 ? '' : 's') . '</span></span>'
        . '<span class="rarl-media-title line-clamp-2">' . ex($t['title']) . '</span>'
        . ($meta ? '<span class="rarl-media-meta line-clamp-2">' . implode(' · ', $meta) . '</span>' : '') . '</a>';
}

/** The tabs under the title of Resources, Recordings and Speakers. */
function resourceTabsHtml(string $on): string {
    $out = '';
    foreach (['home' => ['resources.php', 'Overview'], 'talks' => ['resources.php?view=talks', 'Talks &amp; slides'], 'videos' => ['videos.php', 'Recordings'], 'speakers' => ['speaker.php', 'Speakers'], 'topics' => ['resources.php#topics', 'Topics']] as $k => [$href, $label])
        $out .= '<a href="' . $href . '"' . ($k === $on ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    return '<nav class="rarl-tabs mt-7" aria-label="Resources">' . $out . '</nav>'
        // On a phone the tabs scroll: start where the current one is visible.
        . '<script>(function(n){var a=n.querySelector("[aria-current]");if(a&&a.offsetLeft+a.offsetWidth>n.offsetLeft+n.clientWidth)n.scrollLeft=a.offsetLeft-n.offsetLeft-24;})(document.currentScript.previousElementSibling)</script>';
}

/** Makes every [data-share] button share or copy its link. */
function shareButtonsJs(): string {
    return <<<'HTML'
<script>
  document.querySelectorAll('[data-share]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (navigator.share && matchMedia('(pointer:coarse)').matches) { navigator.share({title: b.dataset.title, url: b.dataset.url}).catch(function () {}); return; }
      var s = b.querySelector('span');
      navigator.clipboard.writeText(b.dataset.url).then(function () { s.textContent = 'Link copied'; setTimeout(function () { s.textContent = 'Share'; }, 2000); }, function () { prompt('Copy this link', b.dataset.url); });
    });
  });
</script>
HTML;
}

/** Talks an Updates link points at (one talk, or every talk of an event), for a cover preview. */
function talksFromLink(?string $url, int $limit = 6): array {
    if (!$url || !str_starts_with($url, rtrim(SITE_URL, '/') . '/')) return [];
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    $page = basename((string)parse_url($url, PHP_URL_PATH));
    if ($page === 'talk.php' && is_string($q['s'] ?? null)) { $t = talkBySlug($q['s']); return $t && $t['is_published'] ? [$t] : []; }
    if ($page === 'resources.php' && ($q['view'] ?? '') === 'talks' && !empty($q['event'])) return talksList(['event' => (int)$q['event'], 'limit' => $limit]);
    return [];
}

/** The viewer itself. The caller has already decided this visitor may read the talk. */
function talkViewerHtml(array $t, string $token, bool $embed = false): string {
    $v = (string)@filemtime(dirname(__DIR__) . '/assets/viewer.js');
    $cfg = json_encode([
        'src' => 'slide.php?d=' . (int)$t['id'] . '&t=' . rawurlencode($token), 'key' => base64_encode(talkCipherKey($token)),
        'pages' => (int)$t['page_count'], 'w' => (int)$t['page_width'], 'h' => (int)$t['page_height'],
        'id' => (int)$t['id'],
        'unit' => $t['kind'] === 'document' ? 'Page' : 'Slide',
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $btn = fn(string $act, string $icon, string $label) => '<button type="button" data-act="' . $act . '" aria-label="' . $label . '" title="' . $label . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i></button>';
    $title = ex($t['title']);
    return '<link rel="stylesheet" href="assets/viewer.css?v=' . (string)@filemtime(dirname(__DIR__) . '/assets/viewer.css') . '"/>'
        . '<div class="sv' . ($embed ? ' sv-embed' : '') . '" data-viewer=\'' . $cfg . '\' style="--ratio:' . (int)$t['page_width'] . '/' . (int)$t['page_height'] . '" role="region" aria-label="' . $title . '" tabindex="0" translate="no">'
        . '<div class="sv-stage"><div class="sv-pages"></div><p class="sv-msg" role="status">Loading…</p>'
        . '<button type="button" class="sv-side sv-prev" data-act="prev" aria-label="Previous"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>'
        . '<button type="button" class="sv-side sv-next" data-act="next" aria-label="Next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button></div>'
        . '<div class="sv-grid" hidden></div>'
        . '<div class="sv-bar"><input type="range" class="sv-seek" min="1" max="' . (int)$t['page_count'] . '" value="1" step="1" aria-label="Go to ' . ($t['kind'] === 'document' ? 'page' : 'slide') . '"/>'
        . '<div class="sv-tools"><span class="sv-count" aria-live="polite">1 / ' . (int)$t['page_count'] . '</span><span class="sv-gap"></span>'
        . $btn('grid', 'fa-table-cells-large', 'All ' . ($t['kind'] === 'document' ? 'pages' : 'slides')) . $btn('full', 'fa-expand', 'Full screen')
        . ($embed ? '<a href="' . ex(talkUrl($t)) . '" target="_blank" rel="noopener">Open on RARL</a>' : '') . '</div></div></div>'
        . '<p class="sv-print">This presentation can be read online at ' . ex(talkUrl($t)) . '</p>'
        . '<noscript><p class="sv-noscript">Please turn on JavaScript to read these slides.</p></noscript>'
        . '<script src="assets/viewer.js?v=' . $v . '" defer></script>';
}
