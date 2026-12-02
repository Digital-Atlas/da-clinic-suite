<?php
/**
 * Module: Reviews (replaces FFD Location Reviews Sync v3.2).
 *
 * Google reviews from the Forefront Dermatology Reviews API (partner v1), mirrored into a local table so pages
 * never call the API while a visitor waits, and the key never leaves the server.
 *
 *  - Subjects: each provider post has a "Reviews Subject" (a typed id such as provider:157). Empty ones are
 *    filled by name from the API's /providers list on sync. [clinic_reviews subject="clinic:496"] works anywhere.
 *  - Sync (daily, WP-Cron, or "Sync now"): resolve each subject's Google listings (de-duplicated on
 *    canonical_listing_id), walk the cursor of any listing not stored yet, then apply /reviews/changes since the
 *    last run: edits are updated and tombstones (removed on Google) deleted. Listings no subject uses are dropped.
 *  - Display: [clinic_reviews] and [clinic_review_summary], with the old plugin's markup and ffd-* classes, so
 *    existing styling and page content carry over. Load More reads the local table through a public REST route.
 *  - Schema: aggregateRating plus the latest reviews on the provider's JSON-LD node (dacs_schema_provider).
 *
 * Every review Google serves is stored and counted, including rating-only ones (comment null). The list can hide
 * those (Clinic Settings → Reviews), but the average and count always cover all of them, so they match Google.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const DACS_REVIEWS_API    = 'https://forefrontdermatology.com/api/partner/v1';
const DACS_REVIEWS_DB_VER = '1';
const DACS_REVIEWS_CRON   = 'dacs_reviews_sync';
const DACS_REVIEWS_STATE  = 'dacs_reviews_state';
const DACS_REVIEWS_META   = 'dacs_reviews_subject';

/* ------------------------------------------------------------------------------------------------------------
 * Basics
 * --------------------------------------------------------------------------------------------------------- */

function dacs_reviews_table() {
	global $wpdb;
	return $wpdb->prefix . 'dacs_reviews';
}

function dacs_reviews_provider_post_type() {
	return (string) apply_filters( 'dacs_provider_post_type', 'team' );
}

function dacs_reviews_api_key() {
	if ( defined( 'DACS_REVIEWS_API_KEY' ) && DACS_REVIEWS_API_KEY ) return trim( (string) DACS_REVIEWS_API_KEY );
	return trim( (string) dacs_opt( 'dacs_reviews_api_key', '' ) );
}

/** A typed id the API understands (listing:12, clinic:496, location:26, provider:157), or ''. */
function dacs_reviews_clean_subject( $s ) {
	$s = strtolower( trim( (string) $s ) );
	return preg_match( '/^(listing|clinic|location|provider):[1-9][0-9]*$/', $s ) ? $s : '';
}

function dacs_reviews_state() {
	$s = get_option( DACS_REVIEWS_STATE, array() );
	return wp_parse_args( is_array( $s ) ? $s : array(), array(
		'subjects' => array(), // typed id => name, listings (canonical ids), checked, error
		'canon'    => array(), // any listing id => canonical listing id
		'listings' => array(), // canonical listing id => seeded (time), api_count
		'since'    => '',      // change feed position (newest changed_at applied)
		'last_run' => 0,
		'last_ok'  => 0,
		'error'    => '',
		'log'      => array(),
	) );
}

function dacs_reviews_save_state( $state ) {
	update_option( DACS_REVIEWS_STATE, $state, false );
}

/** Create or update the reviews table. */
function dacs_reviews_install() {
	if ( get_option( 'dacs_reviews_db' ) === DACS_REVIEWS_DB_VER ) return;
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t = dacs_reviews_table();
	dbDelta( "CREATE TABLE {$t} (
		gid_hash char(32) NOT NULL,
		google_review_id varchar(255) NOT NULL,
		listing_id bigint(20) unsigned NOT NULL,
		review_id bigint(20) unsigned NOT NULL DEFAULT 0,
		rating tinyint(3) unsigned NOT NULL DEFAULT 0,
		comment text NULL,
		review_date datetime NOT NULL,
		PRIMARY KEY  (gid_hash),
		KEY listing_date (listing_id,review_date)
	) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'dacs_reviews_db', DACS_REVIEWS_DB_VER, false );
}
add_action( 'admin_init', 'dacs_reviews_install' );

/* ------------------------------------------------------------------------------------------------------------
 * API client (server side only; the key is never printed)
 * --------------------------------------------------------------------------------------------------------- */

function dacs_reviews_get( $path, $args = array() ) {
	$key = dacs_reviews_api_key();
	if ( $key === '' ) return new WP_Error( 'dacs_reviews_no_key', 'No Reviews API key: add it under Clinic Settings → Reviews.' );

	$url = DACS_REVIEWS_API . $path;
	$args = array_filter( $args, function ( $v ) { return $v !== null && $v !== ''; } );
	// RFC 3986 encoding, so a "+" in a timestamp offset arrives as %2B rather than a space.
	if ( $args ) $url .= '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );

	for ( $try = 0; $try < 3; $try++ ) {
		$res = wp_remote_get( $url, array(
			'timeout'    => 20,
			'user-agent' => 'DigitalAtlas-ClinicSuite/' . DACS_VERSION . '; ' . home_url( '/' ),
			'headers'    => array( 'X-API-Key' => $key, 'Accept' => 'application/json' ),
		) );
		if ( is_wp_error( $res ) ) return $res;

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );

		if ( $code === 429 ) {
			$wait = (int) wp_remote_retrieve_header( $res, 'retry-after' );
			if ( $wait < 1 || $wait > 60 ) break;
			sleep( $wait );
			continue;
		}
		if ( $code !== 200 ) {
			if ( is_array( $body ) && ! empty( $body['code'] ) ) {
				$api_code = (string) $body['code'];
				$msg      = $api_code . ': ' . ( $body['message'] ?? 'HTTP ' . $code );
			} else {
				// Not the API's own JSON: something in front of it (firewall / CDN) answered. Say what, so it can be fixed.
				$api_code = 'blocked_' . $code;
				$msg      = dacs_reviews_describe_block( $res, $code );
			}
			return new WP_Error( 'dacs_reviews_' . $api_code, $msg, array( 'status' => $code, 'errors' => $body['errors'] ?? null, 'blocked' => strpos( $api_code, 'blocked_' ) === 0 ) );
		}
		if ( ! is_array( $body ) ) return new WP_Error( 'dacs_reviews_bad_json', 'The API answered with something that is not JSON.' );
		return $body;
	}
	return new WP_Error( 'dacs_reviews_rate_limited', 'rate_limited: the API asked us to slow down. The next sync will carry on.' );
}

