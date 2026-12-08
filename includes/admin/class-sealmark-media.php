<?php
/**
 * Media Library: status column, row links, bulk actions and the
 * "never watermark this image" switch.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Media Library integration.
 */
final class Sealmark_Media {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'manage_media_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'media_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_post_sealmark_one', array( __CLASS__, 'handle_one' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'fields' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save_fields' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Add the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$columns['sealmark'] = __( 'Watermark', 'sealmark' );
		return $columns;
	}

	/**
	 * Style for the column and the status, on the Media Library and the
	 * screens that show image details.
	 *
	 * @param string $hook Screen.
	 */
	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'upload.php', 'post.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'sealmark-media', plugins_url( 'assets/media.css', SEALMARK_FILE ), array(), SEALMARK_VERSION );
	}

	/**
	 * Column cell.
	 *
	 * @param string $column Column.
	 * @param int    $id     Attachment id.
	 */
	public static function column( $column, $id ) {
		if ( 'sealmark' !== $column ) {
			return;
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}
		echo self::status_html( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_html().
	}

	/**
	 * Status with its reason, as HTML.
	 *
	 * @param int $id Attachment id.
	 * @return string
	 */
	public static function status_html( $id ) {
		$processor = new Sealmark_Processor();
		$s         = $processor->status( $id );
		$html      = '<span class="sealmark-s-' . esc_attr( $s['state'] ) . '"><span class="sealmark-dot" aria-hidden="true"></span>' . esc_html( $s['label'] ) . '</span>';
		if ( '' !== $s['reason'] && in_array( $s['state'], array( 'partial', 'skipped', 'failed' ), true ) ) {
			$html .= '<span class="sealmark-why">' . esc_html( $s['reason'] ) . '</span>';
		}
		return $html;
	}

	/**
	 * Row links under each image.
	 *
	 * @param array   $actions Links.
	 * @param WP_Post $post    Attachment.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( ! current_user_can( 'manage_options' ) || ! wp_attachment_is_image( $post->ID ) ) {
			return $actions;
		}
		$processor = new Sealmark_Processor();
		$s         = $processor->status( $post->ID );
		if ( 'never' !== $s['state'] ) {
			$actions['sealmark_apply'] = '<a href="' . esc_url( self::one_url( 'apply', $post->ID ) ) . '">' . esc_html( $s['has'] ? __( 'Watermark again', 'sealmark' ) : __( 'Add watermark', 'sealmark' ) ) . '</a>';
		}
		if ( $s['has'] ) {
			$actions['sealmark_remove'] = '<a href="' . esc_url( self::one_url( 'remove', $post->ID ) ) . '">' . esc_html__( 'Remove watermark', 'sealmark' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Link for one image.
	 *
	 * @param string $op apply or remove.
	 * @param int    $id Attachment id.
	 * @return string
	 */
	private static function one_url( $op, $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'sealmark_one',
					'op'     => $op,
					'id'     => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'sealmark_one_' . $id
		);
	}

	/**
	 * Apply or remove for one image, then go back.
	 */
	public static function handle_one() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sealmark' ), 403 );
		}
		check_admin_referer( 'sealmark_one_' . $id );
		$op        = isset( $_GET['op'] ) && 'remove' === $_GET['op'] ? 'remove' : 'apply';
		$processor = new Sealmark_Processor();
		$result    = 'remove' === $op ? $processor->remove( $id ) : $processor->apply( $id );
		set_transient(
			'sealmark_notice_' . get_current_user_id(),
			array(
				'op'     => $op,
				'state'  => $result['state'],
				'reason' => isset( $result['reason'] ) ? $result['reason'] : '',
				'title'  => get_the_title( $id ),
			),
			60
		);
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'upload.php?mode=list' ) );
		exit;
	}

	/**
	 * Result message after a single action.
	 */
	public static function notice() {
		$key = 'sealmark_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( ! is_array( $n ) ) {
			return;
		}
		delete_transient( $key );
		$ok = in_array( $n['state'], array( 'watermarked', 'removed' ), true );
		if ( 'removed' === $n['state'] ) {
			/* translators: %s: image title. */
			$text = sprintf( __( 'Watermark removed from "%s". The original is back.', 'sealmark' ), $n['title'] );
		} elseif ( 'watermarked' === $n['state'] ) {
			/* translators: %s: image title. */
			$text = sprintf( __( 'Watermark added to "%s". If you still see the old image, reload the page (Ctrl+F5): browsers and caching plugins keep old copies for a while.', 'sealmark' ), $n['title'] );
		} else {
			/* translators: 1: image title, 2: reason. */
			$text = sprintf( __( '"%1$s": %2$s', 'sealmark' ), $n['title'], $n['reason'] );
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', $ok ? 'success' : 'warning', esc_html( $text ) );
	}

	/**
	 * Bulk actions in the list view.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( current_user_can( 'manage_options' ) ) {
			$actions['sealmark_apply']  = __( 'Add watermark', 'sealmark' );
			$actions['sealmark_remove'] = __( 'Remove watermark', 'sealmark' );
		}
		return $actions;
	}

	/**
	 * Start a bulk job for the selected images.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Selected ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'sealmark_apply', 'sealmark_remove' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return $redirect;
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ), 'wp_attachment_is_image' ) );
		Sealmark_Bulk::start( 'sealmark_apply' === $action ? 'apply' : 'remove', $ids );
		return Sealmark_Admin::url( 'bulk', array( 'run' => 1 ) );
	}

	/**
	 * Status and "never watermark" switch in the image details.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function fields( $fields, $post ) {
		if ( ! current_user_can( 'manage_options' ) || ! wp_attachment_is_image( $post->ID ) ) {
			return $fields;
		}
		$never = (bool) get_post_meta( $post->ID, Sealmark_Processor::SKIP, true );
		$name  = 'attachments[' . $post->ID . '][sealmark_never]';
		$fields['sealmark'] = array(
			'label' => __( 'Watermark', 'sealmark' ),
			'input' => 'html',
			'html'  => self::status_html( $post->ID )
				. '<br><input type="hidden" name="' . esc_attr( $name ) . '" value="0">'
				. '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $never, true, false ) . '> '
				. esc_html__( 'Never watermark this image', 'sealmark' ) . '</label>',
		);
		return $fields;
	}

	/**
	 * Save the switch.
	 *
	 * @param array $post       Post data.
	 * @param array $attachment Submitted fields.
	 * @return array
	 */
	public static function save_fields( $post, $attachment ) {
		if ( isset( $attachment['sealmark_never'] ) && current_user_can( 'manage_options' ) && ! empty( $post['ID'] ) ) {
			if ( '1' === (string) $attachment['sealmark_never'] ) {
				update_post_meta( (int) $post['ID'], Sealmark_Processor::SKIP, 1 );
			} else {
				delete_post_meta( (int) $post['ID'], Sealmark_Processor::SKIP );
			}
		}
		return $post;
	}
}
