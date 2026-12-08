<?php
/**
 * Plugin Name:       WebP Studio
 * Plugin URI:        https://github.com/pablodelacruz/webp-studio
 * Description:       Convierte automáticamente JPEG, PNG y GIF a WebP y elimina el original, haciendo que WordPress sirva únicamente WebP. La conversión de imágenes existentes se ejecuta en segundo plano mediante WP-Cron.
 * Version:           2.2.0
 * Requires at least: 5.0
 * Requires PHP:      7.0
 * Author:            pablodelacruz
 * License:           GPL2
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       webp-studio
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Direct access guard.
}

/**
 * Converts attachments to WebP and keeps the attachment record consistent.
 */
class WP_Image_WebP_Converter {

    const OPTION_NAME      = 'wp_image_webp_converter_settings';
    const OPTION_TOTAL     = 'wp_image_webp_converter_total_images';
    const OPTION_CURSOR    = 'wp_image_webp_converter_last_processed_id';
    const OPTION_PROCESSED = 'wp_image_webp_converter_processed_count';
    const OPTION_FAILED    = 'wp_image_webp_converter_failed_count';
    const OPTION_ACTIVE    = 'wp_image_webp_converter_processing_active';

    /**
     * Timestamp of the last batch, shown as "last updated" in the interface.
     */
    const OPTION_UPDATED = 'wp_image_webp_converter_updated_at';

    const CRON_HOOK          = 'wp_image_webp_converter_batch';
    const LOCK_NAME          = 'wp_image_webp_converter_batch_lock';
    const LOCK_TTL           = 300;
    const CRON_BATCH_SIZE    = 5;
    const REQUEST_BATCH_SIZE = 3;

    const CONVERTED_META = '_wp_image_webp_converted';
    const MAX_PIXELS     = 40000000;

    /**
     * Highest quality ever encoded. Quality 100 makes ImageMagick write lossless
     * WebP, which can weigh several times the JPEG it came from, and WordPress then
     * keeps that mode for the thumbnails. 95 is always lossy.
     */
    const MAX_QUALITY = 95;

    /**
     * Visible activity history. Not autoloaded: it is only read on the settings page.
     */
    const OPTION_HISTORY = 'wp_image_webp_converter_history';
    const HISTORY_LIMIT  = 200;

    /**
     * The plugin's own reference image, used by the quality preview. It is generated
     * on activation and lives in the uploads root so the browser can load it directly.
     * It is not an attachment and never appears in the media library.
     */
    const SAMPLE_NAME   = 'webp-converter-sample.png';
    const SAMPLE_WIDTH  = 1000;
    const SAMPLE_HEIGHT = 800;

    /**
     * Folder inside uploads holding generated quality previews.
     */
    const PREVIEW_DIR = 'webp-converter-previews';

    /**
     * Number of skipped reasons the batch runner remembers, so the settings page can
     * explain a run that did not reach 100%.
     */
    const OPTION_SKIPS = 'wp_image_webp_converter_skip_reasons';
    const SKIPS_LIMIT  = 20;

    const SUPPORTED_MIMES = array( 'image/jpeg', 'image/png', 'image/gif' );

    /**
     * Per-request options cache. Avoids repeated get_option() calls from filters
     * that can run hundreds of times per request.
     *
     * @var array|null
     */
    private $options_cache = null;

    /**
     * Set when the stored settings could not be read as an array.
     *
     * Kept per request so the screen can say so out loud instead of quietly behaving as
     * if every option were off. Null means "not checked yet, or readable".
     *
     * @var string|null
     */
    private $settings_problem = null;

    /**
     * Attachment IDs queued during this request by queue_attachment().
     *
     * @var array
     */
    private $queued_uploads = array();

    /**
     * Rewrite queue for URLs stored inside content.
     *
     * The queue owns its own tables, its own lock and its own cron hook, so the
     * conversion engine above stays exactly as it was.
     *
     * @var WP_Image_WebP_Converter_Queue|null
     */
    private $queue = null;

    /**
     * Lightener of WebP files that already exist.
     *
     * @var WP_Image_WebP_Converter_Lighten|null
     */
    private $lighten = null;

    public function __construct() {
        // Fail closed rather than silently doing nothing: an admin who cannot delete
        // source files would otherwise accumulate WebP duplicates forever.
        add_action( 'admin_init', array( $this, 'check_filesystem_writable' ) );
        // Upload path. The ID is queued on add_attachment and converted on shutdown,
// once core has finished generating and storing the JPEG metadata. Converting
// earlier is unsafe: wp_create_image_subsizes() writes metadata once per size
// while still reading the source file, and core performs a final write of its
// own afterwards that would erase the WebP metadata this plugin produced.
        add_action( 'add_attachment', array( $this, 'queue_attachment' ), 10, 1 );
        add_action( 'shutdown', array( $this, 'process_queued_uploads' ), 5 );

        // Narrow URL-level fallback only. There is deliberately no get_attached_file
        // filter: hijacking it breaks wp_delete_attachment() and the image editor.
        add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 10, 2 );

