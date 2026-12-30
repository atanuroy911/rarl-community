<?php
/**
 * RARL — speakers, and the photos of an event.
 *
 * Speakers are not entered anywhere: they are read from the speaker names on
 * published talks and public events, so every new talk gets its speaker a page
 * (speaker.php?s=<slug>) by itself. The `speakers` table only adds what a talk
 * doesn't have: a photo, a few lines about them, links, or "no page please"
 * (Admin → Speakers). It is matched by slug, which is the name without titles
 * and accents: "Prof Hélio Lemes Costa PhD" is helio-lemes-costa.
 */

/** The address of a name: no titles, degrees, accents or punctuation. '' when nothing is left. */
function speakerSlug(string $name): string {
    $s = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
    $s = (string)preg_replace('/\([^)]*\)/u', ' ', $s);
    $s = (string)preg_replace('/\b(ph|m|b)\.\s?(d|sc|tech|eng)\b\.?/iu', '$1$2', $s);
    // é → e, ş → s: the HTML entity of an accented letter starts with the plain one. Same result on every server, unlike iconv.
    $s = (string)preg_replace_callback('/[\x{00C0}-\x{024F}]/u', function ($m) {
        $e = htmlentities($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/^&([A-Za-z]{1,2}?)(?:acute|grave|circ|uml|tilde|cedil|ring|slash|caron|breve|macr|ogon|strok|dot|dblac|lig|orn|math|nodot)\w*;$/', $e, $x) ? $x[1] : $m[0];
    }, $s);
    $w = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $titles = ['dr', 'prof', 'professor', 'assoc', 'associate', 'asst', 'assistant', 'mr', 'mrs', 'ms', 'miss', 'engr', 'eng', 'ir', 'sir', 'speaker', 'speakers'];
    $degrees = ['phd', 'dphil', 'msc', 'bsc', 'mtech', 'btech', 'meng', 'beng', 'mba', 'md', 'professor', 'prof'];
    while ($w && in_array($w[0], $titles, true)) array_shift($w);
    while ($w && in_array(end($w), $degrees, true)) array_pop($w);
    $slug = mb_substr(implode('-', $w), 0, 100);
    return in_array($slug, ['tba', 'tbd', 'tbc', 'n-a', 'na', 'none', 'various', 'multiple', 'to-be-announced', 'to-be-confirmed', 'guest', 'invited'], true) ? '' : $slug;
}

/** The people in a speaker field, slug => name as written: "Hanie Golshadi, Dr. Somaye Akbari" is two. */
function speakerNames(?string $field): array {
    $field = trim(html_entity_decode((string)$field, ENT_QUOTES, 'UTF-8'));
    if ($field === '') return [];
    $parts = preg_split('~\s*(?:[,;&/|+\n]|\band\b)\s*~iu', $field, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    // "Costa, Hélio" is one person, not two.
    if (count($parts) === 2 && !preg_match('/\s/u', trim($parts[0])) && !preg_match('/\s/u', trim($parts[1])) && speakerSlug($parts[1]) !== '') return ($s = speakerSlug($field)) !== '' ? [$s => $field] : [];
    $out = [];
    foreach ($parts as $p) {
        // An affiliation or a role written into the speaker field is not a person.
        if (preg_match('/\b(universit\w*|institut\w*|college|labs?|laborator\w*|department|dept|school|cent(er|re)|ltd|inc|gmbh|company|academy|faculty|team|speakers|rarl|president|director|head of|chair|founder|ceo|cto)\b/iu', $p)) continue;
        $s = speakerSlug($p);
        if ($s !== '' && !isset($out[$s])) $out[$s] = trim($p);
    }
    return $out;
}

/**
 * Every speaker, latest first: slug => slug, name, affiliation, bio, photo, website_url,
 * linkedin_url, scholar_url, hidden, talks (published, newest first), events (public ones that name them).
 * Text is plain, not HTML. Hidden speakers are left out unless $withHidden.
 */
function speakersAll(bool $withHidden = false): array {
    static $all = null;
    if ($all === null) {
        $all = [];
        $plain = fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
        $add = function (string $slug, string $name) use (&$all) {
            $all[$slug] ??= ['slug' => $slug, 'name' => $name, 'affiliation' => '', 'bio' => '', 'photo' => null, 'website_url' => '', 'linkedin_url' => '', 'scholar_url' => '', 'hidden' => false, 'talks' => [], 'events' => []];
        };
        $shared = [];
        foreach (talksList() as $t) {
            $names = speakerNames($t['speaker_name']); $aff = $plain($t['speaker_affiliation']);
            foreach ($names as $slug => $name) {
                $add($slug, $name);
                $all[$slug]['talks'][] = $t;
                if ($aff === '') continue;
                if (count($names) === 1) $all[$slug]['affiliation'] = $all[$slug]['affiliation'] ?: $aff;
                elseif (!preg_match('~[;/|]~', $aff)) $shared[$slug] ??= $aff;   // several affiliations: no telling whose is whose
            }
        }
        foreach ($shared as $slug => $aff) $all[$slug]['affiliation'] = $all[$slug]['affiliation'] ?: $aff;
        foreach (db()->query("SELECT * FROM events WHERE is_active = 1 AND visibility = 'public' AND speaker_name <> '' ORDER BY event_date IS NULL DESC, event_date DESC")->fetchAll() as $e)
            foreach (speakerNames($e['speaker_name']) as $slug => $name) { $add($slug, $name); $all[$slug]['events'][] = $e; }
        if ($all) try {
            foreach (db()->query('SELECT * FROM speakers')->fetchAll() as $r) {
                if (!isset($all[$r['slug']])) continue;
                $s = &$all[$r['slug']];
                foreach (['affiliation', 'bio', 'website_url', 'linkedin_url', 'scholar_url'] as $c) if ($plain($r[$c]) !== '') $s[$c] = $plain($r[$c]);
                $s['photo'] = $r['photo_path'] ?: null; $s['hidden'] = (bool)$r['is_hidden'];
                unset($s);
            }
        } catch (Throwable $e) { error_log('speakers: ' . $e->getMessage()); }
    }
    return $withHidden ? $all : array_filter($all, fn($s) => !$s['hidden']);
}

function speakerUrl(string $slug, bool $absolute = false): string {
    return ($absolute ? rtrim(SITE_URL, '/') . '/' : '') . 'speaker.php?s=' . rawurlencode($slug);
}
function speakerPhotoUrl(array $s, bool $absolute = false): ?string {
    return empty($s['photo']) ? null : ($absolute ? rtrim(SITE_URL, '/') . '/uploads' : UPLOADS_URL) . '/people/' . rawurlencode($s['photo']);
}

/** A stored speaker field as HTML, each name linked to its page. */
function speakerLinksHtml(?string $field): string {
    $html = ex(html_entity_decode((string)$field, ENT_QUOTES, 'UTF-8'));
    $known = speakersAll(); $map = [];
    foreach (speakerNames($field) as $slug => $name)
        if (isset($known[$slug])) $map[ex($name)] = '<a href="' . ex(speakerUrl($slug)) . '" class="underline underline-offset-4 decoration-gray-300 hover:decoration-current">' . ex($name) . '</a>';
    return $map ? strtr($html, $map) : $html;
}

function speakerAvatarHtml(array $s, string $size = 'w-16 h-16 text-lg'): string {
    if ($u = speakerPhotoUrl($s)) return '<img src="' . ex($u) . '" alt="" loading="lazy" class="' . $size . ' rounded-full object-cover flex-shrink-0 bg-gray-100 dark:bg-gray-800"/>';
    $w = explode('-', $s['slug']);
    $in = mb_strtoupper(mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr((string)end($w), 0, 1) : ''));
    return '<span class="' . $size . ' rounded-full flex-shrink-0 inline-flex items-center justify-center font-heading bg-[#ece7de] text-[#5b5348] dark:bg-[#35312d] dark:text-[#d8d2c8]" aria-hidden="true">' . ex($in) . '</span>';
}

/** Photo, name and affiliation. A link when the speaker has a page. */
function speakerRowHtml(array $s, bool $link = true): string {
    $in = speakerAvatarHtml($s) . '<span class="min-w-0"><span class="block font-semibold text-gray-900 dark:text-white leading-snug' . ($link ? ' group-hover:underline underline-offset-4 decoration-1' : '') . '">' . ex($s['name']) . '</span>'
        . ($s['affiliation'] !== '' ? '<span class="block text-sm text-gray-500 leading-snug mt-0.5 line-clamp-2">' . ex($s['affiliation']) . '</span>' : '') . '</span>';
    return $link ? '<a href="' . ex(speakerUrl($s['slug'])) . '" class="group flex items-center gap-4 min-w-0">' . $in . '</a>' : '<div class="flex items-center gap-4 min-w-0">' . $in . '</div>';
}

/** Who spoke at an event: from its talks, then its own speaker field. Each has 'page' => bool. */
function eventSpeakers(array $e, array $talks): array {
    $known = speakersAll(true); $out = [];
    foreach (array_merge(array_column($talks, 'speaker_name'), [$e['speaker_name'] ?? '']) as $field)
        foreach (speakerNames($field) as $slug => $name) {
            $s = $known[$slug] ?? null;
            // Someone without a page is still named, like on the slides themselves, but nothing more.
            $out[$slug] ??= $s && !$s['hidden'] ? $s + ['page' => true] : ['slug' => $slug, 'name' => $name, 'affiliation' => '', 'photo' => null, 'page' => false];
        }
    return array_values($out);
}

/** Keeps photo and bio when a name is corrected on a talk: the profile moves to the new address. */
function speakerRenamed(?string $old, ?string $new): void {
    $a = array_keys(speakerNames($old)); $b = array_keys(speakerNames($new));
    $gone = array_values(array_diff($a, $b)); $come = array_values(array_diff($b, $a));
    if (count($gone) !== 1 || count($come) !== 1) return;
    try {
        foreach (db()->query('SELECT speaker_name FROM talks UNION SELECT speaker_name FROM events')->fetchAll(PDO::FETCH_COLUMN) as $f) if (isset(speakerNames($f)[$gone[0]])) return;   // still used elsewhere
        db()->prepare('UPDATE IGNORE speakers SET slug = ? WHERE slug = ?')->execute([$come[0], $gone[0]]);
    } catch (Throwable $e) { error_log('speaker rename: ' . $e->getMessage()); }
}

// ── Event photos (Admin → Events → Photos) ─────────────────

function eventPhotos(int $eventId): array {
    try { $s = db()->prepare('SELECT * FROM event_photos WHERE event_id = ? ORDER BY id'); $s->execute([$eventId]); return $s->fetchAll(); }
    catch (Throwable $e) { return []; }
}
function eventPhotoUrl(array $p, bool $thumb = false): string {
    return UPLOADS_URL . '/events/' . ($thumb ? 't-' : '') . rawurlencode($p['file']);
}
/** Re-saves an uploaded picture as a JPEG (which drops camera and location data) plus a small one for the grid. */
function eventPhotoAdd(int $eventId, string $tmp): ?int {
    $im = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string)file_get_contents($tmp)) : false;
    if (!$im) return null;
    $dir = UPLOADS_PATH . '/events'; if (!is_dir($dir)) mkdir($dir, 0755, true);
    $fit = fn($max) => max(imagesx($im), imagesy($im)) > $max ? (imagesx($im) >= imagesy($im) ? imagescale($im, $max) : imagescale($im, (int)round(imagesx($im) * $max / imagesy($im)), $max)) : $im;
    $file = 'photo-' . generateUuid() . '.jpg'; $big = $fit(1800);
    if (!imagejpeg($big, "$dir/$file", 84) || !imagejpeg($fit(720), "$dir/t-$file", 80)) return null;
    db()->prepare('INSERT INTO event_photos (event_id, file, width, height) VALUES (?,?,?,?)')->execute([$eventId, $file, imagesx($big), imagesy($big)]);
    return (int)db()->lastInsertId();
}
/** One photo, or with $photoId = 0 every photo of the event. */
function eventPhotosDelete(int $eventId, int $photoId = 0): void {
    foreach (eventPhotos($eventId) as $p) {
        if ($photoId && (int)$p['id'] !== $photoId) continue;
        foreach (['', 't-'] as $pre) @unlink(UPLOADS_PATH . '/events/' . $pre . basename($p['file']));
        db()->prepare('DELETE FROM event_photos WHERE id = ?')->execute([$p['id']]);
    }
}
