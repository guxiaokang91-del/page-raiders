<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/game.php';

$password = rtrim((string)fgets(STDIN, 75), "\r\n");
if (strlen($password) < 14 || strlen($password) > 72 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
    fwrite(STDERR, "Password must contain 14–72 bytes without control characters.\n");
    exit(1);
}
$hash = password_hash($password, PASSWORD_DEFAULT);
unset($password);
$directory = data_dir();
$target = $directory.'/admin-password.hash';
$group = $argv[1] ?? null;
if (!is_dir($directory) && !mkdir($directory, 0700, true)) exit(1);

umask(0077);
$temporary = tempnam($directory, '.admin-hash-');
if ($temporary === false) exit(1);
try {
    if (file_put_contents($temporary, $hash."\n", LOCK_EX) === false) throw new RuntimeException();
    if ($group !== null && !chgrp($temporary, $group)) throw new RuntimeException();
    if (!chmod($temporary, $group===null?0600:0640) || !rename($temporary,$target)) throw new RuntimeException();
    fwrite(STDOUT, "Admin password configured. Existing admin sessions must log in again.\n");
} catch (Throwable $error) {
    if (is_file($temporary)) unlink($temporary);
    fwrite(STDERR, "Could not write the private admin password file. Check data directory permissions.\n");
    exit(1);
}
