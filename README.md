# Sylar Image Converter – WebP & AVIF for WordPress

A WordPress plugin that converts JPEG and PNG images to WebP or AVIF **on your own server**, safely updates their links across the site and can restore the originals.

No API keys, accounts, quotas or external services: your images never leave your server.

![WordPress 6.5+](https://img.shields.io/badge/WordPress-6.5%2B-21759b)
![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
![License: GPL v2 or later](https://img.shields.io/badge/License-GPL%20v2%20or%20later-blue)

## Why this plugin

Many converters create a WebP copy next to every image, so the uploads folder grows. This plugin **replaces** the original with the new file, updates the links in the database and frees the disk space used by the original once its backup is deleted. You can also choose not to keep backups. The original is removed only after the new files and all known links have been checked.

## Features

### Conversion

- Converts new uploads automatically: media library, post editors, featured images and the REST API.
- Converts existing images one by one, selected in the media library, by upload year or all at once.
- Shows progress, percentage and remaining time, with pause, stop and a retry button for failed images.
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

- Creates real test images to find out what GD and Imagick can do on your server, and tells you what to choose.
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

1. Download this repository as a ZIP file (**Code → Download ZIP**) and extract it.
2. Rename the extracted folder to `sylar-image-converter` if it has a different name.
3. Upload the folder to `wp-content/plugins/`.
4. Activate **Sylar Image Converter – WebP & AVIF** on the **Plugins** screen.
5. Open **Settings → WebP / AVIF**.

> [!NOTE]
> New uploads are converted automatically as soon as the plugin is active. You can turn this off in the **Settings** tab.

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

## Limitations

- Custom database tables are not searched by default. Add them with the `sylar_image_converter_sources` filter.
- Links in theme or plugin files and in encoded data (for example, Base64) are not changed.
- Animated PNG images, the site icon, files shared by several media items and images edited in WordPress are skipped.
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
