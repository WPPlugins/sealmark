<?php
/**
 * Stored settings: the list of watermarks and the general options.
 *
 * Everything lives in one option, "sealmark_settings". Every value is checked
 * on save (sanitize()) and again on read (get()), so a damaged or hand-edited
 * option can never reach the engine unchecked.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings model.
 */
final class Sealmark_Settings {

	const OPTION = 'sealmark_settings';

	/**
	 * Most watermarks one site can keep.
	 */
	const MAX_WATERMARKS = 20;

	/**
	 * Default values for one watermark.
	 *
	 * @return array
	 */
	public static function watermark_defaults() {
		return array(
			'id'         => '',
			'name'       => '',
			'type'       => 'text',
			'enabled'    => true,
			'auto'       => false,
			'text'       => '',
			'font'       => Sealmark_Fonts::DEFAULT_ID,
			'color'      => 'auto',
			'effect'     => 'shadow',
			'logo_id'    => 0,
			'position'   => 'bottom-right',
			'size'       => 25,
			'opacity'    => 80,
			'margin'     => 2,
			'offset_x'   => 0,
			'offset_y'   => 0,
			'min_height' => 10,
		);
	}

	/**
	 * Default general options.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'version'    => 1,
			'watermarks' => array(),
			'sizes'      => array(), // Filled in sanitize(): every size except "thumbnail".
			'min_width'  => 300,
			'quality'    => 'keep',
			'keep_exif'  => false,
			'delete_originals' => false,
			'ownership'  => array(
				'enabled'   => false,
				'creator'   => '',
				'copyright' => '',
				'credit'    => '',
				'url'       => '',
				'overwrite' => false,
			),
		);
	}

	/**
	 * Ready-made labels offered as one-click presets.
	 *
	 * @return array id => watermark values.
	 */
	public static function presets() {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		return array(
			'ai-generated' => array(
				'name'     => __( 'AI-generated label', 'sealmark' ),
				'text'     => __( 'AI-generated', 'sealmark' ),
				'position' => 'bottom-left',
				'size'     => 18,
			),
			'ai-modified'  => array(
				'name'     => __( 'AI-modified label', 'sealmark' ),
				'text'     => __( 'AI-modified', 'sealmark' ),
				'position' => 'bottom-left',
				'size'     => 18,
			),
			'sample'       => array(
				'name'     => __( 'Sample label', 'sealmark' ),
				'text'     => __( 'SAMPLE', 'sealmark' ),
				'position' => 'center',
				'size'     => 50,
				'opacity'  => 40,
			),
			'copyright'    => array(
				'name' => __( 'Copyright line', 'sealmark' ),
				/* translators: %s: site name. "{year}" is replaced with the current year when the watermark is applied. */
				'text' => sprintf( __( '© {year} %s', 'sealmark' ), '' !== $site ? $site : __( 'Your name', 'sealmark' ) ),
				'size' => 30,
			),
		);
	}

