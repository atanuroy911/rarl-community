<?php
/**
 * RARL Admin — Talks & slides: view-only presentations and PDFs.
 * The browser turns each PDF into page pictures (libs/pdfjs) and uploads only
 * those, one page per request, so nothing here depends on server tools or on a
 * large upload limit. See libs/SlideDecks.php for how pages are protected.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
$pdo = db();
$ready = talksReady() && $pdo->query("SHOW COLUMNS FROM talks LIKE 'cover_page'")->fetchColumn();

$fields = function (array $p): array {
    return [
        'title' => mb_substr(clean($p['title'] ?? ''), 0, 300),
        'speaker_name' => mb_substr(clean($p['speaker_name'] ?? ''), 0, 255) ?: null,
        'speaker_affiliation' => mb_substr(clean($p['speaker_affiliation'] ?? ''), 0, 255) ?: null,
        'description' => clean($p['description'] ?? '') ?: null,
        'event_id' => (int)($p['event_id'] ?? 0) ?: null, 'category_id' => (int)($p['category_id'] ?? 0) ?: null,
        'access_level' => !empty($p['members_only']) ? 'member' : 'public',
        'watermark' => !empty($p['watermark']) ? 1 : 0, 'is_published' => !empty($p['hidden']) ? 0 : 1,
    ];
};

// Small page pictures for choosing the thumbnail of an existing talk.
if (isset($_GET['thumb'])) {
    session_write_close();
    $s = $pdo->prepare('SELECT storage_key FROM talks WHERE id = ?'); $s->execute([(int)$_GET['thumb']]);
    $f = ($k = $s->fetchColumn()) ? talkPagePath($k, max(1, (int)($_GET['n'] ?? 1)), true) : '';
    if (!is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($f)); header('Cache-Control: private, max-age=86400');
    readfile($f); exit;
}

// ── Upload steps, called by the script below ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['api'])) {
    header('Content-Type: application/json');
    $out = function (array $a, int $code = 200): never { http_response_code($code); echo json_encode($a); exit; };
    if (!$ready) $out(['error' => 'Run the pending database update first (Database page).'], 409);
    if (!adminCsrfOk()) $out(['error' => 'Your sign-in expired. Reload the page and sign in again.'], 403);
    $uploads = &$_SESSION['talk_uploads'];
    $key = (string)($_POST['key'] ?? '');

    if ($_POST['api'] === 'start') {
        talkCleanAbandoned();
        $key = bin2hex(random_bytes(16));
        if (!mkdir(talkDir($key), 0755, true)) $out(['error' => 'The uploads folder is not writable.'], 500);
        $uploads[$key] = true;
        $out(['key' => $key]);
    }
    if ($_POST['api'] === 'finish' && !isset($uploads[$key]) && preg_match('/^[a-f0-9]{32}$/', $key)) {
        // The first answer got lost and the browser asked again: the talk is already there.
        $s = $pdo->prepare('SELECT id FROM talks WHERE storage_key = ?'); $s->execute([$key]);
        if ($id = (int)$s->fetchColumn()) $out(['ok' => true, 'id' => $id]);
    }
    if (!isset($uploads[$key])) $out(['error' => 'This upload is no longer open. Choose the file again.'], 409);

    if ($_POST['api'] === 'page') {
        session_write_close();   // pages of several files can arrive side by side
        $n = (int)($_POST['n'] ?? 0);
        if ($n < 1 || $n > TALK_MAX_PAGES) $out(['error' => 'Too many pages.'], 422);
        foreach (['full' => talkPagePath($key, $n), 'thumb' => talkPagePath($key, $n, true), 'cover' => talkDir($key) . '/cover.jpg'] as $f => $to) {
            if ($f === 'cover' && $n !== 1) continue;
            $u = $_FILES[$f] ?? null;
            $info = $u && $u['error'] === UPLOAD_ERR_OK && $u['size'] < 6 * 1048576 ? @getimagesize($u['tmp_name']) : false;
            if (!$info || $info[2] !== IMAGETYPE_JPEG || !move_uploaded_file($u['tmp_name'], $to)) $out(['error' => "Page {$n} did not arrive."], 422);
        }
        $out(['ok' => true]);
    }
    if ($_POST['api'] === 'cancel') { talkDeleteFiles($key); unset($uploads[$key]); $out(['ok' => true]); }
    if ($_POST['api'] === 'finish') {
        $pages = (int)($_POST['pages'] ?? 0);
        for ($n = 1; $n <= $pages; $n++) if (!is_file(talkPagePath($key, $n))) $out(['error' => "Page {$n} is missing. Try again."], 422);
        $size = $pages ? getimagesize(talkPagePath($key, 1)) : false;
        if (!$size || !is_file(talkDir($key) . '/cover.jpg')) $out(['error' => 'No pages were uploaded.'], 422);
        $pageCols = ['storage_key' => $key, 'page_count' => $pages, 'page_width' => $size[0], 'page_height' => $size[1], 'kind' => $size[0] >= $size[1] ? 'slides' : 'document',
                     'file_hash' => preg_match('/^[a-f0-9]{64}$/', (string)($_POST['file_hash'] ?? '')) ? $_POST['file_hash'] : null];
        $cover = (int)($_POST['cover_page'] ?? 1);
        if ($id = (int)($_POST['replace'] ?? 0)) {   // new version of an existing talk: same link, same thumbnail page, new pages
            $old = $pdo->prepare('SELECT storage_key, cover_page FROM talks WHERE id = ?'); $old->execute([$id]); [$oldKey, $cover] = $old->fetch(PDO::FETCH_NUM) ?: [null, 1];
            if (!$oldKey) $out(['error' => 'That talk was deleted.'], 404);
        }
        $pageCols['cover_page'] = $cover = max(1, min($pages, (int)$cover));
        if ($cover > 1 && !talkSetCover($key, $cover)) $pageCols['cover_page'] = 1;
        if ($id) {
            $pdo->prepare('UPDATE talks SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($pageCols))) . ' WHERE id = ?')->execute([...array_values($pageCols), $id]);
            talkDeleteFiles($oldKey);
        } else {
            $cols = $fields($_POST);
            if ($cols['title'] === '') $out(['error' => 'Give this talk a title.'], 422);
            $cols += $pageCols + ['slug' => talkUniqueSlug($cols['title'], (string)$cols['speaker_name'])];
            $pdo->prepare('INSERT INTO talks (`' . implode('`,`', array_keys($cols)) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
            $id = (int)$pdo->lastInsertId();
        }
        unset($uploads[$key]);
        $out(['ok' => true, 'id' => $id]);
    }
    $out(['error' => 'Unknown step.'], 400);
}

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && adminCsrfOk()) {
    $id = (int)($_POST['id'] ?? 0); $action = $_POST['action'] ?? '';
    $one = $pdo->prepare('SELECT * FROM talks WHERE id = ?'); $one->execute([$id]); $talk = $one->fetch();
    if ($action === 'save' && $talk) {
        $cols = $fields($_POST);
        if ($cols['title'] === '') $_SESSION['flash'] = ['type' => 'error', 'msg' => 'A talk needs a title.'];
        else {
            $pdo->prepare('UPDATE talks SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($cols))) . ' WHERE id = ?')->execute([...array_values($cols), $id]);
            speakerRenamed($talk['speaker_name'], $cols['speaker_name']);
            $cover = max(1, min((int)$talk['page_count'], (int)($_POST['cover_page'] ?? $talk['cover_page'])));
            if ($cover !== (int)$talk['cover_page'] && talkSetCover($talk['storage_key'], $cover)) $pdo->prepare('UPDATE talks SET cover_page = ? WHERE id = ?')->execute([$cover, $id]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Saved. The link stays the same.'];
        }
    } elseif ($action === 'toggle' && $talk) {
        $pdo->prepare('UPDATE talks SET is_published = 1 - is_published WHERE id = ?')->execute([$id]);
    } elseif ($action === 'delete' && $talk) {
        $pdo->prepare('DELETE FROM talks WHERE id = ?')->execute([$id]);
        talkDeleteFiles($talk['storage_key']);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Talk deleted.' . ($talk['blog_post_url'] ? ' Its blog post is still there, without slides: delete it on the blog.' : '')];
    } elseif ($action === 'published') {
        // Right after an upload: one post in Updates and one on the blog for everything just added.
        $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))));
        $rows = $ids ? $pdo->query(TALK_SELECT . ' WHERE t.is_published = 1 AND t.id IN (' . implode(',', $ids) . ') ORDER BY t.id')->fetchAll() : [];
        $done = []; $problem = '';
        if ($rows && !empty($_POST['to_updates'])) {
            $s = talksShareText($rows);
            // Same link posted moments ago (page reloaded, or a second batch for the same event): that post already shows these talks.
            $seen = $pdo->prepare('SELECT 1 FROM announcements WHERE link_url = ? AND is_published = 1 AND created_at > NOW() - INTERVAL 1 DAY');
            $seen->execute([$s['link']]);
            if (!$seen->fetchColumn()) $pdo->prepare("INSERT INTO announcements (title, content, type, is_pinned, is_published, link_url, link_label) VALUES (?,?,'general',0,1,?,?)")
                ->execute([mb_substr(clean($s['title']), 0, 250), clean($s['body']), $s['link'], count($rows) === 1 ? 'Read the slides' : 'See all talks']);
            $done[] = 'Updates';
        }
        if ($rows && !empty($_POST['to_blog'])) {
            try {
                $r = blogShareTalks($rows);
                if (!empty($r['similar'])) $problem = 'Not posted on the blog: a similar post is already there. Use “Post to blog” next to the talk if you want a second one.';
                elseif ($r) $done[] = $r['status'] === 'publish' ? 'the blog' : 'the blog (as a draft)';
                else $problem = 'Not posted on the blog: members-only talks stay on this site.';
            } catch (RuntimeException $e) { $problem = 'The blog post failed: ' . $e->getMessage() . ' Try again with “Post to blog” next to the talk.'; }
        }
        $msg = $rows ? 'Your talks are in Resources' . ($done ? ', and posted in ' . implode(' and on ', $done) : '') . '.' : 'Saved.';
        $_SESSION['flash'] = ['type' => $problem ? 'error' : 'success', 'msg' => trim("$msg $problem")];
    } elseif ($action === 'blog_post') {
        $s = $pdo->prepare(TALK_SELECT . ' WHERE t.id = ?'); $s->execute([$id]);
        try {
            $r = ($row = $s->fetch()) ? blogShareTalks([$row], true) : null;
            $_SESSION['flash'] = $r ? ['type' => 'success', 'msg' => $r['existing'] ? 'It was already on the blog. Linked to that post.' : ($r['status'] === 'publish' ? 'Posted on the blog.' : 'Saved on the blog as a draft.')]
                                    : ['type' => 'error', 'msg' => 'Only visible, public talks that are not on the blog yet can be posted.'];
        } catch (RuntimeException $e) { $_SESSION['flash'] = ['type' => 'error', 'msg' => $e->getMessage()]; }
    } elseif ($action === 'blog_save') {
        $c = blogConfig();
        try {
            if (!$c || trim((string)($_POST['blog_pass'] ?? '')) !== '') {
                blogConnect((string)($_POST['blog_url'] ?? ''), (string)($_POST['blog_user'] ?? ''), (string)($_POST['blog_pass'] ?? ''));
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Blog connected. New talks can now be posted there.'];
            } else {
                $cat = (int)($_POST['blog_category'] ?? 0);
                blogSave(['status' => ($_POST['blog_status'] ?? '') === 'draft' ? 'draft' : 'publish', 'category' => isset($c['categories'][$cat]) ? $cat : 0] + $c);
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Blog settings saved.'];
            }
        } catch (RuntimeException $e) { $_SESSION['flash'] = ['type' => 'error', 'msg' => $e->getMessage()]; header('Location: talks.php?blog=1'); exit; }
    } elseif ($action === 'blog_disconnect') {
        $pdo->prepare("DELETE FROM settings WHERE `key` = 'blog_share'")->execute();
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Blog disconnected. Posts already there stay.'];
    }
    header('Location: talks.php'); exit;
}

$talks  = $ready ? $pdo->query(TALK_SELECT . ' ORDER BY t.created_at DESC, t.id DESC')->fetchAll() : [];
$events = $pdo->query('SELECT id, title, event_date FROM events ORDER BY event_date IS NULL, event_date DESC LIMIT 100')->fetchAll();
$topics = $pdo->query('SELECT id, name FROM resource_categories WHERE is_published = 1 OR id IN (SELECT category_id FROM talks) ORDER BY display_order, name')->fetchAll();

$blog = $ready ? blogConfig() : null;

adminWrap(function () use ($talks, $events, $topics, $ready, $blog) {
    adminFlash();
    $eventSel = function (string $id) use ($events) { ?><select id="<?= $id ?>" name="event_id" class="rarl-input"><option value="">None</option><?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>"><?= ex($e['title']) ?><?= $e['event_date'] ? ', ' . date('d M Y', strtotime($e['event_date'])) : '' ?></option><?php endforeach; ?></select><?php };
    $topicSel = function (string $id) use ($topics) { ?><select id="<?= $id ?>" name="category_id" class="rarl-input"><option value="">None</option><?php foreach ($topics as $c): ?><option value="<?= (int)$c['id'] ?>"><?= ex($c['name']) ?></option><?php endforeach; ?></select><?php };
    $switches = function () { ?>
      <div class="flex flex-wrap gap-x-6 gap-y-3 text-sm">
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="watermark" value="1" checked class="rarl-switch"> Faint watermark</label>
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="members_only" value="1" class="rarl-switch"> Members only</label>
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="hidden" value="1" class="rarl-switch"> Hidden for now</label>
      </div><?php };
    $fan = array_slice(array_values(array_filter($talks, fn($t) => $t['is_published'])), 0, 3);
    $live = count(array_filter($talks, fn($t) => $t['is_published'])); $views = array_sum(array_column($talks, 'views'));
?>
<link rel="stylesheet" href="../assets/talks-admin.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/talks-admin.css') ?>"/>
<?php if (!$ready): ?><div class="rarl-page-head"><div><h1>Talks &amp; slides</h1></div></div><div class="rarl-card p-5 text-sm">Run the pending database update first (Database page).</div><?php return; endif; ?>
<div class="tk-studio">
<header class="rarl-page-head">
  <div><h1>Talks &amp; slides</h1><p><?= $talks ? $live . ' live, read ' . number_format($views) . ' time' . ($views == 1 ? '' : 's') . '. People can read them here but not download or copy them.' : 'Presentations people can read on the website but not download or copy.' ?></p></div>
  <div class="flex flex-wrap gap-2">
    <button type="button" class="rarl-btn" data-amodal="blog-modal"><i class="fa-brands fa-wordpress"></i> <?= $blog ? 'Blog settings' : 'Connect the blog' ?></button>
    <a href="../resources.php?view=talks" target="_blank" class="rarl-btn"><i class="fa-solid fa-arrow-up-right-from-square"></i> View page</a>
  </div>
</header>

<label class="tk-drop" id="tk-drop">
  <input type="file" id="tk-files" accept=".pdf,application/pdf" multiple>
  <span class="tk-drop-text">
    <span class="tk-drop-title">Drop your slides here</span>
    <span class="tk-drop-sub">Add one PDF or a whole webinar. The title, speaker and affiliation are read from the title page, and you check them before anything goes live.</span>
    <span class="tk-drop-btn"><i class="fa-solid fa-plus"></i> Choose PDFs</span>
    <span class="tk-drop-hint">PowerPoint? Choose File, Save As, PDF first.</span>
  </span>
  <span class="tk-fan" aria-hidden="true"><?php for ($i = 0; $i < 3; $i++): ?><span><?php if (isset($fan[$i])): ?><img src="../<?= ex(talkCoverUrl($fan[$i])) ?>" alt=""><?php else: ?><i></i><i></i><i></i><?php endif; ?></span><?php endfor; ?></span>
</label>

<form id="tk-form" hidden>
  <div class="tk-shared">
    <h2>For all of these</h2>
    <div class="tk-shared-grid">
      <div><label class="rarl-label" for="n-event">Presented at</label><?php $eventSel('n-event'); ?></div>
      <div><label class="rarl-label" for="n-topic">Topic</label><?php $topicSel('n-topic'); ?></div>
      <div><label class="rarl-label" for="n-cover">Thumbnail page</label><select id="n-cover" class="rarl-input"><option value="auto">Title page (automatic)</option><?php foreach ([1, 2, 3, 4, 5] as $n): ?><option value="<?= $n ?>">Page <?= $n ?></option><?php endforeach; ?></select></div>
    </div>
    <?php $switches(); ?>
  </div>
  <div id="tk-rows"></div>
  <div class="tk-bar">
    <span id="tk-status" role="status"></span>
    <div class="tk-bar-opts">
      <label><input type="checkbox" role="switch" id="tk-updates" checked class="rarl-switch"> Post in Updates</label>
      <?php if ($blog): ?><label><input type="checkbox" role="switch" id="tk-blog" checked class="rarl-switch"> <?= $blog['status'] === 'draft' ? 'Draft a post on' : 'Post on' ?> <?= ex(blogHost($blog)) ?></label><?php endif; ?>
    </div>
    <button type="submit" class="rarl-btn rarl-btn-primary" id="tk-publish" disabled>Publish</button>
  </div>
</form>
<form id="tk-done" method="POST" hidden><?= acsrfField() ?><input type="hidden" name="action" value="published"><input type="hidden" name="ids"><input type="hidden" name="to_updates"><input type="hidden" name="to_blog"></form>
<input type="file" id="tk-replace" accept=".pdf,application/pdf" hidden>

<?php if ($talks): ?>
<section class="tk-library">
  <div class="tk-library-head"><h2>Your talks</h2><?php if (count($talks) > 6): ?><input type="search" id="tk-find" class="rarl-input" placeholder="Find a talk or speaker" aria-label="Find a talk or speaker"><?php endif; ?></div>
  <div class="tk-gallery">
  <?php foreach ($talks as $t):
    $edit = ['id' => (int)$t['id'], 'title' => html_entity_decode($t['title'], ENT_QUOTES), 'speaker_name' => html_entity_decode((string)$t['speaker_name'], ENT_QUOTES), 'speaker_affiliation' => html_entity_decode((string)$t['speaker_affiliation'], ENT_QUOTES), 'description' => html_entity_decode((string)$t['description'], ENT_QUOTES), 'event_id' => $t['event_id'], 'category_id' => $t['category_id'], 'members_only' => $t['access_level'] === 'member', 'watermark' => (bool)$t['watermark'], 'hidden' => !$t['is_published'], 'cover_page' => (int)$t['cover_page'], 'pages' => (int)$t['page_count'], 'v' => substr($t['storage_key'], 0, 8)]; ?>
  <article class="tk-card<?= $t['is_published'] ? '' : ' is-hidden' ?>" data-row="<?= (int)$t['id'] ?>" data-find="<?= ex(mb_strtolower(html_entity_decode($t['title'] . ' ' . $t['speaker_name'] . ' ' . $t['event_title'], ENT_QUOTES))) ?>">
    <a href="../<?= ex(talkUrl($t, false)) ?>" target="_blank" class="tk-cover" tabindex="-1" aria-hidden="true"><img src="../<?= ex(talkCoverUrl($t)) ?>" alt="" loading="lazy">
      <span class="tk-tags"><?php if (!$t['is_published']): ?><span>Hidden</span><?php endif; ?><?php if ($t['access_level'] === 'member'): ?><span><i class="fa-solid fa-lock"></i> Members</span><?php endif; ?></span></a>
    <h3><a href="../<?= ex(talkUrl($t, false)) ?>" target="_blank"><?= ex($t['title']) ?></a></h3>
    <p data-info><?= implode(' · ', array_filter([ex($t['speaker_name']), (int)$t['page_count'] . ($t['kind'] === 'document' ? ' pages' : ' slides'), number_format((int)$t['views']) . ((int)$t['views'] === 1 ? ' view' : ' views')])) ?></p>
    <div class="tk-acts">
      <button type="button" data-amodal="tk-modal" data-edit='<?= ex(json_encode($edit, JSON_HEX_APOS)) ?>'><i class="fa-solid fa-pen"></i> Edit</button>
      <button type="button" data-copy="<?= ex(talkUrl($t)) ?>"><i class="fa-solid fa-link"></i> <span>Copy link</span></button>
      <details class="tk-menu"><summary aria-label="More for <?= ex($t['title']) ?>"><i class="fa-solid fa-ellipsis"></i></summary><div>
        <?php if ($t['blog_post_url']): ?><a href="<?= ex($t['blog_post_url']) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-wordpress"></i> Open blog post</a>
        <?php elseif ($blog && $t['is_published'] && $t['access_level'] === 'public'): ?><form method="POST" data-confirm="Post “<?= ex($t['title']) ?>” on <?= ex(blogHost($blog)) ?>?" data-confirm-ok="Post"><?= acsrfField() ?><input type="hidden" name="action" value="blog_post"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button><i class="fa-brands fa-wordpress"></i> Post to blog</button></form><?php endif; ?>
        <button type="button" data-copy="<?= htmlspecialchars(talkEmbedCode($t), ENT_QUOTES) ?>"><i class="fa-solid fa-code"></i> <span>Copy blog embed</span></button>
        <button type="button" data-replace="<?= (int)$t['id'] ?>"><i class="fa-solid fa-arrows-rotate"></i> Upload a new version</button>
        <form method="POST"><?= acsrfField() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button data-no-loading><i class="fa-solid <?= $t['is_published'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i> <?= $t['is_published'] ? 'Hide from the site' : 'Show on the site' ?></button></form>
        <form method="POST" data-confirm="Delete “<?= ex($t['title']) ?>”? Its link will stop working."><?= acsrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="is-danger"><i class="fa-solid fa-trash"></i> Delete</button></form>
      </div></details>
    </div>
  </article>
  <?php endforeach; ?>
  </div>
  <p class="tk-none" hidden>No talk matches that.</p>
</section>
<?php endif; ?>

<p class="tk-foot">Your PDF stays on your computer: only pictures of its pages are uploaded, so keep the original. Visitors can't download, copy or print the slides. No website can stop a screenshot, which is what the watermark is for: it shows the member number of whoever is reading.</p>
</div>

<?php adminModalOpen('tk-modal', 'Edit talk', '', ['form' => true, 'width' => '680px']); ?>
  <input type="hidden" name="action" value="save"><input type="hidden" name="id"><input type="hidden" name="cover_page">
  <div><span class="rarl-label">Thumbnail page</span><div id="e-strip"></div></div>
  <div><label class="rarl-label" for="e-title">Title</label><input id="e-title" name="title" required maxlength="300" class="rarl-input"></div>
  <div class="grid sm:grid-cols-2 gap-3">
    <div><label class="rarl-label" for="e-sp">Speaker</label><input id="e-sp" name="speaker_name" maxlength="255" class="rarl-input"></div>
    <div><label class="rarl-label" for="e-af">Affiliation</label><input id="e-af" name="speaker_affiliation" maxlength="255" class="rarl-input"></div>
    <div><label class="rarl-label" for="e-ev">Presented at</label><?php $eventSel('e-ev'); ?></div>
    <div><label class="rarl-label" for="e-to">Topic</label><?php $topicSel('e-to'); ?></div>
  </div>
  <div><label class="rarl-label" for="e-de">Short summary</label><textarea id="e-de" name="description" rows="4" class="rarl-input"></textarea></div>
  <?php $switches(); ?>
<?php adminModalClose('Save', '', true); ?>

<?php adminModalOpen('blog-modal', $blog ? 'Blog settings' : 'Connect the blog', $blog ? 'New talks are posted on ' . ex(blogHost($blog)) . ' as ' . ex($blog['user']) . '.' : 'New talks are then posted on the main website by themselves, with the slides inside the post.', ['form' => true, 'width' => '520px', 'autoopen' => !empty($_GET['blog'])]); ?>
  <input type="hidden" name="action" value="blog_save">
  <?php if ($blog): ?>
  <div><label class="rarl-label" for="b-status">New talks are</label><select id="b-status" name="blog_status" class="rarl-input"><option value="publish">Published on the blog straight away</option><option value="draft" <?= $blog['status'] === 'draft' ? 'selected' : '' ?>>Saved as a draft for you to check</option></select></div>
  <div><label class="rarl-label" for="b-cat">Blog category</label><select id="b-cat" name="blog_category" class="rarl-input"><option value="0">Blog default</option><?php foreach ($blog['categories'] as $cid => $cn): ?><option value="<?= (int)$cid ?>" <?= (int)$cid === (int)$blog['category'] ? 'selected' : '' ?>><?= ex($cn) ?></option><?php endforeach; ?></select></div>
  <?php else: ?>
  <ol class="text-sm list-decimal ps-5 space-y-1 text-[color:var(--muted-fg)]">
    <li>In WordPress, open Wordfence, All Options, and turn off “Disable WordPress application passwords”.</li>
    <li>Open Users, Profile, Application Passwords. Add one named “RARL Community” and copy it.</li>
    <li>Paste it below. This is not your WordPress login password, and you can revoke it there at any time.</li>
  </ol>
  <div><label class="rarl-label" for="b-url">Blog address</label><input id="b-url" name="blog_url" required class="rarl-input" value="https://rarl-lab.com"></div>
  <div><label class="rarl-label" for="b-user">WordPress username</label><input id="b-user" name="blog_user" required autocomplete="off" class="rarl-input"><p class="text-xs text-[color:var(--muted-fg)] mt-1">An Editor or Administrator account.</p></div>
  <div><label class="rarl-label" for="b-pass">Application password</label><input id="b-pass" name="blog_pass" type="password" required autocomplete="new-password" class="rarl-input"></div>
  <?php endif; ?>
<?php adminModalClose($blog ? 'Save' : 'Connect', $blog ? '<button type="submit" form="blog-off" class="rarl-btn">Disconnect</button>' : '', true); ?>
<form id="blog-off" method="POST" data-confirm="Disconnect the blog? Posts already there stay." data-confirm-ok="Disconnect"><?= acsrfField() ?><input type="hidden" name="action" value="blog_disconnect"></form>

<script type="module">
const CSRF = <?= json_encode($GLOBALS['acsrf']) ?>, MAX = <?= TALK_MAX_PAGES ?>;
const {readTitlePage, fromFileName} = await import(<?= json_encode('../assets/slide-info.js?v=' . (int)@filemtime(__DIR__ . '/../assets/slide-info.js')) ?>);
const $ = (s, r = document) => r.querySelector(s);
const drop = $('#tk-drop'), form = $('#tk-form'), rows = $('#tk-rows'), publish = $('#tk-publish'), statusEl = $('#tk-status');
let pdfjs, items = [], queue = Promise.resolve(), saving = false;

const lib = () => pdfjs ??= import(new URL('../libs/pdfjs/pdf.min.js', location.href)).then(m => {
  m.GlobalWorkerOptions.workerSrc = new URL('../libs/pdfjs/pdf.worker.min.js', location.href).href; return m;
});

async function api(step, data = {}, tries = 3) {
  const fd = new FormData(); fd.append('api', step); fd.append('acsrf', CSRF);
  for (const [k, v] of Object.entries(data)) v instanceof Blob ? fd.append(k, v, k + '.jpg') : fd.append(k, v ?? '');
  let r;
  try { r = await fetch('talks.php', {method: 'POST', body: fd}); }
  catch (e) { if (tries > 1) { await new Promise(f => setTimeout(f, 1200)); return api(step, data, tries - 1); } throw new Error('Connection lost. Check your internet and try again.'); }
  const j = await r.json().catch(() => null);
  if (r.ok && j) return j;
  if (r.status >= 500 && tries > 1) { await new Promise(f => setTimeout(f, 1200)); return api(step, data, tries - 1); }
  throw new Error(j?.error || 'The server did not accept the upload (' + r.status + ').');
}

const jpeg = (c, q) => new Promise((ok, no) => c.toBlob(b => b ? ok(b) : no(new Error('This browser could not convert the page.')), 'image/jpeg', q));
function shrink(src, w) {
  const c = document.createElement('canvas'); c.width = Math.min(w, src.width); c.height = Math.round(src.height * c.width / src.width);
  const x = c.getContext('2d'); x.imageSmoothingQuality = 'high'; x.drawImage(src, 0, 0, c.width, c.height); return c;
}

// Fingerprint of the file, to notice the same PDF under another name. Needs https; skipped without it.
async function fingerprint(file) {
  try { return [...new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer()))].map(b => b.toString(16).padStart(2, '0')).join(''); } catch { return ''; }
}
const field = (it, n) => $('[data-f=' + n + ']', it.el).value.trim();
async function checkDuplicates(it) {
  const turn = it.turn = (it.turn || 0) + 1;
  const found = await rarlDuplicates('talk', {title: field(it, 'title'), speaker_name: field(it, 'speaker_name'), file_hash: it.hash}, CSRF);
  if (turn !== it.turn) return;
  const twin = it.hash && items.find(o => o !== it && !o.gone && o.hash === it.hash && items.indexOf(o) < items.indexOf(it));
  if (twin) found.unshift({title: field(twin, 'title') || twin.file.name, where: 'this list', date: '', link: '#tk-form', why: 'The same PDF'});
  it.dup = found;
  $('.rarl-dup', it.el)?.remove();
  if (found.length) $('.tk-fields', it.el).append(rarlDuplicateNote(found));
}

// PDF → page pictures → server. onPage(done, total, smallPicture)
async function openPdf(file) {
  if (!/\.pdf$/i.test(file.name)) throw new Error(/\.pptx?$/i.test(file.name) ? 'This is a PowerPoint file. In PowerPoint choose File, Save As, PDF, then add the PDF here.' : 'Only PDF files can be added.');
  const m = await lib(); let doc;
  const base = new URL('../libs/pdfjs/', location.href).href;
  try { doc = await m.getDocument({data: await file.arrayBuffer(), cMapUrl: base + 'cmaps/', cMapPacked: true, standardFontDataUrl: base + 'standard_fonts/', isEvalSupported: false}).promise; }
  catch (e) { throw new Error(e?.name === 'PasswordException' ? 'This PDF has a password. Save a copy without one.' : 'This file could not be read as a PDF.'); }
  return doc;
}
async function convert(file, onPage, stopped = () => false) {
  const doc = await openPdf(file);
  if (doc.numPages > MAX) throw new Error('This PDF has ' + doc.numPages + ' pages. The limit is ' + MAX + '.');
  const {key} = await api('start');
  try {
    for (let n = 1; n <= doc.numPages; n++) {
      if (stopped()) throw new Error('Removed');
      const page = await doc.getPage(n), v1 = page.getViewport({scale: 1});
      const vp = page.getViewport({scale: v1.width >= v1.height ? 1920 / v1.width : Math.min(1500 / v1.width, 2200 / v1.height)});
      const c = document.createElement('canvas'); c.width = Math.round(vp.width); c.height = Math.round(vp.height);
      const x = c.getContext('2d', {alpha: false}); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height);
      await page.render({canvasContext: x, viewport: vp}).promise;
      const d = {key, n, full: await jpeg(c, .88), thumb: await jpeg(shrink(c, 360), .8)};
      if (n === 1) d.cover = await jpeg(shrink(c, 1000), .84);
      await api('page', d);
      onPage(n, doc.numPages, d.thumb);
      page.cleanup(); c.width = c.height = 0;
    }
  } catch (e) { api('cancel', {key}).catch(() => {}); throw e; }
  const pages = doc.numPages; doc.destroy();
  return {key, pages};
}

// A row of page pictures; the chosen one becomes the thumbnail.
function strip(onPick) {
  const el = document.createElement('div'); el.className = 'tk-strip'; el.setAttribute('role', 'radiogroup'); el.setAttribute('aria-label', 'Thumbnail page');
  const mark = n => el.querySelectorAll('button').forEach(b => { const on = +b.dataset.n === n; b.setAttribute('aria-checked', on); b.tabIndex = on ? 0 : -1; });
  el.addEventListener('click', e => { const b = e.target.closest('button'); if (b) { mark(+b.dataset.n); onPick(+b.dataset.n, b); } });
  el.addEventListener('keydown', e => { const d = {ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1}[e.key], b = d && (d > 0 ? document.activeElement.nextElementSibling : document.activeElement.previousElementSibling); if (d) e.preventDefault(); if (b) { b.focus(); b.click(); } });
  return {el, mark, add(n, src) {
    const b = document.createElement('button'); b.type = 'button'; b.dataset.n = n; b.tabIndex = -1; b.setAttribute('role', 'radio'); b.setAttribute('aria-checked', 'false'); b.setAttribute('aria-label', 'Page ' + n);
    const i = new Image(); i.loading = 'lazy'; i.alt = ''; i.src = src; const t = document.createElement('span'); t.textContent = n; b.append(i, t); el.append(b); return b;
  }, show(n) { const b = $('[data-n="' + n + '"]', el); if (b) el.scrollLeft = b.offsetLeft - el.offsetLeft - 40; }};
}

function refresh() {
  const live = items.filter(i => !i.saved), busy = live.some(i => i.state === 'busy'), ok = live.filter(i => i.state === 'ready');
  form.hidden = !items.length;
  publish.disabled = saving || busy || !ok.length;
  publish.textContent = form.hidden_.checked ? 'Save as hidden' : ok.length > 1 ? 'Publish ' + ok.length + ' talks' : 'Publish';
  statusEl.textContent = saving ? 'Saving…' : busy ? 'Preparing pages, ' + ok.length + ' of ' + live.length + ' ready' : ok.length ? (ok.length === 1 ? '1 talk' : ok.length + ' talks') + ' ready' : '';
  drop.classList.toggle('is-small', !!items.length);
}
form.hidden_ = form.elements.namedItem('hidden'); form.hidden_.addEventListener('change', refresh);

const coverAll = $('#n-cover');
let reading = Promise.resolve();
function add(file) {
  const el = document.createElement('article'), it = {state: 'busy', el, file, cover: 1, titlePage: 1, thumbs: []}; items.push(it);
  el.className = 'tk-new';
  el.innerHTML = '<div class="tk-stage"><div class="tk-cover is-empty"><i class="fa-solid fa-file-pdf"></i><img alt="" hidden></div><div class="tk-prog"><i></i></div></div>'
    + '<div class="tk-fields"><button type="button" class="tk-remove" title="Remove" aria-label="Remove this talk"><i class="fa-solid fa-xmark"></i></button>'
    + '<textarea class="tk-title" data-f="title" rows="1" maxlength="300" aria-label="Title" placeholder="Reading the title page…"></textarea>'
    + '<div class="tk-who"><label><i class="fa-solid fa-user" aria-hidden="true"></i><input data-f="speaker_name" maxlength="255" aria-label="Speaker" placeholder="Speaker"></label><label><i class="fa-solid fa-building-columns" aria-hidden="true"></i><input data-f="speaker_affiliation" maxlength="255" aria-label="Affiliation" placeholder="Affiliation"></label></div>'
    + '<p class="tk-note" data-read></p><div data-strip><p class="tk-strip-label">Thumbnail</p></div><p class="tk-note" data-note role="status">Waiting…</p></div>';
  const note = $('[data-note]', el), read = $('[data-read]', el), bar = $('.tk-prog i', el), cover = $('.tk-cover', el), big = $('img', cover), title = $('.tk-title', el);
  const grow = () => { title.style.height = 'auto'; title.style.height = title.scrollHeight + 'px'; };
  title.addEventListener('input', grow); title.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
  const pick = n => {   // shows page n as the thumbnail once its picture exists
    it.cover = n; st.mark(n); if (it.thumbs[n]) { big.src = it.thumbs[n]; big.hidden = false; cover.classList.remove('is-empty'); }
  };
  const st = strip(n => { it.picked = true; pick(n); });
  $('[data-strip]', el).append(st.el);
  it.wanted = () => coverAll.value === 'auto' ? it.titlePage : +coverAll.value;
  it.auto = () => { if (it.picked) return; const n = it.wanted(); pick(n); st.show(n); };
  $('.tk-remove', el).onclick = () => { it.gone = true; if (it.key) api('cancel', {key: it.key}).catch(() => {}); it.thumbs.forEach(u => URL.revokeObjectURL(u)); items = items.filter(x => x !== it); el.remove(); refresh(); };
  rows.append(el); refresh();
  el.addEventListener('input', e => { if (e.target.dataset.f) { e.target.dataset.typed = '1'; } });

  // Title, speaker and affiliation first: it is quick, so all rows fill in while pages are still being prepared.
  const info = reading = reading.then(async () => {
    let r = {...fromFileName(file.name), affiliation: '', page: 1, from: 'file'};
    if (!it.gone && /\.pdf$/i.test(file.name)) try { const doc = await openPdf(file); r = await readTitlePage(doc, file.name); doc.destroy(); } catch {}
    if (it.gone) return;
    title.placeholder = 'Title of the talk';
    for (const [k, v] of [['title', r.title], ['speaker_name', r.speaker], ['speaker_affiliation', r.affiliation]]) { const f = $('[data-f=' + k + ']', el); if (!f.dataset.typed) f.value = v; }
    grow(); it.titlePage = r.page; it.auto();
    const missing = [!r.speaker && 'speaker', !r.affiliation && 'affiliation'].filter(Boolean);
    read.textContent = r.from === 'file' ? 'This PDF has no title page we could read, so the title is its file name.' : 'Read from page ' + r.page + '. ' + (missing.length ? 'No ' + missing.join(' or ') + ' found there, so please add it if you know it.' : 'Give it a quick check.');
    read.classList.toggle('is-warn', r.from === 'file' || !r.speaker);
  });
  it.checked = Promise.all([info, fingerprint(file)]).then(([, h]) => { it.hash = h; return checkDuplicates(it); });
  el.addEventListener('change', e => { if (/^(title|speaker_name)$/.test(e.target.dataset.f)) it.checked = checkDuplicates(it); });
  // One file at a time keeps memory use low on long lists.
  queue = queue.then(async () => {
    if (it.gone) return;
    try {
      const r = await convert(file, (n, total, small) => {
        bar.style.width = n / total * 100 + '%'; note.textContent = 'Preparing page ' + n + ' of ' + total;
        st.add(n, it.thumbs[n] = URL.createObjectURL(small));
        if (n === 1 || n === it.cover) { const c = it.cover; if (it.thumbs[c]) pick(c); else { big.src = it.thumbs[1]; big.hidden = false; cover.classList.remove('is-empty'); } }
      }, () => it.gone);
      if (it.gone) { api('cancel', {key: r.key}).catch(() => {}); return; }
      Object.assign(it, r, {state: 'ready'}); await info;
      if (it.cover > r.pages) pick(it.titlePage);
      st.show(it.cover); el.classList.add('is-ready'); note.textContent = r.pages + (r.pages === 1 ? ' page' : ' pages') + ', ready to publish';
    } catch (e) { it.state = 'failed'; if (!it.gone) { note.textContent = e.message; note.classList.add('is-bad'); read.textContent = ''; $('.tk-prog', el).remove(); $('[data-strip]', el).remove(); } }
    refresh();
  });
}
coverAll.onchange = () => items.forEach(i => { if (i.state === 'failed') return; i.picked = false; if (i.pages && i.wanted() > i.pages) return; i.auto(); });

const input = $('#tk-files');
input.onchange = () => { [...input.files].forEach(add); input.value = ''; };
['dragover', 'dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.toggle('over', t === 'dragover'); if (t === 'drop') [...e.dataTransfer.files].forEach(add); }));

form.addEventListener('submit', async e => {
  e.preventDefault(); if (saving) return;
  const todo = items.filter(i => i.state === 'ready' && !i.saved);
  const blank = todo.find(i => !$('[data-f=title]', i.el).value.trim());
  if (blank) { $('[data-f=title]', blank.el).focus(); statusEl.textContent = 'Every talk needs a title.'; return; }
  saving = true; refresh();
  await Promise.all(todo.map(i => i.checked));
  const dup = todo.flatMap(i => (i.dup || []).slice(0, 1));
  if (dup.length && !await rarlDuplicateAsk(dup, 'Publish anyway')) { saving = false; refresh(); return; }
  const shared = Object.fromEntries(new FormData(form));
  try {
    for (const i of todo) {
      const f = Object.fromEntries([...i.el.querySelectorAll('[data-f]')].map(x => [x.dataset.f, x.value]));
      i.id = (await api('finish', {...shared, ...f, key: i.key, pages: i.pages, cover_page: i.cover, file_hash: i.hash})).id; i.saved = true;
    }
  } catch (err) { saving = false; refresh(); statusEl.textContent = err.message; return; }
  const done = $('#tk-done'); window.onbeforeunload = null; saving = 'leaving';
  done.elements.namedItem('ids').value = items.filter(i => i.saved).map(i => i.id).join(',');
  const on = id => $(id)?.checked && !form.hidden_.checked ? '1' : '';
  done.elements.namedItem('to_updates').value = on('#tk-updates'); done.elements.namedItem('to_blog').value = on('#tk-blog');
  done.submit();
});
window.addEventListener('beforeunload', e => { if (saving !== 'leaving' && items.some(i => !i.saved && i.state !== 'failed')) e.preventDefault(); });

// ── Existing talks ──
document.querySelectorAll('[data-copy]').forEach(b => b.onclick = async () => {
  const s = $('span', b), old = s.dataset.old ??= s.textContent;
  try { await navigator.clipboard.writeText(b.dataset.copy); s.textContent = 'Copied'; } catch { prompt('Copy this', b.dataset.copy); }
  setTimeout(() => s.textContent = old, 1800);
});
const ef = $('#tk-modal form');
document.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => {
  const {pages, v, ...d} = JSON.parse(b.dataset.edit); ef.reset();
  const st = strip(n => ef.elements.namedItem('cover_page').value = n);
  for (let n = 1; n <= pages; n++) st.add(n, 'talks.php?thumb=' + d.id + '&n=' + n + '&v=' + v);
  $('#e-strip').replaceChildren(st.el); st.mark(d.cover_page); setTimeout(() => st.show(d.cover_page), 60);
  for (const [k, v] of Object.entries(d)) { const f = ef.elements.namedItem(k); if (f.type === 'checkbox') f.checked = v; else f.value = v ?? ''; }
}));
document.addEventListener('click', e => document.querySelectorAll('.tk-menu[open]').forEach(m => { if (!m.contains(e.target) || (e.target.closest('button') && !e.target.closest('[data-copy]'))) m.open = false; }));
document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.tk-menu[open]').forEach(m => { m.open = false; $('summary', m).focus(); }); });
const find = $('#tk-find');
if (find) find.oninput = () => { const q = find.value.trim().toLowerCase(); let n = 0; document.querySelectorAll('.tk-card').forEach(c => { c.hidden = !c.dataset.find.includes(q); n += !c.hidden; }); $('.tk-none').hidden = n > 0; };
const rep = $('#tk-replace'); let repId = 0;
document.querySelectorAll('[data-replace]').forEach(b => b.onclick = () => { repId = b.dataset.replace; rep.click(); });
rep.onchange = async () => {
  const file = rep.files[0]; rep.value = ''; if (!file) return;
  const info = $('[data-row="' + repId + '"] [data-info]');
  try {
    const r = await convert(file, (n, t) => info.textContent = 'New version: page ' + n + ' of ' + t);
    await api('finish', {key: r.key, pages: r.pages, file_hash: await fingerprint(file), replace: repId}); location.reload();
  } catch (e) { info.textContent = e.message; info.style.color = '#b91c1c'; }
};
</script>
<?php }, 'talks', 'Talks & slides');
