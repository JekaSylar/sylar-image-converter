# Sylar Image Converter – WebP & AVIF for WordPress

A WordPress plugin that converts JPEG, PNG, GIF, BMP, WebP and AVIF images to WebP or AVIF **on your own server**, safely updates their links across the site and can restore the originals.

No API keys, accounts, quotas or external services: your images never leave your server.

![WordPress 6.5+](https://img.shields.io/badge/WordPress-6.5%2B-21759b)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License: GPL v2 or later](https://img.shields.io/badge/License-GPL%20v2%20or%20later-blue)

## Why this plugin

Many converters create a WebP or AVIF copy next to every image, so the uploads folder grows. This plugin **replaces** the original with the new file, updates the links in the database and frees the disk space used by the original once its backup is deleted. You can also choose not to keep backups. The original is removed only after the new files and all known links have been checked.

## Features

### Conversion

- Converts JPEG, PNG, GIF and BMP images to WebP or AVIF, WebP to AVIF, and AVIF to WebP.
- Can recompress WebP and AVIF images that are too large, without repeatedly reducing their quality.
- Converts new uploads automatically: media library, post editors, featured images and the REST API.
- Converts existing images one by one, selected in the media library, by upload year or all at once.
- Shows progress, percentage and remaining time, with pause, stop and a retry button for failed images.
- Stops safely: the current image is finished, everything already converted stays converted, and you can continue later.
- Lets you set the format, quality and maximum size, also for a single image. Any image can be excluded.
- Keeps the original if the new files, including thumbnails, are not smaller.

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

1. Download `sylar-image-converter.zip` from the [latest release](https://github.com/JekaSylar/sylar-image-converter/releases/latest). Do not extract it.
2. In the WordPress admin area, open **Plugins → Add Plugin → Upload Plugin**.
3. Choose the ZIP file, click **Install Now** and then **Activate Plugin**.
4. Open **Settings → WebP / AVIF**.

> [!TIP]
> Use the ZIP file from a release, not **Code → Download ZIP**. The folder in that archive has a different name, so WordPress would install a second copy of the plugin instead of updating it.

> [!NOTE]
> New uploads are converted automatically as soon as the plugin is active. You can turn this off in the **Settings** tab.

## Updating

1. Wait until the current conversion or restore is finished, or stop it.
2. Download `sylar-image-converter.zip` from the [latest release](https://github.com/JekaSylar/sylar-image-converter/releases/latest).
3. Upload it in **Plugins → Add Plugin → Upload Plugin**, as for a new installation.
4. Click **Replace current with uploaded**.

You do not need FTP, and you do not need to deactivate or delete the plugin. Your settings, backups and conversion records are kept.

> [!WARNING]
> An update replaces the whole plugin folder, including any files you have added or changed there. If that folder is a Git working copy, update it with `git pull` instead: the ZIP file would delete the `.git` folder.

## Quick start

> [!IMPORTANT]
> Make a full backup of the site files and database before a bulk conversion.

1. In the **Settings** tab, see what your server supports. Choose the format and what to do with the originals.
2. In the **Conversion** tab, set the server breaks.
3. Click **Check without changes** to see how much space you can save.
4. Convert the images of one year first, check the site, and then convert the rest.
5. Keep the tab open until the task is finished.

To undo the conversion, open the **Restore and backups** tab before the backups expire.

> [!WARNING]
> Originals cannot be restored after their backups have been deleted, or if you chose to delete them immediately.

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

When you delete the plugin, its settings, error log and scheduled tasks are removed. Images, backups, conversion records and redirect data are kept, so the originals that still have backups can be restored after you install the plugin again. Redirects and the automatic deletion of expired backups work only while the plugin is active.

## License

[GPL-2.0-or-later](LICENSE)
