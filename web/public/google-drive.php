<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/private/auth.php';
require_once dirname(__DIR__).'/private/google_storage.php';
header('Cache-Control: no-store');
try { $admin = auth_require_user('admin'); }
catch (Throwable $e) { exit('Administrator sign-in required.'); }
function gd_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$error = '';
$consent = null;
$connection = null;
$eligible = $stored = null;
$ready = false;
try {
    $connection = google_connection();
    $client = google_client();
    $ready = true;
    if (isset($_GET['state']) || isset($_GET['code']) || isset($_GET['error'])) {
        $flow = $_SESSION['google_drive_flow'] ?? [];
        unset($_SESSION['google_drive_flow']);
        if (empty($flow['nonce']) || $flow['until'] < time() || $flow['admin'] !== $admin['id']
            || !is_string($_GET['state'] ?? null) || !hash_equals($flow['nonce'], $_GET['state'])) {
            throw new RuntimeException('Connection request expired. Start again.');
        }
        if (empty($_GET['code']) || !is_string($_GET['code'])) throw new RuntimeException('Google authorization was cancelled.');
        google_accept($_GET['code'], $flow['existing']);
        header('Location: google-drive.php',true,303); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        verify_csrf();
        $state = bin2hex(random_bytes(32));
        $_SESSION['google_drive_flow'] = ['nonce'=>$state,'until'=>time()+600,'admin'=>$admin['id'],
            'existing'=>!$connection && isset($_POST['existing'])];
        $consent = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id'=>$client['client_id'],'redirect_uri'=>$client['redirect_uri'],'scope'=>GOOGLE_SCOPE,
            'response_type'=>'code','access_type'=>'offline','prompt'=>'consent select_account','state'=>$state]);
    }
    if ($connection) {
        $db = pdo();
        require_once dirname(__DIR__).'/private/drive.php';
        drive_migrate($db);
        $stored = (int)$db->query('SELECT COUNT(*) FROM google_drive_objects g JOIN photos p ON p.stored_name=g.stored_name WHERE g.uploaded=1')->fetchColumn();
        $stmt = $db->prepare('SELECT COUNT(*) FROM photos p LEFT JOIN google_drive_objects g ON g.stored_name=p.stored_name WHERE p.id>=? AND p.deleted_at IS NULL AND COALESCE(g.uploaded,0)=0');
        $stmt->execute([$connection['first_id']]);
        $eligible = (int)$stmt->fetchColumn();
    }
} catch (Throwable $e) {
    $error = $e instanceof PDOException ? 'Could not read Drive storage settings.' : $e->getMessage();
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Google Drive storage · Photo Manager</title><link rel="stylesheet" href="assets/style.css"></head>
<body class="auth-bg"><main class="auth-card"><a href="index.php">← Photo library</a><h1>Google Drive storage</h1>
<?php if ($error): ?><p class="alert" role="alert"><?=gd_html($error)?></p><?php endif; ?>
<?php if ($connection): ?><p>Connected account <strong><?=gd_html($connection['email'])?></strong></p>
<p><a href="<?=gd_html('https://drive.google.com/drive/folders/'.rawurlencode($connection['folder']))?>">Open photo folder in Google Drive</a></p>
<?php if ($eligible !== null): ?><p><?=$stored?> originals stored on Drive · <?=$eligible?> waiting for upload</p><?php endif; ?>
<?php else: ?><p>Connect the Google account that will store original photos for this library. Thumbnails and catalog details stay on this server.</p><?php endif; ?>
<?php if ($consent): ?><a class="button primary" href="<?=gd_html($consent)?>">Continue to Google</a>
<?php elseif ($ready): ?><form method="post" class="stack">
<input type="hidden" name="csrf" value="<?=gd_html(csrf_token())?>">
<?php if (!$connection): ?><label><input type="checkbox" name="existing" value="1"> Also move existing library originals to Drive</label><?php endif; ?>
<button class="button primary" type="submit"><?=$connection?'Reconnect this account':'Connect Google Drive'?></button></form><?php endif; ?>
<p class="fine">The scheduled server worker uploads photos and frees local space after verification.</p></main></body></html>
