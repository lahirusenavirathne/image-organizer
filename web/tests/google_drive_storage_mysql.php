<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/private/google_drive_sync.php';

// Called from the disposable MySQL integration suite. Temporary tables shadow any
// real catalog. The transfer callbacks simulate Drive and never use credentials.
function test_google_storage(PDO $db): void {
    if ($db->query("SHOW TABLES LIKE 'google_drive_objects'")->fetchColumn() || $db->query("SHOW TABLES LIKE 'photos'")->fetchColumn()) {
        throw new RuntimeException('Storage tests require a disposable empty photo catalog.');
    }
    $db->exec('CREATE TEMPORARY TABLE photos (id INT PRIMARY KEY, stored_name VARCHAR(80) UNIQUE, deleted_at DATETIME NULL)');
    google_create_table($db);
    // Each disposable integration run has a fresh database and a private originals dir.
    ensure_dirs();
    $legacy = bin2hex(random_bytes(20)).'.jpg';
    $name = bin2hex(random_bytes(20)).'.jpg';
    $local = photo_path(['stored_name'=>$name]);
    file_put_contents($local, 'test bytes');
    try {
        $insert = $db->prepare('INSERT INTO photos VALUES (?,?,NULL)');
        $insert->execute([1,$legacy]);
        $insert->execute([2,$name]);
        $connection = ['first_id'=>2,'folder'=>'test-folder'];
        $reserve = static fn()=>'reserved-test-id';
        $offline = static function () { throw new RuntimeException('Simulated upload timeout'); };
        $uploaded = static function ($row, $id, $folder) use ($name) {
            check($row['stored_name']===$name && $id==='reserved-test-id' && $folder==='test-folder','Retry uses the reserved file ID and folder');
        };
        [$count,$errors] = google_sync($db,$connection,$reserve,$offline,$offline);
        check($count===0 && count($errors)===1 && is_file($local),'Failed transfer retains the original');
        check((int)$db->query('SELECT COUNT(*) FROM google_drive_objects')->fetchColumn()===1,'Existing photos excluded');
        $db->exec('UPDATE google_drive_objects SET retry_at=NULL');
        [$count,$errors] = google_sync($db,$connection,$offline,$uploaded,$offline);
        check($count===1 && !$errors && !is_file($local),'Verified transfer releases local original');
        $db->exec('UPDATE photos SET deleted_at=UTC_TIMESTAMP() WHERE id=2');
        check(google_sync($db,$connection,$offline,$offline,$offline)===[0,[]],'Soft delete retains remote original');
        $db->exec('DELETE FROM photos WHERE id=2');
        $trash = static function ($id) { check($id==='reserved-test-id','Purge uses recorded Drive ID'); };
        check(google_sync($db,$connection,$offline,$offline,$trash)===[1,[]],'Permanent deletion reconciled');
        $photo = ['file_size'=>5,'sha256'=>hash('sha256','photo')];
        $meta = ['size'=>'5','sha256Checksum'=>$photo['sha256']];
        check(google_matches($meta,$photo) && !google_matches(['size'=>4]+$meta,$photo)
            && !google_matches(['sha256Checksum'=>'bad']+$meta,$photo) && !google_matches(['trashed'=>true]+$meta,$photo),
            'Mismatches and trashed originals cannot release local data');
    } finally {
        if (is_file($local)) unlink($local);
        $db->exec('DROP TABLE google_drive_objects');
        $db->exec('DROP TEMPORARY TABLE photos');
    }
}
