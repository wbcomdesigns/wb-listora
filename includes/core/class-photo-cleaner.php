<?php
/**
 * Takes the hidden data out of a member's photo before it is stored.
 *
 * @package WBListora
 * @since   2.2.0
 */

namespace WBListora\Core;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A phone writes the place a photo was taken into the file: in EXIF, XMP or IPTC, sometimes
 * in a second picture behind the first. Only parts a picture needs to be shown are kept
 * (pixels, colours, animation, and which way is up). They are copied as they are, so nothing
 * is compressed again and no image library is needed.
 */
final class Photo_Cleaner {

	private const PNG_START = "\x89PNG\r\n\x1a\n";

	/** PNG parts that are not needed to read the picture, but change how it looks. */
	private const PNG_KEEP = array( 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'cICP', 'mDCV', 'cLLI', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT' );

	private const WEBP_KEEP = array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' );

	/**
	 * Clean an uploaded file in place. Call it on the temporary file: WordPress keeps the
	 * original beside its resized copies.
	 *
	 * @param string $path Absolute path.
	 * @return true|WP_Error An error means the photo must not be stored.
	 */
	public static function clean( string $path ) {
		wp_raise_memory_limit( 'image' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local temporary file.
		$bytes = '' === $path ? false : @file_get_contents( $path );
		$clean = is_string( $bytes ) ? self::cleaned( $bytes ) : null;

		if ( null === $clean ) {
			return new WP_Error( 'listora_photo_unreadable', __( 'This photo could not be read. Save it again as a JPEG and upload the copy.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		if ( false === $clean || ( $clean !== $bytes && strlen( $clean ) !== @file_put_contents( $path, $clean ) ) ) {
			return new WP_Error( 'listora_photo_location', __( 'This photo shows where it was taken, and that could not be removed. Save it again as a JPEG and upload the copy.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * The file without its hidden data.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null|false Null when the picture cannot be read, false when its location cannot be removed.
	 */
	private static function cleaned( string $bytes ) {
		if ( 0 === strpos( $bytes, "\xFF\xD8" ) ) {
			return self::jpeg( $bytes );
		}
		if ( 0 === strpos( $bytes, self::PNG_START ) ) {
			return self::png( $bytes );
		}
		if ( 0 === strpos( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return self::webp( $bytes );
		}
		if ( 0 === strpos( $bytes, 'GIF8' ) ) {
			return self::gif( $bytes );
		}
		// AVIF, or no picture at all, which WordPress refuses by its type.
		return self::has_location( $bytes ) ? false : $bytes;
	}

	/**
	 * JPEG: keep the picture, its colour profile and its rotation.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null
	 */
	private static function jpeg( string $bytes ) {
		$out     = "\xFF\xD8";
		$pos     = 2;
		$len     = strlen( $bytes );
		$picture = false;

		while ( $pos + 4 <= $len && "\xFF" === $bytes[ $pos ] ) {
			$marker = ord( $bytes[ $pos + 1 ] );
			if ( 0xFF === $marker ) { // Padding.
				++$pos;
				continue;
			}
			if ( 0xD9 === $marker ) {
				break;
			}
			$segment = substr( $bytes, $pos, 2 + self::number( 'n', $bytes, $pos + 2 ) );
			$pos    += strlen( $segment );
			$body    = substr( $segment, 4 );

			if ( 0xE1 === $marker && 0 === strpos( $body, "Exif\0\0" ) ) {
				$rotation = self::rotation( substr( $body, 6 ) );
				$out     .= '' === $rotation ? '' : "\xFF\xE1" . pack( 'n', 8 + strlen( $rotation ) ) . "Exif\0\0" . $rotation;
				continue;
			}
			$is_extra = 0xFE === $marker || ( $marker >= 0xE0 && $marker <= 0xEF );
			$is_shown = 0 === strpos( $body, "JFIF\0" ) || 0 === strpos( $body, "ICC_PROFILE\0" ) || 0 === strpos( $body, 'Adobe' );
			if ( $is_extra && ! $is_shown ) {
				continue;
			}
			$out .= $segment;

			if ( 0xDA === $marker ) { // The pixels follow, up to the next marker.
				$picture = true;
				$next    = preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $found, PREG_OFFSET_CAPTURE, $pos );
				if ( false === $next ) {
					return null;
				}
				$end  = $next ? $found[0][1] : $len;
				$out .= substr( $bytes, $pos, $end - $pos );
				$pos  = $end;
			}
		}

		// What comes after the end is dropped: phones put a second picture there, with its own location.
		return $picture ? $out . "\xFF\xD9" : null;
	}

	/**
	 * PNG: keep the parts that are needed or change how it looks.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null
	 */
	private static function png( string $bytes ) {
		$out     = self::PNG_START;
		$pos     = 8;
		$len     = strlen( $bytes );
		$picture = false;

		while ( $pos + 12 <= $len ) {
			$size = self::number( 'N', $bytes, $pos );
			$type = substr( $bytes, $pos + 4, 4 );
			if ( $pos + 12 + $size > $len || 'IEND' === $type ) {
				break;
			}
			if ( 'eXIf' === $type ) {
				$rotation = self::rotation( substr( $bytes, $pos + 8, $size ) );
				$out     .= '' === $rotation ? '' : self::png_part( 'eXIf', $rotation );
			} elseif ( ctype_upper( $type[0] ) || in_array( $type, self::PNG_KEEP, true ) ) {
				$out .= substr( $bytes, $pos, 12 + $size );
			}
			$picture = $picture || 'IDAT' === $type;
			$pos    += 12 + $size;
		}

		return $picture ? $out . self::png_part( 'IEND', '' ) : null;
	}

	/**
	 * One PNG part with its length and checksum.
	 *
	 * @param string $type Four letters.
	 * @param string $data Content.
	 * @return string
	 */
	private static function png_part( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/**
	 * WebP: keep the picture, its colours and its frames.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null
	 */
	private static function webp( string $bytes ) {
		$out     = '';
		$pos     = 12;
		$len     = strlen( $bytes );
		$picture = false;
		$rotated = false;

		while ( $pos + 8 <= $len ) {
			$type = substr( $bytes, $pos, 4 );
			$size = self::number( 'V', $bytes, $pos + 4 );
			if ( $pos + 8 + $size > $len ) {
				break;
			}
			if ( 'EXIF' === $type ) {
				// Some programs repeat the JPEG prefix here.
				$rotation = self::rotation( preg_replace( '/^Exif\0\0/', '', substr( $bytes, $pos + 8, $size ) ) );
				if ( '' !== $rotation ) {
					$rotated = true;
					$out    .= 'EXIF' . pack( 'V', strlen( $rotation ) ) . $rotation;
				}
			} elseif ( in_array( $type, self::WEBP_KEEP, true ) ) {
				$out    .= str_pad( substr( $bytes, $pos, 8 + $size ), 8 + $size + $size % 2, "\0" );
				$picture = $picture || in_array( $type, array( 'VP8 ', 'VP8L', 'ANMF' ), true );
			}
			$pos += 8 + $size + $size % 2;
		}

		if ( ! $picture ) {
			return null;
		}
		if ( 0 === strpos( $out, 'VP8X' ) ) { // Its flags say which parts follow: 8 is EXIF, 4 is XMP.
			$out[8] = ( $out[8] & "\xF3" ) | ( $rotated ? "\x08" : "\0" );
		}
		return 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
	}

	/**
	 * GIF: keep the frames, their timing and the loop.
	 *
	 * @param string $bytes File bytes.
	 * @return string|null
	 */
	private static function gif( string $bytes ) {
		$len = strlen( $bytes );
		if ( $len < 13 ) {
			return null;
		}
		$colours = static fn( int $flags ): int => $flags & 0x80 ? 3 * ( 2 << ( $flags & 7 ) ) : 0;
		$pos     = 13 + $colours( ord( $bytes[10] ) );
		$out     = substr( $bytes, 0, $pos );
		$picture = false;

		while ( $pos + 10 < $len ) {
			$start = $pos;
			if ( "\x2C" === $bytes[ $pos ] ) {
				$pos    += 11 + $colours( ord( $bytes[ $pos + 9 ] ) );
				$keep    = true;
				$picture = true;
			} elseif ( "\x21" === $bytes[ $pos ] ) {
				$keep = "\xF9" === $bytes[ $pos + 1 ] || "\x01" === $bytes[ $pos + 1 ]
					|| in_array( substr( $bytes, $pos + 3, 11 ), array( 'NETSCAPE2.0', 'ANIMEXTS1.0' ), true );
				$pos += 2;
			} else {
				break;
			}
			// Blocks of up to 255 bytes, each after its length, until an empty one.
			while ( $pos < $len && "\0" !== $bytes[ $pos ] ) {
				$pos += 1 + ord( $bytes[ $pos ] );
			}
			++$pos;
			$out .= $keep ? substr( $bytes, $start, $pos - $start ) : '';
		}

		return $picture ? $out . "\x3B" : null;
	}

	/**
	 * Whether a file this class cannot rewrite names a place. A match by chance is the safe mistake.
	 *
	 * @param string $bytes File bytes.
	 * @return bool
	 */
	private static function has_location( string $bytes ): bool {
		$xmp = strpos( $bytes, '<x:xmpmeta' );
		if ( false !== $xmp && preg_match( '/GPS|Location|City/', substr( $bytes, $xmp ) ) ) {
			return true;
		}
		$at = 0;
		for ( $i = 0; $i < 50; $i++ ) {
			if ( ! preg_match( '/II\x2A\0|MM\0\x2A/', $bytes, $found, PREG_OFFSET_CAPTURE, $at ) ) {
				return false;
			}
			if ( null !== self::tag( substr( $bytes, $found[0][1], 65536 ), 0x8825 ) ) {
				return true;
			}
			$at = $found[0][1] + 4;
		}
		return true; // No photo holds this many: a file made to keep the server busy.
	}

	/**
	 * An EXIF block that says which way is up and nothing else; '' for a photo that is upright.
	 *
	 * @param string $exif EXIF block, from its byte order mark.
	 * @return string
	 */
	private static function rotation( string $exif ): string {
		$turn = self::tag( $exif, 0x0112 );
		return null !== $turn && $turn > 1 && $turn < 9
			? "MM\0\x2A" . pack( 'NnnnNnnN', 8, 1, 0x0112, 3, 1, $turn, 0, 0 )
			: '';
	}

	/**
	 * The short value of a tag in the first directory of an EXIF block.
	 *
	 * @param string $exif EXIF block, from its byte order mark.
	 * @param int    $tag  Tag number.
	 * @return int|null Null when it is not there.
	 */
	private static function tag( string $exif, int $tag ): ?int {
		$little = 0 === strpos( $exif, 'II' );
		$short  = $little ? 'v' : 'n';
		$start  = self::number( $little ? 'V' : 'N', $exif, 4 );
		$count  = self::number( $short, $exif, $start );
		for ( $i = 0; $i < $count; $i++ ) {
			$at = $start + 2 + 12 * $i;
			if ( $at + 12 > strlen( $exif ) ) {
				return null;
			}
			if ( self::number( $short, $exif, $at ) === $tag ) {
				return self::number( $short, $exif, $at + 8 );
			}
		}
		return null;
	}

	/**
	 * A number in the file; 0 when the file ends before it.
	 *
	 * @param string $format unpack() format: n or v for 2 bytes, N or V for 4.
	 * @param string $bytes  File bytes.
	 * @param int    $at     Position.
	 * @return int
	 */
	private static function number( string $format, string $bytes, int $at ): int {
		$size  = 'n' === $format || 'v' === $format ? 2 : 4;
		$part  = substr( $bytes, $at, $size );
		$value = strlen( $part ) === $size ? unpack( $format, $part ) : false;
		return $value ? (int) $value[1] : 0;
	}
}
