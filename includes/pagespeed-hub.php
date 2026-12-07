<?php
/**
 * The place every site's Google speed results are gathered.
 *
 * One site is switched to "Collect speed checks from other sites". Every other
 * site sends its finished round to it (see pagespeed.php), signed with a shared
 * key, and the collector sends one email a week: the sites that need attention
 * first, then every site from slowest to fastest, then any that went quiet.
 *
 * The collector is off by default: it opens a route on the web.
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The weekly event that sends the combined email.
 */
const BLUEWORX_PSI_DIGEST_HOOK = 'blueworx_weekly_pagespeed_digest';

/**
 * The shortest key accepted.
 */
const BLUEWORX_PSI_KEY_MIN = 24;

/**
 * The most sites listed (the newest reports first).
 */
const BLUEWORX_PSI_HUB_MAX_SITES = 300;

/**
 * The most reports read at once, before the newest are picked.
 */
const BLUEWORX_PSI_HUB_MAX_ROWS = 1000;

/**
 * A site that has not reported for this long is forgotten.
 */
const BLUEWORX_PSI_HUB_FORGET_AFTER = 120 * DAY_IN_SECONDS;

/**
 * The start of the name of each site's report option.
 */
const BLUEWORX_PSI_SITE_PREFIX = 'blueworx_psi_site_';

/**
 * The biggest report accepted, in bytes.
 */
const BLUEWORX_PSI_HUB_MAX_BYTES = 65536;

/**
 * A site that has not reported for this long is listed as quiet.
 */
const BLUEWORX_PSI_QUIET_AFTER = 10 * DAY_IN_SECONDS;

/**
 * The collector's address, as set on this site.
 *
 * @return string An https address, or an empty string.
 */
function blueworx_psi_hub_url() {
	return blueworx_psi_clean_hub_url( blueworx_psi_setting( 'BLUEWORX_PSI_HUB_URL', 'blueworx_psi_hub_url' ) );
}

/**
 * The key this site signs its reports with.
 *
 * @return string
 */
function blueworx_psi_hub_site_key() {
	return blueworx_psi_setting( 'BLUEWORX_PSI_HUB_SITE_KEY', 'blueworx_psi_hub_site_key' );
}

/**
 * A collector's address: https only, because the key travels with every report.
 *
 * @param string $url Address as typed.
 * @return string Cleaned address without a trailing slash, or an empty string.
 */
function blueworx_psi_clean_hub_url( $url ) {
	$url = trim( (string) $url );

	if ( '' === $url || 0 !== stripos( $url, 'https://' ) ) {
		return '';
	}

	$clean = esc_url_raw( $url, array( 'https' ) );

	return '' === $clean || '' === (string) wp_parse_url( $clean, PHP_URL_HOST ) ? '' : untrailingslashit( $clean );
}

/**
 * Whether this site is set up to send its results somewhere.
 *
 * @return bool
 */
function blueworx_psi_hub_configured() {
	return '' !== blueworx_psi_hub_url() && '' !== blueworx_psi_hub_site_key();
}

/**
 * The addresses to try a report at, best first.
 *
 * A collector on plain permalinks has no /wp-json/, only ?rest_route=. A full
 * address of the collector's route (either kind) is used exactly as given.
 *
 * @return string[]
 */
function blueworx_psi_hub_endpoints() {
	$base = blueworx_psi_hub_url();

	if ( '' === $base ) {
		return array();
	}

	if ( false !== strpos( $base, 'rest_route=' ) || false !== strpos( $base, '/blueworx/v1/speed-check' ) ) {
		return array( $base );
	}

	return array(
		$base . '/wp-json/blueworx/v1/speed-check',
		$base . '/?rest_route=/blueworx/v1/speed-check',
	);
}

/**
 * Sends a finished round to the collector.
 *
 * It counts as sent only when the collector says it stored the report, so an
 * address that answers 200 for something else (a home page, say) is not taken
 * for the collector.
 *
 * @param array $payload From blueworx_psi_payload().
 * @return bool Whether the collector stored it.
 */
