<?php
/**
 * Reads and writes the hidden information inside JPEG files.
 *
 * A JPEG file is a list of "segments". Some segments hold the picture,
 * others hold information about it:
 *  - EXIF:      camera details, the "rotate me" flag, sometimes GPS location.
 *  - ICC:       the colour profile. Without it, colours can look different.
 *  - IPTC:      ownership fields (creator, credit, copyright) in an old standard.
 *  - XMP:       the same ownership fields in the newer standard.
 *
 * The GD image library throws all of these away when it saves a file.
 * This class copies the ones we want back, and writes ownership fields.
 * It never touches the picture data itself.
 *
 * Pure PHP: it needs no image library and no "exif" extension.
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

/**
 * JPEG segment and metadata helper.
 */
final class Sealmark_Jpeg_Metadata {

	const APP0  = 0xE0;
	const APP1  = 0xE1;
	const APP2  = 0xE2;
	const APP13 = 0xED;

	const EXIF_ID    = "Exif\0\0";
	const XMP_ID     = "http://ns.adobe.com/xap/1.0/\0";
	const XMP_EXT_ID = "http://ns.adobe.com/xmp/extension/\0";
	const ICC_ID     = "ICC_PROFILE\0";
	const PS_ID      = "Photoshop 3.0\0";

	const NS_RDF    = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	const NS_DC     = 'http://purl.org/dc/elements/1.1/';
	const NS_PS     = 'http://ns.adobe.com/photoshop/1.0/';
	const NS_RIGHTS = 'http://ns.adobe.com/xap/1.0/rights/';
	const NS_XML    = 'http://www.w3.org/XML/1998/namespace';

	/**
	 * Ownership fields: IPTC dataset number and its official maximum length in bytes.
	 *
	 * @var array
	 */
	const IPTC_FIELDS = array(
		'creator'   => array( 80, 32 ),
		'credit'    => array( 110, 32 ),
		'copyright' => array( 116, 128 ),
	);

	// ------------------------------------------------------------------ segments

	/**
	 * Split a JPEG file into its segments.
	 *
	 * @param string $bytes Whole file.
	 * @return array|null array( 'segments' => list of array( 'marker', 'data' ), 'tail' => picture data ), or null if the file is not a readable JPEG.
	 */
	public static function split( $bytes ) {
		$length = strlen( $bytes );
		if ( $length < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return null;
		}
		$pos      = 2;
		$segments = array();
		while ( $pos < $length ) {
			if ( "\xFF" !== $bytes[ $pos ] ) {
				return null;
			}
			while ( $pos < $length && "\xFF" === $bytes[ $pos ] ) {
				$pos++; // Skip fill bytes.
			}
			if ( $pos >= $length ) {
				return null;
			}
			$marker = ord( $bytes[ $pos ] );

			if ( 0xDA === $marker ) { // Start of the picture data: everything from here on is kept as is.
				return array(
					'segments' => $segments,
					'tail'     => "\xFF\xDA" . substr( $bytes, $pos + 1 ),
				);
			}
			if ( 0xD9 === $marker ) { // End of file before any picture data.
				return null;
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) { // Markers without a length.
				$pos++;
				continue;
			}
			if ( $pos + 2 >= $length ) {
				return null;
			}
			$size = unpack( 'n', substr( $bytes, $pos + 1, 2 ) )[1];
			if ( $size < 2 || $pos + 1 + $size > $length ) {
				return null;
			}
			$segments[] = array(
				'marker' => $marker,
				'data'   => substr( $bytes, $pos + 3, $size - 2 ),
			);
			$pos       += 1 + $size;
		}
		return null;
	}

	/**
	 * Put segments and picture data back together into a JPEG file.
	 *
	 * @param array  $segments Segments.
	 * @param string $tail     Picture data from split().
	 * @return string|null File bytes, or null if a segment is too large.
	 */
	public static function join( array $segments, $tail ) {
		$out = "\xFF\xD8";
		foreach ( $segments as $segment ) {
			$size = strlen( $segment['data'] ) + 2;
			if ( $size > 0xFFFF ) {
				return null;
			}
			$out .= "\xFF" . chr( $segment['marker'] ) . pack( 'n', $size ) . $segment['data'];
		}
		return $out . $tail;
	}

