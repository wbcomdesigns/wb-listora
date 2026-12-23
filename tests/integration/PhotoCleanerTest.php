<?php
/**
 * A member's photo is stored without the place it was taken.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Photo_Cleaner;

/**
 * @group listora
 */
class PhotoCleanerTest extends WP_UnitTestCase {

	private const XMP = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:li exif:GPSLatitude="12,58N" photoshop:City="Bengaluru"/></x:xmpmeta>';

	/** @var string[] */
	private array $files = array();

	public function tear_down() {
		array_map( 'wp_delete_file', $this->files );
		parent::tear_down();
	}

	/** EXIF with a rotation and 12 58 N, 77 35 E. */
	private static function exif( int $turn = 1 ): string {
		$rational = static fn( array $n ): string => implode( '', array_map( static fn( $x ) => pack( 'NN', $x, 1 ), $n ) );
		$entry    = static fn( int $tag, int $type, int $count, string $value ): string => pack( 'nnN', $tag, $type, $count ) . $value;
		$gps      = 8 + 2 + 24 + 4;
		$data     = $gps + 2 + 48 + 4;
		return "MM\0\x2A" . pack( 'Nn', 8, 2 ) . $entry( 0x0112, 3, 1, pack( 'nn', $turn, 0 ) ) . $entry( 0x8825, 4, 1, pack( 'N', $gps ) ) . pack( 'N', 0 )
			. pack( 'n', 4 ) . $entry( 1, 2, 2, "N\0\0\0" ) . $entry( 2, 5, 3, pack( 'N', $data ) ) . $entry( 3, 2, 2, "E\0\0\0" ) . $entry( 4, 5, 3, pack( 'N', $data + 24 ) ) . pack( 'N', 0 )
			. $rational( array( 12, 58, 0 ) ) . $rational( array( 77, 35, 0 ) );
	}

	/** Pixels of a new picture: red above, blue below. */
	private static function picture( string $format ): string {
		$img = imagecreatetruecolor( 60, 40 );
		imagefilledrectangle( $img, 0, 0, 59, 19, imagecolorallocate( $img, 220, 20, 20 ) );
		imagefilledrectangle( $img, 0, 20, 59, 39, imagecolorallocate( $img, 20, 20, 220 ) );
		ob_start();
		( 'image' . $format )( $img );
		return (string) ob_get_clean();
	}

	private static function jpeg_part( int $marker, string $data ): string {
		return "\xFF" . chr( $marker ) . pack( 'n', 2 + strlen( $data ) ) . $data;
	}

