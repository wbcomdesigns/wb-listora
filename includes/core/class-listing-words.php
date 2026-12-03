<?php
/**
 * What the site calls a listing: "Business / Businesses", "Job / Jobs".
 *
 * Swaps the word in Listora's own text (Free and Pro text domains) once the
 * owner sets it under Settings > General. Only the words change: URL slugs and
 * stored data stay as they are. Each string goes through after translation, so
 * on a translated site only text still showing the English word changes.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Listing_Words class.
 */
class Listing_Words {

	const DEFAULT_ONE  = 'Listing';
	const DEFAULT_MANY = 'Listings';

	/**
	 * Word => replacement, empty when the owner kept the defaults.
	 *
	 * @var array<string,string>
	 */
	private static $map = array();

	/**
	 * When true, text passes through unchanged (the setting's own rows).
	 *
	 * @var bool
	 */
	public static $paused = false;

	/**
	 * Hook the swap for both text domains, only when a custom word is set.
	 */
	public static function init(): void {
		$one  = trim( (string) wb_listora_get_setting( 'label_singular', self::DEFAULT_ONE ) );
		$many = trim( (string) wb_listora_get_setting( 'label_plural', self::DEFAULT_MANY ) );
		$one  = '' === $one ? self::DEFAULT_ONE : $one;
		$many = '' === $many ? self::DEFAULT_MANY : $many;
		if ( self::DEFAULT_ONE === $one && self::DEFAULT_MANY === $many ) {
			return;
		}

		self::$map = array(
			'Listings' => $many,
			'listings' => mb_strtolower( $many ),
			'Listing'  => $one,
			'listing'  => mb_strtolower( $one ),
		);

		foreach ( array( 'wb-listora', 'wb-listora-pro' ) as $domain ) {
			add_filter( "gettext_{$domain}", array( __CLASS__, 'swap' ), 20 );
			add_filter( "gettext_with_context_{$domain}", array( __CLASS__, 'swap' ), 20 );
			add_filter( "ngettext_{$domain}", array( __CLASS__, 'swap' ), 20 );
			add_filter( "ngettext_with_context_{$domain}", array( __CLASS__, 'swap' ), 20 );
		}
	}

	/**
	 * Replace whole words only; never inside a slug, path, key or placeholder
	 * ("/listing/", "listing-category", "listora_listing", "{listings}", "%listing%",
	 * "listing.created", "?x=listing" stay). "a listing" follows the new word: "an event".
	 *
	 * @param string $text Translated text.
	 * @return string
	 */
	public static function swap( $text ) {
		if ( self::$paused || ! is_string( $text ) || false === stripos( $text, 'listing' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'~(\b[Aa] )?(?<![/\-_\w{%=])(?<!=["\'])(?<!\w\.)(Listings|listings|Listing|listing)(?![/\-_\w}%=]|\.\w)~',
			static function ( $m ) {
				$word    = self::$map[ $m[2] ];
				$article = $m[1];
				// "Event", "Ad", "Hour" take "an"; "Unit", "Euro deal", "One-off" keep "a".
				if ( '' !== $article && preg_match( '/^(?!eu|one|uni|use|usu)([aeiou]|hour|honou?r)/i', $word ) ) {
					$article = $article[0] . 'n ';
				}
				return $article . $word;
			},
			$text
		);
	}
}