	/**
	 * Name the kind of information a segment holds.
	 *
	 * @param array $segment Segment.
	 * @return string "exif", "xmp", "xmp_ext", "icc", "photoshop" or "".
	 */
	public static function kind( array $segment ) {
		$data = $segment['data'];
		switch ( $segment['marker'] ) {
			case self::APP1:
				if ( 0 === strncmp( $data, self::EXIF_ID, 6 ) ) {
					return 'exif';
				}
				if ( 0 === strncmp( $data, self::XMP_ID, strlen( self::XMP_ID ) ) ) {
					return 'xmp';
				}
				if ( 0 === strncmp( $data, self::XMP_EXT_ID, strlen( self::XMP_EXT_ID ) ) ) {
					return 'xmp_ext';
				}
				break;
			case self::APP2:
				if ( 0 === strncmp( $data, self::ICC_ID, strlen( self::ICC_ID ) ) ) {
					return 'icc';
				}
				break;
			case self::APP13:
				if ( 0 === strncmp( $data, self::PS_ID, strlen( self::PS_ID ) ) ) {
					return 'photoshop';
				}
				break;
		}
		return '';
	}

	// --------------------------------------------------------------- orientation

	/**
	 * Read the EXIF "rotate me" flag (1 = upright, 2 to 8 = flipped or turned).
	 *
	 * @param array $segments Segments from split().
	 * @return int 1 to 8.
	 */
	public static function orientation( array $segments ) {
		foreach ( $segments as $segment ) {
			if ( 'exif' === self::kind( $segment ) ) {
				return self::exif_orientation( substr( $segment['data'], 6 ) );
			}
		}
		return 1;
	}

