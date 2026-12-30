<?php
/**
 * RARL — speakers.
 *   speaker.php            everyone who has spoken at a RARL event
 *   speaker.php?s=<slug>   one speaker: photo, affiliation, about, talks, events
 * Where the data comes from: libs/Speakers.php.
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }

$all = speakersAll();
$slug = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';
$s = $slug !== '' ? ($all[$slug] ?? null) : null;

if ($slug !== '' && !$s) {
    http_response_code(404);
    echo htmlHead('Speaker not found', false, ['noindex' => true]) . publicNav('resources');
    echo '<main class="max-w-2xl mx-auto px-6 py-24 text-center"><h1 class="text-3xl font-bold">We can\'t find this speaker</h1><p class="text-gray-500 mt-3">The page may have moved or been taken down.</p><a href="speaker.php" class="rarl-cta mt-8">See all speakers</a></main>' . publicFooter() . '</body></html>';
    exit;
}

if (!$s) {
    echo htmlHead('Speakers', false, ['description' => 'The researchers and engineers who have spoken at webinars and workshops of the Robotics & Automation Research Lab (RARL), with their talks and slides.']);
    ?>
<?= publicNav('resources') ?>
<section class="rarl-pagehead">
  <div class="max-w-6xl mx-auto px-4 sm:px-6">
    <h1 class="font-heading text-3xl text-gray-900 dark:text-white">Speakers</h1>
    <p class="mt-3 text-lg text-gray-600 dark:text-gray-400">The people behind our webinars and workshops, and what they presented.</p>
    <?= resourceTabsHtml('speakers') ?>
  </div>
</section>
<main class="max-w-6xl mx-auto px-4 sm:px-6 pt-10 pb-24">
  <?php if ($all): ?>
  <ul class="grid sm:grid-cols-2 lg:grid-cols-3 gap-x-10 gap-y-9">
    <?php foreach ($all as $p): ?><li class="min-w-0"><?= speakerRowHtml($p) ?></li><?php endforeach; ?>
  </ul>
  <?php else: ?><p class="text-gray-600 dark:text-gray-400">Speakers appear here after the first talk is published.</p><?php endif; ?>
</main>
<?= publicFooter() ?>
</body></html>
<?php
    exit;
}

// Events they are named on that no talk below already shows.
$talkEvents = array_filter(array_column($s['talks'], 'event_id'));
$next = array_filter($s['events'], fn($e) => !eventIsPast($e));
$past = array_filter($s['events'], fn($e) => eventIsPast($e) && !in_array((int)$e['id'], array_map('intval', $talkEvents), true));
$url = speakerUrl($s['slug'], true);
$photo = speakerPhotoUrl($s, true);
$first = $s['talks'][0] ?? null;
$titles = array_map(fn($t) => html_entity_decode($t['title'], ENT_QUOTES), array_slice($s['talks'], 0, 2));
$links = array_filter(['LinkedIn' => ['fa-brands fa-linkedin', $s['linkedin_url']], 'Google Scholar' => ['fa-solid fa-graduation-cap', $s['scholar_url']], 'Website' => ['fa-solid fa-globe', $s['website_url']]], fn($l) => $l[1] !== '');

echo htmlHead($s['name'], false, [
    'description' => $s['bio'] ?: trim($s['name'] . ($s['affiliation'] ? ', ' . $s['affiliation'] : '') . '. ' . ($titles ? 'Talks at RARL: ' . implode('; ', $titles) . '.' : 'Speaker at the Robotics & Automation Research Lab (RARL).')),
    'image' => $photo ?: ($first ? talkCoverUrl($first, true) : null), 'type' => 'profile',
]);
echo '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'url' => $url, 'mainEntity' => array_filter([
    '@type' => 'Person', 'name' => $s['name'], 'url' => $url, 'image' => $photo, 'description' => $s['bio'] ?: null,
    'affiliation' => $s['affiliation'] ? ['@type' => 'Organization', 'name' => $s['affiliation']] : null,
    'sameAs' => array_values(array_column($links, 1)) ?: null,
])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';
$h2 = 'font-heading text-xl text-gray-900 dark:text-white mb-5';
$eventList = function (array $events) { ?>
  <ul class="divide-y divide-gray-200 dark:divide-gray-800 border-y border-gray-200 dark:border-gray-800">
    <?php foreach ($events as $e): ?><li><a href="<?= ex(eventUrl($e, false)) ?>" class="group flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-4"><span class="font-semibold text-gray-900 dark:text-white group-hover:underline underline-offset-4 decoration-1"><?= ex($e['title']) ?></span><span class="text-sm text-gray-500"><?= ex(eventWhenText($e)) ?></span></a></li><?php endforeach; ?>
  </ul><?php };
?>
<?= publicNav('resources') ?>
<main class="max-w-5xl mx-auto px-4 sm:px-6 pt-6 pb-24">
  <a href="speaker.php" class="inline-flex items-center gap-2 py-2 text-sm text-gray-500 hover:text-gray-900 dark:hover:text-white"><i class="fa-solid fa-arrow-left text-xs"></i> Speakers</a>

  <header class="mt-6 flex flex-col sm:flex-row gap-6 sm:gap-10 items-start">
    <?= speakerAvatarHtml($s, 'w-28 h-28 sm:w-40 sm:h-40 text-4xl sm:text-5xl') ?>
    <div class="min-w-0 sm:pt-3">
      <h1 class="font-heading text-3xl md:text-4xl text-gray-900 dark:text-white" style="text-wrap:balance"><?= ex($s['name']) ?></h1>
      <?php if ($s['affiliation']): ?><p class="mt-2 text-lg text-gray-600 dark:text-gray-400"><?= ex($s['affiliation']) ?></p><?php endif; ?>
      <?php if ($s['bio']): ?><p class="mt-5 text-gray-700 dark:text-gray-300 whitespace-pre-line max-w-[62ch]"><?= ex($s['bio']) ?></p><?php endif; ?>
      <div class="mt-6 flex flex-wrap gap-2">
        <?php foreach ($links as $label => [$icon, $href]): ?><a href="<?= ex($href) ?>" target="_blank" rel="noopener" class="rarl-quiet"><i class="<?= $icon ?>"></i> <?= $label ?></a><?php endforeach; ?>
        <button type="button" class="rarl-quiet" data-share data-url="<?= ex($url) ?>" data-title="<?= ex($s['name']) ?>"><i class="fa-solid fa-arrow-up-from-bracket"></i> <span>Share</span></button>
      </div>
    </div>
  </header>

  <?php if ($next): ?><section class="mt-14"><h2 class="<?= $h2 ?>">Speaking next</h2><?php $eventList($next); ?></section><?php endif; ?>
  <?php if ($s['talks']): ?>
  <section class="mt-14">
    <h2 class="<?= $h2 ?>"><?= count($s['talks']) === 1 ? 'Talk' : 'Talks' ?></h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-5 gap-y-8"><?php foreach ($s['talks'] as $t) echo talkCardHtml($t); ?></div>
  </section>
  <?php endif; ?>
  <?php if ($past): ?><section class="mt-14"><h2 class="<?= $h2 ?>">Spoke at</h2><?php $eventList($past); ?></section><?php endif; ?>
</main>
<?= shareButtonsJs() ?>
<?= publicFooter() ?>
</body></html>
