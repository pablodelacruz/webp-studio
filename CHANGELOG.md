# Changelog

Every version of WebP Studio, newest first. Installable zips are on the [releases page](https://github.com/pablodelacruz/webp-studio/releases).

## 2.2.0 - 2026-12-08

- Added: maximum image size for the main image. New installs start at 1600 px; existing sites keep no limit until you choose one.
- Added: lightening of existing heavy WebP files, with backup and undo.
- Changed: simpler admin screen, organised by task.
- Changed: quality is capped at 95 to avoid lossless files.
- Changed: a WebP that is not smaller than its original is discarded.
- Changed: originals are only deleted in the background when that option is on.

## 2.1.7 - 2026-12-07

After upgrading, nothing is deleted until you run a new scan.

- Fixed: originals and images belonging to other attachments could be deleted.
- Fixed: images sharing a name could overwrite each other.
- Fixed: undo could discard later edits.
- Removed: the orphan cleanup tool.

## 2.1.6 - 2026-10-11

- Added: Playwright suite for the admin screen and its security properties. A release is published only if it passes.

## 2.1.5 - 2026-10-11

- Added: WP-CLI commands to run the plugin without a browser (`status`, `config`, `queue`, `run`).
- Fixed: uninstalling now also removes the reference index table.

## 2.1.4 - 2026-10-11

- Changed: releases are triggered by a tag instead of a push to `main`, and the tag is checked against the plugin header before publishing.
- Added: CodeQL for JavaScript and workflows.

## 2.1.3 - 2026-10-11

- Fixed: the activity log toggle did nothing because its AJAX handler was missing.

## 2.1.2

- Security: fixed arbitrary file deletion outside uploads and object deserialization in the queue.

## 2.1.1

- Fixed: a phantom entry inflated the count of failed seed images.

## 2.1.0

- Security: originals are no longer deleted at conversion time. Removal is now verified against an index of what the content still references.
- Added: a persistent queue and a reversible change history.
- Added: a reference index built during the content scan, so removal never guesses.
- Added: "Verificar y borrar originales", which refuses to delete when the index is incomplete.
- Changed: the plugin is now called WebP Studio, with the directory, slug and text domain aligned.
- Fixed: serialized values are rewritten safely instead of being corrupted by a string replace.
- Fixed: the full-size original left behind by WordPress when it scales a large upload is now removed with the rest of the family.

## 2.0.0

- Added: persistent work queue and change history.
- Added: reference rewriting across posts, revisions, custom fields and options.
- Fixed: the settings menu was never registered in a real HTTP request.

## 1.8.0

- Fixed: the chosen WebP quality was being ignored. WordPress resets the quality inside `save()` whenever the output type differs from the source type, so every conversion was encoded at the site default.
- Fixed: the preview image never loaded, because it was written to a temporary directory while the URL pointed at uploads.
- Changed: the quality preview uses an image the plugin generates itself, so it works on a fresh install and always shows the same comparison.
- Changed: the preview compares against an equivalent JPEG rather than the lossless source, so the reported saving is meaningful.
- Added: generated previews and the sample image are removed on uninstall.

## 1.7.0

- Changed: the activity log toggle moved to its own card below the log, so saving the main settings form no longer touches it.
- Changed: the activity log panel has a fixed height, so the page does not jump as entries arrive.

## 1.6.0

- Added: WebP quality is now a slider with a live example rendered from an image in your own library, showing the resulting file size and percentage saved.
- Added: progress is reported as a percentage of the whole library, with a live status indicator and a counter for images converted in the current run.
- Fixed: the progress panel now updates on its own instead of requiring a page reload.

## 1.5.0

- Added: activity log on the settings page recording every conversion and every skipped image with its reason.
- Added: the settings page states that deleting originals is irreversible and recommends a backup before a bulk run.
- Added: skipped images are summarised at the end of a run, grouped by reason.
- Added: negative size deltas are reported instead of hidden.
- Added: two-step orphan cleanup, which always previews the files first.
- Fixed: palette GIFs and PNGs now convert (GD silently produced 0-byte WebP files).
- Fixed: produced WebP files are validated before the original is removed.
- Fixed: conversion now goes through `WP_Image_Editor`, honouring site filters and Imagick.

## 1.4.0

- Added: activation and deactivation hooks that stop background work cleanly.
- Added: admin notice when the uploads folder is not writable.
- Added: `uninstall.php`, which removes plugin options without touching image files.
- Changed: plugin name and text domain now match the directory slug.
- Fixed: orphaned-thumbnail detection now handles the `-scaled` filename WordPress uses for large images, which previously marked live files as orphans.
- Fixed: orphan cleanup now runs one query for the whole scan instead of one per file.
- Security: AJAX requests use `check_ajax_referer()` and request input is sanitized.

## 1.3.0

- Added: background conversion via WP-Cron with resumable progress.
- Added: orphan cleanup tool with a dry-run preview.
- Added: animated GIFs are skipped instead of losing their frames.
- Fixed: thumbnail metadata was lost on every new upload.
- Fixed: bulk conversion no longer blocks admin or front-end requests.
- Fixed: orphaned thumbnails from the previous format are now removed.
- Fixed: statistics use one query with consistent counts.
- Fixed: attachment GUID is now actually updated (core silently ignored it).
- Removed: the `get_attached_file` filter, which broke deletion and the image editor.

## 1.2.0

- Added: automatic conversion on upload.
- Added: settings page with quality control and bulk conversion.
