<?php
/**
 * RARL — Resources: view-only talks and slides, webinar recordings, and curated
 * links by topic.
 *   resources.php                      everything at a glance
 *   resources.php?view=talks[&event=]  every talk, optionally from one event
 *   resources.php?cat=<slug>           one topic
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }

$pdo = db();
$isActiveMember = signedInActiveMemberId() > 0;
$plain = fn($v) => html_entity_decode((string)$v, ENT_QUOTES);

$categories = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM resources r WHERE r.category_id = c.id)' . (talksReady() ? ' + (SELECT COUNT(*) FROM talks t WHERE t.category_id = c.id AND t.is_published = 1)' : '') . ' AS items
    FROM resource_categories c WHERE c.is_published = 1 ORDER BY c.display_order')->fetchAll();

$view = 'home'; $topic = null; $event = null; $talks = []; $links = []; $videos = [];
if (is_string($_GET['cat'] ?? null) && $_GET['cat'] !== '') {
    foreach ($categories as $c) if ($c['slug'] === $_GET['cat']) $topic = $c;
}
if ($topic) {
    $view = 'topic';
    $rs = $pdo->prepare('SELECT * FROM resources WHERE category_id = ? ORDER BY is_featured DESC, display_order ASC, id DESC');
    $rs->execute([$topic['id']]); $links = $rs->fetchAll();
    $talks = talksList(['category' => $topic['id']]);
} elseif (($_GET['view'] ?? '') === 'talks') {
    $view = 'talks';
    if (!empty($_GET['event'])) { $es = $pdo->prepare('SELECT id, title, event_date FROM events WHERE id = ?'); $es->execute([(int)$_GET['event']]); $event = $es->fetch() ?: null; }
    $talks = talksList($event ? ['event' => $event['id']] : []);
    if ($event && !$talks) { $event = null; $talks = talksList(); }   // nothing published for it: don't reveal the event
} else {
    $talks = talksList(['limit' => 7]);
    $videos = videosReady() ? $pdo->query('SELECT v.*, e.title AS event_title FROM videos v LEFT JOIN events e ON e.id = v.event_id WHERE v.is_published = 1 ORDER BY v.created_at DESC LIMIT 3')->fetchAll() : [];
}

$typeLabels = ['youtube_playlist' => 'YouTube playlist', 'youtube_video' => 'YouTube video', 'article' => 'Article', 'book' => 'Free book', 'tool' => 'Tool', 'course' => 'Course', 'other' => 'Link'];
$title = $topic ? $plain($topic['name']) : ($event ? $plain($event['title']) : ($view === 'talks' ? 'Talks & slides' : 'Resources'));
$lead  = $topic ? $plain($topic['description']) : ($event ? 'Slides from every talk' . ($event['event_date'] ? ', ' . date('j F Y', strtotime($event['event_date'])) : '') . '.'
       : ($view === 'talks' ? 'Presentations from RARL webinars and members. Read them right here.' : 'Slides from our webinars, recordings, and the courses, books and tools we recommend.'));

echo htmlHead($title, false, ['description' => $lead ?: 'Slides, recordings, courses, books and tools on robotics, AI and automation from the Robotics & Automation Research Lab (RARL).']
    + ($event && $talks ? ['image' => talkCoverUrl($talks[0], true)] : []));

$tab = fn(string $href, string $label, bool $on) => '<a href="' . $href . '"' . ($on ? ' aria-current="page"' : '') . '>' . $label . '</a>';
$head = fn(string $t, string $href = '', string $more = '') => '<div class="flex items-baseline justify-between gap-4 mb-5"><h2 class="font-heading text-xl text-gray-900 dark:text-white">' . $t . '</h2>' . ($href ? '<a href="' . $href . '" class="py-1 text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white underline underline-offset-4 decoration-gray-300">' . $more . '</a>' : '') . '</div>';
?>
<?= publicNav('resources') ?>
<section class="rarl-pagehead">
  <div class="max-w-6xl mx-auto px-4 sm:px-6">
    <?php if ($topic || $event): ?><a href="resources.php<?= $event ? '?view=talks' : '' ?>" class="inline-flex items-center gap-2 py-2 -mt-6 text-sm text-gray-500 hover:text-gray-900 dark:hover:text-white"><i class="fa-solid fa-arrow-left text-xs"></i> <?= $event ? 'Talks &amp; slides' : 'Resources' ?></a><?php endif; ?>
    <h1 class="font-heading text-3xl text-gray-900 dark:text-white"><?= ex($title) ?></h1>
    <?php if ($lead): ?><p class="mt-3 text-lg text-gray-600 dark:text-gray-400"><?= ex($lead) ?></p><?php endif; ?>
    <?php if (!$topic && !$event): ?>
    <nav class="rarl-tabs mt-7" aria-label="Resources"><?= $tab('resources.php', 'Overview', $view === 'home') . $tab('resources.php?view=talks', 'Talks &amp; slides', $view === 'talks') . $tab('videos.php', 'Recordings', false) . $tab('resources.php#topics', 'Topics', false) ?></nav>
    <?php endif; ?>
  </div>
</section>

<main class="max-w-6xl mx-auto px-4 sm:px-6 pt-10 pb-24">
<?php if ($view === 'home'): ?>

  <?php if ($talks): $lead = array_shift($talks); ?>
  <section>
    <?= $head('Latest talks', 'resources.php?view=talks', 'See all') ?>
    <a href="<?= ex(talkUrl($lead, false)) ?>" class="rarl-media grid md:!grid md:grid-cols-[1.6fr_1fr] gap-6 md:gap-10 md:items-center">
      <span class="rarl-media-cover"><img src="<?= ex(talkCoverUrl($lead)) ?>" alt="" draggable="false" class="object-cover object-top"/></span>
      <span class="block">
        <span class="block font-heading font-semibold text-2xl leading-snug text-gray-900 dark:text-white" style="text-wrap:balance"><?= ex($lead['title']) ?></span>
        <?php if ($lead['speaker_name']): ?><span class="block mt-3 text-gray-900 dark:text-white"><?= ex($lead['speaker_name']) ?><?php if ($lead['speaker_affiliation']): ?><span class="block text-sm text-gray-500"><?= ex($lead['speaker_affiliation']) ?></span><?php endif; ?></span><?php endif; ?>
        <?php if ($lead['description']): ?><span class="block mt-3 text-sm text-gray-600 dark:text-gray-400 line-clamp-3"><?= ex($lead['description']) ?></span><?php endif; ?>
        <span class="rarl-quiet mt-5"><?= $lead['access_level'] === 'member' && !$isActiveMember ? '<i class="fa-solid fa-lock text-sm"></i> For members' : 'Read the slides' ?></span>
      </span>
    </a>
    <?php if ($talks): ?><div class="mt-12 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-10"><?php foreach ($talks as $t) echo talkCardHtml($t); ?></div><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($videos): ?>
  <section class="<?= isset($lead['slug']) ? 'mt-20' : '' ?>">
    <?= $head('Recordings', 'videos.php', 'See all') ?>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-10">
      <?php foreach ($videos as $v): ?>
      <a href="videos.php?v=<?= (int)$v['id'] ?>" class="rarl-media"><span class="rarl-media-cover"><img src="<?= ex(youtubeThumb($v['youtube_id'])) ?>" alt="" loading="lazy" class="object-cover"/><span class="rarl-media-tag"><?= $v['access_level'] === 'member' ? '<i class="fa-solid fa-lock"></i> Members' : '<i class="fa-solid fa-play"></i> Video' ?></span></span>
        <span class="rarl-media-title block line-clamp-2"><?= ex($v['title']) ?></span><?php if ($v['event_title']): ?><span class="rarl-media-meta block"><?= ex($v['event_title']) ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <section id="topics" class="<?= isset($lead['slug']) || $videos ? 'mt-20' : '' ?> scroll-mt-24">
    <?= $head('Browse by topic') ?>
    <?php if (!$categories): ?><p class="text-gray-500">Topics are on their way.</p><?php endif; ?>
    <ul class="grid sm:grid-cols-2 gap-x-10 border-t border-gray-200 dark:border-gray-800">
      <?php foreach ($categories as $c): ?>
      <li class="border-b border-gray-200 dark:border-gray-800"><a href="resources.php?cat=<?= urlencode($c['slug']) ?>" class="group flex items-center gap-4 py-5">
        <span class="text-2xl w-9 text-center flex-shrink-0" aria-hidden="true"><?= $c['icon_emoji'] ?></span>
        <span class="flex-1 min-w-0"><span class="block font-semibold text-gray-900 dark:text-white group-hover:underline underline-offset-4"><?= ex($c['name']) ?></span><?php if ($c['description']): ?><span class="block text-sm text-gray-500 line-clamp-1"><?= ex($c['description']) ?></span><?php endif; ?></span>
        <span class="text-sm text-gray-500 whitespace-nowrap"><?= ($c['access_level'] ?? 'public') === 'member' ? '<i class="fa-solid fa-lock text-xs" title="Members only"></i> ' : '' ?><?= (int)$c['items'] ?: 'Soon' ?></span>
      </a></li>
      <?php endforeach; ?>
    </ul>
  </section>

  <?= journalPromoHtml('row', 'mt-24') ?>

<?php else: ?>

  <?php if ($talks): ?>
  <?php if ($topic && $links) echo $head('Talks'); ?>
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-10"><?php foreach ($talks as $t) echo talkCardHtml($t); ?></div>
  <?php endif; ?>

  <?php if ($links): ?>
  <section class="<?= $talks ? 'mt-16' : '' ?>">
    <?php if ($talks) echo $head('Reading, courses and tools'); ?>
    <ul class="max-w-3xl border-t border-gray-200 dark:border-gray-800">
      <?php foreach ($links as $r):
        $premium = ($r['access_level'] ?? 'public') === 'member' || ($topic['access_level'] ?? 'public') === 'member';
        $locked  = $premium && !$isActiveMember; ?>
      <li class="border-b border-gray-200 dark:border-gray-800">
        <a <?= $locked ? 'href="' . (empty($_SESSION['member_id']) ? 'register.php' : 'membership.php') . '"' : 'href="' . ex($r['url']) . '" target="_blank" rel="noopener"' ?> class="group flex items-start gap-5 py-5">
          <span class="flex-1 min-w-0">
            <span class="block font-semibold text-gray-900 dark:text-white group-hover:underline underline-offset-4"><?= ex($r['title']) ?></span>
            <?php if ($r['description']): ?><span class="block text-sm text-gray-600 dark:text-gray-400 mt-1"><?= ex($r['description']) ?></span><?php endif; ?>
            <span class="block text-sm text-gray-500 mt-1"><?= $typeLabels[$r['type']] ?? 'Link' ?><?= $r['is_featured'] ? ' · Recommended' : '' ?><?= $locked ? ' · Join free to open' : '' ?></span>
          </span>
          <i class="fa-solid <?= $locked ? 'fa-lock' : 'fa-arrow-up-right-from-square' ?> text-sm text-gray-400 mt-2" aria-hidden="true"></i>
        </a>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <?php if (!$talks && !$links): ?>
  <p class="text-gray-600 dark:text-gray-400"><?= $view === 'talks' ? 'The first talks will be published here soon.' : 'Nothing in this topic yet.' ?> <a href="resources.php" class="underline underline-offset-4">Back to Resources</a></p>
  <?php endif; ?>
<?php endif; ?>
</main>
<?= publicFooter() ?>
</body></html>
