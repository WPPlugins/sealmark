<?php
/**
 * WordPress events Sealmark reacts to (front end and admin).
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upload and delete hooks.
 */
final class Sealmark_Hooks {

	/**
	 * True while Sealmark itself is making image copies.
	 *
	 * @var bool
	 */
	private static $busy = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Runs after WordPress made all copies of a new upload, whatever the
		// upload route: Media Library, editor, mobile app or REST API.
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 9, 3 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Add the "new uploads" watermarks to a new image.
	 *
	 * @param array  $metadata Attachment metadata.
	 * @param int    $id       Attachment id.
	 * @param string $context  "create" for a new upload, "update" for an edit.
	 * @return array Unchanged metadata.
	 */
	public static function on_upload( $metadata, $id, $context = 'create' ) {
		if ( ! is_array( $metadata ) || self::$busy ) {
			return $metadata;
		}
		$processor = new Sealmark_Processor();

		// Copies made again for an image that already has a watermark (for
		// example by a "regenerate thumbnails" tool) were made from the
		// watermarked file. Rebuild them from the clean originals.
		$record = $processor->record( $id );
		if ( ! empty( $record['files'] ) ) {
			self::$busy = true;
			$processor->rebuild( $id, $metadata );
			self::$busy = false;
			return $metadata;
		}

		if ( 'create' !== $context ) {
			return $metadata;
		}
		$auto = array_values(
			array_filter(
				Sealmark_Settings::get()['watermarks'],
				static function ( $wm ) {
					return $wm['enabled'] && $wm['auto'];
				}
			)
		);
		if ( ! $auto ) {
			return $metadata;
		}
		/**
		 * Filters whether a new upload gets the automatic watermarks.
		 *
		 * @param bool $apply    True to watermark.
		 * @param int  $id       Attachment id.
		 * @param array $metadata Attachment metadata.
		 */
		if ( ! apply_filters( 'sealmark_watermark_upload', true, $id, $metadata ) ) {
			return $metadata;
		}
		$processor->apply( $id, $auto, $metadata );
		return $metadata;
	}

	/**
	 * Delete the saved originals of an image that is deleted.
	 *
	 * @param int $id Attachment id.
	 */
	public static function on_delete( $id ) {
		$processor = new Sealmark_Processor();
		$record    = $processor->record( $id );
		if ( empty( $record['files'] ) ) {
			return;
		}
		$folder = $processor->backup_folder();
		foreach ( $record['files'] as $entry ) {
			if ( ! empty( $entry['backup'] ) && false === strpos( $entry['backup'], '..' ) ) {
				wp_delete_file( $folder['path'] . '/' . $entry['backup'] );
			}
		}
	}
}
