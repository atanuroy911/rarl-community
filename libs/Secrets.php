<?php
/**
 * RARL — passwords the site must be able to use later (mailboxes, the blog),
 * stored encrypted. The key is made of a value in the database and one in
 * .rarl-key.php, a file created on this server only: neither a copy of the
 * database nor the public source code is enough to read them.
 */

/** The server-only half of the key, created on first use. '' when the site folder isn't writable. */
function secretFileKey(): string {
    static $k = null;
    if ($k !== null) return $k;
    $file = dirname(__DIR__) . '/.rarl-key.php';
    if (!is_file($file) && ($h = @fopen($file, 'x'))) {
        fwrite($h, "<?php // Made on this server. Without it, stored mailbox and blog passwords must be entered again.\nreturn '" . bin2hex(random_bytes(32)) . "';\n");
        fclose($h); @chmod($file, 0600);
    }
    $v = is_file($file) ? include $file : '';
    return $k = is_string($v) && strlen($v) === 64 ? $v : '';
}
function secretKey(string $purpose, string $fileKey): string {
    return hash_hmac('sha256', $purpose . ':' . ($fileKey !== '' ? $fileKey : SECRET_SALT), appSecret(), true);
}
function secretSeal(string $plain, string $purpose): string {
    $file = secretFileKey(); $iv = random_bytes(12);
    $enc = openssl_encrypt($plain, 'aes-256-gcm', secretKey($purpose, $file), OPENSSL_RAW_DATA, $iv, $tag);
    return ($file !== '' ? 'k1:' : '') . base64_encode($iv . $tag . $enc);
}
/** null when it can't be read, for example after moving the site without .rarl-key.php. */
function secretOpen(string $sealed, string $purpose): ?string {
    $file = str_starts_with($sealed, 'k1:') ? secretFileKey() : '';
    $raw = (string)base64_decode($file !== '' ? substr($sealed, 3) : $sealed);
    if (strlen($raw) < 28) return null;
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', secretKey($purpose, $file), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? null : $p;
}