function blueworx_psi_push( $payload ) {
	foreach ( blueworx_psi_hub_endpoints() as $address ) {
		$response = wp_remote_post(
			$address,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . blueworx_psi_hub_site_key(),
					'Content-Type'  => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
				'user-agent'  => 'BlueWorx speed check',
			)
		);

		if ( is_wp_error( $response ) ) {
			continue;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 && is_array( $body ) && ! empty( $body['stored'] ) ) {
			return true;
		}

		// Only a missing route is worth trying the other kind of address for: a
		// refused key will be refused again.
		if ( 404 !== $code ) {
			return false;
		}
	}

	return false;
}

/**
 * Whether a presented key is the collector's key.
 *
 * @param string $presented What the caller sent.
 * @return bool
 */
function blueworx_psi_hub_key_matches( $presented ) {
	$presented = (string) $presented;
	$wanted    = '';

	if ( defined( 'BLUEWORX_PSI_HUB_KEY' ) && is_string( constant( 'BLUEWORX_PSI_HUB_KEY' ) ) && '' !== constant( 'BLUEWORX_PSI_HUB_KEY' ) ) {
		$wanted = hash( 'sha256', constant( 'BLUEWORX_PSI_HUB_KEY' ) );
	} else {
		$wanted = (string) get_option( 'blueworx_psi_hub_key_hash', '' );
	}

	// With no key set nothing is let in, however the comparison would turn out.
	return '' !== $wanted && '' !== $presented && hash_equals( $wanted, hash( 'sha256', $presented ) );
}

/**
 * Who may send a report: a caller with the collector's key, and only while the collector is on.
 *
 * @param WP_REST_Request $request The request.
 * @return true|WP_Error
 */
function blueworx_psi_hub_permission( $request ) {
	if ( ! blueworx_feature_enabled( 'pagespeed_hub' ) ) {
		return new WP_Error( 'blueworx_psi_off', 'This site does not collect speed checks.', array( 'status' => 404 ) );
	}

	$header = (string) $request->get_header( 'authorization' );
	$key    = 0 === stripos( $header, 'Bearer ' ) ? trim( substr( $header, 7 ) ) : '';

	if ( ! blueworx_psi_hub_key_matches( $key ) ) {
		return new WP_Error( 'blueworx_psi_key', 'That key is not recognised.', array( 'status' => 403 ) );
	}

	return true;
}

/**
 * Takes a report from a site.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response|WP_Error
 */
function blueworx_psi_hub_receive( $request ) {
	if ( strlen( (string) $request->get_body() ) > BLUEWORX_PSI_HUB_MAX_BYTES ) {
		return new WP_Error( 'blueworx_psi_big', 'That report is too big.', array( 'status' => 413 ) );
	}

	$clean = blueworx_psi_hub_clean_payload( $request->get_json_params() );

	if ( null === $clean ) {
		return new WP_Error( 'blueworx_psi_bad', 'That report is not in the expected shape.', array( 'status' => 400 ) );
	}

	blueworx_psi_hub_store( $clean );

	return new WP_REST_Response( array( 'stored' => true ), 200 );
}

/**
 * Registers the route.
 *
 * @return void
 */
function blueworx_psi_hub_register_route() {
	register_rest_route(
		'blueworx/v1',
		'/speed-check',
		array(
			'methods'             => 'POST',
			'callback'            => 'blueworx_psi_hub_receive',
			'permission_callback' => 'blueworx_psi_hub_permission',
		)
	);
}
add_action( 'rest_api_init', 'blueworx_psi_hub_register_route' );

/**
 * Whether this request is a report for the collector, and nothing else.
 *
 * Exactly the collector's route, on the front door of the site (index.php, so
 * not wp-comments-post.php, admin-ajax.php or any other script), as a POST that
 * says its body is JSON. The path must be the whole route: an address that only
 * ends with it, or carries it as an extra query argument, is not.
 *
 * @return bool
 */