	private static function png_part( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/** A WebP with the extended header, as cameras write it. */
	private static function webp( array $parts ): string {
		$pad  = static fn( string $d ): string => strlen( $d ) % 2 ? $d . "\0" : $d;
		$body = 'VP8X' . pack( 'V', 10 ) . "\x0C\0\0\0" . "\x3B\0\0\x27\0\0" . substr( self::picture( 'webp' ), 12 );
		foreach ( $parts as $type => $data ) {
			$body .= $type . pack( 'V', strlen( $data ) ) . $pad( $data );
		}
		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	private function file( string $bytes, string $extension ): string {
		$path = wp_tempnam( 'photo' ) . '.' . $extension;
		file_put_contents( $path, $bytes );
		$this->files[] = $path;
		return $path;
	}

	public function photos(): array {
		$jpeg = self::picture( 'jpeg' );
		$with = static fn( string $parts ): string => substr( $jpeg, 0, 2 ) . $parts . substr( $jpeg, 2 );
		$png  = self::picture( 'png' );
		$gif  = self::picture( 'gif' );
		$iptc = "Photoshop 3.0\0" . '8BIM' . pack( 'nnN', 0x0404, 0, 14 ) . "\x1C\x02\x5A\0\x09Bengaluru";
		return array(
			'JPEG, EXIF'                 => array( $with( self::jpeg_part( 0xE1, "Exif\0\0" . self::exif() ) ), 'jpg' ),
			'JPEG, only XMP'             => array( $with( self::jpeg_part( 0xE1, "http://ns.adobe.com/xap/1.0/\0" . self::XMP ) ), 'jpg' ),
			'JPEG, only a place name'    => array( $with( self::jpeg_part( 0xED, $iptc ) ), 'jpg' ),
			'JPEG, a second one behind'  => array( $jpeg . $with( self::jpeg_part( 0xE1, "Exif\0\0" . self::exif() ) ), 'jpg' ),
			'PNG, EXIF and XMP'          => array( substr( $png, 0, 33 ) . self::png_part( 'eXIf', self::exif() ) . self::png_part( 'iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . self::XMP ) . substr( $png, 33 ), 'png' ),
			'WebP, EXIF and XMP'         => array( self::webp( array( 'EXIF' => self::exif(), 'XMP ' => self::XMP ) ), 'webp' ),
			'GIF, XMP and a comment'     => array( substr( $gif, 0, -1 ) . "\x21\xFF\x0BXMP DataXMP" . chr( strlen( self::XMP ) ) . self::XMP . "\0\x21\xFE\x09Bengaluru\0\x3B", 'gif' ),
		);
	}

	/**
	 * @dataProvider photos
	 */
	public function test_the_place_is_gone_and_the_picture_is_the_same( string $bytes, string $extension ) {
		$path   = $this->file( $bytes, $extension );
		$places = '/GPS|Bengaluru|\x88\x25\0\x04/';
		$this->assertMatchesRegularExpression( $places, $bytes, 'The test photo has a place.' );
		$before = imagecreatefromstring( $bytes );

		$this->assertTrue( Photo_Cleaner::clean( $path ) );

		$clean = file_get_contents( $path );
		$this->assertDoesNotMatchRegularExpression( $places, $clean );
		$this->assertLessThan( strlen( $bytes ), strlen( $clean ) );
		$after = imagecreatefromstring( $clean );
		foreach ( array( 5, 35 ) as $y ) {
			$this->assertSame( imagecolorat( $before, 30, $y ), imagecolorat( $after, 30, $y ) );
		}
		// Cleaning again changes nothing.
		$this->assertTrue( Photo_Cleaner::clean( $path ) );
		$this->assertSame( $clean, file_get_contents( $path ) );
	}

	public function test_a_rotated_photo_stays_upright_and_every_stored_file_is_clean() {
		$jpeg = self::picture( 'jpeg' );
		$path = $this->file( substr( $jpeg, 0, 2 ) . self::jpeg_part( 0xE1, "Exif\0\0" . self::exif( 6 ) ) . substr( $jpeg, 2 ), 'jpg' );
		$this->assertTrue( Photo_Cleaner::clean( $path ) );
		$this->assertSame( 6, exif_read_data( $path )['Orientation'] );
		$this->assertArrayNotHasKey( 'GPS', exif_read_data( $path, null, true ) );

		add_image_size( 'listora_test_small', 20, 20, true );
		$id    = self::factory()->attachment->create_upload_object( $path );
		$sizes = array_unique( array( get_attached_file( $id ), wp_get_original_image_path( $id ) ) );
		remove_image_size( 'listora_test_small' );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( array( 40, 60 ), array( $meta['width'], $meta['height'] ), 'WordPress turned it upright.' );
		foreach ( $meta['sizes'] as $size ) {
			$sizes[] = dirname( $sizes[0] ) . '/' . $size['file'];
		}
		$this->assertGreaterThan( 2, count( $sizes ) );
		foreach ( $sizes as $file ) {
			$this->assertStringNotContainsString( "\x88\x25", substr( file_get_contents( $file ), 0, 400 ), $file );
		}
		wp_delete_attachment( $id, true );
	}

	public function test_rotation_stays_in_png_and_webp() {
		$png = self::picture( 'png' );
		foreach ( array(
			'png'  => substr( $png, 0, 33 ) . self::png_part( 'eXIf', self::exif( 8 ) ) . substr( $png, 33 ),
			'webp' => self::webp( array( 'EXIF' => self::exif( 8 ) ) ),
		) as $extension => $bytes ) {
			$path = $this->file( $bytes, $extension );
			$this->assertTrue( Photo_Cleaner::clean( $path ) );
			$clean = file_get_contents( $path );
			$this->assertStringContainsString( "\x01\x12\0\x03\0\0\0\x01\0\x08", $clean );
			$this->assertStringNotContainsString( "\x88\x25", $clean );
			$this->assertNotFalse( imagecreatefromstring( $clean ) );
		}
	}

	public function test_an_animated_gif_keeps_its_frames_and_its_loop() {
		$gif   = self::picture( 'gif' );
		$head  = 13 + 3 * ( 2 << ( ord( $gif[10] ) & 7 ) );
		$frame = "\x21\xF9\x04\0\x0A\0\0\0" . substr( $gif, $head, -1 );
		$loop  = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\0\0\0";
		$clean = substr( $gif, 0, $head ) . $loop . $frame . $frame . "\x3B";
		$path  = $this->file( substr( $gif, 0, $head ) . $loop . "\x21\xFE\x09Bengaluru\0" . $frame . $frame . "\x3B", 'gif' );
		$this->assertTrue( Photo_Cleaner::clean( $path ) );
		$this->assertSame( $clean, file_get_contents( $path ) );
	}

	public function test_a_photo_without_hidden_data_is_not_changed() {
		foreach ( array( 'png', 'webp', 'gif' ) as $format ) {
			$bytes = self::picture( $format );
			$path  = $this->file( $bytes, $format );
			$this->assertTrue( Photo_Cleaner::clean( $path ) );
			$this->assertSame( $bytes, file_get_contents( $path ), $format );
		}
	}

	public function test_what_cannot_be_cleaned_is_refused() {
		$avif = "\0\0\0\x20ftypavif" . str_repeat( "\0", 20 );
		$this->assertTrue( Photo_Cleaner::clean( $this->file( $avif, 'avif' ) ), 'An AVIF without a place is fine.' );
		foreach ( array( $avif . self::exif(), $avif . self::XMP ) as $bytes ) {
			$this->assertSame( 'listora_photo_location', Photo_Cleaner::clean( $this->file( $bytes, 'avif' ) )->get_error_code() );
		}
		foreach ( array( "\xFF\xD8\xFF\xE1", "\x89PNG\r\n\x1a\n", 'RIFF    WEBP', 'GIF89a' ) as $broken ) {
			$this->assertSame( 'listora_photo_unreadable', Photo_Cleaner::clean( $this->file( $broken, 'jpg' ) )->get_error_code() );
		}
		$this->assertWPError( Photo_Cleaner::clean( '' ) );
	}

	public function test_a_file_made_to_keep_the_server_busy_is_refused_quickly() {
		$path  = $this->file( str_repeat( "II*\0\x08\0\0\0", 250000 ), 'jpg' ); // 2 MB; took minutes.
		$start = microtime( true );
		$this->assertWPError( Photo_Cleaner::clean( $path ) );
		$this->assertLessThan( 5, microtime( true ) - $start );
	}

	public function test_the_upload_route_cleans_before_wordpress_stores() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( $bytes ) = $this->photos()['JPEG, EXIF'];
		$path          = $this->file( $bytes, 'jpg' );
		$request       = new WP_REST_Request( 'POST', '/' . WB_LISTORA_REST_NAMESPACE . '/media' );
		$request->set_file_params( array( 'file' => array( 'name' => 'a.jpg', 'type' => 'image/jpeg', 'tmp_name' => $path, 'error' => 0, 'size' => strlen( $bytes ) ) ) );
		$_FILES = $request->get_file_params();
		// WordPress then refuses it, as PHP did not receive this file; what matters is what it was handed.
		rest_do_request( $request );
		$this->assertStringNotContainsString( "\x88\x25", file_get_contents( $path ) );
		$_FILES = array();
	}
}
