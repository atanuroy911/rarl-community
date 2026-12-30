<?php
/**
 * RARL Admin — Inbox: read and answer the lab's mailboxes here. The page itself is
 * drawn by assets/inbox.js from admin/inbox-api.php; this file holds the frame and
 * the mailbox settings.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
$pdo = db();
$ready = mailboxesReady();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && adminCsrfOk()) {
    $id = (int)($_POST['id'] ?? 0); $old = $id ? mailbox($id) : null; $action = $_POST['action'] ?? '';
    if ($action === 'save_mailbox') {
        $p = array_map(fn($x) => is_string($x) ? $x : '', $_POST);
        try {
            $pass = $p['password'] ?? ''; $email = strtolower(trim($p['email'] ?? ''));
            if ($id && !$old) throw new RuntimeException('That mailbox was removed.');
            $same = $old && $email === $old['email'] && $pass === '';
            foreach (['username', 'imap_host', 'imap_port', 'smtp_host', 'smtp_port'] as $k) $same = $same && (trim($p[$k] ?? '') === '' || trim($p[$k]) === (string)$old[$k]);
            if ($same) $row = ['name' => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $p['name'] ?? '')), 0, 120)];
            else {
                // A saved password is only ever used with the server and account it was entered for.
                if ($pass === '') throw new RuntimeException('Enter the password again when you change the address or server.');
                $dup = $pdo->prepare('SELECT 1 FROM mailboxes WHERE email = ? AND id <> ?'); $dup->execute([$email, $id]);
                if ($dup->fetchColumn()) throw new RuntimeException('This mailbox is already connected.');
                $row = mailboxCheck($p);
            }
            $row['signature'] = mb_substr(trim(str_replace("\r\n", "\n", $p['signature'] ?? '')), 0, 2000) ?: null;
            if ($id) $pdo->prepare('UPDATE mailboxes SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($row))) . ' WHERE id = ?')->execute([...array_values($row), $id]);
            else { $pdo->prepare('INSERT INTO mailboxes (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row)); $id = (int)$pdo->lastInsertId(); }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => $old ? 'Mailbox saved.' : "{$row['email']} is connected."];
        } catch (RuntimeException $e) {
            unset($p['password'], $p['acsrf'], $p['action']);
            $_SESSION['mailbox_draft'] = $p;
            $_SESSION['flash'] = ['type' => 'error', 'msg' => $e->getMessage()];
        }
    } elseif ($action === 'remove_mailbox' && $old) {
        $pdo->prepare('DELETE FROM mailboxes WHERE id = ?')->execute([$id]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => "{$old['email']} is disconnected. Its mail stays on the mail server."]; $id = 0;
    }
    header('Location: inbox.php' . ($id ? '?box=' . $id : '')); exit;
}

$boxes = mailboxes();
$draft = $_SESSION['mailbox_draft'] ?? null; unset($_SESSION['mailbox_draft']);
$safe = array_map(fn($b) => ['id' => (int)$b['id'], 'email' => $b['email'], 'name' => $b['name'], 'signature' => (string)$b['signature'], 'username' => $b['username'], 'imap_host' => $b['imap_host'], 'imap_port' => (int)$b['imap_port'], 'smtp_host' => $b['smtp_host'], 'smtp_port' => (int)$b['smtp_port']], $boxes);
$cur = (int)($_GET['box'] ?? 0); if (!in_array($cur, array_column($safe, 'id'), true)) $cur = $safe[0]['id'] ?? 0;
$twoStep = setting('admin_totp_enabled') === '1';
$asset = fn(string $f) => '../assets/' . $f . '?v=' . (string)@filemtime(__DIR__ . '/../assets/' . $f);

adminWrap(function () use ($ready, $safe, $cur, $draft, $twoStep, $asset) {
    adminFlash(); ?>
<link rel="stylesheet" href="<?= $asset('inbox.css') ?>"/>
<?php if (!$ready): ?><div class="rarl-page-head"><div><h1>Inbox</h1></div></div><div class="rarl-card p-5 text-sm">Run the pending database update first (Database page).</div><?php return; endif; ?>
<div class="rarl-page-head">
  <div><h1>Inbox</h1><?php if (!$safe): ?><p>Read and answer the lab's email here, from any of its addresses.</p><?php endif; ?></div>
  <?php if ($safe): ?>
  <div class="flex flex-wrap items-center gap-2">
    <label class="sr-only" for="ib-box">Mailbox</label>
    <select id="ib-box" class="rarl-input !w-auto max-w-[16rem]"><?php foreach ($safe as $b): ?><option value="<?= $b['id'] ?>" <?= $b['id'] === $cur ? 'selected' : '' ?>><?= ex($b['email']) ?></option><?php endforeach; ?></select>
    <button type="button" class="rarl-btn" data-amodal="mb-modal" data-mb-edit aria-label="Settings" title="Mailbox settings"><i class="fa-solid fa-gear"></i> <span class="hidden sm:inline">Settings</span></button>
    <button type="button" class="rarl-btn" data-amodal="mb-modal" data-mb-new aria-label="Add mailbox" title="Add mailbox"><i class="fa-solid fa-plus"></i> <span class="hidden sm:inline">Add mailbox</span></button>
    <button type="button" class="rarl-btn rarl-btn-primary" id="ib-new"><i class="fa-solid fa-pen"></i> New email</button>
  </div>
  <?php endif; ?>
</div>
<?php if (!$twoStep): ?>
<div class="mb-4 flex flex-wrap items-center gap-3 px-4 py-3 rounded-[var(--radius)] border border-amber-300 bg-amber-50 text-amber-900 text-sm"><i class="fa-solid fa-shield-halved"></i><span class="flex-1 min-w-[14rem]">Anyone with the admin password can read these mailboxes. Turn on two-step sign-in to protect them.</span><a href="security.php" class="rarl-btn rarl-btn-sm">Turn on</a></div>
<?php endif; ?>

<?php if (!$safe): ?>
<div class="rarl-card rarl-empty"><i class="fa-solid fa-inbox text-3xl mb-3 block"></i><p class="font-semibold text-[color:var(--fg)]">Connect your first mailbox</p><p class="mt-1 max-w-md mx-auto">You need its address and password. Mail stays on your mail server, so your phone and webmail keep working as before.</p><button type="button" class="rarl-btn rarl-btn-primary mt-4" data-amodal="mb-modal" data-mb-new><i class="fa-solid fa-plus"></i> Add mailbox</button></div>
<?php else: ?>
<div class="ib rarl-card" id="ib" data-view="list">
  <nav class="ib-folders" id="ib-folders" aria-label="Folders"></nav>
  <section class="ib-list" aria-label="Messages">
    <div class="ib-tools">
      <button type="button" class="rarl-icon-btn ib-only-small" id="ib-menu" title="Folders" aria-label="Folders"><i class="fa-solid fa-bars"></i></button>
      <form id="ib-search" role="search" class="flex-1 min-w-0"><input type="search" name="q" class="rarl-input" placeholder="Search this folder" aria-label="Search this folder"></form>
      <button type="button" class="rarl-icon-btn" id="ib-reload" title="Check for new mail" aria-label="Check for new mail"><i class="fa-solid fa-rotate"></i></button>
    </div>
    <div class="ib-sub"><label class="flex items-center gap-2"><input type="checkbox" id="ib-all" aria-label="Select all"></label>
      <div id="ib-filters" class="flex gap-1" role="group" aria-label="Show"><button type="button" data-filter="" aria-pressed="true">All</button><button type="button" data-filter="unread" aria-pressed="false">Unread</button><button type="button" data-filter="starred" aria-pressed="false">Starred</button></div>
      <div id="ib-bulk" class="flex gap-0.5 ms-auto" hidden></div></div>
    <div class="ib-rows" id="ib-rows" aria-live="polite"></div>
  </section>
  <article class="ib-read" id="ib-read" aria-label="Message"></article>
</div>

<dialog class="ib-compose" id="ib-compose" aria-labelledby="ib-c-title"><form>
  <header><h2 id="ib-c-title">New email</h2><button type="button" class="rarl-icon-btn" data-c="close" title="Close and keep as a draft" aria-label="Close"><i class="fa-solid fa-xmark"></i></button></header>
  <div class="ib-c-fields">
    <label><span>From</span><select name="box"><?php foreach ($safe as $b): ?><option value="<?= $b['id'] ?>"><?= ex(($b['name'] !== '' ? $b['name'] . ' ' : '') . '<' . $b['email'] . '>') ?></option><?php endforeach; ?></select></label>
    <label><span>To</span><input name="to" autocomplete="off" spellcheck="false"><button type="button" data-c="cc">Cc, Bcc</button></label>
    <label data-cc hidden><span>Cc</span><input name="cc" autocomplete="off" spellcheck="false"></label>
    <label data-cc hidden><span>Bcc</span><input name="bcc" autocomplete="off" spellcheck="false"></label>
    <label><span>Subject</span><input name="subject" maxlength="500" autocomplete="off"></label>
    <ul class="ib-people" id="ib-people" hidden></ul>
  </div>
  <iframe id="ib-editor" title="Message"></iframe>
  <div class="ib-c-files" id="ib-c-files"></div>
  <p class="ib-c-note" role="alert" hidden></p>
  <footer>
    <button type="submit" class="rarl-btn rarl-btn-primary"><i class="fa-solid fa-paper-plane"></i> <span>Send</span></button>
    <div class="ib-c-tools"><?php foreach (['bold' => ['fa-bold', 'Bold'], 'italic' => ['fa-italic', 'Italic'], 'insertUnorderedList' => ['fa-list-ul', 'List'], 'createLink' => ['fa-link', 'Link']] as $k => [$i, $l]): ?><button type="button" class="rarl-icon-btn" data-cmd="<?= $k ?>" title="<?= $l ?>" aria-label="<?= $l ?>"><i class="fa-solid <?= $i ?>"></i></button><?php endforeach; ?>
      <label class="rarl-icon-btn" title="Attach files"><i class="fa-solid fa-paperclip"></i><span class="sr-only">Attach files</span><input type="file" multiple class="sr-only" id="ib-attach" data-no-chip></label></div>
    <button type="button" class="rarl-icon-btn danger" data-c="discard" title="Discard" aria-label="Discard"><i class="fa-solid fa-trash"></i></button>
  </footer>
</form></dialog>
<?php endif; ?>

<?php adminModalOpen('mb-modal', '<span data-mb-title>Add a mailbox</span>', 'The password is stored encrypted and used only to reach this mailbox.', ['form' => true, 'width' => '540px', 'autoopen' => (bool)$draft]); ?>
  <input type="hidden" name="action" value="save_mailbox"><input type="hidden" name="id" value="">
  <div class="grid sm:grid-cols-2 gap-3">
    <div><label class="rarl-label" for="mb-email">Email address</label><input id="mb-email" name="email" type="email" required autocomplete="off" class="rarl-input" placeholder="info@rarl-lab.com"></div>
    <div><label class="rarl-label" for="mb-pass">Password</label><input id="mb-pass" name="password" type="password" autocomplete="new-password" class="rarl-input"></div>
  </div>
  <p class="text-xs text-[color:var(--muted-fg)]" data-mb-hint>The mailbox password from cPanel. For Gmail, use an app password.</p>
  <div><label class="rarl-label" for="mb-name">Sender name</label><input id="mb-name" name="name" maxlength="120" class="rarl-input" placeholder="RARL Community"></div>
  <div><label class="rarl-label" for="mb-sig">Signature <span class="font-normal text-[color:var(--muted-fg)]">(optional)</span></label><textarea id="mb-sig" name="signature" rows="3" maxlength="2000" class="rarl-input"></textarea></div>
  <details><summary class="text-sm font-semibold cursor-pointer">Server settings</summary>
    <p class="text-xs text-[color:var(--muted-fg)] mt-2">Leave empty to find them automatically.</p>
    <div class="grid grid-cols-[1fr_6rem] gap-3 mt-2">
      <div><label class="rarl-label" for="mb-ih">Incoming server (IMAP)</label><input id="mb-ih" name="imap_host" class="rarl-input" autocomplete="off"></div><div><label class="rarl-label" for="mb-ip">Port</label><input id="mb-ip" name="imap_port" inputmode="numeric" class="rarl-input" placeholder="993"></div>
      <div><label class="rarl-label" for="mb-sh">Outgoing server (SMTP)</label><input id="mb-sh" name="smtp_host" class="rarl-input" autocomplete="off"></div><div><label class="rarl-label" for="mb-sp">Port</label><input id="mb-sp" name="smtp_port" inputmode="numeric" class="rarl-input" placeholder="465"></div>
      <div class="col-span-2"><label class="rarl-label" for="mb-user">Username, if it isn't the address</label><input id="mb-user" name="username" autocomplete="off" class="rarl-input"></div>
    </div></details>
<?php adminModalClose('Save', '<button type="submit" form="mb-remove" class="rarl-btn" data-mb-remove hidden>Disconnect</button>', true); ?>
<form id="mb-remove" method="POST" data-confirm="Disconnect this mailbox? Its mail stays on the mail server." data-confirm-ok="Disconnect"><?= acsrfField() ?><input type="hidden" name="action" value="remove_mailbox"><input type="hidden" name="id" value=""></form>

<script>window.INBOX = <?= json_encode(['csrf' => $GLOBALS['acsrf'], 'boxes' => $safe, 'box' => $cur, 'draft' => $draft, 'to' => (string)($_GET['to'] ?? ''), 'max' => MAILBOX_MAX_FILES], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $asset('inbox.js') ?>"></script>
<?php }, 'inbox', 'Inbox');
