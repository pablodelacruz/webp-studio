=== WebP Studio ===
Contributors: pablodelacruz
Tags: images, webp, performance, optimization, media
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.0
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WebP Studio converts uploaded JPEG, PNG, and GIF images to WebP so WordPress serves smaller images, with an opt-in step that removes the previous-format files once it can prove nothing still needs them.

== Description ==

This plugin converts JPEG, PNG, and GIF images to WebP and updates the attachment record so WordPress treats the attachment as if it had always been WebP.

Existing images are converted **in the background** through WP-Cron, in small batches, so converting a large library never blocks a page load or locks up the admin.

The screen has three tabs. **Ajustes** holds the conversion settings and a live preview. **Biblioteca** walks through four numbered steps: 1. Convertir a WebP, 2. Aligerar WebP pesados, 3. Actualizar enlaces and 4. Liberar espacio (the only step that cannot be undone). **Actividad** shows the log.

= Quality and maximum size =

Quality goes from 0 to 95. 100 is not offered: with ImageMagick it produces a lossless WebP, which for a photo is often several times heavier than the JPEG it came from. A value of 100 saved by an older version is treated as 95. "Recomendada" is 88.

"Tamaño máximo (px)" limits the longest side of the main image. 0 means no limit; otherwise the value is kept between 320 and 10000, and an image is never enlarged. New installs start at 1600; existing installs stay at 0 until someone chooses a value, so updating never shrinks images silently. Saving the setting does not change images that already exist. If a converted WebP does not weigh less than the original, it is discarded and the original keeps being served.

= Lightening existing WebP files =

Step 2 of Biblioteca ("Aligerar WebP pesados") compresses again the WebP files that weigh too much: lossless files and files larger than 50 KB, and, when a maximum size is set, main images whose longest side exceeds it. Names and URLs do not change. Thumbnails keep their dimensions. Animated WebP files are skipped. A file is replaced only if the result is valid and at least 10 % lighter.

Before a main image is replaced, a copy is saved in `uploads/webp-studio-backup/`, and nothing is replaced without it. For many sites that copy is the only full-quality version. "Deshacer" restores every copy; "Borrar copias" (step 4) deletes them, after which the lightening can no longer be undone. Uninstalling the plugin does not delete the copies. The job works from the newest attachment to the oldest, advances while the page is open and keeps going in the background through WP-Cron. WebP files uploaded as such are lightened on upload when automatic conversion is on.

= How upload conversion works =

Conversion runs when the request finishes its media work, not while WordPress is still reading the uploaded file. WordPress creates intermediate sizes incrementally and then performs a final metadata write of its own; converting any earlier deletes the source file out from under that code and the resulting WebP metadata is overwritten. By waiting until the end of the request, the WebP record is the one that persists.

If conversion cannot complete, the original file and its thumbnails are left untouched. Nothing is removed until a working WebP file **and** its full set of thumbnails exist.

= How removing the original files works =

Read this before enabling "Eliminar después de convertir".

WordPress stores image URLs **as literal text** inside `post_content`. An image pasted into a post keeps pointing at its original `.jpg` no matter what the attachment record says. So deleting that `.jpg` the moment it is converted produces a broken image in that post, and no amount of correct attachment metadata prevents it.

The plugin therefore **never deletes on the spot**. Removing an original takes four steps, and each one has to finish before the next begins:

1. **Convert.** The WebP and its thumbnails are written and the attachment record is updated. The original stays on disk and is recorded in `_wps_pending_purge`.
2. **Scan.** The plugin walks the content and records every upload path still referenced. URLs pointing at images hosted somewhere else are left alone; only paths that match a local attachment count.
3. **Rewrite.** Content is repointed to the WebP version. Serialized values, such as page-builder and custom-field data, are unpacked and repacked rather than string-replaced, because a plain replace silently corrupts them.
4. **Verify and remove.** Only now, and only with a complete and current index, are the unused originals deleted. Anything the index cannot vouch for is left in place and counted under "En espera".

The background (WP-Cron) removal runs only while "Eliminar después de convertir" is selected. With "Conservar originales" the scheduler never deletes anything: originals are removed only when you press "Comprobar y borrar originales" (or run the WP-CLI command), because that is an explicit order. "Simular" shows what would be removed without deleting.

A file is only removed when it belongs to one attachment alone: if another attachment shares its name (`foto.jpg` next to `foto-800x600.jpg`, or `b.jpg` next to `b.png`) or its file, it is kept. After updating from an older version, press "Buscar enlaces antiguos" once: the index an older version built is not trusted, and nothing is removed until a new one is complete.

If step 2 or 3 has not run, or the index is stale, the removal step reports why and removes nothing. An image that is converted but not yet removable is normal, not an error: it means the site still points at the old file somewhere.