/** Human-readable account of a non-API refusal: who answered (server, Cloudflare ray) and the page title. */
function dacs_reviews_describe_block( $res, $code ) {
	$server = trim( (string) wp_remote_retrieve_header( $res, 'server' ) );
	$ray    = trim( (string) wp_remote_retrieve_header( $res, 'cf-ray' ) );
	$type   = trim( (string) wp_remote_retrieve_header( $res, 'content-type' ) );
	$title  = '';
	if ( preg_match( '#<title[^>]*>(.*?)</title>#is', (string) wp_remote_retrieve_body( $res ), $m ) ) {
		$title = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) ) ) );
	}
	$parts = array_filter( array(
		$server !== '' ? 'server: ' . $server : '',
		$ray !== '' ? 'cf-ray: ' . $ray : '',
		$title !== '' ? 'page: "' . mb_substr( $title, 0, 120 ) . '"' : ( $type !== '' ? 'content-type: ' . $type : '' ),
	) );
	return 'HTTP ' . (int) $code . ' from a firewall or CDN in front of the API, not the API itself'
		. ( $parts ? ' (' . implode( ', ', $parts ) . ')' : '' )
		. '. This server\'s requests are being blocked before they reach the API; Forefront needs to allow them.';
}

/** This server's outbound IP, for asking Forefront to allow it. Looked up only after a block, at most hourly. */
function dacs_reviews_outbound_ip() {
	$ip = get_transient( 'dacs_reviews_outbound_ip' );
	if ( $ip !== false ) return (string) $ip;
	$res = wp_remote_get( 'https://www.cloudflare.com/cdn-cgi/trace', array( 'timeout' => 8 ) );
	$ip  = '';
	if ( ! is_wp_error( $res ) && preg_match( '/^ip=([0-9a-f.:]+)$/mi', (string) wp_remote_retrieve_body( $res ), $m ) ) $ip = $m[1];
	set_transient( 'dacs_reviews_outbound_ip', $ip, HOUR_IN_SECONDS );
	return $ip;
}

/** One API review as a table row, or null. */
function dacs_reviews_row( $rv, $listing_id ) {
	$gid = trim( (string) ( $rv['google_review_id'] ?? '' ) );
	if ( $gid === '' ) return null;
	$ts      = strtotime( (string) ( $rv['date'] ?? '' ) );
	$comment = isset( $rv['comment'] ) && $rv['comment'] !== null ? trim( wp_check_invalid_utf8( (string) $rv['comment'] ) ) : '';
	return array(
		'gid_hash'         => md5( $gid ),
		'google_review_id' => $gid,
		'listing_id'       => (int) $listing_id,
		'review_id'        => (int) ( $rv['id'] ?? 0 ),
		'rating'           => max( 0, min( 5, (int) ( $rv['rating'] ?? 0 ) ) ),
		'comment'          => $comment === '' ? null : $comment,
		'review_date'      => gmdate( 'Y-m-d H:i:s', $ts ? $ts : 0 ),
	);
}

/** Walk one listing's reviews by cursor into the table, then drop rows Google no longer serves. */
function dacs_reviews_seed_listing( $listing_id ) {
	global $wpdb;
	$t     = dacs_reviews_table();
	$seen  = array();
	$args  = array( 'per_page' => 200, 'sort' => '-date' );
	$count = null;
	$guard = 0;
	do {
		$res = dacs_reviews_get( '/listings/' . (int) $listing_id . '/reviews', $args );
		if ( is_wp_error( $res ) ) return $res;
		if ( $count === null ) $count = (int) ( $res['meta']['rating']['count'] ?? 0 );
		foreach ( (array) ( $res['data'] ?? array() ) as $rv ) {
			$row = dacs_reviews_row( $rv, $listing_id );
			if ( ! $row ) continue;
			$wpdb->replace( $t, $row );
			$seen[ $row['gid_hash'] ] = true;
		}
		$next = $res['meta']['pagination']['next_cursor'] ?? null;
		$args = array( 'per_page' => 200, 'sort' => '-date', 'cursor' => $next );
	} while ( $next && ++$guard < 500 );

	$have = $wpdb->get_col( $wpdb->prepare( "SELECT gid_hash FROM {$t} WHERE listing_id = %d", $listing_id ) );
	$gone = array_values( array_diff( $have, array_keys( $seen ) ) );
	foreach ( array_chunk( $gone, 200 ) as $chunk ) {
		$wpdb->query( "DELETE FROM {$t} WHERE gid_hash IN ('" . implode( "','", array_map( 'esc_sql', $chunk ) ) . "')" );
	}
	return array( 'count' => $count, 'stored' => count( $seen ) );
}

/* ------------------------------------------------------------------------------------------------------------
 * Subjects
 * --------------------------------------------------------------------------------------------------------- */

