<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

const GOOGLE_FILES = 'https://www.googleapis.com/drive/v3/files';
const GOOGLE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

function google_client(): array {
    $settings = config()['google_drive'] ?? [];
    foreach (['client_id','client_secret','redirect_uri'] as $key) {
        if (empty($settings[$key])) throw new RuntimeException('Configure the Google OAuth client in private/config.php first.');
    }
    if (parse_url($settings['redirect_uri'], PHP_URL_SCHEME) !== 'https') throw new RuntimeException('An HTTPS redirect URI is required.');
    if (!extension_loaded('curl')) throw new RuntimeException('Enable the PHP cURL extension.');
    return $settings;
}

function google_connection(): ?array {
    $path = private_path('google-drive.json');
    if (!is_file($path)) return null;
    $data = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    if (empty($data['refresh_token']) || empty($data['folder']) || empty($data['owner'])) throw new RuntimeException('Invalid Drive connection file.');
    return $data;
}

function google_save_connection(array $data): void {
    $tmp = tempnam(APP_PRIVATE, '.google-drive-');
    if (!$tmp) throw new RuntimeException('Cannot create private credential file.');
    try {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        if (!chmod($tmp, 0600) || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, private_path('google-drive.json'))) {
            throw new RuntimeException('Cannot save Drive connection.');
        }
    } finally { if (is_file($tmp)) unlink($tmp); }
}

// No redirects: credentials and upload bytes must stay at the selected Google endpoint.
function google_request(string $method, string $url, array $headers = [], ?string $body = null, $input = null, $output = null): array {
    $curl = curl_init($url);
    $location = null;
    $options = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>150,
        CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use (&$location): int {
            if (stripos($line, 'location:') === 0) $location = trim(substr($line, 9));
            return strlen($line);
        }];
    if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
    if ($input !== null) {
        $options[CURLOPT_UPLOAD] = true;
        $options[CURLOPT_INFILE] = $input;
        $options[CURLOPT_INFILESIZE] = fstat($input)['size'];
    }
    if ($output !== null) {
        $written = 0;
        $options[CURLOPT_WRITEFUNCTION] = static function ($handle, string $chunk) use ($output, &$written): int {
            $written += strlen($chunk);
            return $written > MAX_FILE_BYTES ? 0 : (int)fwrite($output, $chunk);
        };
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false) throw new RuntimeException('Google Drive connection failed. Try again.');
    return [$status, $output === null ? (string)$response : '', $location];
}

function google_json(array $reply): array {
    [$status,$body] = $reply;
    if ($status < 200 || $status >= 300) throw new RuntimeException("Google Drive returned HTTP $status. Check the connection, permissions and storage quota.");
    return $body === '' ? [] : json_decode($body, true, 32, JSON_THROW_ON_ERROR);
}

function google_tokens(array $fields): array {
    $client = google_client();
    return google_json(google_request('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields + [
            'client_id'=>$client['client_id'], 'client_secret'=>$client['client_secret']])));
}

function google_bearer(): string {
    static $token = '', $until = 0;
    if (time() >= $until) {
        $connection = google_connection();
        if (!$connection) throw new RuntimeException('Reconnect the Google Drive account.');
        $result = google_tokens(['grant_type'=>'refresh_token','refresh_token'=>$connection['refresh_token']]);
        $token = $result['access_token'];
        $until = time() + max(1, (int)$result['expires_in'] - 60);
    }
    return 'Authorization: Bearer '.$token;
}

function google_object_url(string $id): string {
    if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $id)) throw new RuntimeException('Invalid Google Drive ID.');
    return GOOGLE_FILES.'/'.rawurlencode($id);
}

function google_create_table(PDO $db): void {
    // No cascading FK: a purged library row leaves a durable remote cleanup job.
    $db->exec("CREATE TABLE IF NOT EXISTS google_drive_objects (
        stored_name VARCHAR(64) CHARACTER SET ascii PRIMARY KEY, file_id VARCHAR(200) CHARACTER SET ascii UNIQUE,
        uploaded TINYINT NOT NULL DEFAULT 0, evicted TINYINT NOT NULL DEFAULT 0,
        retry_at DATETIME NULL, KEY work_queue (evicted,retry_at)
    ) ENGINE=InnoDB");
}

