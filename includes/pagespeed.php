<?php
/**
 * Google speed checks (PageSpeed Insights) for every site.
 *
 * Once a week, and whenever an administrator asks, the site asks Google to
 * check its home page and a few key pages on a phone and on a desktop. Each
 * check is its own small job, one at a time, a short while apart, so no page
 * request waits on Google. The scores are kept as a history, and a page below
 * the agreed level (or one that dropped a lot since last time) is flagged.
 *
 * The result goes to one place: the hub (see pagespeed-hub.php), which sends a
 * single combined email for all sites. A site with no hub set only emails when
 * something is flagged. Switch it off under Performance as Google speed checks.
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google's PageSpeed Insights address.
 */
const BLUEWORX_PSI_API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

/**
 * The weekly event that starts a round of checks.
 */
const BLUEWORX_PSI_HOOK = 'blueworx_weekly_pagespeed';

/**
 * The event that makes the next check of a round.
 */
const BLUEWORX_PSI_STEP_HOOK = 'blueworx_pagespeed_step';

/**
 * How many rounds of results are kept (about half a year of weekly checks).
 */
const BLUEWORX_PSI_HISTORY_MAX = 26;

/**
 * How long a round may take from start to finish before it is given up.
 */
const BLUEWORX_PSI_RUN_MAX_AGE = 2 * DAY_IN_SECONDS;

/**
 * How many times one check is started before it is written down as failed.
 */
const BLUEWORX_PSI_CHECK_TRIES = 2;

/**
 * The value of a setting that may also be fixed in wp-config.php.
 *
 * A constant wins, so a key can be kept out of the database altogether.
 *
 * @param string $constant Constant name.
 * @param string $option   Option name.
 * @return string The value, or an empty string.
 */
function blueworx_psi_setting( $constant, $option ) {
	if ( defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
		return (string) constant( $constant );
	}

	return (string) get_option( $option, '' );
}

/**
 * The Google API key the checks use.
 *
 * Google answers a few checks without one, then refuses. A key (free, from
 * Google Cloud, with the PageSpeed Insights API switched on) lifts that.
 *
 * @return string The key, or an empty string.
 */
function blueworx_psi_api_key() {
	return trim( (string) apply_filters( 'blueworx_psi_api_key', blueworx_psi_setting( 'BLUEWORX_PSI_API_KEY', 'blueworx_psi_api_key' ) ) );
}

/**
 * The agreed level: a page scoring below this is flagged.
 *
 * @return int Score from 1 to 100.
 */
function blueworx_psi_threshold() {
	$saved = (int) get_option( 'blueworx_psi_threshold', 70 );
	$level = (int) apply_filters( 'blueworx_psi_threshold', $saved > 0 ? $saved : 70 );

	return max( 1, min( 100, $level ) );
}

/**
 * How many points a page may fall between two rounds before it is flagged.
 *
 * @return int Points.
 */
function blueworx_psi_drop_points() {
	return max( 1, (int) apply_filters( 'blueworx_psi_drop_points', 10 ) );
}

/**
 * Whether Google can reach this site at all.
 *
 * A local, staging-on-a-private-network or .test site cannot be checked from
 * outside, and asking would only record an error each week.
 *
 * @return bool
 */
function blueworx_psi_site_is_public() {
	$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$ok   = '' !== $host && false !== strpos( $host, '.' );

	if ( $ok && preg_match( '/\.(local|localhost|test|invalid|example|internal|lan)$/', $host ) ) {
		$ok = false;
	}

	if ( $ok && filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		$ok = false;
	}

	return (bool) apply_filters( 'blueworx_psi_site_is_public', $ok, $host );
}

/**
 * A path as a browser shows it, below the folder the site lives in.
 *
 * On a site at /news/, /news/contact/ is the page /contact/ of that site.
 *
 * @param string $path A path beginning with a slash.
 * @return string The path below the folder, or the path as it was on a site in no folder.
 */
function blueworx_psi_below_folder( $path ) {
	$base = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

	if ( '' === $base ) {
		return $path;
	}

	if ( $path === $base ) {
		return '/';
	}

	return 0 === strpos( $path, $base . '/' ) ? substr( $path, strlen( $base ) ) : $path;
}

/**
 * Turns whatever was typed for a page into a clean path on this site.
 *
 * An address on this site loses its host and (on a site in a folder) the folder,
 * once. A path without a host is taken as already relative to this site's
 * address, and is left as it is. The query string is kept, because on plain
 * permalinks it is what names the page (/?page_id=42). The fragment is dropped.
 *
 * @param string $line  An address or a path.
 * @param bool   $entry True when the path is being taken in (typed on the screen, or a link in a menu), as it appears in a browser: on a site in a folder it then loses the folder, once. False for a path already kept, which is relative to the site's address and is left as it is.
 * @return string A path beginning with a slash, or an empty string when it is not one of this site's.
 */
function blueworx_psi_clean_path( $line, $entry = false ) {
	$line = trim( (string) $line );

	if ( '' === $line ) {
		return '';
	}

	$query = '';

	if ( preg_match( '#^https?://#i', $line ) ) {
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$host = strtolower( (string) wp_parse_url( $line, PHP_URL_HOST ) );

		if ( '' === $host || $host !== $home ) {
			return '';
		}

		$path  = (string) wp_parse_url( $line, PHP_URL_PATH );
		$query = (string) wp_parse_url( $line, PHP_URL_QUERY );
		$path  = '' === $path ? '/' : $path;

		$path = blueworx_psi_below_folder( $path );
	} else {
		$line  = (string) strtok( $line, '#' );
		$parts = explode( '?', $line, 2 );
		$path  = '/' . ltrim( $parts[0], '/' );
		$query = isset( $parts[1] ) ? $parts[1] : '';

		if ( $entry ) {
			$path = blueworx_psi_below_folder( $path );
		}
	}

	$path = '/' . ltrim( $path, '/' );

	// Letters, numbers and the usual address characters only.
	if ( preg_match( '#[^A-Za-z0-9\-._~/%]#', $path ) || false !== strpos( $path, '..' ) || preg_match( '#[^A-Za-z0-9\-._~%&=+,]#', $query ) ) {
		return '';
	}

	return $path . ( '' !== $query ? '?' . $query : '' );
}

/**
 * The menu locations to look in, the theme's main navigation first.
 *
 * A footer or social menu is only used when nothing else has links.
 *
 * @return int[] Menu ids.
 */
function blueworx_psi_menu_ids() {
	$main  = array();
	$other = array();
	$last  = array();

	foreach ( array_filter( (array) get_nav_menu_locations() ) as $location => $menu_id ) {
		if ( preg_match( '/primary|main|header|^menu-1$/i', (string) $location ) ) {
			$main[] = (int) $menu_id;
		} elseif ( preg_match( '/footer|social|utility|legal|mobile/i', (string) $location ) ) {
			$last[] = (int) $menu_id;
		} else {
			$other[] = (int) $menu_id;
		}
	}

	return array_values( array_unique( array_merge( $main, $other, $last ) ) );
}

/**
 * The saved pages as the box shows them: as a browser shows them.
 *
 * What is kept is relative to the site's address. The box takes in browser
 * paths, so what it shows is put back below the folder; saving the screen again
 * then gives the same pages and never takes the folder off twice.
 *
 * @return string One path per line.
 */
function blueworx_psi_pages_for_box() {
	$base  = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	$lines = array();

	foreach ( (array) preg_split( '/\R/', (string) get_option( 'blueworx_psi_pages', '' ) ) as $line ) {
		$line = trim( (string) $line );

		if ( '' !== $line ) {
			$lines[] = $base . $line;
		}
	}

	return implode( "\n", $lines );
}

/**
 * The first few top-level links of the main menu, as paths.
 *
 * @param int $limit How many.
 * @return string[] Paths.
 */
function blueworx_psi_menu_paths( $limit = 3 ) {
	if ( ! function_exists( 'get_nav_menu_locations' ) || ! function_exists( 'wp_get_nav_menu_items' ) ) {
		return array();
	}

	$paths = array();

	foreach ( blueworx_psi_menu_ids() as $menu_id ) {
		$items = wp_get_nav_menu_items( $menu_id );

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! empty( $item->menu_item_parent ) ) {
				continue;
			}

			$path = blueworx_psi_clean_path( (string) $item->url, true );

			if ( '' !== $path && '/' !== $path && ! in_array( $path, $paths, true ) ) {
				$paths[] = $path;
			}
		}

		if ( $paths ) {
			break;
		}
	}

	return array_slice( $paths, 0, $limit );
}

/**
 * The pages to check: the home page first, then the pages chosen on the screen,
 * or (when none are chosen) the first links of the main menu.
 *
 * @return string[] Paths, each beginning with a slash.
 */
function blueworx_psi_paths() {
	$paths = array( '/' );
	$typed = preg_split( '/\R/', (string) get_option( 'blueworx_psi_pages', '' ) );
	$extra = array();

	foreach ( is_array( $typed ) ? $typed : array() as $line ) {
		$path = blueworx_psi_clean_path( $line );

		if ( '' !== $path && '/' !== $path ) {
			$extra[] = $path;
		}
	}

	if ( ! $extra ) {
		$extra = blueworx_psi_menu_paths( 3 );
	}

	$paths = array_values( array_unique( array_merge( $paths, $extra ) ) );
	$paths = (array) apply_filters( 'blueworx_psi_paths', $paths );
	$clean = array();

	foreach ( $paths as $path ) {
		$path = blueworx_psi_clean_path( (string) $path );

		if ( '' !== $path && ! in_array( $path, $clean, true ) ) {
			$clean[] = $path;
		}
	}

	// A round is one page at a time, so a long list is a long round. Five pages
	// (ten checks) is the default; a site that needs more can say so.
	$max = max( 1, (int) apply_filters( 'blueworx_psi_max_pages', 5 ) );

	return array_slice( $clean ? $clean : array( '/' ), 0, $max );
}

/**
 * The checks one round makes: every page, on a phone and on a desktop.
 *
 * @return array[] Each has path, url, strategy and tries.
 */
function blueworx_psi_jobs() {
	$jobs = array();

	foreach ( blueworx_psi_paths() as $path ) {
		foreach ( array( 'mobile', 'desktop' ) as $strategy ) {
			$jobs[] = array(
				'path'     => $path,
				'url'      => untrailingslashit( home_url( '/' ) ) . $path,
				'strategy' => $strategy,
				'tries'    => 0,
			);
		}
	}

	return $jobs;
}

/**
 * A short, plain version of text from Google.
 *
 * @param mixed $text   Text.
 * @param int   $length Longest allowed.
 * @return string Text without markup or links.
 */
function blueworx_psi_clean_text( $text, $length = 100 ) {
	$text = sanitize_text_field( (string) $text );
	// Google's titles can carry a markdown link: keep the words, drop the address.
	$text = (string) preg_replace( '/\[([^\]]*)\]\([^)]*\)/', '$1', $text );

	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
}

/**
 * Picks the useful facts out of Google's answer.
 *
 * @param mixed $data Decoded answer.
 * @return array Scores (0 to 100), timings, and the biggest things to fix. 'error' says why not, when it could not be scored.
 */
