<?php
/**
 * RARL — "have we posted this already?"
 * Compares something about to be posted with what is on the site. It only ever
 * warns: admin/duplicates.php feeds the notice and question that
 * assets/duplicates.js shows in the admin forms.
 */

/** Lower-case words only: no punctuation, no "Slides:" / "New event:" lead-in, no "(copy)". */
function dupText(string $s): string {
    $s = mb_strtolower(html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'));
    $s = preg_replace(['/^\s*(slides from|slides|new event|announcement|update)\s*:?\s+/u', '/\(copy\)/u'], ' ', $s) ?? $s;
    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s);
}

/** Same text, or nearly: a typo, another word order, one word more. "Webinar 3" and "Webinar 4" are different. */
function dupSimilar(string $a, string $b): bool {
    $a = dupText($a); $b = dupText($b);
    if ($a === '' || $b === '') return false;
    if ($a === $b) return true;
    $wa = array_unique(explode(' ', $a)); $wb = array_unique(explode(' ', $b));
    $num = function (array $w): array { $n = array_values(preg_grep('/\d/', $w)); sort($n); return $n; };
    if ($num($wa) !== $num($wb) || min(count($wa), count($wb)) < 2) return false;
    if (2 * count(array_intersect($wa, $wb)) / (count($wa) + count($wb)) >= 0.85) return true;
    if (max(strlen($a), strlen($b)) > 300) return false;   // long texts: words are enough, and this part is slow
    similar_text($a, $b, $pct);
    return $pct >= 90;
}

/** A link without the parts that don't change where it goes. */
function dupUrl(string $u): string {
    $u = trim(html_entity_decode($u, ENT_QUOTES, 'UTF-8'));
    if ($u === '') return '';
    if ((str_contains($u, 'youtu')) && ($y = youtubeId($u))) return "youtube:$y";
    $u = preg_replace(['~^https?://(www\.)?~i', '~#.*$~', '~([?&])(utm_\w+|fbclid|gclid)=[^&]*~i'], ['', '', '$1'], $u) ?? $u;
    $u = rtrim(preg_replace('~([?&])&+~', '$1', $u) ?? $u, '/?&');
    [$host, $rest] = array_pad(explode('/', $u, 2), 2, '');
    return strtolower($host) . ($rest !== '' ? '/' . $rest : '');
}

/**
 * What on the site looks like $d. $kind: event, announcement, post, talk, video, resource, publication.
 * $d (any may be missing): title, body, url, date, speaker, hash, doi. $id: the item itself, when editing.
 * Returns [['title','where','date','link','why'], …], the most certain first, at most 5.
 */
