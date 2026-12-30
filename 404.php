<?php
/**
 * Page not found (ErrorDocument in .htaccess). Someone who mistyped or followed
 * an old link gets a way on; missing pictures and scripts get one line of text,
 * without starting the whole site for them.
 */
http_response_code(404);
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (preg_match('/\.(?!php$|html?$)[a-z0-9]{1,8}$/i', $path) || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Content-Type: text/plain; charset=utf-8'); exit("Not found\n");
}
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }
header('Cache-Control: no-store');

// The address can be any depth (/a/b/c), so links count from the site's own root.
echo preg_replace('/<head([^>]*)>/i', '<head$1><base href="' . ex(rtrim(SITE_URL, '/')) . '/"/><meta name="robots" content="noindex"/>', htmlHead('Page not found'), 1);
?>
<?= publicNav() ?>
<main class="max-w-2xl mx-auto px-4 sm:px-6 pt-14 sm:pt-24 pb-24">
  <h1 class="font-heading text-3xl sm:text-4xl text-gray-900 dark:text-white" style="text-wrap:balance">We can't find that page</h1>
  <p class="mt-4 text-lg text-gray-600 dark:text-gray-300">The address may have changed, or the link has a typing mistake. Search for what you need, or start from one of these pages.</p>
  <form action="search.php" method="GET" role="search" class="mt-8 flex gap-2">
    <label for="nf-q" class="sr-only">Search RARL</label>
    <input id="nf-q" type="search" name="q" required minlength="2" placeholder="Search events, slides, updates" class="flex-1 min-w-0 h-12 px-5 rounded-full bg-white dark:bg-gray-900 border border-gray-300 dark:border-gray-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-rarl-red/25 focus:border-rarl-red"/>
    <button class="h-12 px-6 flex-shrink-0 rounded-full bg-rarl-red hover:bg-rarl-dark text-white font-semibold text-[15px]">Search</button>
  </form>
  <ul class="mt-10 divide-y divide-gray-200 dark:divide-gray-800 border-y border-gray-200 dark:border-gray-800">
    <?php foreach ([['events.php', 'Events', 'Webinars and workshops, upcoming and past'], ['resources.php?view=talks', 'Talks & slides', 'Presentations from RARL webinars'], ['verify.php', 'Verify a certificate', 'Check a certificate or ID card'], ['index.php', 'Home', 'What RARL is and how to join']] as [$u, $t, $d]): ?>
    <li><a href="<?= $u ?>" class="group flex items-center gap-4 py-4"><span class="flex-1 min-w-0"><span class="block font-semibold text-gray-900 dark:text-white group-hover:text-rarl-red"><?= ex($t) ?></span><span class="block text-sm text-gray-500"><?= $d ?></span></span><i class="fa-solid fa-arrow-right text-sm text-gray-400" aria-hidden="true"></i></a></li>
    <?php endforeach; ?>
  </ul>
</main>
<?= publicFooter() ?>
</body></html>