        add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );

        // The admin screen lives in its own class and file.
        add_action( 'plugins_loaded', array( $this, 'boot_admin' ) );

        // The WP-CLI commands live in their own class and file too. Registered the
        // same way and for the same reason as boot_admin: a hook registered from
        // a plugins_loaded callback is not guaranteed to run, and WP-CLI loads
        // plugins the same way a web request does.
        add_action( 'plugins_loaded', array( $this, 'boot_cli' ) );

        // Background processing.
        add_action( 'init', array( $this, 'maybe_reschedule_cron' ), 5 );
        add_action( self::CRON_HOOK, array( $this, 'process_cron_batch' ) );

        // AJAX.
        add_action( 'wp_ajax_wp_image_webp_converter_get_status', array( $this, 'ajax_get_status' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_run_batch', array( $this, 'ajax_run_batch' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_clear_history', array( $this, 'ajax_clear_history' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_get_history', array( $this, 'ajax_get_history' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_preview', array( $this, 'ajax_preview' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_toggle_activity', array( $this, 'ajax_toggle_activity_log' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_start_run', array( $this, 'ajax_start_run' ) );

        // URL rewrite queue. Loaded in the same request that loads the plugin,
        // for the same reason the rest of this constructor runs here: a hook
        // registered from a plugins_loaded callback is not guaranteed to run.
        add_action( 'plugins_loaded', array( $this, 'boot_queue' ), 11 );

        add_action( 'wp_ajax_wp_image_webp_converter_queue_status', array( $this, 'ajax_queue_status' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_install', array( $this, 'ajax_queue_install' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_enqueue', array( $this, 'ajax_queue_enqueue' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_process', array( $this, 'ajax_queue_process' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_rollback', array( $this, 'ajax_queue_rollback' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_purge', array( $this, 'ajax_queue_purge' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_queue_purge_originals', array( $this, 'ajax_queue_purge_originals' ) );

        // Lightening of existing WebP files: same reasoning for the boot priority.
        add_action( 'plugins_loaded', array( $this, 'boot_lighten' ), 12 );

        add_action( 'wp_ajax_wp_image_webp_converter_lighten_status', array( $this, 'ajax_lighten_status' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_lighten_start', array( $this, 'ajax_lighten_start' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_lighten_stop', array( $this, 'ajax_lighten_stop' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_lighten_batch', array( $this, 'ajax_lighten_batch' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_lighten_restore', array( $this, 'ajax_lighten_restore' ) );
        add_action( 'wp_ajax_wp_image_webp_converter_lighten_purge', array( $this, 'ajax_lighten_purge' ) );

        // A saved settings record must be re-read: the cached copy is the previous one.
        add_action( 'update_option_' . self::OPTION_NAME, array( $this, 'reset_options_cache' ) );
    }

    /**
     * Forgets the per-request options copy after the option was written.
     */
    public function reset_options_cache() {
        $this->options_cache = null;
    }

    /**
     * Loads and instantiates the WebP lightener.
     *
     * @return WP_Image_WebP_Converter_Lighten
     */
    public function boot_lighten() {
        if ( $this->lighten instanceof WP_Image_WebP_Converter_Lighten ) {
            return $this->lighten;
        }

        require_once __DIR__ . '/includes/class-wp-image-webp-converter-lighten.php';

        $this->lighten = new WP_Image_WebP_Converter_Lighten( $this );

        return $this->lighten;
    }

    /**
     * The lightener, booting it on first use.
     *
     * @return WP_Image_WebP_Converter_Lighten
     */
    public function lighten() {
        return $this->boot_lighten();
    }

    /**
     * Quality as an integer between 0 and MAX_QUALITY.
     *
     * Clamped on the raw value, before any absint(): absint(-20) is 20.
     *
     * @param mixed $quality Raw quality.
     * @return int
     */
    public static function clamp_quality( $quality ) {
        return max( 0, min( self::MAX_QUALITY, (int) $quality ) );
    }

    /**
     * Longest-side limit: 0 means no limit, anything else is kept within 320-10000.
     *
     * @param mixed $max_size Raw value.
     * @return int
     */
    public static function clamp_max_size( $max_size ) {
        $max_size = (int) $max_size;

        return $max_size <= 0 ? 0 : max( 320, min( 10000, $max_size ) );
    }

    /**
     * Loads and instantiates the rewrite queue.
     *
     * Kept apart from the engine on purpose: the queue is a repair job with its
     * own lifecycle, and nothing in it can take the converter down.
     *
     * @return WP_Image_WebP_Converter_Queue|null
     */
    public function boot_queue() {
        if ( $this->queue instanceof WP_Image_WebP_Converter_Queue ) {
            return $this->queue;
        }

        require_once __DIR__ . '/includes/class-wp-image-webp-converter-queue.php';

        $this->queue = new WP_Image_WebP_Converter_Queue();

        return $this->queue;
    }

    /**
     * The rewrite queue, booting it on first use.
     *
     * @return WP_Image_WebP_Converter_Queue
     */
    public function queue() {
        if ( ! $this->queue instanceof WP_Image_WebP_Converter_Queue ) {
            $this->boot_queue();
        }

        return $this->queue;
    }

    /**
     * Boots the admin screen.
     *
     * @return WP_Image_WebP_Converter_Admin
     */
    public function boot_admin() {
        require_once __DIR__ . '/includes/class-wp-image-webp-converter-admin.php';

        $admin = new WP_Image_WebP_Converter_Admin( $this );

        // Adds a "Ajustes" link next to the plugin on the Plugins screen.
        //
        // Without this the only route to the settings is the Ajustes submenu, which is
        // easy to miss and was repeatedly reported as "I cannot find the plugin". The
        // Plugins list is where someone looks first, so the link belongs there too.
        add_filter(
            'plugin_action_links_' . plugin_basename( __FILE__ ),
            array( $admin, 'add_settings_action_link' )
        );

        return $admin;
    }

    /**
     * Registers the WP-CLI commands, when running under WP-CLI.
     *
     * Loaded in this request and not in a web request: under WP-CLI, plugins are
     * loaded the same way, and a command registered too late is simply absent from
     * the dispatcher.
     *
     * The class is loaded and registered explicitly rather than left for WP-CLI to
     * find by filename. WP-CLI discovers bundled commands from its own directories,
     * not from a plugin's includes folder, so relying on a naming convention here
     * would silently register nothing.
     *
     * The instance is registered rather than the class name. WP-CLI builds a
     * command class itself with a no-argument constructor, so a class name would
     * only work for a command that needs nothing injected; this one needs the
     * converter that the admin screen already booted.
     *
     * @return WP_Image_WebP_Converter_CLI|null Null outside WP-CLI.
     */
    public function boot_cli() {
        if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
            return null;
        }

        require_once __DIR__ . '/includes/class-wp-image-webp-converter-cli.php';

        $cli = new WP_Image_WebP_Converter_CLI( $this );

        WP_CLI::add_command( 'webp-studio', $cli );

        // The grouped commands are separate classes registered under a parent name.
        // WP-CLI only nests a subcommand when the class is registered under that
        // parent: a single class exposes flat hyphenated names instead, turning
        // queue_purge_log into 'queue-purge-log' rather than 'queue purge-log'.
        WP_CLI::add_command( 'webp-studio config', new WP_Image_WebP_Converter_CLI_Config( $this ) );
        WP_CLI::add_command( 'webp-studio queue', new WP_Image_WebP_Converter_CLI_Queue( $this ) );
        WP_CLI::add_command( 'webp-studio run', new WP_Image_WebP_Converter_CLI_Run( $this ) );
        WP_CLI::add_command( 'webp-studio lighten', new WP_Image_WebP_Converter_CLI_Lighten( $this ) );

        return $cli;
    }

    /**
     * Sanitizes settings.
     *
     * Persists configuration only. It never starts work: the conversion action is a
     * separate endpoint, so saving the form can never trigger a bulk run.
     *
     * @param array $input Raw form input.
     * @return array
     */
    public function sanitize_options( $input ) {
        $previous = $this->get_options();

        $sanitized = array(
            'enabled'          => ! empty( $input['enabled'] ) ? 1 : 0,
            // Clamp on the raw value, before absint(): absint(-20) is 20, so validating
            // afterwards would silently turn a negative into a usable quality.
            'quality'          => isset( $input['quality'] )
                ? self::clamp_quality( $input['quality'] )
                : 80,
            // Absent means "keep": a form or a caller that does not know the field must
            // not reset it.
            'max_size'         => isset( $input['max_size'] )
                ? self::clamp_max_size( $input['max_size'] )
                : self::clamp_max_size( $previous['max_size'] ),
            'delete_original'  => isset( $input['delete_original'] ) ? absint( $input['delete_original'] ) : 0,
            // Retired: conversion is now started by its own action, not by a checkbox.
            'process_existing' => 0,
            // Toggled from the diagnostics card, which sends it. Without reading the input
            // the previous cached value always won and the toggle did nothing.
            'activity_log'     => isset( $input['activity_log'] )
                ? ( empty( $input['activity_log'] ) ? 0 : 1 )
                : ( ! empty( $previous['activity_log'] ) ? 1 : 0 ),
        );

        // Warn before a destructive run is even possible, not after.
        if ( ! empty( $sanitized['delete_original'] ) && empty( $previous['delete_original'] ) ) {
            $this->history(
                'warning',
                __( 'Has activado la eliminación de originales. Al convertir se perderán de forma permanente y no podrán recuperarse.', 'webp-studio' )
            );
        }

        return $sanitized;
    }

    /**
     * Plugin version, read from the file header so it has one source of truth.
     *
     * @return string
     */
    public function get_version() {
        $header = get_file_data( __FILE__, array( 'Version' => 'Version' ) );

        return isset( $header['Version'] ) ? $header['Version'] : '0';
    }

    /**
     * Notices the admin when uploads cannot be written to.
     *
     * Conversion can still succeed when uploads are read-only, but the original
     * cannot be removed, so the "delete original" setting cannot be honoured.
     */
    public function check_filesystem_writable() {
        static $checked = false;

        if ( $checked || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $checked = true;

        $uploads = wp_upload_dir();
        if ( ! empty( $uploads['error'] ) || ! wp_is_writable( $uploads['basedir'] ) ) {
            add_action(
                'admin_notices',
                function () {
                    echo '<div class="notice notice-warning"><p>' .
                        esc_html__( 'WP Image WebP Converter: la carpeta de subidas no tiene permisos de escritura. La conversión funciona, pero los originales no se podrán eliminar.', 'webp-studio' ) .
                        '</p></div>';
                }
            );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Records a visible history entry.
     *
     * Every outcome the plugin reaches is written here, not just successes. A skipped
     * image with no recorded reason is indistinguishable from a silent failure, so
     * skips are logged too. The table is capped, and only kept while debugging, so it
     * cannot grow without bound.
     *
     * @param string $level   One of info|success|warning|error.
     * @param string $message Human-readable message.
     * @param array  $context Optional extra data (attachment id, filename, reason).
     */
    public function history( $level, $message, $context = array() ) {
        $entry = array(
            'time'    => current_time( 'mysql' ),
            'level'   => $level,
            'message' => $message,
        );

        if ( ! empty( $context ) ) {
            $entry['context'] = $context;
        }

        if ( ! $this->history_enabled( $level ) ) {
            $this->log( '[' . $level . '] ' . $message );

            return;
        }

        $entries   = get_option( self::OPTION_HISTORY, array() );
        $entries   = is_array( $entries ) ? $entries : array();
        $entries[] = $entry;

        // Keep the tail; the newest entries are the useful ones.
        if ( count( $entries ) > self::HISTORY_LIMIT ) {
            $entries = array_slice( $entries, -self::HISTORY_LIMIT );
        }

        update_option( self::OPTION_HISTORY, $entries, false );
    }

    /**
     * Whether an entry of this level is recorded.
     *
     * Warnings and errors are always recorded. Info and success entries need the
     * activity-log toggle (or WP_DEBUG), so a quiet site does not accumulate noise.
     *
     * @param string $level info|success|warning|error.
     * @return bool
     */
    private function history_enabled( $level = 'info' ) {
        if ( in_array( $level, array( 'warning', 'error' ), true ) ) {
            return true;
        }

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            return true;
        }

        $options = $this->get_options();

        return ! empty( $options['activity_log'] );
    }

    /**
     * Returns the recorded history, newest first.
     *
     * @param int $limit Maximum entries.
     * @return array
     */
    public function get_history_entries( $limit = 50 ) {
        $entries = get_option( self::OPTION_HISTORY, array() );
        $entries = is_array( $entries ) ? $entries : array();

        return array_reverse( array_slice( $entries, -$limit ) );
    }

    /**
     * Writes a log line only when WP_DEBUG is enabled.
     *
     * @param string $message Message to log.
     */
    private function log( $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( 'WP Image WebP Converter: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Returns the plugin options, cached for the current request.
     *
     * @return array
     */
    public function get_options() {
        if ( null !== $this->options_cache ) {
            return $this->options_cache;
        }

        $stored = get_option( self::OPTION_NAME, null );

        if ( is_array( $stored ) ) {
            // Fill in anything an older version never wrote, so a partially saved
            // record does not read as "off" for every missing key.
            // max_size defaults to 0 for a stored record: an install that predates the
            // setting must not start shrinking images because it was updated.
            $this->options_cache = array_merge( self::default_options(), array( 'max_size' => 0 ), $stored );
            // A stored 100 is treated as the maximum.
            $this->options_cache['quality'] = self::clamp_quality( $this->options_cache['quality'] );

            return $this->options_cache;
        }

        if ( null === $stored ) {
            // Never written: a partial install, or the option was deleted by hand.
            // The documented defaults apply, rather than everything silently off.
            $this->options_cache = self::default_options();
            add_option( self::OPTION_NAME, $this->options_cache );

            $this->report_settings_problem(
                __( 'Los ajustes no estaban guardados, así que se usaron los valores por defecto.', 'webp-studio' ),
                'missing'
            );

            return $this->options_cache;
        }

        // Present but not an array. Anything can put a string or a serialized object
        // here: a wp option update from the command line, a botched import, another
        // plugin sharing the name. Silently returning array() makes the whole plugin
        // look disabled with nothing in the log to explain why, so it is reported.

        // The cache must be assigned before reporting: report_settings_problem()
        // writes to the activity history, which calls history_enabled(), which calls
        // get_options(). Without this the report would recurse.
        $this->options_cache = self::default_options();

        $this->report_settings_problem(
            sprintf(
                /* translators: %s: the PHP type actually stored. */
                __( 'Los ajustes guardados no se pudieron leer (son de tipo %s), así que se usaron los valores por defecto. Vuelve a guardarlos desde esta pantalla.', 'webp-studio' ),
                gettype( $stored )
            ),
            'corrupt'
        );

        return $this->options_cache;
    }

    /**
     * The settings a fresh install starts from.
     *
     * Single source of truth: activation writes these, and get_options() falls back to
     * them. Previously each had its own inline copy, so the two could disagree.
     *
     * @return array
     */
    public static function default_options() {
        return array(
            'enabled'         => 1,
            'quality'         => 88,
            'max_size'        => 1600,
            'delete_original' => 1,
            'activity_log'    => 1,
        );
    }

    /**
     * Records that the stored settings were unusable.
     *
     * Goes to the debug log always, and to the activity history when that is enabled.
     * Called only on the first read of a request, so a filter that reads options
     * hundreds of times cannot flood the log.
     *
     * @param string $message Human-readable explanation.
     * @param string $kind     Machine-readable kind: 'corrupt' or 'missing'.
     */
    private function report_settings_problem( $message, $kind ) {
        $this->settings_problem = $message;

        $this->log( 'Settings problem (' . $kind . '): ' . $message );

        $this->history(
            'warning',
            $message,
            array( 'settings' => $kind )
        );
    }

    /**
     * The unreadable-settings explanation for this request, or null.
     *
     * @return string|null
     */
    public function settings_problem() {
        // Reading the options is what triggers the detection, so a screen asking here
        // is enough to have it populated.
        $this->get_options();

        return $this->settings_problem;
    }

    /**
     * Whether conversion is enabled.
     *
     * @return bool
     */
    private function is_enabled() {
        $options = $this->get_options();

        return ! empty( $options['enabled'] );
    }

    /**
     * Absolute path for an attachment-relative path.
     *
     * @param string $relative Path relative to the uploads base dir.
     * @return string
     */
    public function abs_path( $relative ) {
        $uploads = wp_upload_dir();

        return trailingslashit( $uploads['basedir'] ) . ltrim( $relative, '/' );
    }

    /**
     * Whether conversion may run in the current request.
     *
     * This is the structural guarantee that a visitor page view or an admin page
     * load can never trigger batch conversion work.
     *
     * WP-CLI is admitted for the same reason, and with the same reasoning, as in
     * the queue: the guard is there to stop an incidental page view from starting
     * heavy work, and a WP-CLI invocation is an explicit command from an operator
     * who already has shell access to the host. It sits at the same trust level as
     * the cron tick or an authenticated admin AJAX request, so refusing it would
     * only deny the conversion engine to the person best placed to run it safely.
     *
     * WP_CLI is defined by the WP-CLI runtime alone, so a page view still has no
     * path through this guard. This widens who may start a run on purpose; it does
     * not weaken the guarantee for anybody who did not ask for it.
     *
     * @return bool
     */
    private function batch_context_ok() {
        return ( defined( 'DOING_CRON' ) && DOING_CRON )
            || wp_doing_ajax()
            || ( defined( 'WP_CLI' ) && WP_CLI );
    }

    /* ------------------------------------------------------------------ */
    /* Upload path                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Queues a freshly created attachment for deferred conversion.
     *
     * Only records the ID. No file work happens here: core is still generating
     * thumbnails for the uploaded file at this point.
     *
     * @param int $attachment_id Attachment post ID.
     */
    public function queue_attachment( $attachment_id ) {
        $this->queued_uploads[] = (int) $attachment_id;
    }

    /**
     * Converts queued uploads once the request has finished its media work.
     *
     * This is the only safe moment. wp_create_image_subsizes() writes attachment
     * metadata once per generated size while it is still reading the source file,
     * and media_handle_upload()/media_handle_sideload() then perform a final
     * wp_update_attachment_metadata() write of their own. Converting any earlier
     * means deleting the source out from under that code, and core's final write
     * then erases the WebP metadata that this plugin produced.
     *
     * On shutdown nothing writes afterwards, so the WebP record is the one that sticks.
     */
    public function process_queued_uploads() {
        if ( empty( $this->queued_uploads ) ) {
            return;
        }

        $queued               = array_unique( $this->queued_uploads );
        $this->queued_uploads = array();

        if ( ! $this->is_enabled() ) {
            return;
        }

        $options = $this->get_options();

        foreach ( $queued as $attachment_id ) {
            $post = get_post( $attachment_id );
            if ( ! $post || 'attachment' !== $post->post_type ) {
                continue;
            }

            if ( 'image/webp' === $post->post_mime_type ) {
                // A WebP uploaded as such is lightened like the library ones. It must not
                // break the upload response, which is already on its way.
                try {
                    $this->lighten()->lighten_attachment( $attachment_id );
                } catch ( \Throwable $e ) {
                    $this->log( 'Lighten failed for upload ' . $attachment_id . ': ' . $e->getMessage() );
                }
                continue;
            }

            if ( ! in_array( $post->post_mime_type, self::SUPPORTED_MIMES, true ) ) {
                continue;
            }

            if ( get_post_meta( $attachment_id, self::CONVERTED_META, true ) ) {
                continue;
            }

            // Core's own metadata for the uploaded file is now complete and final,
            // so it is a reliable source for the thumbnails that must be removed.
            // Passing it explicitly matters: on this path it is the only place the
            // original file size is known, since the file is deleted during conversion.
            $existing = wp_get_attachment_metadata( $attachment_id );
            $metadata = $this->convert_attachment( $attachment_id, $options, $existing );

            if ( is_array( $metadata ) ) {
                wp_update_attachment_metadata( $attachment_id, $metadata );
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Conversion core                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Converts one attachment to WebP and rewrites its record.
     *
     * The replacement file and its full metadata set are produced BEFORE anything
     * is deleted, so a failure at any step leaves the original file and its
     * metadata completely intact.
     *
     * @param int        $attachment_id Attachment post ID.
     * @param array      $options       Plugin options.
     * @param array|null $old_metadata  Previous metadata; read from DB when null.
     * @return array|false New WebP metadata, or false on any failure.
     */
    private function convert_attachment( $attachment_id, $options, $old_metadata = null ) {
        $attachment_id = (int) $attachment_id;
        $queue         = $this->queue();
        $lock          = 'wp_image_webp_converter_convert_' . $attachment_id;

        // The upload shutdown hook, a cron batch and a CLI batch can reach the same id.
        if ( ! $queue->acquire_lock( $lock ) ) {
            return false;
        }

        try {
            // Another process may have finished it while this one was waiting.
            clean_post_cache( $attachment_id );
            if ( 'image/webp' === get_post_mime_type( $attachment_id ) ) {
                return false;
            }

            return $this->convert_attachment_locked( $attachment_id, $options, $old_metadata );
        } finally {
            $queue->release_lock( $lock );
        }
    }

    /**
     * Performs the conversion. Callers must hold the per-attachment lock.
     *
     * @param int        $attachment_id Attachment post ID.
     * @param array      $options       Plugin options.
     * @param array|null $old_metadata  Previous metadata; read from DB when null.
     * @return array|false
     */
    private function convert_attachment_locked( $attachment_id, $options, $old_metadata = null ) {
        // A real wp-cron.php request does not load the admin includes these live in.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $attachment_id = (int) $attachment_id;
        $relative      = get_post_meta( $attachment_id, '_wp_attached_file', true );

        // Every early return records why, so a run that does not reach 100% can always
        // be explained to the user instead of appearing as a silent failure.
        if ( ! $relative ) {
            $this->skip( $attachment_id, 'no_file', __( 'El registro no tiene archivo asociado.', 'webp-studio' ) );
            return false;
        }

        // Read now: wp_generate_attachment_metadata() stores the new metadata while it
        // generates the sizes, so after it the old record is gone.
        if ( null === $old_metadata ) {
            $old_metadata = wp_get_attachment_metadata( $attachment_id );
        }

        // ".jpe" and friends would make the target the source itself.
        if ( ! preg_match( '/\.(jpe?g|png|gif)$/i', $relative, $ext ) ) {
            $this->skip( $attachment_id, 'unsupported_extension', __( 'La extensión del archivo no es .jpg, .jpeg, .png ni .gif.', 'webp-studio' ) );
            return false;
        }

        $source      = $this->abs_path( $relative );
        $base        = substr( $relative, 0, -strlen( $ext[0] ) );
        $mime        = get_post_mime_type( $attachment_id );
        $quality     = self::clamp_quality( isset( $options['quality'] ) ? $options['quality'] : 80 );
        $max_size    = isset( $options['max_size'] ) ? self::clamp_max_size( $options['max_size'] ) : 0;
        $source_size = 0;
        $adopt       = false;

        if ( ! file_exists( $source ) ) {
            // Recovery for a v2.1.6 conversion that deleted the source but left a good
            // WebP behind: adopt it when nothing else already owns it.
            if ( ! $this->webp_is_valid( $this->abs_path( $base . '.webp' ) ) || $this->webp_owned_by_other( $base . '.webp', $attachment_id ) ) {
                $this->skip( $attachment_id, 'file_missing', __( 'El archivo original no existe en el disco.', 'webp-studio' ) );
                return false;
            }
            $adopt = true;
        } else {
            // Capture the source size now: the original is deleted further down, so it
            // cannot be measured afterwards. This is what makes the reported saving real
            // rather than a comparison of a file against itself.
            $source_size = (int) filesize( $source );

            // Animated GIFs cannot survive conversion: no editor reads past frame 1.
            if ( 'image/gif' === $mime && $this->is_animated_gif( $source ) ) {
                $this->skip( $attachment_id, 'animated_gif', __( 'GIF animado: se conserva para no perder los fotogramas.', 'webp-studio' ) );
                return false;
            }

            $info = @getimagesize( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if ( ! $info ) {
                $this->skip( $attachment_id, 'unreadable', __( 'El archivo no se pudo leer como imagen.', 'webp-studio' ) );
                return false;
            }

            $pixels = (int) $info[0] * (int) $info[1];
            if ( $pixels > self::MAX_PIXELS ) {
                $this->skip(
                    $attachment_id,
                    'too_large',
                    sprintf(
                        /* translators: %s: megapixel count. */
                        __( 'Supera el límite de seguridad (%s MP).', 'webp-studio' ),
                        number_format_i18n( round( $pixels / 1000000, 1 ) )
                    )
                );
                return false;
            }
        }

        // Ask WordPress whether it can actually produce WebP, instead of assuming GD.
        if ( ! $this->editor_supports_webp() ) {
            $this->skip( $attachment_id, 'no_webp_support', __( 'El servidor no puede generar WebP.', 'webp-studio' ) );
            return false;
        }

        if ( $adopt ) {
            $webp_relative = $base . '.webp';
            $webp_abs      = $this->abs_path( $webp_relative );
        } else {
            $webp_relative = $this->pick_webp_target( $base, $ext[1], $attachment_id );
            if ( '' === $webp_relative ) {
                $this->skip( $attachment_id, 'target_taken', __( 'No se encontró un nombre libre para el WebP; el original se conservó.', 'webp-studio' ) );
                return false;
            }
            $webp_abs = $this->abs_path( $webp_relative );

            // The target was proven not to exist, so removing it on failure is safe.
            if ( ! $this->encode_webp( $source, $webp_abs, $mime, $quality, $max_size ) ) {
                @unlink( $webp_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $this->skip( $attachment_id, 'encode_failed', __( 'Falló la codificación; el original se conservó.', 'webp-studio' ) );
                return false;
            }

            // A WebP that does not weigh less is no gain (flat PNGs and GIFs often come
            // out bigger). Not applied to an adopted file: there is no source to beat.
            clearstatcache( true, $webp_abs );
            if ( $source_size > 0 && (int) filesize( $webp_abs ) >= $source_size ) {
                @unlink( $webp_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $this->skip( $attachment_id, 'webp_larger', __( 'El WebP no pesa menos que el original, así que se conserva el original.', 'webp-studio' ) );
                return false;
            }
        }

        // Generate the replacement metadata before deleting anything.
        $new_metadata = wp_generate_attachment_metadata( $attachment_id, $webp_abs );
        if ( ! is_array( $new_metadata ) || empty( $new_metadata['width'] ) ) {
            // Core already wrote the half-built metadata to the database.
            if ( is_array( $old_metadata ) ) {
                wp_update_attachment_metadata( $attachment_id, $old_metadata );
            } else {
                delete_post_meta( $attachment_id, '_wp_attachment_metadata' );
            }

            // Only what this conversion created: an adopted WebP and its sizes were already there.
            if ( ! $adopt ) {
                $stem = preg_quote( pathinfo( $webp_abs, PATHINFO_FILENAME ), '/' );
                $made = array( $webp_abs );
                foreach ( ( is_array( $new_metadata ) && ! empty( $new_metadata['sizes'] ) ) ? (array) $new_metadata['sizes'] : array() as $size ) {
                    if ( ! empty( $size['file'] ) && preg_match( '/^' . $stem . '-\d+x\d+\.webp$/', wp_basename( $size['file'] ) ) ) {
                        $made[] = dirname( $webp_abs ) . '/' . wp_basename( $size['file'] );
                    }
                }
                foreach ( $made as $file ) {
                    @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
            }

            $this->skip( $attachment_id, 'metadata_failed', __( 'No se pudieron generar las miniaturas; el original se conservó.', 'webp-studio' ) );
            return false;
        }

        // Scaling may have produced a "-scaled" file that is now the canonical one.
        if ( ! empty( $new_metadata['file'] ) ) {
            $webp_relative = $new_metadata['file'];
        }

        // The record flips before the purge is registered: the purge gate reads the
        // source and the current file from it.
        update_post_meta( $attachment_id, WP_Image_WebP_Converter_Queue::META_SOURCE, $relative );
        update_post_meta( $attachment_id, '_wp_attached_file', $webp_relative );

        wp_update_post(
            array(
                'ID'             => $attachment_id,
                'post_mime_type' => 'image/webp',
            )
        );

        $this->update_guid( $attachment_id, $source, $this->abs_path( $webp_relative ) );
        update_post_meta( $attachment_id, self::CONVERTED_META, '1' );

        // The previous format is NOT removed here any more. It becomes a pending
        // purge instead.
        //
        // Deleting the .jpg the instant the .webp is written breaks every post
        // that still points at the .jpg URL, and that text is not rewritten in
        // the same instant: the URL arrives in a post body when the post is
        // saved, which for a fresh upload is AFTER this line runs. Deferring is
        // the only ordering in which "converted" and "nothing is broken" can both
        // be true. See the queue class, rule 8.
        //
        // The reported saving below is computed against the file size captured
        // before this point, so deferring the deletion does not flatter it.
        $removed_now = false;

        if ( ! empty( $options['delete_original'] ) ) {
            $removed_now = $this->queue()->defer_original_purge( $attachment_id, $source, $old_metadata );
        }

        // $source_size was captured before the original was deleted.
        $before = ! empty( $old_metadata['filesize'] ) ? (int) $old_metadata['filesize'] : $source_size;
        $after  = isset( $new_metadata['filesize'] ) ? (int) $new_metadata['filesize'] : 0;

        if ( $after <= 0 && file_exists( $this->abs_path( $webp_relative ) ) ) {
            $after = (int) filesize( $this->abs_path( $webp_relative ) );
        }

        $pct = ( $before > 0 && $after > 0 ) ? (int) round( ( ( $before - $after ) / $before ) * 100 ) : 0;

        $kept   = empty( $options['delete_original'] );
        $deferred = ( ! $kept && ! $removed_now );

        // Report the outcome honestly. A WebP can legitimately be larger than its
        // source (solid colours compress better as PNG/GIF), so a negative figure is
        // stated rather than hidden.
        if ( $pct > 0 ) {
            /* translators: 1: attachment id, 2: file name, 3: percentage saved. */
            $text = sprintf(
                __( 'Imagen #%1$d (%2$s) convertida a WebP, %3$d%% más ligera.', 'webp-studio' ),
                $attachment_id,
                wp_basename( $relative ),
                $pct
            );
        } elseif ( $pct < 0 ) {
            /* translators: 1: attachment id, 2: file name, 3: percentage increase. */
            $text = sprintf(
                __( 'Imagen #%1$d (%2$s) convertida a WebP; pesa %3$d%% más que el original.', 'webp-studio' ),
                $attachment_id,
                wp_basename( $relative ),
                abs( $pct )
            );
        } else {
            /* translators: 1: attachment id, 2: file name. */
            $text = sprintf(
                __( 'Imagen #%1$d (%2$s) convertida a WebP.', 'webp-studio' ),
                $attachment_id,
                wp_basename( $relative )
            );
        }

        if ( $kept ) {
            $text .= ' ' . __( 'El original se conservó.', 'webp-studio' );
        } elseif ( $deferred ) {
            $text .= ' ' . __( 'El original queda pendiente: se borrará cuando se compruebe que ningún contenido lo sigue usando.', 'webp-studio' );
        } else {
            $text .= ' ' . __( 'Ningún contenido lo usaba, así que el original ya está eliminado.', 'webp-studio' );
        }

        $this->history(
            'success',
            $text,
            array(
                'attachment' => $attachment_id,
                'file'       => $relative,
                'saved_pct'  => $pct,
                'original_removed'  => $removed_now,
                'original_pending'  => $deferred,
            )
        );

        $this->log( "Attachment {$attachment_id} converted to WebP ({$webp_relative})." );

        return $new_metadata;
    }

    /**
     * Records a skip with a machine-readable reason and a human explanation.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $reason       Machine-readable reason key.
     * @param string $message      Human-readable explanation.
     */
    private function skip( $attachment_id, $reason, $message ) {
        $this->history(
            'warning',
            sprintf(
                /* translators: 1: attachment id, 2: reason. */
                __( 'Imagen #%1$d omitida: %2$s', 'webp-studio' ),
                $attachment_id,
                $message
            ),
            array(
                'attachment' => $attachment_id,
                'reason'     => $reason,
            )
        );

        // Aggregate so a 500-image run does not store 500 entries.
        $skips = get_option( self::OPTION_SKIPS, array() );
        $skips = is_array( $skips ) ? $skips : array();

        if ( ! isset( $skips[ $reason ] ) ) {
            $skips[ $reason ] = array(
                'count'   => 0,
                'message' => $message,
            );
        }
        $skips[ $reason ]['count']++;

        if ( count( $skips ) > self::SKIPS_LIMIT ) {
            $skips = array_slice( $skips, 0, self::SKIPS_LIMIT, true );
        }

        update_option( self::OPTION_SKIPS, $skips, false );
        $this->log( "Attachment {$attachment_id} skipped ({$reason})." );
    }

    /**
     * First free uploads-relative WebP name for a source: b.jpg gives b.webp, and b.png
     * then gives b-png.webp, b-png-2.webp and so on.
     *
     * A name is taken when the file exists or when another attachment sharing the
     * stem already points at it. Distinct names are what keeps two sources with the
     * same base from overwriting each other's WebP.
     *
     * @param string $base          Uploads-relative path without extension.
     * @param string $ext           Source extension without the dot.
     * @param int    $attachment_id Attachment being converted.
     * @return string Relative path, or '' when none is free.
     */
    private function pick_webp_target( $base, $ext, $attachment_id ) {
        $taken = array();
        $stem  = WP_Image_WebP_Converter_Queue::stem_of( $base . '.' . $ext );

        $siblings = $this->queue()->stem_siblings( $stem, $attachment_id );

        // A failed lookup cannot show the name is free, so nothing is converted.
        if ( null === $siblings ) {
            return '';
        }

        foreach ( $siblings as $sibling ) {
            $taken[ $sibling['file'] ] = true;
        }

        $ext       = strtolower( $ext );
        $candidate = $base . '.webp';

        for ( $i = 0; $i < 50; $i++ ) {
            if ( ! isset( $taken[ $candidate ] ) && ! file_exists( $this->abs_path( $candidate ) ) ) {
                return $candidate;
            }

            $candidate = $base . '-' . $ext . ( $i ? '-' . ( $i + 1 ) : '' ) . '.webp';
        }

        return '';
    }

    /**
     * Whether another attachment already points at this uploads-relative path.
     *
     * @param string $relative      Uploads-relative path.
     * @param int    $attachment_id Attachment to exclude.
     * @return bool
     */
    private function webp_owned_by_other( $relative, $attachment_id ) {
        global $wpdb;

        return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
                $relative,
                (int) $attachment_id
            )
        );
    }

    /**
     * Whether this server's image editors can produce WebP.
     *
     * @return bool
     */
    public function editor_supports_webp() {
        if ( function_exists( 'imagewebp' ) ) {
            return true;
        }

        // An Imagick build may support WebP even when GD does not.
        if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {
            try {
                $formats = ( new Imagick() )->queryFormats( 'WEBP' );

                return ! empty( $formats );
            } catch ( Exception $e ) {
                return false;
            }
        }

        return false;
    }

    /**
     * Encodes a source image to WebP.
     *
     * @param string $source     Absolute source path.
     * @param string $target     Absolute WebP target path.
     * @param string $mime       Source MIME type.
     * @param int    $quality    WebP quality, kept within 0-MAX_QUALITY.
     * @param int    $max_size   Longest side in px; 0 keeps the size. Never enlarges.
     * @return bool
     */
    public function encode_webp( $source, $target, $mime, $quality, $max_size = 0 ) {
        if ( ! in_array( $mime, self::SUPPORTED_MIMES, true ) ) {
            return false;
        }

        $quality = self::clamp_quality( $quality );

        // GD cannot encode palette images to WebP: imagewebp() reports success while
        // writing a 0-byte file. Most GIFs and some PNGs are palette images, so
        // promote them to truecolor first and encode that instead.
        $editable = $source;
        $temp     = null;

        if ( 'image/gif' === $mime || 'image/png' === $mime ) {
            $promoted = $this->to_truecolor_temp( $source, $mime );
            if ( is_wp_error( $promoted ) ) {
                return false;
            }
            $editable = $promoted;
            // to_truecolor_temp() hands the source back when it needs no promotion:
            // that is the user's file, never a temporary one.
            $temp     = ( $promoted !== $source ) ? $promoted : null;
        }

        try {
            // WP_Image_Editor rather than raw GD calls. This is the API WordPress
            // itself uses, so the conversion honours site filters
            // (image_editor_output_format, wp_image_editors, wp_image_editor_*),
            // works on Imagick-only hosts, and picks up fixes such as lossless WebP
            // detection that a direct imagewebp() call bypasses.
            $editor = wp_get_image_editor( $editable );
            if ( is_wp_error( $editor ) ) {
                $this->log( 'Editor could not load source: ' . $editor->get_error_message() );
                return false;
            }

            $editor->set_quality( $quality );

            if ( $max_size > 0 ) {
                $dims = $editor->get_size();

                if ( ! empty( $dims['width'] ) && max( (int) $dims['width'], (int) $dims['height'] ) > $max_size ) {
                    $resized = $editor->resize( $max_size, $max_size, false );

                    if ( is_wp_error( $resized ) ) {
                        $this->log( 'Editor resize failed: ' . $resized->get_error_message() );
                        return false;
                    }
                }
            }

            // WordPress resets the quality inside save() whenever the output mime
            // differs from the source mime: get_output_format() calls set_quality()
            // with no argument, restoring the site default. Every real conversion goes
            // JPEG/PNG/GIF -> WebP, so without this the chosen quality is discarded and
            // everything is encoded at whatever the site default is. The filter is
            // evaluated inside _save(), after that reset.
            $apply_quality = function () use ( $quality ) {
                return $quality;
            };
            add_filter( 'wp_editor_set_quality', $apply_quality, 999 );

            // Pass the destination explicitly so the editor does not append its own suffix.
            $saved = $editor->save( $target, 'image/webp' );

            if ( is_wp_error( $saved ) ) {
                $this->log( 'Editor save failed: ' . $saved->get_error_message() );
                return false;
            }

            // The editor may have written a differently-named file (for example a
            // "-scaled" variant); normalise it onto the expected target.
            if ( ! empty( $saved['path'] ) && $saved['path'] !== $target && file_exists( $saved['path'] ) ) {
                if ( file_exists( $target ) ) {
                    @unlink( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
                if ( ! @rename( $saved['path'], $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    return false;
                }
            }
        } finally {
            // In finally: an exception or an early return must not leave the filter on.
            if ( isset( $apply_quality ) ) {
                remove_filter( 'wp_editor_set_quality', $apply_quality, 999 );
            }

            if ( $temp && file_exists( $temp ) ) {
                @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }
        }

        return $this->webp_is_valid( $target );
    }

    /**
     * Whether the produced file is a real, readable WebP.
     *
     * Checking size and readability is not paranoia. GD returns true from imagewebp()
     * while writing a 0-byte file for inputs it cannot encode, which would otherwise
     * leave a corrupt WebP in place of a working original.
     *
     * @param string $path Candidate WebP path.
     * @return bool
     */
    public function webp_is_valid( $path ) {
        if ( ! file_exists( $path ) ) {
            return false;
        }

        $size = filesize( $path );
        if ( ! $size || $size < 32 ) {
            $this->log( 'Encoder produced an empty or truncated file: ' . wp_basename( $path ) );
            return false;
        }

        $check = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $check || empty( $check['mime'] ) || 'image/webp' !== $check['mime'] ) {
            $this->log( 'Encoder produced a file that is not a valid WebP: ' . wp_basename( $path ) );
            return false;
        }

        return true;
    }

    /**
     * Promotes a palette image to truecolor and writes it to a temporary PNG.
     *
     * The caller encodes that temporary file and deletes it. Nothing is written next
     * to the original, and the original is never modified. Transparency survives:
     * the temporary file is a PNG with an alpha channel, not a JPEG.
     *
     * @param string $source Absolute source path.
     * @param string $mime   Source MIME type.
     * @return string|WP_Error Temporary file path, the source itself when it needs no
     *                         promotion, WP_Error on failure.
     */
    private function to_truecolor_temp( $source, $mime ) {
        $loader = ( 'image/gif' === $mime ) ? 'imagecreatefromgif' : 'imagecreatefrompng';

        // Imagick-only host: the editor reads the file as it is.
        if ( ! function_exists( $loader ) ) {
            return $source;
        }

        $image = @$loader( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( ! $image ) {
            return new WP_Error( 'wcfn_load_failed', __( 'No se pudo leer la imagen.', 'webp-studio' ) );
        }

        // Already truecolor: the caller can encode the original directly.
        if ( imageistruecolor( $image ) ) {
            imagedestroy( $image );
            return $source;
        }

        if ( ! imagepalettetotruecolor( $image ) ) {
            imagedestroy( $image );
            return new WP_Error( 'wcfn_alloc_failed', __( 'No se pudo reservar memoria para la imagen.', 'webp-studio' ) );
        }

        imagealphablending( $image, false );
        imagesavealpha( $image, true );

        // The name must end in .png or Imagick cannot tell the format. wp_tempnam()
        // creates its own empty file, which is removed so none is left behind.
        $reserved = wp_tempnam( $source );
        if ( ! $reserved ) {
            imagedestroy( $image );
            return new WP_Error( 'wcfn_temp_failed', __( 'No se pudo crear el archivo temporal.', 'webp-studio' ) );
        }

        @unlink( $reserved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $temp = $reserved . '.png';

        $written = imagepng( $image, $temp );
        imagedestroy( $image );

        if ( ! $written ) {
            @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return new WP_Error( 'wcfn_promote_failed', __( 'No se pudo preparar la imagen para convertir.', 'webp-studio' ) );
        }

        return $temp;
    }

    /**
     * Detects multi-frame GIFs.
     *
     * @param string $path Absolute GIF path.
     * @return bool
     */
    private function is_animated_gif( $path ) {
        $handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $handle ) {
            return false;
        }

        // The whole file, in chunks: a second frame can sit past any fixed prefix. The
        // 3-byte tail keeps a signature split across two chunks from being missed.
        $frames = 0;
        $tail   = '';

        while ( $frames < 2 && ! feof( $handle ) ) {
            $chunk   = $tail . (string) fread( $handle, 1048576 );
            $frames += substr_count( $chunk, "\x00\x21\xF9\x04" );
            $tail    = substr( $chunk, -3 );
        }

        fclose( $handle );

        return $frames > 1;
    }

    /**
     * Rewrites the stored guid.
     *
     * wp_insert_post() forces $guid = get_post_field( 'guid', $post_id ) on update,
     * so wp_update_post( array( 'guid' => ... ) ) is silently ignored. The guid is
     * written directly, then the post cache is invalidated.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $old_abs       Absolute path of the previous file.
     * @param string $new_abs       Absolute path of the new file.
     */
    private function update_guid( $attachment_id, $old_abs, $new_abs ) {
        global $wpdb;

        $guid = get_post_field( 'guid', $attachment_id );
        if ( ! $guid ) {
            return;
        }

        $updated = str_replace( wp_basename( $old_abs ), wp_basename( $new_abs ), $guid );
        if ( $updated === $guid ) {
            return;
        }

        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->posts,
            array( 'guid' => $updated ),
            array( 'ID' => $attachment_id ),
            array( '%s' ),
            array( '%d' )
        );

        clean_post_cache( $attachment_id );
    }

    /* ------------------------------------------------------------------ */
    /* Background processing                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Arms the background job whenever a run is pending and none is scheduled.
     *
     * Runs on every init so an interrupted run resumes on its own.
     */
    public function maybe_reschedule_cron() {
        if ( ! get_option( self::OPTION_ACTIVE, 0 ) ) {
            return;
        }

        if ( wp_next_scheduled( self::CRON_HOOK ) ) {
            return;
        }

        wp_schedule_single_event( time() + 5, self::CRON_HOOK );
    }

    /**
     * WP-Cron entry point.
     */
    public function process_cron_batch() {
        $this->process_batch( self::CRON_BATCH_SIZE );
    }

    /**
     * Converts a bounded batch, then re-arms itself if work remains.
     *
     * @param int $limit Maximum attachments to convert in this tick.
     * @return int Number of successful conversions.
     */
    public function process_batch( $limit ) {
        // Structural guarantee: never convert during a visitor or admin page view.
        if ( ! $this->batch_context_ok() ) {
            return 0;
        }

        if ( ! get_option( self::OPTION_ACTIVE, 0 ) ) {
            return 0;
        }

        // Prevent two concurrent runs from processing the same cursor range.
        $queue = $this->queue();
        if ( ! $queue->acquire_lock( self::LOCK_NAME ) ) {
            return 0;
        }

        try {
            return $this->run_batch( (int) $limit );
        } finally {
            $queue->release_lock( self::LOCK_NAME );
        }
    }

    /**
     * Performs the batch. Callers must hold the lock.
     *
     * @param int $limit Batch size.
     * @return int Successful conversions.
     */
    private function run_batch( $limit ) {
        global $wpdb;

        $options = $this->get_options();
        $cursor  = (int) get_option( self::OPTION_CURSOR, 0 );

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                   AND post_mime_type IN ('image/jpeg','image/png','image/gif')
                   AND ID > %d
                 ORDER BY ID ASC
                 LIMIT %d",
                $cursor,
                $limit
            )
        );

        $ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

        // Nothing left to do.
        if ( empty( $ids ) ) {
            $this->finish_run();

            return 0;
        }

        // A short batch is processed normally and only then ends the run. Bailing out
        // early here used to skip the conversions entirely, so the final batch of a
        // small library was silently never done.

        // A run started from the interface processes regardless of the "convert new
            // uploads" toggle: that option governs future uploads, not an explicit
            // request to convert the existing library.
            $options['enabled'] = 1;
        $succeeded          = 0;
        $failed             = 0;
        $highest            = $cursor;

        foreach ( $ids as $id ) {
            // Before converting, not after: a fatal on this image must not make the
            // next tick start from it again.
            update_option( self::OPTION_CURSOR, $id );

            $metadata = $this->convert_attachment( $id, $options, null );

            if ( is_array( $metadata ) ) {
                wp_update_attachment_metadata( $id, $metadata );
                $succeeded++;
            } else {
                $failed++;
            }

            if ( $id > $highest ) {
                $highest = $id;
            }
        }

        update_option( self::OPTION_CURSOR, $highest );
        update_option( self::OPTION_PROCESSED, (int) get_option( self::OPTION_PROCESSED, 0 ) + $succeeded );
        update_option( self::OPTION_FAILED, (int) get_option( self::OPTION_FAILED, 0 ) + $failed );
        update_option( self::OPTION_UPDATED, current_time( 'mysql' ) );

        // Terminate on "nothing convertible left" rather than on count arithmetic,
        // which could never complete when a conversion failed.
        $remaining = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_mime_type IN ('image/jpeg','image/png','image/gif')"
        );

        // End the run when nothing convertible is left. A short batch is also the end of
        // the queue: there is no next page to fetch, so scheduling another tick would
        // only spin until the empty-query branch closes it.
        if ( 0 === $remaining || count( $ids ) < $limit ) {
            $this->finish_run( $succeeded, $failed );
        } else {
            wp_schedule_single_event( time() + 5, self::CRON_HOOK );
        }

        $this->log( "Batch done: {$succeeded} converted, {$failed} failed, {$remaining} remaining." );

        return $succeeded;
    }

    /**
     * Marks a run as finished and reports the outcome.
     *
     * A finished run always produces a closing entry, so the user is never left with a
     * run that silently stopped. Skipped images are listed with their reasons rather
     * than just counted, because "5 skipped" alone explains nothing.
     *
     * @param int $succeeded Images converted in the final batch.
     * @param int $failed    Images that failed in the final batch.
     */
    private function finish_run( $succeeded = 0, $failed = 0 ) {
        update_option( self::OPTION_ACTIVE, 0 );

        $scheduled = wp_next_scheduled( self::CRON_HOOK );
        if ( $scheduled ) {
            wp_unschedule_event( $scheduled, self::CRON_HOOK );
        }

        $processed = (int) get_option( self::OPTION_PROCESSED, 0 );
        $skipped   = (int) get_option( self::OPTION_FAILED, 0 );
        $skips     = get_option( self::OPTION_SKIPS, array() );
        $skips     = is_array( $skips ) ? $skips : array();

        $summary = sprintf(
            /* translators: 1: converted count, 2: skipped count. */
            __( 'Conversión finalizada: %1$d convertidas, %2$d omitidas.', 'webp-studio' ),
            $processed,
            $skipped
        );

        if ( $skips ) {
            $parts = array();
            foreach ( $skips as $reason ) {
                $parts[] = sprintf(
                    /* translators: 1: skip count, 2: reason message. */
                    __( '%1$d — %2$s', 'webp-studio' ),
                    (int) $reason['count'],
                    $reason['message']
                );
            }
            $summary .= ' ' . implode( ' ', $parts );
        }

        $this->history(
            $skipped > 0 ? 'warning' : 'success',
            $summary,
            array(
                'converted' => $processed,
                'skipped'   => $skipped,
                'reasons'   => $skips,
            )
        );
    }

    /**
     * Starts a new background run.
     *
     * Public so the WP-CLI layer can start a run the way the admin screen does,
     * through this one method rather than a second implementation of the same
     * counter reset and cron arming. It schedules the work and returns; it never
     * converts anything itself.
     */
    public function start_run() {
        global $wpdb;

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_mime_type IN ('image/jpeg','image/png','image/gif')"
        );

        update_option( self::OPTION_TOTAL, $total );
        update_option( self::OPTION_CURSOR, 0 );
        update_option( self::OPTION_PROCESSED, 0 );
        update_option( self::OPTION_FAILED, 0 );
        update_option( self::OPTION_ACTIVE, $total > 0 ? 1 : 0 );

        $scheduled = wp_next_scheduled( self::CRON_HOOK );
        if ( $scheduled ) {
            wp_unschedule_event( $scheduled, self::CRON_HOOK );
        }
        if ( $total > 0 ) {
            wp_schedule_single_event( time() + 5, self::CRON_HOOK );
        }

        // Reset the per-run skip aggregation so it describes this run only.
        delete_option( self::OPTION_SKIPS );

        $this->history(
            'info',
            0 === $total
                ? __( 'No quedan imágenes por convertir.', 'webp-studio' )
                : sprintf(
                    /* translators: %d: number of images. */
                    _n(
                        'Conversión en segundo plano iniciada: %d imagen pendiente. Puedes cerrar esta página.',
                        'Conversión en segundo plano iniciada: %d imágenes pendientes. Puedes cerrar esta página.',
                        $total,
                        'webp-studio'
                    ),
                    $total
                ),
            array( 'total' => $total )
        );

        $this->log( "Background run started for {$total} attachments." );
    }

    /* ------------------------------------------------------------------ */
    /* AJAX                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Verifies the request origin for admin AJAX.
     *
     * Both checks are required: the nonce proves the request came from a screen this
     * plugin rendered, and the capability check stops a logged-in user without
     * manage_options from reusing a nonce they observed elsewhere.
     */
    private function require_nonce() {
        check_ajax_referer( 'webp_converter_for_news', '_ajax_nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes', 'webp-studio' ), 403 );
        }
    }

    /**
     * Current run status.
     */
    public function ajax_get_status() {
        $this->require_nonce();
        wp_send_json_success( $this->build_status() );
    }

    /**
     * Advances one small batch from the settings page.
     *
     * This exists so progress continues even when WP-Cron has no traffic to run on.
     */
    public function ajax_run_batch() {
        $this->require_nonce();

        if ( ! get_option( self::OPTION_ACTIVE, 0 ) ) {
            $this->start_run();
        }

        $this->process_batch( self::REQUEST_BATCH_SIZE );

        wp_send_json_success( $this->build_status() );
    }

    /**
     * Builds the status payload.
     *
     * A boolean flag is returned instead of a translated string so the browser
     * side never compares against a localized literal.
     *
     * @return array
     */
    private function build_status() {
        return $this->build_status_payload();
    }

    /**
     * Builds the single status payload shared by the screen and the AJAX endpoint.
     *
     * One source of truth: the counters a card shows and the sentence next to it are
     * computed here, so they can never disagree. Library inventory (total/converted/
     * pending) is kept separate from the last run's work figures, because adding the
     * two would double-count anything already converted in an earlier run.
     *
     * @return array
     */
    /**
     * Encodes a copy of a file as WebP at the given quality.
     *
     * Public so the verification script can assert that quality actually changes the
     * output size, rather than trusting that it does.
     *
     * @param string $source  Absolute source path.
     * @param int    $quality Quality 0-MAX_QUALITY.
     * @return string|false Path to a temporary WebP, or false.
     */
    public function encode_preview( $source, $quality ) {
        $editor = wp_get_image_editor( $source );
        if ( is_wp_error( $editor ) ) {
            return false;
        }

        $quality = self::clamp_quality( $quality );
        $editor->set_quality( $quality );

        $apply_quality = function () use ( $quality ) {
            return $quality;
        };
        add_filter( 'wp_editor_set_quality', $apply_quality, 999 );

        $saved = $editor->save( wp_tempnam( 'wps-preview.webp' ), 'image/webp' );

        remove_filter( 'wp_editor_set_quality', $apply_quality, 999 );

        return is_wp_error( $saved ) || empty( $saved['path'] ) ? false : $saved['path'];
    }

    public function build_status_payload() {
        $stats     = $this->get_statistics();
        $pending   = (int) $stats['pending'];
        $total     = (int) $stats['total'];
        $converted = (int) $stats['converted'];

        $active    = (int) get_option( self::OPTION_ACTIVE, 0 );
        $processed = (int) get_option( self::OPTION_PROCESSED, 0 );
        $skipped   = (int) get_option( self::OPTION_FAILED, 0 );
        $run_total = (int) get_option( self::OPTION_TOTAL, 0 );
        $cursor    = (int) get_option( self::OPTION_CURSOR, 0 );
        $skips     = get_option( self::OPTION_SKIPS, array() );
        $skips     = is_array( $skips ) ? $skips : array();
        $updated   = get_option( self::OPTION_UPDATED, '' );

        $coverage = $total > 0 ? (int) round( ( $converted / $total ) * 100 ) : 0;
        $scheduled = (bool) wp_next_scheduled( self::CRON_HOOK );

        // Unreadable settings outrank every other state. Until they are saved again
        // the form shows defaults that are not what will actually run, so "todo
        // convertido" or "procesando" would both be a lie about the configuration.
        $settings_problem = $this->settings_problem();

        // Distinct states, so the interface never claims "completed" while work is
        // pending, and never shows a percentage it cannot support.
        if ( ! $this->editor_supports_webp() ) {
            $state = 'failed';
            $message = __( 'Este servidor no puede generar WebP, así que no se puede convertir nada.', 'webp-studio' );
        } elseif ( null !== $settings_problem ) {
            $state = 'misconfigured';
            $message = $settings_problem;
        } elseif ( $active && $pending > 0 && 0 === $processed ) {
            $state = 'preparing';
            $message = __( 'Preparando la conversión en segundo plano…', 'webp-studio' );
        } elseif ( $active && $pending > 0 && ! $scheduled && $processed > 0 ) {
            $state = 'queued';
            $message = __( 'Trabajo en cola. El planificador del sistema lo retomará automáticamente.', 'webp-studio' );
        } elseif ( $active && $pending > 0 ) {
            $state = 'running';
            $message = sprintf(
                /* translators: 1: processed count, 2: pending count. */
                __( 'Procesando en segundo plano: %1$d convertidas, %2$d pendientes.', 'webp-studio' ),
                $processed,
                $pending
            );
        } elseif ( $pending > 0 ) {
            $state = 'idle';
            $message = sprintf(
                /* translators: %d: pending count. */
                _n(
                    'Queda %d imagen sin convertir. Usa "Convertir %d imágenes" para continuar.',
                    'Quedan %d imágenes sin convertir. Usa "Convertir %d imágenes" para continuar.',
                    $pending,
                    'webp-studio'
                ),
                $pending,
                $pending
            );
        } elseif ( $skipped > 0 ) {
            $state = 'done_with_issues';
            $message = sprintf(
                /* translators: 1: converted count, 2: skipped count. */
                __( 'La última ejecución convirtió %1$d imágenes y conservó %2$d sin tocar. Revisa el registro de actividad para ver los motivos.', 'webp-studio' ),
                $processed,
                $skipped
            );
        } else {
            $state = 'done';
            $message = __( 'Todo convertido. No queda ninguna imagen sin procesar.', 'webp-studio' );
        }

        return array(
            'state'     => $state,
            'running'   => in_array( $state, array( 'preparing', 'queued', 'running' ), true ),
            'coverage'  => $coverage,
            'total'     => $total,
            'converted' => $converted,
            'pending'   => $pending,
            // Work figures for the last run, not library inventory.
            'processed' => $processed,
            'skipped'   => $skipped,
            'runTotal'  => $run_total,
            'skips'     => $skips,
            'updated'   => $updated,
            'message'   => $message,
            // Identity of the current work, so a stale response can be discarded.
            'runId'     => $active ? (string) $run_total . ':' . $cursor : 'idle',
            'cursor'    => $cursor,
        );
    }

    /**
     * Starts a background run from the interface.
     *
     * Separate from the settings form on purpose: saving configuration must never
     * start work, and the confirmation belongs to the action, not to the save.
     */
    public function ajax_start_run() {
        $this->require_nonce();

        $options = $this->get_options();

        // The run uses saved configuration. Unsaved form values are not applied, and
        // the interface says so rather than pretending otherwise.
        if ( get_option( self::OPTION_ACTIVE, 0 ) ) {
            wp_send_json_error( __( 'Ya hay una conversión en curso.', 'webp-studio' ), 409 );
        }

        $this->start_run();

        wp_send_json_success(
            array(
                'message' => __( 'Conversión en segundo plano iniciada. Puedes cerrar esta página.', 'webp-studio' ),
                'status'  => $this->build_status_payload(),
            )
        );
    }

    /**
     * Re-encodes the sample image at the chosen quality and returns the result.
     *
     * Cached per (attachment, quality) so dragging the slider does not re-encode on every
     * step. Nothing is added to the media library: the file is a temporary preview that
     * WordPress cleans up on its own.
     */
    public function ajax_preview() {
        $this->require_nonce();

        $quality = isset( $_REQUEST['quality'] )
            ? self::clamp_quality( absint( $_REQUEST['quality'] ) )
            : 80;

        // The preview re-encodes the plugin's own sample, not a real attachment.
        $sample = $this->get_sample_image();
        if ( ! $sample ) {
            wp_send_json_error( __( 'No se pudo preparar la imagen de ejemplo.', 'webp-studio' ), 500 );
        }

        $file = $sample['path'];

        $key    = 'wcfn_preview_' . $quality;
        $cached = get_transient( $key );

        if ( is_array( $cached ) && ! empty( $cached['path'] ) && file_exists( $cached['path'] ) ) {
            wp_send_json_success( $this->preview_payload( $cached['path'], $file, $quality ) );
        }

        $editor = wp_get_image_editor( $file );
        if ( is_wp_error( $editor ) ) {
            wp_send_json_error( $editor->get_error_message(), 500 );
        }

        $editor->set_quality( $quality );

        // WordPress resets the quality inside save() whenever the output mime differs
        // from the source mime: get_output_format() calls set_quality() with no
        // argument, restoring the site default (86 on this host). A PNG or JPEG source
        // saved as WebP therefore ignores whatever was requested. The filter is applied
        // inside _save(), after that reset, so it is the only lever that survives.
        $apply_quality = function () use ( $quality ) {
            return $quality;
        };
        add_filter( 'wp_editor_set_quality', $apply_quality, 999 );

        // Write straight into the preview folder so the returned URL is fetchable.
        // Naming it by quality also keeps repeated previews idempotent.
        $target = trailingslashit( $this->preview_dir() ) . 'q' . $quality . '.webp';
        $saved  = $editor->save( $target, 'image/webp' );

        remove_filter( 'wp_editor_set_quality', $apply_quality, 999 );

        if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
            wp_send_json_error(
                is_wp_error( $saved )
                    ? $saved->get_error_message()
                    : __( 'No se pudo generar la vista previa.', 'webp-studio' ),
                500
            );
        }

        $path = $saved['path'];

        if ( ! $this->webp_is_valid( $path ) ) {
            @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            wp_send_json_error( __( 'La vista previa no se pudo generar.', 'webp-studio' ), 500 );
        }

        if ( $path !== $target && file_exists( $target ) ) {

            @unlink( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }


        set_transient( $key, array( 'path' => $path ), DAY_IN_SECONDS );
        wp_send_json_success( $this->preview_payload( $path, $file, $quality ) );


}
    public function ajax_toggle_activity_log() {
        $this->require_nonce();

        $options = $this->get_options();
        $options["activity_log"] = empty( $options["activity_log"] ) ? 1 : 0;

        update_option( self::OPTION_NAME, $options );
        wp_send_json_success(
            array(
                "message" => __( "Registro de actividad " . ( $options["activity_log"] ? "activado" : "desactivado" ), "webp-studio" ),
                "activity_log" => $options["activity_log"],
            )
        );
    }

    /**
     * Builds the JSON payload for a generated preview.
     *
     * @param string $path Preview file path.
     * @param string $file Original file path.
     * @return array
     */
    private function preview_payload( $path, $file, $quality = 80 ) {
        $uploads  = wp_upload_dir();
        $size     = (int) filesize( $path );
        $original = (int) filesize( $file );

        // Comparing a WebP against a PNG source would always read as a loss, because PNG
        // stores this image losslessly. The honest comparison is against the JPEG the
        // plugin would realistically convert: same image, lossy, at the same quality.
        $jpeg_size  = $this->jpeg_reference_size( $file, $quality );
        $delta      = ( $jpeg_size > 0 && $size > 0 )
            ? (int) round( ( ( $jpeg_size - $size ) / $jpeg_size ) * 100 )
            : 0;

        return array(
            // The URL must address the real file. Earlier the preview was written to
            // /tmp by wp_tempnam() while the URL pointed at uploads, so the image never
            // loaded. Previews live in one dedicated folder and the name is derived
            // from the actual file.
            'url'           => trailingslashit( $uploads['baseurl'] ) . self::PREVIEW_DIR . '/' . wp_basename( $path ),
            'size'          => $size,
            'sizeLabel'     => size_format( $size ),
            'jpegSize'      => $jpeg_size,
            'jpegLabel'     => $jpeg_size > 0 ? size_format( $jpeg_size ) : '',
            'savings'       => $delta,
        );
    }

    /**
     * Encodes the sample as JPEG at the same quality, as a like-for-like reference.
     *
     * @param string $file    Sample image path.
     * @param int    $quality Quality to encode at.
     * @return int Bytes, or 0 on failure.
     */
    private function jpeg_reference_size( $file, $quality = 80 ) {
        static $cache = array();

        if ( isset( $cache[ $file ] ) ) {
            return $cache[ $file ];
        }

        $image = @imagecreatefrompng( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $image ) {
            $cache[ $file ] = 0;

            return 0;
        }

        $temp = wp_tempnam( 'wcfn-ref' );
        $ok   = $temp ? imagejpeg( $image, $temp, (int) $quality ) : false;
        imagedestroy( $image );

        $size              = ( $ok && file_exists( $temp ) ) ? (int) filesize( $temp ) : 0;
        $cache[ $file ]    = $size;

        if ( $temp ) {
            @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        return $size;
    }

    /**
     * Ensures the plugin's uploads subfolder exists and returns its path.
     *
     * @return string
     */
    private function preview_dir() {
        $uploads = wp_upload_dir();
        $dir     = trailingslashit( $uploads['basedir'] ) . self::PREVIEW_DIR;

        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        return $dir;
    }

    /**
     * Empties the activity history.
     */
    public function ajax_clear_history() {
        $this->require_nonce();

        delete_option( self::OPTION_HISTORY );
        delete_option( self::OPTION_SKIPS );

        wp_send_json_success(
            array( 'message' => __( 'Registro vaciado.', 'webp-studio' ) )
        );
    }

    /**
     * Returns recent history entries for live polling.
     *
     * Paged so the screen never has to load the entire history to render.
     */
    public function ajax_get_history() {
        $this->require_nonce();

        $page    = isset( $_REQUEST['page'] ) ? max( 1, absint( $_REQUEST['page'] ) ) : 1;
        $per     = 10;
        $entries = array_slice( $this->get_history_entries( $page * $per ), ( $page - 1 ) * $per, $per );

        wp_send_json_success(
            array(
                'entries' => $entries,
                'page'    => $page,
                'perPage' => $per,
                'total'   => count( $this->get_history_entries( PHP_INT_MAX ) ),
            )
        );
    }

    /* ------------------------------------------------------------------ */
    /* Rewrite queue                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Reads a request flag as a boolean.
     *
     * @param string $key Request key.
     * @return bool
     */
    private function request_flag( $key ) {
        return isset( $_REQUEST[ $key ] ) && '1' === sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
    }

    /**
     * Queue counters for the settings screen.
     */
    public function ajax_queue_status() {
        $this->require_nonce();

        wp_send_json_success( $this->queue()->get_progress() );
    }

    /**
     * Creates or reconciles the queue tables on demand.
     *
     * The lazy check in the queue class already covers an upgrade, but an admin
     * whose dbDelta failed under a restrictive DDL privilege needs a way to try
     * again without reactivating the plugin.
     */
    public function ajax_queue_install() {
        $this->require_nonce();

        $queue = $this->queue();
        $ready = $queue->install_tables();

        if ( ! $ready ) {
            wp_send_json_error(
                __( 'No se pudieron crear las tablas de la cola. Comprueba los permisos de la base de datos.', 'webp-studio' ),
                500
            );
        }

        wp_send_json_success(
            array(
                'message' => __( 'Tablas de la cola listas.', 'webp-studio' ),
                'progress' => $queue->get_progress(),
            )
        );
    }

    /**
     * Builds the queue from the database.
     *
     * Bounded by the AJAX budget, like every other entry point here: a scan of a
     * large library cannot finish inside one request, and it resumes from its
     * own cursor on the next tick.
     */
    public function ajax_queue_enqueue() {
        $this->require_nonce();

        $queue = $this->queue();

        $meta_keys = array();
        if ( isset( $_REQUEST['meta_keys'] ) ) {
            $raw = sanitize_text_field( wp_unslash( $_REQUEST['meta_keys'] ) );
            foreach ( explode( ',', $raw ) as $key ) {
                $key = trim( $key );
                if ( '' !== $key ) {
                    $meta_keys[] = sanitize_key( $key );
                }
            }
        }

        $result = $queue->enqueue_from_scan(
            array(
                'dry_run'           => $this->request_flag( 'dry_run' ),
                'meta_keys'         => $meta_keys,
                'include_revisions' => $this->request_flag( 'include_revisions' ),
                'include_options'   => ! $this->request_flag( 'skip_options' ),
                'restart'           => $this->request_flag( 'restart' ),
                'explicit'          => true,
                'budget'            => WP_Image_WebP_Converter_Queue::AJAX_BUDGET,
            )
        );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $queue->get_progress(),
                'message'  => $this->queue_enqueue_message( $result ),
            )
        );
    }

    /**
     * Human-readable summary of a scan slice.
     *
     * @param array $result Scan result.
     * @return string
     */
    private function queue_enqueue_message( array $result ) {
        if ( ! empty( $result['dry_run'] ) ) {
            return sprintf(
                /* translators: 1: posts inspected, 2: entries that would be queued. */
                __( 'Simulación: %1$d entradas revisadas, %2$d se encolarían. No se ha escrito nada.', 'webp-studio' ),
                (int) $result['scanned'],
                (int) $result['queued']
            );
        }

        $message = sprintf(
            /* translators: 1: posts inspected, 2: entries queued, 3: duplicates ignored. */
            __( 'Encolado: %1$d entradas revisadas, %2$d en la cola, %3$d ya estaban.', 'webp-studio' ),
            (int) $result['scanned'],
            (int) $result['queued'],
            (int) $result['duplicates']
        );

        if ( empty( $result['finished'] ) ) {
            $message .= ' ' . __( 'El escaneo continúa en segundo plano.', 'webp-studio' );
        }

        return $message;
    }

    /**
     * Rewrites pending entries for as long as the AJAX budget lasts.
     */
    public function ajax_queue_process() {
        $this->require_nonce();

        $queue  = $this->queue();
        $result = $queue->process(
            array(
                'dry_run' => $this->request_flag( 'dry_run' ),
                'budget'  => WP_Image_WebP_Converter_Queue::AJAX_BUDGET,
            )
        );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $queue->get_progress(),
                'message'  => $this->queue_process_message( $result ),
            )
        );
    }

    /**
     * Human-readable summary of a processing slice.
     *
     * @param array $result Process result.
     * @return string
     */
    private function queue_process_message( array $result ) {
        if ( 'context' === $result['reason'] ) {
            return __( 'La reescritura solo se ejecuta desde el planificador o desde esta pantalla, nunca durante la carga de una página.', 'webp-studio' );
        }

        if ( 'locked' === $result['reason'] ) {
            return __( 'Ya hay otra ejecución en curso. Se reintentará en el siguiente ciclo.', 'webp-studio' );
        }

        if ( 'empty' === $result['reason'] ) {
            return __( 'No queda nada pendiente en la cola.', 'webp-studio' );
        }

        if ( ! empty( $result['dry_run'] ) ) {
            return sprintf(
                /* translators: 1: entries inspected, 2: URLs that would change. */
                __( 'Simulación: %1$d entradas revisadas, %2$d URLs cambiarían. No se ha escrito nada.', 'webp-studio' ),
                (int) $result['processed'],
                (int) $result['replacements']
            );
        }

        return sprintf(
            /* translators: 1: entries processed, 2: entries rewritten, 3: URLs changed, 4: entries skipped, 5: elapsed seconds. */
            __( 'Procesadas %1$d entradas, %2$d reescritas (%3$d URLs), %4$d omitidas. Han pasado %5$s s.', 'webp-studio' ),
            (int) $result['processed'],
            (int) $result['rewritten'],
            (int) $result['replacements'],
            (int) $result['skipped'],
            number_format_i18n( (float) $result['elapsed'], 2 )
        );
    }

    /**
     * Restores the previous value of one entry.
     */
    public function ajax_queue_rollback() {
        $this->require_nonce();

        $queue  = $this->queue();
        $result = $queue->rollback( isset( $_REQUEST['queue_id'] ) ? absint( $_REQUEST['queue_id'] ) : 0 );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success(
            array(
                'restored' => true,
                'progress' => $queue->get_progress(),
                'message'  => sprintf(
                    /* translators: %d: entry id. */
                    __( 'Entrada #%d restaurada a su valor anterior.', 'webp-studio' ),
                    (int) $result['queueId']
                ),
            )
        );
    }

    /**
     * Deletes the finished history rows.
     *
     * Requires an explicit confirm flag on the server as well as twice in the
     * browser. This is the only irreversible action in the whole feature, and a
     * single mis-clicked button must not be able to destroy the ability to undo.
     */
    public function ajax_queue_purge() {
        $this->require_nonce();

        if ( ! $this->request_flag( 'confirm' ) ) {
            wp_send_json_error( __( 'El borrado del historial necesita una confirmación explícita.', 'webp-studio' ), 400 );
        }

        $queue  = $this->queue();
        $result = $queue->purge_log( true );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success(
            array(
                'deleted'   => (int) $result['deleted'],
                'remaining' => isset( $result['remaining'] ) ? (int) $result['remaining'] : 0,
                'progress'  => $queue->get_progress(),
                'message'   => sprintf(
                    /* translators: %d: number of history rows removed. */
                    __( 'Historial purgado: %d entradas eliminadas.', 'webp-studio' ),
                    (int) $result['deleted']
                ),
            )
        );
    }

    /**
     * Runs one slice of the verified purge of originals.
     *
     * Separate from ajax_queue_purge(), which purges the REWRITE HISTORY and is
     * untouched by this: that one destroys the ability to undo a rewrite, this
     * one deletes files from disk. Two different consequences, two different
     * buttons, two different endpoints.
     *
     * @return void
     */
    public function ajax_queue_purge_originals() {
        $this->require_nonce();

        $queue  = $this->queue();
        $result = $queue->purge_verified(
            array(
                'dry_run' => $this->request_flag( 'dry_run' ),
                'budget'  => WP_Image_WebP_Converter_Queue::AJAX_BUDGET,
            )
        );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $queue->get_progress(),
                'message'  => $this->queue_purge_message( $result ),
            )
        );
    }

    /**
     * Human-readable summary of a verified-purge slice.
     *
     * The refusal messages matter as much as the successful one. "No se ha
     * borrado nada porque todavía no se ha comprobado el contenido" is the only
     * honest answer when the reference index is unusable, and the interface has
     * to say it rather than report zero deletions as if there were nothing to do.
     *
     * @param array $result Purge result.
     * @return string
     */
    private function queue_purge_message( array $result ) {
        if ( 'context' === $result['reason'] ) {
            return __( 'El borrado verificado solo se ejecuta desde el planificador o desde esta pantalla, nunca durante la carga de una página.', 'webp-studio' );
        }

        if ( 'locked' === $result['reason'] ) {
            return __( 'Ya hay otra ejecución en curso. Se reintentará en el siguiente ciclo.', 'webp-studio' );
        }

        if ( 'rewrite_pending' === $result['reason'] ) {
            return sprintf(
                /* translators: %d: pending rewrite entries. */
                __( 'No se ha borrado nada: quedan %d entradas de reescritura sin terminar. Un contenido que aún apunta al .jpg se quedaría con una imagen rota si se borrara ahora.', 'webp-studio' ),
                isset( $result['openRewrite'] ) ? (int) $result['openRewrite'] : 0
            );
        }

        if ( 'refs_incomplete' === $result['reason'] && 'content_changed' === $this->queue()->refs_blocker() ) {
            return __( 'No se ha borrado nada: se acaba de reescribir contenido, así que la revisión anterior ya no describe lo que hay guardado. Vuelve a escanear desde el principio y vuelve a intentarlo.', 'webp-studio' );
        }

        if ( 'refs_incomplete' === $result['reason'] ) {
            return __( 'No se ha borrado nada: todavía no se ha revisado todo el contenido del sitio, así que no es posible demostrar que esos originales estén libres. Pulsa "Buscar enlaces antiguos" y espera a que termine.', 'webp-studio' );
        }

        if ( 'empty' === $result['reason'] ) {
            return __( 'No hay ningún original pendiente de borrar.', 'webp-studio' );
        }

        if ( ! empty( $result['dry_run'] ) ) {
            return sprintf(
                /* translators: 1: attachments examined, 2: files that would be removed, 3: held back. */
                __( 'Simulación: %1$d revisados, %2$d archivos se borrarían y %3$d se conservarían (siguen en uso, comparten archivo o les falta el WebP). No se ha escrito nada.', 'webp-studio' ),
                (int) $result['scanned'],
                (int) $result['files'],
                (int) $result['waiting']
            );
        }

        return sprintf(
            /* translators: 1: attachments reviewed, 2: originals deleted, 3: held back because still referenced. */
            __( 'Verificados %1$d originales: %2$d eliminados y %3$d conservados (siguen en uso, comparten archivo o les falta el WebP).', 'webp-studio' ),
            (int) $result['scanned'],
            (int) $result['purged'],
            (int) $result['waiting']
        );
    }

    /* ------------------------------------------------------------------ */
    /* Lightening of existing WebP                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Job and backup figures for the screen.
     */
    public function ajax_lighten_status() {
        $this->require_nonce();

        wp_send_json_success( array( 'progress' => $this->lighten()->get_progress() ) );
    }

    /**
     * Starts the background job. It only schedules: the screen then pushes batches.
     */
    public function ajax_lighten_start() {
        $this->require_nonce();

        $lighten = $this->lighten();
        $result  = $lighten->start();

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message(), 'active' === $result->get_error_code() ? 409 : 400 );
        }

        wp_send_json_success(
            array(
                'message'  => __( 'Aligerado iniciado. Puedes cerrar esta página.', 'webp-studio' ),
                'progress' => $lighten->get_progress(),
            )
        );
    }

    /**
     * Cancels the job. What was lightened stays lightened.
     */
    public function ajax_lighten_stop() {
        $this->require_nonce();

        $lighten = $this->lighten();
        $lighten->stop();

        wp_send_json_success(
            array(
                'message'  => __( 'Aligerado detenido.', 'webp-studio' ),
                'progress' => $lighten->get_progress(),
            )
        );
    }

    /**
     * Pushes a small batch from the screen, so the job advances without cron traffic.
     */
    public function ajax_lighten_batch() {
        $this->require_nonce();

        $lighten = $this->lighten();
        $result  = $lighten->process( array( 'budget' => WP_Image_WebP_Converter_Lighten::AJAX_BUDGET ) );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $lighten->get_progress(),
                'message'  => sprintf(
                    /* translators: 1: images checked in this call, 2: images lightened in this call. */
                    __( 'Revisadas %1$d imágenes, %2$d aligeradas.', 'webp-studio' ),
                    (int) $result['processed'],
                    (int) $result['lightened']
                ),
            )
        );
    }

    /**
     * Restores the main files from their backups, for as long as the AJAX budget lasts.
     */
    public function ajax_lighten_restore() {
        $this->require_nonce();

        $lighten = $this->lighten();
        $result  = $lighten->restore_all( WP_Image_WebP_Converter_Lighten::AJAX_BUDGET );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $lighten->get_progress(),
                'message'  => $this->lighten_job_message(
                    $result,
                    sprintf(
                        /* translators: 1: images restored, 2: failed, 3: still to do. */
                        __( 'Restauradas %1$d imágenes, %2$d con error, %3$d por restaurar.', 'webp-studio' ),
                        (int) $result['restored'],
                        (int) $result['failed'],
                        (int) $result['remaining']
                    )
                ),
            )
        );
    }

    /**
     * Deletes the backups. Irreversible, so it needs the confirm flag like the history purge.
     */
    public function ajax_lighten_purge() {
        $this->require_nonce();

        if ( ! $this->request_flag( 'confirm' ) ) {
            wp_send_json_error( __( 'Borrar las copias necesita una confirmación explícita.', 'webp-studio' ), 400 );
        }

        $lighten = $this->lighten();
        $result  = $lighten->purge_backups( WP_Image_WebP_Converter_Lighten::AJAX_BUDGET );

        wp_send_json_success(
            array(
                'result'   => $result,
                'progress' => $lighten->get_progress(),
                'message'  => $this->lighten_job_message(
                    $result,
                    sprintf(
                        /* translators: 1: backups deleted, 2: failed, 3: still to do. */
                        __( 'Borradas %1$d copias, %2$d con error, %3$d por borrar.', 'webp-studio' ),
                        (int) $result['deleted'],
                        (int) $result['failed'],
                        (int) $result['remaining']
                    )
                ),
            )
        );
    }

    /**
     * Message for a restore or purge slice: the refusals first, the counters otherwise.
     *
     * @param array  $result  Result with a 'reason'.
     * @param string $default Message when the slice ran.
     * @return string
     */
    private function lighten_job_message( array $result, $default ) {
        if ( 'active' === $result['reason'] ) {
            return __( 'Hay un aligerado en curso. Detenlo antes de continuar.', 'webp-studio' );
        }

        if ( 'locked' === $result['reason'] ) {
            return __( 'Ya hay otra ejecución en curso. Inténtalo de nuevo en unos segundos.', 'webp-studio' );
        }

        if ( 'context' === $result['reason'] ) {
            return __( 'Solo se ejecuta desde esta pantalla o desde la línea de comandos.', 'webp-studio' );
        }

        return $default;
    }

    /**
     * Loads translations.
     *
     * Not needed for wordpress.org-hosted plugins since 4.6, still required for
     * self-hosted installs and custom language packs.
     */
    public function load_textdomain() {
        load_plugin_textdomain(
            'webp-studio',
            false,
            dirname( plugin_basename( __FILE__ ) ) . '/languages'
        );
    }

    /* ------------------------------------------------------------------ */
    /* Statistics                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Image statistics from a single query with consistent denominators.
     *
     * @return array
     */
    public function get_statistics() {
        global $wpdb;

        $row = $wpdb->get_row(
            "SELECT
                COUNT(*) AS total,
                SUM( CASE WHEN post_mime_type = 'image/webp' THEN 1 ELSE 0 END ) AS converted,
                SUM( CASE WHEN post_mime_type IN ('image/jpeg','image/png','image/gif') THEN 1 ELSE 0 END ) AS pending
             FROM {$wpdb->posts}
             WHERE post_type = 'attachment'
               AND post_mime_type LIKE 'image/%'",
            ARRAY_A
        );

        return array(
            'total'     => isset( $row['total'] ) ? (int) $row['total'] : 0,
            'converted' => isset( $row['converted'] ) ? (int) $row['converted'] : 0,
            'pending'   => isset( $row['pending'] ) ? (int) $row['pending'] : 0,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Settings page                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Sample image data for the quality preview.
     *
     * Generated on activation so it exists before anyone opens the screen, and
     * repaired on demand if the uploads folder was cleared meanwhile.
     *
     * @return array|null
     */
    public function get_sample_image() {
        $path = $this->sample_path();

        if ( ! file_exists( $path ) && ! $this->generate_sample() ) {
            return null;
        }

        $uploads = wp_upload_dir();

        return array(
            'id'     => 0,
            'path'   => $path,
            'url'    => trailingslashit( $uploads['baseurl'] ) . self::SAMPLE_NAME,
            'width'  => self::SAMPLE_WIDTH,
            'height' => self::SAMPLE_HEIGHT,
            'label'  => __( 'imagen de prueba del plugin', 'webp-studio' ),
        );
    }

    /**
     * Generates the sample image if missing.
     *
     * @return bool
     */
    public function generate_sample() {
        $path = $this->sample_path();

        if ( file_exists( $path ) ) {
            return true;
        }

        return $this->create_sample_image( $path );
    }

    /**
     * Absolute path of the sample image.
     *
     * @return string
     */
    private function sample_path() {
        $uploads = wp_upload_dir();

        return trailingslashit( $uploads['basedir'] ) . self::SAMPLE_NAME;
    }

    /**
     * Draws the reference image used by the quality preview.
     *
     * It mixes content that exposes lossy compression: smooth gradients reveal
     * banding, a fine grid reveals moire, saturated edges reveal ringing, and text
     * reveals legibility loss. It is PNG so the source is lossless and the preview
     * shows genuine WebP artefacts rather than compounding an already-compressed file.
     *
     * @param string $path Destination path.
     * @return bool
     */
    private function create_sample_image( $path ) {
        if ( ! function_exists( 'imagecreatetruecolor' ) ) {
            return false;
        }

        $w     = self::SAMPLE_WIDTH;
        $h     = self::SAMPLE_HEIGHT;
        $image = imagecreatetruecolor( $w, $h );

        if ( ! $image ) {
            return false;
        }

        for ( $y = 0; $y < $h; $y++ ) {
            $t     = $y / max( 1, $h - 1 );
            $color = imagecolorallocate(
                $image,
                (int) ( 40 + $t * 90 ),
                (int) ( 90 + $t * 110 ),
                (int) ( 200 - $t * 90 )
            );
            imageline( $image, 0, $y, $w, $y, $color );
        }

        $blocks = array(
            array( 40, 40, 220, 150, array( 220, 40, 60 ) ),
            array( 280, 40, 460, 150, array( 30, 160, 90 ) ),
            array( 520, 40, 700, 150, array( 250, 200, 30 ) ),
            array( 760, 40, 940, 150, array( 120, 60, 210 ) ),
        );
        foreach ( $blocks as $b ) {
            imagefilledrectangle( $image, $b[0], $b[1], $b[2], $b[3], imagecolorallocate( $image, $b[4][0], $b[4][1], $b[4][2] ) );
        }

        imagefilledellipse( $image, 500, 420, 300, 300, imagecolorallocate( $image, 255, 255, 255 ) );
        imagefilledellipse( $image, 500, 420, 170, 170, imagecolorallocate( $image, 25, 25, 30 ) );
        imagefilledellipse( $image, 500, 420, 70, 70, imagecolorallocate( $image, 240, 70, 120 ) );

        $grid = imagecolorallocate( $image, 255, 255, 255 );
        for ( $x = 0; $x < $w; $x += 6 ) {
            imagesetpixel( $image, $x, 600, $grid );
        }
        for ( $x = 0; $x < $w; $x += 3 ) {
            imagesetpixel( $image, $x, 604, $grid );
            imagesetpixel( $image, $x, 608, $grid );
        }
        for ( $y = 620; $y < 760; $y += 6 ) {
            imageline( $image, 20, $y, 980, $y, $grid );
        }

        $dark = imagecolorallocate( $image, 20, 20, 25 );
        for ( $i = 0; $i < 48; $i++ ) {
            $angle = ( $i * M_PI * 2 ) / 48;
            imageline( $image, 500, 420, (int) ( 500 + cos( $angle ) * 420 ), (int) ( 420 + sin( $angle ) * 420 ), $dark );
        }

        $white = imagecolorallocate( $image, 255, 255, 255 );
        imagestring( $image, 5, 30, 170, 'WEBP quality preview', $white );
        imagestring( $image, 3, 30, 200, 'JPEG / PNG / GIF -> WebP', $white );
        imagestring( $image, 4, 30, 790, 'The quick brown fox jumps over the lazy dog 0123456789', $white );

        $ok = imagepng( $image, $path );
        imagedestroy( $image );

        return (bool) $ok && file_exists( $path );
    }

    /**
     * Narrow URL fallback.
     *
     * @param string $url     Original URL.
     * @param int    $post_id Attachment ID.
     * @return string
     */
    public function filter_attachment_url( $url, $post_id ) {
        if ( ! $this->is_enabled() ) {
            return $url;
        }

        $mime = get_post_mime_type( $post_id );
        if ( ! $mime || 'image/webp' === $mime || ! in_array( $mime, self::SUPPORTED_MIMES, true ) ) {
            return $url;
        }

        $relative = get_post_meta( $post_id, '_wp_attached_file', true );
        if ( ! $relative ) {
            return $url;
        }

        $uploads = wp_upload_dir();
        $webp    = preg_replace( '/\.(jpe?g|png|gif)$/i', '.webp', $relative );

        // Only a rescue for a missing original, and only for a WebP nobody else owns.
        if ( file_exists( trailingslashit( $uploads['basedir'] ) . $relative ) || ! file_exists( trailingslashit( $uploads['basedir'] ) . $webp ) ) {
            return $url;
        }

        // Last, because it is the query: only reached for a missing original with a WebP.
        if ( $this->webp_owned_by_other( $webp, $post_id ) ) {
            return $url;
        }

        return trailingslashit( $uploads['baseurl'] ) . $webp;
    }
}

/**
 * Boots the plugin.
 *
 * Uses an anonymous closure rather than a named global function: a named one would
 * collide with any other plugin that declares the same symbol, and this plugin has
 * already been bitten by a duplicate-declaration fatal once.
 *
 * Instantiated while this file is being loaded, NOT from a plugins_loaded callback.
 *
 * This matters and was a real bug. WordPress loads active plugin files in
 * wp-settings.php and only then fires plugins_loaded. So the constructor ran *inside*
 * that action, and every hook it registered on plugins_loaded itself
 * (boot_admin, load_textdomain) was added after the hook had already begun executing.
 * WP_Hook only picks up callbacks added at a priority it has not passed yet, so
 * neither ever ran in a real request: the settings menu was never registered, and the
 * translations were never loaded.
 *
 * CLI tests hid this completely. wp-cli fires plugins_loaded during bootstrap and a
 * test that fires it a second time runs the constructor again, this time with both
 * callbacks already queued, so everything appears to work.
 *
 * Instantiating here means the constructor's own hooks are registered before
 * plugins_loaded fires, which is the only order a real HTTP request ever produces.
 */
new WP_Image_WebP_Converter();

/**
 * Runs on activation.
 *
 * Clears any schedule left behind by a previous run. Without this, a run that was
 * active at deactivation time keeps firing against a deactivated plugin.
 */
function wp_image_webp_converter_activate() {
    $scheduled = wp_next_scheduled( WP_Image_WebP_Converter::CRON_HOOK );
    while ( $scheduled ) {
        wp_unschedule_event( $scheduled, WP_Image_WebP_Converter::CRON_HOOK );
        $scheduled = wp_next_scheduled( WP_Image_WebP_Converter::CRON_HOOK );
    }

    if ( false === get_option( WP_Image_WebP_Converter::OPTION_NAME, false ) ) {
        add_option(
            WP_Image_WebP_Converter::OPTION_NAME,
            WP_Image_WebP_Converter::default_options()
        );
    }

    // The WebP lightener: no half-run job survives an activation, and the active flag
    // exists (autoloaded) so page views never query a missing option.
    wp_clear_scheduled_hook( 'wp_image_webp_converter_lighten_batch' );
    update_option( 'wp_image_webp_converter_lighten_active', 0, true );
    delete_option( 'wp_image_webp_converter_lighten_lock.lock' );

    // Generate the reference image used by the quality preview, so it exists before
    // anyone opens the settings page.
    $plugin = new WP_Image_WebP_Converter();
    $plugin->generate_sample();

    // Create the rewrite queue tables. dbDelta is idempotent, so running this on
    // every activation reconciles an existing install rather than failing on it.
    $plugin->boot_queue()->install_tables();
}
register_activation_hook( __FILE__, 'wp_image_webp_converter_activate' );

/**
 * Runs on deactivation.
 *
 * Stops background work and marks any in-flight run as paused. The counters are
 * kept so the run can be resumed, and the lock is cleared because its holder is gone.
 */
function wp_image_webp_converter_deactivate() {
    $scheduled = wp_next_scheduled( WP_Image_WebP_Converter::CRON_HOOK );
    while ( $scheduled ) {
        wp_unschedule_event( $scheduled, WP_Image_WebP_Converter::CRON_HOOK );
        $scheduled = wp_next_scheduled( WP_Image_WebP_Converter::CRON_HOOK );
    }

    update_option( WP_Image_WebP_Converter::OPTION_ACTIVE, 0 );
    delete_option( WP_Image_WebP_Converter::LOCK_NAME . '.lock' );

    // Same treatment for the rewrite queue: queued work and history are kept so
    // the run resumes on reactivation, but nothing fires while deactivated.
    $queue_scheduled = wp_next_scheduled( WP_Image_WebP_Converter_Queue::CRON_HOOK );
    while ( $queue_scheduled ) {
        wp_unschedule_event( $queue_scheduled, WP_Image_WebP_Converter_Queue::CRON_HOOK );
        $queue_scheduled = wp_next_scheduled( WP_Image_WebP_Converter_Queue::CRON_HOOK );
    }

    update_option( WP_Image_WebP_Converter_Queue::OPTION_WORKING, 0 );
    delete_option( WP_Image_WebP_Converter_Queue::LOCK_NAME . '.lock' );

    // And for the WebP lightener. Its state is kept; the backups are never touched.
    wp_clear_scheduled_hook( 'wp_image_webp_converter_lighten_batch' );
    update_option( 'wp_image_webp_converter_lighten_active', 0, true );
    delete_option( 'wp_image_webp_converter_lighten_lock.lock' );
}
register_deactivation_hook( __FILE__, 'wp_image_webp_converter_deactivate' );
