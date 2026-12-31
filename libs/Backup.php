<?php
/**
 * RARL — database backups: the dump itself (also used by Admin → Backup) and the
 * nightly copy kept on the server.
 *
 * The nightly copy runs with the other background jobs (extras.php, and the cron
 * worker), so it needs no setup. Files go to a folder outside the website when the
 * host allows it, else to uploads/backups, which is closed to the web; either way
 * the names can't be guessed. The last BACKUP_KEEP are kept.
 * Uploaded files are not in it: those are downloaded from Admin → Backup.
 */

const BACKUP_KEEP = 14;
const BACKUP_ROWS_PER_INSERT = 200;

/** Writes a full SQL dump of the current database to $path (gzip). Returns [tables, rows]. */
function backupDatabase(PDO $pdo, string $path): array {
    $gz = gzopen($path, 'wb6');
    if (!$gz) throw new RuntimeException('Could not create a temporary file for the backup.');
    $dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $server = $pdo->query('SELECT VERSION()')->fetchColumn();
    gzwrite($gz, "-- RARL Community database backup\n-- Database: {$dbName}\n-- Server: {$server}\n-- Created: " . date('c') . "\n"
        . "-- Restore: phpMyAdmin → Import this file (gzip is fine), or: gunzip -c file.sql.gz | mysql dbname\n\n"
        . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n\n");
    $pdo->exec("SET time_zone = '+00:00'"); // timestamps are written exactly as stored

    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $totalRows = 0;
    foreach ($tables as $t) {
        $create = $pdo->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_NUM)[1];
        gzwrite($gz, "-- ----------------------------------------\n-- Table `{$t}`\n-- ----------------------------------------\n"
            . "DROP TABLE IF EXISTS `{$t}`;\n{$create};\n\n");
        // Unbuffered, so big tables never have to fit in memory.
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $st = $pdo->query("SELECT * FROM `{$t}`");
        $batch = []; $cols = null;
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $cols ??= '`' . implode('`, `', array_keys($row)) . '`';
            $batch[] = '(' . implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
            if (count($batch) >= BACKUP_ROWS_PER_INSERT) {
                gzwrite($gz, "INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
                $totalRows += count($batch); $batch = [];
            }
        }
        $st->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        if ($batch) { gzwrite($gz, "INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n"); $totalRows += count($batch); }
        gzwrite($gz, "\n");
    }
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup\n");
    gzclose($gz);
    return [count($tables), $totalRows];
}

// ── Nightly copies ─────────────────────────────────────────

/** The folder for nightly copies, created on first use. */
function backupDir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    // /home/USER/… → /home/USER/rarl-backups, which no website serves.
    if (preg_match('~^(/home\d*/[^/]+)/.+~', str_replace('\\', '/', dirname(__DIR__)), $m)) {
        $d = $m[1] . '/rarl-backups';
        if (@is_dir($d) || @mkdir($d, 0700)) if (@is_writable($d)) return $dir = $d;
    }
    $dir = UPLOADS_PATH . '/backups';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    if (!is_file("$dir/.htaccess")) file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    return $dir;
}

/** Copies on the server, newest first: [name, size, time]. */
function backupList(): array {
    $out = [];
    foreach (glob(backupDir() . '/db-*.sql.gz') ?: [] as $f) $out[] = ['name' => basename($f), 'size' => (int)filesize($f), 'time' => (int)filemtime($f)];
    usort($out, fn($a, $b) => strcmp($b['name'], $a['name']));
    return $out;
}

/** What happened last: ok (time of the last good copy), try, error, since (first failure in a row), mailed. */
function backupState(): array {
    return (json_decode(setting('backup_nightly', ''), true) ?: []) + ['ok' => 0, 'try' => 0, 'error' => '', 'since' => 0, 'mailed' => 0];
}
/** Something to warn the admin about: a failure, or no good copy for two days. */
function backupTrouble(): ?string {
    $s = backupState();
    if ($s['error'] !== '') return $s['error'];
    return $s['ok'] && time() - $s['ok'] > 2 * 86400 ? 'The last copy is from ' . date('j M', $s['ok']) . '.' : null;
}

/** Whether a dump reaches its last line: a cut-off one must never replace good copies. */
function backupComplete(string $file): bool {
    $gz = @gzopen($file, 'rb'); if (!$gz) return false;
    $tail = '';
    while (!gzeof($gz)) { $c = gzread($gz, 262144); if ($c === false || $c === '') break; $tail = substr($tail . $c, -200); }
    gzclose($gz);
    return str_contains($tail, '-- End of backup');
}

/** Makes one copy now and removes the oldest beyond BACKUP_KEEP. Null when another run is busy; throws when it fails. */
function backupMake(): ?string {
    $dir = backupDir();
    $lock = @fopen("$dir/.lock", 'c');
    if (!$lock) throw new RuntimeException('The backup folder is not writable.');
    if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return null; }
    foreach (glob("$dir/*.part") ?: [] as $old) @unlink($old);   // left by a run that was cut off
    $name = 'db-' . gmdate('Y-m-d-His') . '-' . bin2hex(random_bytes(8)) . '.sql.gz'; $part = "$dir/$name.part";
    try {
        @set_time_limit(600);
        // On its own connection: a dump that breaks off must not disturb the next job.
        backupDatabase(dbConnect(), $part);
        if (!backupComplete($part) || !rename($part, "$dir/$name")) throw new RuntimeException('The copy was not complete. The server may be out of disk space.');
        @chmod("$dir/$name", 0600);
        foreach (array_slice(backupList(), BACKUP_KEEP) as $f) @unlink("$dir/{$f['name']}");
        return $name;
    } finally { @unlink($part); flock($lock, LOCK_UN); fclose($lock); }
}

/** Runs backupMake() and remembers how it went; the admin gets one email when it has failed for a day. */
function backupRun(): bool {
    $s = backupState(); $s['try'] = time();
    settingSet('backup_nightly', json_encode($s));
    try {
        if (backupMake() === null) return true;
        $s = ['ok' => time(), 'error' => '', 'since' => 0, 'mailed' => 0] + $s;
    } catch (Throwable $e) {
        error_log('nightly backup: ' . $e->getMessage());
        $s['error'] = mb_substr($e->getMessage(), 0, 300); $s['since'] = $s['since'] ?: time();
        if (!$s['mailed'] && time() - $s['since'] >= 86400) {
            $s['mailed'] = 1;
            queueEmail(newEmailBatch(), 'Backup warning', ADMIN_EMAIL, 'RARL Admin', 'The nightly backup is not working',
                '<p>The website has not been able to back up its database since ' . date('j F Y, H:i', $s['since']) . ' UTC.</p><p>Reason: ' . ex($s['error']) . '</p><p><a href="' . ex(rtrim(SITE_URL, '/')) . '/admin/backup.php">Open the Backup page</a></p>');
        }
    }
    settingSet('backup_nightly', json_encode($s));
    return $s['error'] === '';
}

/** Called by the background jobs: one copy a night (from 01:00 UTC); after a failure, again in an hour. */
function backupNightly(): void {
    $s = backupState();
    $due = strtotime(gmdate('Y-m-d') . ' 01:00 UTC');
    if (time() < $due || $s['ok'] >= $due || time() - $s['try'] < 3600) return;
    backupRun();
}
