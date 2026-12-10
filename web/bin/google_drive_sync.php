<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__).'/private/google_drive_sync.php';
require_once dirname(__DIR__).'/private/drive.php';
try {
    $lock = fopen(private_path('google-drive-worker.lock'), 'c');
    if (!$lock) throw new RuntimeException('Cannot open worker lock.');
    if (!flock($lock, LOCK_EX|LOCK_NB)) exit("Drive worker already running.\n");
    $connection = google_connection();
    if (!$connection) throw new RuntimeException('Connect Google Drive in Photo Manager first.');
    $db = pdo();
    drive_migrate($db);
    [$completed,$errors] = google_sync($db, $connection);
    echo "Completed $completed Drive storage operations.\n";
    foreach ($errors as $error) fwrite(STDERR, $error."\n");
    exit($errors ? 1 : 0);
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }
