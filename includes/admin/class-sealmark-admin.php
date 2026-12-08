<?php
/**
 * The settings screen: Media > Sealmark.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
final class Sealmark_Admin {

	const SLUG = 'sealmark';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_sealmark_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'wp_ajax_sealmark_preview', array( __CLASS__, 'handle_preview' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SEALMARK_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the screen under Media.
	 */
	public static function menu() {
		self::$hook = add_media_page(
			__( 'Sealmark watermarks', 'sealmark' ),
			__( 'Sealmark', 'sealmark' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'sealmark' ) . '</a>' );
		return $links;
	}

	/**
	 * Screen URL.
	 *
	 * @param string $tab  Tab id.
	 * @param array  $args More query arguments.
	 * @return string
	 */
	public static function url( $tab = 'watermarks', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'upload.php' ) );
	}

	/**
	 * Tabs: id => label.
	 *
	 * @return array
	 */
	private static function tabs() {
		return array(
			'watermarks' => __( 'Watermarks', 'sealmark' ),
			'images'     => __( 'Images and quality', 'sealmark' ),
			'ownership'  => __( 'Ownership details', 'sealmark' ),
			'bulk'       => __( 'Existing images', 'sealmark' ),
			'status'     => __( 'Status', 'sealmark' ),
		);
	}

	/**
	 * Load the screen's CSS and JavaScript.
	 *
	 * @param string $hook Current screen.
	 */
	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'sealmark-admin', plugins_url( 'assets/admin.css', SEALMARK_FILE ), array(), SEALMARK_VERSION );
		wp_enqueue_script( 'sealmark-admin', plugins_url( 'assets/admin.js', SEALMARK_FILE ), array( 'jquery' ), SEALMARK_VERSION, true );
		wp_enqueue_script( 'sealmark-admin-tools', plugins_url( 'assets/admin-tools.js', SEALMARK_FILE ), array( 'jquery', 'sealmark-admin' ), SEALMARK_VERSION, true );
		wp_localize_script(
			'sealmark-admin',
			'sealmarkAdmin',
			array(
				'presets'  => Sealmark_Settings::presets(),
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'sealmark_preview' ),
				'max'      => Sealmark_Settings::MAX_WATERMARKS,
				'text'     => array(
					'chooseLogo'  => __( 'Choose a logo', 'sealmark' ),
					'useLogo'     => __( 'Use this logo', 'sealmark' ),
					'confirmDel'  => __( 'Delete this watermark? Images already watermarked are not changed.', 'sealmark' ),
					'tooMany'     => __( 'You have reached the largest number of watermarks.', 'sealmark' ),
					'notPng'      => __( 'Tip: a PNG logo with a transparent background looks best.', 'sealmark' ),
					'unsaved'     => __( 'You have unsaved changes.', 'sealmark' ),
					'choosePhoto' => __( 'Choose a photo for the preview', 'sealmark' ),
					'usePhoto'    => __( 'Preview on this photo', 'sealmark' ),
					'previewFail' => __( 'The preview could not be made.', 'sealmark' ),
					'jobApply'    => __( 'Adding watermarks', 'sealmark' ),
					'jobRemove'   => __( 'Removing watermarks', 'sealmark' ),
					'jobDone'     => __( 'Finished', 'sealmark' ),
					'jobPaused'   => __( 'Paused. You can continue later, even after closing this page.', 'sealmark' ),
					'jobWaiting'  => __( 'An unfinished job is waiting.', 'sealmark' ),
					/* translators: 1: images handled so far, 2: total images. */
					'jobCount'    => __( '%1$s of %2$s images', 'sealmark' ),
					/* translators: 1: changed, 2: skipped, 3: need attention. */
					'jobCounts'   => __( 'Done: %1$s. Skipped: %2$s. Need attention: %3$s.', 'sealmark' ),
					'jobNone'     => __( 'There are no images to handle.', 'sealmark' ),
					'confirmAll'  => __( 'Add your watermarks to every image in the Media Library? Safe copies of the originals are kept, so this can be undone.', 'sealmark' ),
					'confirmRem'  => __( 'Remove Sealmark watermarks from every image and put the originals back?', 'sealmark' ),
					'jobNetwork'  => __( 'The connection was lost. The job is paused; press Continue to go on.', 'sealmark' ),
					'testFail'    => __( 'The test could not run. Reload the page and try again.', 'sealmark' ),
				),
			)
		);
	}

	/**
	 * Save one tab of the form.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'sealmark' ), 403 );
		}
		check_admin_referer( 'sealmark_save' );

		$tab = isset( $_POST['sealmark_tab'] ) ? sanitize_key( wp_unslash( $_POST['sealmark_tab'] ) ) : '';
		// Each value is checked by Sealmark_Settings::sanitize() below.
		$raw      = isset( $_POST['sealmark'] ) && is_array( $_POST['sealmark'] ) ? wp_unslash( $_POST['sealmark'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$settings = Sealmark_Settings::get();

		switch ( $tab ) {
			case 'watermarks':
				$list = isset( $raw['watermarks'] ) && is_array( $raw['watermarks'] ) ? array_values( $raw['watermarks'] ) : array();
				foreach ( $list as $i => $wm ) {
					if ( is_array( $wm ) ) {
						// Unticked checkboxes are not sent by the browser.
						$list[ $i ]['enabled'] = ! empty( $wm['enabled'] );
						$list[ $i ]['auto']    = ! empty( $wm['auto'] );
					}
				}
				$settings['watermarks'] = $list;
				break;
			case 'images':
				$settings['sizes']     = isset( $raw['sizes'] ) && is_array( $raw['sizes'] ) ? $raw['sizes'] : array();
				$settings['min_width'] = isset( $raw['min_width'] ) ? $raw['min_width'] : 0;
				$settings['quality']   = isset( $raw['quality_mode'] ) && 'fixed' === $raw['quality_mode'] && isset( $raw['quality'] ) ? $raw['quality'] : 'keep';
				$settings['keep_exif'] = ! empty( $raw['keep_exif'] );
				$settings['delete_originals'] = ! empty( $raw['delete_originals'] );
				break;
			case 'ownership':
				$settings['ownership'] = isset( $raw['ownership'] ) && is_array( $raw['ownership'] ) ? $raw['ownership'] : array();
				break;
			default:
				$tab = 'watermarks';
		}
		Sealmark_Settings::save( $settings );
		wp_safe_redirect( self::url( $tab, array( 'saved' => 1 ) ) );
		exit;
	}

	/**
	 * Draw the current (unsaved) watermarks on a sample or chosen photo.
	 * Sends back a small JPEG as a data URL. Nothing is stored.
	 */
	public static function handle_preview() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'sealmark_preview', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sealmark' ) ), 403 );
		}
		// Each watermark is checked by Sealmark_Settings::sanitize_watermark().
		$raw  = isset( $_POST['sealmark']['watermarks'] ) && is_array( $_POST['sealmark']['watermarks'] ) ? wp_unslash( $_POST['sealmark']['watermarks'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$list = array();
		foreach ( array_slice( array_values( $raw ), 0, Sealmark_Settings::MAX_WATERMARKS ) as $wm ) {
			if ( is_array( $wm ) ) {
				$wm['enabled'] = ! empty( $wm['enabled'] );
				$clean         = Sealmark_Settings::sanitize_watermark( $wm );
				if ( $clean && $clean['enabled'] ) {
					$list[] = $clean;
				}
			}
		}
		$photo = isset( $_POST['photo'] ) ? absint( $_POST['photo'] ) : 0;

		$temp = wp_tempnam( 'sealmark-preview' );
		$made = self::preview_source( $photo, $temp );
		if ( true !== $made ) {
			wp_delete_file( $temp );
			wp_send_json_error( array( 'message' => $made ) );
		}

		$message = '';
		if ( $list ) {
			$stamps = Sealmark_Settings::to_stamps( $list, $problems );
			if ( $problems ) {
				$message = reset( $problems );
			}
			if ( $stamps ) {
				$engine = new Sealmark_Engine_GD();
				$result = $engine->apply( $temp, $temp, $stamps, array( 'jpeg_quality' => 85 ) );
				if ( ! $result->ok ) {
					$message = $result->message;
				}
			}
		} else {
			$message = __( 'No watermark is switched on.', 'sealmark' );
		}
		$bytes = file_get_contents( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
		wp_delete_file( $temp );
		if ( false === $bytes ) {
			wp_send_json_error( array( 'message' => __( 'The preview could not be made.', 'sealmark' ) ) );
		}
		wp_send_json_success(
			array(
				'image'   => 'data:image/jpeg;base64,' . base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Image data for an <img>.
				'message' => $message,
			)
		);
	}

	/**
	 * Write the preview photo (900 pixels wide at most) to a temp JPEG.
	 *
	 * @param int    $photo Attachment id, or 0 for the built-in sample.
	 * @param string $temp  Temp file.
	 * @return true|string True, or a reason.
	 */
	private static function preview_source( $photo, $temp ) {
		if ( $photo && wp_attachment_is_image( $photo ) && current_user_can( 'edit_post', $photo ) ) {
			// Use the clean copy when the photo already has a watermark.
			$processor = new Sealmark_Processor();
			$record    = $processor->record( $photo );
			$file      = get_attached_file( $photo );
			$rel       = $file ? _wp_relative_upload_path( $file ) : '';
			if ( $rel && isset( $record['files'][ $rel ] ) ) {
				$folder = $processor->backup_folder();
				$file   = $folder['path'] . '/' . $record['files'][ $rel ]['backup'];
			}
			$editor = $file ? wp_get_image_editor( $file ) : new WP_Error( 'missing' );
			if ( is_wp_error( $editor ) ) {
				return __( 'This photo could not be opened for the preview.', 'sealmark' );
			}
			$editor->resize( 900, 900 );
			$editor->set_quality( 90 );
			$saved = $editor->save( $temp . '.jpg', 'image/jpeg' );
			if ( is_wp_error( $saved ) || ! Sealmark_Files::move( $saved['path'], $temp ) ) {
				return __( 'This photo could not be opened for the preview.', 'sealmark' );
			}
			return true;
		}

		// Built-in sample: light sky above, dark ground below, so you can see
		// how a watermark reads on both.
		$w  = 900;
		$h  = 600;
		$im = imagecreatetruecolor( $w, $h );
		for ( $y = 0; $y < $h; $y++ ) {
			$t = $y / $h;
			if ( $t < 0.62 ) {
				$c = imagecolorallocate( $im, (int) ( 150 + 95 * ( 1 - $t ) ), (int) ( 190 + 55 * ( 1 - $t ) ), 252 );
			} else {
				$c = imagecolorallocate( $im, (int) ( 40 - 20 * $t ), (int) ( 95 - 50 * $t ), (int) ( 45 - 20 * $t ) );
			}
			imageline( $im, 0, $y, $w, $y, $c );
		}
		imagefilledellipse( $im, 650, 150, 110, 110, imagecolorallocate( $im, 255, 244, 190 ) );
		imagefilledpolygon( $im, array( 0, 372, 180, 230, 360, 372 ), imagecolorallocate( $im, 70, 90, 110 ) );
		imagefilledpolygon( $im, array( 260, 372, 470, 200, 700, 372 ), imagecolorallocate( $im, 90, 110, 130 ) );
		$ok = imagejpeg( $im, $temp, 90 );
		imagedestroy( $im );
		return $ok ? true : __( 'The preview could not be made.', 'sealmark' );
	}

	/**
	 * Draw the screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = self::tabs();
		// Only reads which tab to show.
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'watermarks'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab      = isset( $tabs[ $tab ] ) ? $tab : 'watermarks';
		$settings = Sealmark_Settings::get();
		?>
		<div class="wrap sealmark-wrap">
			<h1><?php esc_html_e( 'Sealmark watermarks', 'sealmark' ); ?></h1>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'sealmark' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! Sealmark_Engine_GD::is_available() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'This server does not have the GD image library, so Sealmark cannot add watermarks. Ask your web host to enable "PHP GD".', 'sealmark' ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'bulk' === $tab ) {
				Sealmark_Bulk::render();
				echo '</div>';
				return;
			}
			if ( 'status' === $tab ) {
				Sealmark_Status::render();
				echo '</div>';
				return;
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sealmark-form">
				<input type="hidden" name="action" value="sealmark_save">
				<input type="hidden" name="sealmark_tab" value="<?php echo esc_attr( $tab ); ?>">
				<?php wp_nonce_field( 'sealmark_save' ); ?>
				<?php
				switch ( $tab ) {
					case 'images':
						self::render_images( $settings );
						break;
					case 'ownership':
						self::render_ownership( $settings );
						break;
					default:
						self::render_watermarks( $settings );
				}
				submit_button( __( 'Save changes', 'sealmark' ) );
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Watermarks tab.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_watermarks( array $settings ) {
		?>
		<p class="sealmark-intro"><?php esc_html_e( 'Create one or more watermarks. They are drawn in this order, top first. Tick "Add to new uploads" for the ones that should be added automatically.', 'sealmark' ); ?></p>

		<div class="sealmark-add">
			<button type="button" class="button button-primary" data-sealmark-add="text"><?php esc_html_e( 'Add text watermark', 'sealmark' ); ?></button>
			<button type="button" class="button button-primary" data-sealmark-add="image"><?php esc_html_e( 'Add logo watermark', 'sealmark' ); ?></button>
			<span class="sealmark-presets">
				<span class="sealmark-presets-label"><?php esc_html_e( 'Ready-made labels:', 'sealmark' ); ?></span>
				<?php foreach ( Sealmark_Settings::presets() as $id => $preset ) : ?>
					<button type="button" class="button" data-sealmark-preset="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( Sealmark_Settings::expand_text( $preset['text'] ) ); ?></button>
				<?php endforeach; ?>
			</span>
		</div>

		<div class="sealmark-preview">
			<div class="sealmark-preview-head">
				<strong><?php esc_html_e( 'Preview', 'sealmark' ); ?></strong>
				<span class="sealmark-preview-note"><?php esc_html_e( 'Only a preview: no image is changed.', 'sealmark' ); ?></span>
				<button type="button" class="button button-small" data-sealmark-preview-photo><?php esc_html_e( 'Use one of my photos', 'sealmark' ); ?></button>
				<button type="button" class="button button-small" data-sealmark-preview-sample hidden><?php esc_html_e( 'Back to the sample photo', 'sealmark' ); ?></button>
			</div>
			<div class="sealmark-preview-frame" aria-live="polite">
				<img class="sealmark-preview-img" alt="<?php esc_attr_e( 'Preview of the watermarks', 'sealmark' ); ?>" hidden>
				<p class="sealmark-preview-msg"></p>
			</div>
		</div>

		<div class="sealmark-list" data-next-index="<?php echo esc_attr( (string) count( $settings['watermarks'] ) ); ?>">
			<?php
			foreach ( $settings['watermarks'] as $i => $wm ) {
				self::render_card( (string) $i, $wm );
			}
			?>
		</div>
		<p class="sealmark-empty"<?php echo $settings['watermarks'] ? ' hidden' : ''; ?>><?php esc_html_e( 'No watermark yet. Use the buttons above to add one.', 'sealmark' ); ?></p>

		<template id="sealmark-card-template">
			<?php self::render_card( '__i__', Sealmark_Settings::watermark_defaults() ); ?>
		</template>

		<p class="description"><?php esc_html_e( 'In the text you can write {year} for the current year and {site} for your site name.', 'sealmark' ); ?></p>
		<p class="description"><?php esc_html_e( 'Labels such as "AI-generated" help you inform visitors. Sealmark does not make a site legally compliant by itself.', 'sealmark' ); ?></p>
		<?php
	}

	/**
	 * One watermark card.
	 *
	 * @param string $i  Index in the form.
	 * @param array  $wm Watermark.
	 */
	private static function render_card( $i, array $wm ) {
		$n         = 'sealmark[watermarks][' . $i . ']';
		$id        = 'sealmark-' . $i . '-';
		$logo_html = '';
		if ( 'image' === $wm['type'] && $wm['logo_id'] ) {
			$logo_html = wp_get_attachment_image( $wm['logo_id'], 'medium', false, array( 'class' => 'sealmark-logo-img' ) );
		}
		$positions = array(
			'top-left'      => __( 'Top left', 'sealmark' ),
			'top-center'    => __( 'Top centre', 'sealmark' ),
			'top-right'     => __( 'Top right', 'sealmark' ),
			'middle-left'   => __( 'Middle left', 'sealmark' ),
			'center'        => __( 'Centre', 'sealmark' ),
			'middle-right'  => __( 'Middle right', 'sealmark' ),
			'bottom-left'   => __( 'Bottom left', 'sealmark' ),
			'bottom-center' => __( 'Bottom centre', 'sealmark' ),
			'bottom-right'  => __( 'Bottom right', 'sealmark' ),
		);
		$is_auto   = 'auto' === $wm['color'];
		?>
		<div class="sealmark-card" data-type="<?php echo esc_attr( $wm['type'] ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[id]" value="<?php echo esc_attr( $wm['id'] ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[type]" value="<?php echo esc_attr( $wm['type'] ); ?>" class="sealmark-type">

			<div class="sealmark-card-head">
				<span class="sealmark-badge"><span class="sealmark-only-text"><?php esc_html_e( 'Text', 'sealmark' ); ?></span><span class="sealmark-only-image"><?php esc_html_e( 'Logo', 'sealmark' ); ?></span></span>
				<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>name"><?php esc_html_e( 'Name', 'sealmark' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $id ); ?>name" class="sealmark-name" name="<?php echo esc_attr( $n ); ?>[name]" value="<?php echo esc_attr( $wm['name'] ); ?>" placeholder="<?php esc_attr_e( 'Name (only for you)', 'sealmark' ); ?>" maxlength="80">
				<label class="sealmark-toggle"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[enabled]" value="1" <?php checked( $wm['enabled'] ); ?>> <?php esc_html_e( 'On', 'sealmark' ); ?></label>
				<label class="sealmark-toggle"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[auto]" value="1" <?php checked( $wm['auto'] ); ?>> <?php esc_html_e( 'Add to new uploads', 'sealmark' ); ?></label>
				<span class="sealmark-card-tools">
					<button type="button" class="button-link" data-sealmark-move="up" aria-label="<?php esc_attr_e( 'Move up', 'sealmark' ); ?>">&uarr;</button>
					<button type="button" class="button-link" data-sealmark-move="down" aria-label="<?php esc_attr_e( 'Move down', 'sealmark' ); ?>">&darr;</button>
					<button type="button" class="button-link sealmark-delete" data-sealmark-delete><?php esc_html_e( 'Delete', 'sealmark' ); ?></button>
				</span>
			</div>

			<div class="sealmark-grid">
				<div class="sealmark-field sealmark-only-text sealmark-wide">
					<label for="<?php echo esc_attr( $id ); ?>text"><?php esc_html_e( 'Text', 'sealmark' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $id ); ?>text" class="regular-text sealmark-text" name="<?php echo esc_attr( $n ); ?>[text]" value="<?php echo esc_attr( $wm['text'] ); ?>" maxlength="200" placeholder="<?php esc_attr_e( '© {year} Your name', 'sealmark' ); ?>">
				</div>
				<div class="sealmark-field sealmark-only-image sealmark-wide">
					<span class="sealmark-label"><?php esc_html_e( 'Logo', 'sealmark' ); ?></span>
					<input type="hidden" class="sealmark-logo-id" name="<?php echo esc_attr( $n ); ?>[logo_id]" value="<?php echo esc_attr( (string) $wm['logo_id'] ); ?>">
					<span class="sealmark-logo-preview"><?php echo $logo_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by wp_get_attachment_image(). ?></span>
					<button type="button" class="button" data-sealmark-logo><?php esc_html_e( 'Choose logo', 'sealmark' ); ?></button>
				</div>

				<div class="sealmark-field sealmark-only-text">
					<label for="<?php echo esc_attr( $id ); ?>font"><?php esc_html_e( 'Font', 'sealmark' ); ?></label>
					<select id="<?php echo esc_attr( $id ); ?>font" name="<?php echo esc_attr( $n ); ?>[font]">
						<?php foreach ( Sealmark_Fonts::all() as $fid => $font ) : ?>
							<option value="<?php echo esc_attr( $fid ); ?>" <?php selected( $wm['font'], $fid ); ?>><?php echo esc_html( $font['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="sealmark-field sealmark-only-text">
					<span class="sealmark-label"><?php esc_html_e( 'Colour', 'sealmark' ); ?></span>
					<label><input type="radio" class="sealmark-color-mode" name="<?php echo esc_attr( $id ); ?>color-mode" value="auto" <?php checked( $is_auto ); ?>> <?php esc_html_e( 'Automatic (light or dark, to stand out)', 'sealmark' ); ?></label><br>
					<label><input type="radio" class="sealmark-color-mode" name="<?php echo esc_attr( $id ); ?>color-mode" value="fixed" <?php checked( ! $is_auto ); ?>> <?php esc_html_e( 'This colour:', 'sealmark' ); ?></label>
					<input type="color" class="sealmark-color-pick" value="<?php echo esc_attr( $is_auto ? '#ffffff' : $wm['color'] ); ?>" aria-label="<?php esc_attr_e( 'Text colour', 'sealmark' ); ?>">
					<input type="hidden" class="sealmark-color" name="<?php echo esc_attr( $n ); ?>[color]" value="<?php echo esc_attr( $wm['color'] ); ?>">
				</div>
				<div class="sealmark-field sealmark-only-text">
					<label for="<?php echo esc_attr( $id ); ?>effect"><?php esc_html_e( 'Edge, so it stays readable', 'sealmark' ); ?></label>
					<select id="<?php echo esc_attr( $id ); ?>effect" name="<?php echo esc_attr( $n ); ?>[effect]">
						<option value="shadow" <?php selected( $wm['effect'], 'shadow' ); ?>><?php esc_html_e( 'Shadow', 'sealmark' ); ?></option>
						<option value="outline" <?php selected( $wm['effect'], 'outline' ); ?>><?php esc_html_e( 'Outline', 'sealmark' ); ?></option>
						<option value="none" <?php selected( $wm['effect'], 'none' ); ?>><?php esc_html_e( 'None', 'sealmark' ); ?></option>
					</select>
				</div>

				<div class="sealmark-field">
					<label for="<?php echo esc_attr( $id ); ?>position"><?php esc_html_e( 'Position', 'sealmark' ); ?></label>
					<select id="<?php echo esc_attr( $id ); ?>position" name="<?php echo esc_attr( $n ); ?>[position]">
						<?php foreach ( $positions as $pid => $plabel ) : ?>
							<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $wm['position'], $pid ); ?>><?php echo esc_html( $plabel ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<?php
				self::range( $n, $id, 'size', __( 'Width (% of the photo)', 'sealmark' ), $wm['size'], 1, 100, 1 );
				self::range( $n, $id, 'opacity', __( 'Visibility (%)', 'sealmark' ), $wm['opacity'], 0, 100, 5 );
				self::range( $n, $id, 'margin', __( 'Distance from the edge (%)', 'sealmark' ), $wm['margin'], 0, 50, 0.5 );
				?>
				<details class="sealmark-more sealmark-wide">
					<summary><?php esc_html_e( 'Fine adjustment', 'sealmark' ); ?></summary>
					<div class="sealmark-grid">
						<?php
						self::range( $n, $id, 'offset_x', __( 'Move right (+) or left (-) (%)', 'sealmark' ), $wm['offset_x'], -100, 100, 0.5 );
						self::range( $n, $id, 'offset_y', __( 'Move down (+) or up (-) (%)', 'sealmark' ), $wm['offset_y'], -100, 100, 0.5 );
						?>
						<div class="sealmark-only-text">
							<?php self::range( $n, $id, 'min_height', __( 'Smallest letter height on small images (pixels, 0 = off)', 'sealmark' ), $wm['min_height'], 0, 200, 1 ); ?>
						</div>
					</div>
				</details>
			</div>
		</div>
		<?php
	}

	/**
	 * A slider with its number box.
	 *
	 * @param string    $n     Field name prefix.
	 * @param string    $id    Id prefix.
	 * @param string    $key   Field key.
	 * @param string    $label Label.
	 * @param int|float $value Value.
	 * @param int|float $min   Minimum.
	 * @param int|float $max   Maximum.
	 * @param int|float $step  Step.
	 */
	private static function range( $n, $id, $key, $label, $value, $min, $max, $step ) {
		?>
		<div class="sealmark-field sealmark-range">
			<label for="<?php echo esc_attr( $id . $key ); ?>"><?php echo esc_html( $label ); ?></label>
			<span class="sealmark-range-row">
				<input type="range" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="<?php echo esc_attr( (string) $step ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" data-sealmark-sync aria-hidden="true" tabindex="-1">
				<input type="number" id="<?php echo esc_attr( $id . $key ); ?>" class="small-text" name="<?php echo esc_attr( $n . '[' . $key . ']' ); ?>" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="<?php echo esc_attr( (string) $step ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" data-sealmark-sync>
			</span>
		</div>
		<?php
	}

	/**
	 * Images and quality tab.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_images( array $settings ) {
		$sizes = array( 'full' => __( 'Original upload (full size)', 'sealmark' ) );
		$extra = function_exists( 'wp_get_registered_image_subsizes' ) ? wp_get_registered_image_subsizes() : array();
		foreach ( Sealmark_Settings::image_size_names() as $name ) {
			$w              = isset( $extra[ $name ]['width'] ) ? (int) $extra[ $name ]['width'] : 0;
			$h              = isset( $extra[ $name ]['height'] ) ? (int) $extra[ $name ]['height'] : 0;
			$sizes[ $name ] = sprintf( '%1$s (%2$s × %3$s)', $name, $w ? $w : '∞', $h ? $h : '∞' );
		}
		$fixed = 'keep' !== $settings['quality'];
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Image sizes to watermark', 'sealmark' ); ?></th>
				<td>
					<fieldset>
						<?php foreach ( $sizes as $name => $label ) : ?>
							<label><input type="checkbox" name="sealmark[sizes][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $settings['sizes'], true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'WordPress makes several copies of each upload. Small copies (such as thumbnail) are usually left without a watermark.', 'sealmark' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sealmark-min-width"><?php esc_html_e( 'Skip images narrower than', 'sealmark' ); ?></label></th>
				<td><input type="number" id="sealmark-min-width" class="small-text" name="sealmark[min_width]" min="0" max="10000" value="<?php echo esc_attr( (string) $settings['min_width'] ); ?>"> <?php esc_html_e( 'pixels', 'sealmark' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Photo quality', 'sealmark' ); ?></th>
				<td>
					<fieldset>
						<label><input type="radio" name="sealmark[quality_mode]" value="keep" <?php checked( ! $fixed ); ?>> <?php esc_html_e( 'Keep the quality of each photo (recommended)', 'sealmark' ); ?></label><br>
						<label><input type="radio" name="sealmark[quality_mode]" value="fixed" <?php checked( $fixed ); ?>> <?php esc_html_e( 'Use this quality:', 'sealmark' ); ?></label>
						<input type="number" class="small-text" name="sealmark[quality]" min="50" max="100" value="<?php echo esc_attr( (string) ( $fixed ? $settings['quality'] : 90 ) ); ?>" aria-label="<?php esc_attr_e( 'Quality from 50 to 100', 'sealmark' ); ?>">
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Camera details', 'sealmark' ); ?></th>
				<td>
					<label><input type="checkbox" name="sealmark[keep_exif]" value="1" <?php checked( $settings['keep_exif'] ); ?>> <?php esc_html_e( 'Keep camera details in JPEG photos', 'sealmark' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off by default: camera details can include the place where the photo was taken. The colour profile and ownership details are always kept.', 'sealmark' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'If you delete Sealmark', 'sealmark' ); ?></th>
				<td>
					<label><input type="checkbox" name="sealmark[delete_originals]" value="1" <?php checked( $settings['delete_originals'] ); ?>> <?php esc_html_e( 'Also delete the safe copies of the originals', 'sealmark' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off by default. Deleting Sealmark removes its settings. Your images keep their watermarks. While the safe copies are kept, you can install Sealmark again and remove the watermarks at any time. To get your clean images back first, use "Remove watermarks from all images" on the Existing images tab.', 'sealmark' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Ownership details tab.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_ownership( array $settings ) {
		$o = $settings['ownership'];
		?>
		<p class="sealmark-intro"><?php esc_html_e( 'These details are written inside JPEG files when a watermark is added. They stay in the file when the photo is copied, and some search engines show them next to the image.', 'sealmark' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Write ownership details', 'sealmark' ); ?></th>
				<td><label><input type="checkbox" name="sealmark[ownership][enabled]" value="1" <?php checked( $o['enabled'] ); ?>> <?php esc_html_e( 'On', 'sealmark' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="sealmark-creator"><?php esc_html_e( 'Creator', 'sealmark' ); ?></label></th>
				<td><input type="text" id="sealmark-creator" class="regular-text" name="sealmark[ownership][creator]" value="<?php echo esc_attr( $o['creator'] ); ?>" maxlength="200"></td>
			</tr>
			<tr>
				<th scope="row"><label for="sealmark-copyright"><?php esc_html_e( 'Copyright notice', 'sealmark' ); ?></label></th>
				<td><input type="text" id="sealmark-copyright" class="regular-text" name="sealmark[ownership][copyright]" value="<?php echo esc_attr( $o['copyright'] ); ?>" maxlength="300" placeholder="<?php esc_attr_e( '© 2026 Your name. All rights reserved.', 'sealmark' ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="sealmark-credit"><?php esc_html_e( 'Credit line', 'sealmark' ); ?></label></th>
				<td><input type="text" id="sealmark-credit" class="regular-text" name="sealmark[ownership][credit]" value="<?php echo esc_attr( $o['credit'] ); ?>" maxlength="200"></td>
			</tr>
			<tr>
				<th scope="row"><label for="sealmark-url"><?php esc_html_e( 'Licence or contact page', 'sealmark' ); ?></label></th>
				<td><input type="url" id="sealmark-url" class="regular-text" name="sealmark[ownership][url]" value="<?php echo esc_attr( $o['url'] ); ?>" placeholder="https://"></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Existing details', 'sealmark' ); ?></th>
				<td><label><input type="checkbox" name="sealmark[ownership][overwrite]" value="1" <?php checked( $o['overwrite'] ); ?>> <?php esc_html_e( 'Replace details a photo already has (otherwise they are kept)', 'sealmark' ); ?></label></td>
			</tr>
		</table>
		<?php
	}
}
