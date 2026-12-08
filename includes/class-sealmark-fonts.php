<?php
/**
 * The fonts Sealmark ships for text watermarks.
 *
 * Settings store a font by its short id ("sans", "serif", "signature"),
 * never by file path, so moving the plugin folder never breaks a watermark.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Font list and lookup.
 */
final class Sealmark_Fonts {

	/**
	 * The default font id.
	 *
	 * @var string
	 */
	const DEFAULT_ID = 'sans';

	/**
	 * Available fonts: id => file name and label.
	 *
	 * @return array
	 */
	public static function all() {
		return array(
			'sans'      => array(
				'file'  => 'Lato-Bold.ttf',
				'label' => 'Lato Bold (clean, bold)',
			),
			'serif'     => array(
				'file'  => 'PTSerif-Regular.ttf',
				'label' => 'PT Serif (classic)',
			),
			'signature' => array(
				'file'  => 'DancingScript.ttf',
				'label' => 'Dancing Script (handwritten)',
			),
		);
	}

	/**
	 * Full path of a font file. Unknown ids fall back to the default font.
	 *
	 * @param string $id Font id.
	 * @return string
	 */
	public static function path( $id ) {
		$fonts = self::all();
		if ( ! isset( $fonts[ $id ] ) ) {
			$id = self::DEFAULT_ID;
		}
		return dirname( __DIR__ ) . '/assets/fonts/' . $fonts[ $id ]['file'];
	}
}
