<?php
/**
 * Watermark engine built on PHP's GD image library.
 *
 * It knows nothing about WordPress. It takes a source file, a destination
 * file and a list of stamps, and either writes a complete new file or
 * changes nothing at all.
 *
 * A "stamp" is one watermark: either an image (logo) or a line of text.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * GD implementation of the watermark engine.
 */
final class Sealmark_Engine_GD {

	/**
	 * Image formats the engine can read and write.
	 *
	 * @var string[]
	 */
	const FORMATS = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Text effects.
	 *
	 * @var string[]
	 */
	const EFFECTS = array( 'none', 'shadow', 'outline' );

	/**
	 * Things the site owner should know about the last run, as short codes.
	 *
	 * @var string[]
	 */
	private $warnings = array();

	/**
	 * The nine anchor positions.
	 *
	 * @var string[]
	 */
	const POSITIONS = array(
		'top-left',
		'top-center',
		'top-right',
		'middle-left',
		'center',
		'middle-right',
		'bottom-left',
		'bottom-center',
		'bottom-right',
	);

	/**
	 * Whether this server can run the engine at all.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return extension_loaded( 'gd' ) && function_exists( 'imagecreatetruecolor' );
	}

	/**
	 * Whether this server's GD can handle a given format.
	 *
	 * @param string $mime Mime type, for example "image/webp".
	 * @return bool
	 */
	public static function supports( $mime ) {
		if ( ! self::is_available() ) {
			return false;
		}
		switch ( $mime ) {
			case 'image/jpeg':
				return function_exists( 'imagecreatefromjpeg' ) && function_exists( 'imagejpeg' );
			case 'image/png':
				return function_exists( 'imagecreatefrompng' ) && function_exists( 'imagepng' );
			case 'image/webp':
				return function_exists( 'imagecreatefromwebp' ) && function_exists( 'imagewebp' );
		}
		return false;
	}

	/**
	 * Apply one or more stamps to an image.
	 *
	 * The destination is only replaced after the new file has been written
	 * completely, so a failure never leaves a half-written image.
	 *
	 * @param string $source      Path of the image to read.
	 * @param string $destination Path to write. May equal $source.
	 * @param array  $stamps      List of stamp definitions (see normalize_stamp()).
	 * @param array  $options     Optional:
	 *                            - jpeg_quality, webp_quality (1-100);
	 *                            - keep_metadata (JPEG, default true): keep colour profile and ownership fields;
	 *                            - keep_exif (JPEG, default false): keep all camera details, including any GPS location;
	 *                            - ownership (JPEG): array of creator, credit, copyright, rights_url to write;
	 *                            - ownership_overwrite (default false): replace ownership fields the photo already has.
	 * @return Sealmark_Result
	 */
	public function apply( $source, $destination, array $stamps, array $options = array() ) {
		$this->warnings = array();
		if ( ! self::is_available() ) {
			return Sealmark_Result::failure( 'engine_missing', 'The GD image library is not installed on this server.' );
		}
		if ( ! is_file( $source ) || ! is_readable( $source ) ) {
			return Sealmark_Result::failure( 'source_missing', 'The image file could not be found or read.' );
		}
		if ( empty( $stamps ) ) {
			return Sealmark_Result::failure( 'no_stamps', 'No watermark was selected.' );
		}

		$info = $this->quietly( 'getimagesize', array( $source ) );
		if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
			return Sealmark_Result::failure( 'not_an_image', 'The file is not a readable image.' );
		}
		$mime   = $info['mime'];
		$width  = (int) $info[0];
		$height = (int) $info[1];

		if ( ! in_array( $mime, self::FORMATS, true ) ) {
			return Sealmark_Result::failure( 'unsupported_format', 'Only JPEG, PNG and WebP images can be watermarked.', array( 'mime' => $mime ) );
		}
		if ( ! self::supports( $mime ) ) {
			return Sealmark_Result::failure( 'format_not_on_server', 'This server cannot process this image format.', array( 'mime' => $mime ) );
		}
		if ( 'image/webp' === $mime && $this->is_animated_webp( $source ) ) {
			return Sealmark_Result::failure( 'animated_skipped', 'Animated images are skipped so the animation is not lost.' );
		}
		if ( $width < 1 || $height < 1 ) {
			return Sealmark_Result::failure( 'not_an_image', 'The file is not a readable image.' );
		}

