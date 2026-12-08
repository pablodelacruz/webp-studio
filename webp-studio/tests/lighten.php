<?php
/**
 * Suite for 2.2.0: quality ceiling, max_size, "WebP not smaller" rule, lightening of
 * existing WebP files (backup, replace, restore, purge), the cron purge gate and the
 * activity-log toggle. Run with:
 *   wp eval-file wp-content/plugins/webp-studio/tests/lighten.php
 *
 * Works with the GD and the Imagick editor (it does not force either). Exits 1 when
 * anything fails. Everything it creates is removed again; settings and queue state are
 * put back, and the WebP files that were already in the library are checked byte for byte.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

wp_set_current_user( 1 );

if ( ! defined( 'DOING_CRON' ) ) {
    define( 'DOING_CRON', true );
}

global $wpdb;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

$GLOBALS['wl'] = array( 'pass' => 0, 'fail' => 0, 'atts' => array(), 'dirs' => array() );

function wl_check( $label, $ok, $observed = '' ) {
    $GLOBALS['wl'][ $ok ? 'pass' : 'fail' ]++;
    printf( "  %s  %-70s %s\n", $ok ? 'PASS' : 'FAIL', $label, $observed );
}

function wl_abs( $relative ) {
    $uploads = wp_upload_dir();

    return trailingslashit( $uploads['basedir'] ) . $relative;
}

/** A photo-like image: a gradient with noise, so lossless is heavy and lossy is light. */
function wl_photo( $w, $h, $alpha = false ) {
    $im = imagecreatetruecolor( $w, $h );
    if ( $alpha ) {
        imagealphablending( $im, false );
        imagesavealpha( $im, true );
    }
    mt_srand( 42 );
    for ( $y = 0; $y < $h; $y++ ) {
        for ( $x = 0; $x < $w; $x++ ) {
            $r = max( 0, min( 255, (int) ( 40 + $x * 150 / $w ) + mt_rand( -10, 10 ) ) );
            $g = max( 0, min( 255, (int) ( 60 + $y * 120 / $h ) + mt_rand( -10, 10 ) ) );
            $b = max( 0, min( 255, 120 + mt_rand( -10, 10 ) ) );
            $a = ( $alpha && $x < 20 && $y < 20 ) ? 127 : 0;
            imagesetpixel( $im, $x, $y, ( $a << 24 ) | ( $r << 16 ) | ( $g << 8 ) | $b );
        }
    }

    return $im;
}

function wl_u24( $n ) {
    return substr( pack( 'V', $n ), 0, 3 );
}

/** Writes a fixture file once and returns its path; later calls reuse it. */
function wl_fixture( $key ) {
    static $made = array();

    if ( isset( $made[ $key ] ) ) {
        return $made[ $key ];
    }

    $path = trailingslashit( get_temp_dir() ) . 'wl-fixture-' . $key . '.webp';

    switch ( $key ) {
        case 'lossless-main':
            $im = wl_photo( 800, 600 );
            imagewebp( $im, $path, IMG_WEBP_LOSSLESS );
            break;
        case 'lossless-thumb':
            $im = wl_photo( 400, 300 );
            imagewebp( $im, $path, IMG_WEBP_LOSSLESS );
            break;
        case 'lossless-small':
            $im = wl_photo( 400, 300 );
            $im = imagescale( $im, 40, 30 );
            imagewebp( $im, $path, IMG_WEBP_LOSSLESS );
            break;
        case 'lossless-alpha':
            $im = wl_photo( 800, 600, true );
            imagewebp( $im, $path, IMG_WEBP_LOSSLESS );
            break;
        case 'lossy-big':
            $im = wl_photo( 1600, 1200 );
            imagewebp( $im, $path, 95 );
            break;
        case 'lossy-main':
            $im = wl_photo( 800, 600 );
            imagewebp( $im, $path, 95 );
            break;
        case 'vp8x':
            // The VP8L chunk of a lossless file wrapped in a VP8X container, which is what
            // a lossless image with metadata looks like. It is NOT animated.
            $src = wl_fixture( 'lossless-main' );
            $d   = (string) file_get_contents( $src );
            $x   = 'VP8X' . pack( 'V', 10 ) . chr( 0x00 ) . "\0\0\0" . wl_u24( 799 ) . wl_u24( 599 );
            $pl  = 'WEBP' . $x . substr( $d, 12 );
            file_put_contents( $path, 'RIFF' . pack( 'V', strlen( $pl ) ) . $pl );
            return $made[ $key ] = $path;
        case 'animated':
            $x   = 'VP8X' . pack( 'V', 10 ) . chr( 0x02 ) . "\0\0\0" . wl_u24( 99 ) . wl_u24( 99 );
            $x  .= 'ANIM' . pack( 'V', 6 ) . str_repeat( "\0", 6 );
            $x  .= 'ANMF' . pack( 'V', 60000 ) . str_repeat( 'x', 60000 );
            $pl  = 'WEBP' . $x;
            file_put_contents( $path, 'RIFF' . pack( 'V', strlen( $pl ) ) . $pl );
            return $made[ $key ] = $path;
        case 'odd-padding':
            // An unknown chunk of odd length (3 + 1 pad byte) in front of the VP8L chunk.
            $d  = (string) file_get_contents( wl_fixture( 'lossless-small' ) );
            $pl = 'WEBP' . 'JUNK' . pack( 'V', 3 ) . "abc\0" . substr( $d, 12 );
            file_put_contents( $path, 'RIFF' . pack( 'V', strlen( $pl ) ) . $pl );
            return $made[ $key ] = $path;
        case 'garbage':
            file_put_contents( $path, str_repeat( 'not a webp ', 8000 ) );
            return $made[ $key ] = $path;
    }

    if ( isset( $im ) ) {
        imagedestroy( $im );
    }

    return $made[ $key ] = $path;
}

/**
 * Creates a WebP attachment with real files and hand-built metadata.
 *
 * @param string $relative Uploads-relative main file.
 * @param string $fixture  Fixture key for the main file.
 * @param array  $thumbs   name => fixture key, files next to the main one.
 * @param int    $width    Width stored in metadata.
 * @param int    $height   Height stored in metadata.
 * @return int
 */
