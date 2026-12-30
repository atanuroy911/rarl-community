<?php
/** A tiny stand-in for the WordPress REST API, for tests/features.php. Run with: php -S 127.0.0.1:PORT tests/mock-wordpress.php */
if (PHP_SAPI !== 'cli-server') exit;
$file = getenv('MOCK_WP_STATE'); $db = json_decode((string)@file_get_contents($file), true) ?: ['posts' => [], 'media' => 0];
$say = function ($d, int $code = 200) use (&$db, $file): never { file_put_contents($file, json_encode($db)); http_response_code($code); header('Content-Type: application/json'); echo json_encode($d); exit; };
$path = str_replace('/wp-json/wp/v2/', '', (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$user = $_SERVER['PHP_AUTH_USER'] ?? '';
if (($_SERVER['PHP_AUTH_PW'] ?? '') !== 'abcdefgh') $say(['message' => 'no'], 401);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($path === 'users/me') $say(['id' => 1, 'capabilities' => ['publish_posts' => true, 'upload_files' => true] + ($user === 'editor' ? ['unfiltered_html' => true] : [])]);
if ($path === 'categories') $say([['id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized'], ['id' => 47, 'name' => 'News', 'slug' => 'news']]);
if ($path === 'media' && $post) { $db['media']++; $say(['id' => 900 + $db['media'], 'jpeg' => str_starts_with(file_get_contents('php://input'), "\xff\xd8\xff")], 201); }
if ($path === 'posts' && $post) {
    $p = json_decode(file_get_contents('php://input'), true);
    $p = ['id' => count($db['posts']) + 1, 'link' => 'https://blog.example/' . $p['slug'], 'title' => ['rendered' => htmlspecialchars($p['title'])]] + $p;
    $db['posts'][] = $p;
    if (str_contains($p['title']['rendered'], 'Lost Answer') && empty($db['lost'])) { $db['lost'] = 1; $say(['message' => 'Gateway timeout'], 504); }
    $say($p, 201);
}
if ($path === 'posts') $say(array_values(array_filter($db['posts'], fn($p) => isset($_GET['slug']) ? $p['slug'] === $_GET['slug'] : stripos($p['title']['rendered'], $_GET['search'] ?? '') !== false)));
$say(['message' => 'unknown'], 404);