function blueworx_psi_parse( $data ) {
	$lh = is_array( $data ) && isset( $data['lighthouseResult'] ) && is_array( $data['lighthouseResult'] ) ? $data['lighthouseResult'] : array();

	if ( ! $lh ) {
		return array( 'error' => 'Google sent back no result.' );
	}

	if ( ! empty( $lh['runtimeError']['message'] ) ) {
		return array( 'error' => blueworx_psi_clean_text( $lh['runtimeError']['message'], 160 ) );
	}

	$cats  = isset( $lh['categories'] ) && is_array( $lh['categories'] ) ? $lh['categories'] : array();
	$score = static function ( $name ) use ( $cats ) {
		return isset( $cats[ $name ]['score'] ) && is_numeric( $cats[ $name ]['score'] ) ? (int) round( 100 * (float) $cats[ $name ]['score'] ) : null;
	};

	if ( null === $score( 'performance' ) ) {
		return array( 'error' => 'Google could not score this page.' );
	}

	$audits  = isset( $lh['audits'] ) && is_array( $lh['audits'] ) ? $lh['audits'] : array();
	$numeric = static function ( $id ) use ( $audits ) {
		return isset( $audits[ $id ]['numericValue'] ) && is_numeric( $audits[ $id ]['numericValue'] ) ? (float) $audits[ $id ]['numericValue'] : null;
	};
	$whole   = static function ( $value ) {
		return null === $value ? null : (int) round( $value );
	};

	// What to fix first: the failing checks Google ranks under performance, the
	// ones that would save the most time at the top.
	$ranked = array();
	$refs   = isset( $cats['performance']['auditRefs'] ) && is_array( $cats['performance']['auditRefs'] ) ? $cats['performance']['auditRefs'] : array();

	foreach ( $refs as $ref ) {
		if ( isset( $ref['id'], $ref['group'] ) && in_array( $ref['group'], array( 'load-opportunities', 'diagnostics', 'insights' ), true ) ) {
			$ranked[ $ref['id'] ] = true;
		}
	}

	$fix = array();

	foreach ( $audits as $id => $audit ) {
		if ( ! isset( $ranked[ $id ] ) || ! is_array( $audit ) ) {
			continue;
		}

		// Older audits say what they would save in details; the newer insights
		// (Lighthouse 13) say it per measure, in metricSavings.
		$saves = isset( $audit['details']['overallSavingsMs'] ) && is_numeric( $audit['details']['overallSavingsMs'] ) ? (int) round( (float) $audit['details']['overallSavingsMs'] ) : 0;

		if ( isset( $audit['metricSavings'] ) && is_array( $audit['metricSavings'] ) ) {
			foreach ( array( 'LCP', 'FCP', 'TBT', 'INP' ) as $measure ) {
				if ( isset( $audit['metricSavings'][ $measure ] ) && is_numeric( $audit['metricSavings'][ $measure ] ) ) {
					$saves = max( $saves, (int) round( (float) $audit['metricSavings'][ $measure ] ) );
				}
			}
		}

		$has_score = isset( $audit['score'] ) && is_numeric( $audit['score'] );

		// Failing, or (for an insight with no score of its own) saving real time.
		if ( $has_score ? (float) $audit['score'] >= 0.9 : $saves < 50 ) {
			continue;
		}

		$fix[] = array(
			'id'     => sanitize_key( (string) $id ),
			'title'  => blueworx_psi_clean_text( isset( $audit['title'] ) ? $audit['title'] : $id, 100 ),
			'detail' => blueworx_psi_clean_text( isset( $audit['displayValue'] ) ? $audit['displayValue'] : '', 60 ),
			'saves'  => $saves,
		);
	}

	usort(
		$fix,
		static function ( $a, $b ) {
			return $b['saves'] <=> $a['saves'];
		}
	);

	$cls = $numeric( 'cumulative-layout-shift' );

	return array(
		'score'    => $score( 'performance' ),
		'access'   => $score( 'accessibility' ),
		'practice' => $score( 'best-practices' ),
		'seo'      => $score( 'seo' ),
		'fcp'      => $whole( $numeric( 'first-contentful-paint' ) ),
		'lcp'      => $whole( $numeric( 'largest-contentful-paint' ) ),
		'tbt'      => $whole( $numeric( 'total-blocking-time' ) ),
		'si'       => $whole( $numeric( 'speed-index' ) ),
		'cls'      => null === $cls ? null : round( $cls, 3 ),
		'fix'      => array_slice( $fix, 0, 5 ),
	);
}

/**
 * Asks Google to check one page.
 *
 * @param string $url      Page address.
 * @param string $strategy 'mobile' or 'desktop'.
 * @return array The parsed answer from blueworx_psi_parse(), or an array with 'error' and 'transient' (whether trying again later could help).
 */
function blueworx_psi_request( $url, $strategy ) {
	$query = array(
		'url'      => $url,
		'strategy' => 'desktop' === $strategy ? 'desktop' : 'mobile',
	);
	$key   = blueworx_psi_api_key();

	if ( '' !== $key ) {
		$query['key'] = $key;
	}

	// The categories repeat the one name, which an array of arguments cannot say.
	$address = BLUEWORX_PSI_API . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 )
		. '&category=performance&category=accessibility&category=best-practices&category=seo';

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 150 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- A check can take a minute; a host that forbids this keeps its own limit.
	}

	$response = wp_remote_get(
		$address,
		array(
			'timeout'    => 120,
			'user-agent' => 'BlueWorx speed check',
		)
	);

	if ( is_wp_error( $response ) ) {
		return array(
			'error'     => 'Google could not be reached.',
			'transient' => true,
		);
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

	if ( 200 !== $code ) {
		$why = is_array( $data ) && ! empty( $data['error']['message'] ) ? blueworx_psi_clean_text( $data['error']['message'], 140 ) : '';

		if ( 429 === $code ) {
			$why = 'Too many checks were asked for. Add a Google API key to lift the limit.';
		}

		return array(
			'error'     => sprintf( 'Google answered %d%s', $code, '' !== $why ? ': ' . $why : '.' ),
			'transient' => 429 === $code || $code >= 500,
		);
	}

	return blueworx_psi_parse( $data );
}

/**
 * The round in progress, if there is one.
 *
 * @return array|null Run, or null.
 */
