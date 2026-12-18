=== Sylar Image Converter – WebP & AVIF ===
Contributors: sylar
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts JPEG, PNG, GIF, BMP, WebP and AVIF images to WebP or AVIF on your own server, right away or in the background on a schedule. Safely updates their links and can restore the originals. No external services.

== Description ==

* Converts JPEG, PNG, GIF and BMP images to WebP or AVIF, WebP to AVIF, and AVIF to WebP. Only JPEG and PNG are on by default.
* Can recompress WebP and AVIF images. It is off by default, works only once per image and only if the saving is large enough (25% by default).
* Converts new uploads: media library, post editors, featured images and the REST API.
* Converts existing images one by one or in bulk, with progress, remaining time, pause and stop.
* Converts images in the background on a schedule: folders, format, start date, working hours, image limit, server breaks, several tasks, journal and email results.
* Checks the cron job of the hosting with a 24-hour history, and whether the site can continue the work on its own.
* Finds images without year and month folders and can convert them separately.
* Checks a random sample or all images and shows the savings without changing anything.
* Breaks for the server can be changed next to the start button, even while images are being processed.
* WebP and AVIF through GD or Imagick. Support is checked by creating real test images.
* Format, quality and size can be chosen for each image. Any image can be excluded, and all exclusions are shown with previews in their own tab.
* Keeps the original if the new files, including thumbnails, are not smaller.
* Updates links in posts, custom fields, options, terms, users and comments, including serialized data and JSON.
* Skips an image if any of its links cannot be changed safely.
* Keeps originals for 1–14 days or deletes them immediately. Restores one image, the selected images or all images that still have a backup.
* Error log that includes PHP memory and time limits. Each error is deleted after 7 days.
* Redirects old image URLs if the web server passes missing files to WordPress.
* English and Ukrainian interface, depending on the admin language of the user.

Images are never sent to external services.

Always make a full backup of the files and database before a bulk conversion.

== Installation ==

In the admin area:

1. Download `sylar-image-converter.zip` from the latest release: https://github.com/JekaSylar/sylar-image-converter/releases/latest
2. Without extracting it, upload it in Plugins → Add Plugin → Upload Plugin and activate the plugin.

Or manually:

1. Download the same file and extract it.
2. Upload the `sylar-image-converter` folder to `wp-content/plugins/` with FTP or the file manager of the hosting.
3. Activate the plugin on the Plugins screen.

Then open Settings → WebP / AVIF.

== Limitations ==

* Custom database tables are not searched by default. Add them with the `sylar_image_converter_sources` filter.
* Links in theme or plugin files and encoded data (for example base64) are not changed.
* Animated images (GIF, PNG, WebP and AVIF), the site icon, files shared by several media items and images edited in WordPress are skipped.
* GIF images with a frame smaller than the image and AVIF images with stored rotation or mirroring are skipped.
* HEIC, TIFF and SVG files are not converted.
* Multisite is not supported officially.
* The .htaccess file protects backups on Apache only. On nginx, deny access to `/wp-content/uploads/sylar-image-converter/`.

== For developers ==

* `sylar_image_converter_sources` (filter): database tables that are searched for links.
* `sylar_image_converter_conflicts` (filter): other active converters that pause this plugin.
* `sylar_image_converter_changed` (action): links to an image have changed. Use it to clear theme caches.
* `sylar_image_converter_purge_cache` (action): page caches should be cleared.
* `sylar_image_converter_archive_part_bytes` (filter): largest part of the backup archive in bytes, at most 1 GB.

== Changelog ==

= 1.9.0 =
* The background deletion of backups moved to the Schedule tab, next to the scheduled conversion. The "Restore and backups" tab shows its state and links there.
* Delete only some backups: enter how many, and the oldest ones are deleted in the background first. Leave the field empty to delete all of them.
* Clearer portion setting: the label says it is the number of backups per cron start, and the hint shows how many that is per hour.
* The "Save changes" button next to the fields is no longer stretched.

= 1.8.0 =
* Latin file names: when an image is converted, Cyrillic letters and spaces in its name are replaced, for example фото-бібліотеки.jpg becomes foto-biblioteky.webp. Old links keep working through the redirects, and a restore returns every link exactly as it was written.
* Photo metadata (EXIF, GPS position, camera and author data) is removed from the new files with Imagick too. The colour profile is kept.
* A new number of days for backups can also be applied to the existing backups, counting from the day of their conversion.
* The "Restore and backups" tab shows how much disk space the backups take.
* Restore by task: the card of a scheduled task links to the restore of only the images that this task converted.
* An optional email when cron stops and the scheduled conversion or the deletion of backups is more than 6 hours late, and another one when it works again.
* Download the backups: a ZIP archive of all the originals that still have a backup, made in short steps and split into parts of up to 1 GB.
* New filter sylar_image_converter_archive_part_bytes for a smaller archive part.