/** Typed ids this site shows: provider posts' Reviews Subject, plus ones used in shortcode attributes. */
function dacs_reviews_wanted_subjects() {
	global $wpdb;
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type = %s AND p.post_status IN ('publish','private','draft','future','pending')",
		DACS_REVIEWS_META, dacs_reviews_provider_post_type()
	) );
	$ids = array_merge( $ids, (array) get_option( 'dacs_reviews_extra_subjects', array() ) );
	$ids = array_filter( array_map( 'dacs_reviews_clean_subject', $ids ) );
	return array_values( array_unique( (array) apply_filters( 'dacs_reviews_subjects', $ids ) ) );
}

/** "Maria “Shellie” Marks, MD, FAAD" → "maria shellie marks". */
function dacs_reviews_norm_name( $s ) {
	$s = html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' );
	$s = explode( ',', $s )[0];
	$s = strtolower( remove_accents( $s ) );
	$s = preg_replace( '/[^a-z ]+/', ' ', $s );
	$s = preg_replace( '/\b(dr|md|do|faad|pa|pac|np|fnp|aprn|rn|jr|sr|ii|iii)\b/', ' ', $s );
	return trim( preg_replace( '/\s+/', ' ', $s ) );
}

/**
 * Fill empty Reviews Subject fields on provider posts by matching names against the API's /providers list.
 * Only an unambiguous match is used; anything else is left for the editor to fill in.
 * Returns array( matched => [post_id => typed_id], unmatched => [post_id, …] ) or WP_Error.
 */
