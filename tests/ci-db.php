<?php
/**
 * CI: builds the database from database/schema.sql on an empty server, checks a
 * second sync changes nothing, and adds a test member for the smoke test.
 * Usage: php tests/ci-db.php   (DB_* environment variables point at an empty database)
 */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../functions.php';

$fail = function (string $msg) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); };

$r = dbSync();
if (!$r['ok']) $fail("first sync: {$r['error']}\n  at: {$r['sql']}");
echo "First sync: " . count($r['applied']) . " changes, {$r['seeded']} seed rows, {$r['ms']} ms\n";

$tables = count(schemaDesired());
$have = (int)db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'schema_migrations'")->fetchColumn();
if ($have !== $tables) $fail("expected $tables tables, found $have");

$r2 = dbSync();
if (!$r2['ok']) $fail("second sync: {$r2['error']}");
if ($r2['applied']) $fail("second sync was not a no-op: " . implode('; ', $r2['applied']));
if (pendingMigrations()) $fail('pending after sync: ' . implode('; ', pendingMigrations()));
echo "Second sync: no changes (idempotent)\n";

// A member to sign in with during the smoke test.
db()->prepare("INSERT INTO members (uuid, type, email, password_hash, full_name, status, email_verified_at, unsubscribe_token, member_code)
               VALUES (UUID(), 'individual', 'ci@example.com', ?, 'Ci Tester', 'active', NOW(), SHA2(UUID(), 256), 'RARL-CI-0001')")
    ->execute([password_hash('ci-password', PASSWORD_DEFAULT)]);
echo "Test member created\n";

// Events for the guest-registration smoke test (ids 1–3 on the empty database):
// 1 public online webinar, 2 link-only in-person workshop with one place, 3 members only.
$mk = function (array $e): int {
    $e += ['type' => 'webinar', 'event_time' => '15:00:00', 'end_time' => '16:30:00', 'timezone' => 'Europe/London',
           'event_date' => date('Y-m-d', strtotime('+10 days')), 'share_token' => eventNewShareToken()];
    $e += eventUtcColumns($e);
    db()->prepare('INSERT INTO events (' . implode(',', array_keys($e)) . ') VALUES (' . implode(',', array_fill(0, count($e), '?')) . ')')->execute(array_values($e));
    return (int)db()->lastInsertId();
};
$mk(['title' => 'CI Public Webinar', 'visibility' => 'public', 'online_url' => 'https://example.com/join', 'capacity' => 50]);
$mk(['title' => 'CI Link-only Workshop', 'type' => 'workshop', 'visibility' => 'unlisted', 'share_token' => 'c1c1c1c1c1c1c1c1c1c1c1c1', 'location' => 'CI Lab', 'capacity' => 1]);
$mk(['title' => 'CI Members Seminar', 'type' => 'seminar', 'visibility' => 'members_only']);
echo "Test events created\n";

// View-only talks: 1 public with a watermark, 2 members only, 3 hidden. Each has two drawn pages.
foreach ([['CI Swarm Robotics', 'public', 1], ['CI Members Talk', 'member', 1], ['CI Hidden Talk', 'public', 0]] as [$title, $access, $pub]) {
    $key = bin2hex(random_bytes(16));
    mkdir(talkDir($key), 0755, true);
    foreach ([1, 2] as $n) {
        $im = imagecreatetruecolor(1600, 900);
        imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 240));
        imagestring($im, 5, 60, 60, "$title, slide $n", imagecolorallocate($im, 30, 30, 30));
        imagejpeg($im, talkPagePath($key, $n), 88); imagejpeg(imagescale($im, 360), talkPagePath($key, $n, true), 80);
        if ($n === 1) imagejpeg(imagescale($im, 1000), talkDir($key) . '/cover.jpg', 84);
    }
    db()->prepare("INSERT INTO talks (slug, title, speaker_name, event_id, storage_key, page_count, access_level, is_published) VALUES (?,?,'Ci Speaker',1,?,2,?,?)")
        ->execute([talkUniqueSlug($title), $title, $key, $access, $pub]);
}
echo "Test talks created\n";
