# Sylar Image Converter – WebP & AVIF for WordPress

A WordPress plugin that converts JPEG, PNG, GIF, BMP, WebP and AVIF images to WebP or AVIF **on your own server**, right away or **in the background on a schedule**. It safely updates their links across the site and can restore the originals.

No API keys, accounts, quotas or external services: your images never leave your server.

![WordPress 6.5+](https://img.shields.io/badge/WordPress-6.5%2B-21759b)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License: GPL v2 or later](https://img.shields.io/badge/License-GPL%20v2%20or%20later-blue)

## What's new in 1.9.0

- **Background deletion on the Schedule tab.** The settings and buttons of the background deletion of backups moved to the Schedule tab, below the scheduled conversion. The **Restore and backups** tab shows its state with a link.
- **Delete only some backups.** Enter how many backups to delete, and the oldest ones are deleted in the background first. Leave the field empty to delete all of them.
- **Clearer portion.** The field is called "Portion: backups per cron start", and the hint shows how many backups that is per hour.

## What's new in 1.8.0

- **Latin file names.** When an image is converted, Cyrillic letters and spaces in its name are replaced: `фото-бібліотеки.jpg` becomes `foto-biblioteky.webp`. Old links keep working through the redirects. If old links write the name in different ways (as typed and percent-encoded), the name is kept, so that a restore returns every link exactly.
- **Photo metadata is removed with Imagick too.** EXIF, the GPS position, camera and author data are removed from the new files; the colour profile is kept.
- **The number of days for existing backups.** A new number of days can also be applied to the backups that already exist, counting from the day of their conversion.
- **Backup size.** The **Restore and backups** tab shows how much disk space the backups take.
- **Restore by task.** The card of a scheduled task links to the restore of only the images that this task converted.
- **Email when cron stops.** If the scheduled conversion or the deletion of backups is more than 6 hours late, the plugin sends one email, and another one when the work runs again.
- **Download the backups.** A ZIP archive of all the originals that still have a backup, with the same folders as in `uploads`. It is made in short steps and split into parts of up to 1 GB, so a weak server can make it too. Keep it on your computer and then delete the backups from the server.

## What's new in 1.7.0

- **Backups are deleted in the background.** Expired backups are deleted in small portions at each cron start, with working hours and a portion size that you choose, for example 300 backups every night from 01:00 to 06:00. The **Restore and backups** tab shows how many are waiting, when the next start is planned and what the last start did.
- **Delete all backups in the background.** Thousands of backups are deleted in portions without loading a weak server, and you can close the browser. You can stop this before all of them are deleted.

Fixed:

- Expired backups were not deleted on hosting where a failed WordPress cron request blocks the other events. The deletion now starts in the same way as the scheduled conversion.
- Only 200 expired backups were deleted per day, and none on a day when an image was being converted at that moment.
- **Delete all backups now** sent its requests without breaks and could stop a weak server. It now uses the server breaks.

## What's new in 1.6.0

- **Conversion on a schedule.** Choose the folders, format, start date and working hours, for example every night from 01:00 to 06:00. You can close the browser and turn off your computer. [How it works](#conversion-on-a-schedule)
- **Cron check.** A 24-hour history shows whether the cron job of your hosting really works, also at night. The plugin gives advice and ready-made commands for your site.
- **Exclusions with previews.** All the images that must not be converted are in one tab, with search. Add them from the media library and remove them from the list without deleting the files.
- **Images without folders.** Images that are directly in the uploads folder, without year and month folders, can be selected separately as **No folder**.

The full list of changes is in [readme.txt](readme.txt).

## Why this plugin

Many converters create a WebP or AVIF copy next to every image, so the uploads folder grows. This plugin **replaces** the original with the new file, updates the links in the database and frees the disk space used by the original once its backup is deleted. You can also choose not to keep backups. The original is removed only after the new files and all known links have been checked.

## Features

### Conversion

- Converts JPEG, PNG, GIF and BMP images to WebP or AVIF, WebP to AVIF, and AVIF to WebP.
- Can recompress WebP and AVIF images that are too large, without repeatedly reducing their quality.
- Converts new uploads automatically: media library, post editors, featured images and the REST API.
- Converts existing images one by one, selected in the media library, by upload year, by folder or all at once. Images without year and month folders are included and can be converted separately.
- Shows progress, percentage and remaining time, with pause, stop and a retry button for failed images.
- Stops safely: the current image is finished, everything already converted stays converted, and you can continue later.
- Lets you set the format, quality and maximum size, also for a single image. Any image can be excluded, and the **Exclusions** tab shows all of them with previews.
- Keeps the original if the new files, including thumbnails, are not smaller.

### Schedule

- Works in the background during the hours you choose and continues next time until all the images of the task are processed.
- Each task has its own folders, formats, quality, start date, image limit and server breaks. Several tasks run one after another.
- Offers a trial run with 10 images, a manual start, pause, editing and a retry button for failed images.
- Keeps a journal of every working period and image, and can email the results.
- Continues after errors, time limits and server restarts. An image that repeatedly stops PHP is skipped.

### Savings check

- Checks a random sample or **all** images without changing anything.
- Shows the size before and after conversion, the disk space saved and the percentage.
- Still gives a forecast if you stop the check early.

### Safety

- Updates links in posts, custom fields, options, terms, users and comments, including serialized data and JSON.
- Skips an image if any of its links cannot be changed safely.
- Keeps the originals for 1–14 days, or deletes them immediately if you choose so.
- Restores one image, the selected images or all images that still have a backup.
- Can continue an interrupted conversion or restore.
- Redirects old image URLs if the web server passes missing files to WordPress.

### Works on different hosting

- Splits scheduled work into short portions and adapts if the site cannot send requests to itself.
- Checks whether the cron job of the hosting works and explains what to change.
- Creates and opens real test images to find out what GD and Imagick can do on your server, and tells you what to choose.
- Lets you set how many images to process before a break, the break length and the delay after each image. You can change them while a task is running.
- Waits longer automatically after a slow response or a failed request.
- Keeps an error log, including PHP memory and time limits. Each error is deleted after 7 days, and the log can be cleared at any time.

The interface is available in English and Ukrainian.

## Requirements

- WordPress 6.5 or later
- PHP 7.4 or later
- MySQL or MariaDB
- GD or Imagick with WebP or AVIF support

## Installation

Download `sylar-image-converter.zip` from the [latest release](https://github.com/JekaSylar/sylar-image-converter/releases/latest) and choose one of the two ways.

### In the WordPress admin area

1. Do not extract the ZIP file.
2. Open **Plugins → Add Plugin → Upload Plugin**.
3. Choose the ZIP file, click **Install Now** and then **Activate Plugin**.
4. Open **Settings → WebP / AVIF**.

### Manually

Use this way if the hosting does not allow ZIP uploads in the admin area.

1. Extract the ZIP file. You will get the `sylar-image-converter` folder.
2. Upload this folder to `wp-content/plugins/` with FTP or the file manager of the hosting. The main file must be here: `wp-content/plugins/sylar-image-converter/sylar-image-converter.php`.
3. On the **Plugins** screen, activate **Sylar Image Converter – WebP & AVIF**.
4. Open **Settings → WebP / AVIF**.

> [!TIP]
> Use `sylar-image-converter.zip` from a release, not **Code → Download ZIP** or **Source code**. The folder in those archives has a different name, so WordPress would treat it as a separate plugin instead of an update.

> [!NOTE]
> New uploads are converted automatically as soon as the plugin is active. You can turn this off in the **Settings** tab.

## Updating

1. Wait until the current conversion or restore is finished, or stop it. Pause the scheduled tasks and wait until the current image is finished.
2. Download `sylar-image-converter.zip` from the [latest release](https://github.com/JekaSylar/sylar-image-converter/releases/latest).
3. Update the plugin in one of these ways:
   - **In the admin area:** upload the ZIP file in **Plugins → Add Plugin → Upload Plugin** and click **Replace current with uploaded**.
   - **Manually:** extract the ZIP file and replace the `wp-content/plugins/sylar-image-converter` folder with the new one, using FTP or the file manager of the hosting.
4. Open **Settings → WebP / AVIF** and continue the paused tasks.

You do not need to deactivate the plugin. Your settings, scheduled tasks, backups and conversion records are kept. Do not click **Delete** on the **Plugins** screen to update the plugin: this removes its settings and scheduled tasks.

> [!WARNING]
> An update replaces the whole plugin folder, including any files you have added or changed there. If that folder is a Git working copy, update it with `git pull` instead: otherwise, the `.git` folder would be deleted.

## Quick start

> [!IMPORTANT]
> Make a full backup of the site files and database before a bulk conversion.

1. In the **Settings** tab, see what your server supports. Choose the format and what to do with the originals.
2. In the **Conversion** tab, set the server breaks.
3. Click **Check without changes** to see how much space you can save.
4. Convert the images of one year first, check the site, and then convert the rest.
5. Keep the tab open until the task is finished, or use the **Schedule** tab to convert in the background.

To undo the conversion, open the **Restore and backups** tab before the backups expire.

> [!WARNING]
> Originals cannot be restored after their backups have been deleted, or if you chose to delete them immediately.

## Conversion on a schedule

In the **Schedule** tab, choose all images or only some folders, the format, quality and source formats, the start date, the working hours (they can pass midnight), an image limit and the server breaks. You can also get the results by email. Several tasks run one after another. When the working hours are over, the current image is finished, and the task continues next time.

1. Open **Cron check**, click **Check now** and follow the advice.
2. Create a task and click **Try with 10 images now**. This is a real conversion, so check the site afterwards.
3. The next morning, open the **Journal** of the task: it shows every working period and the result for each image.

### How it works on different hosting

The work is done in portions of up to 50 seconds. After each portion, the site sends a request to itself to start the next one. Cron starts the work and continues it if this chain stops. A cron job of the hosting every 5 minutes is best, but every 30 minutes is also enough if the chain works.

- If the site cannot open its own address, `admin-ajax.php` and the IP address of the server are tried.
- If none of them works, each cron start works for longer: first for about 2 minutes, and then for up to 20 minutes if the server allows it. If the server stops PHP, the time becomes shorter.
- After an interruption, the image is tried again. An image that stops PHP twice is skipped, and the task is paused after five interruptions in a row.

> [!NOTE]
> WordPress also starts cron after site visits. If the site cannot open its own address, each failed attempt blocks WordPress events for a minute. The tasks of this plugin still work. For the other events, turn on `DISABLE_WP_CRON`, but only after the cron job of the hosting appears in the history.

## Source formats

JPEG and PNG are enabled by default. Turn on the other formats in **Settings → WebP / AVIF → Settings**. Any supported image can also be converted on its own in the media library.

| Source | Converted to | Enabled by default |
| --- | --- | --- |
| JPEG, PNG | WebP or AVIF | Yes |
| GIF (not animated), BMP | WebP or AVIF | No |
| WebP | AVIF, or WebP with recompression | No |
| AVIF | WebP, or AVIF with recompression | No |

A format can be turned on only if your server can open it and create the new file. If your server cannot create AVIF yet, use WebP now and switch to AVIF later.

### From WebP to AVIF

1. In the **Settings** tab, choose **AVIF** in **Convert to**, turn on **WebP → AVIF** in **Source formats** (it appears after you choose AVIF) and save the settings.
2. If the images still have backups, restore the originals first. Leave the option to exclude the restored images off. Converting an original gives better quality than converting a WebP image.
3. In the **Conversion** tab, click **Check without changes** and then **Convert all**.

WebP images without a backup are converted directly, including those created by this plugin. The WebP files are then backed up, so you can return to them. Links to the first originals and to the WebP files are redirected to the AVIF files if redirects are on.

### Recompression

Recompression (WebP → WebP or AVIF → AVIF) helps if images were uploaded with a high quality or in a large size. It is off by default because each compression reduces the quality a little. The plugin therefore follows these rules:

- The main file **and** all files together must both become at least 25% smaller. You can choose 10–90%. Otherwise, the original is kept.
- An image is recompressed only once. Images that the plugin has already converted or recompressed are never recompressed, even after their backup has been deleted. If you restore the original, it can be processed again.
- The new file gets a new name, for example `photo-1.webp`. Links are updated, and the original can be restored while its backup is kept.

In our test with 12 photos, recompressing WebP images to quality 80 saved:

| Original quality | Saved |
| --- | --- |
| 95 | 42–62% |
| 90 | 28–41% |
| 86 | 14–22% |
| 80 | 1–7% |
| 60 | Nothing: the files became larger |

A "smaller than before" check would therefore not be enough: it would compress images with quality 80 again for almost no benefit. With the 25% limit, they are skipped.

To use it, turn it on in **Settings → WebP / AVIF → Settings → Recompression**, save the settings and click **Check without changes** in the **Conversion** tab. If automatic conversion is on, recompression also applies to new uploads. You can also recompress a single image in the media library. The same saving limit applies.

## Limitations

- Custom database tables are not searched by default. Add them with the `sylar_image_converter_sources` filter.
- Links in theme or plugin files and in encoded data (for example, Base64) are not changed.
- Animated images (GIF, PNG, WebP and AVIF), the site icon, files shared by several media items and images edited in WordPress are skipped.
- GIF images with a frame smaller than the image and AVIF images with stored rotation or mirroring are skipped, because image libraries can open them incorrectly.
- HEIC, TIFF and SVG files are not converted. If WordPress turns a HEIC photo into a JPEG, that JPEG can be converted.
- Multisite is not officially supported.
- The `.htaccess` file protects the backups on Apache only. On nginx, deny access to the backup folder:

```nginx
location ^~ /wp-content/uploads/sylar-image-converter/ {
    deny all;
}
```

## For developers

| Hook | Type | Purpose |
| --- | --- | --- |
| `sylar_image_converter_sources` | filter | Database tables that are searched for links |
| `sylar_image_converter_conflicts` | filter | Names of other active converters that pause this plugin |
| `sylar_image_converter_changed` | action | The links to an image have changed. Receives the attachment ID |
| `sylar_image_converter_purge_cache` | action | Page caches should be cleared |
| `sylar_image_converter_archive_part_bytes` | filter | Largest part of the backup archive in bytes, at most 1 GB |

Example: search for links in a custom table.

```php
add_filter( 'sylar_image_converter_sources', function ( $sources ) {
	global $wpdb;

	$sources[] = array(
		'table'   => $wpdb->prefix . 'my_table',
		'id'      => 'id', // Numeric primary key.
		'columns' => array( 'content' ),
		'where'   => '1=1',
	);

	return $sources;
} );
```

These values are used as SQL identifiers and conditions, so never take them from user input.

## Uninstalling

When you delete the plugin on the **Plugins** screen, its settings, error log, cron history and scheduled tasks with their journals are removed. Images, backups, conversion records and redirect data are kept, so the originals that still have backups can be restored after you install the plugin again. Redirects and the automatic deletion of expired backups work only while the plugin is active.

## License

[GPL-2.0-or-later](LICENSE)