The whole cycle is reversible up to the moment a file is removed. After that it is not: a WebP cannot be turned back into a JPEG.

== Features ==

* Automatic conversion of JPEG, PNG, and GIF on upload (when enabled)
* Thumbnail metadata is correct on every new upload
* Background conversion of existing images via WP-Cron, in small bounded batches
* A site visitor or admin page load never performs bulk conversion work
* Reference rewriting across post content, options and (through WP-CLI, with an explicit allowlist) custom fields, with a persistent queue. Revisions are opt-in
* Verified, deferred removal of previous-format files: nothing is deleted while content still points at it
* Serialized data is rewritten safely instead of being corrupted by a string replace
* Every change is recorded and individually reversible
* Animated GIFs are left alone rather than silently flattened to a single frame
* Quality up to 95 and an optional maximum size, with a live preview
* A converted file that is not lighter than the original is discarded
* Lightening of heavy WebP files without changing their URLs, with backups and a one-click undo
* Settings page with truthful live statistics, four numbered steps and an activity log
* Progress survives an interrupted run and resumes automatically
* Optional support for rewriting post revisions, off by default

== Installation ==

1. Upload the `webp-studio` directory to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to Settings > WebP Studio to configure options
4. Conversion starts automatically on upload once enabled

== Frequently Asked Questions ==

= Does this plugin replace my original images? =

Only when "Eliminar después de convertir" is enabled (the default), and then never immediately. The original is kept until the plugin can prove no content references it, and it can be removed from the settings page once the rewriting pass has run. Disable the option and both files are kept forever, which is the safest setting on a site where images are pasted into posts.

= Why do converted images still show a pending count to remove? =

Because a converted image whose `.jpg` is still referenced by a post cannot be removed yet. Run the scan and the rewrite from the settings page, then use "Comprobar y borrar originales". The "Por borrar" counter drops as files are actually removed.

= Do I have to rewrite post content at all? =

No, and on many sites you should not. If you keep the originals, nothing breaks and no rewriting is necessary. Rewriting is only required when you want the disk space back.

= Will rewriting my posts break my content? =

It repoints image URLs and changes nothing else. URLs belonging to images hosted elsewhere, such as agency photos or a CDN, are detected against the local attachment record and left untouched. Every change is written to a history table first and can be reverted one entry at a time.

= Does converting the existing library freeze the site? =

No. Conversion runs in a separate background request via WP-Cron, a few images at a time. You can close the settings page and keep working; it picks up where it left off if it is interrupted. If your site has very little traffic, WP-Cron may fire less often and the run advances more slowly.

= Will this work with existing images? =

Yes. Open the "Biblioteca" tab and press "Convertir N imágenes" (step 1). Progress and the count of images "Sin convertir" are shown live on the settings page.

= Does the plugin support animated GIFs? =

It skips animated ones, and says so in the activity log. No editor reads past frame 1 of an animated GIF, so converting one would silently discard the animation. Static GIFs and palette PNGs are converted normally.

= What happens to images that fail to convert? =

The original file, its thumbnails, and its metadata are all preserved, and the image is counted as skipped rather than converted.

= Where can I see what the plugin did? =

Skipped images, warnings and errors are always recorded in the Actividad tab, with the reason for each skip. Successful conversions are recorded too when the toggle "Registrar también las conversiones correctas" is on or WP_DEBUG is enabled. The log refreshes while a background run is in progress, and can be cleared at any time.

= Is deleting the originals reversible? =

Up to the point a file is removed, yes: every content change is recorded with its previous value and can be reverted one entry at a time from the settings page. Once a file has been removed from disk, it is gone: a WebP cannot be turned back into a JPEG. The plugin states this on the settings page and recommends a backup before running the removal step over a large library.

= Does the plugin handle my page builder or custom fields? =

Serialized values, which is what page builders and custom fields store, are unpacked, edited and repacked rather than string-replaced. A plain replace would change the byte lengths embedded in the serialization and make the value unreadable. Fields outside an explicit allowlist are not rewritten at all, because a site with millions of analytics rows in postmeta cannot be scanned safely by guessing.

= Can it delete a different image with a similar name? =

No. Only files with the exact name of the converted image and its sizes are candidates, and only when no other attachment shares that name. `foto.jpg` never takes `foto-playa.jpg` or `foto-1.jpg` with it.

== Changelog ==

= 2.2.0 =
* Added: maximum image size, lightening of existing heavy WebP files with backup and undo, and a simpler admin screen organised by task. Quality is capped at 95 to avoid lossless files, and a WebP that is not smaller than its original is discarded. Originals are only deleted in the background when that option is on. Existing sites keep no size limit until you choose one.

The full history is in [CHANGELOG.md](https://github.com/pablodelacruz/webp-studio/blob/main/CHANGELOG.md).
