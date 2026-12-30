<?php
/**
 * RARL — one talk: the view-only slides with speaker and event details.
 * talk.php?s=<slug>
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }

$pdo = db();
$t = talkBySlug((string)($_GET['s'] ?? ''));
if ($t && !$t['is_published']) $t = null;
if (!$t) {
    http_response_code(404);
    echo htmlHead('Talk not found', false, ['noindex' => true]) . publicNav('resources');
    echo '<main class="max-w-2xl mx-auto px-6 py-24 text-center"><h1 class="text-3xl font-bold">These slides are not available</h1><p class="text-gray-500 mt-3">They may have been moved or taken down.</p><a href="resources.php?view=talks" class="rarl-cta mt-8">See all talks</a></main>' . publicFooter() . '</body></html>';
    exit;
}
$member = signedInActiveMemberId();
$signedIn = !empty($_SESSION['member_id']);
$locked = $t['access_level'] === 'member' && !$member;
if (!$locked && !viewAsActive()) $pdo->prepare('UPDATE talks SET views = views + 1 WHERE id = ?')->execute([$t['id']]);

$video = null;
if ($t['event_id'] && videosReady()) {
    $s = $pdo->prepare('SELECT id, title FROM videos WHERE event_id = ? AND is_published = 1 ORDER BY id LIMIT 1');
    $s->execute([$t['event_id']]); $video = $s->fetch() ?: null;
}
// More from the same event first, then the latest others.
$more = [];
foreach (array_merge($t['event_id'] ? talksList(['event' => $t['event_id'], 'limit' => 40]) : [], talksList(['limit' => 8])) as $o)
    if ($o['id'] !== $t['id'] && count($more) < 6) $more[$o['id']] = $o;

$plain = fn($v) => html_entity_decode((string)$v, ENT_QUOTES);
$by = implode(', ', array_filter([$plain($t['speaker_name']), $plain($t['speaker_affiliation'])]));
echo htmlHead($plain($t['title']), false, [
    'description' => $plain($t['description']) ?: trim(($by ? "Slides by $by" : 'Slides') . ($t['event_title'] ? ', presented at ' . $plain($t['event_title']) : '') . '. Read online at the Robotics & Automation Research Lab (RARL).'),
    'image' => talkCoverUrl($t, true), 'type' => 'article',
]);
$url = talkUrl($t);
?>
<?= publicNav('resources') ?>
<main class="max-w-5xl mx-auto px-4 sm:px-6 pt-6 pb-20">
  <a href="resources.php?view=talks" class="inline-flex items-center gap-2 py-2 text-sm text-gray-500 hover:text-gray-900 dark:hover:text-white"><i class="fa-solid fa-arrow-left text-xs"></i> Talks &amp; slides</a>

  <div class="mt-3">
    <?php if ($locked): ?>
    <div class="relative rounded-2xl overflow-hidden bg-gray-900 grid sm:aspect-video">
      <img src="<?= ex(talkCoverUrl($t)) ?>" alt="" draggable="false" class="absolute inset-0 w-full h-full object-cover opacity-25 blur-md scale-105"/>
      <div class="relative flex flex-col items-center justify-center text-center text-white px-6 py-10">
        <p class="font-heading text-xl">These slides are for RARL members</p>
        <p class="text-sm text-white/80 mt-2 max-w-sm"><?= $signedIn ? 'They open as soon as your membership is active.' : 'Membership is free. Join, or sign in if you already have an account.' ?></p>
        <?php if ($signedIn): ?><a href="membership.php" class="mt-5 rarl-cta">See my membership</a>
        <?php else: ?><div class="mt-5 flex gap-3"><a href="register.php" class="rarl-cta">Join RARL</a><a href="login.php" class="h-11 px-5 inline-flex items-center rounded-full bg-white/15 hover:bg-white/25 font-semibold text-sm">Sign in</a></div><?php endif; ?>
      </div>
    </div>
    <?php else: echo talkViewerHtml($t, talkToken($t, $member)); endif; ?>
  </div>

  <div class="mt-8 grid md:grid-cols-[minmax(0,1fr)_auto] gap-6 items-start">
    <div>
      <h1 class="font-heading text-2xl md:text-3xl text-gray-900 dark:text-white" style="text-wrap:balance"><?= ex($t['title']) ?></h1>
      <?php if ($t['speaker_name']): ?><p class="mt-3 text-gray-900 dark:text-white font-medium"><?= ex($t['speaker_name']) ?><?php if ($t['speaker_affiliation']): ?><span class="block text-sm font-normal text-gray-500"><?= ex($t['speaker_affiliation']) ?></span><?php endif; ?></p><?php endif; ?>
      <?php if ($t['event_title']): ?><p class="mt-3 text-sm text-gray-500">Presented at <a class="underline underline-offset-4 decoration-gray-300 hover:text-gray-900 dark:hover:text-white" href="resources.php?view=talks&amp;event=<?= (int)$t['event_id'] ?>"><?= ex($t['event_title']) ?></a><?= $t['event_date'] ? ', ' . date('j F Y', strtotime($t['event_date'])) : '' ?></p><?php endif; ?>
      <?php if ($t['description']): ?><p class="mt-5 text-gray-700 dark:text-gray-300 whitespace-pre-line max-w-[68ch]"><?= ex($t['description']) ?></p><?php endif; ?>
    </div>
    <div class="flex flex-wrap gap-2">
      <?php if ($video): ?><a href="videos.php?v=<?= (int)$video['id'] ?>" class="rarl-quiet"><i class="fa-solid fa-play"></i> Watch recording</a><?php endif; ?>
      <button type="button" class="rarl-quiet" data-share data-url="<?= ex($url) ?>" data-title="<?= ex($t['title']) ?>"><i class="fa-solid fa-arrow-up-from-bracket"></i> <span>Share</span></button>
    </div>
  </div>

  <?= journalPromoHtml('row', 'mt-20') ?>

  <?php if ($more): ?>
  <section class="mt-16">
    <h2 class="font-heading text-xl text-gray-900 dark:text-white mb-5">More talks</h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-5 gap-y-8"><?php foreach ($more as $o) echo talkCardHtml($o); ?></div>
  </section>
  <?php endif; ?>
</main>
<script>
  document.querySelectorAll('[data-share]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (navigator.share && matchMedia('(pointer:coarse)').matches) { navigator.share({title: b.dataset.title, url: b.dataset.url}).catch(function () {}); return; }
      var s = b.querySelector('span');
      navigator.clipboard.writeText(b.dataset.url).then(function () { s.textContent = 'Link copied'; setTimeout(function () { s.textContent = 'Share'; }, 2000); }, function () { prompt('Copy this link', b.dataset.url); });
    });
  });
</script>
<?= publicFooter() ?>
</body></html>
