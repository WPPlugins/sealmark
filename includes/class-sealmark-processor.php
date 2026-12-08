<?php
/**
 * Watermarks Media Library images safely.
 *
 * Rules:
 * - Before a file is changed for the first time, a copy of the clean file is
 *   saved and checked (same size and same checksum). No copy, no change.
 * - A watermark is always drawn on the clean copy, never on the current file,
 *   so applying again never gives two watermarks, and a new design replaces
 *   the old one.
 * - "Remove" puts the clean copies back and checks them.
 * - One file that fails never stops the others; every result is recorded
 *   with a reason in plain words.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Image processor.
 */
final class Sealmark_Processor {

	/** Post meta: what was done to the files (backups, sizes, checksums). */
	const META = '_sealmark';

	/** Post meta: last result shown to the site owner. */
	const STATUS = '_sealmark_status';

	/** Post meta: "never watermark this image". */
	const SKIP = '_sealmark_skip';

	/** Option: name of the folder that keeps the clean originals. */
	const FOLDER_OPTION = 'sealmark_backup_folder';

	/**
	 * Engine.
	 *
	 * @var Sealmark_Engine_GD
	 */
	private $engine;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->engine = new Sealmark_Engine_GD();
	}

	// ------------------------------------------------------------------ apply

	/**
	 * Watermark one attachment with the given watermarks.
	 *
	 * @param int        $id         Attachment id.
	 * @param array|null $watermarks Watermarks (from settings); null = all enabled ones.
	 * @param array|null $metadata   Attachment metadata, when WordPress has not saved it yet.
	 * @return array Status: state (watermarked, partial, skipped, failed), reason, details.
	 */
	public function apply( $id, $watermarks = null, $metadata = null ) {
		$id       = (int) $id;
		$settings = Sealmark_Settings::get();
		if ( null === $watermarks ) {
			$watermarks = array_values(
				array_filter(
					$settings['watermarks'],
					static function ( $wm ) {
						return $wm['enabled'];
					}
				)
			);
		}

		$skip = $this->skip_reason( $id );
		if ( $skip ) {
			return $this->finish( $id, 'skipped', $skip );
		}
		if ( ! $watermarks ) {
			return $this->finish( $id, 'skipped', __( 'No watermark is switched on.', 'sealmark' ) );
		}
		$stamps = Sealmark_Settings::to_stamps( $watermarks, $problems );
		if ( ! $stamps ) {
			return $this->finish( $id, 'failed', $problems ? reset( $problems ) : __( 'No watermark could be used.', 'sealmark' ) );
		}

		$targets = $this->targets( $id, $settings, $metadata );
		if ( $targets instanceof Sealmark_Result ) {
			return $this->finish( $id, 'skipped', $targets->message );
		}
		if ( ! $targets ) {
			return $this->finish( $id, 'skipped', __( 'No image size is chosen, or every copy is smaller than the minimum width.', 'sealmark' ) );
		}

		$record  = $this->record( $id );
		$folder  = $this->backup_folder();
		$options = $this->engine_options( $settings );
		$done    = 0;
		$errors  = array();
		$before  = 0;
		$after   = 0;

		foreach ( $targets as $rel => $path ) {
			$entry = isset( $record['files'][ $rel ] ) ? $record['files'][ $rel ] : null;
			$fresh = null === $entry;

			// 1. A checked clean copy must exist before anything changes.
			if ( null === $entry ) {
				$backup = $this->make_backup( $path, $folder, $rel );
				if ( $backup instanceof Sealmark_Result ) {
					$errors[ $rel ] = $backup->message;
					continue;
				}
				$entry                   = $backup;
				$record['files'][ $rel ] = $entry;
				$this->save_record( $id, $record );
			}
			$clean = $folder['path'] . '/' . $entry['backup'];
			if ( ! is_file( $clean ) || filesize( $clean ) !== $entry['size'] ) {
				$errors[ $rel ] = __( 'The saved original of this copy is missing or damaged, so it was not changed.', 'sealmark' );
				continue;
			}

			// 2. Draw on the clean copy, write over the live file.
			$file_options = $options;
			if ( 'keep' === $settings['quality'] ) {
				$q                            = self::jpeg_quality( $clean );
				$file_options['jpeg_quality'] = $q ? $q : 90;
			}
			$result = $this->engine->apply( $clean, $path, $stamps, $file_options );
			if ( ! $result->ok ) {
				$errors[ $rel ] = $this->explain( $result );
				if ( $fresh ) {
					// Nothing was changed, so the copy made just now is not needed.
					wp_delete_file( $clean );
					unset( $record['files'][ $rel ] );
					$this->save_record( $id, $record );
				}
				continue;
			}
			clearstatcache( true, $path );
			$record['files'][ $rel ]['marked'] = (int) filesize( $path );
			$before                           += $entry['size'];
			$after                            += $record['files'][ $rel ]['marked'];
			++$done;
		}

		$record['watermarks'] = wp_list_pluck( $watermarks, 'id' );
		$record['time']       = time();
		if ( empty( $record['files'] ) ) {
			delete_post_meta( $id, self::META ); // Nothing was changed.
		} else {
			$this->save_record( $id, $record );
		}

		$details = array(
			'files'  => $done,
			'errors' => $errors,
			'before' => $before,
			'after'  => $after,
		);
		if ( 0 === $done ) {
			return $this->finish( $id, 'failed', reset( $errors ), $details );
		}
		if ( $errors ) {
			/* translators: %d: number of image copies that could not be watermarked. */
			return $this->finish( $id, 'partial', sprintf( _n( '%d copy could not be watermarked.', '%d copies could not be watermarked.', count( $errors ), 'sealmark' ), count( $errors ) ), $details );
		}
		return $this->finish( $id, 'watermarked', '', $details );
	}

	/**
	 * Put the clean originals back.
	 *
	 * @param int $id Attachment id.
	 * @return array Status.
	 */
	public function remove( $id ) {
		$id     = (int) $id;
		$record = $this->record( $id );
		if ( empty( $record['files'] ) ) {
			delete_post_meta( $id, self::STATUS );
			return array(
				'state'  => 'none',
				'reason' => __( 'This image has no watermark from Sealmark.', 'sealmark' ),
			);
		}
		$folder = $this->backup_folder();
		$base   = $this->upload_base();
		$errors = array();
		foreach ( $record['files'] as $rel => $entry ) {
			$clean = $folder['path'] . '/' . $entry['backup'];
			$live  = $base . '/' . $rel;
			if ( ! is_file( $clean ) || filesize( $clean ) !== $entry['size'] || sha1_file( $clean ) !== $entry['sha1'] ) {
				$errors[ $rel ] = __( 'The saved original is missing or damaged. This copy was left as it is.', 'sealmark' );
				continue;
			}
			if ( ! $this->copy_checked( $clean, $live, $entry['sha1'] ) ) {
				$errors[ $rel ] = __( 'The original could not be put back. Check that the uploads folder can be written to.', 'sealmark' );
				continue;
			}
			wp_delete_file( $clean );
			unset( $record['files'][ $rel ] );
		}

		if ( $errors ) {
			$this->save_record( $id, $record );
			return $this->finish( $id, 'failed', reset( $errors ), array( 'errors' => $errors ) );
		}
		delete_post_meta( $id, self::META );
		delete_post_meta( $id, self::STATUS );
		return array(
			'state'  => 'removed',
			'reason' => '',
		);
	}

	/**
	 * After WordPress or another plugin made the image copies again from a
	 * watermarked file: put the clean originals back, make every copy again
	 * from the clean image, then add the same watermarks again.
	 *
	 * @param int   $id       Attachment id.
	 * @param array $metadata New attachment metadata.
	 * @return array Status.
	 */
	public function rebuild( $id, array $metadata ) {
		$record  = $this->record( $id );
		$wm_ids  = (array) $record['watermarks'];
		$removed = $this->remove( $id );
		if ( 'removed' !== $removed['state'] ) {
			return $this->finish( $id, 'failed', __( 'The image copies were made again, but the clean originals could not be put back first. Remove the watermark and add it again.', 'sealmark' ) );
		}

		// WordPress names the copies after the original upload (not the
		// "-scaled" file), so they are made again from that same file.
		$source = wp_get_original_image_path( $id );
		$editor = $source && is_file( $source ) ? wp_get_image_editor( $source ) : null;
		if ( $editor && ! is_wp_error( $editor ) && ! empty( $metadata['sizes'] ) ) {
			$registered = wp_get_registered_image_subsizes();
			foreach ( $metadata['sizes'] as $name => $size ) {
				if ( isset( $registered[ $name ] ) ) {
					$editor->make_subsize( $registered[ $name ] );
				}
			}
		}

		$watermarks = array();
		foreach ( Sealmark_Settings::get()['watermarks'] as $wm ) {
			if ( in_array( $wm['id'], $wm_ids, true ) ) {
				$watermarks[] = $wm;
			}
		}
		if ( ! $watermarks ) {
			return $this->finish( $id, 'skipped', __( 'The watermarks this image had no longer exist.', 'sealmark' ) );
		}
		return $this->apply( $id, $watermarks, $metadata );
	}

	/**
	 * Short status for screens: state and plain words.
	 *
	 * @param int $id Attachment id.
	 * @return array state (watermarked, partial, skipped, failed, none, never), label, reason.
	 */
	public function status( $id ) {
		$s      = get_post_meta( $id, self::STATUS, true );
		$record = $this->record( $id );
		if ( get_post_meta( $id, self::SKIP, true ) ) {
			$state = 'never';
		} elseif ( is_array( $s ) && ! empty( $s['state'] ) ) {
			$state = (string) $s['state'];
			if ( 'skipped' === $state && ! empty( $record['files'] ) ) {
				$state = 'watermarked';
			}
		} else {
			$state = empty( $record['files'] ) ? 'none' : 'watermarked';
		}
		$labels = array(
			'watermarked' => __( 'Watermarked', 'sealmark' ),
			'partial'     => __( 'Partly watermarked', 'sealmark' ),
			'skipped'     => __( 'Skipped', 'sealmark' ),
			'failed'      => __( 'Failed', 'sealmark' ),
			'none'        => __( 'No watermark', 'sealmark' ),
			'never'       => __( 'Never watermarked', 'sealmark' ),
		);
		return array(
			'state'  => isset( $labels[ $state ] ) ? $state : 'none',
			'label'  => isset( $labels[ $state ] ) ? $labels[ $state ] : $labels['none'],
			'reason' => is_array( $s ) && isset( $s['reason'] ) && 'never' !== $state ? (string) $s['reason'] : '',
			'has'    => ! empty( $record['files'] ),
		);
	}

	// ------------------------------------------------------------- decisions

	/**
	 * Why an image must not be watermarked, or '' when it may.
	 *
	 * @param int $id Attachment id.
	 * @return string
	 */
	public function skip_reason( $id ) {
		if ( ! Sealmark_Engine_GD::is_available() ) {
			return __( 'The GD image library is missing on this server.', 'sealmark' );
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			return __( 'This file is not an image.', 'sealmark' );
		}
		if ( get_post_meta( $id, self::SKIP, true ) ) {
			return __( 'Marked "never watermark".', 'sealmark' );
		}
		if ( (int) get_theme_mod( 'custom_logo' ) === $id ) {
			return __( 'This is the site logo.', 'sealmark' );
		}
		if ( (int) get_option( 'site_icon' ) === $id ) {
			return __( 'This is the site icon.', 'sealmark' );
		}
		foreach ( Sealmark_Settings::get()['watermarks'] as $wm ) {
			if ( 'image' === $wm['type'] && (int) $wm['logo_id'] === $id ) {
				return __( 'This image is used as a watermark logo.', 'sealmark' );
			}
		}
		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, Sealmark_Engine_GD::FORMATS, true ) ) {
			return __( 'Only JPEG, PNG and WebP images are watermarked.', 'sealmark' );
		}
		/**
		 * Filters whether an image is skipped. Return a reason (string) to skip it.
		 *
		 * @param string $reason '' to watermark.
		 * @param int    $id     Attachment id.
		 */
		return (string) apply_filters( 'sealmark_skip_reason', '', $id );
	}

	/**
	 * Files to watermark: upload-relative path => full path.
	 *
	 * @param int        $id       Attachment id.
	 * @param array      $settings Settings.
	 * @param array|null $metadata Metadata, or null to read it.
	 * @return array|Sealmark_Result
	 */
	public function targets( $id, array $settings, $metadata = null ) {
		$meta = is_array( $metadata ) ? $metadata : wp_get_attachment_metadata( $id );
		$file = get_attached_file( $id, true );
		if ( ! $file || ! is_file( $file ) ) {
			return Sealmark_Result::failure( 'missing', __( 'The image file is missing on the server.', 'sealmark' ) );
		}
		$base = $this->upload_base();
		$dir  = dirname( $file );
		$min  = (int) $settings['min_width'];
		$out  = array();

		$add = function ( $path, $width ) use ( &$out, $base, $min ) {
			if ( $width && $width < $min ) {
				return;
			}
			$rel = $this->relative( $path, $base );
			if ( null !== $rel && is_file( $path ) ) {
				$out[ $rel ] = $path;
			}
		};

		if ( in_array( 'full', $settings['sizes'], true ) ) {
			$add( $file, isset( $meta['width'] ) ? (int) $meta['width'] : 0 );
			// The untouched upload WordPress keeps next to a "-scaled" copy is
			// public too, so it is watermarked with the full size.
			if ( ! empty( $meta['original_image'] ) ) {
				$add( $dir . '/' . wp_basename( $meta['original_image'] ), 0 );
			}
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( in_array( (string) $name, $settings['sizes'], true ) && ! empty( $size['file'] ) ) {
					$add( $dir . '/' . wp_basename( $size['file'] ), isset( $size['width'] ) ? (int) $size['width'] : 0 );
				}
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------- backups

	/**
	 * Sealmark's own folder: uploads/sealmark, found at run time with
	 * wp_upload_dir(). Visitors are blocked from it on servers that read
	 * .htaccess files, and folder listing is blocked everywhere.
	 *
	 * @return string Path, without a trailing slash.
	 */
	public static function plugin_folder() {
		$up   = wp_get_upload_dir();
		$path = untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/sealmark';
		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}
		self::protect( $path, true );
		return $path;
	}

	/**
	 * Folder for clean originals: inside uploads/sealmark, with a random
	 * name that cannot be guessed.
	 *
	 * @return array path.
	 */
	public function backup_folder() {
		$name = (string) get_option( self::FOLDER_OPTION, '' );
		if ( ! preg_match( '/^originals-[a-z0-9]{16}$/', $name ) ) {
			$name = 'originals-' . strtolower( wp_generate_password( 16, false, false ) );
			update_option( self::FOLDER_OPTION, $name, false );
		}
		$path = self::plugin_folder() . '/' . $name;
		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}
		self::protect( $path, false );
		return array( 'path' => $path );
	}

	/**
	 * Add the files that block listing (and, at the top, direct access).
	 *
	 * @param string $path Folder.
	 * @param bool   $deny Also add a .htaccess file that blocks visitors.
	 */
	private static function protect( $path, $deny ) {
		$files = array( 'index.php' => "<?php\n// Silence is golden.\n" );
		if ( $deny ) {
			$files['.htaccess'] = "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		}
		foreach ( $files as $f => $body ) {
			if ( is_dir( $path ) && ! is_file( $path . '/' . $f ) ) {
				file_put_contents( $path . '/' . $f, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small protection file in the plugin's own uploads folder.
			}
		}
	}

	/**
	 * Copy a clean file into the backup folder and check the copy.
	 *
	 * @param string $path   Live file.
	 * @param array  $folder Backup folder.
	 * @param string $rel    Upload-relative path.
	 * @return array|Sealmark_Result Entry: backup, size, sha1.
	 */
	private function make_backup( $path, array $folder, $rel ) {
		$sha1 = sha1_file( $path );
		$size = filesize( $path );
		if ( ! $sha1 || false === $size ) {
			return Sealmark_Result::failure( 'unreadable', __( 'The image could not be read, so it was not changed.', 'sealmark' ) );
		}
		$dest = $folder['path'] . '/' . $rel;
		if ( ! wp_mkdir_p( dirname( $dest ) ) || ! $this->copy_checked( $path, $dest, $sha1 ) ) {
			return Sealmark_Result::failure( 'backup_failed', __( 'A safe copy of the original could not be saved (is the disk full, or the uploads folder read-only?). The image was not changed.', 'sealmark' ) );
		}
		return array(
			'backup' => $rel,
			'size'   => (int) $size,
			'sha1'   => $sha1,
		);
	}

	/**
	 * Copy through a temporary file, check the checksum, then rename.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @param string $sha1 Expected checksum.
	 * @return bool
	 */
	private function copy_checked( $from, $to, $sha1 ) {
		$temp = $to . '.sealmark-tmp';
		if ( ! @copy( $from, $temp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}
		if ( sha1_file( $temp ) !== $sha1 ) {
			wp_delete_file( $temp );
			return false;
		}
		if ( ! Sealmark_Files::move( $temp, $to ) ) {
			wp_delete_file( $temp );
			return false;
		}
		return true;
	}

	// ----------------------------------------------------------------- record

	/**
	 * What Sealmark did to an attachment.
	 *
	 * @param int $id Attachment id.
	 * @return array
	 */
	public function record( $id ) {
		$r = get_post_meta( $id, self::META, true );
		$r = is_array( $r ) ? $r : array();
		return array_merge(
			array(
				'v'          => 1,
				'files'      => array(),
				'watermarks' => array(),
				'time'       => 0,
			),
			$r
		);
	}

	/**
	 * Save the record.
	 *
	 * @param int   $id     Attachment id.
	 * @param array $record Record.
	 */
	private function save_record( $id, array $record ) {
		update_post_meta( $id, self::META, $record );
	}

	/**
	 * Store and return a status.
	 *
	 * @param int    $id      Attachment id.
	 * @param string $state   watermarked, partial, skipped or failed.
	 * @param string $reason  Plain-words reason.
	 * @param array  $details More.
	 * @return array
	 */
	private function finish( $id, $state, $reason, array $details = array() ) {
		$status = array_merge(
			array(
				'state'  => $state,
				'reason' => (string) $reason,
				'time'   => time(),
			),
			$details
		);
		update_post_meta( $id, self::STATUS, $status );
		return $status;
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Engine options from the settings.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	private function engine_options( array $settings ) {
		$options = array(
			'keep_metadata' => true,
			'keep_exif'     => $settings['keep_exif'],
			'webp_quality'  => 'keep' === $settings['quality'] ? 90 : $settings['quality'],
			'jpeg_quality'  => 'keep' === $settings['quality'] ? 90 : $settings['quality'],
		);
		$own = $settings['ownership'];
		if ( $own['enabled'] ) {
			$fields = array_filter(
				array(
					'creator'    => $own['creator'],
					'copyright'  => $own['copyright'],
					'credit'     => $own['credit'],
					'rights_url' => $own['url'],
				),
				'strlen'
			);
			if ( $fields ) {
				$options['ownership']           = $fields;
				$options['ownership_overwrite'] = $own['overwrite'];
			}
		}
		return $options;
	}

	/**
	 * Plain words for an engine failure.
	 *
	 * @param Sealmark_Result $result Result.
	 * @return string
	 */
	private function explain( Sealmark_Result $result ) {
		$known = array(
			'not_enough_memory'    => __( 'The server does not have enough memory for an image this large. Ask your host to raise the PHP memory limit, or upload a smaller image.', 'sealmark' ),
			'animated_skipped'     => __( 'Animated images are skipped so the animation is not lost.', 'sealmark' ),
			'format_not_on_server' => __( 'This server cannot process this image format. Ask your host to update the PHP GD library.', 'sealmark' ),
			'text_not_on_server'   => __( 'This server cannot draw text (FreeType is missing from PHP GD). Logo watermarks still work.', 'sealmark' ),
			'load_failed'          => __( 'The image could not be opened. The file may be damaged.', 'sealmark' ),
			'write_failed'         => __( 'The watermarked image could not be saved. Check that the uploads folder can be written to.', 'sealmark' ),
		);
		return isset( $known[ $result->code ] ) ? $known[ $result->code ] : $result->message;
	}

	/**
	 * Uploads base folder, with forward slashes.
	 *
	 * @return string
	 */
	private function upload_base() {
		$up = wp_get_upload_dir();
		return untrailingslashit( wp_normalize_path( $up['basedir'] ) );
	}

	/**
	 * Path relative to the uploads folder, or null when outside it.
	 *
	 * @param string $path Full path.
	 * @param string $base Uploads folder.
	 * @return string|null
	 */
	private function relative( $path, $base ) {
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $base . '/' ) ) {
			return null;
		}
		$rel = substr( $path, strlen( $base ) + 1 );
		return false === strpos( $rel, '..' ) ? $rel : null;
	}

	/**
	 * Estimate the quality a JPEG was saved with, from its quantization table.
	 *
	 * Compares the luminance table with the standard one scaled for each
	 * quality from 1 to 100. Returns 0 when it cannot tell.
	 *
	 * @param string $path JPEG file.
	 * @return int 0, or 50 to 100.
	 */
	public static function jpeg_quality( $path ) {
		$head = Sealmark_Files::head( $path, 262144 );
		if ( ! is_string( $head ) || "\xFF\xD8" !== substr( $head, 0, 2 ) ) {
			return 0;
		}
		$table = null;
		$pos   = 2;
		$len   = strlen( $head );
		while ( $pos + 4 <= $len && null === $table ) {
			if ( "\xFF" !== $head[ $pos ] ) {
				return 0;
			}
			$marker = ord( $head[ $pos + 1 ] );
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break;
			}
			$size = ( ord( $head[ $pos + 2 ] ) << 8 ) | ord( $head[ $pos + 3 ] );
			if ( 0xDB === $marker ) {
				$p   = $pos + 4;
				$end = $pos + 2 + $size;
				while ( $p < $end && $p < $len ) {
					$pq   = ord( $head[ $p ] ) >> 4;
					$tq   = ord( $head[ $p ] ) & 15;
					$step = $pq ? 2 : 1;
					$vals = array();
					for ( $i = 0; $i < 64; $i++ ) {
						$o      = $p + 1 + $i * $step;
						$vals[] = $pq ? ( ( ord( $head[ $o ] ) << 8 ) | ord( $head[ $o + 1 ] ) ) : ord( $head[ $o ] );
					}
					if ( 0 === $tq ) {
						$table = $vals;
						break;
					}
					$p += 1 + 64 * $step;
				}
			}
			$pos += 2 + $size;
		}
		if ( null === $table ) {
			return 0;
		}
		$std   = array( 16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80, 62, 18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98, 112, 100, 103, 99 );
		$sum   = array_sum( $table );
		$best  = 0;
		$error = PHP_INT_MAX;
		for ( $q = 1; $q <= 100; $q++ ) {
			$scale = $q < 50 ? 5000 / $q : 200 - 2 * $q;
			$s     = 0;
			foreach ( $std as $v ) {
				$s += max( 1, min( 255, (int) floor( ( $v * $scale + 50 ) / 100 ) ) );
			}
			if ( abs( $s - $sum ) < $error ) {
				$error = abs( $s - $sum );
				$best  = $q;
			}
		}
		return max( 50, min( 100, $best ) );
	}
}
