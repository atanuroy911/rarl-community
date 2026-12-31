<?php
/**
 * RARL Admin — Backup.
 * Downloads the whole database as a gzipped .sql file
 * (restore with phpMyAdmin → Import, or `mysql db < file.sql`) and the
 * uploaded files (photos, certificates, designs, CVs…) as a .zip.
 * Also shows the copies the site makes every night (libs/Backup.php).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

/** Zips the uploads folder to $path. Returns the number of files. */
function backupUploads(string $path): int {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The server is missing PHP\'s Zip extension.');
    $root = realpath(UPLOADS_PATH);
    if (!$root) throw new RuntimeException('The uploads folder was not found.');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the zip file.');
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile() || str_contains(str_replace('\\', '/', $file->getPathname()), '/uploads/backups/')) continue;
        $rel = 'uploads/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $zip->addFile($file->getPathname(), $rel);
        $zip->setCompressionName($rel, preg_match('/\.(jpe?g|png|webp|gif|pdf|zip|gz)$/i', $rel) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
        $n++;
    }
    if (!$n) $zip->addFromString('uploads/README.txt', "No uploaded files yet.\n");
    $zip->close();
    return $n;
}

function backupSend(string $file, string $name, string $type): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
}

if (is_string($_GET['copy'] ?? null)) {
    if (!in_array($_GET['copy'], array_column(backupList(), 'name'), true)) { http_response_code(404); exit('That copy is no longer kept.'); }
    session_write_close(); @set_time_limit(0);
    settingSet('last_backup_db', date('c') . ' (nightly copy)');
    backupSend(backupDir() . '/' . $_GET['copy'], preg_replace('/-[a-f0-9]{16}(?=\.sql)/', '', 'rarl-' . $_GET['copy']), 'application/gzip'); exit;
}
$error = null;
if (($_POST['what'] ?? '') === 'now' && adminCsrfOk()) {
    $ok = backupRun();
    $_SESSION['flash'] = $ok ? ['type' => 'success', 'msg' => 'Backed up. The copy is on the server.'] : ['type' => 'error', 'msg' => 'The backup failed: ' . backupState()['error']];
    header('Location: backup.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!adminCsrfOk()) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $what = $_POST['what'] ?? '';
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ignore_user_abort(false);
        session_write_close();
        $stamp = date('Y-m-d_His');
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string)parse_url(SITE_URL, PHP_URL_HOST)) ?: 'rarl';
        $tmp = tempnam(sys_get_temp_dir(), 'rbk');
        try {
            if ($what === 'database') {
                [$tables, $rows] = backupDatabase(db(), $tmp);
                try { settingSet('last_backup_db', date('c') . " ({$tables} tables, {$rows} rows)"); } catch (Throwable $e) {}
                backupSend($tmp, "{$host}-database-{$stamp}.sql.gz", 'application/gzip');
                @unlink($tmp); exit;
            }
            if ($what === 'files') {
                $n = backupUploads($tmp);
                try { settingSet('last_backup_files', date('c') . " ({$n} files)"); } catch (Throwable $e) {}
                backupSend($tmp, "{$host}-uploads-{$stamp}.zip", 'application/zip');
                @unlink($tmp); exit;
            }
            $error = 'Choose what to download.';
        } catch (Throwable $e) {
            error_log('Backup failed: ' . $e->getMessage());
            $error = 'The backup could not be created: ' . $e->getMessage();
        }
        @unlink($tmp);
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    }
}

$pdo = db();
$dbKb = (int)$pdo->query("SELECT ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1024) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
$tableCount = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
$uploadsBytes = 0; $uploadsFiles = 0;
if ($root = realpath(UPLOADS_PATH)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && !str_contains(str_replace("\\", "/", $f->getPathname()), "/uploads/backups/")) { $uploadsBytes += $f->getSize(); $uploadsFiles++; }
    }
}
$lastDb = setting('last_backup_db', '');
$lastFiles = setting('last_backup_files', '');