function dacs_reviews_match_providers() {
	$posts = get_posts( array(
		'post_type'      => dacs_reviews_provider_post_type(),
		'post_status'    => array( 'publish', 'private', 'draft' ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array( 'relation' => 'OR',
			array( 'key' => DACS_REVIEWS_META, 'compare' => 'NOT EXISTS' ),
			array( 'key' => DACS_REVIEWS_META, 'value' => '' ),
		),
	) );
	if ( ! $posts ) return array( 'matched' => array(), 'unmatched' => array() );

	$res = dacs_reviews_get( '/providers' );
	if ( is_wp_error( $res ) ) return $res;

	$full = array(); $short = array();
	foreach ( (array) ( $res['data'] ?? array() ) as $p ) {
		$id = dacs_reviews_clean_subject( $p['typed_id'] ?? '' );
		if ( $id === '' || empty( $p['listing'] ) ) continue; // no Google listing → no reviews to show
		$n = dacs_reviews_norm_name( $p['name'] ?? '' );
		if ( $n === '' ) continue;
		$full[ $n ][ $id ] = true;
		$parts = explode( ' ', $n );
		if ( count( $parts ) > 2 ) $short[ $parts[0] . ' ' . end( $parts ) ][ $id ] = true;
		else $short[ $n ][ $id ] = true;
	}

	$out = array( 'matched' => array(), 'unmatched' => array() );
	foreach ( $posts as $post_id ) {
		$found = '';
		foreach ( array_unique( array( get_the_title( $post_id ), dacs_provider_display_name( $post_id ) ) ) as $name ) {
			$n = dacs_reviews_norm_name( $name );
			if ( $n === '' ) continue;
			$parts = explode( ' ', $n );
			$s     = count( $parts ) > 2 ? $parts[0] . ' ' . end( $parts ) : $n;
			foreach ( array( $full[ $n ] ?? array(), $short[ $s ] ?? array(), $full[ $s ] ?? array() ) as $cands ) {
				if ( count( $cands ) === 1 ) { $found = (string) key( $cands ); break 2; }
			}
		}
		if ( $found !== '' ) {
			update_post_meta( $post_id, DACS_REVIEWS_META, $found );
			update_post_meta( $post_id, '_' . DACS_REVIEWS_META, 'field_dacs_reviews_subject' ); // ACF reference
			$out['matched'][ $post_id ] = $found;
		} else {
			$out['unmatched'][] = $post_id;
		}
	}
	return $out;
}

/* ------------------------------------------------------------------------------------------------------------
 * Sync
 * --------------------------------------------------------------------------------------------------------- */

/**
 * Bring the local copy up to date. $opts: match (fill empty provider subjects), reseed (walk every listing again).
 * Returns a short summary string, or WP_Error.
 */
function dacs_reviews_sync( $opts = array() ) {
	$opts = wp_parse_args( $opts, array( 'match' => true, 'reseed' => false ) );
	if ( get_transient( 'dacs_reviews_lock' ) ) return new WP_Error( 'dacs_reviews_locked', 'A sync is already running.' );
	set_transient( 'dacs_reviews_lock', 1, 15 * MINUTE_IN_SECONDS );
	if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 600 );

	dacs_reviews_install();
	global $wpdb;
	$t       = dacs_reviews_table();
	$state   = dacs_reviews_state();
	$log     = array();
	$errors  = array();
	$started = gmdate( 'Y-m-d\TH:i:s\Z' );
	$state['last_run'] = time();

	// 1. Fill empty provider subjects by name.
	if ( $opts['match'] ) {
		$m = dacs_reviews_match_providers();
		if ( is_wp_error( $m ) ) {
			$errors[] = 'Provider matching: ' . $m->get_error_message();
		} elseif ( $m['matched'] || $m['unmatched'] ) {
			$log[] = sprintf( 'Matched %d provider(s) by name; %d left to fill in by hand.', count( $m['matched'] ), count( $m['unmatched'] ) );
		}
	}

	// 2. Resolve each subject to its canonical Google listings.
	$wanted   = dacs_reviews_wanted_subjects();
	$subjects = array();
	foreach ( $wanted as $sid ) {
		$res = dacs_reviews_get( '/subjects/' . $sid );
		if ( is_wp_error( $res ) ) {
			$status = (int) ( ( $res->get_error_data() ?: array() )['status'] ?? 0 );
			if ( in_array( $status, array( 401, 403 ), true ) || $res->get_error_code() === 'dacs_reviews_no_key' ) {
				// Missing, wrong or expired key, or a firewall refusing this server: change nothing, so the stored
				// reviews keep showing until it's fixed.
				$state['error'] = $res->get_error_message();
				if ( ! empty( ( $res->get_error_data() ?: array() )['blocked'] ) && ( $ip = dacs_reviews_outbound_ip() ) !== '' ) {
					$state['error'] .= "\nThis server's outbound IP is " . $ip . ': send it to Forefront with the details above.';
					$res = new WP_Error( $res->get_error_code(), $state['error'], $res->get_error_data() );
				}
				dacs_reviews_save_state( $state );
				delete_transient( 'dacs_reviews_lock' );
				return $res;
			}
			// Anything else (timeout, 404): keep what this subject had and try again next time.
			$prev = $state['subjects'][ $sid ] ?? array();
			$subjects[ $sid ] = array_merge( array( 'name' => '', 'listings' => array() ), $prev, array( 'error' => $res->get_error_message() ) );
			$errors[] = $sid . ': ' . $res->get_error_message();
			continue;
		}
		$canon = array();
		foreach ( (array) ( $res['data']['listing_ids'] ?? array() ) as $lid ) {
			$lid = (int) $lid;
			if ( ! isset( $state['canon'][ $lid ] ) ) {
				$l = dacs_reviews_get( '/listings/' . $lid );
				if ( is_wp_error( $l ) ) { $errors[] = "listing:{$lid}: " . $l->get_error_message(); continue; }
				$state['canon'][ $lid ] = (int) ( $l['data']['canonical_listing_id'] ?? $lid ) ?: $lid;
			}
			$canon[] = $state['canon'][ $lid ];
		}
		$subjects[ $sid ] = array(
			'name'     => (string) ( $res['data']['name'] ?? '' ),
			'listings' => array_values( array_unique( $canon ) ),
			'checked'  => time(),
			'error'    => '',
		);
	}
	$state['subjects'] = $subjects;

	$in_use = array();
	foreach ( $subjects as $s ) foreach ( $s['listings'] as $lid ) $in_use[ $lid ] = true;

	// 3. Seed listings not stored yet (or all of them on a reseed). Record where the change feed should start.
	if ( $state['since'] === '' ) $state['since'] = $started;
	foreach ( array_keys( $in_use ) as $lid ) {
		if ( ! $opts['reseed'] && ! empty( $state['listings'][ $lid ]['seeded'] ) ) continue;
		$r = dacs_reviews_seed_listing( $lid );
		if ( is_wp_error( $r ) ) { $errors[] = "listing:{$lid}: " . $r->get_error_message(); continue; }
		$state['listings'][ $lid ] = array( 'seeded' => time(), 'api_count' => $r['count'] );
		$log[] = sprintf( 'Loaded listing %d: %d reviews.', $lid, $r['stored'] );
	}

	// 4. Apply the change feed: edits and removals since the last run.
	$args    = array( 'since' => $state['since'], 'per_page' => 100 );
	$newest  = $state['since'];
	$applied = 0; $removed = 0; $guard = 0;
	do {
		$res = dacs_reviews_get( '/reviews/changes', $args );
		if ( is_wp_error( $res ) ) { $errors[] = 'Change feed: ' . $res->get_error_message(); break; }
		foreach ( (array) ( $res['data'] ?? array() ) as $ch ) {
			$changed = (string) ( $ch['changed_at'] ?? '' );
			if ( $changed !== '' && strtotime( $changed ) > strtotime( $newest ) ) $newest = $changed;
			$lid   = (int) ( $ch['listing_id'] ?? 0 );
			$canon = $state['canon'][ $lid ] ?? null;
			if ( ! $canon || empty( $in_use[ $canon ] ) || empty( $state['listings'][ $canon ]['seeded'] ) ) continue;
			if ( ! empty( $ch['deleted'] ) ) {
				$removed += (int) $wpdb->delete( $t, array( 'gid_hash' => md5( (string) ( $ch['google_review_id'] ?? '' ) ) ) );
			} elseif ( $row = dacs_reviews_row( $ch, $canon ) ) {
				$wpdb->replace( $t, $row );
				$applied++;
			}
		}
		$next = $res['meta']['next_cursor'] ?? ( $res['meta']['pagination']['next_cursor'] ?? null );
		$args = array( 'cursor' => $next, 'per_page' => 100 );
	} while ( $next && ++$guard < 500 );
	$state['since'] = $newest;
	if ( $applied || $removed ) $log[] = sprintf( 'Change feed: %d new or edited, %d removed on Google.', $applied, $removed );

	// 5. Drop listings no subject uses any more.
	foreach ( array_keys( $state['listings'] ) as $lid ) {
		if ( isset( $in_use[ $lid ] ) ) continue;
		$wpdb->delete( $t, array( 'listing_id' => (int) $lid ) );
		unset( $state['listings'][ $lid ] );
	}

	if ( $errors && preg_match( '/firewall or CDN/', implode( ' ', $errors ) ) ) {
		$ip = dacs_reviews_outbound_ip();
		if ( $ip !== '' ) $errors[] = 'This server\'s outbound IP is ' . $ip . ': send it to Forefront with the details above.';
	}
	$state['error'] = implode( "\n", $errors );
	if ( ! $errors ) $state['last_ok'] = time();
	$state['log'] = $log;
	dacs_reviews_save_state( $state );
	delete_transient( 'dacs_reviews_lock' );

	do_action( 'dacs_reviews_synced', array_keys( $subjects ), $state ); // e.g. purge page cache
	return $errors ? new WP_Error( 'dacs_reviews_partial', implode( "\n", $errors ) ) : ( implode( ' ', $log ) ?: 'Up to date.' );
}

add_action( DACS_REVIEWS_CRON, function () {
	dacs_reviews_sync();
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( DACS_REVIEWS_CRON ) ) {
		// The corpus refreshes once a day, so daily is enough. First run a few minutes after switching on.
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', DACS_REVIEWS_CRON );
	}
} );

