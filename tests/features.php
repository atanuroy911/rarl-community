<?php
/**
 * CI: duplicate warnings and sharing talks on the blog, on the database made by
 * tests/ci-db.php. The blog is tests/mock-wordpress.php.
 */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../functions.php';
$bad = 0;
$ok = function (string $what, bool $pass) use (&$bad) { echo $pass ? "  ok   $what\n" : "  FAIL $what\n"; $bad += !$pass; };
$pdo = db();

echo "Duplicate rules\n";
foreach ([
    ['Swarm Robotics', 'swarm robotics!', true], ['Slides: R&amp;D in Robots', 'R&D in robots', true], ['Call for papers: RARL Symposium', 'Call for paper: RARL Symposium', true],
    ['Robotics Workshop (copy)', 'Robotics Workshop', true], ['Webinar 3: Robot vision', 'Webinar 4: Robot vision', false], ['Robot vision for farms', 'Robot vision for hospitals', false],
    ['রোবোটিক্স কর্মশালা', 'রোবোটিক্স কর্মশালা', true], ['', '', false], ['News', 'New', false],
] as [$a, $b, $same]) $ok("“{$a}” / “{$b}” " . ($same ? 'match' : 'differ'), dupSimilar($a, $b) === $same);
$ok('links: tracking and www ignored', dupUrl('https://www.Example.com/a/?utm_source=x') === dupUrl('http://example.com/a'));
$ok('links: other page differs', dupUrl('https://example.com/a?id=1') !== dupUrl('https://example.com/a?id=2'));
$ok('links: YouTube forms', dupUrl('https://youtu.be/dQw4w9WgXcQ?t=3') === dupUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));

echo "Duplicate lookups\n";
$day = date('Y-m-d', strtotime('+10 days'));
$n = fn(string $k, array $d, int $id = 0) => count(findDuplicates($k, $d, $id));
$ok('event: same title and date', $n('event', ['title' => 'CI public webinar', 'date' => $day]) === 1);
$ok('event: same title next year is a series', $n('event', ['title' => 'CI Public Webinar', 'date' => date('Y-m-d', strtotime('+1 year'))]) === 0);
$ok('event: never matches itself', $n('event', ['title' => 'CI Public Webinar', 'date' => $day], 1) === 0);
$pdo->exec("UPDATE talks SET file_hash = REPEAT('a', 64) WHERE id = 1");
$ok('talk: same PDF, other name', (findDuplicates('talk', ['title' => 'Something else', 'hash' => str_repeat('a', 64)])[0]['why'] ?? '') === 'The same PDF');
$ok('talk: same title, other speaker', $n('talk', ['title' => 'CI Swarm Robotics', 'speaker' => 'Another Person']) === 0);
$pdo->exec("INSERT INTO announcements (title, content, type) VALUES ('CI dup notice', 'We are looking for two volunteers to help at the summer robotics school', 'general')");
$ok('announcement: same title', $n('announcement', ['title' => 'CI Dup Notice', 'body' => 'x']) === 1);
$ok('team update repeating an announcement', $n('post', ['body' => 'We are looking for two volunteers to help at the summer robotics school!']) === 1);
$ok('new text is quiet', $n('post', ['body' => 'A completely new message about the drone lab opening next week']) === 0);
foreach (['video' => ['title' => 'q', 'url' => 'https://youtu.be/dQw4w9WgXcQ'], 'resource' => ['title' => 'q', 'url' => 'https://example.com/none'], 'publication' => ['title' => 'q', 'doi' => '10.1/x']] as $k => $d) $ok("{$k}: query runs", is_array(findDuplicates($k, $d)));