adminWrap(function () use ($error, $dbKb, $tableCount, $uploadsBytes, $uploadsFiles, $lastDb, $lastFiles) {
    adminFlash();
    $copies = backupList(); $trouble = backupTrouble(); $state = backupState();
    $size = fn($kb) => $kb > 1024 ? number_format($kb / 1024, 1) . ' MB' : max(1, $kb) . ' KB';
    $when = function (string $s) {
        if ($s === '') return 'Never from this page';
        [$iso] = explode(' ', $s, 2);
        return date('d M Y, H:i', strtotime($iso)) . ' ' . substr($s, strlen($iso));
    };
?>
<div class="rarl-page-head">
  <div>
    <h1>Backup</h1>
    <p>The site copies its database every night. Download a copy to your computer now and then too, in case the server itself is lost.</p>
  </div>
</div>

<?php if ($error): ?><div class="rarl-card p-4 mb-5 border-red-200 bg-red-50 text-sm text-red-700"><i class="fa-solid fa-triangle-exclamation"></i> <?= ex($error) ?></div><?php endif; ?>

<section class="rarl-card p-5 mb-5">
  <div class="flex flex-wrap items-center gap-4">
    <span class="w-11 h-11 rounded-full flex items-center justify-center <?= $trouble ? 'bg-red-100 text-red-700' : ($copies ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600') ?>"><i class="fa-solid <?= $trouble ? 'fa-triangle-exclamation' : ($copies ? 'fa-check' : 'fa-moon') ?>"></i></span>
    <div class="flex-1 min-w-0 basis-56"><h2 class="font-semibold text-gray-900"><?= $trouble ? 'The nightly backup needs attention' : 'Nightly backup' ?></h2>
      <p class="text-sm text-gray-600"><?= $trouble ? ex($trouble) . ' It tries again every hour.' : ($copies ? 'Last copy ' . ex(date('j M Y, H:i', $copies[0]['time'])) . '. The last ' . BACKUP_KEEP . ' nights are kept.' : 'The first copy is made tonight.') ?></p></div>
    <form method="POST"><?= acsrfField() ?><input type="hidden" name="what" value="now"><button class="rarl-btn"><i class="fa-solid fa-rotate"></i> Back up now</button></form>
  </div>
  <?php if ($copies): ?>
  <details class="mt-4"><summary class="text-sm font-semibold cursor-pointer py-1">Copies on the server (<?= count($copies) ?>)</summary>
    <ul class="mt-2 divide-y divide-gray-100">
      <?php foreach ($copies as $c): ?><li class="flex items-center justify-between gap-3 py-2 text-sm"><span><?= ex(date('D j M Y, H:i', $c['time'])) ?> <span class="text-gray-500"><?= $size((int)round($c['size'] / 1024)) ?></span></span><a class="rarl-btn rarl-btn-sm" data-no-fast href="backup.php?copy=<?= ex(rawurlencode($c['name'])) ?>"><i class="fa-solid fa-download"></i> Download</a></li><?php endforeach; ?>
    </ul></details>
  <?php endif; ?>
</section>

<div class="grid md:grid-cols-2 gap-5">
  <section class="rarl-card p-5 flex flex-col">
    <h2 class="font-semibold text-gray-900 flex items-center gap-2"><i class="fa-solid fa-database text-rarl-red"></i> Database</h2>
    <p class="text-sm text-gray-600 mt-1">Members, events, certificates, settings and everything else: <?= $tableCount ?> tables, about <?= $size($dbKb) ?>.</p>
    <p class="text-xs text-gray-500 mt-2">Last download: <?= ex($when($lastDb)) ?></p>
    <form method="POST" class="mt-auto pt-4" data-no-loading>
      <?= acsrfField() ?><input type="hidden" name="what" value="database">
      <button class="rarl-btn rarl-btn-primary w-full justify-center"><i class="fa-solid fa-download"></i> Download database (.sql.gz)</button>
    </form>
  </section>

  <section class="rarl-card p-5 flex flex-col">
    <h2 class="font-semibold text-gray-900 flex items-center gap-2"><i class="fa-solid fa-folder-open text-rarl-red"></i> Uploaded files</h2>
    <p class="text-sm text-gray-600 mt-1">Photos, certificates, ID cards, designs and CVs: <?= number_format($uploadsFiles) ?> files, about <?= $size((int)round($uploadsBytes / 1024)) ?>.</p>
    <p class="text-xs text-gray-500 mt-2">Last download: <?= ex($when($lastFiles)) ?></p>
    <form method="POST" class="mt-auto pt-4" data-no-loading>
      <?= acsrfField() ?><input type="hidden" name="what" value="files">
      <button class="rarl-btn w-full justify-center"><i class="fa-solid fa-file-zipper"></i> Download files (.zip)</button>
    </form>
  </section>
</div>

<section class="rarl-card p-5 mt-5 text-sm text-gray-700">
  <h2 class="font-semibold text-gray-900 mb-2">How to restore</h2>
  <ol class="list-decimal pl-5 space-y-1.5">
    <li><b>Database:</b> in cPanel open <b>phpMyAdmin</b>, select the site's database, choose <b>Import</b> and pick the <code>.sql.gz</code> file. It replaces every table with the copy in the backup.</li>
    <li><b>Files:</b> in cPanel <b>File Manager</b>, upload the <code>.zip</code> to the site folder and <b>Extract</b> it. It recreates the <code>uploads</code> folder.</li>
    <li>Restore both from the same day so certificates and photos match the database.</li>
  </ol>
  <p class="text-xs text-gray-500 mt-3">Backups contain personal data (names, emails, password hashes). Store them privately and delete old copies you no longer need.</p>
</section>
<?php }, 'backup', 'Backup');