		// JPEG only: read the hidden information (colour profile, ownership, "rotate me" flag).
		$jpeg        = null;
		$orientation = 1;
		if ( 'image/jpeg' === $mime ) {
			$raw = $this->quietly( 'file_get_contents', array( $source ) );
			if ( is_string( $raw ) ) {
				$jpeg = Sealmark_Jpeg_Metadata::split( $raw );
			}
			unset( $raw );
			if ( null !== $jpeg ) {
				$orientation = Sealmark_Jpeg_Metadata::orientation( $jpeg['segments'] );
			}
		}

		$ownership = null;
		if ( ! empty( $options['ownership'] ) && is_array( $options['ownership'] ) ) {
			$ownership = Sealmark_Jpeg_Metadata::normalize_fields( $options['ownership'] );
			if ( $ownership instanceof Sealmark_Result ) {
				return $ownership;
			}
		}

		// Turning a sideways photo upright needs a second copy in memory.
		if ( ! $this->has_memory_for( $width, $height, $orientation > 1 ? 2 : 1 ) ) {
			return Sealmark_Result::failure(
				'not_enough_memory',
				'The server does not have enough memory for an image this large.',
				array(
					'width'  => $width,
					'height' => $height,
				)
			);
		}

		$normalized = array();
		foreach ( $stamps as $stamp ) {
			$clean = $this->normalize_stamp( $stamp );
			if ( $clean instanceof Sealmark_Result ) {
				return $clean;
			}
			$normalized[] = $clean;
		}

		$image = $this->load( $source, $mime );
		if ( ! $image ) {
			return Sealmark_Result::failure( 'load_failed', 'The image could not be opened. The file may be damaged.' );
		}

		// A photo stored sideways is turned upright first, so the watermark lands
		// where the viewer expects it, then turned back so the file keeps its layout.
		if ( $orientation > 1 ) {
			$image = $this->orient( $image, $orientation, false );
			if ( ! $image ) {
				return Sealmark_Result::failure( 'rotate_failed', 'The photo could not be turned upright.' );
			}
		}
		$shown_w = imagesx( $image );
		$shown_h = imagesy( $image );

		foreach ( $normalized as $stamp ) {
			$drawn = ( 'image' === $stamp['type'] )
				? $this->draw_image_stamp( $image, $shown_w, $shown_h, $stamp )
				: $this->draw_text_stamp( $image, $shown_w, $shown_h, $stamp );
			if ( $drawn instanceof Sealmark_Result ) {
				imagedestroy( $image );
				return $drawn;
			}
		}

		if ( $orientation > 1 ) {
			$image = $this->orient( $image, $orientation, true );
			if ( ! $image ) {
				return Sealmark_Result::failure( 'rotate_failed', 'The photo could not be turned back.' );
			}
		}

