<?php
declare(strict_types=1);
require_once __DIR__.'/google_storage.php';

function google_reserve_id(): string {
    $result = google_json(google_request('GET', GOOGLE_FILES.'/generateIds?count=1&space=drive', [google_bearer()]));
    return $result['ids'][0];
}

function google_trash_object(string $id): void {
    $reply = google_request('PATCH', google_object_url($id), [google_bearer(),'Content-Type: application/json'], '{"trashed":true}');
    if ($reply[0] !== 404) google_json($reply);
}

// The CLI holds an exclusive worker lock. Photo rows appear here only after the
// upload, copy or desktop-sync transaction commits. The mapping survives purge.
function google_sync(PDO $db, array $connection, ?callable $reserve = null,
    ?callable $upload = null, ?callable $trash = null): array {
    $reserve ??= 'google_reserve_id';
    $upload ??= 'google_upload';
    $trash ??= 'google_trash_object';
    $enqueue = $db->prepare('INSERT INTO google_drive_objects (stored_name)
        SELECT p.stored_name FROM photos p LEFT JOIN google_drive_objects g ON g.stored_name=p.stored_name
        WHERE p.id>=? AND p.deleted_at IS NULL AND g.stored_name IS NULL ORDER BY p.id LIMIT 20');
    $enqueue->execute([$connection['first_id']]);
    $rows = $db->query('SELECT p.*, g.stored_name AS object_name, g.file_id, g.uploaded
        FROM google_drive_objects g LEFT JOIN photos p ON p.stored_name=g.stored_name
        WHERE (p.id IS NULL OR (g.evicted=0 AND p.deleted_at IS NULL))
        AND (g.retry_at IS NULL OR g.retry_at<=UTC_TIMESTAMP())
        ORDER BY g.retry_at, g.stored_name LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $completed = 0;
    $errors = [];
    foreach ($rows as $row) {
        $name = $row['object_name'];
        try {
            $id = $row['file_id'];
            if ($row['id'] === null) {
                if ($id) $trash($id);
                $db->prepare('DELETE FROM google_drive_objects WHERE stored_name=?')->execute([$name]);
            } else {
                if (!$id) {
                    $id = $reserve();
                    // Persist before the upload. On timeout or restart we reuse this exact ID.
                    $db->prepare('UPDATE google_drive_objects SET file_id=? WHERE stored_name=?')->execute([$id,$name]);
                }
                $upload($row, $id, $connection['folder']);
                $db->prepare('UPDATE google_drive_objects SET uploaded=1 WHERE stored_name=?')->execute([$name]);
                $path = photo_path($row);
                if (is_file($path) && !unlink($path)) throw new RuntimeException('Could not release the verified local original.');
                $db->prepare('UPDATE google_drive_objects SET evicted=1,retry_at=NULL WHERE stored_name=?')->execute([$name]);
            }
            $completed++;
        } catch (Throwable $e) {
            $db->prepare('UPDATE google_drive_objects SET retry_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE stored_name=?')->execute([$name]);
            $errors[] = ($row['id'] ?? 'cleanup').': '.$e->getMessage();
        }
    }
    return [$completed, $errors];
}
