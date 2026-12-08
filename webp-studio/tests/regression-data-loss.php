<?php
/**
 * Regression suite for the ways v2.1.6 could lose or damage user files and content.
 *
 * Every scenario goes through the real plugin code (conversion, scan, rewrite, purge,
 * rollback) against real files in a scratch folder of the uploads directory. Run with:
 *   wp eval-file wp-content/plugins/webp-studio/tests/regression-data-loss.php
 *
 * Exits 1 when anything fails. Everything it creates is removed again, and the scan
 * state, the reference index and the purge cursor are put back as they were.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

wp_set_current_user( 1 );

if ( ! defined( 'DOING_CRON' ) ) {
    define( 'DOING_CRON', true );
}

global $wpdb;

// Imagick on some hosts lacks WebP delegates; the suite is about the plugin, not the editor.
add_filter(
    'wp_image_editors',
    function () {
        return array( 'WP_Image_Editor_GD' );
    }
);

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

$GLOBALS['rd'] = array(
    'pass'  => 0,
    'fail'  => 0,
    'atts'  => array(),
    'posts' => array(),
    'terms' => array(),
    'opts'  => array(),
);

/**
 * Records one assertion.
 *
 * @param string $label    What was checked.
 * @param bool   $ok       Whether it held.
 * @param string $observed What was seen.
 */
function rd_check( $label, $ok, $observed = '' ) {
    $GLOBALS['rd'][ $ok ? 'pass' : 'fail' ]++;
    printf( "  %s  %-62s %s\n", $ok ? 'PASS' : 'FAIL', $label, $observed );
}

/**
 * Absolute path of a path relative to uploads.
 *
 * @param string $relative Uploads-relative path.
 * @return string
 */
function rd_abs( $relative ) {
    $uploads = wp_upload_dir();

    return trailingslashit( $uploads['basedir'] ) . $relative;
}

/**
 * Public URL of an uploads-relative path.
 *
 * @param string $relative Uploads-relative path.
 * @return string
 */
function rd_url( $relative ) {
    $uploads = wp_upload_dir();

    return trailingslashit( $uploads['baseurl'] ) . $relative;
}

/**
 * Writes an image file and registers it as an attachment with real metadata.
 *
 * @param string $relative Uploads-relative path; the extension picks the format.
 * @param string $kind     truecolor | palette | gif.
 * @return int Attachment id.
 */
function rd_attachment( $relative, $kind = 'truecolor' ) {
    $path = rd_abs( $relative );
    wp_mkdir_p( dirname( $path ) );

    $ext = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );

    if ( 'palette' === $kind || 'gif' === $kind ) {
        $image = imagecreate( 320, 240 );
        $clear = imagecolorallocate( $image, 255, 255, 255 );
        imagecolortransparent( $image, $clear );
        imagefilledrectangle( $image, 100, 60, 220, 180, imagecolorallocate( $image, 200, 30, 30 ) );

        // 2.2.0 keeps the original when the WebP does not weigh less, and a flat palette
        // image is tiny as PNG/GIF. Noise outside the transparent corner makes the
        // fixture photo-like (the corner is what the transparency checks read).
        mt_srand( 7 );
        $shades = array();
        for ( $i = 0; $i < 48; $i++ ) {
            $shades[] = imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) );
        }
        for ( $y = 0; $y < 240; $y++ ) {
            for ( $x = 0; $x < 320; $x++ ) {
                if ( $x > 12 || $y > 12 ) {
                    imagesetpixel( $image, $x, $y, $shades[ mt_rand( 0, 47 ) ] );
                }
            }
        }
    } else {
        $image = imagecreatetruecolor( 640, 480 );
        imagefilledrectangle( $image, 0, 0, 639, 479, imagecolorallocate( $image, 20, 120, 200 ) );
        imagefilledrectangle( $image, 40, 40, 300, 260, imagecolorallocate( $image, 240, 200, 40 ) );
    }

    if ( 'png' === $ext ) {
        imagepng( $image, $path );
    } elseif ( 'gif' === $ext ) {
        imagegif( $image, $path );
    } else {
        imagejpeg( $image, $path, 90 );
    }
    imagedestroy( $image );

    $mime = ( 'jpg' === $ext || 'jpeg' === $ext ) ? 'image/jpeg' : 'image/' . $ext;
    $id   = wp_insert_attachment(
        array(
            'post_mime_type' => $mime,
            'post_title'     => 'wps regression ' . $relative,
            'post_status'    => 'inherit',
        ),
        $path
    );

    wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );

    $GLOBALS['rd']['atts'][] = (int) $id;

    return (int) $id;
}

/**
 * A bare attachment record, no file written. For rows that only need to exist.
 *
 * @param string $relative Value of _wp_attached_file.
 * @param string $mime     Post mime type.
 * @return int
 */
function rd_record( $relative, $mime ) {
    $id = wp_insert_post(
        array(
            'post_type'      => 'attachment',
            'post_mime_type' => $mime,
            'post_title'     => 'wps regression record',
            'post_status'    => 'inherit',
        )
    );
    update_post_meta( $id, '_wp_attached_file', $relative );

    $GLOBALS['rd']['atts'][] = (int) $id;

    return (int) $id;
}

/**
 * Converts one attachment the way the batch runner does.
 *
 * @param int  $id     Attachment id.
 * @param bool $delete Whether the setting asks to delete originals.
 * @return array|false
 */
function rd_convert( $id, $delete = true ) {
    $plugin = $GLOBALS['rd']['plugin'];
    $method = new ReflectionMethod( $plugin, 'convert_attachment' );
    $method->setAccessible( true );

    $meta = $method->invoke( $plugin, $id, array( 'quality' => 80, 'delete_original' => $delete ? 1 : 0 ), null );

    if ( is_array( $meta ) ) {
        wp_update_attachment_metadata( $id, $meta );
    }

    return $meta;
}

/**
 * The attachment's current uploads-relative file.
 *
 * @param int $id Attachment id.
 * @return string
 */
function rd_file( $id ) {
    return (string) get_post_meta( $id, '_wp_attached_file', true );
}

/**
 * Creates a post that is removed at the end.
 *
 * @param array $args wp_insert_post arguments.
 * @return int
 */
