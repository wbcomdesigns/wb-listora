<?php
/**
 * What each ability input means, for AI tools. Used where the REST route gives no description.
 *
 * Looked up as "ability.input", then "first part of the route/input", then "input".
 *
 * @package WBListora\Core
 */

defined( 'ABSPATH' ) || exit;

return array(
	// Ids.
	'run_id'                            => __( 'The run_id that run-migration answered with.', 'wb-listora' ),
	'submit/id'                         => __( 'Listing id.', 'wb-listora' ),
	'listings/id'                       => __( 'Listing id.', 'wb-listora' ),
	'reviews/id'                        => __( 'Review id.', 'wb-listora' ),
	'services/id'                       => __( 'Service id.', 'wb-listora' ),
	'leads/id'                          => __( 'Message id, from list-leads.', 'wb-listora' ),
	'claims/id'                         => __( 'Claim id, from list-claims.', 'wb-listora' ),
	'id'                                => __( 'Id of the item.', 'wb-listora' ),
	'resend-notification.id'            => __( 'Id of the email, from get-notification-log.', 'wb-listora' ),
	'event'                             => __( 'Key of the email, from get-email-templates.', 'wb-listora' ),
	'reset-settings.keys'               => __( 'Setting names to reset, as export-settings names them. Empty, with options empty too: all settings.', 'wb-listora' ),
	'reset-settings.options'            => __( 'Names of settings kept on their own, such as wb_listora_pro_visibility.', 'wb-listora' ),
	'listing_id'                        => __( 'Listing id.', 'wb-listora' ),
	'user_id'                           => __( 'Member id.', 'wb-listora' ),
	'space_id'                          => __( 'Space id.', 'wb-listora' ),
	'image_id'                          => __( 'Media id of the picture.', 'wb-listora' ),
	'featured_image'                    => __( 'Media id of the main picture.', 'wb-listora' ),
	'plan_id'                           => __( 'Plan id, from list-plans.', 'wb-listora' ),
	'ids'                               => __( 'Ids to compare, separated by commas.', 'wb-listora' ),

	// Lists.
	'page'                              => __( 'Page of results, from 1.', 'wb-listora' ),
	'per_page'                          => __( 'Results per page.', 'wb-listora' ),
	'limit'                             => __( 'How many results at most.', 'wb-listora' ),
	'search'                            => __( 'Words to look for.', 'wb-listora' ),
	'q'                                 => __( 'Words to look for.', 'wb-listora' ),
	'sort'                              => __( 'Order of the results.', 'wb-listora' ),
	'date_from'                         => __( 'From this day, YYYY-MM-DD.', 'wb-listora' ),
	'date_to'                           => __( 'Up to this day, YYYY-MM-DD.', 'wb-listora' ),
	'after'                             => __( 'Only after this time, such as 2026-10-01T00:00:00Z.', 'wb-listora' ),
	'before'                            => __( 'Only before this time, such as 2026-10-31T00:00:00Z.', 'wb-listora' ),
	'list-review-queue.rating'          => __( 'Only reviews with this many stars, 1 to 5.', 'wb-listora' ),
	'list-review-queue.reply'           => __( 'Only reviews with (yes) or without (no) an owner reply.', 'wb-listora' ),
	'list-review-queue.reported'        => __( 'Only reviews somebody reported.', 'wb-listora' ),

	// Search.
	'keyword'                           => __( 'Words to look for in the listings.', 'wb-listora' ),
	'search-listings.type'              => __( 'Slug of a listing type, from list-listing-types.', 'wb-listora' ),
	'search-listings.category'          => __( 'Category id, slug or name.', 'wb-listora' ),
	'search-listings.location'          => __( 'Location id, slug or name, such as a city.', 'wb-listora' ),
	'search-listings.features'          => __( 'Feature ids or slugs, separated by commas.', 'wb-listora' ),
	'search-listings.tags'              => __( 'Tag ids or slugs, separated by commas.', 'wb-listora' ),
	'search-services.category'          => __( 'Slug or id of a service category.', 'wb-listora' ),
	'lat'                               => __( 'Latitude of the place.', 'wb-listora' ),
	'lng'                               => __( 'Longitude of the place.', 'wb-listora' ),
	'radius'                            => __( 'Distance from lat and lng, in radius_unit. 0 is no limit.', 'wb-listora' ),
	'radius_unit'                       => __( 'Kilometres or miles.', 'wb-listora' ),
	'bounds'                            => __( 'Map area: its north-east and south-west corners. All four numbers are needed.', 'wb-listora' ),
	'min_rating'                        => __( 'Lowest average rating, 0 to 5.', 'wb-listora' ),
	'open_now'                          => __( 'Only listings that are open now.', 'wb-listora' ),
	'facets'                            => __( 'Also count the results per filter.', 'wb-listora' ),
	'price_min'                         => __( 'Lowest price.', 'wb-listora' ),
	'price_max'                         => __( 'Highest price.', 'wb-listora' ),
	'check-duplicate-listing.type'      => __( 'Slug of the listing type.', 'wb-listora' ),

	// Texts.
	'title'                             => __( 'Title, plain text.', 'wb-listora' ),
	'description'                       => __( 'Description.', 'wb-listora' ),
	'name'                              => __( 'Name, plain text.', 'wb-listora' ),
	'contact-listing-owner.name'        => __( 'Name of the person who writes.', 'wb-listora' ),
	'email'                             => __( 'Email address the owner can answer to.', 'wb-listora' ),
	'phone'                             => __( 'Phone number.', 'wb-listora' ),
	'website'                           => __( 'Website address.', 'wb-listora' ),
	'message'                           => __( 'Text of the message.', 'wb-listora' ),
	'content'                           => __( 'Text to publish.', 'wb-listora' ),
	'reply'                             => __( 'Text of the reply. It is emailed to the person who wrote.', 'wb-listora' ),
	'reason'                            => __( 'The reason.', 'wb-listora' ),
	'suspend-member.reason'             => __( 'Why the member is suspended.', 'wb-listora' ),
	'details'                           => __( 'More about the problem.', 'wb-listora' ),
	'admin_notes'                       => __( 'Note from the site team about this decision.', 'wb-listora' ),
	'proof_text'                        => __( 'How the person can prove the business is theirs.', 'wb-listora' ),
	'display_name'                      => __( 'Name shown on the site.', 'wb-listora' ),
	'first_name'                        => __( 'First name.', 'wb-listora' ),
	'last_name'                         => __( 'Last name.', 'wb-listora' ),
	'update-my-profile.description'     => __( 'Short text about the member.', 'wb-listora' ),
	'collection'                        => __( 'Name of the list to save it in.', 'wb-listora' ),

	// Listings.
	'listing_type'                      => __( 'Slug of a listing type, from list-listing-types.', 'wb-listora' ),
	'category'                          => __( 'Category id.', 'wb-listora' ),
	'categories'                        => __( 'Category ids.', 'wb-listora' ),
	'features'                          => __( 'Feature ids.', 'wb-listora' ),
	'tags'                              => __( 'Tags, separated by commas.', 'wb-listora' ),
	'video'                             => __( 'Address of a video page, such as YouTube or Vimeo.', 'wb-listora' ),
	'agree_terms'                       => __( 'Whether the terms were accepted. Needed to publish when the site has terms.', 'wb-listora' ),
	'submit-listing.listing_id'         => __( 'Id of a draft to continue. Leave out for a new listing.', 'wb-listora' ),
	'confirmed_not_duplicate'           => __( 'Send true to add it although a similar listing exists.', 'wb-listora' ),
	'duplicate_explanation'             => __( 'Why it is not the same as the similar listing.', 'wb-listora' ),

	// Reviews and services.
	'overall_rating'                    => __( 'Stars, 1 to 5.', 'wb-listora' ),
	'price'                             => __( 'Price, a number without the currency.', 'wb-listora' ),
	'price_type'                        => __( 'How the price is meant.', 'wb-listora' ),
	'duration_minutes'                  => __( 'How long it takes, in minutes.', 'wb-listora' ),
	'reorder-services.order'            => __( 'All service ids of the listing, in the new order.', 'wb-listora' ),
	'status'                            => __( 'State of the item.', 'wb-listora' ),
	'list-services.status'              => __( 'Only services in this state.', 'wb-listora' ),
	'list-my-listings.status'           => __( 'Only listings in this state. Empty for all.', 'wb-listora' ),
	'list-review-queue.status'          => __( 'Only reviews in this state.', 'wb-listora' ),
	'list-claims.status'                => __( 'Only claims in this state. Empty for all.', 'wb-listora' ),
	'decide-claim.status'               => __( 'The decision. An approved claim gives the listing to the person who claimed it.', 'wb-listora' ),

	// Listing types.
	'slug'                              => __( 'Slug of the item.', 'wb-listora' ),
	'listing-types/slug'                => __( 'Slug of the listing type.', 'wb-listora' ),
	'listing-types/status'              => __( 'active shows the type to visitors, draft hides it.', 'wb-listora' ),
	'listing-types/categories'          => __( 'Ids of the categories this type offers.', 'wb-listora' ),
	'listing-types/features'            => __( 'Ids of the features this type offers.', 'wb-listora' ),
	'schema_type'                       => __( 'Schema.org type for search engines, such as LocalBusiness.', 'wb-listora' ),
	'icon'                              => __( 'Lucide icon name, such as map-pin.', 'wb-listora' ),
	'color'                             => __( 'Colour as a hex code, such as #0073aa.', 'wb-listora' ),
	'map_enabled'                       => __( 'Whether these listings have a map.', 'wb-listora' ),
	'review_enabled'                    => __( 'Whether these listings can be reviewed.', 'wb-listora' ),
	'reviews'                           => __( 'Reviews for this type: on, off, or global to follow the site setting.', 'wb-listora' ),
	'services_enabled'                  => __( 'Whether these listings can have services.', 'wb-listora' ),
	'submission_enabled'                => __( 'Whether members can add listings of this type.', 'wb-listora' ),
	'moderation'                        => __( 'Whether new listings wait for approval. global follows the site setting.', 'wb-listora' ),
	'expiration_days'                   => __( 'Days until a listing expires.', 'wb-listora' ),
	'is_default_type'                   => __( 'Whether this is the type offered first.', 'wb-listora' ),
	'field_groups'                      => __( 'All groups of fields, as get-listing-type-fields shows them. Replaces the saved ones.', 'wb-listora' ),

	// Emails.
	'event_key'                         => __( 'Key of the email, such as listing_submitted.', 'wb-listora' ),
	'recipient_email'                   => __( 'Address the test email goes to.', 'wb-listora' ),
);
