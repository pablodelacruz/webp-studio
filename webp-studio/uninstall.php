<?php
/**
 * Uninstall handler: removes every option this plugin created.
 *
 * Deliberately does NOT delete converted images. Restoring the original JPEG from
 * a WebP is not possible (the source was deleted), so removing files here could
 * destroy user content irreversibly.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$wcfn_options = array(
    'wp_image_webp_converter_settings',
    'wp_image_webp_converter_total_images',
    'wp_image_webp_converter_last_processed_id',
    'wp_image_webp_converter_processed_count',
    'wp_image_webp_converter_failed_count',
    'wp_image_webp_converter_processing_active',
    'wp_image_webp_converter_updated_at',
    'wp_image_webp_converter_history',
    'wp_image_webp_converter_skip_reasons',
);

foreach ( $wcfn_options as $wcfn_option ) {
    delete_option( $wcfn_option );
}

delete_transient( 'wp_image_webp_converter_batch_lock' );
delete_option( 'wp_image_webp_converter_batch_lock.lock' );

$wcfn_scheduled = wp_next_scheduled( 'wp_image_webp_converter_batch' );
while ( $wcfn_scheduled ) {
    wp_unschedule_event( $wcfn_scheduled, 'wp_image_webp_converter_batch' );
    $wcfn_scheduled = wp_next_scheduled( 'wp_image_webp_converter_batch' );
}

/* ------------------------------------------------------------------------- */
/* Rewrite queue                                                             */
/* ------------------------------------------------------------------------- */

$wcfn_queue_options = array(
    'wp_image_webp_converter_queue_schema',
    'wp_image_webp_converter_queue_cursor',
    'wp_image_webp_converter_queue_scan',
    'wp_image_webp_converter_queue_working',
    'wp_image_webp_converter_queue_enqueued',
    'wp_image_webp_converter_queue_updated_at',
    'wp_image_webp_converter_queue_replacements',
    'wp_image_webp_converter_queue_purge_cursor',
);

foreach ( $wcfn_queue_options as $wcfn_queue_option ) {
    delete_option( $wcfn_queue_option );
}

delete_transient( 'wp_image_webp_converter_queue_lock' );
delete_option( 'wp_image_webp_converter_queue_lock.lock' );

$wcfn_queue_scheduled = wp_next_scheduled( 'wp_image_webp_converter_queue_batch' );
while ( $wcfn_queue_scheduled ) {
    wp_unschedule_event( $wcfn_queue_scheduled, 'wp_image_webp_converter_queue_batch' );
    $wcfn_queue_scheduled = wp_next_scheduled( 'wp_image_webp_converter_queue_batch' );
}

// WebP lightener: job state, flag, lock and cron. The backups are NOT removed, neither
// the files in uploads/webp-studio-backup nor the _wps_lighten_backup meta (see below).
delete_option( 'wp_image_webp_converter_lighten' );
delete_option( 'wp_image_webp_converter_lighten_active' );
delete_option( 'wp_image_webp_converter_lighten_lock.lock' );
wp_clear_scheduled_hook( 'wp_image_webp_converter_lighten_batch' );

global $wpdb;

// The queue and its history are plugin bookkeeping and hold no user content, so
// they are removed with the plugin. Destructive only if reinstalled afterwards:
// the stored "previous value" that makes a rewrite reversible goes with them.
//
// webp_refs is the reference index and is dropped here too. install_tables()
// creates three tables, and dropping only two left the index orphaned in the
// database of anyone who ever uninstalled the plugin. queue->drop_tables()
// already removed all three; this file simply had not kept up.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}webp_log" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}webp_queue" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}webp_refs" );

// Per-attachment conversion locks.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wp\\_image\\_webp\\_converter\\_convert\\_%.lock'" );

// Drop the per-attachment markers and the pending purges. This is plugin bookkeeping
// only; the image files and all other attachment metadata are left alone.
//
// _wps_source_file is kept on purpose: a reinstall needs it to map renamed files.
//
// _wps_lighten_backup is kept for the same reason, and so are the backup files: for
// the lightened images they are the only master. Uninstalling must not make that
// loss possible, and with the meta intact a reinstall can still restore them.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_wp_image_webp_converted', '_wps_pending_purge', '_wps_purge_state')" );

// Remove the plugin's own generated artifacts. These were created by this plugin, so
// they are safe to delete. No user content is touched.
$wcfn_uploads = wp_upload_dir();
if ( empty( $wcfn_uploads['error'] ) ) {
    $wcfn_base = trailingslashit( $wcfn_uploads['basedir'] );

    // Reference image used by the quality preview.
    if ( file_exists( $wcfn_base . 'webp-converter-sample.png' ) ) {
        @unlink( $wcfn_base . 'webp-converter-sample.png' );
    }

    // Generated quality previews.
    $wcfn_preview_dir = $wcfn_base . 'webp-converter-previews';
    if ( is_dir( $wcfn_preview_dir ) ) {
        foreach ( (array) glob( $wcfn_preview_dir . '/*' ) as $wcfn_file ) {
            if ( is_file( $wcfn_file ) ) {
                @unlink( $wcfn_file );
            }
        }
        @rmdir( $wcfn_preview_dir );
    }
}

// Preview caches.
foreach ( range( 0, 100 ) as $wcfn_q ) {
    delete_transient( 'wcfn_preview_' . $wcfn_q );
}