function blueworx_psi_hub_is_report_request() {
	if ( ! blueworx_feature_enabled( 'pagespeed_hub' ) ) {
		return false;
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	$type   = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) ) : '';
	$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';

	if ( 'POST' !== $method || 0 !== strpos( $type, 'application/json' ) || 'index.php' !== $script ) {
		return false;
	}

	// Nothing may steer the request somewhere else. WordPress lets a rest_route in
	// the query, a _method, or a method-override header replace what the address
	// says, and a query can drive other plugins' handlers. A report's address
	// carries nothing but (on the plain kind) the route itself.
	if ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) || isset( $_GET['_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only looked for, never read.
		return false;
	}

	// The address is compared as it came, not as a text cleaner would leave it:
	// the cleaner takes out %xx and <tags>, which WordPress would have read, so
	// the address compared would not be the address followed. Anything holding
	// either is not a report.
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as it is with a fixed address; nothing is kept or output.

	if ( false !== strpos( $uri, '%' ) || false !== strpbrk( $uri, '<>' ) ) {
		return false;
	}

	$path = '/' . trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
	$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

	// The pretty address: the site's own, then /wp-json/ and the route.
	if ( $base . '/wp-json/blueworx/v1/speed-check' === $path ) {
		return array() === $_GET && '' === (string) wp_parse_url( $uri, PHP_URL_QUERY ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only counted.
	}

	// The plain address: the site's front door, with the route named in the query, and no other argument.
	$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as it is with a fixed route; nothing is kept or output.

	if ( false !== strpos( $route, '%' ) || false !== strpbrk( $route, '<>' ) ) {
		return false;
	}

	$route = untrailingslashit( $route );

	return array( 'rest_route' ) === array_keys( $_GET ) && '/blueworx/v1/speed-check' === $route && in_array( $path, array( '' === $base ? '/' : $base, $base . '/index.php' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the names of the arguments are counted.
}

/**
 * Lets a report through Site Protection.
 *
 * Site Protection runs before WordPress knows the request is for the REST API,
 * and would turn a signed-out site's report away before its key was looked at.
 * The route checks the key itself.
 *
 * @param bool $applies Whether Site Protection applies to this request.
 * @return bool
 */
function blueworx_psi_hub_exempt_from_site_protection( $applies ) {
	return $applies && blueworx_psi_hub_is_report_request() ? false : $applies;
}

/**
 * Leaves a report's request with nothing for another plugin's form handling.
 *
 * Plugins that handle forms as WordPress starts (a shop's account sign-up, say)
 * read the posted fields. A report has none of its own, so any that arrive are
 * dropped before they can be read.
 *
 * @return void
 */
function blueworx_psi_hub_isolate_request() {
	if ( blueworx_psi_hub_is_report_request() ) {
		$_POST    = array();
		$_FILES   = array();
		$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is read from it here.
	}
}
add_action( 'plugins_loaded', 'blueworx_psi_hub_isolate_request', 0 );
add_filter( 'blueworx_site_protection_applies', 'blueworx_psi_hub_exempt_from_site_protection' );

/**
 * Cleans what a site sent, keeping only what the report uses.
 *
 * The key proves who sent it, not that it is well formed, so nothing is trusted:
 * every value is cut to its own type and length.
 *
 * @param mixed $data Decoded body.
 * @return array|null The cleaned report, or null when it has no usable address or results.
 */
function blueworx_psi_hub_clean_payload( $data ) {
	if ( ! is_array( $data ) || empty( $data['site'] ) || ! isset( $data['results'] ) || ! is_array( $data['results'] ) ) {
		return null;
	}

	$site = esc_url_raw( (string) $data['site'], array( 'http', 'https' ) );
	$host = strtolower( (string) wp_parse_url( $site, PHP_URL_HOST ) );

	if ( '' === $host ) {
		return null;
	}

	$int     = static function ( $row, $name ) {
		return isset( $row[ $name ] ) && is_numeric( $row[ $name ] ) ? (int) $row[ $name ] : null;
	};
	$results = array();

	foreach ( array_slice( $data['results'], 0, 40 ) as $row ) {
		if ( ! is_array( $row ) || empty( $row['path'] ) || empty( $row['strategy'] ) ) {
			continue;
		}

		$item = array(
			'path'     => substr( (string) preg_replace( '#[^A-Za-z0-9\-._~/%?&=+,]#', '', (string) $row['path'] ), 0, 200 ),
			'strategy' => 'desktop' === $row['strategy'] ? 'desktop' : 'mobile',
		);

		if ( isset( $row['error'] ) ) {
			$item['error'] = blueworx_psi_clean_text( $row['error'], 160 );
		} else {
			$item['score'] = max( 0, min( 100, (int) $int( $row, 'score' ) ) );
			$item['lcp']   = $int( $row, 'lcp' );
		}

		$results[] = $item;
	}

	$flags = array();

	foreach ( isset( $data['flags'] ) && is_array( $data['flags'] ) ? array_slice( $data['flags'], 0, 40 ) : array() as $flag ) {
		if ( ! is_array( $flag ) || empty( $flag['path'] ) || ! isset( $flag['score'] ) ) {
			continue;
		}

		$flags[] = array(
			'path'     => substr( (string) preg_replace( '#[^A-Za-z0-9\-._~/%?&=+,]#', '', (string) $flag['path'] ), 0, 200 ),
			'strategy' => isset( $flag['strategy'] ) && 'desktop' === $flag['strategy'] ? 'desktop' : 'mobile',
			'score'    => max( 0, min( 100, (int) $flag['score'] ) ),
			'reason'   => isset( $flag['reason'] ) && 'drop' === $flag['reason'] ? 'drop' : 'below',
			'previous' => $int( $flag, 'previous' ),
		);
	}

	return array(
		'site'    => $site,
		'name'    => blueworx_psi_clean_text( isset( $data['name'] ) ? $data['name'] : $host, 100 ),
		'plugin'  => blueworx_psi_clean_text( isset( $data['plugin'] ) ? $data['plugin'] : '', 20 ),
		'time'    => time(),
		'level'   => max( 1, min( 100, (int) $int( $data, 'level' ) ) ),
		'results' => $results,
		'flags'   => $flags,
	);
}

/**
 * The name of the option one site's report is kept in.
 *
 * One option for each site, so two sites reporting at the same moment each write
 * their own and neither can erase the other's.
 *
 * @param string $site The site's address.
 * @return string
 */
function blueworx_psi_hub_option_name( $site ) {
	$host = strtolower( (string) wp_parse_url( $site, PHP_URL_HOST ) . untrailingslashit( (string) wp_parse_url( $site, PHP_URL_PATH ) ) );

	return BLUEWORX_PSI_SITE_PREFIX . md5( $host );
}

/**
 * Keeps a site's latest report, and the home page's last few scores.
 *
 * @param array $payload A cleaned report.
 * @return void
 */
function blueworx_psi_hub_store( $payload ) {
	$name  = blueworx_psi_hub_option_name( $payload['site'] );
	$old   = get_option( $name, array() );
	$trend = is_array( $old ) && isset( $old['trend'] ) && is_array( $old['trend'] ) ? $old['trend'] : array();

	$trend[] = array(
		'time'    => (int) $payload['time'],
		'mobile'  => blueworx_psi_row_score( blueworx_psi_find( $payload['results'], '/', 'mobile' ) ),
		'desktop' => blueworx_psi_row_score( blueworx_psi_find( $payload['results'], '/', 'desktop' ) ),
	);

	$payload['trend'] = array_slice( $trend, -8 );

	update_option( $name, $payload, false );
}

/**
 * Every site's latest report, the newest first.
 *
 * @param bool $all Every report there is, not only the newest ones that are listed.
 * @return array[] Reports.
 */
function blueworx_psi_hub_sites( $all = false ) {
	global $wpdb;

	$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The reports are one option each; they are found by their shared name.
		$wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is core's own.
			$wpdb->esc_like( BLUEWORX_PSI_SITE_PREFIX ) . '%',
			BLUEWORX_PSI_HUB_MAX_ROWS
		),
		ARRAY_A
	);
	$sites = array();

	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		$site = maybe_unserialize( $row['option_value'] );

		if ( is_array( $site ) && isset( $site['site'], $site['name'], $site['time'], $site['level'], $site['results'], $site['flags'] ) && is_array( $site['results'] ) && is_array( $site['flags'] ) ) {
			$site['option'] = (string) $row['option_name'];
			$sites[]        = $site;
		}
	}

	// The newest reports first, by the time each was made: a row's place in the
	// table is when the site first reported, which says nothing about now.
	usort(
		$sites,
		static function ( $a, $b ) {
			return (int) $b['time'] <=> (int) $a['time'];
		}
	);

	return $all ? $sites : array_slice( $sites, 0, BLUEWORX_PSI_HUB_MAX_SITES );
}

