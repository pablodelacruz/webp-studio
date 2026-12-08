<?php
/**
 * Lightens WebP files that already exist.
 *
 * Two kinds of file are worth the work: lossless WebP (a quality-100 conversion made
 * them several times heavier than the JPEG they came from) and WebP larger than the
 * configured longest side. The main file is the only master, so it is copied to
 * uploads/webp-studio-backup/ before it is replaced, and the whole job can be undone.
 *
 * Rules that every path here keeps:
 *   - Nothing is replaced unless the new file is valid, has the expected size and
 *     weighs at least 10 % less.
 *   - No backup, no replacement. An existing backup is never overwritten.
 *   - Replacement is a rename of a temporary file from the same folder, so a reader
 *     sees the old file or the new one, never half of one.
 *   - Every failure leaves the files and the metadata as they were.
 *
 * @package WebP_Studio
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Direct access guard.
}

class WP_Image_WebP_Converter_Lighten {

    const CRON_HOOK = 'wp_image_webp_converter_lighten_batch';
    const LOCK_NAME = 'wp_image_webp_converter_lighten_lock';

    /**
     * Job state. Not autoloaded: it is only read by the screen and the job itself.
     */
    const OPTION_STATE = 'wp_image_webp_converter_lighten';

    /**
     * "A job is running" flag. Autoloaded on purpose: it is read on every page view
     * (to re-arm the cron), and an autoloaded option costs no query.
     */
    const OPTION_ACTIVE = 'wp_image_webp_converter_lighten_active';

    const BACKUP_META = '_wps_lighten_backup';
    const BACKUP_DIR  = 'webp-studio-backup';

    /** Smaller files are not worth a re-encode. */
    const MIN_BYTES = 51200;

    /** The result must weigh at most this share of the original. */
    const MAX_RATIO = 0.9;

    const CRON_BUDGET = 20.0;
    const AJAX_BUDGET = 8.0;
    const PAGE        = 25;

    /** More backups than this and their total size is not computed on each status. */
    const BACKUP_STAT_LIMIT = 1000;

    /** Reasons that mean "could not do it", as opposed to "nothing to do". */
    const FAILURES = array( 'decode_failed', 'encode_failed', 'backup_failed', 'backup_conflict', 'replace_failed', 'not_writable', 'changed_meanwhile', 'locked', 'path_invalid' );

    /** @var WP_Image_WebP_Converter */
    private $plugin;

    /**
     * @param WP_Image_WebP_Converter $plugin Plugin instance.
     */
    public function __construct( $plugin ) {
        $this->plugin = $plugin;

        add_action( 'init', array( $this, 'maybe_reschedule_cron' ), 7 );
        add_action( self::CRON_HOOK, array( $this, 'run_cron_tick' ) );
        add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ), 10, 1 );
    }

    /* ------------------------------------------------------------------ */
    /* WebP inspection                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * What kind of WebP a file is, read from its RIFF chunks.
     *
     * wp_get_webp_info() is not used: it reports every VP8X file as animated, and a
     * lossless image with an ICC profile is VP8X.
     *
     * @param string $path Absolute path.
     * @return string animated | lossless | lossy, or '' when it cannot be read.
     */
    public function webp_kind( $path ) {
        $handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $handle ) {
            return '';
        }

        try {
            $size = (int) filesize( $path );
            $head = (string) fread( $handle, 12 );

            if ( 12 !== strlen( $head ) || 'RIFF' !== substr( $head, 0, 4 ) || 'WEBP' !== substr( $head, 8, 4 ) ) {
                return '';
            }

            $pos = 12;

            // Bounded: a hostile file cannot make this loop for long.
            for ( $n = 0; $n < 64 && $pos + 8 <= $size; $n++ ) {
                fseek( $handle, $pos );
                $header = (string) fread( $handle, 9 );

                if ( strlen( $header ) < 8 ) {
                    return '';
                }

                $id  = substr( $header, 0, 4 );
                $len = (int) unpack( 'V', substr( $header, 4, 4 ) )[1];

                if ( 'ANIM' === $id || 'ANMF' === $id ) {
                    return 'animated';
                }

                if ( 'VP8X' === $id && isset( $header[8] ) && ( ord( $header[8] ) & 0x02 ) ) {
                    return 'animated';
                }

                if ( 'VP8L' === $id ) {
                    return 'lossless';
                }

                if ( 'VP8 ' === $id ) {
                    return 'lossy';
                }

                // Chunks are padded to an even length.
                $pos += 8 + $len + ( $len & 1 );
            }

            return '';
        } finally {
            fclose( $handle );
        }
    }

    /* ------------------------------------------------------------------ */
    /* One file                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Lightens one WebP file in place.
     *
     * @param string        $path      Absolute path of the file.
     * @param int           $max_size  Longest side in px; 0 keeps the dimensions.
     * @param int           $quality   Quality of the new file.
     * @param string|null   $backup_to Absolute path of the backup. Null means "no backup
     *                                 wanted" and is only for thumbnails, never for a master.
     * @param bool          $dry_run   Only decide whether the file is a candidate.
     * @param callable|null $track     Called right before the backup is made, so the caller
     *                                 can record it first. Returning false aborts.
     * @return array changed, before, after, reason ('' when changed; 'candidate' on a dry run).
     */
    public function lighten_file( $path, $max_size, $quality, $backup_to = null, $dry_run = false, $track = null ) {
        $out = array(
            'changed' => false,
            'before'  => 0,
            'after'   => 0,
            'reason'  => '',
        );

        clearstatcache( true, $path );

        if ( ! is_file( $path ) ) {
            $out['reason'] = 'missing';
            return $out;
        }

        $before = (int) filesize( $path );

        $out['before'] = $before;
        $out['after']  = $before;

        if ( $before <= self::MIN_BYTES ) {
            $out['reason'] = 'small';
            return $out;
        }

        $kind = $this->webp_kind( $path );

        if ( 'animated' === $kind ) {
            $out['reason'] = 'animated';
            return $out;
        }

        $info = ( '' === $kind ) ? false : @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( ! $info || empty( $info['mime'] ) || 'image/webp' !== $info['mime'] ) {
            $out['reason'] = 'unreadable';
            return $out;
        }

        $width  = (int) $info[0];
        $height = (int) $info[1];

        if ( $width * $height > WP_Image_WebP_Converter::MAX_PIXELS ) {
            $out['reason'] = 'too_large';
            return $out;
        }

        $max_size  = WP_Image_WebP_Converter::clamp_max_size( $max_size );
        $quality   = WP_Image_WebP_Converter::clamp_quality( $quality );
        $oversized = $max_size > 0 && max( $width, $height ) > $max_size;

        if ( 'lossless' !== $kind && ! $oversized ) {
            $out['reason'] = 'not_candidate';
            return $out;
        }

        if ( $dry_run ) {
            $out['reason'] = 'candidate';
            return $out;
        }

        if ( ! wp_is_writable( $path ) || ! wp_is_writable( dirname( $path ) ) ) {
            $out['reason'] = 'not_writable';
            return $out;
        }

        $temps = array();

        try {
            $png = $this->decode_to_png( $path, $temps );

            if ( '' === $png ) {
                $out['reason'] = 'decode_failed';
                return $out;
            }

            // Same folder as the target so the final rename never crosses a filesystem.
            $new = dirname( $path ) . '/.wps-tmp-' . wp_generate_password( 16, false ) . '.webp';
            $temps[] = $new;

            if ( ! $this->plugin->encode_webp( $png, $new, 'image/png', $quality, $max_size ) ) {
                $out['reason'] = 'encode_failed';
                return $out;
            }

            clearstatcache( true, $new );
            $after = (int) filesize( $new );
            $made  = @getimagesize( $new ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

            // The result must be a lossy, readable WebP with the dimensions asked for:
            // never lossless again, never a different picture.
            $dims_ok = $made && ! empty( $made['mime'] ) && 'image/webp' === $made['mime']
                && ( $oversized
                    ? abs( max( (int) $made[0], (int) $made[1] ) - $max_size ) <= 1
                    : ( (int) $made[0] === $width && (int) $made[1] === $height ) );

            if ( ! $dims_ok || 'lossy' !== $this->webp_kind( $new ) ) {
                $out['reason'] = 'encode_failed';
                return $out;
            }

            if ( $after <= 0 || $after > $before * self::MAX_RATIO ) {
                $out['reason'] = 'not_smaller';
                return $out;
            }

            // A master always has a backup: no backup, no replacement. Only thumbnails
            // (which can be regenerated from the master) are passed null.
            if ( null !== $backup_to ) {
                if ( is_callable( $track ) && false === call_user_func( $track ) ) {
                    $out['reason'] = 'backup_failed';
                    return $out;
                }

                $made_backup = $this->ensure_backup( $path, $backup_to, $before, $width, $height, $temps );

                if ( true !== $made_backup ) {
                    $out['reason'] = $made_backup;
                    return $out;
                }
            }

            // The file may have been replaced while this ran (an editor, another job).
            clearstatcache( true, $path );
            if ( (int) filesize( $path ) !== $before ) {
                $out['reason'] = 'changed_meanwhile';
                return $out;
            }

            $perms = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if ( $perms ) {
                @chmod( $new, $perms & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }

            if ( ! @rename( $new, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $out['reason'] = 'replace_failed';
                return $out;
            }

            clearstatcache( true, $path );

            $out['changed'] = true;
            $out['after']   = (int) filesize( $path );

            return $out;
        } finally {
            foreach ( $temps as $temp ) {
                if ( is_file( $temp ) ) {
                    @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
            }
        }
    }

    /**
     * Decodes a WebP to a temporary PNG.
     *
     * Encoding straight from the WebP would make WordPress keep its lossless mode.
     * The editor may rename the file or ignore the format (image_editor_output_format),
     * so the file it really wrote is what is checked, and what is cleaned up.
     *
     * @param string $path  Absolute WebP path.
     * @param array  $temps Temporary files to delete later, by reference.
     * @return string PNG path, or '' on any failure.
     */
    private function decode_to_png( $path, array &$temps ) {
        $editor = wp_get_image_editor( $path );

        if ( is_wp_error( $editor ) ) {
            return '';
        }

        $dest    = trailingslashit( get_temp_dir() ) . 'wps-lighten-' . wp_generate_password( 16, false ) . '.png';
        $temps[] = $dest;

        $saved = $editor->save( $dest, 'image/png' );

        if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
            return '';
        }

        $temps[] = $saved['path'];

        $check = is_file( $saved['path'] ) ? @getimagesize( $saved['path'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( ! $check || empty( $check['mime'] ) || 'image/png' !== $check['mime'] ) {
            return '';
        }

        return $saved['path'];
    }

    /**
     * Makes sure the backup of a file exists and is a faithful copy.
     *
     * @param string $path   Live file.
     * @param string $backup Backup destination.
     * @param int    $size   Live file size.
     * @param int    $width  Live width.
     * @param int    $height Live height.
     * @param array  $temps  Temporary files to delete later, by reference.
     * @return true|string True when a usable backup exists, otherwise a reason.
     */
    private function ensure_backup( $path, $backup, $size, $width, $height, array &$temps ) {
        if ( file_exists( $backup ) ) {
            // The first backup is the master: keep it. It has to look like one of this
            // very file (readable WebP, at least as large as what is live), or the
            // state is not understood and nothing is touched.
            $info = is_file( $backup ) ? @getimagesize( $backup ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

            if ( ! $info || empty( $info['mime'] ) || 'image/webp' !== $info['mime']
                || (int) $info[0] < $width || (int) $info[1] < $height
                || '' === $this->webp_kind( $backup ) ) {
                return 'backup_conflict';
            }

            // We only ever write lossy files. A lossless live file that is not the backup
            // is a new image somebody put at this path: replacing it would lose its only master.
            if ( 'lossless' === $this->webp_kind( $path ) && md5_file( $path ) !== md5_file( $backup ) ) {
                return 'backup_conflict';
            }

            return true;
        }

        $dir = dirname( $backup );

        if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
            return 'backup_failed';
        }

        $temp    = $backup . '.tmp-' . wp_generate_password( 12, false );
        $temps[] = $temp;

        if ( ! @copy( $path, $temp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return 'backup_failed';
        }

        clearstatcache( true, $temp );

        if ( (int) @filesize( $temp ) !== (int) $size || md5_file( $temp ) !== md5_file( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return 'backup_failed';
        }

        // Never overwrite: somebody may have created it since the check above.
        if ( file_exists( $backup ) || ! @rename( $temp, $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return 'backup_failed';
        }

        return true;
    }

    /* ------------------------------------------------------------------ */
    /* One attachment                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Whether a stored relative path is plain: no traversal, no absolute part.
     *
     * @param string $relative Uploads-relative path.
     * @return bool
     */
    private function plain_relative( $relative ) {
        return is_string( $relative ) && '' !== $relative && '/' !== $relative[0]
            && false === strpos( $relative, "\0" ) && false === strpos( $relative, '\\' )
            && ! preg_match( '#(^|/)\.\.?(/|$)#', $relative );
    }

    /**
     * Uploads base, resolved, with a trailing slash. '' when it does not exist.
     *
     * @return string
     */
    private function base() {
        $uploads = wp_upload_dir();
        $base    = realpath( $uploads['basedir'] );

        return false === $base ? '' : trailingslashit( wp_normalize_path( $base ) );
    }

    /**
     * Whether an existing path really lives under a root (symlinks and ".." resolved).
     *
     * @param string $path Absolute path.
     * @param string $root Resolved root with a trailing slash.
     * @return bool
     */
    private function inside( $path, $root ) {
        $real = realpath( $path );

        return '' !== $root && false !== $real && 0 === strpos( wp_normalize_path( $real ), $root );
    }

    /**
     * A valid backup path stored in meta, or ''.
     *
     * @param mixed $relative Meta value.
     * @return string
     */
    private function backup_relative( $relative ) {
        $prefix = self::BACKUP_DIR . '/';

        return ( $this->plain_relative( $relative ) && 0 === strpos( $relative, $prefix ) && preg_match( '/\.webp$/i', $relative ) )
            ? $relative
            : '';
    }

    /**
     * Lightens one attachment: its main file (with a backup) and its thumbnails.
     *
     * @param int  $attachment_id Attachment ID.
     * @param bool $dry_run       Only report whether it would be touched.
     * @return array changed, saved (bytes), before, after, files, reason.
     */
    public function lighten_attachment( $attachment_id, $dry_run = false ) {
        $attachment_id = (int) $attachment_id;
        $result        = array(
            'changed' => false,
            'saved'   => 0,
            'before'  => 0,
            'after'   => 0,
            'files'   => 0,
            'reason'  => '',
        );

        $queue = $this->plugin->queue();
        $lock  = 'wp_image_webp_converter_convert_' . $attachment_id;

        // The same lock as the conversion: both rewrite this attachment's files.
        if ( ! $queue->acquire_lock( $lock ) ) {
            $result['reason'] = 'locked';
            return $result;
        }

        try {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            clean_post_cache( $attachment_id );

            if ( 'image/webp' !== get_post_mime_type( $attachment_id ) ) {
                $result['reason'] = 'not_webp';
                return $result;
            }

            return $this->lighten_locked( $attachment_id, $dry_run, $result );
        } finally {
            $queue->release_lock( $lock );
        }
    }

    /**
     * The work of lighten_attachment(); the caller holds the attachment lock.
     *
     * @param int   $attachment_id Attachment ID.
     * @param bool  $dry_run       Dry run.
     * @param array $result        Result skeleton.
     * @return array
     */
    private function lighten_locked( $attachment_id, $dry_run, array $result ) {
        $relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
        $base     = $this->base();
        $main     = $this->plugin->abs_path( $relative );

        // Only a plain .webp path that really resolves inside uploads, and not inside the
        // backup folder: the meta is stored data and anything can have written it.
        if ( ! $this->plain_relative( $relative ) || ! preg_match( '/\.webp$/i', $relative )
            || 0 === strpos( $relative, self::BACKUP_DIR . '/' )
            || ! is_file( $main ) || ! $this->inside( $main, $base ) ) {
            $result['reason'] = 'path_invalid';
            return $result;
        }

        $options  = $this->plugin->get_options();
        $max_size = isset( $options['max_size'] ) ? (int) $options['max_size'] : 0;
        $quality  = isset( $options['quality'] ) ? (int) $options['quality'] : 88;

        $backup_rel = self::BACKUP_DIR . '/' . $relative;
        $backup_abs = $base . $backup_rel;
        $stored     = (string) get_post_meta( $attachment_id, self::BACKUP_META, true );

        if ( '' !== $stored && $stored !== $backup_rel ) {
            // A backup recorded under another name: not understood, so not touched.
            $result['reason'] = 'backup_conflict';
            return $result;
        }

        $added = false;
        $track = function () use ( $attachment_id, $backup_rel, $stored, &$added ) {
            if ( '' === $stored ) {
                $added = (bool) update_post_meta( $attachment_id, self::BACKUP_META, $backup_rel );
            }

            return true;
        };

        $file = $this->lighten_file( $main, $max_size, $quality, $backup_abs, $dry_run, $dry_run ? null : $track );

        $result['reason'] = $file['reason'];
        $result['before'] = $file['before'];
        $result['after']  = $file['after'];

        if ( $dry_run ) {
            $result['reason'] = $this->dry_reason( $file, $attachment_id, dirname( $main ) );
            return $result;
        }

        $saved = 0;

        if ( $file['changed'] ) {
            $saved += $file['before'] - $file['after'];
            $result['files']++;
        }

        // Backup meta bookkeeping. It was added before the file was replaced. When
        // nothing was replaced it stays only if a usable backup is there (restoring
        // identical bytes is harmless and tidies the copy up); otherwise it points at
        // nothing, or at something not understood, and goes.
        if ( $added && ! $file['changed'] && ( ! is_file( $backup_abs ) || 'backup_conflict' === $file['reason'] ) ) {
            delete_post_meta( $attachment_id, self::BACKUP_META );
        }

        // A second attachment sharing this file was not the one that made the backup, but
        // it must be restorable too.
        if ( '' === $stored && ! $added && is_file( $backup_abs ) && '' !== $this->webp_kind( $backup_abs )
            && '' === (string) get_post_meta( $attachment_id, self::BACKUP_META, true ) ) {
            update_post_meta( $attachment_id, self::BACKUP_META, $backup_rel );
        }

        // Thumbnails: each from itself, same name and dimensions, no backup (the main
        // file is the master and they can be regenerated from it).
        $metadata = wp_get_attachment_metadata( $attachment_id );
        $seen     = array( wp_basename( $main ) => true );

        if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size ) {
                $name = ( is_array( $size ) && ! empty( $size['file'] ) ) ? wp_basename( $size['file'] ) : '';

                if ( '' === $name || isset( $seen[ $name ] ) || ! preg_match( '/\.webp$/i', $name ) ) {
                    continue;
                }
                $seen[ $name ] = true;

                $path = dirname( $main ) . '/' . $name;

                if ( ! is_file( $path ) || ! $this->inside( $path, $base ) ) {
                    continue;
                }

                $thumb = $this->lighten_file( $path, 0, $quality, null );

                if ( $thumb['changed'] ) {
                    $saved += $thumb['before'] - $thumb['after'];
                    $result['before'] += $thumb['before'];
                    $result['after']  += $thumb['after'];
                    $result['files']++;
                }
            }
        }

        $this->sync_metadata( $attachment_id, $main );

        $result['saved']   = $saved;
        $result['changed'] = $result['files'] > 0;

        if ( $result['changed'] ) {
            $this->plugin->history(
                'success',
                sprintf(
                    /* translators: 1: attachment id, 2: file name, 3: size before, 4: size after. */
                    __( 'Imagen #%1$d (%2$s) aligerada: %3$s a %4$s.', 'webp-studio' ),
                    $attachment_id,
                    wp_basename( $relative ),
                    size_format( $result['before'] ),
                    size_format( $result['after'] )
                ),
                array(
                    'attachment' => $attachment_id,
                    'file'       => $relative,
                    'before'     => $result['before'],
                    'after'      => $result['after'],
                )
            );
        } elseif ( in_array( $result['reason'], self::FAILURES, true ) ) {
            $this->plugin->history(
                'warning',
                sprintf(
                    /* translators: 1: attachment id, 2: reason code. */
                    __( 'Imagen #%1$d no se pudo aligerar (%2$s); el archivo se conservó tal cual.', 'webp-studio' ),
                    $attachment_id,
                    $result['reason']
                ),
                array( 'attachment' => $attachment_id, 'reason' => $result['reason'] )
            );
        }

        return $result;
    }

    /**
     * Dry-run verdict: the main file, or any thumbnail, would be touched.
     *
     * @param array  $main_result Result for the main file.
     * @param int    $attachment_id Attachment ID.
     * @param string $dir         Folder of the main file.
     * @return string
     */
    private function dry_reason( array $main_result, $attachment_id, $dir ) {
        if ( 'candidate' === $main_result['reason'] ) {
            return 'candidate';
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size ) {
                if ( is_array( $size ) && ! empty( $size['file'] ) && preg_match( '/\.webp$/i', $size['file'] ) ) {
                    $thumb = $this->lighten_file( $dir . '/' . wp_basename( $size['file'] ), 0, 0, null, true );

                    if ( 'candidate' === $thumb['reason'] ) {
                        return 'candidate';
                    }
                }
            }
        }

        return $main_result['reason'];
    }

    /**
     * Brings the stored width, height and weights in line with the files on disk.
     *
     * Only what differs is written, and nothing is invented when the attachment has no
     * metadata array. Runs even when this call changed nothing: an attachment sharing
     * a file that another one already lightened still has the old numbers.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $main          Absolute path of the main file.
     * @return bool Whether the metadata was rewritten.
     */
    private function sync_metadata( $attachment_id, $main ) {
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( ! is_array( $metadata ) ) {
            return false;
        }

        clearstatcache();
        $dirty = false;
        $info  = is_file( $main ) ? @getimagesize( $main ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if ( $info && ! empty( $info['mime'] ) && 'image/webp' === $info['mime'] ) {
            foreach ( array( 'width' => 0, 'height' => 1 ) as $key => $index ) {
                if ( ! isset( $metadata[ $key ] ) || (int) $metadata[ $key ] !== (int) $info[ $index ] ) {
                    $metadata[ $key ] = (int) $info[ $index ];
                    $dirty            = true;
                }
            }

            if ( isset( $metadata['filesize'] ) && (int) $metadata['filesize'] !== (int) filesize( $main ) ) {
                $metadata['filesize'] = (int) filesize( $main );
                $dirty                = true;
            }
        }

        if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $key => $size ) {
                if ( ! is_array( $size ) || empty( $size['file'] ) || ! isset( $size['filesize'] ) ) {
                    continue;
                }

                $path = dirname( $main ) . '/' . wp_basename( $size['file'] );

                if ( preg_match( '/\.webp$/i', $path ) && is_file( $path ) && (int) $size['filesize'] !== (int) filesize( $path ) ) {
                    $metadata['sizes'][ $key ]['filesize'] = (int) filesize( $path );
                    $dirty                                 = true;
                }
            }
        }

        if ( $dirty ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        return $dirty;
    }

    /* ------------------------------------------------------------------ */
    /* Background job                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Job state with every key present.
     *
     * @return array
     */
    public function get_state() {
        $state = get_option( self::OPTION_STATE, array() );

        return array_merge(
            array(
                'cursor'    => 0,
                'total'     => 0,
                'checked'   => 0,
                'lightened' => 0,
                'failed'    => 0,
                'saved'     => 0,
                'started'   => '',
                'updated'   => '',
                'finished'  => '',
            ),
            is_array( $state ) ? $state : array()
        );
    }

    /**
     * @param array $state State to store.
     */
    private function save_state( array $state ) {
        $state['updated'] = current_time( 'mysql' );

        update_option( self::OPTION_STATE, $state, false );
    }

    /**
     * Whether a job is running, as this request knows it.
     *
     * @return bool
     */
    public function is_active() {
        return (bool) get_option( self::OPTION_ACTIVE, 0 );
    }

    /**
     * Whether a job is running, read from the database. Another process may have
     * stopped it since this request loaded its options.
     *
     * @return bool
     */
    private function fresh_active() {
        global $wpdb;

        return (bool) (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_ACTIVE )
        );
    }

    /**
     * @param bool $on Whether a job is running.
     */
    private function set_active( $on ) {
        update_option( self::OPTION_ACTIVE, $on ? 1 : 0, true );
    }

    /**
     * Arms the job on a page view when it is active and nothing is scheduled.
     *
     * The flag is autoloaded, so this costs no query. It is created on first sight
     * for installs that predate it, once, instead of querying a missing option on
     * every page view.
     */
    public function maybe_reschedule_cron() {
        if ( null === get_option( self::OPTION_ACTIVE, null ) ) {
            add_option( self::OPTION_ACTIVE, 0, '', 'yes' );
            return;
        }

        if ( ! get_option( self::OPTION_ACTIVE, 0 ) || wp_next_scheduled( self::CRON_HOOK ) ) {
            return;
        }

        wp_schedule_single_event( time() + 5, self::CRON_HOOK );
    }

    /**
     * WP-Cron entry point.
     */
    public function run_cron_tick() {
        $this->process( array( 'budget' => self::CRON_BUDGET ) );
    }

    /**
     * @return int
     */
    private function count_webp() {
        global $wpdb;

        return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type = 'image/webp'"
        );
    }

    /**
     * Starts a job over every WebP attachment, newest first.
     *
     * @return array|WP_Error The state, or an error when it cannot start.
     */
    public function start() {
        global $wpdb;

        $queue = $this->plugin->queue();

        if ( ! $this->plugin->editor_supports_webp() ) {
            return new WP_Error( 'no_webp', __( 'Este servidor no puede generar WebP, así que no se puede aligerar nada.', 'webp-studio' ) );
        }

        // Holding the batch lock means no batch of an earlier job is still writing state.
        if ( ! $queue->acquire_lock( self::LOCK_NAME ) ) {
            return new WP_Error( 'busy', __( 'Hay otra ejecución en curso. Inténtalo de nuevo en unos segundos.', 'webp-studio' ) );
        }

        try {
            if ( $this->fresh_active() ) {
                return new WP_Error( 'active', __( 'Ya hay un aligerado en curso.', 'webp-studio' ) );
            }

            $total = $this->count_webp();
            $top   = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

            $state = array_merge(
                $this->get_state(),
                array(
                    'cursor'    => $top + 1,
                    'total'     => $total,
                    'checked'   => 0,
                    'lightened' => 0,
                    'failed'    => 0,
                    'saved'     => 0,
                    'started'   => current_time( 'mysql' ),
                    'finished'  => '',
                )
            );
            $this->save_state( $state );
            $this->set_active( $total > 0 );

            $this->unschedule();

            if ( $total > 0 ) {
                wp_schedule_single_event( time() + 5, self::CRON_HOOK );
            }

            $this->plugin->history(
                'info',
                0 === $total
                    ? __( 'No hay imágenes WebP que aligerar.', 'webp-studio' )
                    : sprintf(
                        /* translators: %d: number of WebP images. */
                        _n(
                            'Aligerado iniciado: %d imagen WebP por revisar, de la más nueva a la más antigua.',
                            'Aligerado iniciado: %d imágenes WebP por revisar, de la más nueva a la más antigua.',
                            $total,
                            'webp-studio'
                        ),
                        $total
                    ),
                array( 'total' => $total )
            );

            return $state;
        } finally {
            $queue->release_lock( self::LOCK_NAME );
        }
    }

    /**
     * Cancels the job. Work done so far stays done.
     *
     * @return array State.
     */
    public function stop() {
        $was_active = $this->fresh_active();

        $this->set_active( false );
        $this->unschedule();

        if ( $was_active ) {
            $state = $this->get_state();

            $this->plugin->history(
                'info',
                sprintf(
                    /* translators: 1: images checked, 2: images lightened. */
                    __( 'Aligerado detenido: %1$d revisadas, %2$d aligeradas.', 'webp-studio' ),
                    (int) $state['checked'],
                    (int) $state['lightened']
                )
            );
        }

        return $this->get_state();
    }

    /**
     * Removes the scheduled tick, if any.
     */
    private function unschedule() {
        $scheduled = wp_next_scheduled( self::CRON_HOOK );

        while ( $scheduled ) {
            wp_unschedule_event( $scheduled, self::CRON_HOOK );
            $scheduled = wp_next_scheduled( self::CRON_HOOK );
        }
    }

    /**
     * The next page of attachment ids, newest first, below the cursor.
     *
     * @param int $cursor Last id handled.
     * @param int $limit  Page size.
     * @return array
     */
    private function next_ids( $cursor, $limit ) {
        global $wpdb;

        $ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'attachment' AND post_mime_type = 'image/webp' AND ID < %d
                 ORDER BY ID DESC
                 LIMIT %d",
                (int) $cursor,
                (int) $limit
            )
        );

        return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
    }

    /**
     * Works through the job for as long as the budget lasts.
     *
     * Same guard as every other batch: never during a page view.
     *
     * @param array $args budget (seconds).
     * @return array processed, lightened, failed, saved, finished, reason.
     */
    public function process( array $args = array() ) {
        $out = array(
            'processed' => 0,
            'lightened' => 0,
            'failed'    => 0,
            'saved'     => 0,
            'finished'  => false,
            'reason'    => '',
        );

        $queue = $this->plugin->queue();

        if ( ! $queue->batch_context_ok() ) {
            $out['reason'] = 'context';
            return $out;
        }

        if ( ! $this->is_active() ) {
            $out['reason'] = 'idle';
            return $out;
        }

        if ( ! $queue->acquire_lock( self::LOCK_NAME ) ) {
            $out['reason'] = 'locked';
            return $out;
        }

        try {
            $budget   = isset( $args['budget'] ) ? (float) $args['budget'] : self::AJAX_BUDGET;
            $budget   = $budget > 0 ? $budget : self::AJAX_BUDGET;
            $deadline = microtime( true ) + $budget;
            $state    = $this->get_state();

            while ( microtime( true ) < $deadline && $this->fresh_active() ) {
                $ids = $this->next_ids( $state['cursor'], self::PAGE );

                if ( empty( $ids ) ) {
                    $out['finished'] = true;
                    break;
                }

                foreach ( $ids as $id ) {
                    // Before the work, not after: a fatal on this image must not make the
                    // next tick start from it again.
                    $state['cursor'] = $id;
                    $this->save_state( $state );

                    $result = $this->lighten_attachment( $id );

                    $state['checked']++;
                    $out['processed']++;

                    if ( $result['changed'] ) {
                        $state['lightened']++;
                        $state['saved'] += (int) $result['saved'];
                        $out['lightened']++;
                        $out['saved'] += (int) $result['saved'];
                    } elseif ( in_array( $result['reason'], self::FAILURES, true ) ) {
                        $state['failed']++;
                        $out['failed']++;
                    }

                    $this->save_state( $state );

                    if ( microtime( true ) >= $deadline ) {
                        break 2;
                    }
                }
            }

            if ( $out['finished'] ) {
                $this->finish( $state );
            } elseif ( $this->fresh_active() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
                wp_schedule_single_event( time() + 5, self::CRON_HOOK );
            }
        } finally {
            $queue->release_lock( self::LOCK_NAME );
        }

        return $out;
    }

    /**
     * Closes the job and says how it went.
     *
     * @param array $state Final state.
     */
    private function finish( array $state ) {
        $this->set_active( false );
        $this->unschedule();

        $state['finished'] = current_time( 'mysql' );
        $this->save_state( $state );

        $this->plugin->history(
            $state['failed'] > 0 ? 'warning' : 'success',
            sprintf(
                /* translators: 1: images checked, 2: images lightened, 3: bytes saved, 4: failures. */
                __( 'Aligerado terminado: %1$d revisadas, %2$d aligeradas, %3$s recuperados y %4$d con error.', 'webp-studio' ),
                (int) $state['checked'],
                (int) $state['lightened'],
                size_format( (int) $state['saved'] ),
                (int) $state['failed']
            ),
            array(
                'checked'   => (int) $state['checked'],
                'lightened' => (int) $state['lightened'],
                'saved'     => (int) $state['saved'],
                'failed'    => (int) $state['failed'],
            )
        );
    }

    /* ------------------------------------------------------------------ */
    /* Backups: restore and purge                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Resolved backup folder with a trailing slash, '' when it does not exist.
     *
     * @return string
     */
    private function backup_root() {
        $base = $this->base();
        $dir  = '' === $base ? false : realpath( $base . self::BACKUP_DIR );

        return false === $dir ? '' : trailingslashit( wp_normalize_path( $dir ) );
    }

    /**
     * Whether another attachment's meta points at the same backup.
     *
     * @param string $relative   Backup relative path.
     * @param int    $exclude_id Attachment to leave out.
     * @return bool
     */
    private function backup_shared( $relative, $exclude_id ) {
        global $wpdb;

        return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1",
                self::BACKUP_META,
                $relative,
                (int) $exclude_id
            )
        );
    }

    /**
     * Deletes one backup file, only when it is really inside the backup folder.
     *
     * @param string $relative Backup relative path (already validated).
     * @return bool True when the file is gone.
     */
    private function delete_backup_file( $relative ) {
        $root = $this->backup_root();
        $abs  = $this->base() . $relative;

        if ( ! file_exists( $abs ) ) {
            return true;
        }

        if ( ! is_file( $abs ) || ! $this->inside( $abs, $root ) ) {
            return false;
        }

        $gone = @unlink( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        $this->prune_dirs( dirname( $abs ), $root );

        return $gone;
    }

    /**
     * Removes empty folders from a backup file's folder up to the backup root.
     *
     * @param string $dir  Folder to start from.
     * @param string $root Backup root with a trailing slash.
     */
    private function prune_dirs( $dir, $root ) {
        $dir = trailingslashit( wp_normalize_path( $dir ) );

        while ( '' !== $root && $dir !== $root && 0 === strpos( $dir, $root ) ) {
            if ( ! @rmdir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                return;
            }

            $dir = trailingslashit( dirname( untrailingslashit( $dir ) ) );
        }
    }

    /**
     * Deletes an attachment's backup when the attachment is deleted.
     *
     * @param int $attachment_id Attachment ID.
     */
    public function on_delete_attachment( $attachment_id ) {
        $relative = $this->backup_relative( get_post_meta( (int) $attachment_id, self::BACKUP_META, true ) );

        if ( '' !== $relative && ! $this->backup_shared( $relative, (int) $attachment_id ) ) {
            $this->delete_backup_file( $relative );
        }
    }

    /**
     * Puts one attachment's main file back from its backup.
     *
     * Every failure keeps the backup and the meta, and leaves the live file as it was.
     *
     * @param int $attachment_id Attachment ID.
     * @return array restored (bool), reason.
     */
    public function restore_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        $result        = array( 'restored' => false, 'reason' => '' );

        $queue = $this->plugin->queue();
        $lock  = 'wp_image_webp_converter_convert_' . $attachment_id;

        if ( ! $queue->acquire_lock( $lock ) ) {
            $result['reason'] = 'locked';
            return $result;
        }

        $temp = '';

        try {
            $stored = get_post_meta( $attachment_id, self::BACKUP_META, true );
            $backup = $this->backup_relative( $stored );
            $live   = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );

            // The backup has to be the one of this attachment's own file.
            if ( '' === $backup || ! $this->plain_relative( $live ) || self::BACKUP_DIR . '/' . $live !== $backup ) {
                $result['reason'] = 'invalid';
                return $result;
            }

            $base       = $this->base();
            $backup_abs = $base . $backup;
            $live_abs   = $this->plugin->abs_path( $live );

            if ( ! file_exists( $backup_abs ) ) {
                // Nothing left to restore from: the record points at nothing.
                delete_post_meta( $attachment_id, self::BACKUP_META );
                $result['reason'] = 'backup_missing';
                return $result;
            }

            if ( ! is_file( $backup_abs ) || ! $this->inside( $backup_abs, $this->backup_root() )
                || ! $this->plugin->webp_is_valid( $backup_abs ) || '' === $this->webp_kind( $backup_abs ) ) {
                $result['reason'] = 'backup_invalid';
                return $result;
            }

            $same = is_file( $live_abs ) && filesize( $live_abs ) === filesize( $backup_abs )
                && md5_file( $live_abs ) === md5_file( $backup_abs );

            if ( ! $same ) {
                $dir = dirname( $live_abs );

                // Not inside uploads (or a path that escapes): refuse.
                if ( ! wp_mkdir_p( $dir ) || ! $this->inside( $dir, $base ) || ! wp_is_writable( $dir ) ) {
                    $result['reason'] = 'not_writable';
                    return $result;
                }

                $temp = $dir . '/.wps-tmp-' . wp_generate_password( 16, false ) . '.webp';

                if ( ! @copy( $backup_abs, $temp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    $result['reason'] = 'copy_failed';
                    return $result;
                }

                clearstatcache( true, $temp );

                if ( (int) filesize( $temp ) !== (int) filesize( $backup_abs ) || ! $this->plugin->webp_is_valid( $temp ) ) {
                    $result['reason'] = 'copy_failed';
                    return $result;
                }

                $perms = is_file( $live_abs ) ? @fileperms( $live_abs ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                @chmod( $temp, $perms ? ( $perms & 0777 ) : 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

                if ( ! @rename( $temp, $live_abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    $result['reason'] = 'replace_failed';
                    return $result;
                }
            }

            $this->sync_metadata( $attachment_id, $live_abs );
            delete_post_meta( $attachment_id, self::BACKUP_META );

            // The master goes only when no other attachment still needs it.
            if ( ! $this->backup_shared( $backup, $attachment_id ) ) {
                $this->delete_backup_file( $backup );
            }

            $this->plugin->history(
                'info',
                sprintf(
                    /* translators: 1: attachment id, 2: file name. */
                    __( 'Imagen #%1$d (%2$s) restaurada desde su copia.', 'webp-studio' ),
                    $attachment_id,
                    wp_basename( $live )
                ),
                array( 'attachment' => $attachment_id, 'file' => $live )
            );

            $result['restored'] = true;

            return $result;
        } finally {
            if ( '' !== $temp && is_file( $temp ) ) {
                @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }
            $queue->release_lock( $lock );
        }
    }

    /**
     * Attachments that hold a backup, oldest id first, after a given id.
     *
     * @param int $after Last post id seen.
     * @param int $limit Page size.
     * @return array post_id => meta_value
     */
    private function backup_rows( $after, $limit ) {
        global $wpdb;

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = %s AND post_id > %d
                 ORDER BY post_id ASC LIMIT %d",
                self::BACKUP_META,
                (int) $after,
                (int) $limit
            ),
            ARRAY_A
        );

        return is_array( $rows ) ? $rows : array();
    }

    /**
     * How many backups are recorded.
     *
     * @return int
     */
    public function backup_count() {
        global $wpdb;

        return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::BACKUP_META )
        );
    }

    /**
     * Shared preamble of restore_all() and purge_backups().
     *
     * @param array $out Result, by reference; gets the reason when refused.
     * @return bool True when the caller now holds the batch lock.
     */
    private function enter_backup_job( array &$out ) {
        $queue = $this->plugin->queue();

        if ( ! $queue->batch_context_ok() ) {
            $out['reason'] = 'context';
            return false;
        }

        if ( $this->fresh_active() ) {
            $out['reason'] = 'active';
            return false;
        }

        if ( ! $queue->acquire_lock( self::LOCK_NAME ) ) {
            $out['reason'] = 'locked';
            return false;
        }

        return true;
    }

    /**
     * Restores every backed up image, for as long as the budget lasts. Resumable: what
     * was restored no longer has a backup record, so the next call continues.
     *
     * @param float $budget Seconds.
     * @return array restored, failed, remaining, reason ('' or 'budget').
     */
    public function restore_all( $budget = self::AJAX_BUDGET ) {
        $out = array( 'restored' => 0, 'failed' => 0, 'remaining' => 0, 'reason' => '' );

        if ( ! $this->enter_backup_job( $out ) ) {
            $out['remaining'] = $this->backup_count();
            return $out;
        }

        try {
            $deadline = microtime( true ) + ( $budget > 0 ? (float) $budget : self::AJAX_BUDGET );
            $after    = 0;

            do {
                $rows = $this->backup_rows( $after, self::PAGE );

                foreach ( $rows as $row ) {
                    $after  = (int) $row['post_id'];
                    $result = $this->restore_attachment( $after );

                    if ( $result['restored'] ) {
                        $out['restored']++;
                    } elseif ( 'backup_missing' !== $result['reason'] ) {
                        $out['failed']++;
                    }

                    if ( microtime( true ) >= $deadline ) {
                        $out['reason'] = 'budget';
                        break 2;
                    }
                }
            } while ( count( $rows ) === self::PAGE );
        } finally {
            $this->plugin->queue()->release_lock( self::LOCK_NAME );
        }

        $out['remaining'] = $this->backup_count();

        return $out;
    }

    /**
     * Deletes the backups and their records. Irreversible: the lightened files become
     * the only copy. Only files inside the backup folder are ever removed.
     *
     * @param float $budget Seconds.
     * @return array deleted, failed, remaining, reason ('' or 'budget').
     */
    public function purge_backups( $budget = self::AJAX_BUDGET ) {
        $out = array( 'deleted' => 0, 'failed' => 0, 'remaining' => 0, 'reason' => '' );

        if ( ! $this->enter_backup_job( $out ) ) {
            $out['remaining'] = $this->backup_count();
            return $out;
        }

        try {
            $deadline = microtime( true ) + ( $budget > 0 ? (float) $budget : self::AJAX_BUDGET );
            $after    = 0;

            do {
                $rows = $this->backup_rows( $after, self::PAGE );

                foreach ( $rows as $row ) {
                    $after    = (int) $row['post_id'];
                    $relative = $this->backup_relative( $row['meta_value'] );

                    // An unusable record names nothing safe to delete: only the record goes.
                    if ( '' === $relative || $this->delete_backup_file( $relative ) ) {
                        delete_post_meta( $after, self::BACKUP_META );
                        $out['deleted']++;
                    } else {
                        $out['failed']++;
                    }

                    if ( microtime( true ) >= $deadline ) {
                        $out['reason'] = 'budget';
                        break 2;
                    }
                }
            } while ( count( $rows ) === self::PAGE );

            // With no record left, whatever remains in the folder is an orphan of a
            // crashed run (a copy that was never tracked, a half-written temporary).
            if ( '' === $out['reason'] && 0 === $this->backup_count() ) {
                $this->sweep_backup_dir();
            }
        } finally {
            $this->plugin->queue()->release_lock( self::LOCK_NAME );
        }

        $out['remaining'] = $this->backup_count();

        return $out;
    }

    /**
     * Deletes the files left in the backup folder and the empty folders.
     */
    private function sweep_backup_dir() {
        $root = $this->backup_root();

        if ( '' === $root || ! is_dir( $root ) ) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ( $files as $item ) {
            // Symlinks are never followed or deleted through: only real files and folders.
            if ( $item->isLink() ) {
                continue;
            }

            if ( $item->isFile() && $this->inside( $item->getPathname(), $root ) ) {
                @unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            } elseif ( $item->isDir() ) {
                @rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }
        }

        @rmdir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    }

    /* ------------------------------------------------------------------ */
    /* Progress                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Everything the screen needs about the job and the backups.
     *
     * @return array
     */
    public function get_progress() {
        $state   = $this->get_state();
        $active  = $this->is_active();
        $total   = (int) $state['total'];
        $checked = (int) $state['checked'];
        $backups = $this->backup_count();
        $options = $this->plugin->get_options();

        $percent = 0;
        if ( $total > 0 ) {
            $percent = ( ! $active && '' !== $state['finished'] ) ? 100 : (int) min( 100, round( ( $checked / $total ) * 100 ) );
        }

        // The weight of the backups is only measured when it is cheap: a stat per file.
        $bytes = null;
        if ( $backups <= self::BACKUP_STAT_LIMIT ) {
            $bytes = 0;
            $base  = $this->base();

            foreach ( $this->backup_rows( 0, self::BACKUP_STAT_LIMIT ) as $row ) {
                $relative = $this->backup_relative( $row['meta_value'] );

                if ( '' !== $relative && is_file( $base . $relative ) ) {
                    $bytes += (int) filesize( $base . $relative );
                }
            }
        }

        return array(
            'active'        => $active,
            'running'       => $active,
            'state'         => $active ? 'running' : ( '' !== $state['finished'] ? 'done' : 'idle' ),
            'scheduled'     => (bool) wp_next_scheduled( self::CRON_HOOK ),
            'total'         => $total,
            'checked'       => $checked,
            'lightened'     => (int) $state['lightened'],
            'failed'        => (int) $state['failed'],
            'saved'         => (int) $state['saved'],
            'savedLabel'    => size_format( (int) $state['saved'] ),
            'percent'       => $percent,
            'cursor'        => (int) $state['cursor'],
            'started'       => $state['started'],
            'updated'       => $state['updated'],
            'finished'      => $state['finished'],
            'backups'       => $backups,
            'backupBytes'   => $bytes,
            'backupLabel'   => null === $bytes ? '' : size_format( $bytes ),
            'maxSize'       => isset( $options['max_size'] ) ? (int) $options['max_size'] : 0,
            'quality'       => isset( $options['quality'] ) ? (int) $options['quality'] : 88,
        );
    }
}