	/**
	 * Find the orientation tag inside the EXIF block.
	 *
	 * @param string $tiff EXIF data after the "Exif\0\0" header.
	 * @return int 1 to 8.
	 */
	private static function exif_orientation( $tiff ) {
		$size = strlen( $tiff );
		if ( $size < 8 ) {
			return 1;
		}
		$order = substr( $tiff, 0, 2 );
		if ( 'II' === $order ) {
			$u16 = 'v';
			$u32 = 'V';
		} elseif ( 'MM' === $order ) {
			$u16 = 'n';
			$u32 = 'N';
		} else {
			return 1;
		}
		$ifd = unpack( $u32, substr( $tiff, 4, 4 ) )[1];
		if ( $ifd < 8 || $ifd + 2 > $size ) {
			return 1;
		}
		$count = unpack( $u16, substr( $tiff, $ifd, 2 ) )[1];
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $ifd + 2 + 12 * $i;
			if ( $entry + 12 > $size ) {
				break;
			}
			if ( 0x0112 === unpack( $u16, substr( $tiff, $entry, 2 ) )[1] ) {
				if ( 3 !== unpack( $u16, substr( $tiff, $entry + 2, 2 ) )[1] ) {
					return 1;
				}
				$value = unpack( $u16, substr( $tiff, $entry + 8, 2 ) )[1];
				return ( $value >= 1 && $value <= 8 ) ? $value : 1;
			}
		}
		return 1;
	}

	/**
	 * Build a tiny EXIF segment that holds only the orientation flag.
	 *
	 * Used when camera details are not kept, so the photo still displays the right way up.
	 *
	 * @param int $orientation 1 to 8.
	 * @return array Segment.
	 */
	public static function orientation_segment( $orientation ) {
		// Two entries, in tag order: Orientation, and YCbCrPositioning (1 = centred),
		// which the EXIF standard requires in every JPEG's first block.
		$tiff = "MM\x00\x2A" . pack( 'N', 8 ) . pack( 'n', 2 )
			. pack( 'n', 0x0112 ) . pack( 'n', 3 ) . pack( 'N', 1 ) . pack( 'n', (int) $orientation ) . "\0\0"
			. pack( 'n', 0x0213 ) . pack( 'n', 3 ) . pack( 'N', 1 ) . pack( 'n', 1 ) . "\0\0"
			. pack( 'N', 0 );
		return array(
			'marker' => self::APP1,
			'data'   => self::EXIF_ID . $tiff,
		);
	}

	// -------------------------------------------------------------- carry over

	/**
	 * Copy chosen information from the original file into a newly saved file.
	 *
	 * @param string $new_bytes       The file GD just wrote.
	 * @param array  $source_segments Segments of the original file.
	 * @param int    $orientation     Orientation of the original.
	 * @param bool   $keep_metadata   Keep colour profile and ownership fields (IPTC, XMP).
	 * @param bool   $keep_exif       Keep all camera details, including any GPS location.
	 * @return array|null array( 'bytes', 'kept' => list of kinds ), or null if the new file cannot be read.
	 */
	public static function carry_over( $new_bytes, array $source_segments, $orientation, $keep_metadata, $keep_exif ) {
		$new = self::split( $new_bytes );
		if ( null === $new ) {
			return null;
		}

		$wanted = array();
		if ( $keep_exif ) {
			$wanted[] = 'exif';
		}
		if ( $keep_metadata ) {
			$wanted = array_merge( $wanted, array( 'xmp', 'xmp_ext', 'icc', 'photoshop' ) );
		}

		$carried = array();
		$kept    = array();
		foreach ( array( 'exif', 'xmp', 'xmp_ext', 'icc', 'photoshop' ) as $kind ) {
			if ( ! in_array( $kind, $wanted, true ) ) {
				continue;
			}
			foreach ( $source_segments as $segment ) {
				if ( self::kind( $segment ) === $kind ) {
					// XMP can hold a copy of the GPS location; it goes unless camera details are kept.
					if ( ! $keep_exif && in_array( $kind, array( 'xmp', 'xmp_ext' ), true ) ) {
						$segment = self::without_location( $segment, $kind );
						if ( null === $segment ) {
							continue;
						}
					}
					$carried[] = $segment;
					$kept[]    = $kind;
				}
			}
		}
		if ( ! in_array( 'exif', $kept, true ) && $orientation > 1 ) {
			array_unshift( $carried, self::orientation_segment( $orientation ) );
			$kept[] = 'orientation';
		}

		// Drop any metadata the new file already has, then insert ours after the JFIF header.
		$clean = array();
		foreach ( $new['segments'] as $segment ) {
			if ( '' === self::kind( $segment ) ) {
				$clean[] = $segment;
			}
		}
		$at = 0;
		while ( $at < count( $clean ) && self::APP0 === $clean[ $at ]['marker'] ) {
			$at++;
		}
		array_splice( $clean, $at, 0, $carried );

		$bytes = self::join( $clean, $new['tail'] );
		if ( null === $bytes ) {
			return null;
		}
		return array(
			'bytes' => $bytes,
			'kept'  => array_values( array_unique( $kept ) ),
		);
	}

	/**
	 * Remove a GPS location from an XMP segment.
	 *
	 * A segment without any location is returned unchanged, byte for byte.
	 * One that cannot be cleaned safely is dropped: losing some details is
	 * better than publishing where somebody lives.
	 *
	 * @param array  $segment XMP segment.
	 * @param string $kind    "xmp" or "xmp_ext".
	 * @return array|null Clean segment, or null to drop it.
	 */
	private static function without_location( array $segment, $kind ) {
		if ( false === stripos( $segment['data'], 'GPS' ) ) {
			return $segment;
		}
		$state = 'xmp' === $kind ? self::read_xmp( $segment ) : null;
		if ( ! is_array( $state ) ) {
			return null;
		}
		$xpath = new DOMXPath( $state['doc'] );
		$nodes = $xpath->query( '//*[starts-with(local-name(), "GPS")] | //@*[starts-with(local-name(), "GPS")]' );
		$found = array();
		foreach ( $nodes as $node ) {
			$found[] = $node;
		}
		if ( empty( $found ) ) {
			return $segment;
		}
		foreach ( $found as $node ) {
			if ( XML_ATTRIBUTE_NODE === $node->nodeType ) {
				$node->ownerElement->removeAttributeNode( $node );
			} elseif ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$xml = preg_replace( '/^<\?xml[^>]*\?>\s*/', '', $state['doc']->saveXML() );
		if ( strlen( self::XMP_ID . $xml ) > 0xFFFD ) {
			return null;
		}
		$segment['data'] = self::XMP_ID . $xml;
		return $segment;
	}

	// --------------------------------------------------------------- ownership

	/**
	 * Check and clean the ownership fields given by the site owner.
	 *
	 * Accepted keys: creator, credit, copyright, rights_url.
	 *
	 * @param array $fields Raw fields.
	 * @return array|Sealmark_Result Clean fields (only non-empty ones), or a failure.
	 */
	public static function normalize_fields( array $fields ) {
		$clean = array();
		foreach ( array( 'creator', 'credit', 'copyright' ) as $key ) {
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$value = (string) $fields[ $key ];
			if ( 1 !== preg_match( '//u', $value ) ) {
				return Sealmark_Result::failure( 'bad_text', 'The ownership text contains characters that cannot be read.' );
			}
			$value = trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) );
			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}
		if ( isset( $fields['rights_url'] ) && '' !== trim( (string) $fields['rights_url'] ) ) {
			$url    = trim( (string) $fields['rights_url'] );
			$scheme = strtolower( (string) Sealmark_Files::url_part( $url, PHP_URL_SCHEME ) );
			if ( false === filter_var( $url, FILTER_VALIDATE_URL ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return Sealmark_Result::failure( 'bad_url', 'The rights page address must be a full web address starting with http:// or https://.' );
			}
			$clean['rights_url'] = $url;
		}
		if ( empty( $clean ) ) {
			return Sealmark_Result::failure( 'no_ownership_fields', 'No ownership details were filled in.' );
		}
		return $clean;
	}

	/**
	 * Write ownership fields into a JPEG file's bytes (IPTC and XMP).
	 *
	 * By default a field that the photo already has is left alone, so
	 * details set by the photographer in their editing software are not lost.
	 *
	 * @param string $bytes     JPEG file.
	 * @param array  $fields    Ownership fields (see normalize_fields()).
	 * @param bool   $overwrite Replace fields the photo already has.
	 * @return array|Sealmark_Result array( 'bytes', 'report' ), or a failure.
	 */
	public static function apply_ownership( $bytes, array $fields, $overwrite = false ) {
		$fields = self::normalize_fields( $fields );
		if ( $fields instanceof Sealmark_Result ) {
			return $fields;
		}
		$jpeg = self::split( $bytes );
		if ( null === $jpeg ) {
			return Sealmark_Result::failure( 'metadata_unreadable', 'The image file has an unusual structure, so its details could not be changed.' );
		}
		$segments = $jpeg['segments'];
		$report   = array(
			'iptc'      => '',
			'xmp'       => '',
			'written'   => array(),
			'kept'      => array(),
			'truncated' => array(),
		);

		// Read what is already there.
		$ps_index = array();
		$xmp_at   = null;
		foreach ( $segments as $i => $segment ) {
			$kind = self::kind( $segment );
			if ( 'photoshop' === $kind ) {
				$ps_index[] = $i;
			} elseif ( 'xmp' === $kind && null === $xmp_at ) {
				$xmp_at = $i;
			}
		}

		$iptc_state = self::read_iptc( $segments, $ps_index );
		$xmp_state  = self::read_xmp( null === $xmp_at ? null : $segments[ $xmp_at ] );

		// Decide field by field. A field already set in either place counts as set.
		$write = array();
		foreach ( $fields as $key => $value ) {
			$exists = self::xmp_has( $xmp_state, $key );
			if ( isset( self::IPTC_FIELDS[ $key ] ) && is_array( $iptc_state ) ) {
				$exists = $exists || self::iptc_has( $iptc_state['records'], self::IPTC_FIELDS[ $key ][0] );
			}
			if ( $exists && ! $overwrite ) {
				$report['kept'][] = $key;
				continue;
			}
			$write[ $key ] = $value;
		}

		// IPTC.
		$iptc_fields = array_intersect_key( $write, self::IPTC_FIELDS );
		if ( ! is_array( $iptc_state ) ) {
			$report['iptc'] = $iptc_state; // A "skipped_..." reason.
		} elseif ( empty( $iptc_fields ) ) {
			$report['iptc'] = 'unchanged';
		} else {
			$segment = self::write_iptc( $iptc_state, $iptc_fields, $report['truncated'] );
			if ( null === $segment ) {
				$report['iptc'] = 'skipped_too_large';
			} else {
				if ( empty( $ps_index ) ) {
					$at = 0;
					while ( $at < count( $segments ) && $segments[ $at ]['marker'] >= self::APP0 && $segments[ $at ]['marker'] <= self::APP2 ) {
						$at++;
					}
					array_splice( $segments, $at, 0, array( $segment ) );
					if ( null !== $xmp_at && $xmp_at >= $at ) {
						$xmp_at++;
					}
				} else {
					$segments[ $ps_index[0] ] = $segment;
				}
				$report['iptc'] = 'written';
			}
		}

		// XMP.
		if ( ! is_array( $xmp_state ) ) {
			$report['xmp'] = $xmp_state;
		} elseif ( empty( $write ) ) {
			$report['xmp'] = 'unchanged';
		} else {
			$segment = self::write_xmp( $xmp_state, $write );
			if ( null === $segment ) {
				$report['xmp'] = 'skipped_too_large';
			} else {
				if ( null === $xmp_at ) {
					$at = 0;
					while ( $at < count( $segments ) && ( self::APP0 === $segments[ $at ]['marker'] || 'exif' === self::kind( $segments[ $at ] ) ) ) {
						$at++;
					}
					array_splice( $segments, $at, 0, array( $segment ) );
				} else {
					$segments[ $xmp_at ] = $segment;
				}
				$report['xmp'] = 'written';
			}
		}

		if ( 'written' === $report['iptc'] || 'written' === $report['xmp'] ) {
			$report['written'] = array_keys( $write );
		}

		$out = self::join( $segments, $jpeg['tail'] );
		if ( null === $out ) {
			return Sealmark_Result::failure( 'metadata_unreadable', 'The image details could not be saved.' );
		}
		return array(
			'bytes'  => $out,
			'report' => $report,
		);
	}

	/**
	 * Write ownership fields into a JPEG file on disk, safely.
	 *
	 * The picture itself is not re-encoded, so there is no quality loss.
	 *
	 * @param string $path      JPEG file.
	 * @param array  $fields    Ownership fields.
	 * @param bool   $overwrite Replace fields the photo already has.
	 * @return Sealmark_Result
	 */
	public static function write_ownership_to_file( $path, array $fields, $overwrite = false ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return Sealmark_Result::failure( 'source_missing', 'The image file could not be found or read.' );
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged files are reported below.
		if ( ! is_array( $info ) || 'image/jpeg' !== $info['mime'] ) {
			return Sealmark_Result::failure( 'unsupported_format', 'Ownership details can only be written into JPEG images for now.' );
		}
		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( false === $bytes ) {
			return Sealmark_Result::failure( 'source_missing', 'The image file could not be read.' );
		}
		$done = self::apply_ownership( $bytes, $fields, $overwrite );
		if ( $done instanceof Sealmark_Result ) {
			return $done;
		}
		$saved = self::atomic_write( $path, $done['bytes'] );
		if ( $saved instanceof Sealmark_Result ) {
			return $saved;
		}
		return Sealmark_Result::success( $done['report'] );
	}

	/**
	 * Write bytes to a temporary file, check it is a JPEG, then swap it in.
	 *
	 * @param string $path  Final path.
	 * @param string $bytes File bytes.
	 * @return true|Sealmark_Result
	 */
	private static function atomic_write( $path, $bytes ) {
		$folder = dirname( $path );
		if ( ! is_dir( $folder ) || ! Sealmark_Files::writable( $folder ) ) {
			return Sealmark_Result::failure( 'folder_not_writable', 'The server is not allowed to write in the image folder.' );
		}
		$temp = $path . '.sealmark-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Direct write to a temp file next to the image.
		if ( strlen( $bytes ) !== @file_put_contents( $temp, $bytes ) ) {
			Sealmark_Files::delete( $temp );
			return Sealmark_Result::failure( 'write_failed', 'The image could not be saved.' );
		}
		$check = @getimagesize( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $check ) || 'image/jpeg' !== $check['mime'] || ! Sealmark_Files::move( $temp, $path ) ) {
			Sealmark_Files::delete( $temp );
			return Sealmark_Result::failure( 'write_failed', 'The image could not be saved.' );
		}
		return true;
	}

	// -------------------------------------------------------------------- IPTC

	/**
	 * Read the existing IPTC records.
	 *
	 * @param array $segments Segments.
	 * @param int[] $ps_index Positions of Photoshop segments.
	 * @return array|string array( 'resources', 'records' ), or a "skipped_..." reason.
	 */
	private static function read_iptc( array $segments, array $ps_index ) {
		if ( empty( $ps_index ) ) {
			return array(
				'resources' => array(),
				'records'   => array(),
			);
		}
		if ( count( $ps_index ) > 1 ) {
			return 'skipped_complex';
		}
		$resources = self::ps_parse( substr( $segments[ $ps_index[0] ]['data'], strlen( self::PS_ID ) ) );
		if ( null === $resources ) {
			return 'skipped_unreadable';
		}
		$records = array();
		foreach ( $resources as $resource ) {
			if ( 0x0404 === $resource['id'] ) {
				$records = self::iim_parse( $resource['data'] );
				if ( null === $records ) {
					return 'skipped_unreadable';
				}
			}
		}
		return array(
			'resources' => $resources,
			'records'   => $records,
		);
	}

	/**
	 * Whether an IPTC field already has a value.
	 *
	 * @param array $records Records.
	 * @param int   $dataset Dataset number in record 2.
	 * @return bool
	 */
	private static function iptc_has( array $records, $dataset ) {
		foreach ( $records as $record ) {
			if ( 2 === $record[0] && $dataset === $record[1] && '' !== trim( $record[2] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build the Photoshop segment holding the updated IPTC records.
	 *
	 * @param array $state     From read_iptc().
	 * @param array $fields    Fields to write.
	 * @param array $truncated Receives the names of fields that had to be shortened.
	 * @return array|null Segment, or null if too large.
	 */
	private static function write_iptc( array $state, array $fields, array &$truncated ) {
		$records = $state['records'];

		// Make all text UTF-8 and say so (record 1:90), so names like "José" survive.
		$is_utf8 = false;
		foreach ( $records as $record ) {
			if ( 1 === $record[0] && 90 === $record[1] && "\x1B%G" === $record[2] ) {
				$is_utf8 = true;
			}
		}
		$kept = array();
		foreach ( $records as $record ) {
			if ( 1 === $record[0] && 90 === $record[1] ) {
				continue;
			}
			if ( ! $is_utf8 && 2 === $record[0] && 0 !== $record[1] && 1 !== preg_match( '//u', $record[2] ) ) {
				$record[2] = self::latin1_to_utf8( $record[2] );
			}
			$kept[] = $record;
		}
		$records   = $kept;
		$records[] = array( 1, 90, "\x1B%G" );

		$has_version = false;
		foreach ( $records as $record ) {
			if ( 2 === $record[0] && 0 === $record[1] ) {
				$has_version = true;
			}
		}
		if ( ! $has_version ) {
			$records[] = array( 2, 0, pack( 'n', 4 ) );
		}

		foreach ( $fields as $key => $value ) {
			list( $dataset, $limit ) = self::IPTC_FIELDS[ $key ];
			$records                 = array_values(
				array_filter(
					$records,
					static function ( $record ) use ( $dataset ) {
						return ! ( 2 === $record[0] && $dataset === $record[1] );
					}
				)
			);
			$short = self::cut_utf8( $value, $limit );
			if ( $short !== $value ) {
				$truncated[] = $key;
			}
			$records[] = array( 2, $dataset, $short );
		}

		$resources = array();
		$placed    = false;
		foreach ( $state['resources'] as $resource ) {
			if ( 0x0425 === $resource['id'] ) {
				continue; // An old checksum of the IPTC data; it would no longer match.
			}
			if ( 0x0404 === $resource['id'] ) {
				if ( $placed ) {
					continue;
				}
				$resource['data'] = self::iim_build( $records );
				$placed           = true;
			}
			$resources[] = $resource;
		}
		if ( ! $placed ) {
			$resources[] = array(
				'id'   => 0x0404,
				'name' => "\0\0",
				'data' => self::iim_build( $records ),
			);
		}

		$data = self::PS_ID . self::ps_build( $resources );
		if ( strlen( $data ) > 0xFFFD ) {
			return null;
		}
		return array(
			'marker' => self::APP13,
			'data'   => $data,
		);
	}

	/**
	 * Parse Photoshop "8BIM" resource blocks.
	 *
	 * @param string $data Data after the "Photoshop 3.0" header.
	 * @return array|null Resources, or null if unreadable.
	 */
	private static function ps_parse( $data ) {
		$resources = array();
		$pos       = 0;
		$size      = strlen( $data );
		while ( $pos < $size ) {
			if ( '' === trim( substr( $data, $pos ), "\0" ) ) {
				break; // Trailing padding.
			}
			if ( $pos + 7 > $size || '8BIM' !== substr( $data, $pos, 4 ) ) {
				return null;
			}
			$id         = unpack( 'n', substr( $data, $pos + 4, 2 ) )[1];
			$name_field = 1 + ord( $data[ $pos + 6 ] );
			if ( $name_field % 2 ) {
				$name_field++;
			}
			$at = $pos + 6 + $name_field;
			if ( $at + 4 > $size ) {
				return null;
			}
			$length = unpack( 'N', substr( $data, $at, 4 ) )[1];
			$at    += 4;
			if ( $at + $length > $size ) {
				return null;
			}
			$resources[] = array(
				'id'   => $id,
				'name' => substr( $data, $pos + 6, $name_field ),
				'data' => substr( $data, $at, $length ),
			);
			$pos         = $at + $length + ( $length % 2 );
		}
		return $resources;
	}

	/**
	 * Build Photoshop "8BIM" resource blocks.
	 *
	 * @param array $resources Resources.
	 * @return string
	 */
	private static function ps_build( array $resources ) {
		$out = '';
		foreach ( $resources as $resource ) {
			$length = strlen( $resource['data'] );
			$out   .= '8BIM' . pack( 'n', $resource['id'] ) . $resource['name'] . pack( 'N', $length ) . $resource['data'] . ( $length % 2 ? "\0" : '' );
		}
		return $out;
	}

	/**
	 * Parse IPTC records.
	 *
	 * @param string $data Raw IPTC block.
	 * @return array|null List of array( record, dataset, value ), or null if unreadable.
	 */
	private static function iim_parse( $data ) {
		$records = array();
		$pos     = 0;
		$size    = strlen( $data );
		while ( $pos < $size ) {
			if ( "\x1C" !== $data[ $pos ] ) {
				if ( '' === trim( substr( $data, $pos ), "\0" ) ) {
					break;
				}
				return null;
			}
			if ( $pos + 5 > $size ) {
				return null;
			}
			$length = unpack( 'n', substr( $data, $pos + 3, 2 ) )[1];
			if ( $length & 0x8000 ) {
				return null; // Extended length: very rare, not supported.
			}
			if ( $pos + 5 + $length > $size ) {
				return null;
			}
			$records[] = array( ord( $data[ $pos + 1 ] ), ord( $data[ $pos + 2 ] ), substr( $data, $pos + 5, $length ) );
			$pos      += 5 + $length;
		}
		return $records;
	}

	/**
	 * Build an IPTC block. Records are sorted, as the standard requires.
	 *
	 * @param array $records Records.
	 * @return string
	 */
	private static function iim_build( array $records ) {
		$keyed = array();
		foreach ( $records as $i => $record ) {
			$keyed[ sprintf( '%03d%03d%05d', $record[0], $record[1], $i ) ] = $record;
		}
		ksort( $keyed, SORT_STRING );
		$out = '';
		foreach ( $keyed as $record ) {
			$out .= "\x1C" . chr( $record[0] ) . chr( $record[1] ) . pack( 'n', strlen( $record[2] ) ) . $record[2];
		}
		return $out;
	}

	// --------------------------------------------------------------------- XMP

	/**
	 * Load the existing XMP block, or start an empty one.
	 *
	 * @param array|null $segment XMP segment, if the file has one.
	 * @return array|string array( 'doc', 'descriptions' ), or a "skipped_..." reason.
	 */
	private static function read_xmp( $segment ) {
		if ( null === $segment ) {
			$packet = '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
				. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="' . self::NS_RDF . '">'
				. '<rdf:Description rdf:about=""/></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		} else {
			$packet = substr( $segment['data'], strlen( self::XMP_ID ) );
		}
		if ( ! class_exists( 'DOMDocument' ) ) {
			return 'skipped_no_xml_support';
		}
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $packet, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return 'skipped_unreadable';
		}
		$xpath = new DOMXPath( $doc );
		$xpath->registerNamespace( 'rdf', self::NS_RDF );
		$descriptions = $xpath->query( '//rdf:RDF/rdf:Description' );
		if ( ! $descriptions || 0 === $descriptions->length ) {
			return 'skipped_unreadable';
		}
		return array(
			'doc'          => $doc,
			'descriptions' => $descriptions,
		);
	}

	/**
	 * Where each ownership field lives in XMP: namespace, prefix, name.
	 *
	 * @param string $key Field name.
	 * @return string[]
	 */
	private static function xmp_property( $key ) {
		$map = array(
			'creator'    => array( self::NS_DC, 'dc', 'creator' ),
			'copyright'  => array( self::NS_DC, 'dc', 'rights' ),
			'credit'     => array( self::NS_PS, 'photoshop', 'Credit' ),
			'rights_url' => array( self::NS_RIGHTS, 'xmpRights', 'WebStatement' ),
		);
		return $map[ $key ];
	}

	/**
	 * Whether an XMP field already has a value.
	 *
	 * @param array|string $state From read_xmp().
	 * @param string       $key   Field name.
	 * @return bool
	 */
	private static function xmp_has( $state, $key ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		list( $ns, , $local ) = self::xmp_property( $key );
		foreach ( $state['descriptions'] as $description ) {
			if ( $description->hasAttributeNS( $ns, $local ) && '' !== trim( $description->getAttributeNS( $ns, $local ) ) ) {
				return true;
			}
			foreach ( $description->childNodes as $child ) {
				if ( XML_ELEMENT_NODE === $child->nodeType && $ns === $child->namespaceURI && $local === $child->localName && '' !== trim( $child->textContent ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Write fields into the XMP block and return the new segment.
	 *
	 * @param array $state  From read_xmp().
	 * @param array $fields Fields to write.
	 * @return array|null Segment, or null if too large.
	 */
	private static function write_xmp( array $state, array $fields ) {
		$doc   = $state['doc'];
		$first = $state['descriptions']->item( 0 );

		foreach ( $fields as $key => $value ) {
			list( $ns, $prefix, $local ) = self::xmp_property( $key );

			// Remove the old value wherever it is (as an attribute or as an element).
			foreach ( $state['descriptions'] as $description ) {
				if ( $description->hasAttributeNS( $ns, $local ) ) {
					$description->removeAttributeNS( $ns, $local );
				}
				$old = array();
				foreach ( $description->childNodes as $child ) {
					if ( XML_ELEMENT_NODE === $child->nodeType && $ns === $child->namespaceURI && $local === $child->localName ) {
						$old[] = $child;
					}
				}
				foreach ( $old as $child ) {
					$description->removeChild( $child );
				}
			}

			$element = $doc->createElementNS( $ns, $prefix . ':' . $local );
			if ( 'creator' === $key ) {
				$list = $doc->createElementNS( self::NS_RDF, 'rdf:Seq' );
				$item = $doc->createElementNS( self::NS_RDF, 'rdf:li' );
				$item->appendChild( $doc->createTextNode( $value ) );
				$list->appendChild( $item );
				$element->appendChild( $list );
			} elseif ( 'copyright' === $key ) {
				$list = $doc->createElementNS( self::NS_RDF, 'rdf:Alt' );
				$item = $doc->createElementNS( self::NS_RDF, 'rdf:li' );
				$item->setAttributeNS( self::NS_XML, 'xml:lang', 'x-default' );
				$item->appendChild( $doc->createTextNode( $value ) );
				$list->appendChild( $item );
				$element->appendChild( $list );
			} else {
				$element->appendChild( $doc->createTextNode( $value ) );
			}
			$first->appendChild( $element );
		}

		$xml  = preg_replace( '/^<\?xml[^>]*\?>\s*/', '', $doc->saveXML() );
		$data = self::XMP_ID . $xml;
		if ( strlen( $data ) > 0xFFFD ) {
			return null;
		}
		return array(
			'marker' => self::APP1,
			'data'   => $data,
		);
	}

	// ----------------------------------------------------------------- helpers

	/**
	 * Convert old Western European text (Latin-1) to UTF-8.
	 *
	 * @param string $text Latin-1 text.
	 * @return string
	 */
	private static function latin1_to_utf8( $text ) {
		$out    = '';
		$length = strlen( $text );
		for ( $i = 0; $i < $length; $i++ ) {
			$code = ord( $text[ $i ] );
			$out .= $code < 0x80 ? $text[ $i ] : chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return $out;
	}

	/**
	 * Shorten UTF-8 text to a number of bytes without breaking a character.
	 *
	 * @param string $text  Text.
	 * @param int    $bytes Maximum bytes.
	 * @return string
	 */
	private static function cut_utf8( $text, $bytes ) {
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}
		$text = substr( $text, 0, $bytes );
		for ( $i = 0; $i < 4 && 1 !== preg_match( '//u', $text ); $i++ ) {
			$text = substr( $text, 0, -1 );
		}
		return rtrim( $text );
	}
}
