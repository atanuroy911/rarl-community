<?php
/**
 * RARL Admin — answers assets/duplicates.js: does the form being filled in look
 * like something already posted? Takes the form's own fields plus dup_kind.
 */
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !adminCsrfOk()) { http_response_code(403); exit('{"matches":[]}'); }
session_write_close();

// Which form fields hold what, per kind of post.
$map = [
    'event'        => ['title' => 'ev_title', 'date' => 'ev_date', 'id' => 'ev_id'],
    'announcement' => ['title' => 'ann_title', 'body' => 'ann_content', 'url' => 'ann_link_url', 'id' => 'ann_id'],
    'post'         => ['body' => 'post_body'],
    'talk'         => ['title' => 'title', 'speaker' => 'speaker_name', 'hash' => 'file_hash', 'id' => 'id'],
    'video'        => ['title' => 'title', 'url' => 'url', 'id' => 'id'],
    'resource'     => ['title' => 'res_title', 'url' => 'res_url', 'id' => 'res_id'],
];
$kind = (string)($_POST['dup_kind'] ?? '');
if (!isset($map[$kind])) { http_response_code(400); exit('{"matches":[]}'); }
$d = array_map(fn($f) => is_string($_POST[$f] ?? null) ? $_POST[$f] : '', $map[$kind]);
echo json_encode(['matches' => findDuplicates($kind, $d, (int)($d['id'] ?? 0))], JSON_INVALID_UTF8_SUBSTITUTE);
