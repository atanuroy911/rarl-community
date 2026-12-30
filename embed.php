<?php
/**
 * RARL — the slide viewer alone, for an <iframe> on the main website's blog.
 * embed.php?s=<slug>. Only RARL's own domains may frame it.
 */
require_once __DIR__ . '/functions.php';
if (session_status() === PHP_SESSION_NONE) { session_name(MEMBER_SESSION_NAME); session_start(); }

$own = [];
foreach ([SITE_URL, MAIN_SITE_URL] as $u) {
    $host = (string)parse_url($u, PHP_URL_HOST);
    if (filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.')) continue;
    $root = implode('.', array_slice(explode('.', $host), -2)); // community.rarl-lab.com → rarl-lab.com
    $own["https://$root"] = $own["https://*.$root"] = true;
}
header('Content-Security-Policy: frame-ancestors ' . implode(' ', ["'self'", ...array_keys($own)]));
header('X-Robots-Tag: noindex');

$t = talkBySlug((string)($_GET['s'] ?? ''));
if ($t && !$t['is_published']) $t = null;
if (!$t) http_response_code(404);
$member = signedInActiveMemberId();
$locked = $t && $t['access_level'] === 'member' && !$member;
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"/><meta name="viewport" content="width=device-width, initial-scale=1"/>
<title><?= $t ? ex($t['title']) : 'Not available' ?></title>
<link href="<?= FONTAWESOME_CDN_URL ?>" rel="stylesheet"/>
<style>html,body{margin:0;height:100%;background:#23211f;color:#f3f1ee;font:16px/1.5 system-ui,sans-serif}.m{height:100%;display:grid;place-content:center;text-align:center;padding:1.5rem;box-sizing:border-box}.m a{color:#fff;font-weight:600}</style>
</head><body>
<?php if (!$t): ?><div class="m"><p>These slides are no longer available.</p></div>
<?php elseif ($locked): ?><div class="m"><p><?= ex($t['title']) ?><br/>These slides are for RARL members.</p><p><a href="<?= ex(talkUrl($t)) ?>" target="_blank" rel="noopener">Sign in or join to read them</a></p></div>
<?php else: echo talkViewerHtml($t, talkToken($t, $member), true); endif; ?>
</body></html>