function blueworx_psi_run() {
	$run = get_option( 'blueworx_psi_run', null );

	return is_array( $run ) && isset( $run['queue'], $run['results'], $run['started'] ) ? $run : null;
}

/**
 * Whether a round is under way. One that is still not finished two days after it
 * began is given up, so a round that can never finish cannot block every later
 * one. A slow site (one whose scheduled jobs only run when somebody visits) is
 * not given up on sooner: its steps may each be hours late.
 *
 * @return bool
 */
function blueworx_psi_running() {
	$run = blueworx_psi_run();

	return null !== $run && (int) $run['started'] > time() - BLUEWORX_PSI_RUN_MAX_AGE;
}

/**
 * How long to wait between one check and the next.
 *
 * @return int Seconds.
 */
function blueworx_psi_step_delay() {
	return max( 0, (int) apply_filters( 'blueworx_psi_step_delay', 20 ) );
}

/**
 * How long after a check begins before it is taken to have been cut short.
 *
 * WordPress takes a job off its list before running it, so a check the host
 * stopped half way would leave nothing to carry the round on. Each check
 * therefore books a second job first, which only runs if the check never ended.
 * Google is given two minutes, so this is longer.
 *
 * @return int Seconds.
 */
function blueworx_psi_recover_after() {
	return max( 60, (int) apply_filters( 'blueworx_psi_recover_after', 5 * MINUTE_IN_SECONDS ) );
}

/**
 * Starts a round of checks.
 *
 * @param bool $manual Whether somebody asked for it.
 * @return string 'started', 'running' (one is already going), 'private' (Google cannot reach this site) or 'off'.
 */
function blueworx_psi_start( $manual = false ) {
	if ( ! blueworx_feature_enabled( 'pagespeed' ) ) {
		return 'off';
	}

	if ( ! blueworx_psi_site_is_public() ) {
		return 'private';
	}

	if ( blueworx_psi_running() ) {
		return 'running';
	}

	update_option(
		'blueworx_psi_run',
		array(
			'started' => time(),
			'updated' => time(),
			'manual'  => (bool) $manual,
			'queue'   => blueworx_psi_jobs(),
			'results' => array(),
		),
		false
	);

	wp_clear_scheduled_hook( BLUEWORX_PSI_STEP_HOOK );
	wp_schedule_single_event( time(), BLUEWORX_PSI_STEP_HOOK );

	if ( $manual && function_exists( 'spawn_cron' ) ) {
		spawn_cron();
	}

	return 'started';
}

/**
 * Makes one check of the round, then leaves the next for a little later.
 *
 * @return void
 */
function blueworx_psi_step() {
	$run = blueworx_psi_run();

	if ( null === $run ) {
		return;
	}

	if ( ! blueworx_feature_enabled( 'pagespeed' ) || (int) $run['started'] <= time() - BLUEWORX_PSI_RUN_MAX_AGE ) {
		delete_option( 'blueworx_psi_run' );
		wp_clear_scheduled_hook( BLUEWORX_PSI_STEP_HOOK );
		return;
	}

	// A check that began and never ended was cut short (the host stopped it).
	// It is tried once more, then written down as not finished, so one page that
	// always kills the worker cannot hold the round up for ever.
	if ( ! empty( $run['current'] ) && is_array( $run['current'] ) ) {
		$lost = $run['current'];
		unset( $run['current'] );

		if ( (int) $lost['tries'] >= BLUEWORX_PSI_CHECK_TRIES ) {
			$run['results'][] = array(
				'path'     => $lost['path'],
				'strategy' => $lost['strategy'],
				'error'    => 'The check did not finish.',
			);
		} else {
			array_unshift( $run['queue'], $lost );
		}
	}

	$job = array_shift( $run['queue'] );

	if ( is_array( $job ) ) {
		++$job['tries'];
		$run['current'] = $job;
		$run['updated'] = time();
		update_option( 'blueworx_psi_run', $run, false );

		// The job that carries the round on if this one is cut short.
		wp_clear_scheduled_hook( BLUEWORX_PSI_STEP_HOOK );
		wp_schedule_single_event( time() + blueworx_psi_recover_after(), BLUEWORX_PSI_STEP_HOOK );

		$got = blueworx_psi_request( $job['url'], $job['strategy'] );
		unset( $run['current'] );

		if ( isset( $got['error'] ) && ! empty( $got['transient'] ) && (int) $job['tries'] < BLUEWORX_PSI_CHECK_TRIES ) {
			// Another go, after the others: a busy moment often passes.
			$run['queue'][] = $job;
		} else {
			unset( $got['transient'] );
			$run['results'][] = array_merge(
				array(
					'path'     => $job['path'],
					'strategy' => $job['strategy'],
				),
				$got
			);
		}
	}

	$run['updated'] = time();
	wp_clear_scheduled_hook( BLUEWORX_PSI_STEP_HOOK );

	if ( $run['queue'] ) {
		update_option( 'blueworx_psi_run', $run, false );
		wp_schedule_single_event( time() + blueworx_psi_step_delay(), BLUEWORX_PSI_STEP_HOOK );
		return;
	}

	delete_option( 'blueworx_psi_run' );
	blueworx_psi_finish( $run );
}

/**
 * The pages that are below the agreed level, or fell a lot since the last round.
 *
 * @param array $results  This round's results.
 * @param array $previous The round before's results (may be empty).
 * @param int   $level    The agreed level.
 * @return array[] Each has path, strategy, score, reason ('below' or 'drop') and previous (score or null).
 */