function rd_post( array $args ) {
    // wp_insert_post() expects slashed data, so a literal backslash has to be slashed too.
    $id = wp_insert_post( wp_slash( array_merge( array( 'post_status' => 'publish', 'post_title' => 'wps regression' ), $args ) ) );

    $GLOBALS['rd']['posts'][] = (int) $id;

    return (int) $id;
}

/**
 * Runs the scan to the end, the way a person pressing the button repeatedly would.
 */
function rd_scan() {
    $queue = $GLOBALS['rd']['queue'];

    $result = $queue->enqueue_from_scan( array( 'restart' => true, 'explicit' => true, 'budget' => 30 ) );

    for ( $i = 0; $i < 60 && empty( $result['finished'] ); $i++ ) {
        $result = $queue->enqueue_from_scan( array( 'explicit' => true, 'budget' => 30 ) );
    }

    return $result;
}

/**
 * Scan, then rewrite, until a rewrite pass changes nothing: a scan wakes every skipped
 * entry up again, and the purge refuses while any entry is still open.
 *
 * @return bool Whether the index is ready afterwards.
 */
function rd_prepare() {
    $queue = $GLOBALS['rd']['queue'];

    for ( $i = 0; $i < 4; $i++ ) {
        rd_scan();
        $done = $queue->process( array( 'budget' => 30 ) );

        if ( 0 === (int) $done['rewritten'] && $queue->refs_ready() ) {
            return true;
        }
    }

    return false;
}

/**
 * Runs the verified purge to a stop.
 *
 * @param bool $dry Dry run.
 * @return array
 */
function rd_purge( $dry = false ) {
    return $GLOBALS['rd']['queue']->purge_verified( array( 'dry_run' => $dry, 'budget' => 30 ) );
}

/**
 * Declares the stored scan as the one v2.1.6 wrote: no version, so never ready.
 *
 * @param string $phase Phase it stopped in.
 */
function rd_legacy_state( $phase ) {
    update_option(
        WP_Image_WebP_Converter_Queue::OPTION_SCAN,
        array(
            'phase'         => $phase,
            'post'          => 'done' === $phase ? 99999 : 5,
            'meta'          => 0,
            'option'        => 0,
            'keys'          => array(),
            'revisions'     => false,
            'options'       => true,
            'refs_meta'     => 'done' === $phase ? 99999 : 5,
            'refs_found'    => 0,
            'refs_complete' => 'done' === $phase,
            'refs_error'    => '',
            'refs_at'       => current_time( 'mysql' ),
            'refs_options'  => 'done' === $phase,
            'refs_blocked'  => '',
        ),
        false
    );
}

/**
 * Removes a directory tree inside uploads.
 *
 * @param string $dir Absolute path.
 */
function rd_rmdir( $dir ) {
    if ( ! is_dir( $dir ) || false === strpos( $dir, 'wps-regress' ) ) {
        return;
    }

    foreach ( (array) scandir( $dir ) as $entry ) {
        if ( '.' === $entry || '..' === $entry ) {
            continue;
        }

        is_dir( $dir . '/' . $entry ) ? rd_rmdir( $dir . '/' . $entry ) : @unlink( $dir . '/' . $entry );
    }

    @rmdir( $dir );
}

$plugin = new WP_Image_WebP_Converter();
$queue  = $plugin->boot_queue();

$GLOBALS['rd']['plugin'] = $plugin;
$GLOBALS['rd']['queue']  = $queue;

$queue->install_tables();

$backup = array(
    'scan'   => get_option( WP_Image_WebP_Converter_Queue::OPTION_SCAN, null ),
    'cursor' => get_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, null ),
    'refs'   => (array) $wpdb->get_col( "SELECT stem FROM {$queue->refs_table()}" ),
    'active' => get_option( WP_Image_WebP_Converter::OPTION_ACTIVE, 0 ),
    'last'   => get_option( WP_Image_WebP_Converter::OPTION_CURSOR, 0 ),
);

$dir = 'wps-regress';