/**
 * The lowest score a site's latest report holds.
 *
 * @param array $site A stored report.
 * @return int|null
 */
function blueworx_psi_hub_lowest( $site ) {
	$lowest = null;

	foreach ( $site['results'] as $row ) {
		if ( isset( $row['score'] ) && ( null === $lowest || $row['score'] < $lowest ) ) {
			$lowest = (int) $row['score'];
		}
	}

	return $lowest;
}

/**
 * Writes the combined email.
 *
 * @param array    $sites Stored reports.
 * @param int|null $now   The time it is written, for the tests.
 * @return string
 */
function blueworx_psi_digest_text( $sites, $now = null ) {
	$now     = null === $now ? time() : (int) $now;
	$fresh   = array();
	$quiet   = array();
	$flagged = array();

	foreach ( $sites as $site ) {
		if ( (int) $site['time'] < $now - BLUEWORX_PSI_QUIET_AFTER ) {
			$quiet[] = $site;
			continue;
		}

		$fresh[] = $site;

		if ( $site['flags'] ) {
			$flagged[] = $site;
		}
	}

	$by_lowest = static function ( $a, $b ) {
		$low_a = blueworx_psi_hub_lowest( $a );
		$low_b = blueworx_psi_hub_lowest( $b );

		return ( null === $low_a ? 101 : $low_a ) <=> ( null === $low_b ? 101 : $low_b );
	};

	usort( $fresh, $by_lowest );
	usort( $flagged, $by_lowest );

	$lines   = array();
	$lines[] = sprintf( 'Weekly Google speed checks: %d sites, %d need attention', count( $fresh ), count( $flagged ) );
	$lines[] = '';

	if ( $flagged ) {
		$lines[] = 'NEEDS ATTENTION';

		foreach ( $flagged as $site ) {
			$lines[] = sprintf( '%s (%s)', $site['name'], $site['site'] );

			foreach ( $site['flags'] as $flag ) {
				$lines[] = '  ' . blueworx_psi_flag_line( $flag, $site['level'] );
			}
		}

		$lines[] = '';
	}

	$lines[] = 'ALL SITES, SLOWEST FIRST (home page, phone / desktop, lowest of all pages)';

	foreach ( $fresh as $site ) {
		$home_m  = blueworx_psi_row_score( blueworx_psi_find( $site['results'], '/', 'mobile' ) );
		$home_d  = blueworx_psi_row_score( blueworx_psi_find( $site['results'], '/', 'desktop' ) );
		$lowest  = blueworx_psi_hub_lowest( $site );
		$errors  = count(
			array_filter(
				$site['results'],
				static function ( $row ) {
					return isset( $row['error'] );
				}
			)
		);
		$lines[] = sprintf(
			'%s: %s / %s, lowest %s%s',
			$site['name'],
			null === $home_m ? 'n/a' : $home_m,
			null === $home_d ? 'n/a' : $home_d,
			null === $lowest ? 'n/a' : $lowest,
			$errors ? sprintf( ' (%d checks could not be made)', $errors ) : ''
		);
	}

	if ( $quiet ) {
		$lines[] = '';
		$lines[] = 'NOT REPORTING FOR OVER 10 DAYS';

		foreach ( $quiet as $site ) {
			$lines[] = sprintf( '%s (%s), last reported %s', $site['name'], $site['site'], gmdate( 'j M Y', (int) $site['time'] ) );
		}
	}

	return implode( "\n", $lines ) . "\n";
}