		// JPEG: put back the hidden information, then add ownership details if asked.
		$report = array(
			'metadata'  => 'image/jpeg' === $mime ? ( null === $jpeg ? 'unreadable' : array() ) : 'not_supported_for_format',
			'ownership' => null === $ownership ? null : ( 'image/jpeg' === $mime ? array() : 'not_supported_for_format' ),
		);
		$after_write = null;
		if ( 'image/jpeg' === $mime ) {
			$keep_metadata = ! isset( $options['keep_metadata'] ) || (bool) $options['keep_metadata'];
			$keep_exif     = ! empty( $options['keep_exif'] );
			$overwrite     = ! empty( $options['ownership_overwrite'] );
			$after_write   = static function ( $temp ) use ( $jpeg, $orientation, $keep_metadata, $keep_exif, $ownership, $overwrite, &$report ) {
				$bytes = file_get_contents( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
				if ( false === $bytes ) {
					return Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
				}
				if ( null !== $jpeg ) {
					$carried = Sealmark_Jpeg_Metadata::carry_over( $bytes, $jpeg['segments'], $orientation, $keep_metadata, $keep_exif );
					if ( null === $carried ) {
						return Sealmark_Result::failure( 'metadata_failed', 'The image details could not be copied into the new file.' );
					}
					$bytes              = $carried['bytes'];
					$report['metadata'] = $carried['kept'];
				}
				if ( null !== $ownership ) {
					$written = Sealmark_Jpeg_Metadata::apply_ownership( $bytes, $ownership, $overwrite );
					if ( $written instanceof Sealmark_Result ) {
						return $written;
					}
					$bytes               = $written['bytes'];
					$report['ownership'] = $written['report'];
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local temp file.
				if ( strlen( $bytes ) !== file_put_contents( $temp, $bytes ) ) {
					return Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
				}
				return true;
			};
		}

		$saved = $this->save_atomically( $image, $mime, $destination, $options, $after_write );
		imagedestroy( $image );
		if ( $saved instanceof Sealmark_Result ) {
			return $saved;
		}

		return Sealmark_Result::success(
			array(
				'mime'        => $mime,
				'width'       => $width,
				'height'      => $height,
				'stamps'      => count( $normalized ),
				'orientation' => $orientation,
				'warnings'    => array_values( array_unique( $this->warnings ) ),
				'metadata'    => $report['metadata'],
				'ownership'   => $report['ownership'],
			)
		);
	}

	/**
	 * Turn a photo upright according to its EXIF orientation, or back again.
	 *
	 * GD's imagerotate() turns counter-clockwise, so 270 means "a quarter turn clockwise".
	 *
	 * @param resource|GdImage $image       Image.
	 * @param int              $orientation EXIF orientation, 2 to 8.
	 * @param bool             $back        False: stored to upright. True: upright to stored.
	 * @return resource|GdImage|false The turned image (the input may be destroyed).
	 */
	private function orient( $image, $orientation, $back ) {
		switch ( $orientation ) {
			case 2: // Mirrored left to right.
				return imageflip( $image, IMG_FLIP_HORIZONTAL ) ? $image : false;
			case 3: // Upside down.
				return $this->rotate( $image, 180 );
			case 4: // Mirrored top to bottom.
				return imageflip( $image, IMG_FLIP_VERTICAL ) ? $image : false;
			case 5: // Mirrored along the diagonal (the same step undoes itself).
				$image = $this->rotate( $image, 270 );
				return ( $image && imageflip( $image, IMG_FLIP_HORIZONTAL ) ) ? $image : false;
			case 6: // Needs a quarter turn clockwise to be upright.
				return $this->rotate( $image, $back ? 90 : 270 );
			case 7: // Mirrored along the other diagonal (the same step undoes itself).
				$image = $this->rotate( $image, 90 );
				return ( $image && imageflip( $image, IMG_FLIP_HORIZONTAL ) ) ? $image : false;
			case 8: // Needs a quarter turn counter-clockwise to be upright.
				return $this->rotate( $image, $back ? 270 : 90 );
		}
		return $image;
	}

	/**
	 * Rotate by a multiple of 90 degrees, keeping transparency settings.
	 *
	 * @param resource|GdImage $image   Image (destroyed on success).
	 * @param int              $degrees Counter-clockwise degrees.
	 * @return resource|GdImage|false
	 */
	private function rotate( $image, $degrees ) {
		$turned = imagerotate( $image, $degrees, 0 );
		if ( ! $turned ) {
			return false;
		}
		imagedestroy( $image );
		imagealphablending( $turned, true );
		imagesavealpha( $turned, true );
		return $turned;
	}

	/**
	 * Check a stamp definition and fill in defaults.
	 *
	 * Accepted keys:
	 *  - type:     "image" or "text"
	 *  - path:     (image) path of the logo file
	 *  - text:     (text) the line to write
	 *  - font:     (text) path of a .ttf font file
	 *  - color:    (text) hex colour such as "#ffffff", or "auto": white on dark areas, dark on light areas
	 *  - effect:   (text) "none", "shadow" or "outline", so text stays readable on any background
	 *  - effect_color: (text) hex colour; by default the opposite of the text (dark or light)
	 *  - min_height: (text) smallest height of capital letters in pixels (default 10; 0 = off)
	 *  - position: one of POSITIONS
	 *  - size:     width of the stamp as a percentage of the image width (1-100)
	 *  - opacity:  0-100, where 100 is fully visible
	 *  - margin:   gap from the edge as a percentage of the image width (0-50)
	 *  - offset_x, offset_y: fine adjustment as a percentage of width / height (-100 to 100)
	 *
	 * @param mixed $stamp Raw stamp definition.
	 * @return array|Sealmark_Result Clean stamp, or a failure.
	 */
	private function normalize_stamp( $stamp ) {
		if ( ! is_array( $stamp ) || empty( $stamp['type'] ) || ! in_array( $stamp['type'], array( 'image', 'text' ), true ) ) {
			return Sealmark_Result::failure( 'bad_stamp', 'A watermark has no valid type.' );
		}

		$clean = array(
			'type'     => $stamp['type'],
			'position' => isset( $stamp['position'] ) && in_array( $stamp['position'], self::POSITIONS, true ) ? $stamp['position'] : 'bottom-right',
			'size'     => $this->clamp( isset( $stamp['size'] ) ? (float) $stamp['size'] : 25.0, 1.0, 100.0 ),
			'opacity'  => $this->clamp( isset( $stamp['opacity'] ) ? (float) $stamp['opacity'] : 100.0, 0.0, 100.0 ),
			'margin'   => $this->clamp( isset( $stamp['margin'] ) ? (float) $stamp['margin'] : 2.0, 0.0, 50.0 ),
			'offset_x' => $this->clamp( isset( $stamp['offset_x'] ) ? (float) $stamp['offset_x'] : 0.0, -100.0, 100.0 ),
			'offset_y' => $this->clamp( isset( $stamp['offset_y'] ) ? (float) $stamp['offset_y'] : 0.0, -100.0, 100.0 ),
		);

		if ( 'image' === $clean['type'] ) {
			if ( empty( $stamp['path'] ) || ! is_file( $stamp['path'] ) || ! is_readable( $stamp['path'] ) ) {
				return Sealmark_Result::failure( 'stamp_image_missing', 'The watermark image file could not be found.' );
			}
			$clean['path'] = $stamp['path'];
			return $clean;
		}

		$text = isset( $stamp['text'] ) ? trim( (string) $stamp['text'] ) : '';
		if ( '' === $text ) {
			return Sealmark_Result::failure( 'stamp_text_empty', 'The watermark text is empty.' );
		}
		if ( ! function_exists( 'imagettftext' ) ) {
			return Sealmark_Result::failure( 'text_not_on_server', 'This server cannot draw text watermarks (FreeType is missing).' );
		}
		if ( empty( $stamp['font'] ) || ! is_file( $stamp['font'] ) || ! is_readable( $stamp['font'] ) ) {
			return Sealmark_Result::failure( 'stamp_font_missing', 'The font file for the text watermark could not be found.' );
		}
		$clean['text']  = $text;
		$clean['font']  = $stamp['font'];
		// "auto": white or dark, chosen from the brightness of the photo under the text.
		$clean['auto_color'] = isset( $stamp['color'] ) && 'auto' === $stamp['color'];
		$clean['color']      = $this->parse_hex_color( isset( $stamp['color'] ) && ! $clean['auto_color'] ? (string) $stamp['color'] : '#ffffff' );
		$clean['own_edge']   = ! empty( $stamp['effect_color'] );

		$clean['effect']     = isset( $stamp['effect'] ) && in_array( $stamp['effect'], self::EFFECTS, true ) ? $stamp['effect'] : 'none';
		$clean['min_height'] = $this->clamp( isset( $stamp['min_height'] ) ? (float) $stamp['min_height'] : 10.0, 0.0, 200.0 );
		if ( ! empty( $stamp['effect_color'] ) ) {
			$clean['effect_color'] = $this->parse_hex_color( (string) $stamp['effect_color'] );
		} else {
			// Dark edge for light text, light edge for dark text.
			$brightness            = 0.299 * $clean['color'][0] + 0.587 * $clean['color'][1] + 0.114 * $clean['color'][2];
			$clean['effect_color'] = $brightness >= 128 ? array( 0, 0, 0 ) : array( 255, 255, 255 );
		}
		return $clean;
	}

	/**
	 * Open an image file as a true-colour GD image with transparency kept.
	 *
	 * @param string $path File path.
	 * @param string $mime Mime type.
	 * @return resource|GdImage|false
	 */
	private function load( $path, $mime ) {
		switch ( $mime ) {
			case 'image/jpeg':
				$image = $this->quietly( 'imagecreatefromjpeg', array( $path ) );
				break;
			case 'image/png':
				$image = $this->quietly( 'imagecreatefrompng', array( $path ) );
				break;
			case 'image/webp':
				$image = $this->quietly( 'imagecreatefromwebp', array( $path ) );
				break;
			case 'image/gif':
				$image = $this->quietly( 'imagecreatefromgif', array( $path ) );
				break;
			default:
				$image = false;
		}
		if ( ! $image ) {
			return false;
		}
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		// Blend new pixels over existing ones, and keep the alpha channel on save.
		imagealphablending( $image, true );
		imagesavealpha( $image, true );
		return $image;
	}

	/**
	 * Draw a logo onto the image.
	 *
	 * Transparency in the logo is kept. Opacity is applied to the logo's own
	 * alpha channel, which avoids the "black box" that appears when a
	 * transparent logo is merged the naive way.
	 *
	 * @param resource|GdImage $image  Target image.
	 * @param int              $width  Target width.
	 * @param int              $height Target height.
	 * @param array            $stamp  Clean stamp definition.
	 * @return true|Sealmark_Result
	 */
	private function draw_image_stamp( $image, $width, $height, array $stamp ) {
		$info = $this->quietly( 'getimagesize', array( $stamp['path'] ) );
		if ( ! is_array( $info ) || empty( $info['mime'] ) || ! in_array( $info['mime'], array( 'image/png', 'image/jpeg', 'image/webp', 'image/gif' ), true ) ) {
			return Sealmark_Result::failure( 'stamp_image_unreadable', 'The watermark image must be a PNG, JPEG, WebP or GIF file.' );
		}
		$logo = $this->load( $stamp['path'], $info['mime'] );
		if ( ! $logo ) {
			return Sealmark_Result::failure( 'stamp_image_unreadable', 'The watermark image could not be opened.' );
		}
		$logo_w = imagesx( $logo );
		$logo_h = imagesy( $logo );

		// Size is a percentage of the photo's width; never larger than the photo.
		$target_w = max( 1, (int) round( $width * $stamp['size'] / 100 ) );
		$target_h = max( 1, (int) round( $target_w * $logo_h / $logo_w ) );
		if ( $target_h > $height ) {
			$target_h = $height;
			$target_w = max( 1, (int) round( $target_h * $logo_w / $logo_h ) );
		}

		$scaled = imagecreatetruecolor( $target_w, $target_h );
		imagealphablending( $scaled, false );
		imagesavealpha( $scaled, true );
		imagefill( $scaled, 0, 0, imagecolorallocatealpha( $scaled, 0, 0, 0, 127 ) );
		imagecopyresampled( $scaled, $logo, 0, 0, 0, 0, $target_w, $target_h, $logo_w, $logo_h );
		imagedestroy( $logo );

		if ( $stamp['opacity'] < 100 ) {
			$this->fade( $scaled, $target_w, $target_h, $stamp['opacity'] / 100 );
		}

		list( $x, $y ) = $this->place( $width, $height, $target_w, $target_h, $stamp );
		imagealphablending( $image, true );
		imagecopy( $image, $scaled, $x, $y, 0, 0, $target_w, $target_h );
		imagedestroy( $scaled );
		return true;
	}

	/**
	 * Draw a line of text onto the image.
	 *
	 * @param resource|GdImage $image  Target image.
	 * @param int              $width  Target width.
	 * @param int              $height Target height.
	 * @param array            $stamp  Clean stamp definition.
	 * @return true|Sealmark_Result
	 */
	private function draw_text_stamp( $image, $width, $height, array $stamp ) {
		// Measure the text at a reference size, then scale to the wanted width.
		$reference = 100.0;
		$box       = $this->quietly( 'imagettfbbox', array( $reference, 0, $stamp['font'], $stamp['text'] ) );
		if ( ! is_array( $box ) ) {
			return Sealmark_Result::failure( 'stamp_font_unreadable', 'The font file could not be used.' );
		}
		$ref_w = max( 1, abs( $box[2] - $box[0] ) );
		$wanted_w  = max( 1, $width * $stamp['size'] / 100 );
		$font_size = max( 4.0, $reference * $wanted_w / $ref_w );

		$box    = imagettfbbox( $font_size, 0, $stamp['font'], $stamp['text'] );
		$text_w = (int) abs( $box[2] - $box[0] );
		$text_h = (int) abs( $box[7] - $box[1] );

		// On a small photo, enlarge the text until its capital letters reach the minimum height.
		if ( $stamp['min_height'] > 0 && $this->cap_height( $font_size, $stamp['font'] ) < $stamp['min_height'] ) {
			$font_size *= $stamp['min_height'] / $this->cap_height( $font_size, $stamp['font'] );
			$box        = imagettfbbox( $font_size, 0, $stamp['font'], $stamp['text'] );
			$text_w     = (int) abs( $box[2] - $box[0] );
			$text_h     = (int) abs( $box[7] - $box[1] );
		}

		// Never wider than the space between the margins (or than the width asked for).
		$limit = max( $width - 2 * (int) round( $width * $stamp['margin'] / 100 ), (int) floor( $wanted_w ) );
		for ( $try = 0; $try < 8 && $text_w > $limit; $try++ ) {
			$font_size *= 0.98 * $limit / $text_w;
			$box        = imagettfbbox( $font_size, 0, $stamp['font'], $stamp['text'] );
			$text_w     = (int) abs( $box[2] - $box[0] );
			$text_h     = (int) abs( $box[7] - $box[1] );
		}
		if ( $stamp['min_height'] > 0 && $this->cap_height( $font_size, $stamp['font'] ) < $stamp['min_height'] - 1 ) {
			$this->warnings[] = 'text_too_small';
		}

		if ( $text_h > $height ) {
			$font_size = $font_size * $height / $text_h;
			$box       = imagettfbbox( $font_size, 0, $stamp['font'], $stamp['text'] );
			$text_w    = (int) abs( $box[2] - $box[0] );
			$text_h    = (int) abs( $box[7] - $box[1] );
		}

		list( $x, $y ) = $this->place( $width, $height, $text_w, $text_h, $stamp );

		if ( ! empty( $stamp['auto_color'] ) ) {
			$light          = $this->brightness( $image, $x, $y, $text_w, $text_h ) >= 150;
			$stamp['color'] = $light ? array( 26, 26, 26 ) : array( 255, 255, 255 );
			if ( empty( $stamp['own_edge'] ) ) {
				$stamp['effect_color'] = $light ? array( 255, 255, 255 ) : array( 0, 0, 0 );
			}
		}

		// The text and its shadow or outline are drawn solid on their own clear
		// layer, and the layer is faded once. Fading each copy separately would
		// leave dark patches where the copies overlap.
		$reach   = 'none' === $stamp['effect'] ? 0 : max( 1, (int) round( $font_size * 0.07 ) );
		$pad     = $reach + 2;
		$layer_w = $text_w + 2 * $pad;
		$layer_h = $text_h + 2 * $pad;
		$layer   = imagecreatetruecolor( $layer_w, $layer_h );
		imagealphablending( $layer, false );
		imagefill( $layer, 0, 0, imagecolorallocatealpha( $layer, 0, 0, 0, 127 ) );
		imagealphablending( $layer, true );
		imagesavealpha( $layer, true );

		// imagettftext positions by the text baseline, so shift by the box offsets.
		$at_x = $pad - $box[6];
		$at_y = $pad - $box[7];
		if ( $reach > 0 ) {
			$edge  = imagecolorallocate( $layer, $stamp['effect_color'][0], $stamp['effect_color'][1], $stamp['effect_color'][2] );
			$moves = array( array( $reach, $reach ) );
			if ( 'outline' === $stamp['effect'] ) {
				$moves = array();
				foreach ( array_unique( array( $reach, (int) ceil( $reach / 2 ) ) ) as $radius ) {
					for ( $step = 0; $step < 16; $step++ ) {
						$angle   = $step * M_PI / 8;
						$moves[] = array( (int) round( $radius * cos( $angle ) ), (int) round( $radius * sin( $angle ) ) );
					}
				}
			}
			foreach ( $moves as $move ) {
				imagettftext( $layer, $font_size, 0, $at_x + $move[0], $at_y + $move[1], $edge, $stamp['font'], $stamp['text'] );
			}
		}
		$color = imagecolorallocate( $layer, $stamp['color'][0], $stamp['color'][1], $stamp['color'][2] );
		imagettftext( $layer, $font_size, 0, $at_x, $at_y, $color, $stamp['font'], $stamp['text'] );

		if ( $stamp['opacity'] < 100 ) {
			$this->fade( $layer, $layer_w, $layer_h, $stamp['opacity'] / 100 );
		}
		imagealphablending( $image, true );
		imagecopy( $image, $layer, $x - $pad, $y - $pad, 0, 0, $layer_w, $layer_h );
		imagedestroy( $layer );
		return true;
	}

	/**
	 * Average brightness (0-255) of an area of the photo, from a grid of samples.
	 *
	 * @param resource|GdImage $image Photo.
	 * @param int              $x     Left.
	 * @param int              $y     Top.
	 * @param int              $w     Width.
	 * @param int              $h     Height.
	 * @return float
	 */
	private function brightness( $image, $x, $y, $w, $h ) {
		$img_w = imagesx( $image );
		$img_h = imagesy( $image );
		$x0    = max( 0, min( $img_w - 1, $x ) );
		$y0    = max( 0, min( $img_h - 1, $y ) );
		$x1    = max( $x0, min( $img_w - 1, $x + $w ) );
		$y1    = max( $y0, min( $img_h - 1, $y + $h ) );
		$sum   = 0.0;
		$count = 0;
		for ( $i = 0; $i < 24; $i++ ) {
			for ( $j = 0; $j < 8; $j++ ) {
				$px     = (int) round( $x0 + ( $x1 - $x0 ) * ( $i + 0.5 ) / 24 );
				$py     = (int) round( $y0 + ( $y1 - $y0 ) * ( $j + 0.5 ) / 8 );
				$rgb    = imagecolorat( $image, $px, $py );
				$sum   += 0.299 * ( ( $rgb >> 16 ) & 255 ) + 0.587 * ( ( $rgb >> 8 ) & 255 ) + 0.114 * ( $rgb & 255 );
				$count += 1;
			}
		}
		return $count ? $sum / $count : 0.0;
	}

	/**
	 * Height of a capital letter in pixels, at a given font size.
	 *
	 * @param float  $font_size Font size.
	 * @param string $font      Font file.
	 * @return float At least 0.5.
	 */
	private function cap_height( $font_size, $font ) {
		// Measured large, because GD rounds small measurements to whole pixels.
		$box = imagettfbbox( 200.0, 0, $font, 'H' );
		return max( 0.5, abs( $box[7] - $box[1] ) * $font_size / 200.0 );
	}

	/**
	 * Make a stamp partly see-through by scaling its alpha channel.
	 *
	 * @param resource|GdImage $stamp   Stamp image (alpha blending off).
	 * @param int              $w       Width.
	 * @param int              $h       Height.
	 * @param float            $opacity 0.0 to 1.0.
	 */
	private function fade( $stamp, $w, $h, $opacity ) {
		imagealphablending( $stamp, false );
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$rgba  = imagecolorat( $stamp, $x, $y );
				$alpha = ( $rgba >> 24 ) & 0x7F;
				if ( 127 === $alpha ) {
					continue;
				}
				$new_alpha = 127 - (int) round( ( 127 - $alpha ) * $opacity );
				imagesetpixel( $stamp, $x, $y, ( $rgba & 0x00FFFFFF ) | ( $new_alpha << 24 ) );
			}
		}
	}

	/**
	 * Work out the top-left corner for a stamp.
	 *
	 * @param int   $width   Image width.
	 * @param int   $height  Image height.
	 * @param int   $stamp_w Stamp width.
	 * @param int   $stamp_h Stamp height.
	 * @param array $stamp   Clean stamp definition.
	 * @return int[] X and Y.
	 */
	private function place( $width, $height, $stamp_w, $stamp_h, array $stamp ) {
		$margin = (int) round( $width * $stamp['margin'] / 100 );
		$parts  = explode( '-', $stamp['position'] );
		$row    = ( 'center' === $stamp['position'] ) ? 'middle' : $parts[0];
		$column = ( 'center' === $stamp['position'] ) ? 'center' : $parts[1];

		if ( 'left' === $column ) {
			$x = $margin;
		} elseif ( 'right' === $column ) {
			$x = $width - $stamp_w - $margin;
		} else {
			$x = (int) round( ( $width - $stamp_w ) / 2 );
		}

		if ( 'top' === $row ) {
			$y = $margin;
		} elseif ( 'bottom' === $row ) {
			$y = $height - $stamp_h - $margin;
		} else {
			$y = (int) round( ( $height - $stamp_h ) / 2 );
		}

		$x += (int) round( $width * $stamp['offset_x'] / 100 );
		$y += (int) round( $height * $stamp['offset_y'] / 100 );
		return array( $x, $y );
	}

	/**
	 * Write the image to a temporary file, then swap it into place.
	 *
	 * @param resource|GdImage $image       Image to save.
	 * @param string           $mime        Output format.
	 * @param string           $destination Final path.
	 * @param array            $options     Quality options.
	 * @param callable|null    $after_write Optional step run on the temporary file before it is checked and swapped in.
	 * @return true|Sealmark_Result
	 */
	private function save_atomically( $image, $mime, $destination, array $options, $after_write = null ) {
		$folder = dirname( $destination );
		if ( ! is_dir( $folder ) || ! Sealmark_Files::writable( $folder ) ) {
			return Sealmark_Result::failure( 'folder_not_writable', 'The server is not allowed to write in the image folder.' );
		}

		$temp = $destination . '.sealmark-' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		switch ( $mime ) {
			case 'image/jpeg':
				$quality = (int) $this->clamp( isset( $options['jpeg_quality'] ) ? (float) $options['jpeg_quality'] : 90.0, 1.0, 100.0 );
				$written = $this->quietly( 'imagejpeg', array( $image, $temp, $quality ) );
				break;
			case 'image/png':
				imagesavealpha( $image, true );
				$written = $this->quietly( 'imagepng', array( $image, $temp, 6 ) );
				break;
			default:
				$quality = (int) $this->clamp( isset( $options['webp_quality'] ) ? (float) $options['webp_quality'] : 90.0, 1.0, 100.0 );
				imagesavealpha( $image, true );
				$written = $this->quietly( 'imagewebp', array( $image, $temp, $quality ) );
		}

		if ( ! $written || ! is_file( $temp ) || filesize( $temp ) < 1 ) {
			if ( is_file( $temp ) ) {
				Sealmark_Files::delete( $temp );
			}
			return Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
		}

		if ( null !== $after_write ) {
			$step = call_user_func( $after_write, $temp );
			if ( true !== $step ) {
				Sealmark_Files::delete( $temp );
				return $step instanceof Sealmark_Result ? $step : Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
			}
		}

		// The new file must itself be a readable image before it replaces anything.
		$check = $this->quietly( 'getimagesize', array( $temp ) );
		if ( ! is_array( $check ) || $check['mime'] !== $mime ) {
			Sealmark_Files::delete( $temp );
			return Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
		}

		if ( ! Sealmark_Files::move( $temp, $destination ) ) {
			if ( ! $this->quietly( 'copy', array( $temp, $destination ) ) ) {
				Sealmark_Files::delete( $temp );
				return Sealmark_Result::failure( 'write_failed', 'The watermarked image could not be saved.' );
			}
			Sealmark_Files::delete( $temp );
		}
		return true;
	}

	/**
	 * Rough check that the server has enough memory for an image.
	 *
	 * GD needs about 4 bytes per pixel, plus working room. We ask for
	 * 6 bytes per pixel to stay on the safe side.
	 *
	 * @param int $width  Image width.
	 * @param int $height Image height.
	 * @param int $copies How many full-size copies are held at once.
	 * @return bool
	 */
	private function has_memory_for( $width, $height, $copies = 1 ) {
		$limit = $this->memory_limit_bytes();
		if ( $limit <= 0 ) {
			return true; // No limit set.
		}
		$needed = $width * $height * 6 * max( 1, (int) $copies );
		return ( memory_get_usage( true ) + $needed ) < $limit;
	}

	/**
	 * Read PHP's memory limit in bytes.
	 *
	 * @return int Bytes, or 0 when unlimited or unknown.
	 */
	private function memory_limit_bytes() {
		$raw = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $raw || '-1' === $raw ) {
			return 0;
		}
		$number = (float) $raw;
		$unit   = strtolower( substr( $raw, -1 ) );
		if ( 'g' === $unit ) {
			$number *= 1024 * 1024 * 1024;
		} elseif ( 'm' === $unit ) {
			$number *= 1024 * 1024;
		} elseif ( 'k' === $unit ) {
			$number *= 1024;
		}
		return (int) $number;
	}

	/**
	 * Detect an animated WebP by looking for its animation marker.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private function is_animated_webp( $path ) {
		$head = Sealmark_Files::head( $path, 64 );
		return ( false !== strpos( $head, 'ANIM' ) ) || ( false !== strpos( $head, 'ANMF' ) );
	}

	/**
	 * Turn "#rrggbb" or "#rgb" into red, green and blue numbers.
	 *
	 * @param string $hex Hex colour.
	 * @return int[] Red, green, blue (0-255). White when the value is invalid.
	 */
	private function parse_hex_color( $hex ) {
		$hex = ltrim( trim( $hex ), '#' );
		if ( 3 === strlen( $hex ) && ctype_xdigit( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return array( 255, 255, 255 );
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * Keep a number inside a range.
	 *
	 * @param float $value Number.
	 * @param float $min   Lowest allowed.
	 * @param float $max   Highest allowed.
	 * @return float
	 */
	private function clamp( $value, $min, $max ) {
		return max( $min, min( $max, $value ) );
	}

	/**
	 * Call a function while turning PHP warnings into a plain "false".
	 *
	 * GD prints warnings for damaged files. We handle those cases ourselves
	 * and report a clear reason instead.
	 *
	 * @param callable $callback Function to call.
	 * @param array    $args     Its arguments.
	 * @return mixed The function's return value, or false on a warning-level failure.
	 */
	private function quietly( $callback, array $args ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored right after the call.
		set_error_handler(
			static function () {
				return true;
			}
		);
		try {
			$value = call_user_func_array( $callback, $args );
		} catch ( \Throwable $error ) {
			$value = false;
		}
		restore_error_handler();
		return $value;
	}
}