try {
    $can_webp = $plugin->editor_supports_webp() && function_exists( 'imagecreatefromwebp' );
    rd_check( 'this host can write and read WebP', $can_webp );

    if ( ! $can_webp ) {
        throw new RuntimeException( 'no WebP support' );
    }

    // Nothing may be deleted by the conversions below on the strength of an old index.
    rd_legacy_state( 'done' );

    echo "== Conversion keeps the user's file ==\n";

    $png  = rd_attachment( "$dir/keep.png", 'truecolor' );
    $meta = rd_convert( $png, false );

    rd_check( 'truecolor PNG converted', is_array( $meta ) && 'image/webp' === get_post_mime_type( $png ), rd_file( $png ) );
    rd_check( 'delete_original=0 keeps the PNG on disk', file_exists( rd_abs( "$dir/keep.png" ) ) );
    rd_check( 'the original name is recorded', "$dir/keep.png" === get_post_meta( $png, WP_Image_WebP_Converter_Queue::META_SOURCE, true ) );
    rd_check( 'no temporary file is left in the temp dir', 0 === count( (array) glob( get_temp_dir() . '*keep*.png' ) ) );

    echo "\n== Two sources with one base name ==\n";

    $bj = rd_attachment( "$dir/b.jpg" );
    $bp = rd_attachment( "$dir/b.png", 'truecolor' );
    rd_convert( $bj, false );
    rd_convert( $bp, false );

    rd_check( 'b.jpg becomes b.webp', "$dir/b.webp" === rd_file( $bj ), rd_file( $bj ) );
    rd_check( 'b.png becomes b-png.webp', "$dir/b-png.webp" === rd_file( $bp ), rd_file( $bp ) );
    rd_check( 'both WebP files exist', file_exists( rd_abs( "$dir/b.webp" ) ) && file_exists( rd_abs( "$dir/b-png.webp" ) ) );

    $post = rd_post(
        array(
            'post_content' => '<img src="' . rd_url( "$dir/b.jpg" ) . '"><img src="' . rd_url( "$dir/b.png" ) . '"><img src="' . rd_url( "$dir/b-150x150.jpg" ) . '">',
        )
    );

    $queue->enqueue_item( array( 'object_type' => 'post', 'object_id' => $post ) );

    $rewritten_before = (int) get_option( WP_Image_WebP_Converter_Queue::OPTION_REWRITTEN, 0 );
    $dry              = $queue->process( array( 'dry_run' => true, 'budget' => 30 ) );
    rd_check( 'a dry run reports the change', (int) $dry['rewritten'] >= 1, 'rewritten=' . $dry['rewritten'] );
    rd_check( 'a dry run leaves the counter alone', $rewritten_before === (int) get_option( WP_Image_WebP_Converter_Queue::OPTION_REWRITTEN, 0 ) );
    rd_check( 'a dry run writes no content', false !== strpos( get_post_field( 'post_content', $post ), 'b.jpg' ) );

    $queue->process( array( 'budget' => 30 ) );
    clean_post_cache( $post );
    $content = get_post_field( 'post_content', $post );

    rd_check( 'b.jpg URL maps to b.webp', false !== strpos( $content, rd_url( "$dir/b.webp" ) ), '' );
    rd_check( 'b.png URL maps to b-png.webp', false !== strpos( $content, rd_url( "$dir/b-png.webp" ) ), '' );
    rd_check( 'the b.jpg thumbnail maps to the jpg image', false !== strpos( $content, "$dir/b-150x150.webp" ), '' );
    rd_check( 'no old URL is left', false === strpos( $content, '.jpg' ) && false === strpos( $content, '.png' ), '' );

    echo "\n== foto.jpg leaves its namesakes alone ==\n";

    $foto   = rd_attachment( "$dir/foto.jpg" );
    $others = array( 'foto-playa.jpg', 'foto-1.jpg', 'foto-800x600.jpg' );
    $other_ids = array();
    foreach ( $others as $name ) {
        $other_ids[ $name ] = rd_attachment( "$dir/$name" );
    }

    rd_convert( $foto, true );
    rd_prepare();
    $result = rd_purge();

    foreach ( $others as $name ) {
        rd_check( "$name still on disk", file_exists( rd_abs( "$dir/$name" ) ) );
        rd_check( "$name attachment untouched", 'image/jpeg' === get_post_mime_type( $other_ids[ $name ] ) && "$dir/$name" === rd_file( $other_ids[ $name ] ) );
    }

    $thumb = rd_abs( "$dir/foto-playa-150x150.jpg" );
    rd_check( 'foto-playa thumbnail still on disk', file_exists( $thumb ) );
    rd_check( 'foto.jpg is held because foto-800x600.jpg shares its stem', file_exists( rd_abs( "$dir/foto.jpg" ) ) && 'waiting' === get_post_meta( $foto, WP_Image_WebP_Converter_Queue::META_PURGE_STATE, true ), 'purged=' . $result['purged'] );

    echo "\n== Two attachments sharing one file ==\n";

    $share_a = rd_attachment( "$dir/share.jpg" );
    $share_b = rd_record( "$dir/share.jpg", 'image/jpeg' );
    rd_convert( $share_a, true );
    rd_prepare();
    rd_purge();

    rd_check( 'the shared file is not deleted', file_exists( rd_abs( "$dir/share.jpg" ) ) );
    rd_check( 'the second attachment still points at it', "$dir/share.jpg" === rd_file( $share_b ) );
    rd_check( 'the purge is held as shared', 'waiting' === get_post_meta( $share_a, WP_Image_WebP_Converter_Queue::META_PURGE_STATE, true ) );
    $payload = get_post_meta( $share_a, WP_Image_WebP_Converter_Queue::META_PENDING_PURGE, true );
    rd_check( 'and the reason says why', is_array( $payload ) && WP_Image_WebP_Converter_Queue::PURGE_REASON_SHARED === $payload['reason'], is_array( $payload ) ? $payload['reason'] : '' );

    echo "\n== A poisoned list from v2.1.6 ==\n";

    // The shape v2.1.6 stored: this attachment's file plus a neighbour's.
    $legacy = rd_attachment( "$dir/leg.jpg" );
    rd_convert( $legacy, false );
    delete_post_meta( $legacy, WP_Image_WebP_Converter_Queue::META_SOURCE );
    $neighbour = rd_attachment( "$dir/legnext.jpg" );
    update_post_meta(
        $legacy,
        WP_Image_WebP_Converter_Queue::META_PENDING_PURGE,
        array(
            'files'   => array( "$dir/leg.jpg", "$dir/legnext.jpg", "$dir/legnext-150x150.jpg" ),
            'state'   => 'pending',
            'reason'  => 'refs_unknown',
            'updated' => current_time( 'mysql' ),
        )
    );
    update_post_meta( $legacy, WP_Image_WebP_Converter_Queue::META_PURGE_STATE, 'pending' );

    rd_prepare();
    $dry = rd_purge( true );
    rd_check( 'the dry run reports only the attachment\'s own file', 1 === (int) $dry['files'], 'files=' . $dry['files'] );
    rd_check( 'the dry run deletes nothing', file_exists( rd_abs( "$dir/leg.jpg" ) ) );

    $real = rd_purge();
    rd_check( 'its own original is purged', ! file_exists( rd_abs( "$dir/leg.jpg" ) ), 'purged=' . $real['purged'] );
    rd_check( 'the foreign file survives', file_exists( rd_abs( "$dir/legnext.jpg" ) ) && file_exists( rd_abs( "$dir/legnext-150x150.jpg" ) ) );
    rd_check( 'the neighbour attachment is intact', 'image/jpeg' === get_post_mime_type( $neighbour ) );

    echo "\n== Spellings of a reference protect the file ==\n";

    $esc  = rd_attachment( "$dir/esc.jpg" );
    $nyn  = rd_attachment( "$dir/ni\xc3\xb1o.jpg" );
    $cl1  = rd_attachment( "$dir/cl1.jpg" );
    $cl2  = rd_attachment( "$dir/cl2.jpg" );
    $blk  = rd_attachment( "$dir/blk.jpg" );
    $exc  = rd_attachment( "$dir/exc.jpg" );
    $trm  = rd_attachment( "$dir/trm.jpg" );
    $usr  = rd_attachment( "$dir/usr.jpg" );
    $cmt  = rd_attachment( "$dir/cmt.jpg" );
    $free = rd_attachment( "$dir/free.jpg" );

    rd_legacy_state( 'done' );
    foreach ( array( $esc, $nyn, $cl1, $cl2, $blk, $exc, $trm, $usr, $cmt, $free ) as $id ) {
        rd_convert( $id, true );
    }

    $base = 'http:\/\/example.org\/wp-content\/uploads\/' . $dir . '\/';
    rd_post( array( 'post_content' => '{"url":"' . $base . 'esc.jpg"}' ) );
    rd_post( array( 'post_content' => '{"url":"' . $base . 'ni\u00f1o.jpg"}' ) );
    $meta_owner = rd_post( array( 'post_content' => 'x' ) );
    add_post_meta( $meta_owner, 'wps_regress_list', 'uploads/' . $dir . '/cl1.jpg,uploads/' . $dir . '/cl2.jpg' );
    rd_post( array( 'post_type' => 'wp_block', 'post_content' => '<img src="' . rd_url( "$dir/blk.jpg" ) . '">' ) );
    rd_post( array( 'post_content' => 'x', 'post_excerpt' => 'see ' . rd_url( "$dir/exc.jpg" ) ) );

    $term = wp_insert_term( 'wps-regress-term', 'category' );
    if ( ! is_wp_error( $term ) ) {
        $GLOBALS['rd']['terms'][] = (int) $term['term_id'];
        add_term_meta( $term['term_id'], 'wps_regress_img', rd_url( "$dir/trm.jpg" ) );
    }

    $user = wp_insert_user( array( 'user_login' => 'wps_regress_' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'wps-regress-' . wp_rand( 1000, 9999 ) . '@example.invalid' ) );
    if ( ! is_wp_error( $user ) ) {
        $GLOBALS['rd']['users'][] = (int) $user;
        add_user_meta( $user, 'wps_regress_img', rd_url( "$dir/usr.jpg" ) );
    }

    $comment = wp_insert_comment( array( 'comment_post_ID' => $meta_owner, 'comment_content' => 'look ' . rd_url( "$dir/cmt.jpg" ), 'comment_approved' => 1 ) );
    $GLOBALS['rd']['comments'][] = (int) $comment;

    // The index was emptied by the restart: the scan itself has to find all of them.
    rd_check( 'the index becomes ready', rd_prepare() );
    $spelled = rd_purge();

    foreach ( array( 'esc' => 'JSON-escaped slashes', 'cl1' => 'comma list, first', 'cl2' => 'comma list, second', 'blk' => 'reusable block', 'exc' => 'excerpt', 'trm' => 'termmeta', 'usr' => 'usermeta', 'cmt' => 'comment' ) as $name => $label ) {
        rd_check( "$label protects $name.jpg", file_exists( rd_abs( "$dir/$name.jpg" ) ) );
    }
    rd_check( 'JSON-escaped unicode protects niño.jpg', file_exists( rd_abs( "$dir/ni\xc3\xb1o.jpg" ) ) );
    rd_check( 'an unreferenced original IS purged', ! file_exists( rd_abs( "$dir/free.jpg" ) ) && ! file_exists( rd_abs( "$dir/free-150x150.jpg" ) ), 'reason=' . $spelled['reason'] . ' purged=' . $spelled['purged'] );

    echo "\n== A post saved after the scan ==\n";

    $late = rd_attachment( "$dir/late.jpg" );
    rd_legacy_state( 'done' );
    rd_convert( $late, true );
    rd_prepare();
    rd_check( 'index ready before the post exists', $queue->refs_ready() );
    rd_post( array( 'post_content' => '<img src="' . rd_url( "$dir/late.jpg" ) . '">' ) );
    rd_check( 'saving the post kept the index ready', $queue->refs_ready() );
    rd_purge();
    rd_check( 'the late reference protects the file', file_exists( rd_abs( "$dir/late.jpg" ) ) );

    echo "\n== An index built by v2.1.6 proves nothing ==\n";

    $old = rd_attachment( "$dir/old.jpg" );
    rd_legacy_state( 'done' );
    rd_convert( $old, true );

    rd_legacy_state( 'done' );
    rd_check( 'a finished legacy scan is not ready', ! $queue->refs_ready() );
    $blocked = rd_purge();
    rd_check( 'purge refuses on a finished legacy scan', 'refs_incomplete' === $blocked['reason'] && file_exists( rd_abs( "$dir/old.jpg" ) ), $blocked['reason'] );
    rd_check( 'and names the content as the blocker', 'content_changed' === $queue->refs_blocker(), $queue->refs_blocker() );

    $cron = $queue->enqueue_from_scan( array( 'budget' => 30 ) );
    rd_check( 'a cron tick does not restart it', empty( $cron['restarted'] ), '' );
    $dry_scan = $queue->enqueue_from_scan( array( 'dry_run' => true, 'explicit' => true, 'budget' => 30 ) );
    rd_check( 'a dry run does not restart it', empty( $dry_scan['restarted'] ), '' );

    $explicit = $queue->enqueue_from_scan( array( 'explicit' => true, 'budget' => 30 ) );
    rd_check( 'an explicit scan restarts a finished legacy scan', ! empty( $explicit['restarted'] ), '' );

    rd_legacy_state( 'refs' );
    for ( $i = 0; $i < 60; $i++ ) {
        $step = $queue->enqueue_from_scan( array( 'budget' => 30 ) );
        if ( ! empty( $step['finished'] ) ) {
            break;
        }
    }
    rd_check( 'a halfway legacy scan never becomes ready by itself', ! empty( $step['finished'] ) && ! $queue->refs_ready() );
    $blocked = rd_purge();
    rd_check( 'purge still refuses', 'refs_incomplete' === $blocked['reason'] && file_exists( rd_abs( "$dir/old.jpg" ) ), $blocked['reason'] );

    rd_legacy_state( 'refs' );
    $explicit = $queue->enqueue_from_scan( array( 'explicit' => true, 'budget' => 30 ) );
    rd_check( 'an explicit scan restarts a halfway legacy scan', ! empty( $explicit['restarted'] ), '' );
    rd_check( 'after a full scan the index is ready', rd_prepare() );

    echo "\n== Rollback ==\n";

    $rb  = rd_attachment( "$dir/rb.jpg" );
    rd_convert( $rb, false );
    $original = '<p>see ' . rd_url( "$dir/rb.jpg" ) . '</p>';
    $rb1 = rd_post( array( 'post_content' => $original ) );
    $rb2 = rd_post( array( 'post_content' => $original ) );
    $rb3 = rd_post( array( 'post_content' => $original ) );
    foreach ( array( $rb1, $rb2, $rb3 ) as $id ) {
        $queue->enqueue_item( array( 'object_type' => 'post', 'object_id' => $id ) );
    }
    $done = $queue->process( array( 'budget' => 30 ) );
    rd_check( 'three posts rewritten', (int) $done['rewritten'] >= 3, 'rewritten=' . $done['rewritten'] );

    $qid = function ( $post_id ) use ( $wpdb, $queue ) {
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$queue->queue_table()} WHERE object_type = 'post' AND object_id = %d", $post_id ) );
    };

    $new_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$queue->log_table()} WHERE queue_id = %d", $qid( $rb1 ) ), ARRAY_A );
    rd_check( 'the log row stores the hash of what was written', is_array( $new_row ) && sha1( get_post_field( 'post_content', $rb1 ) ) === $new_row['new_hash'] );

    $wpdb->update( $wpdb->posts, array( 'post_content' => get_post_field( 'post_content', $rb1 ) . ' edited later' ), array( 'ID' => $rb1 ) );
    clean_post_cache( $rb1 );
    $refused = $queue->rollback( $qid( $rb1 ) );
    rd_check( 'rollback refuses after a later edit', is_wp_error( $refused ) && 'wps_queue_changed_since' === $refused->get_error_code(), is_wp_error( $refused ) ? $refused->get_error_code() : 'it ran' );
    rd_check( 'and leaves the edit in place', false !== strpos( get_post_field( 'post_content', $rb1 ), 'edited later' ) );

    $restored = $queue->rollback( $qid( $rb2 ) );
    clean_post_cache( $rb2 );
    rd_check( 'rollback works when nothing changed', ! is_wp_error( $restored ) && $original === get_post_field( 'post_content', $rb2 ), is_wp_error( $restored ) ? $restored->get_error_message() : '' );

    // The JPEG is gone, so restoring would bring back a broken image.
    @unlink( rd_abs( "$dir/rb.jpg" ) );
    $gone = $queue->rollback( $qid( $rb3 ) );
    rd_check( 'rollback refuses when it would restore missing files', is_wp_error( $gone ) && 'wps_queue_files_gone' === $gone->get_error_code(), is_wp_error( $gone ) ? $gone->get_error_code() : 'it ran' );

    // A row written before new_hash existed: compared by what the rewrite could have changed.
    $wpdb->update( $queue->log_table(), array( 'new_hash' => '' ), array( 'queue_id' => $qid( $rb1 ) ) );
    $legacy_row = $queue->rollback( $qid( $rb1 ) );
    rd_check( 'a legacy log row also refuses after an edit', is_wp_error( $legacy_row ) && 'wps_queue_changed_since' === $legacy_row->get_error_code() );

    echo "\n== Compare-and-set and the log ==\n";

    $cas = rd_post( array( 'post_content' => 'one' ) );
    $set = new ReflectionMethod( $queue, 'write_value' );
    $set->setAccessible( true );
    $miss = $set->invoke( $queue, 'post', $cas, '', 'two', 'something else' );
    rd_check( 'a write whose expected value is stale changes nothing', 0 === (int) $miss && 'one' === get_post_field( 'post_content', $cas ), var_export( $miss, true ) );
    $hit = $set->invoke( $queue, 'post', $cas, '', 'two', 'one' );
    clean_post_cache( $cas );
    rd_check( 'and one with the current value applies', 1 === (int) $hit && 'two' === get_post_field( 'post_content', $cas ) );

    $write_log = new ReflectionMethod( $queue, 'write_log' );
    $write_log->setAccessible( true );
    $log_id = $write_log->invoke(
        $queue,
        array(
            'queue_id' => 0, 'task' => 'purge', 'object_type' => 'attachment', 'object_id' => 0, 'secondary' => '',
            'old_hash' => sha1( 'x' ), 'old_value' => 'x', 'replacements' => 0,
        )
    );
    $row_exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue->log_table()} WHERE id = %d", $log_id ) );
    rd_check( 'write_log returns the id of the new row', $log_id > 0 && 1 === $row_exists, 'id=' . $log_id );
    $wpdb->delete( $queue->log_table(), array( 'id' => $log_id ) );

    rd_check( 'the log table has its new_hash column', (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$queue->log_table()} LIKE 'new_hash'" ) );
    rd_check( 'the schema version is current', WP_Image_WebP_Converter_Queue::SCHEMA_VERSION === get_option( WP_Image_WebP_Converter_Queue::OPTION_SCHEMA ) );

    rd_check( 'a lock is atomic', $queue->acquire_lock( 'wps_regress_lock' ) && ! $queue->acquire_lock( 'wps_regress_lock' ) );
    $queue->release_lock( 'wps_regress_lock' );
    rd_check( 'and can be taken again once released', $queue->acquire_lock( 'wps_regress_lock' ) );
    $queue->release_lock( 'wps_regress_lock' );

    echo "\n== Transparency survives ==\n";

    $alpha = function ( $relative ) {
        $image = imagecreatefromwebp( rd_abs( $relative ) );
        $pixel = imagecolorat( $image, 2, 2 );
        imagedestroy( $image );

        return ( $pixel >> 24 ) & 0x7F;
    };

    foreach ( array( 'tg.gif' => 'gif', 'tp.png' => 'palette' ) as $name => $kind ) {
        $id = rd_attachment( "$dir/$name", $kind );
        rd_convert( $id, false );
        $webp = rd_file( $id );
        rd_check( "$name converted", 'image/webp' === get_post_mime_type( $id ), $webp );
        rd_check( "$name left no temporary file", 0 === count( (array) glob( get_temp_dir() . pathinfo( $name, PATHINFO_FILENAME ) . '*' ) ), '' );
        rd_check( "$name keeps its transparent corner", 'image/webp' === get_post_mime_type( $id ) && $alpha( $webp ) > 100, 'alpha=' . ( 'image/webp' === get_post_mime_type( $id ) ? $alpha( $webp ) : '?' ) );
    }

    echo "\n== Which attachment a stored path means ==\n";

    $token  = $queue->uploads_token();
    $lookup = new ReflectionMethod( $queue, 'lookup_attachments' );
    $lookup->setAccessible( true );
    $judge  = function ( $name ) use ( $lookup, $queue, $token, $dir ) {
        $path = "$token/$dir/$name";
        $all  = $lookup->invoke( $queue, array( $path ) );

        return $all[ $path ];
    };

    // Legacy: converted before the source was recorded.
    $lg = rd_record( "$dir/lg.webp", 'image/webp' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/lg.webp" ) );
    $v = $judge( 'lg.jpg' );
    rd_check( 'a legacy attachment still maps by swapping the extension', $v['ok'] && "$token/$dir/lg.webp" === $v['target'], $v['reason'] );
    $v = $judge( 'lg-300x200.jpg' );
    rd_check( 'and a size of it needs its own file on disk', ! $v['ok'] && 'no_webp_file' === $v['reason'], $v['reason'] );

    // Not converted yet: a WebP lying next to it is not its WebP.
    rd_record( "$dir/unc.jpg", 'image/jpeg' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/unc.webp" ) );
    $v = $judge( 'unc.jpg' );
    rd_check( 'an unconverted attachment is not rewritten', ! $v['ok'] && 'no_webp_file' === $v['reason'], $v['reason'] );

    // Two attachments claim one WebP.
    rd_record( "$dir/amb.webp", 'image/webp' );
    rd_record( "$dir/amb.webp", 'image/webp' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/amb.webp" ) );
    $v = $judge( 'amb.jpg' );
    rd_check( 'a WebP claimed twice is refused', ! $v['ok'] && 'ambiguous_owner' === $v['reason'], $v['reason'] );

    // The WebP's owner came from another file.
    $other = rd_record( "$dir/ot.webp", 'image/webp' );
    update_post_meta( $other, WP_Image_WebP_Converter_Queue::META_SOURCE, "$dir/elsewhere.png" );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/ot.webp" ) );
    $v = $judge( 'ot.jpg' );
    rd_check( 'a WebP whose owner came from another file is refused', ! $v['ok'], $v['reason'] );
    $v = $judge( 'elsewhere.png' );
    rd_check( 'while its real source maps to it', $v['ok'] && "$token/$dir/ot.webp" === $v['target'], $v['reason'] );

    echo "\n== Smaller guards ==\n";

    // Animated GIF: the second frame sits past the first 256 KB.
    $gif = rd_abs( "$dir/anim.gif" );
    $gce = "\x00\x21\xF9\x04";
    $animated = new ReflectionMethod( $plugin, 'is_animated_gif' );
    $animated->setAccessible( true );
    file_put_contents( $gif, 'GIF89a' . $gce . str_repeat( 'A', 400000 ) . $gce . 'x' );
    rd_check( 'a second frame past 256 KB is found', $animated->invoke( $plugin, $gif ) );
    file_put_contents( $gif, 'GIF89a' . str_repeat( 'A', 400000 ) . $gce . 'x' );
    rd_check( 'a single frame is not animated', ! $animated->invoke( $plugin, $gif ) );
    @unlink( $gif );

    // The URL fallback only rescues a missing original, and never a WebP someone else owns.
    $rescue = rd_record( "$dir/rescue.jpg", 'image/jpeg' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/rescue.webp" ) );
    rd_check( 'a missing original is served from its WebP', rd_url( "$dir/rescue.webp" ) === wp_get_attachment_url( $rescue ), wp_get_attachment_url( $rescue ) );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/rescue.jpg" ) );
    rd_check( 'an existing original is served as it is', rd_url( "$dir/rescue.jpg" ) === wp_get_attachment_url( $rescue ) );
    unlink( rd_abs( "$dir/rescue.jpg" ) );
    rd_record( "$dir/rescue.webp", 'image/webp' );
    rd_check( 'a WebP that belongs to another attachment is left alone', rd_url( "$dir/rescue.jpg" ) === wp_get_attachment_url( $rescue ) );

    echo "\n== A failing query or regex is never read as \"nothing found\" ==\n";

    $call = function ( $object, $name, array $args = array() ) {
        $m = new ReflectionMethod( $object, $name );
        $m->setAccessible( true );

        return $m->invokeArgs( $object, $args );
    };

    $gid = rd_record( "$dir/g1.webp", 'image/webp' );
    update_post_meta( $gid, WP_Image_WebP_Converter_Queue::META_SOURCE, "$dir/g1.jpg" );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/g1.webp" ) );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/g1.jpg" ) );
    rd_prepare();

    $gate = $call( $queue, 'purge_gate', array( $gid, array( "$dir/g1.jpg" ) ) );
    rd_check( 'baseline: an unshared original passes the gate', array( "$dir/g1.jpg" ) === $gate['files'] && '' === $gate['reason'], $gate['reason'] );
    rd_check( 'baseline: it is not referenced', false === $call( $queue, 'family_is_referenced', array( array( "$dir/g1.jpg" ), $gid ) ) );
    rd_check( 'baseline: a free WebP name is found', '' !== $call( $plugin, 'pick_webp_target', array( "$dir/g2", 'jpg', $gid ) ) );

    $break = '';
    $wpdb->suppress_errors( true );
    $breaker = function ( $sql ) use ( &$break ) {
        return ( '' !== $break && false !== strpos( $sql, $break ) ) ? 'SELECT wps_no_such_column FROM wps_no_such_table' : $sql;
    };
    add_filter( 'query', $breaker );

    $break = 'm.meta_key IN';
    rd_check( 'stem_siblings returns null when its query fails', null === $queue->stem_siblings( 'wps-regress/g1', $gid ) );
    $gate = $call( $queue, 'purge_gate', array( $gid, array( "$dir/g1.jpg" ) ) );
    rd_check( 'the gate then keeps the files and waits', array( "$dir/g1.jpg" ) === $gate['files'] && '' !== $gate['reason'], $gate['reason'] );
    rd_check( 'a conversion finds no name and keeps the original', '' === $call( $plugin, 'pick_webp_target', array( "$dir/g2", 'jpg', $gid ) ) );

    $break = 'SELECT stem FROM';
    rd_check( 'refs_present returns null when its query fails', null === $call( $queue, 'refs_present', array( array( "$dir/g1" ) ) ) );
    rd_check( 'family_is_referenced then has no proof (null, not false)', null === $call( $queue, 'family_is_referenced', array( array( "$dir/g1.jpg" ), $gid ) ) );

    $break = '';
    remove_filter( 'query', $breaker );
    $wpdb->suppress_errors( false );
    rd_check( 'and the same call works again once the query does', false === $call( $queue, 'family_is_referenced', array( array( "$dir/g1.jpg" ), $gid ) ) );

    // Regex limits: with the JIT off, a tiny backtrack limit makes preg_* fail on a long value.
    $jit   = ini_get( 'pcre.jit' );
    $limit = ini_get( 'pcre.backtrack_limit' );
    $token = $queue->uploads_token();

    // The preg_replace failure in collect_refs is not testable here: its pattern is already JIT-compiled and cached by now.
    // Off for the whole block: a pattern first compiled with the JIT stays JIT-compiled in PHP's cache.
    ini_set( 'pcre.jit', '0' );

    foreach ( array( 'a path that backtracks' => $token . '/' . str_repeat( 'a.', 3000 )) as $label => $long ) {
        $state = (array) get_option( WP_Image_WebP_Converter_Queue::OPTION_SCAN, array() );
        $state['refs_error'] = '';
        $args = array( &$state, $long );
        $call( $queue, 'collect_refs', $args );
        rd_check( "baseline: $label does not distrust the index", '' === $state['refs_error'], $state['refs_error'] );

        ini_set( 'pcre.backtrack_limit', '1' );
        $state['refs_error'] = '';
        $state['refs_complete'] = true;
        $args = array( &$state, $long );
        $call( $queue, 'collect_refs', $args );
        ini_set( 'pcre.backtrack_limit', $limit );

        rd_check( "$label that hits the regex limit distrusts the index", ! empty( $state['refs_error'] ) && empty( $state['refs_complete'] ), (string) $state['refs_error'] );
    }

    ini_set( 'pcre.backtrack_limit', '1' );
    $strict = $call( $queue, 'extract_paths', array( $token . '/' . str_repeat( 'a.', 3000 ) ) );
    ini_set( 'pcre.jit', $jit );
    ini_set( 'pcre.backtrack_limit', $limit );
    rd_check( 'the strict rewriter mode still just finds nothing', array() === $strict );

    rd_legacy_state( 'done' );
    delete_post_meta( $gid, WP_Image_WebP_Converter_Queue::META_SOURCE );

    echo "\n== Adopting what v2.1.6 left behind ==\n";

    // Source gone, WebP there: the shape of the damage.
    $ad = rd_attachment( "$dir/ad.png", 'truecolor' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/ad.webp" ) );
    unlink( rd_abs( "$dir/ad.png" ) );
    $meta = rd_convert( $ad, true );
    rd_check( 'the lost original is recovered from its WebP', is_array( $meta ) && "$dir/ad.webp" === rd_file( $ad ) && 'image/webp' === get_post_mime_type( $ad ), rd_file( $ad ) );
    rd_check( 'and its original name is recorded', "$dir/ad.png" === get_post_meta( $ad, WP_Image_WebP_Converter_Queue::META_SOURCE, true ) );
    rd_check( 'the adopted WebP is still there', file_exists( rd_abs( "$dir/ad.webp" ) ) );

    $owned = rd_attachment( "$dir/own.png", 'truecolor' );
    copy( rd_abs( "$dir/keep.webp" ), rd_abs( "$dir/own.webp" ) );
    rd_record( "$dir/own.webp", 'image/webp' );
    unlink( rd_abs( "$dir/own.png" ) );
    $meta = rd_convert( $owned, true );
    rd_check( 'a WebP another attachment owns is not adopted', false === $meta && 'image/png' === get_post_mime_type( $owned ) );

    $nothing = rd_attachment( "$dir/nothing.png", 'truecolor' );
    unlink( rd_abs( "$dir/nothing.png" ) );
    rd_check( 'a missing source with no WebP is skipped', false === rd_convert( $nothing, true ) && 'image/png' === get_post_mime_type( $nothing ) );

    $jpe = rd_attachment( "$dir/odd.jpg" );
    rename( rd_abs( "$dir/odd.jpg" ), rd_abs( "$dir/odd.jpe" ) );
    update_post_meta( $jpe, '_wp_attached_file', "$dir/odd.jpe" );
    rd_check( 'a .jpe name is skipped, not converted onto itself', false === rd_convert( $jpe, true ) && file_exists( rd_abs( "$dir/odd.jpe" ) ) );

    echo "\n== A failed conversion restores the metadata ==\n";

    $fail = rd_attachment( "$dir/fail.jpg" );
    $before = wp_get_attachment_metadata( $fail );
    $break  = function ( $metadata ) {
        return array( 'file' => 'broken', 'sizes' => array( 'x' => array( 'file' => 'fail-9x9.webp' ) ) );
    };
    add_filter( 'wp_generate_attachment_metadata', $break );
    $res = rd_convert( $fail, true );
    remove_filter( 'wp_generate_attachment_metadata', $break );

    rd_check( 'the conversion is refused', false === $res );
    rd_check( 'the old metadata is back', $before === wp_get_attachment_metadata( $fail ) );
    rd_check( 'the original is intact', file_exists( rd_abs( "$dir/fail.jpg" ) ) && "$dir/fail.jpg" === rd_file( $fail ) );
    rd_check( 'the half-made WebP was removed', ! file_exists( rd_abs( "$dir/fail.webp" ) ) );

    echo "\n== Waiting rows do not starve the rest ==\n";

    // 55 rows that must wait (their WebP does not exist), then one that can go.
    update_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, 0, false );
    $many = array();
    for ( $i = 0; $i < 55; $i++ ) {
        $id = rd_record( "$dir/w$i.webp", 'image/webp' );
        update_post_meta( $id, WP_Image_WebP_Converter_Queue::META_PENDING_PURGE, array( 'files' => array( "$dir/w$i.jpg" ), 'state' => 'pending', 'reason' => '', 'updated' => '' ) );
        update_post_meta( $id, WP_Image_WebP_Converter_Queue::META_PURGE_STATE, 'pending' );
        $many[] = $id;
    }

    $tail = rd_attachment( "$dir/tail.jpg" );
    rd_legacy_state( 'done' );
    rd_convert( $tail, true );

    rd_prepare();
    // rd_prepare scans: the tail's own pending row may already be settled by the purge below.
    rd_check( 'the tail original is still there to be examined', file_exists( rd_abs( "$dir/tail.jpg" ) ) );

    $cursor_before = get_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, 0 );
    $dry           = rd_purge( true );
    rd_check( 'a dry run does not move the cursor', $cursor_before === get_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, 0 ) );
    rd_check( 'a dry run examined past the first page', (int) $dry['scanned'] > 50, 'scanned=' . $dry['scanned'] );

    // One tick with a tiny budget goes row by row; the cursor has to carry it forward.
    $ticks = 0;
    do {
        $tick = $queue->purge_verified( array( 'budget' => 0.000001 ) );
        $ticks++;
    } while ( file_exists( rd_abs( "$dir/tail.jpg" ) ) && $ticks < 200 );

    rd_check( 'the row behind 55 waiting ones is reached', ! file_exists( rd_abs( "$dir/tail.jpg" ) ), 'ticks=' . $ticks . ' last=' . $tick['reason'] );
    $last = $queue->purge_verified( array( 'budget' => 30 ) );
    rd_check( 'reaching the end reports drained', 'drained' === $last['reason'], $last['reason'] );
    rd_check( 'and rewinds the cursor', 0 === (int) get_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, 0 ) );
    rd_check( 'the waiting rows are labelled', 'waiting' === get_post_meta( $many[0], WP_Image_WebP_Converter_Queue::META_PURGE_STATE, true ) );

    echo "\n== A fatal on one image cannot loop the run ==\n";

    $boom = rd_attachment( "$dir/boom.jpg" );
    update_option( WP_Image_WebP_Converter::OPTION_ACTIVE, 1 );
    update_option( WP_Image_WebP_Converter::OPTION_CURSOR, $boom - 1 );

    $explode = function () {
        throw new RuntimeException( 'simulated fatal' );
    };
    add_filter( 'wp_generate_attachment_metadata', $explode );

    $thrown = false;
    try {
        $plugin->process_batch( 1 );
    } catch ( RuntimeException $e ) {
        $thrown = true;
    }

    remove_filter( 'wp_generate_attachment_metadata', $explode );

    rd_check( 'the conversion did blow up', $thrown );
    rd_check( 'the cursor already points at the image that blew up', (int) get_option( WP_Image_WebP_Converter::OPTION_CURSOR ) === $boom, 'cursor=' . get_option( WP_Image_WebP_Converter::OPTION_CURSOR ) );
    rd_check( 'its lock was released', $queue->acquire_lock( 'wp_image_webp_converter_convert_' . $boom ) );
    $queue->release_lock( 'wp_image_webp_converter_convert_' . $boom );
    rd_check( 'the batch lock was released', $queue->acquire_lock( WP_Image_WebP_Converter::LOCK_NAME ) );
    $queue->release_lock( WP_Image_WebP_Converter::LOCK_NAME );
} catch ( Throwable $e ) {
    rd_check( 'the suite ran to the end', false, $e->getMessage() );
} finally {
    echo "\n== Cleanup ==\n";

    update_option( WP_Image_WebP_Converter::OPTION_ACTIVE, $backup['active'] );
    update_option( WP_Image_WebP_Converter::OPTION_CURSOR, $backup['last'] );

    $post_ids = array_merge( $GLOBALS['rd']['posts'], $GLOBALS['rd']['atts'] );

    foreach ( (array) ( $GLOBALS['rd']['comments'] ?? array() ) as $comment_id ) {
        wp_delete_comment( $comment_id, true );
    }
    foreach ( $GLOBALS['rd']['atts'] as $id ) {
        wp_delete_attachment( $id, true );
    }
    foreach ( $GLOBALS['rd']['posts'] as $id ) {
        wp_delete_post( $id, true );
    }
    foreach ( $GLOBALS['rd']['terms'] as $id ) {
        wp_delete_term( $id, 'category' );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( (array) ( $GLOBALS['rd']['users'] ?? array() ) as $id ) {
        wp_delete_user( $id );
    }

    if ( $post_ids ) {
        $in = implode( ',', array_map( 'intval', $post_ids ) );
        $wpdb->query( "DELETE FROM {$queue->queue_table()} WHERE object_type = 'post' AND object_id IN ({$in})" );
        $wpdb->query( "DELETE FROM {$queue->log_table()} WHERE object_id IN ({$in})" );
    }

    rd_rmdir( rd_abs( $dir ) );

    // The scan state, the index and the cursor go back as they were.
    $backup['scan'] === null ? delete_option( WP_Image_WebP_Converter_Queue::OPTION_SCAN ) : update_option( WP_Image_WebP_Converter_Queue::OPTION_SCAN, $backup['scan'], false );
    $backup['cursor'] === null ? delete_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR ) : update_option( WP_Image_WebP_Converter_Queue::OPTION_PURGE_CURSOR, $backup['cursor'], false );
    $wpdb->query( "TRUNCATE TABLE {$queue->refs_table()}" );
    foreach ( $backup['refs'] as $stem ) {
        $wpdb->insert( $queue->refs_table(), array( 'stem' => $stem ) );
    }

    rd_check( 'the scratch folder is gone', ! is_dir( rd_abs( $dir ) ) );
    $left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE 'wps-regress/%'" );
    rd_check( 'no attachment record is left behind', 0 === $left, $left . ' rows' );
}

printf( "\nRESULT: %d passed, %d failed\n", (int) $GLOBALS['rd']['pass'], (int) $GLOBALS['rd']['fail'] );

if ( (int) $GLOBALS['rd']['fail'] > 0 ) {
    exit( 1 );
}
