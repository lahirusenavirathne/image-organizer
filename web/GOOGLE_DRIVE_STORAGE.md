# Google Drive original-photo storage

The web library can store its original files in a dedicated folder in one Google account. Browser uploads, SFTP imports, desktop API uploads, file copies and edited copies all enter the same queue. The desktop application's local folders keep their usual behavior. Photo Manager keeps thumbnails, folder organization, edit recipes and metadata on DreamHost. The Google Drive folder contains the original filenames in a single folder.

## DreamHost setup

1. In the intended Google Cloud project enable the **Google Drive API**, configure the OAuth consent screen, and create a **Web application** OAuth client. For a test app add the intended Google account as a test user. For ongoing use, configure the app for your actual audience and publishing status.
2. Register the exact authorized redirect URI for the deployment. With the existing site and its public document root, use `https://photos.guialankatours.com/google-drive.php`. Use the staging domain instead when testing on staging.
3. Add the following entry inside the array in `web/private/config.php`. Enable PHP cURL for both web and CLI. Keep the private directory outside the document root.

   ```php
   'google_drive' => [
       'client_id' => 'YOUR_WEB_CLIENT_ID',
       'client_secret' => 'YOUR_WEB_CLIENT_SECRET',
       'redirect_uri' => 'https://photos.guialankatours.com/google-drive.php',
   ],
   ```

4. Sign in as a Photo Manager administrator. Open **Google Drive storage**, choose whether to include existing originals, then **Connect Google Drive → Continue to Google**. Select the intended account. Photo Manager requests the app-file scope and creates a folder named **Guia Lanka Photo Manager**. The account owner controls who can access that folder in Drive.
5. Set a DreamHost cron job to run every five minutes with the PHP CLI path enabled for this site. For PHP 8.4 and the existing checkout the command is:

   ```sh
   /usr/local/php84/bin/php /home/glphoto/glphoto/web/bin/google_drive_sync.php
   ```

   Each run handles up to 20 storage operations. Overlapping runs exit. Run the same command manually for the first test. The admin page shows stored and pending counts. If Drive rejects access, reconnect the original account. If quota is exhausted, free space in Drive and rerun after the retry interval.

## Verify on staging

Upload a test image and run the worker. Check the account's Drive folder for the original. Download it through Photo Manager and compare the SHA-256 with the source. Open the editor, save a new copy, run the worker again and confirm the copy opens. Moving a photo to Photo Manager Trash preserves the Drive file for restore. Permanent deletion queues the corresponding Drive file for Google Drive Trash.

The worker retains its local original until Drive returns a matching size and SHA-256. Original downloads and edits use request-scoped private temporary files. Existing originals stay on DreamHost unless included during initial connection. Reconnecting the same account preserves the folder and migration selection.

Back up the MySQL catalog (including `google_drive_objects`), the private server configuration and the restricted `web/private/google-drive.json` credential file together. These identify the original files and authorize the server to retrieve them. Keep credentials out of Git. Removing the connection file or reverting to a local-only version after migration requires restoring the offloaded originals first.
