<?php
/**
 * Status tab: server checks in plain words, and the "Test it now" button.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Status and self-test.
 */
final class Sealmark_Status {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_sealmark_selftest', array( __CLASS__, 'ajax_selftest' ) );
	}

	/**
	 * All checks: list of [state (ok, warn, fail, info), title, text].
	 *
	 * @return array
	 */
	public static function checks() {
		$out = array();
		$gd  = Sealmark_Engine_GD::is_available();
		if ( $gd ) {
			$info  = function_exists( 'gd_info' ) ? gd_info() : array();
			$out[] = array( 'ok', __( 'Image library (GD)', 'sealmark' ), isset( $info['GD Version'] ) ? (string) $info['GD Version'] : __( 'Installed.', 'sealmark' ) );
		} else {
			$out[] = array( 'fail', __( 'Image library (GD)', 'sealmark' ), __( 'Missing. Sealmark cannot add watermarks. Ask your web host to enable "PHP GD".', 'sealmark' ) );
			return $out;
		}

		$out[] = function_exists( 'imagettftext' )
			? array( 'ok', __( 'Text watermarks', 'sealmark' ), __( 'This server can draw text.', 'sealmark' ) )
			: array( 'fail', __( 'Text watermarks', 'sealmark' ), __( 'This server cannot draw text (FreeType is missing). Logo watermarks still work. Ask your host to enable FreeType in PHP GD.', 'sealmark' ) );

		$formats = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/webp' => 'WebP',
		);
		$missing = array();
		foreach ( $formats as $mime => $name ) {
			if ( ! Sealmark_Engine_GD::supports( $mime ) ) {
				$missing[] = $name;
			}
		}
		$out[] = $missing
			/* translators: %s: list of image formats. */
			? array( 'warn', __( 'Image formats', 'sealmark' ), sprintf( __( 'Not supported on this server: %s. These images are skipped.', 'sealmark' ), implode( ', ', $missing ) ) )
			: array( 'ok', __( 'Image formats', 'sealmark' ), __( 'JPEG, PNG and WebP.', 'sealmark' ) );

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			$out[] = array( 'ok', __( 'Memory', 'sealmark' ), __( 'No limit.', 'sealmark' ) );
		} else {
			$mp    = max( 0, (int) floor( ( $limit - memory_get_usage() - 16 * MB_IN_BYTES ) / ( 5.5 * 1000000 ) ) );
			$out[] = array(
				$mp >= 24 ? 'ok' : 'warn',
				__( 'Memory', 'sealmark' ),
				/* translators: 1: memory limit such as 256 MB, 2: number of megapixels. */
				sprintf( __( '%1$s. Photos up to about %2$d megapixels can be watermarked.', 'sealmark' ), size_format( $limit ), $mp ) . ( $mp < 24 ? ' ' . __( 'Larger photos fail with a clear message. Your host can raise the PHP memory limit.', 'sealmark' ) : '' ),
			);
		}

		$up = wp_get_upload_dir();
		$out[] = wp_is_writable( $up['basedir'] )
			? array( 'ok', __( 'Uploads folder', 'sealmark' ), __( 'Can be written to.', 'sealmark' ) )
			: array( 'fail', __( 'Uploads folder', 'sealmark' ), __( 'Cannot be written to, so images cannot be changed. Ask your host to fix the folder permissions.', 'sealmark' ) );

		$processor = new Sealmark_Processor();
		$folder    = $processor->backup_folder();
		if ( ! wp_is_writable( $folder['path'] ) ) {
			$out[] = array( 'fail', __( 'Safe copies of originals', 'sealmark' ), __( 'The folder for safe copies cannot be written to. No image will be changed until this is fixed.', 'sealmark' ) );
		} else {
			$blocked = self::folder_blocked( $folder['path'] );
			if ( true === $blocked ) {
				$out[] = array( 'ok', __( 'Safe copies of originals', 'sealmark' ), __( 'Kept in a folder with a random name inside uploads, and this server blocks visitors from opening it.', 'sealmark' ) );
			} elseif ( false === $blocked ) {
				$out[] = array( 'info', __( 'Safe copies of originals', 'sealmark' ), __( 'Kept in a folder with a random name that cannot be guessed. This server does not block the folder itself, so the random name is the protection.', 'sealmark' ) );
			} else {
				$out[] = array( 'info', __( 'Safe copies of originals', 'sealmark' ), __( 'Kept in a folder with a random name that cannot be guessed. Sealmark could not check whether this server also blocks the folder.', 'sealmark' ) );
			}
		}

		$settings = Sealmark_Settings::get();
		$enabled  = array_filter(
			$settings['watermarks'],
			static function ( $wm ) {
				return $wm['enabled'];
			}
		);
		$auto     = array_filter(
			$enabled,
			static function ( $wm ) {
				return $wm['auto'];
			}
		);
		Sealmark_Settings::to_stamps( $enabled, $problems );
		if ( ! $enabled ) {
			$out[] = array( 'warn', __( 'Watermarks', 'sealmark' ), __( 'No watermark is switched on yet.', 'sealmark' ) );
		} elseif ( $problems ) {
			$out[] = array( 'warn', __( 'Watermarks', 'sealmark' ), reset( $problems ) );
		} else {
			/* translators: %d: number of watermarks. */
			$out[] = array( 'ok', __( 'Watermarks', 'sealmark' ), sprintf( _n( '%d watermark is switched on.', '%d watermarks are switched on.', count( $enabled ), 'sealmark' ), count( $enabled ) ) );
		}
		$out[] = $auto
			? array( 'ok', __( 'New uploads', 'sealmark' ), __( 'New images get a watermark automatically.', 'sealmark' ) )
			: array( 'info', __( 'New uploads', 'sealmark' ), __( 'New images are not watermarked automatically. Tick "Add to new uploads" on a watermark to change this.', 'sealmark' ) );

		// Plugins whose names suggest caching or image compression may keep
		// showing old copies, or compress the watermarked images again.
		$active = (array) get_option( 'active_plugins', array() );
		$found  = array();
		foreach ( $active as $plugin ) {
			$slug = strtolower( dirname( (string) $plugin ) );
			if ( preg_match( '/cache|cdn|optimi[sz]|compress|webp|speed/', $slug ) && 0 !== strpos( $slug, 'sealmark' ) ) {
				$found[] = $slug;
			}
		}
		if ( $found ) {
			$out[] = array( 'info', __( 'Other image or speed plugins', 'sealmark' ), __( 'A caching or image-compression plugin seems to be active. If a watermark does not show, clear its cache. If it makes WebP or AVIF copies, make those copies again after watermarking.', 'sealmark' ) );
		}
		return $out;
	}

	/**
	 * Whether visitors are blocked from the originals folder: true, false, or
	 * null when it cannot be checked. A small probe file is requested from
	 * this same site (no other site is contacted), and the answer is kept a day.
	 *
	 * @param string $path Folder path.
	 * @return bool|null
	 */
	private static function folder_blocked( $path ) {
		$cached = get_transient( 'sealmark_folder_blocked' );
		if ( in_array( $cached, array( 'yes', 'no' ), true ) ) {
			return 'yes' === $cached;
		}
		if ( 'unknown' === $cached ) {
			return null;
		}
		$name  = 'sealmark-probe.txt';
		$token = 'sealmark-probe-' . wp_generate_password( 12, false, false );
		$up    = wp_get_upload_dir();
		$base  = wp_normalize_path( untrailingslashit( $up['basedir'] ) );
		$rel   = substr( wp_normalize_path( $path ), strlen( $base ) + 1 );
		if ( false === file_put_contents( $path . '/' . $name, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return null;
		}
		$response = wp_remote_get(
			trailingslashit( $up['baseurl'] ) . $rel . '/' . $name,
			array(
				'timeout'   => 4,
				'sslverify' => false,
			)
		);
		wp_delete_file( $path . '/' . $name );
		if ( is_wp_error( $response ) ) {
			set_transient( 'sealmark_folder_blocked', 'unknown', HOUR_IN_SECONDS );
			return null;
		}
		$served = 200 === (int) wp_remote_retrieve_response_code( $response ) && false !== strpos( wp_remote_retrieve_body( $response ), $token );
		set_transient( 'sealmark_folder_blocked', $served ? 'no' : 'yes', DAY_IN_SECONDS );
		return ! $served;
	}

	/**
	 * The Status tab.
	 */
	public static function render() {
		$icons = array(
			'ok'   => array( 'yes-alt', __( 'Good', 'sealmark' ) ),
			'warn' => array( 'warning', __( 'Needs attention', 'sealmark' ) ),
			'fail' => array( 'dismiss', __( 'Problem', 'sealmark' ) ),
			'info' => array( 'info', __( 'Information', 'sealmark' ) ),
		);
		?>
		<div class="sealmark-status" data-nonce="<?php echo esc_attr( wp_create_nonce( 'sealmark_selftest' ) ); ?>">
			<h2><?php esc_html_e( 'Test it now', 'sealmark' ); ?></h2>
			<p class="sealmark-intro"><?php esc_html_e( 'Runs every step on a test picture, exactly as for a real upload: safe copy, watermark, check, undo. No image of yours is touched and nothing is left behind.', 'sealmark' ); ?></p>
			<p><button type="button" class="button button-primary" data-sealmark-selftest><?php esc_html_e( 'Test it now', 'sealmark' ); ?></button></p>
			<div class="sealmark-selftest" aria-live="polite" hidden>
				<ol class="sealmark-steps"></ol>
				<img class="sealmark-selftest-img" alt="<?php esc_attr_e( 'The test picture with your watermarks', 'sealmark' ); ?>" hidden>
			</div>

			<h2><?php esc_html_e( 'Server check', 'sealmark' ); ?></h2>
			<table class="widefat striped sealmark-checks">
				<tbody>
				<?php foreach ( self::checks() as $c ) : ?>
					<tr class="sealmark-check-<?php echo esc_attr( $c[0] ); ?>">
						<td class="sealmark-check-icon"><span class="dashicons dashicons-<?php echo esc_attr( $icons[ $c[0] ][0] ); ?>" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $icons[ $c[0] ][1] ); ?></span></td>
						<th scope="row"><?php echo esc_html( $c[1] ); ?></th>
						<td><?php echo esc_html( $c[2] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Self-test: every step on a generated picture inside the uploads folder.
	 */
	public static function ajax_selftest() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'sealmark_selftest', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sealmark' ) ), 403 );
		}
		wp_send_json_success( self::selftest() );
	}

	/**
	 * Run the self-test.
	 *
	 * @return array steps (ok, text), image (data URL or ''), passed.
	 */
	public static function selftest() {
		$steps = array();
		$image = '';
		$add   = static function ( $ok, $text ) use ( &$steps ) {
			$steps[] = array(
				'ok'   => (bool) $ok,
				'text' => $text,
			);
			return (bool) $ok;
		};

		if ( ! $add( Sealmark_Engine_GD::is_available(), __( 'Image library (GD) is installed.', 'sealmark' ) ) ) {
			return array( 'steps' => $steps, 'image' => '', 'passed' => false );
		}

		$settings = Sealmark_Settings::get();
		$enabled  = array_values(
			array_filter(
				$settings['watermarks'],
				static function ( $wm ) {
					return $wm['enabled'];
				}
			)
		);
		$stamps   = Sealmark_Settings::to_stamps( $enabled, $problems );
		if ( ! $stamps ) {
			$add( true, __( 'No watermark is switched on, so a test label is used.', 'sealmark' ) );
			$stamps = Sealmark_Settings::to_stamps( array( Sealmark_Settings::sanitize_watermark( array( 'text' => 'Sealmark test' ) ) ) );
		} elseif ( $problems ) {
			$add( false, reset( $problems ) );
		}

		$processor = new Sealmark_Processor();
		$folder    = $processor->backup_folder();
		// Both test files stay inside Sealmark's own folder, uploads/sealmark.
		$name      = 'selftest-' . strtolower( wp_generate_password( 8, false, false ) ) . '.jpg';
		$live      = Sealmark_Processor::plugin_folder() . '/' . $name;
		$copy      = $folder['path'] . '/' . $name;

		$im = imagecreatetruecolor( 900, 600 );
		for ( $y = 0; $y < 600; $y++ ) {
			$c = $y < 370 ? imagecolorallocate( $im, (int) ( 245 - $y / 6 ), (int) ( 245 - $y / 10 ), 252 ) : imagecolorallocate( $im, 35, (int) ( 90 - ( $y - 370 ) / 8 ), 40 );
			imageline( $im, 0, $y, 900, $y, $c );
		}
		$written = imagejpeg( $im, $live, 85 );
		imagedestroy( $im );
		if ( ! $add( $written && is_file( $live ), __( 'A test picture can be saved in the uploads folder.', 'sealmark' ) ) ) {
			return array( 'steps' => $steps, 'image' => '', 'passed' => false );
		}

		$sha    = sha1_file( $live );
		$copied = @copy( $live, $copy ) && sha1_file( $copy ) === $sha; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $add( $copied, __( 'A safe copy of the original is saved and checked.', 'sealmark' ) ) ) {
			$engine = new Sealmark_Engine_GD();
			$result = $engine->apply( $copy, $live, $stamps, array( 'jpeg_quality' => 85 ) );
			clearstatcache( true, $live );
			$changed = $result->ok && sha1_file( $live ) !== $sha;
			/* translators: %d: number of watermarks. */
			$add( $changed, $result->ok ? sprintf( _n( '%d watermark is drawn on the picture.', '%d watermarks are drawn on the picture.', count( $stamps ), 'sealmark' ), count( $stamps ) ) : $result->message );
			if ( $changed ) {
				$bytes = file_get_contents( $live ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
				$image = false === $bytes ? '' : 'data:image/jpeg;base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Image data for an <img>.
			}
			$restored = @copy( $copy, $live ) && sha1_file( $live ) === $sha; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$add( $restored, __( 'Undo works: the original is back, identical to before.', 'sealmark' ) );
		}
		wp_delete_file( $live );
		wp_delete_file( $copy );
		$add( ! is_file( $live ) && ! is_file( $copy ), __( 'The test files are deleted.', 'sealmark' ) );

		$passed = ! in_array( false, wp_list_pluck( $steps, 'ok' ), true );
		if ( $passed ) {
			$add( true, __( 'Everything works. If a watermark does not show on your site, reload the page with Ctrl+F5 and clear any caching plugin: they may show old copies for a while.', 'sealmark' ) );
		}
		return array(
			'steps'  => $steps,
			'image'  => $image,
			'passed' => $passed,
		);
	}
}
