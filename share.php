<?php
/**
 * RARL — Share RARL content on LinkedIn.
 * Opens LinkedIn's share dialog for an event, video or publication.
 */
require_once __DIR__ . '/functions.php';

$type = $_GET['type'] ?? '';
$id   = (int)($_GET['id'] ?? 0);
$targets = [
    // Link-only events are private: they are never posted publicly.
    'event'       => ["SELECT id FROM events WHERE id = ? AND is_active = 1 AND visibility <> 'unlisted'", '/events.php?event='],
    'video'       => ['SELECT id FROM videos WHERE id = ?', '/videos.php?v='],
    'publication' => ["SELECT id FROM publications WHERE id = ? AND status = 'approved'", '/publications.php?id='],
];
if (!isset($targets[$type]) || !$id) redirect('index.php');
try {
    $st = db()->prepare($targets[$type][0]);
    $st->execute([$id]);
    if (!$st->fetchColumn()) redirect('index.php');
} catch (Throwable $e) {
    redirect('index.php');
}

$url = rtrim(SITE_URL, '/') . $targets[$type][1] . $id;
header('Location: https://www.linkedin.com/sharing/share-offsite/?url=' . rawurlencode($url), true, 302);
exit;