/* ------------------------------------------------------------------------------------------------------------
 * Reading the local copy
 * --------------------------------------------------------------------------------------------------------- */

function dacs_reviews_subject_listings( $subject ) {
	$state = dacs_reviews_state();
	return array_map( 'intval', (array) ( $state['subjects'][ $subject ]['listings'] ?? array() ) );
}

/** array( average, count ) over every review the subject's listings carry, or null when none are stored. */
function dacs_reviews_stats( $subject ) {
	static $cache = array();
	if ( isset( $cache[ $subject ] ) ) return $cache[ $subject ];
	$ids = dacs_reviews_subject_listings( $subject );
	if ( ! $ids ) return $cache[ $subject ] = null;
	global $wpdb;
	$t   = dacs_reviews_table();
	$row = $wpdb->get_row( "SELECT COUNT(*) AS n, AVG(rating) AS a FROM {$t} WHERE listing_id IN (" . implode( ',', $ids ) . ')', ARRAY_A );
	if ( ! $row || (int) $row['n'] === 0 ) return $cache[ $subject ] = null;
	return $cache[ $subject ] = array( 'average' => round( (float) $row['a'], 1 ), 'count' => (int) $row['n'] );
}

/** Newest first. Rating-only reviews are left out of the list only when Clinic Settings says so. */
function dacs_reviews_list( $subject, $offset, $limit, &$total = null ) {
	$ids = dacs_reviews_subject_listings( $subject );
	if ( ! $ids ) { $total = 0; return array(); }
	global $wpdb;
	$t     = dacs_reviews_table();
	$where = 'listing_id IN (' . implode( ',', $ids ) . ')';
	if ( dacs_opt( 'dacs_reviews_hide_empty', 0 ) ) $where .= ' AND comment IS NOT NULL';
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$where}" );
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT rating, comment, review_date FROM {$t} WHERE {$where} ORDER BY review_date DESC, gid_hash ASC LIMIT %d OFFSET %d",
		max( 1, (int) $limit ), max( 0, (int) $offset )
	), ARRAY_A );
}

/** Subject for a shortcode: its subject/location attribute when that's a typed id, else the current provider. */
function dacs_reviews_resolve_subject( $atts ) {
	foreach ( array( 'subject', 'location' ) as $k ) {
		$s = dacs_reviews_clean_subject( $atts[ $k ] ?? '' );
		if ( $s !== '' ) {
			dacs_reviews_remember_subject( $s );
			return $s;
		}
	}
	$post_id = get_the_ID();
	if ( $post_id && get_post_type( $post_id ) === dacs_reviews_provider_post_type() ) {
		return dacs_reviews_clean_subject( get_post_meta( $post_id, DACS_REVIEWS_META, true ) );
	}
	return '';
}

/** A shortcode named a subject no provider post uses: add it to the next sync, soon. */
function dacs_reviews_remember_subject( $s ) {
	$extra = (array) get_option( 'dacs_reviews_extra_subjects', array() );
	if ( in_array( $s, $extra, true ) ) return;
	$extra[] = $s;
	update_option( 'dacs_reviews_extra_subjects', array_values( array_unique( $extra ) ), false );
	if ( ! wp_next_scheduled( 'dacs_reviews_sync_soon' ) ) wp_schedule_single_event( time() + 60, 'dacs_reviews_sync_soon' );
}
add_action( 'dacs_reviews_sync_soon', function () {
	dacs_reviews_sync( array( 'match' => false ) );
} );

/* ------------------------------------------------------------------------------------------------------------
 * Output (same markup and ffd-* classes as FFD Location Reviews Sync)
 * --------------------------------------------------------------------------------------------------------- */

add_action( 'wp_enqueue_scripts', function () {
	wp_register_style( 'dacs-reviews', DACS_URL . 'assets/reviews.css', array(), dacs_asset_ver( 'reviews.css' ) );
	wp_register_script( 'dacs-reviews', DACS_URL . 'assets/reviews.js', array(), dacs_asset_ver( 'reviews.js' ), true );
	wp_localize_script( 'dacs-reviews', 'dacsReviews', array( 'endpoint' => esc_url_raw( rest_url( 'dacs/v1/reviews' ) ) ) );
	// Load the stylesheet in <head> where the reviews are likely to appear, so the list doesn't shift on load.
	$post = get_post();
	if ( is_singular( dacs_reviews_provider_post_type() )
		|| ( $post && ( has_shortcode( $post->post_content, 'clinic_reviews' ) || has_shortcode( $post->post_content, 'clinic_review_summary' ) ) ) ) {
		wp_enqueue_style( 'dacs-reviews' );
	}
} );