function blueworx_psi_flags( $results, $previous, $level ) {
	$before = array();

	foreach ( $previous as $row ) {
		if ( isset( $row['score'] ) && null !== $row['score'] ) {
			$before[ $row['strategy'] . ' ' . $row['path'] ] = (int) $row['score'];
		}
	}

	$flags = array();
	$drop  = blueworx_psi_drop_points();

	foreach ( $results as $row ) {
		if ( ! isset( $row['score'] ) || null === $row['score'] ) {
			continue;
		}

		$was    = isset( $before[ $row['strategy'] . ' ' . $row['path'] ] ) ? $before[ $row['strategy'] . ' ' . $row['path'] ] : null;
		$reason = '';

		if ( (int) $row['score'] < $level ) {
			$reason = 'below';
		} elseif ( null !== $was && $was - (int) $row['score'] >= $drop ) {
			$reason = 'drop';
		}

		if ( '' !== $reason ) {
			$flags[] = array(
				'path'     => $row['path'],
				'strategy' => $row['strategy'],
				'score'    => (int) $row['score'],
				'reason'   => $reason,
				'previous' => $was,
			);
		}
	}

	return $flags;
}

/**
 * The saved history, newest last.
 *
 * @return array[] Rounds, each with time, level, results and flags.
 */
function blueworx_psi_history() {
	$history = get_option( 'blueworx_psi_history', array() );

	return is_array( $history ) ? array_values( array_filter( $history, 'is_array' ) ) : array();
}

/**
 * Keeps the finished round and passes it on.
 *
 * @param array $run The round, with its results.
 * @return array The history entry.
 */
function blueworx_psi_finish( $run ) {
	$history  = blueworx_psi_history();
	$previous = $history ? $history[ count( $history ) - 1 ]['results'] : array();
	$level    = blueworx_psi_threshold();
	$entry    = array(
		'time'    => time(),
		'level'   => $level,
		'results' => array_values( $run['results'] ),
		'flags'   => blueworx_psi_flags( $run['results'], is_array( $previous ) ? $previous : array(), $level ),
	);

	$history[] = $entry;
	update_option( 'blueworx_psi_history', array_slice( $history, -BLUEWORX_PSI_HISTORY_MAX ), false );

	blueworx_psi_deliver( $entry );

	return $entry;
}

/**
 * What is sent about this site, to the hub or in an alert.
 *
 * @param array $entry A history entry.
 * @return array
 */
function blueworx_psi_payload( $entry ) {
	return array(
		'site'    => home_url( '/' ),
		'name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		'plugin'  => defined( 'BLUEWORX_LABS_VERSION' ) ? BLUEWORX_LABS_VERSION : '',
		'time'    => (int) $entry['time'],
		'level'   => (int) $entry['level'],
		'results' => $entry['results'],
		'flags'   => $entry['flags'],
	);
}

/**
 * Passes a finished round to the one place that reads it.
 *
 * @param array $entry A history entry.
 * @return void
 */
function blueworx_psi_deliver( $entry ) {
	$payload = blueworx_psi_payload( $entry );

	// The hub itself keeps its own result without sending it anywhere.
	if ( blueworx_feature_enabled( 'pagespeed_hub' ) ) {
		blueworx_psi_hub_store( $payload );
		return;
	}

	if ( blueworx_psi_hub_configured() ) {
		$sent = blueworx_psi_push( $payload );

		update_option(
			'blueworx_psi_sent',
			array(
				'time' => time(),
				'ok'   => $sent,
			),
			false
		);

		// If the hub could not be reached, a flagged page still must not go quiet.
		if ( $sent ) {
			return;
		}
	}

	if ( $payload['flags'] ) {
		blueworx_psi_alert( $payload );
	}
}

/**
 * Emails the flagged pages, for a site with no hub (or one that could not be reached).
 *
 * @param array $payload From blueworx_psi_payload().
 * @return bool Whether the mail was accepted.
 */
function blueworx_psi_alert( $payload ) {
	$subject = preg_replace( '/[\r\n]+/', ' ', sprintf( 'Speed alert: %s', $payload['name'] ) );

	return (bool) wp_mail( blueworx_speed_report_recipient(), $subject, blueworx_psi_alert_text( $payload ) );
}

/**
 * One flagged page, in a line.
 *
 * @param array $flag  From blueworx_psi_flags().
 * @param int   $level The agreed level.
 * @return string
 */
function blueworx_psi_flag_line( $flag, $level ) {
	if ( 'drop' === $flag['reason'] ) {
		return sprintf( '%s on %s: %d, down from %d', $flag['path'], $flag['strategy'], $flag['score'], (int) $flag['previous'] );
	}

	return sprintf( '%s on %s: %d, below %d', $flag['path'], $flag['strategy'], $flag['score'], $level );
}

/**
 * The alert's text.
 *
 * @param array $payload From blueworx_psi_payload().
 * @return string
 */
function blueworx_psi_alert_text( $payload ) {
	$lines   = array();
	$lines[] = sprintf( 'Google speed check: %s', $payload['name'] );
	$lines[] = $payload['site'];
	$lines[] = '';
	$lines[] = sprintf( 'These pages need a look (agreed level: %d):', $payload['level'] );

	foreach ( $payload['flags'] as $flag ) {
		$lines[] = '- ' . blueworx_psi_flag_line( $flag, $payload['level'] );
	}

	return implode( "\n", $lines ) . "\n";
}

/**
 * Keeps the weekly event in step with its switch.
 *
 * It starts a few hours after the switch goes on, a different few for every
 * site, so a hundred sites do not all ask Google in the same minute.
 *
 * @return void
 */
