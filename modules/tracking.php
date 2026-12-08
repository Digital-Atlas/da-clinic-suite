<?php
/**
 * Module: CTA Tracking (new in 3.5.0).
 *
 * Tags call-to-action links so Freshpaint can track them with one CSS selector on every Digital Atlas site,
 * whatever each site's booking URL is. The plugin sends nothing itself: Freshpaint's own click tracking picks the
 * click up, and the Freshpaint event decides where it goes (GA4 Proxy, ads).
 *
 *   class="dacs-cta-book-appointment"   which CTA this is. Freshpaint events match on this class.
 *   class="dacs-cta-at-header"          where it sits: top-bar, header, mobile-menu, footer or content
 *   data-dacs-cta / data-dacs-placement the same, for GTM and debugging. Freshpaint does not record
 *                                       data-* attributes (only class, id and href), so its selectors can't use them.
 *
 * Freshpaint event (one per site environment): da_book_appointment_click, type Click, CSS selector
 *   .dacs-cta-book-appointment
 *
 * A link counts as "book_appointment" when it points to a standard booking path (/schedule-appointment,
 * /book-appointment, /request-an-appointment …), a Phreesia URL, or a location's Booking Page URL on another site
 * (an external scheduler). Booking Page URLs on this site are ignored: they are often the location's own page.
 * Add rules or selectors with the dacs_cta_rules filter.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/** Default booking paths, matched against the start of a same-site link's path. */
function dacs_cta_default_booking_paths() {
	return array( '/schedule-appointment', '/schedule-an-appointment', '/book-appointment', '/book-an-appointment', '/request-appointment', '/request-an-appointment', '/book-online' );
}

/**
 * Rules sent to tracking.js. Each rule: cta (attribute value), urls (absolute URLs or site paths; a link matches
 * when its host matches and its path starts with the rule's path) and selectors (CSS, matched as-is).
 *
 * @return array[]
 */
function dacs_cta_rules() {
	$urls = dacs_cta_default_booking_paths();
	$self = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	if ( function_exists( 'dacs_get_locations' ) ) {
		foreach ( dacs_get_locations() as $loc ) {
			// Phreesia is always a booking link. A Booking Page URL counts only when it's on another site
			// (an external scheduler): many sites set it to the location's own page (/location/dover-nh/),
			// and tagging those would count every location link as a booking. Internal booking pages are
			// covered by the standard paths above.
			if ( $loc['phreesia_url'] !== '' ) $urls[] = $loc['phreesia_url'];
			$host = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( $loc['booking_url'], PHP_URL_HOST ) ) );
			if ( $loc['booking_url'] !== '' && $host !== '' && $host !== $self ) $urls[] = $loc['booking_url'];
		}
	}
	$global_phreesia = function_exists( 'dacs_opt' ) ? (string) dacs_opt( 'phreesia_url', '' ) : '';
	if ( $global_phreesia !== '' ) $urls[] = $global_phreesia;

	$rules = array(
		array(
			'cta'       => 'book_appointment',
			'urls'      => array_values( array_unique( array_filter( array_map( 'trim', $urls ) ) ) ),
			'selectors' => array(),
		),
	);
	return (array) apply_filters( 'dacs_cta_rules', $rules );
}

add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() ) return;
	wp_enqueue_script( 'dacs-tracking', DACS_URL . 'assets/tracking.js', array(), dacs_asset_ver( 'tracking.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
	wp_add_inline_script( 'dacs-tracking', 'window.dacsCta=' . wp_json_encode( array( 'rules' => dacs_cta_rules() ) ) . ';', 'before' );
} );