/**
 * Forgets the sites that have not reported for a long time, so the list does not only grow.
 *
 * @return int How many were forgotten.
 */
function blueworx_psi_hub_forget_quiet() {
	$gone = 0;

	foreach ( blueworx_psi_hub_sites( true ) as $site ) {
		if ( (int) $site['time'] < time() - BLUEWORX_PSI_HUB_FORGET_AFTER && 0 === strpos( $site['option'], BLUEWORX_PSI_SITE_PREFIX ) ) {
			delete_option( $site['option'] );
			++$gone;
		}
	}

	return $gone;
}

/**
 * Sends the combined email.
 *
 * @return bool Whether the mail was accepted.
 */
function blueworx_psi_digest_send() {
	blueworx_psi_hub_forget_quiet();
	$sites = blueworx_psi_hub_sites();
	$text  = blueworx_psi_digest_text( $sites );
	$sent  = wp_mail( blueworx_speed_report_recipient(), 'Weekly Google speed checks', $text );

	update_option(
		'blueworx_psi_digest_last',
		array(
			'time' => time(),
			'sent' => (bool) $sent,
		),
		false
	);

	return (bool) $sent;
}

/**
 * The weekly event's callback.
 *
 * @return void
 */
function blueworx_psi_digest_cron() {
	if ( blueworx_feature_enabled( 'pagespeed_hub' ) ) {
		blueworx_psi_digest_send();
	}
}