function blueworx_psi_sync_schedule() {
	$next = wp_next_scheduled( BLUEWORX_PSI_HOOK );

	if ( blueworx_feature_enabled( 'pagespeed' ) ) {
		// A round whose next step was lost (a cleared cron list, say) is carried on.
		if ( blueworx_psi_running() && ! wp_next_scheduled( BLUEWORX_PSI_STEP_HOOK ) ) {
			wp_schedule_single_event( time(), BLUEWORX_PSI_STEP_HOOK );
		}

		if ( ! $next ) {
			$spread = (int) ( (int) sprintf( '%u', crc32( home_url( '/' ) ) ) % ( 6 * HOUR_IN_SECONDS ) );

			wp_schedule_event( time() + HOUR_IN_SECONDS + $spread, 'blueworx_weekly', BLUEWORX_PSI_HOOK );
		}
	} else {
		if ( $next ) {
			wp_clear_scheduled_hook( BLUEWORX_PSI_HOOK );
		}

		if ( wp_next_scheduled( BLUEWORX_PSI_STEP_HOOK ) ) {
			wp_clear_scheduled_hook( BLUEWORX_PSI_STEP_HOOK );
		}
	}
}

/**
 * The weekly event's callback.
 *
 * @return void
 */
function blueworx_psi_cron() {
	blueworx_psi_start( false );
}

/**
 * Starts a round for an administrator who pressed the button.
 *
 * Posts back to the settings screen, like the weekly report's button, because
 * the settings form around it carries its own hidden "action".
 *
 * @return void
 */
