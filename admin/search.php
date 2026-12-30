<?php
/**
 * RARL Admin: what the "Jump to" box finds besides pages (admin/layout.php).
 * GET ?q= → {"items": [{group, label, sub, icon, href}]}
 */
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$items = [];
if (mb_strlen($q) >= 2) {
    $like = '%' . addcslashes($q, '\\%_') . '%';
    $text = fn($s) => html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5);   // names are stored escaped; the box shows plain text
    // One table that is missing or fails must not empty the whole list.
    $find = function (string $sql, int $n, callable $row) use (&$items, $like) {
        try { $st = db()->prepare($sql); $st->execute(array_fill(0, $n, $like)); foreach ($st as $r) $items[] = $row($r); }
        catch (Throwable $e) { error_log('admin search: ' . $e->getMessage()); }
    };
    $find("SELECT id, type, full_name, lab_name, email, institution, status FROM members
           WHERE full_name LIKE ? OR lab_name LIKE ? OR email LIKE ? OR member_code LIKE ? ORDER BY status = 'active' DESC, full_name LIMIT 6", 4,
        fn($m) => ['group' => 'Members', 'icon' => 'fa-solid fa-user', 'href' => 'member-edit.php?id=' . (int)$m['id'],
                   'label' => $text($m['type'] === 'lab' ? ($m['lab_name'] ?: $m['full_name']) : $m['full_name']),
                   'sub' => $text($m['email']) . ($m['status'] !== 'active' ? ' · ' . $m['status'] : '')]);
    $find('SELECT id, title, event_date FROM events WHERE title LIKE ? ORDER BY event_date DESC LIMIT 5', 1,
        fn($e) => ['group' => 'Events', 'icon' => 'fa-solid fa-calendar-days', 'href' => 'event-registrations.php?event=' . (int)$e['id'],
                   'label' => $text($e['title']), 'sub' => $e['event_date'] ? date('j M Y', strtotime($e['event_date'])) : '']);
    $find('SELECT slug, title, speaker_name, is_published FROM talks WHERE title LIKE ? OR speaker_name LIKE ? ORDER BY id DESC LIMIT 5', 2,
        fn($t) => ['group' => 'Slides', 'icon' => 'fa-solid fa-person-chalkboard', 'href' => $t['is_published'] ? '../talk.php?s=' . rawurlencode($t['slug']) : 'talks.php',
                   'label' => $text($t['title']), 'sub' => $text($t['speaker_name']) . ($t['is_published'] ? '' : ' · hidden')]);
}
if (mb_strlen($q) >= 2) {
    $want = speakerSlug($q); $n = 0;
    foreach (speakersAll(true) as $s)
        if ($want !== '' && str_contains($s['slug'], $want) && $n++ < 4) $items[] = ['group' => 'Speakers', 'icon' => 'fa-solid fa-microphone-lines', 'href' => 'speakers.php?edit=' . rawurlencode($s['slug']), 'label' => $s['name'], 'sub' => $s['affiliation']];
}
echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