/**
 * Keeps the weekly event in step with its switch. The first one goes out a day
 * after switching on, which leaves the sites' own rounds time to arrive.
 *
 * @return void
 */
function blueworx_psi_digest_sync_schedule() {
	$next = wp_next_scheduled( BLUEWORX_PSI_DIGEST_HOOK );

	if ( blueworx_feature_enabled( 'pagespeed_hub' ) ) {
		if ( ! $next ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'blueworx_weekly', BLUEWORX_PSI_DIGEST_HOOK );
		}
	} elseif ( $next ) {
		wp_clear_scheduled_hook( BLUEWORX_PSI_DIGEST_HOOK );
	}
}

/**
 * Sends the combined email now, for an administrator who pressed the button.
 *
 * @return void
 */
function blueworx_psi_digest_now() {
	if ( empty( $_POST['blueworx_psi_digest_now'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below, once it is known this is the button.
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to do this.', 'blueworx-labs-wordpress' ), '', array( 'response' => 403 ) );
	}

	blueworx_require_post_request();
	check_admin_referer( 'blueworx_psi_digest_now', 'blueworx_psi_digest_nonce' );

	$sent = blueworx_feature_enabled( 'pagespeed_hub' ) && blueworx_psi_digest_send();

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'           => 'blueworx-labs-wordpress',
				'section'        => 'performance',
				'blueworx_speed' => $sent ? 'digest_sent' : 'digest_failed',
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}

add_action( BLUEWORX_PSI_DIGEST_HOOK, 'blueworx_psi_digest_cron' );
add_action( 'init', 'blueworx_psi_digest_sync_schedule' );
add_action( 'admin_init', 'blueworx_psi_digest_now' );

/**
 * The panel under the collector's switch.
 *
 * @return string HTML.
 */
function blueworx_psi_hub_detail_html() {
	$flash  = isset( $_GET['blueworx_speed'] ) ? sanitize_key( wp_unslash( $_GET['blueworx_speed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which notice to show.
	$status = '';

	if ( 'digest_sent' === $flash || 'digest_failed' === $flash ) {
		$status = blueworx_ds_notice(
			array(
				'tone' => 'digest_sent' === $flash ? 'success' : 'warning',
				'text' => 'digest_sent' === $flash
					? __( 'The combined email was sent.', 'blueworx-labs-wordpress' )
					: __( 'The combined email could not be sent. Check that this site can send email.', 'blueworx-labs-wordpress' ),
			)
		);
	}

	$sites = blueworx_psi_hub_sites();
	usort(
		$sites,
		static function ( $a, $b ) {
			$low_a = blueworx_psi_hub_lowest( $a );
			$low_b = blueworx_psi_hub_lowest( $b );

			return ( null === $low_a ? 101 : $low_a ) <=> ( null === $low_b ? 101 : $low_b );
		}
	);

	$rows = '';

	foreach ( $sites as $site ) {
		$rows .= sprintf(
			'<tr><td><span class="bw-table__primary">%1$s</span></td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td class="bw-table__num">%5$d</td></tr>',
			esc_html( $site['name'] ),
			blueworx_psi_score_badge( blueworx_psi_row_score( blueworx_psi_find( $site['results'], '/', 'mobile' ) ) ),
			blueworx_psi_score_badge( blueworx_psi_row_score( blueworx_psi_find( $site['results'], '/', 'desktop' ) ) ),
			esc_html( blueworx_local_date( (int) $site['time'] ) ),
			count( $site['flags'] )
		);
	}

	$list = '' === $rows
		? '<p class="bw-field__help" data-testid="bw-psi-hub-empty">' . esc_html__( 'No site has sent its results yet.', 'blueworx-labs-wordpress' ) . '</p>'
		: sprintf(
			'<div class="bw-tablescroll"><table class="bw-table" data-testid="bw-psi-hub-table"><thead><tr><th>%1$s</th><th>%2$s</th><th>%3$s</th><th>%4$s</th><th class="bw-table__num">%5$s</th></tr></thead><tbody>%6$s</tbody></table></div>',
			esc_html__( 'Site', 'blueworx-labs-wordpress' ),
			esc_html__( 'Home, phone', 'blueworx-labs-wordpress' ),
			esc_html__( 'Home, desktop', 'blueworx-labs-wordpress' ),
			esc_html__( 'Last reported', 'blueworx-labs-wordpress' ),
			esc_html__( 'Flagged', 'blueworx-labs-wordpress' ),
			$rows
		);

	$key_set = defined( 'BLUEWORX_PSI_HUB_KEY' ) || '' !== (string) get_option( 'blueworx_psi_hub_key_hash', '' );

	return blueworx_detail_stack(
		$status . blueworx_ds_field(
			array(
				'label'   => __( 'Collector key', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_hub_key',
				'control' => blueworx_ds_input(
					array(
						'type'  => 'password',
						'name'  => 'blueworx_psi_hub_key',
						'id'    => 'blueworx_psi_hub_key',
						'value' => '',
						'attrs' => array(
							'autocomplete' => 'off',
							'placeholder'  => $key_set ? __( 'A key is saved', 'blueworx-labs-wordpress' ) : '',
							'minlength'    => (string) BLUEWORX_PSI_KEY_MIN,
						),
					)
				),
				'help'    => sprintf(
					/* translators: %d: the shortest key allowed. */
					__( 'At least %d letters and numbers. Every other site sends this as its Collector key. Only a scrambled copy is kept here, so it cannot be read back. Nothing is accepted until one is set. A BLUEWORX_PSI_HUB_KEY line in wp-config.php is used instead of this.', 'blueworx-labs-wordpress' ),
					BLUEWORX_PSI_KEY_MIN
				),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Sites that have reported', 'blueworx-labs-wordpress' ),
				'control' => $list,
				'help'    => __( 'The combined email goes to the speed report address once a week, with the sites that need attention first.', 'blueworx-labs-wordpress' ),
			)
		) . '<input type="hidden" name="blueworx_psi_digest_nonce" value="' . esc_attr( wp_create_nonce( 'blueworx_psi_digest_now' ) ) . '" />' . blueworx_ds_button(
			array(
				'label'   => __( 'Send the combined email now', 'blueworx-labs-wordpress' ),
				'icon'    => 'mail',
				'variant' => 'ghost',
				'size'    => 'sm',
				'type'    => 'submit',
				'attrs'   => array(
					'name'           => 'blueworx_psi_digest_now',
					'value'          => '1',
					'formaction'     => admin_url( 'admin.php?page=blueworx-labs-wordpress&section=performance' ),
					'formmethod'     => 'post',
					'formnovalidate' => true,
					'data-testid'    => 'bw-psi-digest-now',
				),
			)
		)
	);
}
