<?php
/**
 * RARL Admin — Speakers. The list makes itself from the names on talks and
 * public events (libs/Speakers.php); here a photo, a few lines and links are
 * added, or a page is switched off when somebody doesn't want one.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
$pdo = db();
$all = speakersAll(true);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && adminCsrfOk()) {
    $slug = (string)($_POST['slug'] ?? '');
    if (!isset($all[$slug])) { $_SESSION['flash'] = ['type' => 'error', 'msg' => 'That speaker is no longer on any talk or event.']; header('Location: speakers.php'); exit; }
    $url = fn($k) => preg_match('#^https?://[^\s"<>]+\.[^\s"<>]+$#i', $u = cleanUrl($_POST[$k] ?? '')) ? mb_substr($u, 0, 500) : null;
    $row = ['affiliation' => mb_substr(clean($_POST['affiliation'] ?? ''), 0, 255) ?: null, 'bio' => clean($_POST['bio'] ?? '') ?: null,
            'website_url' => $url('website_url'), 'linkedin_url' => $url('linkedin_url'), 'scholar_url' => $url('scholar_url'), 'is_hidden' => empty($_POST['has_page']) ? 1 : 0];
    // Still what the slides say: keep following them.
    if (html_entity_decode((string)$row['affiliation'], ENT_QUOTES) === (string)($_POST['from_slides'] ?? '')) $row['affiliation'] = null;
    $old = $all[$slug]['photo'];
    if (!empty($_FILES['photo']['name'])) {
        $row['photo_path'] = validateUpload($_FILES['photo'], ['jpg', 'jpeg', 'png', 'webp'], 3 * 1024 * 1024, UPLOADS_PATH . '/people');
        if (!$row['photo_path']) { $_SESSION['flash'] = ['type' => 'error', 'msg' => 'The photo must be a JPG, PNG or WebP under 3 MB. Nothing was saved.']; header('Location: speakers.php?edit=' . rawurlencode($slug)); exit; }
    } elseif (!empty($_POST['remove_photo'])) $row['photo_path'] = null;
    $c = array_keys($row);
    $pdo->prepare('INSERT INTO speakers (slug, ' . implode(', ', $c) . ') VALUES (?' . str_repeat(',?', count($c)) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($k) => "$k = VALUES($k)", $c)))
        ->execute([$slug, ...array_values($row)]);
    if ($old && array_key_exists('photo_path', $row)) @unlink(UPLOADS_PATH . '/people/' . basename($old));
    $_SESSION['flash'] = ['type' => 'success', 'msg' => $all[$slug]['name'] . ' saved' . ($row['is_hidden'] ? '. They have no public page now.' : '.')];
    header('Location: speakers.php'); exit;
}

$edit = $all[(string)($_GET['edit'] ?? '')] ?? null;
$own = null;
if ($edit) {
    $q = $pdo->prepare('SELECT affiliation FROM speakers WHERE slug = ?'); $q->execute([$edit['slug']]);
    $own = $q->fetchColumn() ?: null;
}

adminWrap(function () use ($all, $edit, $own) {
    adminFlash();
    $noPhoto = count(array_filter($all, fn($s) => !$s['photo'] && !$s['hidden']));
?>
<div class="rarl-page-head">
  <div><h1>Speakers</h1><p>Everyone named on a talk or a public event gets a page by itself. Add a photo and a few lines to make it theirs<?= $noPhoto ? ': ' . $noPhoto . ' still ' . ($noPhoto === 1 ? 'has' : 'have') . ' no photo' : '' ?>.</p></div>
  <a href="../speaker.php" target="_blank" class="rarl-btn"><i class="fa-solid fa-arrow-up-right-from-square"></i> View page</a>
</div>

<?php if (!$all): ?>
<div class="rarl-card rarl-empty"><p class="font-semibold text-[color:var(--fg)]">No speakers yet</p><p class="mt-1">They appear here when you publish a talk with a speaker name.</p><a href="talks.php" class="rarl-btn mt-4">Talks &amp; slides</a></div>
<?php else: ?>
<ul class="grid sm:grid-cols-2 xl:grid-cols-3 gap-x-8 gap-y-2">
  <?php foreach ($all as $s): $n = count($s['talks']); ?>
  <li class="min-w-0"><a href="speakers.php?edit=<?= ex(rawurlencode($s['slug'])) ?>" class="flex items-center gap-4 p-3 -mx-3 rounded-2xl hover:bg-white min-w-0 <?= $s['hidden'] ? 'opacity-60' : '' ?>">
    <?= speakerAvatarHtml($s, 'w-14 h-14 text-base') ?>
    <span class="min-w-0 flex-1"><span class="block font-semibold truncate"><?= ex($s['name']) ?></span>
      <span class="block text-sm text-[color:var(--muted-fg)] truncate"><?= ex($s['affiliation'] ?: 'No affiliation') ?></span>
      <span class="block text-xs text-[color:var(--muted-fg)]"><?= $s['hidden'] ? 'No public page' : ($n ? $n . ' talk' . ($n === 1 ? '' : 's') : 'Named on ' . count($s['events']) . ' event' . (count($s['events']) === 1 ? '' : 's')) . ($s['photo'] ? '' : ' · add a photo') ?></span></span>
    <i class="fa-solid fa-pen text-xs text-[color:var(--muted-fg)]" aria-hidden="true"></i>
  </a></li>
  <?php endforeach; ?>
</ul>
<p class="text-sm text-[color:var(--muted-fg)] mt-8">A name spelled wrong, or one person listed twice? Correct the speaker's name in <a href="talks.php" class="underline">Talks &amp; slides</a>, and the photo moves along.</p>
<?php endif; ?>

<?php if ($edit): ?>
<?php adminModalOpen('sp-modal', ex($edit['name']), $edit['hidden'] ? '' : '<a href="../' . ex(speakerUrl($edit['slug'])) . '" target="_blank" class="underline">Open their page</a>', ['form' => true, 'width' => '600px', 'autoopen' => true]); ?>
  <input type="hidden" name="slug" value="<?= ex($edit['slug']) ?>"><input type="hidden" name="from_slides" value="<?= $own ? '' : ex($edit['affiliation']) ?>">
  <div><span class="rarl-label">Photo</span><?= adminImageDrop('photo', $edit['photo'] ? '../' . 'uploads/people/' . rawurlencode($edit['photo']) : null, 'Square headshot works best · JPG, PNG or WebP · up to 3 MB') ?>
    <?php if ($edit['photo']): ?><label class="flex items-center gap-2 text-sm mt-2"><input type="checkbox" name="remove_photo" value="1"> Remove this photo</label><?php endif; ?></div>
  <div><label class="rarl-label" for="sp-af">Affiliation</label><input id="sp-af" name="affiliation" maxlength="255" class="rarl-input" value="<?= ex($edit['affiliation']) ?>" placeholder="University or company"></div>
  <div><label class="rarl-label" for="sp-bio">About</label><textarea id="sp-bio" name="bio" rows="4" class="rarl-input" placeholder="Two or three sentences about their work"><?= ex($edit['bio']) ?></textarea></div>
  <div class="grid sm:grid-cols-2 gap-3">
    <div><label class="rarl-label" for="sp-li">LinkedIn</label><input id="sp-li" name="linkedin_url" inputmode="url" class="rarl-input" value="<?= ex($edit['linkedin_url']) ?>" placeholder="linkedin.com/in/…"></div>
    <div><label class="rarl-label" for="sp-gs">Google Scholar</label><input id="sp-gs" name="scholar_url" inputmode="url" class="rarl-input" value="<?= ex($edit['scholar_url']) ?>" placeholder="scholar.google.com/…"></div>
  </div>
  <div><label class="rarl-label" for="sp-web">Website</label><input id="sp-web" name="website_url" inputmode="url" class="rarl-input" value="<?= ex($edit['website_url']) ?>"></div>
  <label class="flex items-center justify-between gap-3 cursor-pointer"><span><span class="block text-sm font-semibold">Has a public page</span><span class="block text-xs text-[color:var(--muted-fg)]">Turn off if they'd rather not. Their name stays on their slides.</span></span>
    <input type="checkbox" role="switch" name="has_page" value="1" <?= $edit['hidden'] ? '' : 'checked' ?> class="rarl-switch"></label>
<?php adminModalClose('Save', '', true); ?>
<script>document.getElementById('sp-modal').addEventListener('close', function () { history.replaceState(null, '', 'speakers.php'); });</script>
<?php endif; ?>
<?php
}, 'speakers', 'Speakers');
