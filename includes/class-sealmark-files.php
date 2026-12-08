<?php
/**
 * File helpers that use WordPress's own functions.
 *
 * The engine also runs in automatic tests without WordPress; only then are
 * plain PHP functions used.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * File helpers.
 */
final class Sealmark_Files {

	/**
	 * Delete a file.
	 *
	 * @param string $path File.
	 */
	public static function delete( $path ) {
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $path );
		} elseif ( is_file( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Only when WordPress is not loaded (automatic tests).
		}
	}

	/**
	 * Whether a folder or file can be written to.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function writable( $path ) {
		if ( function_exists( 'wp_is_writable' ) ) {
			return wp_is_writable( $path );
		}
		return is_writable( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Only when WordPress is not loaded (automatic tests).
	}

	/**
	 * Move a finished temporary file over its destination.
	 *
	 * Uses WP_Filesystem when it writes to disk directly. On hosts where
	 * WordPress would need FTP details, files in the uploads folder are
	 * still written by PHP itself (as WordPress does for uploads), so a
	 * plain rename is used there.
	 *
	 * @param string $from Temporary file.
	 * @param string $to   Destination.
	 * @return bool
	 */
	public static function move( $from, $to ) {
		$fs = self::filesystem();
		if ( $fs ) {
			return (bool) $fs->move( $from, $to, true );
		}
		if ( is_file( $to ) && '\\' === DIRECTORY_SEPARATOR ) {
			self::delete( $to ); // Windows cannot rename over an existing file.
		}
		return @rename( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Fallback when WP_Filesystem cannot write directly, or WordPress is not loaded.
	}

	/**
	 * Read the first bytes of a file.
	 *
	 * @param string $path   File.
	 * @param int    $length Number of bytes.
	 * @return string Empty when it cannot be read.
	 */
	public static function head( $path, $length ) {
		$bytes = @file_get_contents( $path, false, null, 0, max( 1, (int) $length ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, first bytes only.
		return is_string( $bytes ) ? $bytes : '';
	}

	/**
	 * WordPress's direct filesystem, or null.
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		if ( ! defined( 'WPINC' ) ) {
			return null;
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method() ) {
			return null;
		}
		if ( ! $wp_filesystem || 'direct' !== $wp_filesystem->method ) {
			if ( ! WP_Filesystem() ) {
				return null;
			}
		}
		return ( $wp_filesystem && 'direct' === $wp_filesystem->method ) ? $wp_filesystem : null;
	}

	/**
	 * Parse a URL the WordPress way when available.
	 *
	 * @param string $url       URL.
	 * @param int    $component PHP_URL_* constant.
	 * @return mixed
	 */
	public static function url_part( $url, $component ) {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url, $component );
		}
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Only when WordPress is not loaded (automatic tests).
	}
}
