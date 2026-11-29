=== Sylar Image Converter – WebP & AVIF ===
Contributors: sylar
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts JPEG, PNG, GIF, BMP, WebP and AVIF images to WebP or AVIF on your own server, safely updates their links and can restore the originals. No external services.

== Description ==

* Converts JPEG, PNG, GIF and BMP images to WebP or AVIF, WebP to AVIF, and AVIF to WebP. Only JPEG and PNG are on by default.
* Can recompress WebP and AVIF images. It is off by default, works only once per image and only if the saving is large enough (25% by default).
* Converts new uploads: media library, post editors, featured images and the REST API.
* Converts existing images one by one or in bulk, with progress, remaining time, pause and stop.
* Checks a random sample or all images and shows the savings without changing anything.
* Breaks for the server can be changed next to the start button, even while images are being processed.
* WebP and AVIF through GD or Imagick. Support is checked by creating real test images.
* Format, quality and size can be chosen for each image. Any image can be excluded.
* Keeps the original if the new files, including thumbnails, are not smaller.
* Updates links in posts, custom fields, options, terms, users and comments, including serialized data and JSON.
* Skips an image if any of its links cannot be changed safely.
* Keeps originals for 1–14 days or deletes them immediately. Restores one image, the selected images or all images that still have a backup.
* Error log that includes PHP memory and time limits. Each error is deleted after 7 days.
* Redirects old image URLs if the web server passes missing files to WordPress.
* English and Ukrainian interface, depending on the admin language of the user.

Images are never sent to external services.

Always make a full backup of the files and database before a bulk conversion.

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

== Changelog ==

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