function wl_attach( $relative, $fixture, array $thumbs = array(), $width = 800, $height = 600, $metadata = true ) {
    $path = wl_abs( $relative );
    wp_mkdir_p( dirname( $path ) );
    $GLOBALS['wl']['dirs'][ dirname( $relative ) ] = true;
    copy( wl_fixture( $fixture ), $path );

    $id = wp_insert_attachment(
        array(
            'post_mime_type' => 'image/webp',
            'post_title'     => 'wps lighten ' . $relative,
            'post_status'    => 'inherit',
        ),
        $path
    );

    $GLOBALS['wl']['atts'][] = (int) $id;

    if ( $metadata ) {
        $meta = array(
            'width'    => $width,
            'height'   => $height,
            'file'     => $relative,
            'filesize' => filesize( $path ),
            'sizes'    => array(),
        );
        foreach ( $thumbs as $name => $key ) {
            copy( wl_fixture( $key ), dirname( $path ) . '/' . $name );
            $info = getimagesize( dirname( $path ) . '/' . $name );
            $meta['sizes'][ 's' . count( $meta['sizes'] ) ] = array(
                'file'      => $name,
                'width'     => $info[0],
                'height'    => $info[1],
                'mime-type' => 'image/webp',
                'filesize'  => filesize( dirname( $path ) . '/' . $name ),
            );
        }
        update_post_meta( $id, '_wp_attachment_metadata', $meta );
    }

    return (int) $id;
}

function wl_options( array $options ) {
    update_option( WP_Image_WebP_Converter::OPTION_NAME, array_merge( WP_Image_WebP_Converter::default_options(), $options ) );
}

function wl_md5( $relative ) {
    return is_file( wl_abs( $relative ) ) ? md5_file( wl_abs( $relative ) ) : '';
}

function wl_dims( $relative ) {
    $i = @getimagesize( wl_abs( $relative ) );

    return $i ? $i[0] . 'x' . $i[1] : '';
}

$plugin  = new WP_Image_WebP_Converter();
// This instance must not queue the fixtures this suite inserts as if they were uploads;
// the upload checks queue their ids by hand.
remove_action( 'add_attachment', array( $plugin, 'queue_attachment' ), 10 );
remove_action( 'shutdown', array( $plugin, 'process_queued_uploads' ), 5 );
$lighten = $plugin->lighten();
$queue   = $plugin->queue();

if ( ! function_exists( 'imagewebp' ) || ! defined( 'IMG_WEBP_LOSSLESS' ) ) {
    echo "FAIL  this suite builds its fixtures with GD lossless WebP (PHP 8.1+)\n";
    exit( 1 );
}

if ( $lighten->backup_count() > 0 ) {
    echo "FAIL  backups already exist on this site; refusing to run against real data\n";
    exit( 1 );
}