function dacs_reviews_stars( $rating, $size ) {
	$out = '';
	for ( $i = 1; $i <= 5; $i++ ) {
		$filled = $i <= $rating;
		$out   .= '<svg class="ffd-star ' . ( $filled ? 'ffd-star-filled' : 'ffd-star-empty' ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . (int) $size . '" height="' . (int) $size . '"><path fill="' . ( $filled ? '#F59E0B' : '#E5E7EB' ) . '" d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>';
	}
	return $out;
}

function dacs_reviews_item_html( $r ) {
	$rating = (int) $r['rating'];
	$ts     = strtotime( $r['review_date'] . ' UTC' );
	$text   = $r['comment'];
	ob_start(); ?>
	<div class="ffd-review-item<?php echo $text === null ? ' ffd-review-item--rating-only' : ''; ?>">
		<div class="ffd-review-header">
			<span class="ffd-review-rating">
				<span class="ffd-stars" aria-hidden="true"><?php echo dacs_reviews_stars( $rating, 18 ); ?></span>
				<span class="screen-reader-text">Rated <?php echo esc_html( $rating ); ?> out of 5 stars</span>
			</span>
			<span class="ffd-review-date"><time datetime="<?php echo esc_attr( gmdate( 'Y-m-d', $ts ) ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ), $ts ) ); ?></time></span>
		</div>
		<?php if ( $text !== null ) : ?>
		<div class="ffd-review-body"><?php echo nl2br( esc_html( $text ) ); ?></div>
		<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}

function dacs_reviews_admin_note( $msg ) {
	return current_user_can( 'edit_posts' ) ? '<p class="ffd-no-reviews"><em>Reviews: ' . esc_html( $msg ) . '</em></p>' : '';
}

/**
 * [clinic_reviews]                          → the current provider's reviews
 * [clinic_reviews subject="clinic:496"]     → any subject (clinic:, location:, provider:, listing:)
 * [clinic_reviews count="25" show_summary="false"]
 */
function dacs_reviews_shortcode( $atts ) {
	$atts    = shortcode_atts( array( 'count' => '', 'subject' => '', 'location' => '', 'show_summary' => 'true' ), $atts, 'clinic_reviews' );
	$subject = dacs_reviews_resolve_subject( $atts );
	if ( $subject === '' ) return dacs_reviews_admin_note( 'no Reviews Subject on this provider (side panel when editing), and no subject="…" on the shortcode.' );

	$stats = dacs_reviews_stats( $subject );
	if ( ! $stats ) return dacs_reviews_admin_note( $subject . ' has no reviews stored yet. They load on the next sync (Clinic Settings → Reviews → Sync now).' );

	$count = (int) ( $atts['count'] !== '' ? $atts['count'] : dacs_opt( 'dacs_reviews_per_page', 10 ) );
	$count = max( 1, min( 100, $count ) );
	$total = 0;
	$rows  = dacs_reviews_list( $subject, 0, $count, $total );

	wp_enqueue_style( 'dacs-reviews' );
	if ( $total > $count ) wp_enqueue_script( 'dacs-reviews' );

	ob_start();
	echo '<div class="ffd-reviews-main-wrapper" data-subject="' . esc_attr( $subject ) . '">';
	if ( filter_var( $atts['show_summary'], FILTER_VALIDATE_BOOLEAN ) ) {
		echo '<div class="ffd-aggregate-badge"><h3 class="ffd-aggregate-total">Based on ' . esc_html( number_format_i18n( $stats['count'] ) ) . ' patient reviews</h3></div>';
	}
	echo '<div class="ffd-reviews-container ffd-reviews-scrollable"><div class="ffd-reviews-list">';
	foreach ( $rows as $r ) echo dacs_reviews_item_html( $r );
	echo '</div>';
	if ( $total > $count ) {
		echo '<div class="ffd-load-more-container"><button type="button" class="ffd-load-more-btn" data-subject="' . esc_attr( $subject ) . '" data-offset="' . (int) count( $rows ) . '" data-count="' . (int) $count . '" data-total="' . (int) $total . '">Load More Reviews</button></div>';
	}
	echo '</div></div>';
	return ob_get_clean();
}

/** [clinic_review_summary] — score, stars and count only. Same attributes for choosing the subject. */
function dacs_reviews_summary_shortcode( $atts ) {
	$atts    = shortcode_atts( array( 'subject' => '', 'location' => '' ), $atts, 'clinic_review_summary' );
	$subject = dacs_reviews_resolve_subject( $atts );
	$stats   = $subject !== '' ? dacs_reviews_stats( $subject ) : null;
	if ( ! $stats ) return '';
	wp_enqueue_style( 'dacs-reviews' );
	$avg = number_format_i18n( $stats['average'], 1 );
	return '<div class="ffd-aggregate-badge">'
		. '<div class="ffd-aggregate-score">' . esc_html( $avg ) . ' <span class="ffd-aggregate-out-of">out of 5</span></div>'
		. '<div class="ffd-aggregate-stars" aria-hidden="true">' . dacs_reviews_stars( (int) round( $stats['average'] ), 24 ) . '</div>'
		. '<h3 class="ffd-aggregate-total">Based on ' . esc_html( number_format_i18n( $stats['count'] ) ) . ' patient reviews</h3>'
		. '</div>';
}

add_action( 'init', function () {
	add_shortcode( 'clinic_reviews', 'dacs_reviews_shortcode' );
	add_shortcode( 'clinic_review_summary', 'dacs_reviews_summary_shortcode' );
} );

/** Load More: public and cacheable, reads only the local copy, only for subjects this site syncs. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'dacs/v1', '/reviews', array(
		'methods'             => 'GET',
		'permission_callback' => '__return_true',
		'args'                => array(
			'subject' => array( 'required' => true, 'sanitize_callback' => 'dacs_reviews_clean_subject' ),
			'offset'  => array( 'default' => 0, 'sanitize_callback' => 'absint' ),
			'count'   => array( 'default' => 10, 'sanitize_callback' => 'absint' ),
		),
		'callback'            => function ( WP_REST_Request $req ) {
			$subject = $req['subject'];
			if ( $subject === '' || ! dacs_reviews_subject_listings( $subject ) ) {
				return new WP_Error( 'dacs_reviews_unknown_subject', 'Unknown subject.', array( 'status' => 404 ) );
			}
			$count = max( 1, min( 100, (int) $req['count'] ) );
			$total = 0;
			$rows  = dacs_reviews_list( $subject, (int) $req['offset'], $count, $total );
			$html  = '';
			foreach ( $rows as $r ) $html .= dacs_reviews_item_html( $r );
			$next = (int) $req['offset'] + count( $rows );
			return array( 'html' => $html, 'offset' => $next, 'more' => $next < $total );
		},
	) );
} );

/* ------------------------------------------------------------------------------------------------------------
 * Schema: rating on the provider's JSON-LD node
 * --------------------------------------------------------------------------------------------------------- */

add_filter( 'dacs_schema_provider', function ( $entity, $post_id ) {
	if ( ! dacs_opt( 'dacs_reviews_schema', 1 ) ) return $entity;
	$subject = dacs_reviews_clean_subject( get_post_meta( $post_id, DACS_REVIEWS_META, true ) );
	$stats   = $subject !== '' ? dacs_reviews_stats( $subject ) : null;
	if ( ! $stats ) return $entity;

	$entity['aggregateRating'] = array(
		'@type'       => 'AggregateRating',
		'ratingValue' => $stats['average'],
		'reviewCount' => $stats['count'],
		'bestRating'  => 5,
		'worstRating' => 1,
	);

	// The latest reviews with text, the same ones visitors see first.
	$n    = (int) apply_filters( 'dacs_reviews_schema_count', min( 10, (int) dacs_opt( 'dacs_reviews_per_page', 10 ) ), $post_id );
	$rows = $n > 0 ? dacs_reviews_list( $subject, 0, $n ) : array();
	foreach ( $rows as $r ) {
		if ( $r['comment'] === null ) continue;
		$entity['review'][] = array(
			'@type'         => 'Review',
			'author'        => array( '@type' => 'Person', 'name' => (string) apply_filters( 'dacs_reviews_author_name', 'Google reviewer' ) ),
			'datePublished' => gmdate( 'Y-m-d', strtotime( $r['review_date'] . ' UTC' ) ),
			'reviewRating'  => array( '@type' => 'Rating', 'ratingValue' => (int) $r['rating'], 'bestRating' => 5, 'worstRating' => 1 ),
			'reviewBody'    => $r['comment'],
		);
	}
	return $entity;
}, 10, 2 );

/* ------------------------------------------------------------------------------------------------------------
 * Admin: provider field, status panel, Sync now
 * --------------------------------------------------------------------------------------------------------- */

add_action( 'acf/include_fields', function () {
	if ( ! function_exists( 'acf_add_local_field_group' ) ) return;
	acf_add_local_field_group( array(
		'key'      => 'group_dacs_reviews_provider',
		'title'    => 'Reviews',
		'position' => 'side',
		'style'    => 'default',
		'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => dacs_reviews_provider_post_type() ) ) ),
		'fields'   => array(
			dacs_f( 'reviews_subject', DACS_REVIEWS_META, 'Reviews Subject', 'text', array(
				'instructions' => 'Forefront Reviews API id, e.g. <code>provider:157</code>. Filled in by name on sync when empty. Clear it to stop showing reviews here.',
				'placeholder'  => 'provider:157',
			) ),
		),
	) );
} );

add_filter( 'acf/validate_value/key=field_dacs_reviews_subject', function ( $valid, $value ) {
	if ( $valid !== true || trim( (string) $value ) === '' ) return $valid;
	return dacs_reviews_clean_subject( $value ) !== '' ? true : 'Use a typed id such as provider:157 or clinic:496.';
}, 10, 2 );

add_filter( 'acf/update_value/key=field_dacs_reviews_subject', function ( $value ) {
	return dacs_reviews_clean_subject( $value );
} );

add_filter( 'acf/load_field/key=field_dacs_reviews_status', function ( $field ) {
	if ( ! is_admin() ) return $field;
	$state = dacs_reviews_state();
	$key   = dacs_reviews_api_key();
	$fmt   = function ( $ts ) { return $ts ? esc_html( wp_date( 'M j, Y g:i a', $ts ) ) : 'never'; };
	$html  = '<p>Key: ' . ( $key === '' ? '<strong>not set</strong>' : ( defined( 'DACS_REVIEWS_API_KEY' ) && DACS_REVIEWS_API_KEY ? 'set in wp-config.php' : 'set' ) . ( strpos( $key, 'ffd_live_' ) === 0 ? '' : ' <strong>(should start with ffd_live_)</strong>' ) )
		. ' &nbsp;·&nbsp; Last sync: ' . $fmt( $state['last_run'] ) . ' &nbsp;·&nbsp; Last clean sync: ' . $fmt( $state['last_ok'] ) . '</p>';
	if ( $state['error'] !== '' ) $html .= '<p style="color:#b32d2e;white-space:pre-line">' . esc_html( $state['error'] ) . '</p>';
	if ( $state['log'] ) $html .= '<p>' . esc_html( implode( ' ', $state['log'] ) ) . '</p>';

	if ( $state['subjects'] ) {
		$html .= '<table class="widefat striped" style="max-width:820px"><thead><tr><th>Subject</th><th>Name in API</th><th>Average</th><th>Stored</th><th>API count</th></tr></thead><tbody>';
		foreach ( $state['subjects'] as $sid => $s ) {
			$st  = dacs_reviews_stats( $sid );
			$api = 0;
			foreach ( $s['listings'] as $lid ) $api += (int) ( $state['listings'][ $lid ]['api_count'] ?? 0 );
			$html .= '<tr><td><code>' . esc_html( $sid ) . '</code></td><td>' . esc_html( $s['name'] ) . ( $s['error'] ? ' <span style="color:#b32d2e">' . esc_html( $s['error'] ) . '</span>' : '' ) . '</td><td>'
				. ( $st ? esc_html( number_format_i18n( $st['average'], 1 ) ) : '–' ) . '</td><td>' . ( $st ? (int) $st['count'] : 0 ) . '</td><td>' . (int) $api . '</td></tr>';
		}
		$html .= '</tbody></table><p class="description">"API count" is from when each listing was first loaded; the daily change feed keeps "Stored" current after that.</p>';
	}

	$url   = wp_nonce_url( admin_url( 'admin-post.php?action=dacs_reviews_sync' ), 'dacs_reviews_sync' );
	$html .= '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Sync now</a> <a class="button" href="' . esc_url( add_query_arg( 'reseed', 1, $url ) ) . '">Reload all reviews</a>'
		. ' <span class="description">Sync now also fills empty Reviews Subjects on provider posts by name. Save any changes on this page first.</span></p>';
	$old = dacs_reviews_legacy_counts();
	if ( $old['posts'] || $old['options'] || $old['cron'] ) {
		$clean = wp_nonce_url( admin_url( 'admin-post.php?action=dacs_reviews_legacy_cleanup' ), 'dacs_reviews_legacy_cleanup' );
		$what  = sprintf( '%s reviews, %s stored totals / cached lists', number_format_i18n( $old['posts'] ), number_format_i18n( $old['options'] ) ) . ( $old['cron'] ? ', and its daily sync' : '' );
		$html .= '<hr><p><strong>Old plugin data:</strong> FFD Location Reviews Sync left ' . esc_html( $what ) . ' in the database. Nothing uses it any more.</p>'
			. '<p><a class="button button-link-delete" href="' . esc_url( $clean ) . '">Delete old review data…</a> <span class="description">You\'ll be asked to confirm.</span></p>';
	}

	$field['message'] = $html;
	return $field;
} );

add_action( 'admin_post_dacs_reviews_sync', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.', 403 );
	check_admin_referer( 'dacs_reviews_sync' );
	$res = dacs_reviews_sync( array( 'match' => true, 'reseed' => ! empty( $_GET['reseed'] ) ) );
	set_transient( 'dacs_reviews_notice_' . get_current_user_id(), is_wp_error( $res ) ? array( 'error', $res->get_error_message() ) : array( 'success', $res ), 60 );
	wp_safe_redirect( admin_url( 'admin.php?page=' . DACS_OPTIONS_SLUG ) );
	exit;
} );

