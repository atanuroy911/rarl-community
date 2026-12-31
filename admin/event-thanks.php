<?php
/**
 * RARL Admin — after an event: see and send the thank-you email.
 * Nothing is sent until the button is pressed. See libs/EventThanks.php.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
$pdo = db();
$id = (int)($_REQUEST['event'] ?? 0);
$s = $pdo->prepare('SELECT * FROM events WHERE id = ?'); $s->execute([$id]); $event = $s->fetch();
if (!$event) { $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Event not found.']; header('Location: events.php'); exit; }

$waiting = thanksWaiting($id);
$note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 3000)) ?: thanksDefaultNote();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && adminCsrfOk()) {
    $do = $_POST['do'] ?? '';
    if ($do === 'preview') {   // the email as it will look, for the frame on this page
        $to = array_key_first($waiting) ?? ADMIN_EMAIL;
        echo '<!DOCTYPE html><meta charset="utf-8"><base target="_blank"><body style="margin:0;padding:12px;background:#f4f4f5">' . thanksEmail($event, $to, $waiting[$to] ?? 'Name', $note)[1]; exit;
    }
    if (!eventIsPast($event)) $_SESSION['flash'] = ['type' => 'error', 'msg' => 'This event has not finished yet.'];
    elseif ($do === 'test') {
        [$subject, $html] = thanksEmail($event, ADMIN_EMAIL, 'RARL Admin', $note);
        queueEmail(newEmailBatch(), 'Test', ADMIN_EMAIL, 'RARL Admin', '[TEST] ' . $subject, $html);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'A test is on its way to ' . ADMIN_EMAIL . '.'];
        $_SESSION['thanks_note'] = [$id, $note];
    } elseif ($do === 'send') {
        $n = thanksSend($event, $note);
        $_SESSION['flash'] = $n ? ['type' => 'success', 'msg' => $n . ' thank-you email' . ($n === 1 ? ' is' : 's are') . ' being sent.'] : ['type' => 'error', 'msg' => 'Everyone already has it.'];
    }
    header('Location: event-thanks.php?event=' . $id); exit;
}
if (($_SESSION['thanks_note'][0] ?? 0) === $id) $note = $_SESSION['thanks_note'][1];
unset($_SESSION['thanks_note']);

$f = $pdo->prepare('SELECT COUNT(*) FROM event_thanks WHERE event_id = ?'); $f->execute([$id]); $all = (int)$f->fetchColumn();
$open = $pdo->prepare("SELECT (SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND status = 'registered') + (SELECT COUNT(*) FROM event_guest_registrations WHERE event_id = ? AND status = 'registered')");
$open->execute([$id, $id]); $open = (int)$open->fetchColumn();
$slides = count(talksList(['event' => $id])); $photos = count(eventPhotos($id));
$video = (bool)$pdo->query("SELECT 1 FROM videos WHERE is_published = 1 AND event_id = {$id} LIMIT 1")->fetchColumn() || $event['recording_url'];

adminWrap(function () use ($event, $id, $waiting, $note, $all, $open, $slides, $photos, $video) {
    adminFlash();
    $n = count($waiting); $past = eventIsPast($event);
    $line = fn(bool $ok, string $yes, string $no, string $href, string $cta) => '<li class="flex items-center gap-3 py-2"><i class="fa-solid ' . ($ok ? 'fa-circle-check text-green-600' : 'fa-circle-minus text-gray-400') . '"></i><span class="flex-1">' . ($ok ? $yes : $no) . '</span>' . ($ok ? '' : '<a href="' . $href . '" class="text-sm font-semibold underline underline-offset-4">' . $cta . '</a>') . '</li>';
?>
<a href="event-registrations.php?event=<?= $id ?>" class="inline-flex items-center gap-1.5 text-sm text-[color:var(--muted-fg)] mb-3"><i class="fa-solid fa-arrow-left text-xs"></i> Attendees</a>
<div class="rarl-page-head"><div><h1>Thank-you email</h1><p><?= ex($event['title']) ?></p></div></div>

<?php if ($past && !$n && $all): ?><p class="text-sm text-[color:var(--muted-fg)]">Sent to <?= $all ?> <?= $all === 1 ? 'person' : 'people' ?>, everyone who came. If you mark more people as attended, you can send it to them here.</p>
<?php elseif (!$past): ?><p class="rarl-card p-5">This event has not finished yet. Come back afterwards to thank the people who came.</p>
<?php elseif (!$n): ?><div class="rarl-card rarl-empty"><p class="font-semibold text-[color:var(--fg)]">Nobody is marked as attended yet</p><p class="mt-1">The email goes to people marked as attended and to everyone with a certificate for this event.</p><a href="event-registrations.php?event=<?= $id ?>" class="rarl-btn rarl-btn-primary mt-4">Mark attendance</a></div>
<?php else: ?>
<form method="POST" id="th" class="grid xl:grid-cols-[minmax(0,1fr)_minmax(0,1.25fr)] gap-6 items-start">
  <?= acsrfField() ?><input type="hidden" name="event" value="<?= $id ?>">
  <div class="rarl-card p-5 sm:p-6 space-y-6">
    <div><h2 class="rarl-card-title"><?= $n ?> <?= $n === 1 ? 'person' : 'people' ?><?= $all ? ' still to thank' : ' came' ?></h2>
      <p class="text-sm text-[color:var(--muted-fg)] mt-1">Each gets one email, never two.<?= $open ? ' <b>' . $open . '</b> registered ' . ($open === 1 ? 'person is' : 'people are') . ' not marked yet and will not get it: <a class="underline" href="event-registrations.php?event=' . $id . '&amp;tab=registered">mark attendance</a>.' : '' ?></p></div>
    <div><label class="rarl-label" for="th-note">Your message</label><textarea id="th-note" name="note" rows="6" maxlength="3000" class="rarl-input"><?= ex($note) ?></textarea></div>
    <div><span class="rarl-label">On the event page</span><ul class="text-sm">
      <?= $line($slides > 0, $slides === 1 ? 'Slides of 1 talk' : "Slides of {$slides} talks", 'No slides yet', 'talks.php', 'Add') ?>
      <?= $line((bool)$video, 'Recording', 'No recording yet', 'videos.php', 'Add') ?>
      <?= $line($photos > 0, $photos === 1 ? '1 photo' : "{$photos} photos", 'No photos yet', 'event-photos.php?event=' . $id, 'Add') ?>
      <?php if (!$event['is_active']): ?><li class="py-2 text-amber-800"><i class="fa-solid fa-eye-slash"></i> This event is hidden, so the email has no link to its page.</li><?php endif; ?>
    </ul></div>
    <div class="flex flex-wrap gap-2">
      <button name="do" value="send" class="rarl-btn rarl-btn-primary" data-confirm="Send the thank-you email to <?= $n ?> <?= $n === 1 ? 'person' : 'people' ?> now?"><i class="fa-solid fa-paper-plane"></i> Send to <?= $n ?> <?= $n === 1 ? 'person' : 'people' ?></button>
      <button name="do" value="test" class="rarl-btn"><i class="fa-solid fa-flask"></i> Send me a test</button>
    </div>
    <?php if ($n > MAIL_HOURLY_LIMIT && MAIL_HOURLY_LIMIT > 0): ?><p class="text-sm text-[color:var(--muted-fg)]">Your host allows <?= MAIL_HOURLY_LIMIT ?> emails an hour, so this takes about <?= ceil($n / MAIL_HOURLY_LIMIT) ?> hours. It continues by itself.</p><?php endif; ?>
  </div>
  <div><span class="rarl-label">What they get</span><iframe id="th-view" title="Preview of the email" sandbox="allow-popups allow-popups-to-escape-sandbox" class="w-full rounded-2xl border border-[color:var(--border)] bg-white" style="height:780px"></iframe></div>
</form>
<script>
(function () {
  var f = document.getElementById('th'), v = document.getElementById('th-view'), t, seq = 0;
  function draw() {
    var d = new FormData(f), n = ++seq; d.append('do', 'preview');
    fetch('event-thanks.php', {method: 'POST', body: d}).then(function (r) { return r.text(); }).then(function (h) { if (n === seq) v.srcdoc = h; });
  }
  f.note.addEventListener('input', function () { clearTimeout(t); t = setTimeout(draw, 400); });
  draw();
})();
</script>
<?php endif; ?>
<?php
}, 'events', 'Thank-you email');
