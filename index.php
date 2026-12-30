<?php
/**
 * Robotics & Automation Research Lab (RARL) Platform — Public Landing Page
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }

if (!empty($_SESSION['member_id'])) redirect('dashboard.php');

$pdo = db();
// Numbers: an admin's own figure (Settings) wins over the live count.
$stat = fn(string $key, string $sql) => ($o = setting($key, '')) !== '' ? $o : (string)(int)$pdo->query($sql)->fetchColumn();
$stats = array_filter([
    'members'       => $stat('stat_members_override', 'SELECT COUNT(*) FROM members WHERE status = "active"'),
    'countries'     => setting('stat_countries', '31'),
    'research labs' => $labs = $stat('stat_labs_override', 'SELECT COUNT(*) FROM members WHERE type = "lab" AND status = "active"'),
    'certificates issued' => $stat('stat_certs_override', 'SELECT COUNT(*) FROM certificates'),
]);
if ($labs === '1') $stats = array_combine(array_map(fn($k) => $k === 'research labs' ? 'research lab' : $k, array_keys($stats)), $stats);
$upcoming = $pdo->query('SELECT * FROM events WHERE is_active = 1 AND ' . eventListableSql(false) . ' AND ' . eventNotOverSql() . ' ORDER BY event_date IS NULL, starts_at_utc ASC LIMIT 3')->fetchAll();
$talks = talksList(['limit' => 3]);

echo htmlHead('Join the Robotics & Automation Research Lab (RARL)', false, ['description' => 'Join the Robotics & Automation Research Lab (RARL), UK: a free international membership for robotics and AI researchers with webinars, learning, verified certificates and a member ID card.']);
?>
<?= publicNav('home') ?>
<main>

<!-- Hero -->
<section class="max-w-6xl mx-auto px-4 sm:px-6 pt-16 md:pt-24 pb-16 md:pb-20 <?= $upcoming ? 'grid lg:grid-cols-[1.35fr_1fr] gap-12 lg:gap-16 items-center' : '' ?>">
  <div>
    <h1 class="font-heading text-gray-900 dark:text-white" style="font-size:clamp(2.3rem,1.5rem + 3.2vw,3.9rem);line-height:1.08;letter-spacing:-.035em;max-width:15ch"><?= ex(setting('home_hero_title', 'Join the Global RARL Research Community')) ?></h1>
    <p class="mt-6 text-lg text-gray-600 dark:text-gray-400 max-w-[34rem]"><?= ex(setting('home_hero_subtitle', 'Join a global robotics research community. Access curated learning resources, receive newsletters, attend events, and earn verifiable digital certificates for your contributions.')) ?></p>
    <div class="mt-9 flex flex-wrap gap-3">
      <a href="register.php" class="rarl-cta">Join for free</a>
      <a href="resources.php" class="rarl-quiet">Browse resources</a>
    </div>
    <p class="mt-4 text-sm text-gray-500"><?= ex(setting('home_hero_badge', 'Now Open for Membership')) ?></p>
  </div>
  <?php if ($upcoming): ?>
  <div class="rarl-panel p-6 sm:p-7">
    <h2 class="font-heading text-lg text-gray-900 dark:text-white">Coming up</h2>
    <ul class="mt-2 divide-y divide-gray-200 dark:divide-gray-800">
      <?php foreach ($upcoming as $e): ?>
      <li><a href="<?= ex(eventUrl($e, false)) ?>" class="group flex gap-5 py-4">
        <span class="w-11 flex-shrink-0 text-center"><?php if ($e['event_date']): ?><span class="block font-heading font-semibold text-2xl leading-none text-gray-900 dark:text-white"><?= date('j', strtotime($e['event_date'])) ?></span><span class="block text-sm text-gray-500"><?= date('M', strtotime($e['event_date'])) ?></span><?php else: ?><span class="text-sm text-gray-500">Soon</span><?php endif; ?></span>
        <span class="min-w-0"><span class="block font-semibold text-gray-900 dark:text-white group-hover:underline underline-offset-4"><?= ex($e['title']) ?></span><span class="block text-sm text-gray-500"><?= ucfirst(ex($e['type'])) ?><?= $e['location'] ? ', ' . ex($e['location']) : ($e['online_url'] ? ', online' : '') ?></span></span>
      </a></li>
      <?php endforeach; ?>
    </ul>
    <a href="events.php" class="inline-block pt-2 text-sm text-gray-600 dark:text-gray-400 underline underline-offset-4 decoration-gray-300 hover:text-gray-900 dark:hover:text-white">All events</a>
  </div>
  <?php endif; ?>
</section>

<?php if ($journal = journalPromoHtml('feature')): ?><div class="max-w-6xl mx-auto px-4 sm:px-6 pt-12 pb-24 sm:pb-28"><?= $journal ?></div><?php endif; ?>

<section aria-label="RARL in numbers" class="max-w-6xl mx-auto px-4 sm:px-6">
  <dl class="flex flex-wrap gap-x-14 gap-y-6 py-8 border-y border-gray-200 dark:border-gray-800">
    <?php foreach ($stats as $label => $n): ?><div class="flex flex-col-reverse"><dt class="text-sm text-gray-500"><?= $label ?></dt><dd class="font-heading font-semibold text-3xl text-gray-900 dark:text-white"><?= ex($n) ?></dd></div><?php endforeach; ?>
  </dl>
</section>

<?php if ($talks): ?>
<section class="max-w-6xl mx-auto px-4 sm:px-6 pt-20">
  <div class="flex items-baseline justify-between gap-4 mb-6"><h2 class="font-heading text-2xl text-gray-900 dark:text-white">Latest talks</h2><a href="resources.php?view=talks" class="text-sm text-gray-600 dark:text-gray-400 underline underline-offset-4 decoration-gray-300 hover:text-gray-900 dark:hover:text-white">See all</a></div>
  <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-10"><?php foreach ($talks as $t) echo talkCardHtml($t); ?></div>
</section>
<?php endif; ?>

<!-- What membership gives -->
<section class="max-w-6xl mx-auto px-4 sm:px-6 pt-24 grid lg:grid-cols-[1fr_1.6fr] gap-10 lg:gap-16">
  <div>
    <h2 class="font-heading text-3xl text-gray-900 dark:text-white">What members get</h2>
    <p class="mt-4 text-gray-600 dark:text-gray-400 max-w-sm">Membership is free for your first year and open to researchers and labs anywhere.</p>
  </div>
  <dl class="border-t border-gray-200 dark:border-gray-800">
    <?php foreach ([
      ['Webinars and workshops', 'Join live, present your own research, and watch the recordings afterwards.', 'events.php'],
      ['Slides, courses and books', 'Every talk stays readable online, next to the courses, books and tools we recommend.', 'resources.php'],
      ['Certificates anyone can check', 'Each one carries its own number and QR code, ready for LinkedIn and your CV.', 'verify.php'],
      ['A member ID card and number', 'Part of a public roster, with a chapter near you.', 'directory.php'],
      ['A place for your papers', 'Publish with the RARL affiliation and we feature your work.', 'publications.php'],
    ] as [$t, $d, $href]): ?>
    <div class="grid sm:grid-cols-[1fr_1.35fr] gap-x-8 gap-y-1 py-5 border-b border-gray-200 dark:border-gray-800">
      <dt class="font-semibold text-gray-900 dark:text-white"><a href="<?= $href ?>" class="hover:underline underline-offset-4"><?= $t ?></a></dt><dd class="text-gray-600 dark:text-gray-400"><?= $d ?></dd>
    </div>
    <?php endforeach; ?>
  </dl>
</section>

<!-- About -->
<section class="mt-24 bg-gray-100 dark:bg-gray-900">
  <div class="max-w-6xl mx-auto px-4 sm:px-6 py-20 grid lg:grid-cols-[1fr_1.6fr] gap-10 lg:gap-16">
    <h2 class="font-heading text-3xl text-gray-900 dark:text-white">Robotics &amp; Automation Research Lab</h2>
    <div class="text-gray-700 dark:text-gray-300 max-w-[62ch]">
      <p class="text-lg">RARL was established to innovate, design and develop robots, with a particular focus on service robots and automation projects. Beyond research, RARL aims to provide consultation and support to industries seeking advanced automation solutions.</p>
      <p class="mt-4">So far we have published research papers in journals and conferences, secured 12 copyrights, written 3 books and 4 book chapters, and run hands-on robotics training programmes.</p>
      <p class="mt-6 flex flex-wrap gap-x-6 gap-y-2"><a class="underline underline-offset-4 decoration-gray-400 hover:text-gray-900 dark:hover:text-white" href="people.php">Who runs RARL</a><a class="underline underline-offset-4 decoration-gray-400 hover:text-gray-900 dark:hover:text-white" href="https://www.youtube.com/@roboticsandresearchautomat4675" target="_blank" rel="noopener">YouTube</a><a class="underline underline-offset-4 decoration-gray-400 hover:text-gray-900 dark:hover:text-white" href="https://www.linkedin.com/company/robotics-and-research-automaton-lab-rarl/" target="_blank" rel="noopener">LinkedIn</a></p>
    </div>
  </div>
</section>

<!-- Where members are -->
<section class="max-w-6xl mx-auto px-4 sm:px-6 pt-24">
  <h2 class="font-heading text-3xl text-gray-900 dark:text-white">Members in <?= ex($stats['countries'] ?? '31') ?> countries</h2>
  <p class="mt-4 text-gray-600 dark:text-gray-400 max-w-xl">Students, researchers and academics on five continents. <a href="directory.php" class="underline underline-offset-4 decoration-gray-300 hover:text-gray-900 dark:hover:text-white">See the member roster</a></p>
  <img src="assets/Rarl Member Countries Map.jpg" alt="World map with the countries of RARL members marked in red" width="1024" height="559" loading="lazy" class="mt-8 w-full h-auto rounded-2xl bg-white dark:opacity-80"/>
</section>

<!-- Join -->
<section class="max-w-6xl mx-auto px-4 sm:px-6 py-24">
  <div class="border-t border-gray-200 dark:border-gray-800 pt-16 grid lg:grid-cols-[1fr_1.6fr] gap-10 lg:gap-16">
    <div>
      <h2 class="font-heading text-3xl text-gray-900 dark:text-white">How to join</h2>
      <a href="register.php" class="rarl-cta mt-7">Join for free</a>
    </div>
    <div>
      <ol class="grid sm:grid-cols-3 gap-8">
        <?php foreach ([['Register', 'A short form for a researcher or a lab. It takes about two minutes.'], ['Get approved', 'Our team reviews your application within 1 to 2 business days.'], ['Take part', 'Your ID card, events and resources open right away.']] as $i => [$t, $d]): ?>
        <li><span class="font-heading font-semibold text-rarl-red"><?= $i + 1 ?></span><h3 class="mt-1 font-semibold text-gray-900 dark:text-white"><?= $t ?></h3><p class="mt-1 text-sm text-gray-600 dark:text-gray-400"><?= $d ?></p></li>
        <?php endforeach; ?>
      </ol>
      <p class="mt-8 text-sm text-gray-500 max-w-[60ch]">Free for your first year, no credit card. Members are expected to use the RARL affiliation as the second affiliation on at least one paper during their free year.</p>
    </div>
  </div>
</section>
</main>

<?= publicFooter() ?>

<?php
  $popupEnabled = setting('popup_enabled', '0') === '1';
  $popupImage   = setting('popup_image_path', '');
?>
<?php if ($popupEnabled && $popupImage !== ''): ?>
<!-- Homepage Popup -->
<div id="rarl-popup-overlay" class="hidden fixed inset-0 z-[100] bg-black/60 backdrop-blur-sm items-center justify-center p-6">
  <div class="relative max-w-md w-full">
    <button id="rarl-popup-close" type="button" aria-label="Close" class="absolute -top-3 -right-3 w-9 h-9 rounded-full bg-white text-gray-700 font-bold shadow-lg flex items-center justify-center hover:bg-gray-100 z-10"><i class="fa-solid fa-xmark"></i></button>
    <a href="<?= ex(setting('popup_link_url', '')) ?>" target="_blank" rel="noopener">
      <img src="<?= UPLOADS_URL ?>/popups/<?= ex($popupImage) ?>" alt="<?= ex(setting('popup_alt_text', '')) ?>" class="w-full rounded-2xl shadow-2xl"/>
    </a>
  </div>
</div>
<script>
  document.addEventListener('DOMContentLoaded', function () {
    const overlay = document.getElementById('rarl-popup-overlay');
    if (!overlay) return;
    if (sessionStorage.getItem('rarl_popup_dismissed')) return;
    overlay.classList.remove('hidden');
    overlay.classList.add('flex');
    function dismiss() {
      overlay.classList.add('hidden');
      overlay.classList.remove('flex');
      sessionStorage.setItem('rarl_popup_dismissed', '1');
    }
    document.getElementById('rarl-popup-close').addEventListener('click', dismiss);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) dismiss(); });
  });
</script>
<?php endif; ?>
</body></html>