add_action( 'admin_notices', function () {
	$n = get_transient( 'dacs_reviews_notice_' . get_current_user_id() );
	if ( ! $n ) return;
	delete_transient( 'dacs_reviews_notice_' . get_current_user_id() );
	printf( '<div class="notice notice-%1$s is-dismissible"><p><strong>Reviews sync:</strong> %2$s</p></div>', esc_attr( $n[0] ), nl2br( esc_html( $n[1] ) ) );
} );

/* ------------------------------------------------------------------------------------------------------------
 * Old plugin's data (FFD Location Reviews Sync): count and remove
 * This module only loads while that plugin is inactive, so its data is never removed from under it.
 * --------------------------------------------------------------------------------------------------------- */

function dacs_reviews_legacy_counts() {
	global $wpdb;
	return array(
		'posts'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", 'clinic_review' ) ),
		'options'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'ffd\\_agg\\_stats\\_%' OR option_name LIKE '\\_transient\\_ffd\\_reviews\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ffd\\_reviews\\_%'" ),
		'cron'       => (bool) wp_next_scheduled( 'ffd_daily_review_sync' ),
	);
}

/** Delete the old plugin's reviews (posts + meta), stored totals, cached HTML and schedule. Returns counts removed. */
function dacs_reviews_legacy_cleanup() {
	global $wpdb;
	if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 600 );
	$posts = 0; $meta = 0;
	do {
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 500", 'clinic_review' ) ) );
		if ( ! $ids ) break;
		$in    = implode( ',', $ids );
		$meta += (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})" );
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$in})" );
		$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID IN ({$in})" );
		$posts += (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})" );
	} while ( count( $ids ) === 500 );
	$options = (int) $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ffd\\_agg\\_stats\\_%' OR option_name LIKE '\\_transient\\_ffd\\_reviews\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ffd\\_reviews\\_%'" );
	wp_clear_scheduled_hook( 'ffd_daily_review_sync' );
	wp_cache_flush();
	return array( 'posts' => $posts, 'meta' => $meta, 'options' => $options );
}

