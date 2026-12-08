<?php
/**
 * Plugins screen: before Sealmark is deactivated, offer to remove the
 * watermarks first, so nobody is left with watermarked images by surprise.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deactivate dialog.
 */
final class Sealmark_Plugins_Screen {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// "admin_footer" runs before the footer scripts, so the dialog exists when the script looks for it.
		add_action( 'admin_footer', array( __CLASS__, 'dialog' ) );
	}

	/**
	 * Number of images that have a Sealmark watermark.
	 *
	 * @return int
	 */
	public static function watermarked_count() {
		$q = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => Sealmark_Processor::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs only on the Plugins screen.
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		return (int) $q->found_posts;
	}

	/**
	 * Script for the dialog, only on the Plugins screen and only when needed.
	 *
	 * @param string $hook Screen.
	 */
	public static function assets( $hook ) {
		if ( 'plugins.php' !== $hook || ! current_user_can( 'manage_options' ) || ! self::watermarked_count() ) {
			return;
		}
		wp_enqueue_style( 'sealmark-deactivate', plugins_url( 'assets/deactivate.css', SEALMARK_FILE ), array(), SEALMARK_VERSION );
		wp_enqueue_script( 'sealmark-deactivate', plugins_url( 'assets/deactivate.js', SEALMARK_FILE ), array(), SEALMARK_VERSION, true );
		wp_localize_script( 'sealmark-deactivate', 'sealmarkDeactivate', array( 'plugin' => plugin_basename( SEALMARK_FILE ) ) );
	}

	/**
	 * The dialog (hidden until "Deactivate" is clicked).
	 */
	public static function dialog() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$count = self::watermarked_count();
		if ( ! $count ) {
			return;
		}
		?>
		<div id="sealmark-deactivate" class="sealmark-modal" role="dialog" aria-modal="true" aria-labelledby="sealmark-deactivate-title" hidden>
			<div class="sealmark-modal-box">
				<h2 id="sealmark-deactivate-title"><?php esc_html_e( 'Your images keep their watermarks', 'sealmark' ); ?></h2>
				<p>
					<?php
					/* translators: %d: number of images. */
					echo esc_html( sprintf( _n( '%d image has a watermark from Sealmark.', '%d images have a watermark from Sealmark.', $count, 'sealmark' ), $count ) );
					?>
					<?php esc_html_e( 'Turning Sealmark off does not remove them. To get your clean images back, remove the watermarks first.', 'sealmark' ); ?>
				</p>
				<p class="sealmark-modal-buttons">
					<a class="button button-primary" href="<?php echo esc_url( Sealmark_Admin::url( 'bulk' ) ); ?>"><?php esc_html_e( 'Remove watermarks first', 'sealmark' ); ?></a>
					<a class="button" data-sealmark-continue href="#"><?php esc_html_e( 'Turn off and keep the watermarks', 'sealmark' ); ?></a>
					<button type="button" class="button-link" data-sealmark-close><?php esc_html_e( 'Cancel', 'sealmark' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}
}