	/**
	 * Current settings, always complete and valid.
	 *
	 * @return array
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Save settings (already sanitized or not: they are checked again).
	 *
	 * @param array $settings Settings.
	 * @return array The saved, clean settings.
	 */
	public static function save( array $settings ) {
		$clean = self::sanitize( $settings );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/**
	 * Check and complete a whole settings array.
	 *
	 * @param array $in Raw settings.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$def = self::defaults();
		$out = $def;

		$out['watermarks'] = array();
		$seen              = array();
		if ( isset( $in['watermarks'] ) && is_array( $in['watermarks'] ) ) {
			foreach ( $in['watermarks'] as $raw ) {
				if ( count( $out['watermarks'] ) >= self::MAX_WATERMARKS ) {
					break;
				}
				$wm = self::sanitize_watermark( $raw );
				if ( null === $wm ) {
					continue;
				}
				while ( isset( $seen[ $wm['id'] ] ) ) {
					$wm['id'] = self::new_id();
				}
				$seen[ $wm['id'] ]   = true;
				$out['watermarks'][] = $wm;
			}
		}

		$known = array_merge( array( 'full' ), self::image_size_names() );
		if ( isset( $in['sizes'] ) && is_array( $in['sizes'] ) ) {
			$out['sizes'] = array_values( array_intersect( $known, array_map( 'strval', $in['sizes'] ) ) );
		} else {
			// Default: every size except the small square thumbnail. Large sizes
			// (such as 1536x1536) are shown on big screens, so they must be included.
			$out['sizes'] = array_values( array_diff( $known, array( 'thumbnail' ) ) );
		}

		$out['min_width'] = isset( $in['min_width'] ) ? max( 0, min( 10000, (int) $in['min_width'] ) ) : $def['min_width'];

		if ( isset( $in['quality'] ) && 'keep' !== $in['quality'] && is_numeric( $in['quality'] ) ) {
			$out['quality'] = max( 50, min( 100, (int) $in['quality'] ) );
		}
		$out['keep_exif'] = ! empty( $in['keep_exif'] );
		$out['delete_originals'] = ! empty( $in['delete_originals'] );

		$own = isset( $in['ownership'] ) && is_array( $in['ownership'] ) ? $in['ownership'] : array();
		$out['ownership'] = array(
			'enabled'   => ! empty( $own['enabled'] ),
			'creator'   => self::line( $own, 'creator', 200 ),
			'copyright' => self::line( $own, 'copyright', 300 ),
			'credit'    => self::line( $own, 'credit', 200 ),
			'url'       => isset( $own['url'] ) ? esc_url_raw( trim( (string) $own['url'] ), array( 'http', 'https' ) ) : '',
			'overwrite' => ! empty( $own['overwrite'] ),
		);
		return $out;
	}

	/**
	 * Check one watermark. Returns null when it cannot be kept.
	 *
	 * @param mixed $raw Raw watermark.
	 * @return array|null
	 */
	public static function sanitize_watermark( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$d  = self::watermark_defaults();
		$wm = array();

		$wm['id']      = isset( $raw['id'] ) && preg_match( '/^[a-z0-9]{6,20}$/', (string) $raw['id'] ) ? (string) $raw['id'] : self::new_id();
		$wm['type']    = isset( $raw['type'] ) && 'image' === $raw['type'] ? 'image' : 'text';
		$wm['name']    = self::line( $raw, 'name', 80 );
		$wm['enabled'] = ! isset( $raw['enabled'] ) || ! empty( $raw['enabled'] );
		$wm['auto']    = ! empty( $raw['auto'] );

		$wm['text'] = self::line( $raw, 'text', 200 );
		$fonts      = Sealmark_Fonts::all();
		$wm['font'] = isset( $raw['font'] ) && isset( $fonts[ $raw['font'] ] ) ? (string) $raw['font'] : $d['font'];

		$color = isset( $raw['color'] ) ? strtolower( trim( (string) $raw['color'] ) ) : $d['color'];
		if ( 'auto' !== $color ) {
			$color = sanitize_hex_color( $color );
		}
		$wm['color'] = $color ? $color : $d['color'];

		$wm['effect']  = isset( $raw['effect'] ) && in_array( $raw['effect'], Sealmark_Engine_GD::EFFECTS, true ) ? (string) $raw['effect'] : $d['effect'];
		$wm['logo_id'] = isset( $raw['logo_id'] ) ? max( 0, (int) $raw['logo_id'] ) : 0;

		$wm['position'] = isset( $raw['position'] ) && in_array( $raw['position'], Sealmark_Engine_GD::POSITIONS, true ) ? (string) $raw['position'] : $d['position'];

		$wm['size']       = self::number( $raw, 'size', 1, 100, $d['size'] );
		$wm['opacity']    = self::number( $raw, 'opacity', 0, 100, $d['opacity'] );
		$wm['margin']     = self::number( $raw, 'margin', 0, 50, $d['margin'] );
		$wm['offset_x']   = self::number( $raw, 'offset_x', -100, 100, $d['offset_x'] );
		$wm['offset_y']   = self::number( $raw, 'offset_y', -100, 100, $d['offset_y'] );
		$wm['min_height'] = self::number( $raw, 'min_height', 0, 200, $d['min_height'] );

		if ( '' === $wm['name'] ) {
			$wm['name'] = 'text' === $wm['type'] ? ( '' !== $wm['text'] ? $wm['text'] : __( 'Text watermark', 'sealmark' ) ) : __( 'Logo watermark', 'sealmark' );
		}
		return $wm;
	}

	/**
	 * Turn stored watermarks into engine stamps.
	 *
	 * Watermarks that cannot be used (no text, missing logo file) are left out
	 * and reported in $problems, keyed by watermark id.
	 *
	 * @param array      $watermarks Watermarks from get().
	 * @param array|null $problems   Filled with id => plain-words reason.
	 * @return array Engine stamps.
	 */
	public static function to_stamps( array $watermarks, &$problems = null ) {
		$problems = array();
		$stamps   = array();
		foreach ( $watermarks as $wm ) {
			$stamp = array(
				'type'     => $wm['type'],
				'position' => $wm['position'],
				'size'     => $wm['size'],
				'opacity'  => $wm['opacity'],
				'margin'   => $wm['margin'],
				'offset_x' => $wm['offset_x'],
				'offset_y' => $wm['offset_y'],
			);
			if ( 'image' === $wm['type'] ) {
				$path = $wm['logo_id'] ? get_attached_file( $wm['logo_id'] ) : '';
				if ( ! $path || ! is_readable( $path ) ) {
					$problems[ $wm['id'] ] = __( 'The logo file is missing. Choose the logo again.', 'sealmark' );
					continue;
				}
				$stamp['path'] = $path;
			} else {
				$text = self::expand_text( $wm['text'] );
				if ( '' === trim( $text ) ) {
					$problems[ $wm['id'] ] = __( 'The text is empty.', 'sealmark' );
					continue;
				}
				$stamp['text']       = $text;
				$stamp['font']       = Sealmark_Fonts::path( $wm['font'] );
				$stamp['color']      = $wm['color'];
				$stamp['effect']     = $wm['effect'];
				$stamp['min_height'] = $wm['min_height'];
			}
			$stamps[] = $stamp;
		}
		return $stamps;
	}

	/**
	 * Replace {year} and {site} in a watermark text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function expand_text( $text ) {
		return strtr(
			(string) $text,
			array(
				'{year}' => wp_date( 'Y' ),
				'{site}' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);
	}

	/**
	 * Registered intermediate image size names.
	 *
	 * @return string[]
	 */
	public static function image_size_names() {
		return function_exists( 'get_intermediate_image_sizes' ) ? array_values( get_intermediate_image_sizes() ) : array();
	}

	/**
	 * A new random watermark id.
	 *
	 * @return string
	 */
	public static function new_id() {
		return strtolower( wp_generate_password( 10, false, false ) );
	}

	/**
	 * One line of plain text from an array, trimmed and limited.
	 *
	 * @param array  $a   Source.
	 * @param string $key Key.
	 * @param int    $max Maximum characters.
	 * @return string
	 */
	private static function line( $a, $key, $max ) {
		if ( ! isset( $a[ $key ] ) || ! is_scalar( $a[ $key ] ) ) {
			return '';
		}
		$s = sanitize_text_field( (string) $a[ $key ] );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	/**
	 * A number from an array, limited to a range.
	 *
	 * @param array     $a   Source.
	 * @param string    $key Key.
	 * @param int|float $min Minimum.
	 * @param int|float $max Maximum.
	 * @param int|float $def Default.
	 * @return float|int
	 */
	private static function number( $a, $key, $min, $max, $def ) {
		if ( ! isset( $a[ $key ] ) || ! is_numeric( $a[ $key ] ) ) {
			return $def;
		}
		$v = round( (float) $a[ $key ], 1 );
		$v = max( $min, min( $max, $v ) );
		return floor( $v ) == $v ? (int) $v : $v; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}
}
