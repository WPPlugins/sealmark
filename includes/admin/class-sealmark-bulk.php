<?php
/**
 * Bulk add or remove watermarks, with progress.
 *
 * The job (list of images and results) is stored on the server, so closing
 * the page or losing the connection only pauses it: it continues from where
 * it stopped. Each step handles a few images within a few seconds, so slow
 * hosts do not time out. One failed image never stops the rest.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bulk jobs.
 */
final class Sealmark_Bulk {

	const META = 'sealmark_job';

	/** Seconds of work per step. */
	const STEP_SECONDS = 8;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_sealmark_job_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_sealmark_job_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_sealmark_job_cancel', array( __CLASS__, 'ajax_cancel' ) );
	}

	/**
	 * Create a job for the current user (replaces an older one).
	 *
	 * @param string $op  apply or remove.
	 * @param int[]  $ids Attachment ids.
	 * @return array Job.
	 */
	public static function start( $op, array $ids ) {
		$job = array(
			'op'       => 'remove' === $op ? 'remove' : 'apply',
			'ids'      => array_values( array_unique( array_map( 'absint', $ids ) ) ),
			'pos'      => 0,
			'counts'   => array(
				'done'    => 0,
				'skipped' => 0,
				'failed'  => 0,
			),
			'problems' => array(),
			'started'  => time(),
		);
		update_user_meta( get_current_user_id(), self::META, $job );
		return $job;
	}

	/**
	 * The current user's job, or null.
	 *
	 * @return array|null
	 */
	public static function current() {
		$job = get_user_meta( get_current_user_id(), self::META, true );
		return is_array( $job ) && isset( $job['ids'], $job['pos'] ) ? $job : null;
	}

	/**
	 * Every image in the Media Library (ids only).
	 *
	 * @return int[]
	 */
	public static function all_image_ids() {
		$q = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png', 'image/webp' ),
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		return array_map( 'intval', $q->posts );
	}

	/**
	 * Do part of the job.
	 *
	 * @param array $job Job.
	 * @return array Job after this step.
	 */
	public static function step( array $job ) {
		$processor = new Sealmark_Processor();
		$until     = microtime( true ) + self::STEP_SECONDS;
		$total     = count( $job['ids'] );
		while ( $job['pos'] < $total && microtime( true ) < $until ) {
			$id = (int) $job['ids'][ $job['pos'] ];
			// Mark the image as "in progress" first: if the server stops in the
			// middle of it, the next step skips it instead of trying forever.
			++$job['pos'];
			update_user_meta( get_current_user_id(), self::META, $job );
			try {
				if ( ! get_post( $id ) ) {
					$r = array(
						'state'  => 'skipped',
						'reason' => __( 'The image no longer exists.', 'sealmark' ),
					);
				} else {
					$r = 'remove' === $job['op'] ? $processor->remove( $id ) : $processor->apply( $id );
				}
			} catch ( Throwable $e ) {
				$r = array(
					'state'  => 'failed',
					'reason' => __( 'An unexpected error stopped this image.', 'sealmark' ),
				);
			}
			$state = $r['state'];
			if ( in_array( $state, array( 'watermarked', 'removed' ), true ) ) {
				++$job['counts']['done'];
			} elseif ( in_array( $state, array( 'skipped', 'none' ), true ) ) {
				++$job['counts']['skipped'];
			} else {
				++$job['counts']['failed'];
				if ( count( $job['problems'] ) < 200 ) {
					$job['problems'][] = array(
						'id'     => $id,
						'title'  => get_the_title( $id ),
						'reason' => (string) $r['reason'],
					);
				}
			}
		}
		update_user_meta( get_current_user_id(), self::META, $job );
		return $job;
	}

	/**
	 * Progress for the browser.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	public static function progress( array $job ) {
		$problems = array();
		foreach ( $job['problems'] as $p ) {
			$problems[] = array(
				'title'  => $p['title'] ? $p['title'] : '#' . $p['id'],
				'url'    => get_edit_post_link( $p['id'], 'raw' ),
				'reason' => $p['reason'],
			);
		}
		return array(
			'op'       => $job['op'],
			'total'    => count( $job['ids'] ),
			'pos'      => (int) $job['pos'],
			'counts'   => $job['counts'],
			'problems' => $problems,
			'finished' => $job['pos'] >= count( $job['ids'] ),
		);
	}

	/**
	 * Check permission and nonce for the AJAX calls.
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'sealmark_job', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sealmark' ) ), 403 );
		}
	}

	/**
	 * Start a job for all images.
	 */
	public static function ajax_start() {
		self::guard();
		$op  = isset( $_POST['op'] ) && 'remove' === $_POST['op'] ? 'remove' : 'apply'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		$ids = self::all_image_ids();
		if ( 'remove' === $op ) {
			// Only images Sealmark changed.
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) {
						return (bool) get_post_meta( $id, Sealmark_Processor::META, true );
					}
				)
			);
		}
		wp_send_json_success( self::progress( self::start( $op, $ids ) ) );
	}

	/**
	 * Continue the job.
	 */
	public static function ajax_step() {
		self::guard();
		$job = self::current();
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'There is no job to continue.', 'sealmark' ) ) );
		}
		wp_send_json_success( self::progress( self::step( $job ) ) );
	}

	/**
	 * Forget the job.
	 */
	public static function ajax_cancel() {
		self::guard();
		delete_user_meta( get_current_user_id(), self::META );
		wp_send_json_success();
	}

	/**
	 * The "Existing images" tab.
	 */
	public static function render() {
		$job      = self::current();
		$progress = $job ? self::progress( $job ) : null;
		$enabled  = array_filter(
			Sealmark_Settings::get()['watermarks'],
			static function ( $wm ) {
				return $wm['enabled'];
			}
		);
		?>
		<div class="sealmark-bulk" data-job="<?php echo esc_attr( wp_json_encode( $progress ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'sealmark_job' ) ); ?>">
			<p class="sealmark-intro"><?php esc_html_e( 'Add your watermarks to images that are already in the Media Library, or remove them. A safe copy of each original is kept, so everything can be undone.', 'sealmark' ); ?></p>
			<?php if ( ! $enabled ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'No watermark is switched on. Create one on the Watermarks tab first.', 'sealmark' ); ?></p></div>
			<?php endif; ?>

			<div class="sealmark-bulk-start">
				<button type="button" class="button button-primary" data-sealmark-job="apply" <?php disabled( ! $enabled ); ?>><?php esc_html_e( 'Add watermarks to all images', 'sealmark' ); ?></button>
				<button type="button" class="button" data-sealmark-job="remove"><?php esc_html_e( 'Remove watermarks from all images', 'sealmark' ); ?></button>
			</div>
			<p class="description"><?php esc_html_e( 'This uses every watermark that is switched on. To choose images one by one, open Media > Library in list view, tick the images and use the "Bulk actions" menu.', 'sealmark' ); ?></p>

			<div class="sealmark-job" hidden>
				<h2 class="sealmark-job-title"></h2>
				<div class="sealmark-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
				<p class="sealmark-job-count" aria-live="polite"></p>
				<p class="sealmark-job-actions">
					<button type="button" class="button button-primary" data-sealmark-continue hidden><?php esc_html_e( 'Continue', 'sealmark' ); ?></button>
					<button type="button" class="button" data-sealmark-pause hidden><?php esc_html_e( 'Pause', 'sealmark' ); ?></button>
					<button type="button" class="button-link" data-sealmark-cancel hidden><?php esc_html_e( 'Forget this job', 'sealmark' ); ?></button>
				</p>
				<div class="sealmark-problems" hidden>
					<h3><?php esc_html_e( 'Images that need your attention', 'sealmark' ); ?></h3>
					<ul></ul>
				</div>
			</div>
		</div>
		<?php
	}
}