function findDuplicates(string $kind, array $d, int $id = 0): array {
    $title = (string)($d['title'] ?? ''); $body = (string)($d['body'] ?? ''); $url = dupUrl((string)($d['url'] ?? ''));
    $out = [];
    $hit = function (int $rank, string $t, string $where, ?string $date, string $link, string $why) use (&$out) {
        $t = trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8'));
        $out[] = ['rank' => $rank, 'title' => mb_strlen($t) > 90 ? mb_substr($t, 0, 88) . '…' : $t, 'where' => $where, 'date' => $date ? date('d M Y', strtotime($date)) : '', 'link' => $link, 'why' => $why];
    };
    $rows = fn(string $sql, array $a = []) => (function () use ($sql, $a) { $s = db()->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
    $longBody = fn(string $s) => substr_count(dupText($s), ' ') >= 5;   // short messages are alike by chance

    switch ($kind) {
        case 'announcement':
        case 'post':
            $own = $kind === 'announcement' ? $id : 0;
            foreach ($rows('SELECT id, title, content, link_url, is_published, created_at FROM announcements WHERE id <> ? ORDER BY created_at DESC LIMIT 1000', [$own]) as $r) {
                $why = $title !== '' && dupSimilar($title, $r['title']) ? 'Same title'
                     : ($longBody($body) && dupSimilar($body, $r['content']) ? 'Same message'
                     : ($url !== '' && $url === dupUrl((string)$r['link_url']) && strtotime($r['created_at']) > time() - 30 * 86400 ? 'Same link, posted in the last 30 days' : ''));
                if ($why) $hit($why === 'Same title' ? 0 : 1, $r['title'], $r['is_published'] ? 'Announcements' : 'Announcements (draft)', $r['created_at'], 'community.php?tab=announcements&edit=' . (int)$r['id'], $why);
            }
            if ($longBody($body)) foreach ($rows('SELECT id, body, created_at FROM community_posts WHERE id <> ? ORDER BY created_at DESC LIMIT 1000', [$kind === 'post' ? $id : 0]) as $r)
                if (dupSimilar($body, $r['body'])) $hit(1, $r['body'], 'Team updates', $r['created_at'], 'community.php?tab=moderation', 'Same message');
            break;

        case 'event':
            $date = strtotime((string)($d['date'] ?? '')) ?: 0;
            foreach ($rows('SELECT id, title, event_date, is_active FROM events WHERE id <> ? ORDER BY id DESC LIMIT 1000', [$id]) as $r) {
                if (!dupSimilar($title, $r['title'])) continue;
                $gap = $date && $r['event_date'] ? abs($date - strtotime($r['event_date'])) / 86400 : 0;
                if ($gap > 14) continue;   // a yearly or monthly series, not a duplicate
                $hit($gap < 1 ? 0 : 1, $r['title'], $r['is_active'] ? 'Events' : 'Events (hidden)', $r['event_date'], 'events.php?tab=' . ($r['is_active'] ? 'all' : 'hidden') . '&edit=' . (int)$r['id'], $gap < 1 ? 'Same event title' . ($date && $r['event_date'] ? ' and date' : '') : 'Same title, a few days apart');
            }
            break;

        case 'talk':
            if (!talksReady()) break;
            $hash = (string)($d['hash'] ?? ''); $who = (string)($d['speaker'] ?? '');
            foreach ($rows('SELECT * FROM talks WHERE id <> ? ORDER BY id DESC LIMIT 2000', [$id]) as $r) {
                $sameFile = $hash !== '' && $hash === ($r['file_hash'] ?? '');
                $sameWho = dupText($who) === '' || dupText((string)$r['speaker_name']) === '' || dupSimilar($who, (string)$r['speaker_name']);
                if ($sameFile || ($sameWho && dupSimilar($title, $r['title']))) $hit($sameFile ? 0 : 1, $r['title'], $r['is_published'] ? 'Talks & slides' : 'Talks & slides (hidden)', $r['created_at'], '../' . talkUrl($r, false), $sameFile ? 'The same PDF' : 'Same title');
            }
            break;

        case 'video':
            $yt = youtubeId((string)($d['url'] ?? ''));
            foreach ($rows('SELECT id, title, youtube_id, created_at FROM videos WHERE id <> ? ORDER BY id DESC LIMIT 1000', [$id]) as $r) {
                $same = $yt && $yt === $r['youtube_id'];
                if ($same || dupSimilar($title, $r['title'])) $hit($same ? 0 : 1, $r['title'], 'Videos', $r['created_at'], 'https://youtu.be/' . $r['youtube_id'], $same ? 'The same video' : 'Same title');
            }
            break;

        case 'resource':
            foreach ($rows('SELECT r.id, r.title, r.url, r.created_at, c.name FROM resources r LEFT JOIN resource_categories c ON c.id = r.category_id WHERE r.id <> ? ORDER BY r.id DESC LIMIT 2000', [$id]) as $r) {
                $same = $url !== '' && $url === dupUrl($r['url']);
                if ($same || dupSimilar($title, $r['title'])) $hit($same ? 0 : 1, $r['title'], 'Resources' . ($r['name'] ? ', ' . html_entity_decode($r['name'], ENT_QUOTES) : ''), $r['created_at'], $r['url'], $same ? 'The same link' : 'Same title');
            }
            break;

        case 'publication':
            $doi = fn(?string $s) => strtolower(preg_replace('~^(https?://(dx\.)?doi\.org/|doi:\s*)~i', '', trim(html_entity_decode((string)$s, ENT_QUOTES))));
            $my = $doi($d['doi'] ?? '');
            foreach ($rows("SELECT id, title, url, doi, status, created_at FROM publications WHERE id <> ? AND status <> 'rejected' ORDER BY id DESC LIMIT 2000", [$id]) as $r) {
                $same = ($my !== '' && $my === $doi($r['doi'])) || ($url !== '' && $url === dupUrl($r['url']));
                if ($same || dupSimilar($title, $r['title'])) $hit($same ? 0 : 1, $r['title'], $r['status'] === 'approved' ? 'Research' : 'Research (waiting)', $r['created_at'], $r['status'] === 'approved' ? '../publications.php?id=' . (int)$r['id'] : 'publications.php', $same ? 'The same link or DOI' : 'Same title');
            }
            break;
    }
    usort($out, fn($a, $b) => $a['rank'] <=> $b['rank']);
    return array_slice($out, 0, 5);
}
