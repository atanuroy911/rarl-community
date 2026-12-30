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

// Leave the seeded data as it was.
$pdo->exec("UPDATE talks SET title = 'CI Swarm Robotics', slug = 'ci-swarm-robotics', file_hash = NULL, blog_post_id = NULL, blog_post_url = NULL WHERE id = 1");
$pdo->exec("DELETE FROM settings WHERE `key` = 'blog_share'"); $pdo->exec("DELETE FROM announcements WHERE title = 'CI dup notice'");
echo $bad ? "Feature checks FAILED ({$bad}).\n" : "All feature checks passed.\n";
exit($bad ? 1 : 0);