echo "Blog sharing\n";
$state = tempnam(sys_get_temp_dir(), 'wp'); $port = (int)(getenv('MOCK_WP_PORT') ?: 8199);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/mock-wordpress.php'], [1 => ['file', $state . '.log', 'w'], 2 => ['file', $state . '.log', 'a']], $pipes, null, ['MOCK_WP_STATE' => $state] + getenv());
register_shutdown_function(function () use ($proc, $state) { proc_terminate($proc); @unlink($state); @unlink($state . '.log'); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$wp = "http://127.0.0.1:{$port}";
$error = function (callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
$talk = function (int $id) use ($pdo) { $s = $pdo->prepare(TALK_SELECT . ' WHERE t.id = ?'); $s->execute([$id]); return $s->fetch(); };
$posts = fn() => json_decode(file_get_contents($state), true)['posts'] ?? [];
$ok('not connected: nothing happens', blogShareTalks([$talk(1)]) === null);
$ok('plain http is refused', str_contains($error(fn() => blogConnect('http://rarl-lab.com', 'editor', 'abcdefgh')), 'https'));
$ok('wrong password is explained', str_contains($error(fn() => blogConnect($wp, 'editor', 'wrong')), 'refused the sign-in'));
$ok('an account that would strip the viewer is refused', str_contains($error(fn() => blogConnect($wp, 'author', 'abcdefgh')), 'Editor or Administrator'));
$ok('connects, password spaces ignored', $error(fn() => blogConnect($wp, 'editor', 'abcd efgh')) === '');
$ok('password is not stored readable', !str_contains(setting('blog_share'), 'abcdefgh') && blogConfig()['pass'] === 'abcdefgh');
$ok('members-only and hidden talks stay off the blog', blogShareTalks([$talk(2), $talk(3)]) === null && !$posts());
$r = blogShareTalks([$talk(1), $talk(2)]); $p = $posts()[0] ?? [];
$ok('posted once, published, in News, with a picture', $r && !$r['existing'] && count($posts()) === 1 && $p['status'] === 'publish' && $p['categories'] === [47] && $p['featured_media'] === 901);
$ok('the post holds the viewer of the public talk only', substr_count($p['content'], '<iframe') === 1 && str_contains($p['content'], 'embed.php?s=ci-swarm-robotics') && !str_contains($p['content'], 'Members'));
$ok('remembered, and not posted again', $talk(1)['blog_post_url'] === $r['url'] && blogShareTalks([$talk(1)], true) === null);
$pdo->exec('UPDATE talks SET blog_post_id = NULL, blog_post_url = NULL WHERE id = 1');
$ok('finds its own earlier post', blogShareTalks([$talk(1)], true)['existing'] === true && count($posts()) === 1);
$pdo->exec("UPDATE talks SET blog_post_id = NULL, blog_post_url = NULL, slug = 'other-address' WHERE id = 1");
$ok('a similar post on the blog stops the automatic one', !empty(blogShareTalks([$talk(1)])['similar']) && count($posts()) === 1);
$ok('and can be posted by hand', blogShareTalks([$talk(1)], true)['existing'] === false && count($posts()) === 2);
$pdo->exec("UPDATE talks SET blog_post_id = NULL, title = 'Lost Answer', slug = 'lost-answer' WHERE id = 1");
$ok('blog error is reported', $error(fn() => blogShareTalks([$talk(1)])) === 'Gateway timeout');
$ok('retry after a lost answer makes no second post', blogShareTalks([$talk(1)])['existing'] === true && count($posts()) === 3);

// Posts about an event lose their pin when it ends, and only then.
$ev = $pdo->prepare("INSERT INTO events (title, event_date, is_active) VALUES (?, ?, 0)"); $evs = [];
foreach (['CI Pin Past' => '-3 days', 'CI Pin Next' => '+3 days'] as $title => $when) { $ev->execute([$title, date('Y-m-d', strtotime($when))]); $evs[] = (int)$pdo->lastInsertId(); }
$post = $pdo->prepare("INSERT INTO announcements (title, content, type, is_pinned, event_id) VALUES (?, ?, 'event', 1, ?)");
$pinned = fn(string $t) => (int)$pdo->query("SELECT is_pinned FROM announcements WHERE title = " . $pdo->quote($t))->fetchColumn();
$post->execute(['New event: CI Pin Past', 'x', $evs[0]]); $post->execute(['New event: CI Pin Next', 'x', $evs[1]]); $post->execute(['New event: CI Pin Free', 'x', null]);
unpinPastEventPosts();
$ok('a finished event is unpinned', $pinned('New event: CI Pin Past') === 0);
$ok('an upcoming event stays pinned', $pinned('New event: CI Pin Next') === 1);
$ok('a post pinned by hand stays pinned', $pinned('New event: CI Pin Free') === 1);
$pdo->exec("UPDATE announcements SET is_pinned = 1 WHERE title = 'New event: CI Pin Past'"); unpinPastEventPosts();
$ok('pinning it again by hand sticks', $pinned('New event: CI Pin Past') === 1);
// The one-off change: posts from before the link existed.
$pdo->exec("UPDATE announcements SET event_id = NULL, is_pinned = 1 WHERE title LIKE 'New event: CI Pin%'");
$pdo->exec("UPDATE announcements SET title = 'New event: CI Pin Renamed', content = 'Fri, 09 Oct 2020. See details' WHERE title = 'New event: CI Pin Free'");
(require __DIR__ . '/../database/changes.php')['2026-12-30 updates: link event posts to their events']($pdo);
$ok('older posts: past unpinned, renamed event by its date, upcoming kept', [$pinned('New event: CI Pin Past'), $pinned('New event: CI Pin Renamed'), $pinned('New event: CI Pin Next')] === [0, 0, 1]);
$pdo->exec("DELETE FROM announcements WHERE title LIKE 'New event: CI Pin%'"); $pdo->exec("DELETE FROM events WHERE title LIKE 'CI Pin%'");

echo "Speakers\n";
foreach ([['Prof Hélio Lemes Costa PhD', 'helio-lemes-costa'], ['Dr. Şükrü Ünal, Ph.D.', 'sukru-unal'], ['Md. Rahim', 'md-rahim'], ['প্রফেসর রহিম', 'প্রফেসর-রহিম'], ['Prof.', ''], ['TBA', ''], ['O&#039;Neil Smith', 'o-neil-smith']] as [$a, $b])
    $ok("address of “{$a}”", speakerSlug($a) === $b);
foreach ([['Hanie Golshadi, Dr. Somaye Akbari', ['hanie-golshadi', 'somaye-akbari']], ['Dr Ali Reza and Prof Jane Doe', ['ali-reza', 'jane-doe']], ['Costa, Hélio', ['costa-helio']],
    ['Khadijeh Mahmoodi, PhD', ['khadijeh-mahmoodi']], ['Arvind Shaligram, University of Pune', ['arvind-shaligram']], ['Alexander Anderson', ['alexander-anderson']], ['', []], ['N/A', []]] as [$a, $b])
    $ok("people in “{$a}”", array_map('strval', array_keys(speakerNames($a))) === $b);
$pdo->exec("INSERT INTO speakers (slug, bio) VALUES ('ci-speaker', 'About &amp; more')");
$s = speakersAll()['ci-speaker'] ?? [];
$ok('a speaker comes from the published talks', count($s['talks'] ?? []) === 2 && $s['bio'] === 'About & more');
$ok('names link to their page', speakerLinksHtml('Ci Speaker, Nobody &lt;b&gt;') === '<a href="speaker.php?s=ci-speaker" class="underline underline-offset-4 decoration-gray-300 hover:decoration-current">Ci Speaker</a>, Nobody &lt;b&gt;');
$keep = fn() => $pdo->query('SELECT GROUP_CONCAT(slug) FROM speakers')->fetchColumn();
speakerRenamed('Ci Speaker', 'Cia Speaker');
$ok('a profile stays while the old name is in use', $keep() === 'ci-speaker');
$pdo->exec("UPDATE talks SET speaker_name = 'Cia Speaker'"); speakerRenamed('Ci Speaker', 'Dr Cia Speaker');
$ok('and moves with a corrected name', $keep() === 'cia-speaker');
$pdo->exec("UPDATE talks SET speaker_name = 'Ci Speaker'"); $pdo->exec('DELETE FROM speakers');

echo "Event photos\n";
$im = imagecreatetruecolor(2400, 1200); $f = tempnam(sys_get_temp_dir(), 'ph'); imagepng($im, $f);
$ok('a photo is saved in two sizes', eventPhotoAdd(1, $f) > 0 && ($p = eventPhotos(1)[0]) && [(int)$p['width'], (int)$p['height']] === [1800, 900] && getimagesize(UPLOADS_PATH . '/events/t-' . $p['file'])[0] === 720);
file_put_contents($f, '<?php echo 1;'); $ok('something else is refused', eventPhotoAdd(1, $f) === null && count(eventPhotos(1)) === 1);
eventPhotosDelete(1); $ok('and removed with its files', !eventPhotos(1) && !is_file(UPLOADS_PATH . '/events/' . $p['file'])); unlink($f);

echo "Nightly backup\n";
$dir = backupDir(); $had = array_column(backupList(), 'name'); $was = setting('backup_nightly', '');
$ok('a copy is made', backupRun() && ($new = array_values(array_diff(array_column(backupList(), 'name'), $had))) && count($new) === 1 && backupState()['ok'] >= time() - 60);
$sql = (string)gzdecode(file_get_contents("$dir/{$new[0]}"));
$ok('it holds the whole database', substr_count($sql, 'CREATE TABLE') === count($pdo->query('SHOW TABLES')->fetchAll()) && str_contains($sql, 'ci@example.com') && str_contains($sql, '-- End of backup'));
$n = count(backupList()); backupNightly();
$ok('only one a night', count(backupList()) === $n);
file_put_contents("$dir/cut.gz", gzencode(substr($sql, 0, 5000))); $ok('a cut-off copy is noticed', !backupComplete("$dir/cut.gz") && backupComplete("$dir/{$new[0]}")); unlink("$dir/cut.gz");
$lock = fopen("$dir/.lock", 'c'); flock($lock, LOCK_EX); $ok('two never run at once', backupMake() === null); fclose($lock);
$fake = []; for ($i = 1; $i <= BACKUP_KEEP + 2; $i++) touch($fake[] = sprintf('%s/db-2001-01-%02d-000000-%s.sql.gz', $dir, $i, str_repeat('0', 16)));
$made = backupMake(); $left = array_column(backupList(), 'name');
$ok('the oldest are removed', count($left) === BACKUP_KEEP && in_array($made, $left, true) && !is_file($fake[0]));
foreach ($fake as $f) @unlink($f);
foreach ([$new[0], $made] as $f) if (!in_array($f, $had, true)) @unlink("$dir/$f");
settingSet('backup_nightly', json_encode(['ok' => time() - 90000, 'error' => 'Disk full', 'since' => time() - 80000, 'try' => time()])); $ok('a failure is shown', backupTrouble() === 'Disk full');
settingSet('backup_nightly', json_encode(['ok' => time() - 3 * 86400])); $ok('and so is silence', str_starts_with((string)backupTrouble(), 'The last copy is from'));
settingSet('backup_nightly', $was);

echo "Thank-you email\n";
$pdo->exec("INSERT INTO events (title, type, visibility, event_date, event_time, timezone, starts_at_utc, is_active) VALUES ('CI Thanks &amp; more', 'webinar', 'public', CURDATE() - INTERVAL 3 DAY, '10:00:00', 'UTC', CURDATE() - INTERVAL 3 DAY, 1)");
$tid = (int)$pdo->lastInsertId(); $ev = $pdo->query("SELECT * FROM events WHERE id = $tid")->fetch();
$pdo->exec("INSERT INTO event_registrations (event_id, member_id, status) SELECT $tid, id, 'attended' FROM members WHERE email = 'ci@example.com'");
foreach ([['came@example.com', 'attended'], ['CI@example.com', 'attended'], ['away@example.com', 'no_show'], ['open@example.com', 'registered']] as [$m, $st])
    $pdo->prepare('INSERT INTO event_guest_registrations (event_id, full_name, email, status, token) VALUES (?,?,?,?,?)')->execute([$tid, 'Guest &lt;b&gt;', $m, $st, bin2hex(random_bytes(16))]);
$pdo->exec("INSERT INTO certificates (uuid, certificate_no, event_id, recipient_name, recipient_email) VALUES (UUID(), 'CI-TH-1', $tid, 'Cert Only', 'cert@example.com')");
$who = array_keys(eventAttendees($tid)); sort($who);
$ok('goes to those who came or have a certificate, once each', $who === ['came@example.com', 'cert@example.com', 'ci@example.com']);
$ok('the dashboard asks for it', in_array($tid, array_map('intval', array_column(thanksDue(), 'id')), true));
$q = fn() => (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE batch_label LIKE 'Thank you: CI Thanks%'")->fetchColumn();
$ok('nothing is sent by itself', $q() === 0);
$ok('sent to each', thanksSend($ev, 'Note <i>') === 3 && $q() === 3);
$ok('never twice', thanksSend($ev, 'Note') === 0 && $q() === 3 && !in_array($tid, array_map('intval', array_column(thanksDue(), 'id')), true));
$pdo->exec("UPDATE event_guest_registrations SET status = 'attended' WHERE event_id = $tid AND email = 'open@example.com'");
$ok('someone marked later can still get it', array_keys(thanksWaiting($tid)) === ['open@example.com']);
[$sub, $html] = thanksEmail($ev, 'cert@example.com', 'Guest <b>', 'Note <i>');
$ok('the email', $sub === 'Thank you for joining CI Thanks & more' && str_contains($html, 'Guest &lt;b&gt;') && str_contains($html, 'Note &lt;i&gt;') && str_contains($html, 'verify.php?id='));
$pdo->exec("DELETE FROM email_queue WHERE batch_label LIKE 'Thank you: CI Thanks%'"); $pdo->exec("DELETE FROM certificates WHERE event_id = $tid");
foreach (['event_thanks', 'event_registrations', 'event_guest_registrations'] as $t) $pdo->exec("DELETE FROM $t WHERE event_id = $tid"); $pdo->exec("DELETE FROM events WHERE id = $tid");

// ── Membership activity ──
$cm = (int)$pdo->query("SELECT id FROM members WHERE email = 'ci@example.com'")->fetchColumn(); $r = standingRules();
$old = $pdo->query("SELECT created_at, standing, standing_changed_at, status FROM members WHERE id = $cm")->fetch();
$pdo->exec("UPDATE members SET created_at = NOW() - INTERVAL 2 YEAR, standing = 'good', standing_changed_at = NULL, status = 'active' WHERE id = $cm");
$base = standingMembers([$cm])[$cm];
$pdo->exec("INSERT INTO events (title, type, visibility, event_date, event_time, timezone, is_active) VALUES ('CI Activity', 'webinar', 'public', CURDATE() - INTERVAL 400 DAY, '10:00:00', 'UTC', 1)"); $aid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO event_registrations (event_id, member_id, status) VALUES ($aid, $cm, 'attended')");
$ok('an event before the period does not count', standingMembers([$cm])[$cm]['events'] == $base['events']);
$pdo->exec("UPDATE events SET event_date = CURDATE() - INTERVAL 5 DAY WHERE id = $aid"); $s = standingMembers([$cm])[$cm];
$ok('one recent event is enough', $s['events'] == $base['events'] + 1 && $s['meets'] && standingNextAction($s, $r) === null);
$ok('an event clears a reminder', standingNextAction(['standing' => 'warned_1'] + $s, $r) === 'recover');
$none = ['events' => 0, 'papers' => 0, 'meets' => false] + $s;
$ok('neither event nor paper: a reminder is due', standingNextAction($none, $r) === 'warn_1');
foreach (['warn_1', 'warn_2', 'lapse'] as $a) standingEmail($none, $a, $r, 'ci-standing');
$mails = $pdo->query("SELECT * FROM email_queue WHERE batch_label = 'Membership standing' ORDER BY id DESC LIMIT 3")->fetchAll();
$ok('the emails mention no points', count($mails) === 3 && !preg_match('/\bpoints?\b|\bpts?\b|LinkedIn/i', strip_tags(json_encode($mails))));
$pdo->exec("DELETE FROM email_queue WHERE batch_label = 'Membership standing'"); $pdo->exec("DELETE FROM event_registrations WHERE event_id = $aid"); $pdo->exec("DELETE FROM events WHERE id = $aid");
$pdo->prepare("UPDATE members SET created_at = ?, standing = ?, standing_changed_at = ?, status = ? WHERE id = ?")->execute([...array_values($old), $cm]);

// Leave the seeded data as it was.
$pdo->exec("UPDATE talks SET title = 'CI Swarm Robotics', slug = 'ci-swarm-robotics', file_hash = NULL, blog_post_id = NULL, blog_post_url = NULL WHERE id = 1");
$pdo->exec("DELETE FROM settings WHERE `key` = 'blog_share'"); $pdo->exec("DELETE FROM announcements WHERE title = 'CI dup notice'");
echo $bad ? "Feature checks FAILED ({$bad}).\n" : "All feature checks passed.\n";
exit($bad ? 1 : 0);
