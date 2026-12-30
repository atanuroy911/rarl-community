<?php
/**
 * RARL Admin — photos of one event, shown on its page (events.php?event=ID).
 * The browser shrinks each photo before sending it, so phone pictures of any
 * size work; the server saves it again as a JPEG without camera or location data.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
$pdo = db();
$id = (int)($_REQUEST['event'] ?? 0);
$s = $pdo->prepare('SELECT * FROM events WHERE id = ?'); $s->execute([$id]); $event = $s->fetch();
if (!$event) { $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Event not found.']; header('Location: events.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $a, int $code = 200): never { http_response_code($code); echo json_encode($a); exit; };
    if (!adminCsrfOk()) $out(['error' => 'Your sign-in expired. Reload the page and sign in again.'], 403);
    if (($_POST['action'] ?? '') === 'delete') { eventPhotosDelete($id, max(1, (int)($_POST['photo'] ?? 0))); $out(['ok' => true]); }
    session_write_close();
    $f = $_FILES['photo'] ?? null;
    $info = $f && $f['error'] === UPLOAD_ERR_OK && $f['size'] < 8 * 1048576 ? @getimagesize($f['tmp_name']) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 12000000) $out(['error' => 'That picture did not arrive.'], 422);
    $new = eventPhotoAdd($id, $f['tmp_name']);
    if (!$new) $out(['error' => 'The server could not save that picture.'], 500);
    foreach (eventPhotos($id) as $p) if ((int)$p['id'] === $new) $out(['ok' => true, 'id' => $new, 'thumb' => eventPhotoUrl($p, true)]);
    $out(['error' => 'The server could not save that picture.'], 500);
}

$photos = eventPhotos($id);
adminWrap(function () use ($event, $photos, $id) {
    adminFlash();
?>
<link rel="stylesheet" href="../assets/talks-admin.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/talks-admin.css') ?>"/>
<a href="events.php<?= eventIsPast($event) ? '?tab=past' : '' ?>" class="inline-flex items-center gap-1.5 text-sm text-[color:var(--muted-fg)] mb-3"><i class="fa-solid fa-arrow-left text-xs"></i> Events</a>
<div class="tk-studio">
<div class="rarl-page-head">
  <div><h1>Photos</h1><p><?= ex($event['title']) ?></p></div>
  <a href="../<?= ex(eventUrl($event, false)) ?>#photos" target="_blank" class="rarl-btn"><i class="fa-solid fa-arrow-up-right-from-square"></i> View event page</a>
</div>
<label class="tk-drop" id="ph-drop">
  <input type="file" id="ph-files" accept="image/jpeg,image/png,image/webp" multiple>
  <span class="tk-drop-text">
    <span class="tk-drop-title">Drop photos here</span>
    <span class="tk-drop-sub">They go live on the event page straight away. Add photos people are happy to be seen in.</span>
    <span class="tk-drop-btn"><i class="fa-solid fa-plus"></i> Choose photos</span>
    <span class="tk-drop-hint" id="ph-status" role="status">JPG, PNG or WebP, any size.</span>
  </span>
</label>
<ul id="ph-grid" class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-5 gap-3 mt-6">
  <?php foreach ($photos as $p): ?><li class="relative" data-id="<?= (int)$p['id'] ?>"><img src="<?= ex(eventPhotoUrl($p, true)) ?>" alt="" loading="lazy" class="w-full aspect-[4/3] object-cover rounded-xl"><button type="button" class="rarl-icon-btn !absolute top-2 right-2 !bg-white/90 !text-gray-800" data-del aria-label="Remove photo"><i class="fa-solid fa-trash"></i></button></li><?php endforeach; ?>
</ul>
</div>
<script>
(function () {
  var CSRF = <?= json_encode($GLOBALS['acsrf']) ?>, input = document.getElementById('ph-files'), drop = document.getElementById('ph-drop'), grid = document.getElementById('ph-grid'), st = document.getElementById('ph-status'), busy = false;
  function send(data) {
    var fd = new FormData(); fd.append('event', '<?= $id ?>'); fd.append('acsrf', CSRF);
    Object.keys(data).forEach(function (k) { data[k] instanceof Blob ? fd.append(k, data[k], 'photo.jpg') : fd.append(k, data[k]); });
    return fetch('event-photos.php', {method: 'POST', body: fd}).then(function (r) { return r.json(); }).then(function (j) { if (!j.ok) throw new Error(j.error || 'Not saved'); return j; });
  }
  async function shrink(file) {
    var im = await createImageBitmap(file, {imageOrientation: 'from-image'}), k = Math.min(1, 1800 / Math.max(im.width, im.height)), c = document.createElement('canvas');
    c.width = Math.round(im.width * k); c.height = Math.round(im.height * k);
    var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.imageSmoothingQuality = 'high'; x.drawImage(im, 0, 0, c.width, c.height);
    return new Promise(function (ok, no) { c.toBlob(function (b) { b ? ok(b) : no(new Error()); }, 'image/jpeg', .9); });
  }
  function tile(j) {
    var li = document.createElement('li'); li.className = 'relative'; li.dataset.id = j.id;
    li.innerHTML = '<img alt="" class="w-full aspect-[4/3] object-cover rounded-xl"><button type="button" class="rarl-icon-btn !absolute top-2 right-2 !bg-white/90 !text-gray-800" data-del aria-label="Remove photo"><i class="fa-solid fa-trash"></i></button>';
    li.firstChild.src = j.thumb; grid.appendChild(li);
  }
  async function add(files) {
    if (busy || !files.length) return; busy = true;
    var bad = [], n = 0;
    for (var i = 0; i < files.length; i++) {
      st.textContent = 'Adding photo ' + (i + 1) + ' of ' + files.length + '…';
      try { tile(await send({photo: await shrink(files[i])})); n++; } catch (e) { bad.push(files[i].name); }
    }
    st.textContent = n + (n === 1 ? ' photo added.' : ' photos added.') + (bad.length ? ' Not added: ' + bad.join(', ') + '.' : '');
    busy = false; input.value = '';
  }
  input.addEventListener('change', function () { add([].slice.call(input.files)); });
  ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
  ['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
  drop.addEventListener('drop', function (e) { add([].slice.call(e.dataTransfer.files)); });
  window.addEventListener('beforeunload', function (e) { if (busy) e.preventDefault(); });
  grid.addEventListener('click', function (e) {
    var b = e.target.closest('[data-del]'); if (!b) return;
    // First tap asks, second removes.
    if (!b.dataset.sure) { b.dataset.sure = 1; b.classList.add('!w-auto', '!px-3'); b.textContent = 'Remove?'; setTimeout(function () { if (b.isConnected) { delete b.dataset.sure; b.classList.remove('!w-auto', '!px-3'); b.innerHTML = '<i class="fa-solid fa-trash"></i>'; } }, 3000); return; }
    var li = b.closest('li'); b.disabled = true;
    send({action: 'delete', photo: li.dataset.id}).then(function () { li.remove(); }, function (err) { b.disabled = false; st.textContent = err.message; });
  });
})();
</script>
<?php
}, 'events', 'Event photos');