= 1.7.0 =
* Expired backups are deleted in the background in small portions at each cron start, with optional working hours and a portion size. The "Restore and backups" tab shows the number of expired backups, the next start and the result of the last start, and can delete one portion right away.
* "Delete all backups in the background": deletes every backup in portions, without keeping the browser open. It can be stopped.
* Fixed: expired backups were not deleted on hosting where a failed WordPress cron request blocks the other events. The deletion now starts in the same way as the scheduled conversion.
* Fixed: only 200 expired backups were deleted per day, and none on a day when an image was being converted at that moment.
* Fixed: an expired deadline of an image without a backup in the usual state could block the deletion of the other backups.
* Fixed: "Delete all backups now" sent its requests without breaks and could stop a weak server. It now uses the server breaks.

= 1.6.0 =
* New "Schedule" tab: background conversion by folder, with its own format, quality, source formats, start date, working hours, image limit, server breaks and optional email results. Tasks run one after another.
* Works in short portions and continues after errors, time limits and server restarts. If the site cannot reach itself by its domain name, its IP address is tried. If that fails too, cron starts do the work in portions that suit the server.
* A trial run with 10 images, pause, edit, retry and a journal of every working period and image.
* Cron check: a 24-hour history of starts by the hosting and after visits, commands for the hosting, and advice. Tasks start even if a failed WordPress cron request blocks other events.
* New "Exclusions" tab with previews, file paths, the reason and date, search, and adding images from the media library. Bulk actions in the media library.
* Images without year and month folders are shown as "No folder" and can be selected, with their number, in manual conversion and in tasks.
* Fixed: an image such as 1.jpg without a folder could be skipped because of another file whose name ends in the same way, for example image-1.jpg.
* Fixed: for images without a folder and with short names, such as 20.jpg, the link search loaded far too many database rows.

= 1.5.0 =
* Recompression of WebP and AVIF images without changing the format. It is off by default.
* Recompression requires a minimum saving (25% by default) for the main file and for all files together, so images that are already well compressed are usually skipped.
* Images that the plugin has already processed are never recompressed.
* The settings show what each source format is converted to, for example JPEG → AVIF.

= 1.4.0 =
* New source formats: GIF, BMP, WebP (to AVIF) and AVIF (to WebP). They are off by default.
* Images already converted to WebP can be converted to AVIF after their backup has been deleted. The WebP version can be restored while its backup is kept.
* Redirects from the first originals lead to the newest files, and the savings of all conversions are counted.
* The server test also checks which formats can be opened. Formats that do not work cannot be turned on.
* Animated GIF, WebP and AVIF images are skipped, as well as GIF and AVIF images that would look different after conversion.
* The chosen quality is used for lossless WebP images.
* The page explains what happens when you pause or stop.
* Clearer instructions for installing and updating with a ZIP file in the admin area.

= 1.3.0 =
* The savings check can include all images and shows the size before and after, the saved disk space and the percentage.
* Clear setting: keep the originals for 1–14 days or delete them immediately.
* Server support and advice on what to choose are at the top of the settings. Libraries that do not work cannot be selected.
* Progress, percentage, remaining time and freed space when backups are deleted. The confirmation shows the number of images.
* Failed images can be processed again with one button.
* The "Clear log" button is always visible.
* The screen stays on during long tasks if the browser supports it.
* Fixed: backups that could not be deleted safely could block the daily cleanup.

= 1.2.0 =
* Short menu name, a page with tabs and current numbers.
* Restore all originals at once, with an upload year filter. Images can be converted again later.
* Bulk actions in the media library list: convert or restore the selected images.
* Server breaks are next to the start button, are saved immediately and apply to a running task.
* The test is now a clear check with a savings forecast.
* The error log is always visible, shows the action, includes PHP fatal errors and unfinished requests, and keeps each error for 7 days.
* Remaining time. Long runs no longer stop when the security key expires.
* All excluded images can be allowed again with one button.

= 1.1.0 =
* Bulk conversion: breaks between batches, a delay after each image and automatic slowdown for weak hosting.

= 1.0.0 =
* First release.