function google_accept(string $code, bool $includeExisting): void {
    $client = google_client();
    $tokens = google_tokens(['code'=>$code,'grant_type'=>'authorization_code','redirect_uri'=>$client['redirect_uri']]);
    $auth = 'Authorization: Bearer '.$tokens['access_token'];
    $about = google_json(google_request('GET','https://www.googleapis.com/drive/v3/about?fields=user(permissionId,emailAddress)',[$auth]));
    $owner = $about['user']['permissionId'] ?? '';
    if ($owner === '') throw new RuntimeException('Could not identify the Drive account.');
    $lock = fopen(private_path('google-drive-connect.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock Drive settings.');
    try {
        $db = pdo();
        google_create_table($db);
        $saved = google_connection();
        if ($saved && $saved['owner'] !== $owner) throw new RuntimeException('Reconnect the original Google account to keep stored photos accessible.');
        if (!$saved && $db->query('SELECT 1 FROM google_drive_objects LIMIT 1')->fetchColumn()) throw new RuntimeException('Restore the original private Drive connection file before reconnecting.');
        $refresh = $tokens['refresh_token'] ?? $saved['refresh_token'] ?? '';
        if (!$refresh) throw new RuntimeException('Google did not grant offline access. Reconnect and approve access.');
        if (!$saved) {
            $first = $includeExisting ? 0 : 1 + (int)$db->query('SELECT COALESCE(MAX(id),0) FROM photos')->fetchColumn();
            $folder = google_json(google_request('POST', GOOGLE_FILES.'?fields=id', [$auth,'Content-Type: application/json'],
                json_encode(['name'=>'Guia Lanka Photo Manager','mimeType'=>'application/vnd.google-apps.folder'], JSON_THROW_ON_ERROR)));
            $saved = ['owner'=>$owner,'folder'=>$folder['id'],'first_id'=>$first];
        }
        $saved['refresh_token'] = $refresh;
        $saved['email'] = $about['user']['emailAddress'] ?? '';
        google_save_connection($saved);
    } finally { fclose($lock); }
}

function google_matches(array $metadata, array $photo): bool {
    return empty($metadata['trashed']) && isset($metadata['size'], $metadata['sha256Checksum'])
        && (int)$metadata['size'] === (int)$photo['file_size']
        && hash_equals($photo['sha256'], $metadata['sha256Checksum']);
}

function google_upload(array $photo, string $fileId, string $folder): void {
    $fields = '?fields=id,size,sha256Checksum,trashed';
    $auth = google_bearer();
    $reply = google_request('GET', google_object_url($fileId).$fields, [$auth]);
    if ($reply[0] === 404) {
        $file = fopen(photo_path($photo), 'rb');
        if (!$file) throw new RuntimeException('Local original unavailable.');
        try {
            $meta = json_encode(['id'=>$fileId,'name'=>$photo['original_name'],'parents'=>[$folder]], JSON_THROW_ON_ERROR);
            $start = google_request('POST','https://www.googleapis.com/upload/drive/v3/files'.$fields.'&uploadType=resumable',
                [$auth,'Content-Type: application/json','X-Upload-Content-Type: '.$photo['mime'],'X-Upload-Content-Length: '.$photo['file_size']], $meta);
            google_json($start);
            $url = $start[2] ?? '';
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'www.googleapis.com') throw new RuntimeException('Invalid Drive upload session.');
            $reply = google_request('PUT', $url, ['Content-Type: '.$photo['mime']], null, $file);
        } finally { fclose($file); }
    }
    if (!google_matches(google_json($reply), $photo)) throw new RuntimeException('Drive checksum or size differs. Local original retained.');
}

function photo_read_path(array $photo, bool $thumb = false): string {
    $path = photo_path($photo, $thumb);
    if ($thumb || !is_file(private_path('google-drive.json'))) return $path;
    static $paths = [];
    $name = $photo['stored_name'];
    if (isset($paths[$name])) return $paths[$name];
    $tmp = private_path('tmp/'.bin2hex(random_bytes(20)));
    // Pin the inode for this request even if the worker removes its original link.
    if (!@link($path, $tmp)) {
        $stmt = pdo()->prepare('SELECT file_id FROM google_drive_objects WHERE stored_name=? AND uploaded=1');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            if (is_file($path) && copy($path, $tmp)) {
                register_shutdown_function(static fn()=>@unlink($tmp));
                return $paths[$name] = $tmp;
            }
            throw new RuntimeException('Photo original unavailable.');
        }
        $out = fopen($tmp, 'xb');
        if (!$out) throw new RuntimeException('Cannot create a private preview file.');
        try {
            $reply = google_request('GET', google_object_url($id).'?alt=media', [google_bearer()], null, null, $out);
            google_json($reply);
            fflush($out);
            if (!hash_equals($photo['sha256'], hash_file('sha256', $tmp))) throw new RuntimeException('Downloaded original did not match its recorded checksum.');
        } catch (Throwable $e) { @unlink($tmp); throw $e; }
        finally { fclose($out); }
    }
    register_shutdown_function(static fn()=>@unlink($tmp));
    return $paths[$name] = $tmp;
}