function blueworx_psi_now() {
	if ( empty( $_POST['blueworx_psi_now'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below, once it is known this is the button.
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to do this.', 'blueworx-labs-wordpress' ), '', array( 'response' => 403 ) );
	}

	blueworx_require_post_request();
	check_admin_referer( 'blueworx_psi_now', 'blueworx_psi_nonce' );

	$result = blueworx_psi_start( true );

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'           => 'blueworx-labs-wordpress',
				'section'        => 'performance',
				'blueworx_speed' => $result,
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}

add_action( BLUEWORX_PSI_HOOK, 'blueworx_psi_cron' );
add_action( BLUEWORX_PSI_STEP_HOOK, 'blueworx_psi_step' );
add_action( 'init', 'blueworx_psi_sync_schedule' );
add_action( 'admin_init', 'blueworx_psi_now' );

/**
 * Saves the Google speed check settings from the Enhancements form.
 *
 * Called from the one save handler, after it has checked the nonce and the
 * visitor's capability.
 *
 * @return void
 */
function blueworx_save_pagespeed_settings() {
	if ( isset( $_POST['blueworx_psi_threshold'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		update_option( 'blueworx_psi_threshold', max( 1, min( 100, (int) $_POST['blueworx_psi_threshold'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; cast to a number.
	}

	if ( isset( $_POST['blueworx_psi_pages'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		// Every line goes through the path check, which keeps only address characters. The usual text cleaner is not used: it would take the %C3 out of /caf%C3%A9/.
		$lines = preg_split( '/\R/', (string) wp_unslash( $_POST['blueworx_psi_pages'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; each line is cleaned by blueworx_psi_clean_path().
		$clean = array();

		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$path = blueworx_psi_clean_path( $line, true );

			if ( '' !== $path && '/' !== $path && ! in_array( $path, $clean, true ) ) {
				$clean[] = $path;
			}
		}

		update_option( 'blueworx_psi_pages', implode( "\n", array_slice( $clean, 0, 4 ) ), false );
	}

	// A key is never shown again, so a blank box means "leave it as it is".
	if ( ! empty( $_POST['blueworx_psi_api_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		update_option( 'blueworx_psi_api_key', blueworx_psi_clean_key( wp_unslash( $_POST['blueworx_psi_api_key'] ) ), false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; cleaned by the callee.
	}

	if ( isset( $_POST['blueworx_psi_hub_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		update_option( 'blueworx_psi_hub_url', blueworx_psi_clean_hub_url( wp_unslash( $_POST['blueworx_psi_hub_url'] ) ), false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; cleaned by the callee.
	}

	if ( ! empty( $_POST['blueworx_psi_hub_site_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		update_option( 'blueworx_psi_hub_site_key', blueworx_psi_clean_key( wp_unslash( $_POST['blueworx_psi_hub_site_key'] ) ), false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; cleaned by the callee.
	}

	if ( ! empty( $_POST['blueworx_psi_hub_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		$key = blueworx_psi_clean_key( wp_unslash( $_POST['blueworx_psi_hub_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by the calling handler; cleaned by the callee.

		// Only a hash is kept: the hub never needs to read the key back. A key
		// too short to be safe is refused rather than saved.
		if ( strlen( $key ) >= BLUEWORX_PSI_KEY_MIN ) {
			update_option( 'blueworx_psi_hub_key_hash', hash( 'sha256', $key ), false );
		}
	}
}

/**
 * Keeps only the characters a key is made of.
 *
 * @param string $key What was typed or pasted.
 * @return string
 */
function blueworx_psi_clean_key( $key ) {
	return (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( (string) $key ) );
}

/**
 * A score as a badge: the colours Google uses (90 and over good, 50 to 89 needs work, below 50 poor).
 *
 * @param int|null $score Score or null.
 * @return string HTML.
 */
function blueworx_psi_score_badge( $score ) {
	if ( null === $score ) {
		return blueworx_ds_badge( '–', 'neutral' );
	}

	return blueworx_ds_badge( (string) (int) $score, $score >= 90 ? 'success' : ( $score >= 50 ? 'warning' : 'danger' ) );
}

/**
 * The row for one page and one device in a round's results.
 *
 * @param array  $results  A round's results.
 * @param string $path     Page path.
 * @param string $strategy 'mobile' or 'desktop'.
 * @return array|null The row, or null.
 */
function blueworx_psi_find( $results, $path, $strategy ) {
	foreach ( $results as $row ) {
		if ( $row['path'] === $path && $row['strategy'] === $strategy ) {
			return $row;
		}
	}

	return null;
}

/**
 * The score of a row, or null when it has none.
 *
 * @param array|null $row A result row.
 * @return int|null
 */
function blueworx_psi_row_score( $row ) {
	return is_array( $row ) && isset( $row['score'] ) ? (int) $row['score'] : null;
}

/**
 * The distinct pages in a round's results, in the order they were checked.
 *
 * @param array $results A round's results.
 * @return string[] Paths.
 */
function blueworx_psi_paths_of( $results ) {
	$paths = array();

	foreach ( $results as $row ) {
		if ( ! in_array( $row['path'], $paths, true ) ) {
			$paths[] = $row['path'];
		}
	}

	return $paths;
}

/**
 * The flash message for the button's answer.
 *
 * @param string $flash What happened.
 * @return string HTML, or an empty string.
 */
function blueworx_psi_flash_html( $flash ) {
	$messages = array(
		'started' => array( 'success', __( 'A speed check has started. It takes a few minutes. Reload this page to see the results.', 'blueworx-labs-wordpress' ) ),
		'running' => array( 'info', __( 'A speed check is already running. Reload this page in a few minutes.', 'blueworx-labs-wordpress' ) ),
		'private' => array( 'warning', __( 'Google cannot reach this site, so it cannot be checked. It needs a public address.', 'blueworx-labs-wordpress' ) ),
		'off'     => array( 'warning', __( 'Switch Google speed checks on and save first.', 'blueworx-labs-wordpress' ) ),
	);

	if ( ! isset( $messages[ $flash ] ) ) {
		return '';
	}

	return blueworx_ds_notice(
		array(
			'tone' => $messages[ $flash ][0],
			'text' => $messages[ $flash ][1],
		)
	);
}

/**
 * The tables of the latest round and of the history.
 *
 * @param array $history The saved history.
 * @return string HTML.
 */
function blueworx_psi_results_html( $history ) {
	if ( ! $history ) {
		return '<p class="bw-field__help" data-testid="bw-psi-empty">' . esc_html__( 'No speed check has finished yet. The first runs within a day of switching this on.', 'blueworx-labs-wordpress' ) . '</p>';
	}

	$last = $history[ count( $history ) - 1 ];
	$rows = '';

	foreach ( blueworx_psi_paths_of( $last['results'] ) as $path ) {
		$mobile  = blueworx_psi_find( $last['results'], $path, 'mobile' );
		$desktop = blueworx_psi_find( $last['results'], $path, 'desktop' );
		$lcp     = $mobile && isset( $mobile['lcp'] ) ? number_format_i18n( $mobile['lcp'] / 1000, 1 ) : '–';
		$rows   .= sprintf(
			'<tr><td><span class="bw-table__primary">%1$s</span></td><td>%2$s</td><td>%3$s</td><td class="bw-table__num">%4$s</td></tr>',
			esc_html( $path ),
			blueworx_psi_score_badge( blueworx_psi_row_score( $mobile ) ),
			blueworx_psi_score_badge( blueworx_psi_row_score( $desktop ) ),
			esc_html( $lcp )
		);
	}

	$html = sprintf(
		'<p class="bw-field__help">%1$s</p><div class="bw-tablescroll"><table class="bw-table" data-testid="bw-psi-table"><thead><tr><th>%2$s</th><th>%3$s</th><th>%4$s</th><th class="bw-table__num">%5$s</th></tr></thead><tbody>%6$s</tbody></table></div>',
		esc_html(
			sprintf(
				/* translators: 1: date, 2: number of pages flagged. */
				_n( 'Checked on %1$s. %2$d page needs a look.', 'Checked on %1$s. %2$d pages need a look.', count( $last['flags'] ), 'blueworx-labs-wordpress' ),
				blueworx_local_date( (int) $last['time'] ),
				count( $last['flags'] )
			)
		),
		esc_html__( 'Page', 'blueworx-labs-wordpress' ),
		esc_html__( 'Phone', 'blueworx-labs-wordpress' ),
		esc_html__( 'Desktop', 'blueworx-labs-wordpress' ),
		esc_html__( 'Phone load (s)', 'blueworx-labs-wordpress' ),
		$rows
	);

	// Why a check failed, which pages are flagged, and what Google says to fix first.
	$flagged = array();

	foreach ( $last['flags'] as $flag ) {
		$flagged[ $flag['strategy'] . ' ' . $flag['path'] ] = blueworx_psi_flag_line( $flag, (int) $last['level'] );
	}

	$notes = array();

	foreach ( $last['results'] as $row ) {
		$term = $row['path'] . ( 'desktop' === $row['strategy'] ? ' (desktop)' : ' (phone)' );

		if ( isset( $row['error'] ) ) {
			$notes[ $term ] = esc_html( sprintf( /* translators: %s: why Google could not check the page. */ __( 'Could not be checked: %s', 'blueworx-labs-wordpress' ), $row['error'] ) );
			continue;
		}

		$fixes = array();

		foreach ( isset( $row['fix'] ) && is_array( $row['fix'] ) ? $row['fix'] : array() as $fix ) {
			$fixes[] = $fix['title'] . ( ! empty( $fix['saves'] ) ? sprintf( ' (about %s s)', number_format_i18n( $fix['saves'] / 1000, 1 ) ) : '' );
		}

		$flag = isset( $flagged[ $row['strategy'] . ' ' . $row['path'] ] ) ? $flagged[ $row['strategy'] . ' ' . $row['path'] ] : '';

		if ( '' !== $flag || ( $fixes && (int) $row['score'] < 90 ) ) {
			$notes[ $term ] = esc_html( trim( ( '' !== $flag ? $flag . '. ' : '' ) . ( $fixes ? __( 'Fix first: ', 'blueworx-labs-wordpress' ) . implode( '; ', $fixes ) . '.' : '' ) ) );
		}
	}

	if ( $notes ) {
		$html .= '<div data-testid="bw-psi-notes">' . blueworx_ds_description_list( $notes ) . '</div>';
	}

	$past = '';

	foreach ( array_reverse( $history ) as $round ) {
		$past .= sprintf(
			'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td class="bw-table__num">%4$d</td></tr>',
			esc_html( blueworx_local_date( (int) $round['time'] ) ),
			blueworx_psi_score_badge( blueworx_psi_row_score( blueworx_psi_find( $round['results'], '/', 'mobile' ) ) ),
			blueworx_psi_score_badge( blueworx_psi_row_score( blueworx_psi_find( $round['results'], '/', 'desktop' ) ) ),
			count( $round['flags'] )
		);
	}

	return $html . sprintf(
		'<div class="bw-tablescroll"><table class="bw-table" data-testid="bw-psi-history"><thead><tr><th>%1$s</th><th>%2$s</th><th>%3$s</th><th class="bw-table__num">%4$s</th></tr></thead><tbody>%5$s</tbody></table></div>',
		esc_html__( 'Date', 'blueworx-labs-wordpress' ),
		esc_html__( 'Home, phone', 'blueworx-labs-wordpress' ),
		esc_html__( 'Home, desktop', 'blueworx-labs-wordpress' ),
		esc_html__( 'Flagged', 'blueworx-labs-wordpress' ),
		$past
	);
}

/**
 * The panel under the Google speed checks switch.
 *
 * @return string HTML.
 */
function blueworx_psi_detail_html() {
	$flash  = isset( $_GET['blueworx_speed'] ) ? sanitize_key( wp_unslash( $_GET['blueworx_speed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which notice to show.
	$status = blueworx_psi_flash_html( $flash );

	if ( blueworx_psi_running() ) {
		$status .= blueworx_ds_notice(
			array(
				'tone' => 'info',
				'text' => __( 'A speed check is running now. Reload this page in a few minutes.', 'blueworx-labs-wordpress' ),
			)
		);
	}

	if ( ! blueworx_psi_site_is_public() ) {
		$status .= blueworx_ds_notice(
			array(
				'tone' => 'info',
				'text' => __( 'This site is not on a public address, so Google cannot check it. Nothing runs here.', 'blueworx-labs-wordpress' ),
			)
		);
	}

	$secret = static function ( $name, $saved ) {
		return blueworx_ds_input(
			array(
				'type'  => 'password',
				'name'  => $name,
				'id'    => $name,
				'value' => '',
				'attrs' => array(
					'autocomplete' => 'off',
					'placeholder'  => $saved ? __( 'A key is saved', 'blueworx-labs-wordpress' ) : '',
				),
			)
		);
	};

	return blueworx_detail_stack(
		$status . blueworx_ds_field(
			array(
				'label'   => __( 'Flag a page that scores below', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_threshold',
				'control' => blueworx_ds_input(
					array(
						'type'  => 'number',
						'name'  => 'blueworx_psi_threshold',
						'id'    => 'blueworx_psi_threshold',
						'value' => (string) blueworx_psi_threshold(),
						'small' => true,
						'attrs' => array(
							'min'  => '1',
							'max'  => '100',
							'step' => '1',
						),
					)
				),
				'help'    => __( 'Google scores a page out of 100 (90 and over is good). A page is also flagged when it falls ten points or more since the last check.', 'blueworx-labs-wordpress' ),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Other pages to check', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_pages',
				'control' => blueworx_ds_textarea(
					array(
						'name'  => 'blueworx_psi_pages',
						'id'    => 'blueworx_psi_pages',
						'value' => blueworx_psi_pages_for_box(),
						'rows'  => 4,
						'mono'  => true,
					)
				),
				'help'    => __( 'One address per line, such as /contact, as it shows in your browser. The home page is always checked, on a phone and on a desktop. Leave this empty to check the first three links of the main menu. Up to four.', 'blueworx-labs-wordpress' ),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Google API key', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_api_key',
				'control' => $secret( 'blueworx_psi_api_key', '' !== blueworx_psi_api_key() ),
				'help'    => __( 'Free, from Google Cloud with the PageSpeed Insights API switched on. Without one Google soon refuses. It is never shown again; leave this empty to keep the saved key. A BLUEWORX_PSI_API_KEY line in wp-config.php is used instead of this.', 'blueworx-labs-wordpress' ),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Send results to', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_hub_url',
				'control' => blueworx_ds_input(
					array(
						'type'  => 'url',
						'name'  => 'blueworx_psi_hub_url',
						'id'    => 'blueworx_psi_hub_url',
						'value' => blueworx_psi_hub_url(),
					)
				),
				'help'    => __( 'The address of the site that gathers every site\'s results into one weekly email (https only). With none set, this site only emails when a page is flagged.', 'blueworx-labs-wordpress' ),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Collector key', 'blueworx-labs-wordpress' ),
				'for'     => 'blueworx_psi_hub_site_key',
				'control' => $secret( 'blueworx_psi_hub_site_key', '' !== blueworx_psi_hub_site_key() ),
				'help'    => __( 'The shared key set on the collecting site. Leave empty to keep the saved one.', 'blueworx-labs-wordpress' ),
			)
		) . blueworx_ds_field(
			array(
				'label'   => __( 'Latest results', 'blueworx-labs-wordpress' ),
				'control' => blueworx_psi_results_html( blueworx_psi_history() ),
			)
		) . '<input type="hidden" name="blueworx_psi_nonce" value="' . esc_attr( wp_create_nonce( 'blueworx_psi_now' ) ) . '" />' . blueworx_ds_button(
			array(
				'label'   => __( 'Check speed now', 'blueworx-labs-wordpress' ),
				'icon'    => 'refresh-cw',
				'variant' => 'ghost',
				'size'    => 'sm',
				'type'    => 'submit',
				// Posts straight to its own handler, past the settings form around
				// it, like the weekly report's button.
				'attrs'   => array(
					'name'           => 'blueworx_psi_now',
					'value'          => '1',
					'formaction'     => admin_url( 'admin.php?page=blueworx-labs-wordpress&section=performance' ),
					'formmethod'     => 'post',
					'formnovalidate' => true,
					'data-testid'    => 'bw-psi-now',
				),
			)
		)
	);
}
