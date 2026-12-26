<?php
/**
 * What Listora Pro adds: use cases, then every feature with its benefit. Pro has every row.
 *
 * Keep each line true to the docs in docs/website/.
 *
 * @package WBListora\Integrations
 */

defined( 'ABSPATH' ) || exit;

return array(
	'pro'    => 'Listora Pro',
	'intro'  => __( 'You have Listora Free, a complete directory. Pro adds paid listings, richer reviews, Google Maps and a place where buyers post what they need.', 'wb-listora' ),
	'docs'   => 'https://docs.wbcomdesigns.com/products/wb-listora/',
	'uses'   => array(
		array( 'money', __( 'Earn from your directory', 'wb-listora' ), __( 'Sell listing plans and featured places. Owners buy credits, and you decide what each plan costs.', 'wb-listora' ) ),
		array( 'message', __( 'Let buyers ask first', 'wb-listora' ), __( 'Visitors post what they need, businesses reply with an offer, and the visitor picks one.', 'wb-listora' ) ),
		array( 'star', __( 'Show reviews people trust', 'wb-listora' ), __( 'Rate what matters for each listing type, add photos to reviews and mark checked businesses.', 'wb-listora' ) ),
		array( 'map', __( 'Help visitors choose faster', 'wb-listora' ), __( 'Google Maps, a quick view from the list, and up to four listings side by side.', 'wb-listora' ) ),
		array( 'bell', __( 'Bring visitors back', 'wb-listora' ), __( 'Members save a search and get an email when a new listing matches.', 'wb-listora' ) ),
		array( 'shield', __( 'Run it with a team or a client', 'wb-listora' ), __( 'Give moderators their own role, see who did what, and show your own brand.', 'wb-listora' ) ),
	),
	'groups' => array(
		array(
			__( 'Search and maps', 'wb-listora' ),
			array(
				array( __( 'Listing grid, search and map', 'wb-listora' ), __( 'Visitors find a place by name, area or type.', 'wb-listora' ), true, 'feature-grid' ),
				array( __( 'OpenStreetMap', 'wb-listora' ), __( 'A map that needs no key.', 'wb-listora' ), true, 'feature-osm' ),
				array( __( 'Google Maps', 'wb-listora' ), __( 'Address suggestions and the map visitors know.', 'wb-listora' ), false, 'feature-google-maps' ),
				array( __( 'Quick view', 'wb-listora' ), __( 'Look inside a listing without leaving the list.', 'wb-listora' ), false, 'feature-quick-view' ),
				array( __( 'Endless scrolling', 'wb-listora' ), __( 'More listings load as visitors scroll.', 'wb-listora' ), false, 'feature-infinite-scroll' ),
				array( __( 'Saved searches with email alerts', 'wb-listora' ), __( 'New matches bring members back.', 'wb-listora' ), false, 'feature-saved-searches' ),
				array( __( 'Side-by-side comparison', 'wb-listora' ), __( 'Compare 2 to 4 listings in one table.', 'wb-listora' ), false, 'feature-compare' ),
				array( __( 'Search landing pages', 'wb-listora' ), __( 'A page for every type and place, ready for Google.', 'wb-listora' ), false, 'feature-pseo' ),
			),
		),
		array(
			__( 'Reviews and contact', 'wb-listora' ),
			array(
				array( __( 'Star ratings, replies and helpful votes', 'wb-listora' ), __( 'Honest feedback on every listing.', 'wb-listora' ), true, 'feature-star-ratings' ),
				array( __( 'Contact form', 'wb-listora' ), __( 'Visitors write to the owner, and every message is saved.', 'wb-listora' ), true, 'feature-lead-form' ),
				array( __( 'Ratings per topic', 'wb-listora' ), __( 'For example food, service and rooms.', 'wb-listora' ), false, 'feature-multi-criteria' ),
				array( __( 'Photos in reviews', 'wb-listora' ), __( 'Show the place as guests saw it.', 'wb-listora' ), false, 'feature-photo-reviews' ),
				array( __( 'Verified badges', 'wb-listora' ), __( 'Mark the businesses you have checked.', 'wb-listora' ), false, 'feature-verification' ),
				array( __( 'Notification digest', 'wb-listora' ), __( 'One summary email in place of many.', 'wb-listora' ), false, 'feature-digest' ),
			),
		),
		array(
			__( 'Payments', 'wb-listora' ),
			array(
				array( __( 'Member submissions', 'wb-listora' ), __( 'Owners add listings without wp-admin.', 'wb-listora' ), true, 'feature-submission' ),
				array( __( 'Featured listings', 'wb-listora' ), __( 'Put chosen listings first.', 'wb-listora' ), true, 'feature-featured' ),
				array( __( 'Credits with full history', 'wb-listora' ), __( 'Owners buy credits and spend them on listings.', 'wb-listora' ), false, 'feature-credits' ),
				array( __( 'Pricing plans', 'wb-listora' ), __( 'Set length, placement and extras per plan.', 'wb-listora' ), false, 'feature-plans' ),
				array( __( 'Coupons', 'wb-listora' ), __( 'Run a sale on your own listings.', 'wb-listora' ), false, 'feature-coupons' ),
				array( __( 'Payment webhooks', 'wb-listora' ), __( 'Connect a payment service you already use.', 'wb-listora' ), false, 'feature-webhooks-in' ),
			),
		),
		array(
			__( 'Community', 'wb-listora' ),
			array(
				array( __( 'BuddyPress and BuddyBoss', 'wb-listora' ), __( 'Listings appear in activity and on profiles.', 'wb-listora' ), false, 'feature-buddypress' ),
				array( __( 'Posted needs', 'wb-listora' ), __( 'Visitors describe what they are looking for.', 'wb-listora' ), false, 'feature-reverse-listings' ),
				array( __( 'Offers from businesses', 'wb-listora' ), __( 'Owners reply, and the visitor accepts or declines.', 'wb-listora' ), false, 'feature-vendor-responses' ),
			),
		),
		array(
			__( 'Running the site', 'wb-listora' ),
			array(
				array( __( 'Setup wizard', 'wb-listora' ), __( 'Pages, map and types ready in minutes.', 'wb-listora' ), true, 'feature-settings-wizard' ),
				array( __( 'Activity history', 'wb-listora' ), __( 'See who changed what in the last 90 days.', 'wb-listora' ), false, 'feature-audit-log' ),
				array( __( 'Outgoing webhooks', 'wb-listora' ), __( 'Send events to Zapier and other services.', 'wb-listora' ), false, 'feature-webhooks-out' ),
				array( __( 'Moderator role', 'wb-listora' ), __( 'Share the review work fairly in a team.', 'wb-listora' ), false, 'feature-moderators' ),
				array( __( 'Private and coming-soon mode', 'wb-listora' ), __( 'Build in private and open when ready.', 'wb-listora' ), false, 'feature-visibility' ),
				array( __( 'Analytics', 'wb-listora' ), __( 'See views, searches and leads.', 'wb-listora' ), false, 'feature-analytics' ),
				array( __( 'Google Places import', 'wb-listora' ), __( 'Start with real places, not an empty site.', 'wb-listora' ), false, 'feature-google-places' ),
				array( __( 'Importers from other directory plugins', 'wb-listora' ), __( 'Move from GeoDirectory, HivePress or Directorist.', 'wb-listora' ), true, 'feature-migrators' ),
				array( __( 'Visual CSV mapping', 'wb-listora' ), __( 'Match your spreadsheet columns by hand.', 'wb-listora' ), false, 'feature-csv-mapper' ),
				array( __( 'White label', 'wb-listora' ), __( 'Your name on every screen, not ours.', 'wb-listora' ), false, 'feature-white-label' ),
			),
		),
	),
);