// What must survive the whole run untouched.
$saved_options = get_option( WP_Image_WebP_Converter::OPTION_NAME, null );
$saved_queue   = array();
foreach ( array( 'OPTION_SCAN', 'OPTION_WORKING', 'OPTION_CURSOR', 'OPTION_PURGE_CURSOR' ) as $const ) {
    $saved_queue[ $const ] = get_option( constant( 'WP_Image_WebP_Converter_Queue::' . $const ), null );
}
$existing = array();
foreach ( (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type='image/webp'" ) as $old_id ) {
    $file                   = get_post_meta( $old_id, '_wp_attached_file', true );
    $existing[ (int) $old_id ] = array( $file, wl_md5( $file ) );
}

try {

    /* ---------------------------------------------------------------- */
    echo "\n== Quality ceiling and options ==\n";

    $plugin->boot_admin(); // not needed for the checks, just proves booting twice is harmless
    wl_check( 'MAX_QUALITY is 95', 95 === WP_Image_WebP_Converter::MAX_QUALITY );
    wl_check( 'clamp_quality(100) = 95', 95 === WP_Image_WebP_Converter::clamp_quality( 100 ) );
    wl_check( 'clamp_quality(-20) = 0', 0 === WP_Image_WebP_Converter::clamp_quality( -20 ) );
    wl_check( 'clamp_quality("77") = 77', 77 === WP_Image_WebP_Converter::clamp_quality( '77' ) );
    wl_check( 'sanitize clamps 100 to 95', 95 === $plugin->sanitize_options( array( 'quality' => 100 ) )['quality'] );

    $defaults = WP_Image_WebP_Converter::default_options();
    wl_check( 'new installs: quality 88 and max_size 1600', 88 === $defaults['quality'] && 1600 === $defaults['max_size'] );

    // A stored record from before this version has no max_size: it must read as 0.
    update_option( WP_Image_WebP_Converter::OPTION_NAME, array( 'enabled' => 1, 'quality' => 100, 'delete_original' => 0, 'activity_log' => 1 ) );
    $opts = $plugin->get_options();
    wl_check( 'existing install without max_size reads 0', 0 === $opts['max_size'], var_export( $opts['max_size'], true ) );
    wl_check( 'a stored quality of 100 reads as 95', 95 === $opts['quality'], $opts['quality'] );

    foreach ( array( array( 0, 0 ), array( -5, 0 ), array( 100, 320 ), array( 1600, 1600 ), array( 99999, 10000 ) ) as $case ) {
        $got = $plugin->sanitize_options( array( 'max_size' => $case[0] ) )['max_size'];
        wl_check( 'max_size ' . $case[0] . ' becomes ' . $case[1], $case[1] === $got, $got );
    }
    wl_check( 'absent max_size keeps the previous one', 1600 === $plugin->sanitize_options( array( 'max_size' => 1600 ) )['max_size'] && 0 === $plugin->sanitize_options( array() )['max_size'] );

    /* ---------------------------------------------------------------- */
    echo "\n== Activity log toggle goes through the registered sanitize path ==\n";

    register_setting( 'wl_test_group', WP_Image_WebP_Converter::OPTION_NAME, array( $plugin, 'sanitize_options' ) );
    wl_check( 'the sanitize callback is registered', false !== has_filter( 'sanitize_option_' . WP_Image_WebP_Converter::OPTION_NAME ) );

    foreach ( array( 0, 1, 0 ) as $want ) {
        // Exactly what ajax_toggle_activity_log() does.
        $o                 = $plugin->get_options();
        $o['activity_log'] = $want;
        update_option( WP_Image_WebP_Converter::OPTION_NAME, $o );
        $stored = get_option( WP_Image_WebP_Converter::OPTION_NAME );
        wl_check( "toggle to $want is stored", $want === (int) $stored['activity_log'], $stored['activity_log'] );
        wl_check( "toggle to $want is what get_options() returns", $want === (int) $plugin->get_options()['activity_log'] );
    }

    $once = $plugin->sanitize_options( array( 'quality' => 70, 'max_size' => 900, 'activity_log' => 1 ) );
    wl_check( 'sanitize is idempotent', $once === $plugin->sanitize_options( $once ) );

    // Saving the form (no activity_log field) must not flip it.
    $plugin->sanitize_options( array( 'quality' => 70 ) );
    wl_check( 'a save without the field keeps activity_log', 0 === (int) $plugin->sanitize_options( array( 'quality' => 70 ) )['activity_log'] );
    unregister_setting( 'wl_test_group', WP_Image_WebP_Converter::OPTION_NAME );

    // With the toggle off, warnings and errors are still recorded; info and success are not.
    $old_history = get_option( WP_Image_WebP_Converter::OPTION_HISTORY, null );
    wl_options( array( 'activity_log' => 0 ) );
    $plugin->get_options();
    delete_option( WP_Image_WebP_Converter::OPTION_HISTORY );
    foreach ( array( 'info', 'success', 'warning', 'error' ) as $lvl ) {
        $plugin->history( $lvl, 'wl-level-' . $lvl );
    }
    $levels = wp_list_pluck( $plugin->get_history_entries( 10 ), 'level' );
    sort( $levels );
    $debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
    wl_check( 'toggle off: only warning and error are recorded', $debug || array( 'error', 'warning' ) === $levels, implode( ',', $levels ) );
    wl_options( array( 'activity_log' => 1 ) );
    delete_option( WP_Image_WebP_Converter::OPTION_HISTORY );
    $plugin->history( 'success', 'wl-level-on' );
    wl_check( 'toggle on: success is recorded', 1 === count( $plugin->get_history_entries( 10 ) ) );
    if ( null === $old_history ) {
        delete_option( WP_Image_WebP_Converter::OPTION_HISTORY );
    } else {
        update_option( WP_Image_WebP_Converter::OPTION_HISTORY, $old_history, false );
    }

    /* ---------------------------------------------------------------- */
    echo "\n== webp_kind ==\n";

    wl_check( 'lossless', 'lossless' === $lighten->webp_kind( wl_fixture( 'lossless-main' ) ) );
    wl_check( 'lossy', 'lossy' === $lighten->webp_kind( wl_fixture( 'lossy-main' ) ) );
    wl_check( 'lossless inside VP8X is lossless, not animated', 'lossless' === $lighten->webp_kind( wl_fixture( 'vp8x' ) ) );
    wl_check( 'animated', 'animated' === $lighten->webp_kind( wl_fixture( 'animated' ) ) );
    wl_check( 'an odd-sized chunk is padded to even', 'lossless' === $lighten->webp_kind( wl_fixture( 'odd-padding' ) ) );
    wl_check( 'garbage is unreadable', '' === $lighten->webp_kind( wl_fixture( 'garbage' ) ) );
    wl_check( 'a missing file is unreadable', '' === $lighten->webp_kind( wl_abs( 'nope/none.webp' ) ) );
    $cut = trailingslashit( get_temp_dir() ) . 'wl-cut.webp';
    file_put_contents( $cut, substr( (string) file_get_contents( wl_fixture( 'lossless-main' ) ), 0, 20 ) );
    wl_check( 'a truncated file does not hang or crash', in_array( $lighten->webp_kind( $cut ), array( '', 'lossless' ), true ) );
    @unlink( $cut );

    /* ---------------------------------------------------------------- */
    echo "\n== encode_webp: quality 100, max_size, never upscale ==\n";

    $png = trailingslashit( get_temp_dir() ) . 'wl-src.png';
    $im  = wl_photo( 900, 700 );
    imagepng( $im, $png );
    imagedestroy( $im );
    $out = trailingslashit( get_temp_dir() ) . 'wl-out.webp';

    @unlink( $out );
    $ok = $plugin->encode_webp( $png, $out, 'image/png', 100 );
    wl_check( 'quality 100 encodes', $ok );
    wl_check( 'and never gives a lossless file', 'lossy' === $lighten->webp_kind( $out ), $lighten->webp_kind( $out ) );

    @unlink( $out );
    $plugin->encode_webp( $png, $out, 'image/png', 80, 500 );
    $d = @getimagesize( $out );
    wl_check( 'max_size 500 resizes the longest side', $d && 500 === max( $d[0], $d[1] ), $d ? $d[0] . 'x' . $d[1] : '' );
    wl_check( 'keeping the proportions', $d && abs( $d[0] / $d[1] - 900 / 700 ) < 0.02 );

    @unlink( $out );
    $plugin->encode_webp( $png, $out, 'image/png', 80, 2000 );
    $d = @getimagesize( $out );
    wl_check( 'a max_size above the image never upscales', $d && 900 === $d[0] && 700 === $d[1], $d ? $d[0] . 'x' . $d[1] : '' );
    wl_check( 'the quality filter is gone afterwards', false === has_filter( 'wp_editor_set_quality' ) || ! has_filter( 'wp_editor_set_quality', 999 ) );
    @unlink( $out );
    @unlink( $png );

    /* ---------------------------------------------------------------- */
    echo "\n== A WebP that is not smaller is not used ==\n";

    // A 2 px checkerboard is a few hundred bytes as PNG and tens of KB as lossy WebP.
    $jpg = wl_abs( 'wl-larger/low.png' );
    wp_mkdir_p( dirname( $jpg ) );
    $GLOBALS['wl']['dirs']['wl-larger'] = true;
    $im    = imagecreatetruecolor( 256, 256 );
    $white = imagecolorallocate( $im, 255, 255, 255 );
    $black = imagecolorallocate( $im, 0, 0, 0 );
    imagefilledrectangle( $im, 0, 0, 255, 255, $white );
    for ( $y = 0; $y < 256; $y += 2 ) {
        for ( $x = 0; $x < 256; $x += 2 ) {
            if ( ( ( $x + $y ) / 2 ) % 2 ) {
                imagefilledrectangle( $im, $x, $y, $x + 1, $y + 1, $black );
            }
        }
    }
    imagepng( $im, $jpg, 9 );
    imagedestroy( $im );
    $jid = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'wl low', 'post_status' => 'inherit' ), $jpg );
    $GLOBALS['wl']['atts'][] = (int) $jid;
    wp_update_attachment_metadata( $jid, wp_generate_attachment_metadata( $jid, $jpg ) );

    delete_option( WP_Image_WebP_Converter::OPTION_SKIPS );
    $before = md5_file( $jpg );
    $m      = new ReflectionMethod( $plugin, 'convert_attachment_locked' );
    $m->setAccessible( true );
    $res    = $m->invoke( $plugin, $jid, array( 'quality' => 95, 'delete_original' => 0 ), null );
    $skips  = get_option( WP_Image_WebP_Converter::OPTION_SKIPS, array() );
    wl_check( 'conversion returns false', false === $res );
    wl_check( 'the reason is webp_larger', isset( $skips['webp_larger'] ), implode( ',', array_keys( (array) $skips ) ) );
    wl_check( 'the attachment is still a PNG', 'image/png' === get_post_mime_type( $jid ) );
    wl_check( 'the original is byte-identical', $before === md5_file( $jpg ) );
    wl_check( 'no WebP was left behind', ! file_exists( wl_abs( 'wl-larger/low.webp' ) ) && 0 === count( glob( wl_abs( 'wl-larger/low*.webp' ) ) ) );
    delete_option( WP_Image_WebP_Converter::OPTION_SKIPS );

    /* ---------------------------------------------------------------- */
    echo "\n== Lightening: main file, thumbnails, backup, metadata ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 600, 'enabled' => 1, 'delete_original' => 0 ) );

    $thumbs = array( 'a-400x300.webp' => 'lossless-thumb' );
    $a      = wl_attach( 'wl-a/a.webp', 'lossless-main', $thumbs );
    $orig   = wl_md5( 'wl-a/a.webp' );
    $t_orig = wl_md5( 'wl-a/a-400x300.webp' );
    $meta0  = wp_get_attachment_metadata( $a );

    $r = $lighten->lighten_attachment( $a );
    wl_check( 'the attachment was lightened', $r['changed'] && $r['saved'] > 0, $r['reason'] . ' saved=' . $r['saved'] );
    wl_check( 'the main file is lossy now', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-a/a.webp' ) ) );
    wl_check( 'max_size shrank it to 600 on the longest side', '600x450' === wl_dims( 'wl-a/a.webp' ), wl_dims( 'wl-a/a.webp' ) );
    wl_check( 'the thumbnail kept its name and dimensions', '400x300' === wl_dims( 'wl-a/a-400x300.webp' ), wl_dims( 'wl-a/a-400x300.webp' ) );
    wl_check( 'the thumbnail is lossy and lighter', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-a/a-400x300.webp' ) ) && filesize( wl_abs( 'wl-a/a-400x300.webp' ) ) < 0.9 * filesize( wl_fixture( 'lossless-thumb' ) ) );
    wl_check( 'the backup is the exact prior bytes', $orig === wl_md5( 'webp-studio-backup/wl-a/a.webp' ) );
    wl_check( 'no backup of the thumbnail', ! file_exists( wl_abs( 'webp-studio-backup/wl-a/a-400x300.webp' ) ) );
    wl_check( 'the backup is tracked in meta', 'webp-studio-backup/wl-a/a.webp' === get_post_meta( $a, '_wps_lighten_backup', true ) );
    $meta1 = wp_get_attachment_metadata( $a );
    wl_check( 'metadata width/height follow the disk', 600 === $meta1['width'] && 450 === $meta1['height'], $meta1['width'] . 'x' . $meta1['height'] );
    wl_check( 'metadata filesize follows the disk', filesize( wl_abs( 'wl-a/a.webp' ) ) === $meta1['filesize'] );
    wl_check( 'size filesize follows the disk', filesize( wl_abs( 'wl-a/a-400x300.webp' ) ) === $meta1['sizes']['s0']['filesize'] );
    wl_check( 'size dimensions are unchanged', 400 === $meta1['sizes']['s0']['width'] && 300 === $meta1['sizes']['s0']['height'] );
    wl_check( 'no temporary files were left', 0 === count( array_merge( (array) glob( wl_abs( 'wl-a/.wps-tmp-*' ) ), (array) glob( wl_abs( 'webp-studio-backup/wl-a/*.tmp-*' ) ) ) ) );

    $r2 = $lighten->lighten_attachment( $a );
    wl_check( 'a second run changes nothing', ! $r2['changed'], $r2['reason'] );

    // Restore: identical bytes, original metadata.
    $rr = $lighten->restore_attachment( $a );
    wl_check( 'restore reports success', $rr['restored'], $rr['reason'] );
    wl_check( 'the main file is byte-identical again', $orig === wl_md5( 'wl-a/a.webp' ) );
    $meta2 = wp_get_attachment_metadata( $a );
    wl_check( 'metadata width/height/filesize are the original ones', 800 === $meta2['width'] && 600 === $meta2['height'] && $meta2['filesize'] === $meta0['filesize'] );
    wl_check( 'the backup and its record are gone', ! file_exists( wl_abs( 'webp-studio-backup/wl-a/a.webp' ) ) && '' === get_post_meta( $a, '_wps_lighten_backup', true ) );
    wl_check( 'and the empty backup folders were pruned', ! is_dir( wl_abs( 'webp-studio-backup' ) ) || 0 === count( array_diff( (array) scandir( wl_abs( 'webp-studio-backup' ) ), array( '.', '..' ) ) ) );

    // No upscale: max_size above the image.
    wl_options( array( 'quality' => 85, 'max_size' => 2000 ) );
    $a2 = wl_attach( 'wl-a/b.webp', 'lossless-main' );
    $lighten->lighten_attachment( $a2 );
    wl_check( 'max_size above the image keeps 800x600', '800x600' === wl_dims( 'wl-a/b.webp' ), wl_dims( 'wl-a/b.webp' ) );
    wl_check( 'and the file is lossy', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-a/b.webp' ) ) );

    // VP8X lossless, alpha, oversize lossy.
    wl_options( array( 'quality' => 85, 'max_size' => 0 ) );
    $vx = wl_attach( 'wl-a/vx.webp', 'vp8x' );
    $lighten->lighten_attachment( $vx );
    wl_check( 'a VP8X lossless file is lightened', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-a/vx.webp' ) ) );

    $al = wl_attach( 'wl-a/alpha.webp', 'lossless-alpha' );
    $lighten->lighten_attachment( $al );
    $im    = imagecreatefromwebp( wl_abs( 'wl-a/alpha.webp' ) );
    $pix   = imagecolorat( $im, 3, 3 );
    $px_ok = imagecolorat( $im, 400, 300 );
    imagedestroy( $im );
    wl_check( 'an image with alpha is lightened', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-a/alpha.webp' ) ) );
    wl_check( 'and keeps its transparent corner', ( ( $pix >> 24 ) & 0x7F ) > 100, 'alpha=' . ( ( $pix >> 24 ) & 0x7F ) );
    wl_check( 'while the rest stays opaque', 0 === ( ( $px_ok >> 24 ) & 0x7F ) );

    wl_options( array( 'quality' => 85, 'max_size' => 1000 ) );
    $ov = wl_attach( 'wl-a/over.webp', 'lossy-big', array(), 1600, 1200 );
    $lighten->lighten_attachment( $ov );
    wl_check( 'a lossy file above max_size is shrunk', '1000x750' === wl_dims( 'wl-a/over.webp' ), wl_dims( 'wl-a/over.webp' ) );

    /* ---------------------------------------------------------------- */
    echo "\n== Files that must not be touched ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 600 ) );
    foreach ( array(
        'small'    => array( 'lossless-small', 'a file under 50 KB' ),
        'animated' => array( 'animated', 'an animated file' ),
        'garbage'  => array( 'garbage', 'an unreadable file' ),
        'lossy'    => array( 'lossy-main', 'a lossy file within max_size (800 > 600 is oversize)' ),
    ) as $name => $case ) {
        if ( 'lossy' === $name ) {
            wl_options( array( 'quality' => 85, 'max_size' => 0 ) );
        }
        $id = wl_attach( "wl-keep/$name.webp", $case[0] );
        $m0 = wl_md5( "wl-keep/$name.webp" );
        $r  = $lighten->lighten_attachment( $id );
        wl_check( $case[1] . ' is untouched, byte for byte', ! $r['changed'] && $m0 === wl_md5( "wl-keep/$name.webp" ), $r['reason'] );
        wl_check( $case[1] . ' gets no backup', ! file_exists( wl_abs( "webp-studio-backup/wl-keep/$name.webp" ) ) && '' === get_post_meta( $id, '_wps_lighten_backup', true ) );
    }

    $nometa = wl_attach( 'wl-keep/nometa.webp', 'lossless-main', array(), 800, 600, false );
    wl_options( array( 'quality' => 85, 'max_size' => 0 ) );
    $lighten->lighten_attachment( $nometa );
    wl_check( 'an attachment with no metadata is lightened without inventing any', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-keep/nometa.webp' ) ) && ! is_array( wp_get_attachment_metadata( $nometa ) ) );

    $jpeg = wl_attach( 'wl-keep/j.webp', 'lossless-main' );
    wp_update_post( array( 'ID' => $jpeg, 'post_mime_type' => 'image/jpeg' ) );
    $m0 = wl_md5( 'wl-keep/j.webp' );
    $r  = $lighten->lighten_attachment( $jpeg );
    wl_check( 'an attachment that is not image/webp is refused', ! $r['changed'] && 'not_webp' === $r['reason'] && $m0 === wl_md5( 'wl-keep/j.webp' ), $r['reason'] );

    $evil = wl_attach( 'wl-keep/e.webp', 'lossless-main' );
    update_post_meta( $evil, '_wp_attached_file', 'wl-keep/../wl-keep/e.webp' );
    $r = $lighten->lighten_attachment( $evil );
    wl_check( 'a path with ".." is refused', ! $r['changed'] && 'path_invalid' === $r['reason'], $r['reason'] );
    update_post_meta( $evil, '_wp_attached_file', 'wl-keep/e.jpg' );
    $r = $lighten->lighten_attachment( $evil );
    wl_check( 'a path that is not .webp is refused', 'path_invalid' === $r['reason'], $r['reason'] );

    /* ---------------------------------------------------------------- */
    echo "\n== Failure paths leave files and metadata as they were ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 0 ) );

    // Backup cannot be made: a file sits where the backup folder must go.
    wp_mkdir_p( wl_abs( 'webp-studio-backup' ) );
    file_put_contents( wl_abs( 'webp-studio-backup/wl-bf' ), 'a file, not a folder' );
    $bf = wl_attach( 'wl-bf/x.webp', 'lossless-main' );
    $m0 = wl_md5( 'wl-bf/x.webp' );
    $mt = wp_get_attachment_metadata( $bf );
    $r  = $lighten->lighten_attachment( $bf );
    wl_check( 'no backup, no replacement', ! $r['changed'] && 'backup_failed' === $r['reason'] && $m0 === wl_md5( 'wl-bf/x.webp' ), $r['reason'] );
    wl_check( 'metadata is as it was', $mt === wp_get_attachment_metadata( $bf ) );
    wl_check( 'no record of a backup that does not exist', '' === get_post_meta( $bf, '_wps_lighten_backup', true ) );
    wl_check( 'no temporary files', 0 === count( (array) glob( wl_abs( 'wl-bf/.wps-tmp-*' ) ) ) );
    unlink( wl_abs( 'webp-studio-backup/wl-bf' ) );

    // A corrupted backup already in place is not overwritten and blocks the replacement.
    wp_mkdir_p( wl_abs( 'webp-studio-backup/wl-cb' ) );
    file_put_contents( wl_abs( 'webp-studio-backup/wl-cb/x.webp' ), 'corrupt' );
    $cb = wl_attach( 'wl-cb/x.webp', 'lossless-main' );
    $m0 = wl_md5( 'wl-cb/x.webp' );
    $r  = $lighten->lighten_attachment( $cb );
    wl_check( 'a corrupted existing backup blocks the replacement', ! $r['changed'] && 'backup_conflict' === $r['reason'] && $m0 === wl_md5( 'wl-cb/x.webp' ), $r['reason'] );
    wl_check( 'and is left exactly as found', 'corrupt' === file_get_contents( wl_abs( 'webp-studio-backup/wl-cb/x.webp' ) ) );
    wl_check( 'and is not recorded', '' === get_post_meta( $cb, '_wps_lighten_backup', true ) );

    // A valid first backup is kept (never overwritten).
    unlink( wl_abs( 'webp-studio-backup/wl-cb/x.webp' ) );
    copy( wl_fixture( 'lossless-main' ), wl_abs( 'webp-studio-backup/wl-cb/x.webp' ) );
    $first = wl_md5( 'webp-studio-backup/wl-cb/x.webp' );
    $r     = $lighten->lighten_attachment( $cb );
    wl_check( 'an existing valid backup is kept, the first one wins', $r['changed'] && $first === wl_md5( 'webp-studio-backup/wl-cb/x.webp' ), $r['reason'] );

    // A lossless file that is not the backup is a new image at the same path: it is not replaced.
    $nid = wl_attach( 'wl-cb/n.webp', 'lossless-alpha' );
    wp_mkdir_p( wl_abs( 'webp-studio-backup/wl-cb' ) );
    copy( wl_fixture( 'lossless-main' ), wl_abs( 'webp-studio-backup/wl-cb/n.webp' ) );
    $m0  = wl_md5( 'wl-cb/n.webp' );
    $r   = $lighten->lighten_attachment( $nid );
    wl_check( 'a new lossless image over an old backup is not replaced', ! $r['changed'] && 'backup_conflict' === $r['reason'] && $m0 === wl_md5( 'wl-cb/n.webp' ), $r['reason'] );

    // A record pointing at some other backup name is not understood.
    $odd = wl_attach( 'wl-cb/y.webp', 'lossless-main' );
    update_post_meta( $odd, '_wps_lighten_backup', 'webp-studio-backup/other.webp' );
    $m0 = wl_md5( 'wl-cb/y.webp' );
    $r  = $lighten->lighten_attachment( $odd );
    wl_check( 'a backup record under another name blocks it', ! $r['changed'] && 'backup_conflict' === $r['reason'] && $m0 === wl_md5( 'wl-cb/y.webp' ), $r['reason'] );
    delete_post_meta( $odd, '_wps_lighten_backup' );

    // Restore with a corrupted backup keeps everything.
    $cr = wl_attach( 'wl-cb/z.webp', 'lossless-main' );
    $lighten->lighten_attachment( $cr );
    file_put_contents( wl_abs( 'webp-studio-backup/wl-cb/z.webp' ), 'corrupt' );
    $light = wl_md5( 'wl-cb/z.webp' );
    $rr    = $lighten->restore_attachment( $cr );
    wl_check( 'restore from a corrupted backup fails', ! $rr['restored'] && 'backup_invalid' === $rr['reason'], $rr['reason'] );
    wl_check( 'and keeps live file, backup and record', $light === wl_md5( 'wl-cb/z.webp' ) && 'corrupt' === file_get_contents( wl_abs( 'webp-studio-backup/wl-cb/z.webp' ) ) && '' !== get_post_meta( $cr, '_wps_lighten_backup', true ) );
    unlink( wl_abs( 'webp-studio-backup/wl-cb/z.webp' ) );
    $rr = $lighten->restore_attachment( $cr );
    wl_check( 'a record whose backup is gone is dropped, the live file kept', 'backup_missing' === $rr['reason'] && $light === wl_md5( 'wl-cb/z.webp' ) && '' === get_post_meta( $cr, '_wps_lighten_backup', true ) );

    // A backup record that is not under the backup folder is never followed.
    $tr = wl_attach( 'wl-cb/t.webp', 'lossless-main' );
    update_post_meta( $tr, '_wps_lighten_backup', 'wl-cb/../wl-a/b.webp' );
    $rr = $lighten->restore_attachment( $tr );
    wl_check( 'restore refuses a traversal record', ! $rr['restored'] && 'invalid' === $rr['reason'], $rr['reason'] );

    /* ---------------------------------------------------------------- */
    echo "\n== Two attachments sharing one file ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 600 ) );
    $s1   = wl_attach( 'wl-sh/s.webp', 'lossless-main' );
    $s2   = wl_attach( 'wl-sh/s.webp', 'lossless-main' );
    $orig = wl_md5( 'wl-sh/s.webp' );
    $mt2  = wp_get_attachment_metadata( $s2 );

    $lighten->lighten_attachment( $s1 );
    $r = $lighten->lighten_attachment( $s2 );
    wl_check( 'the second one finds the file already lightened', ! $r['changed'], $r['reason'] );
    $m = wp_get_attachment_metadata( $s2 );
    wl_check( 'but its metadata was synced', 600 === $m['width'] && 450 === $m['height'] && filesize( wl_abs( 'wl-sh/s.webp' ) ) === $m['filesize'], $m['width'] . 'x' . $m['height'] );
    wl_check( 'and it is restorable too', '' !== get_post_meta( $s2, '_wps_lighten_backup', true ) );

    $lighten->restore_attachment( $s1 );
    wl_check( 'restoring the first brings the bytes back', $orig === wl_md5( 'wl-sh/s.webp' ) );
    wl_check( 'the backup stays while the second still needs it', file_exists( wl_abs( 'webp-studio-backup/wl-sh/s.webp' ) ) );
    $rr = $lighten->restore_attachment( $s2 );
    $m  = wp_get_attachment_metadata( $s2 );
    wl_check( 'restoring the second restores its metadata', $rr['restored'] && 800 === $m['width'] && 600 === $m['height'] && $mt2['filesize'] === $m['filesize'], $rr['reason'] );
    wl_check( 'and only then the backup goes', ! file_exists( wl_abs( 'webp-studio-backup/wl-sh/s.webp' ) ) );

    // Deleting one of two sharing attachments keeps the backup for the other.
    $lighten->lighten_attachment( $s1 );
    $lighten->lighten_attachment( $s2 );
    wp_delete_attachment( $s2, true );
    wl_check( 'deleting an attachment keeps a backup the other one needs', file_exists( wl_abs( 'webp-studio-backup/wl-sh/s.webp' ) ) );

    // Deleting the last owner removes the backup.
    $d1 = wl_attach( 'wl-sh/d.webp', 'lossless-main' );
    $lighten->lighten_attachment( $d1 );
    wl_check( 'a backup exists before the delete', file_exists( wl_abs( 'webp-studio-backup/wl-sh/d.webp' ) ) );
    wp_delete_attachment( $d1, true );
    wl_check( 'deleting the attachment deletes its backup', ! file_exists( wl_abs( 'webp-studio-backup/wl-sh/d.webp' ) ) );

    /* ---------------------------------------------------------------- */
    echo "\n== Uploads of WebP go through the same code ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 600, 'enabled' => 1 ) );
    $up = wl_attach( 'wl-up/u.webp', 'lossless-main' );
    $plugin->queue_attachment( $up );
    $plugin->process_queued_uploads();
    wl_check( 'a queued WebP upload is lightened', 'lossy' === $lighten->webp_kind( wl_abs( 'wl-up/u.webp' ) ) && '600x450' === wl_dims( 'wl-up/u.webp' ) );

    wl_options( array( 'quality' => 85, 'max_size' => 600, 'enabled' => 0 ) );
    $up2 = wl_attach( 'wl-up/u2.webp', 'lossless-main' );
    $m0  = wl_md5( 'wl-up/u2.webp' );
    $plugin->queue_attachment( $up2 );
    $plugin->process_queued_uploads();
    wl_check( 'with automatic conversion off, a WebP upload is left alone', $m0 === wl_md5( 'wl-up/u2.webp' ) );

    /* ---------------------------------------------------------------- */
    echo "\n== Background job: order, cursor, guards ==\n";

    wl_options( array( 'quality' => 85, 'max_size' => 0, 'enabled' => 1 ) );

    $j1 = wl_attach( 'wl-job/1.webp', 'lossless-thumb' );
    $j2 = wl_attach( 'wl-job/2.webp', 'lossless-thumb' );
    $j3 = wl_attach( 'wl-job/3.webp', 'lossless-thumb' );
    $mine = array( $j1, $j2, $j3 );

    $order = array();
    $spy   = function ( $meta_id, $post_id, $key ) use ( &$order, $mine ) {
        if ( '_wps_lighten_backup' === $key && in_array( (int) $post_id, $mine, true ) ) {
            $order[] = (int) $post_id;
        }
    };
    add_action( 'added_post_meta', $spy, 10, 3 );

    $alloptions = wp_load_alloptions();
    wl_check( 'the active flag is autoloaded, the state is not', isset( $alloptions[ WP_Image_WebP_Converter_Lighten::OPTION_ACTIVE ] ) && ! isset( $alloptions[ WP_Image_WebP_Converter_Lighten::OPTION_STATE ] ) );

    $state = $lighten->start();
    wl_check( 'start() returns the state', is_array( $state ) && $state['total'] >= 3, is_array( $state ) ? $state['total'] : 'error' );
    wl_check( 'the cursor starts above the newest attachment', $state['cursor'] > max( $mine ) );
    wl_check( 'the job is active and scheduled', $lighten->is_active() && (bool) wp_next_scheduled( WP_Image_WebP_Converter_Lighten::CRON_HOOK ) );
    wl_check( 'restarting while active is refused', is_wp_error( $lighten->start() ) && 'active' === $lighten->start()->get_error_code() );
    $rs = $lighten->restore_all( 5 );
    wl_check( 'restore is refused while active', 'active' === $rs['reason'] && 0 === $rs['restored'] );
    $pg = $lighten->purge_backups( 5 );
    wl_check( 'purging backups is refused while active', 'active' === $pg['reason'] && 0 === $pg['deleted'] );

    $run = $lighten->process( array( 'budget' => 120 ) );
    remove_action( 'added_post_meta', $spy, 10 );

    wl_check( 'the job finished in one pass', $run['finished'] && ! $lighten->is_active(), $run['reason'] );
    wl_check( 'newest first', array( $j3, $j2, $j1 ) === $order, implode( ',', $order ) );
    $state = $lighten->get_state();
    wl_check( 'every attachment was checked', $state['checked'] === $state['total'], $state['checked'] . '/' . $state['total'] );
    wl_check( 'the cursor ended at or below the oldest of ours', $state['cursor'] <= min( $mine ) );
    wl_check( 'it recorded what it saved', $state['lightened'] >= 3 && $state['saved'] > 0, $state['saved'] );
    wl_check( 'no tick is left scheduled', ! wp_next_scheduled( WP_Image_WebP_Converter_Lighten::CRON_HOOK ) );

    $p = $lighten->get_progress();
    wl_check( 'progress: done at 100 %', 'done' === $p['state'] && 100 === $p['percent'] && ! $p['running'], $p['state'] . ' ' . $p['percent'] );
    wl_check( 'progress: backups counted and measured', $p['backups'] >= 3 && $p['backupBytes'] > 0 && '' !== $p['backupLabel'] );

    $lighten->start();
    $lighten->stop();
    wl_check( 'stop() cancels the job and its tick', ! $lighten->is_active() && ! wp_next_scheduled( WP_Image_WebP_Converter_Lighten::CRON_HOOK ) );
    wl_check( 'a stopped job processes nothing', 'idle' === $lighten->process( array( 'budget' => 5 ) )['reason'] );

    // A cursor saved before the work: it is never behind the attachment being handled.
    $lighten->start();
    $before_cursor = $lighten->get_state()['cursor'];
    $lighten->stop();
    wl_check( 'the cursor is newest + 1 at the start', $before_cursor > max( $mine ) );

    /* ---------------------------------------------------------------- */
    echo "\n== Restore all, purge backups ==\n";

    // Something that is not a backup must survive the purge.
    wp_mkdir_p( wl_abs( 'webp-studio-backup-decoy' ) );
    file_put_contents( wl_abs( 'webp-studio-backup-decoy/keep.webp' ), 'decoy' );
    $GLOBALS['wl']['dirs']['webp-studio-backup-decoy'] = true;
    $victim = wl_attach( 'wl-purge/v.webp', 'lossless-main' );
    $lighten->lighten_attachment( $victim );
    $live_after = wl_md5( 'wl-purge/v.webp' );
    // A record that points outside the backup folder deletes only itself.
    $ev = wl_attach( 'wl-purge/ev.webp', 'lossy-main' );
    update_post_meta( $ev, '_wps_lighten_backup', 'webp-studio-backup/../wl-purge/v.webp' );
    $evil2 = wl_attach( 'wl-purge/ev2.webp', 'lossy-main' );
    update_post_meta( $evil2, '_wps_lighten_backup', 'webp-studio-backup-decoy/keep.webp' );

    $n   = $lighten->backup_count();
    $pg  = $lighten->purge_backups( 60 );
    wl_check( 'purge reports and finishes', 0 === $pg['remaining'] && $pg['deleted'] >= 1, json_encode( $pg ) );
    wl_check( 'no backup file nor record is left', 0 === $lighten->backup_count() && ! is_dir( wl_abs( 'webp-studio-backup' ) ), (string) $n );
    wl_check( 'the lightened live file survived the purge', $live_after === wl_md5( 'wl-purge/v.webp' ) );
    wl_check( 'a file outside the backup folder survived', 'decoy' === @file_get_contents( wl_abs( 'webp-studio-backup-decoy/keep.webp' ) ) );
    wl_check( 'a traversal record deleted nothing', is_file( wl_abs( 'wl-purge/v.webp' ) ) && is_file( wl_abs( 'wl-purge/ev.webp' ) ) );

    // Restore everything that is still tracked: lighten a few again first.
    wl_options( array( 'quality' => 85, 'max_size' => 0 ) );
    $rs1 = wl_attach( 'wl-rest/r1.webp', 'lossless-main' );
    $rs2 = wl_attach( 'wl-rest/r2.webp', 'lossless-thumb' );
    $o1  = wl_md5( 'wl-rest/r1.webp' );
    $o2  = wl_md5( 'wl-rest/r2.webp' );
    $lighten->lighten_attachment( $rs1 );
    $lighten->lighten_attachment( $rs2 );
    $all = $lighten->restore_all( 120 );
    wl_check( 'restore_all restores them and finishes', 0 === $all['remaining'] && $all['restored'] >= 2 && 0 === $all['failed'], json_encode( $all ) );
    wl_check( 'byte-identical after restore_all', $o1 === wl_md5( 'wl-rest/r1.webp' ) && $o2 === wl_md5( 'wl-rest/r2.webp' ) );
    wl_check( 'nothing tracked is left', 0 === $lighten->backup_count() );

    /* ---------------------------------------------------------------- */
    echo "\n== Cron purge gate ==\n";

    $seen = array();
    $spy2 = function ( $sql ) use ( &$seen ) {
        if ( false !== strpos( $sql, "meta_key = '_wps_pending_purge'" ) && false !== strpos( $sql, 'COUNT(*)' ) ) {
            $seen[] = $sql;
        }

        return $sql;
    };
    add_filter( 'query', $spy2 );

    // A finished scan, so the tick does not start one over the site's real state.
    update_option( WP_Image_WebP_Converter_Queue::OPTION_SCAN, array( 'phase' => 'done', 'refs_version' => WP_Image_WebP_Converter_Queue::REFS_VERSION ), false );

    foreach ( array( 0, 1 ) as $delete ) {
        wl_options( array( 'delete_original' => $delete ) );
        $seen = array();
        update_option( WP_Image_WebP_Converter_Queue::OPTION_WORKING, 1, false );
        wp_clear_scheduled_hook( WP_Image_WebP_Converter_Queue::CRON_HOOK );

        $queue->run_cron_tick();

        wl_check( 'delete_original=' . $delete . ': the cron ' . ( $delete ? 'looks for' : 'does not look for' ) . ' purgeable originals', $delete ? ! empty( $seen ) : empty( $seen ), count( $seen ) . ' queries' );
        wl_check( 'delete_original=' . $delete . ': the working flag is cleared', 0 === (int) get_option( WP_Image_WebP_Converter_Queue::OPTION_WORKING, 0 ) );
        wl_check( 'delete_original=' . $delete . ': the cron is not re-armed', ! wp_next_scheduled( WP_Image_WebP_Converter_Queue::CRON_HOOK ) );
    }
    remove_filter( 'query', $spy2 );

    wl_options( array( 'delete_original' => 0 ) );
    $keepme = wl_attach( 'wl-gate/g.webp', 'lossless-main' );
    $lighten->lighten_attachment( $keepme );
    $queue->run_cron_tick();
    wl_check( 'the queue purge never touches the backup folder', file_exists( wl_abs( 'webp-studio-backup/wl-gate/g.webp' ) ) );
    $queue->purge_verified( array( 'budget' => 5 ) );
    wl_check( 'not even a manual purge of originals', file_exists( wl_abs( 'webp-studio-backup/wl-gate/g.webp' ) ) );

} finally {

    /* ---------------------------------------------------------------- */
    // Cleanup, in the order that cannot lose anything: restore, remove, compare.
    $lighten->stop();
    $lighten->restore_all( 120 );
    $lighten->purge_backups( 120 );

    foreach ( $GLOBALS['wl']['atts'] as $id ) {
        if ( get_post( $id ) ) {
            wp_delete_attachment( $id, true );
        }
    }

    foreach ( array_keys( $GLOBALS['wl']['dirs'] ) as $dir ) {
        $path = wl_abs( $dir );
        foreach ( (array) glob( $path . '/{,.}*', GLOB_BRACE ) as $f ) {
            if ( is_file( $f ) ) {
                @unlink( $f );
            }
        }
        @rmdir( $path );
    }
    @rmdir( wl_abs( 'webp-studio-backup' ) );

    foreach ( (array) glob( trailingslashit( get_temp_dir() ) . 'wl-fixture-*' ) as $f ) {
        @unlink( $f );
    }

    if ( null === $saved_options ) {
        delete_option( WP_Image_WebP_Converter::OPTION_NAME );
    } else {
        update_option( WP_Image_WebP_Converter::OPTION_NAME, $saved_options );
    }
    foreach ( $saved_queue as $const => $value ) {
        $name = constant( 'WP_Image_WebP_Converter_Queue::' . $const );
        if ( null === $value ) {
            delete_option( $name );
        } else {
            update_option( $name, $value, false );
        }
    }
    delete_option( WP_Image_WebP_Converter_Lighten::OPTION_STATE );
    delete_option( WP_Image_WebP_Converter::OPTION_SKIPS );
}

echo "\n== After cleanup ==\n";

$intact = true;
foreach ( $existing as $old_id => $info ) {
    if ( wl_md5( $info[0] ) !== $info[1] ) {
        $intact = false;
    }
}
wl_check( 'the WebP files that were in the library are byte-identical', $intact, count( $existing ) . ' files' );
wl_check( 'no backup records left', 0 === $lighten->backup_count() );
wl_check( 'no backup folder left', ! is_dir( wl_abs( 'webp-studio-backup' ) ) );
wl_check( 'no test attachments left', 0 === count( array_filter( $GLOBALS['wl']['atts'], 'get_post' ) ) );

printf( "\nRESULT: %d passed, %d failed\n", $GLOBALS['wl']['pass'], $GLOBALS['wl']['fail'] );

exit( $GLOBALS['wl']['fail'] > 0 ? 1 : 0 );