add_action( 'admin_post_dacs_reviews_legacy_cleanup', function () {
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.', 403 );
	check_admin_referer( 'dacs_reviews_legacy_cleanup' );
	if ( function_exists( 'ffd_sync_location_reviews' ) ) wp_die( 'Deactivate FFD Location Reviews Sync first.', 409 );

	// First visit: a confirmation screen. Deletion only happens on its POST.
	if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) {
		$old  = dacs_reviews_legacy_counts();
		$back = admin_url( 'admin.php?page=' . DACS_OPTIONS_SLUG );
		$html = '<h1>Delete old review data?</h1>'
			. '<p>This permanently deletes what FFD Location Reviews Sync left in the database: <strong>' . esc_html( number_format_i18n( $old['posts'] ) ) . ' reviews</strong> (with their meta), '
			. esc_html( number_format_i18n( $old['options'] ) ) . ' stored totals / cached lists' . ( $old['cron'] ? ', and its daily sync' : '' ) . '.</p>'
			. '<p>It cannot be undone. Reviews from the new API are not affected. Take a database backup first if you might want the old plugin back.</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php?action=dacs_reviews_legacy_cleanup' ) ) . '">'
			. wp_nonce_field( 'dacs_reviews_legacy_cleanup', '_wpnonce', false, false )
			. '<p><button type="submit" class="button button-primary">Yes, delete it</button> <a class="button" href="' . esc_url( $back ) . '">Cancel</a></p></form>';
		wp_die( $html, 'Delete old review data', array( 'response' => 200 ) );
	}

	$r = dacs_reviews_legacy_cleanup();
	set_transient( 'dacs_reviews_notice_' . get_current_user_id(), array( 'success', sprintf(
		'Removed the old plugin\'s data: %s reviews (%s meta rows) and %s stored totals / cached lists.',
		number_format_i18n( $r['posts'] ), number_format_i18n( $r['meta'] ), number_format_i18n( $r['options'] )
	) ), 60 );
	wp_safe_redirect( admin_url( 'admin.php?page=' . DACS_OPTIONS_SLUG ) );
	exit;
} );
