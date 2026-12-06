<?php
/**
 * The Google speed checks and the collector that gathers them.
 *
 * Run with: php tests/php/pagespeed-test.php
 *
 * @package BlueWorxLabs
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.ClassComment, Squiz.Commenting.VariableComment -- Test stubs mirror core signatures.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter
// phpcs:disable Generic.Files.OneObjectStructurePerFile
// phpcs:disable WordPress.Security.NonceVerification -- The test sets the request by hand.

require __DIR__ . '/stubs.php';

define( 'PHP_QUERY_RFC3986_TEST', 1 );

$GLOBALS['switches']       = array();
$GLOBALS['menu_locations'] = array();
$GLOBALS['menus']          = array();
function blueworx_feature_enabled( $key ) {
	return isset( $GLOBALS['switches'][ $key ] ) ? $GLOBALS['switches'][ $key ] : ( 'pagespeed_hub' !== $key );
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_email( $email ) {
	return is_email( $email ) ? $email : '';
}
function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function wp_unslash( $value ) {
	return $value;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function esc_url_raw( $url, $protocols = null ) {
	$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );

	return ( null === $protocols || in_array( $scheme, $protocols, true ) ) && filter_var( $url, FILTER_VALIDATE_URL ) ? $url : '';
}
function home_url( $path = '' ) {
	return 'https://www.example-site.com' . ( isset( $GLOBALS['home_base'] ) ? $GLOBALS['home_base'] : '' ) . $path;
}
function get_bloginfo( $what ) {
	return 'Example &amp; Co';
}
function wp_specialchars_decode( $text, $quotes = 0 ) {
	return htmlspecialchars_decode( $text );
}
function blueworx_speed_report_recipient() {
	return 'info@blueworx.com';
}
function blueworx_local_date( $timestamp, $format = '' ) {
	return gmdate( 'j M Y', $timestamp );
}

$GLOBALS['scheduled']    = array();
$GLOBALS['scheduled_at'] = array();
function wp_schedule_single_event( $time, $hook ) {
	$GLOBALS['scheduled'][]           = $hook;
	$GLOBALS['scheduled_at'][ $hook ] = $time;
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['scheduled_at'][ $hook ] );
}
function wp_next_scheduled( $hook ) {
	return isset( $GLOBALS['scheduled_at'][ $hook ] ) ? $GLOBALS['scheduled_at'][ $hook ] : false;
}
function wp_schedule_event( $time, $recurrence, $hook ) {
	$GLOBALS['scheduled_at'][ $hook ] = $time;
}
function maybe_unserialize( $value ) {
	return $value;
}
/**
 * The database, as far as the collector uses it: its reports are options named from a fixed start.
 */
class Fake_Wpdb {
	public $options = 'wp_options';
	public function esc_like( $text ) {
		return $text;
	}
	public function prepare( $query, ...$args ) {
		return $args[0];
	}
	public function get_results( $prefix, $output = null ) {
		$rows = array();
		foreach ( $GLOBALS['options'] as $name => $value ) {
			if ( 0 === strpos( $name, rtrim( $prefix, '%' ) ) ) {
				$rows[] = array(
					'option_name'  => $name,
					'option_value' => $value,
				);
			}
		}
		return $rows;
	}
}
$GLOBALS['wpdb'] = new Fake_Wpdb();
define( 'ARRAY_A', 'ARRAY_A' );
function delete_option( $key ) {
	unset( $GLOBALS['options'][ $key ] );
	return true;
}

$GLOBALS['mail'] = array();
function wp_mail( $to, $subject, $message ) {
	$GLOBALS['mail'][] = array( $to, $subject, $message );
	return true;
}

$GLOBALS['posts'] = array();
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['posts'][] = array( $url, $args );

	if ( isset( $GLOBALS['post_results'][ $url ] ) ) {
		return $GLOBALS['post_results'][ $url ];
	}

	return isset( $GLOBALS['post_result'] ) ? $GLOBALS['post_result'] : array(
		'code' => 200,
		'body' => '{"stored":true}',
	);
}

class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
}
class WP_REST_Request {
	public $headers = array();
	public $body    = '';
	public function get_header( $name ) {
		return isset( $this->headers[ strtolower( $name ) ] ) ? $this->headers[ strtolower( $name ) ] : null;
	}
	public function get_body() {
		return $this->body;
	}
	public function get_json_params() {
		return json_decode( $this->body, true );
	}
}
function register_rest_route() {}

require __DIR__ . '/../../includes/pagespeed.php';
require __DIR__ . '/../../includes/pagespeed-hub.php';

/**
 * The address a check is asked at, as the code builds it.
 */
function psi_url( $page, $strategy, $key = '' ) {
	return BLUEWORX_PSI_API . '?' . http_build_query(
		array_filter(
			array(
				'url'      => $page,
				'strategy' => $strategy,
				'key'      => $key,
			)
		),
		'',
		'&',
		PHP_QUERY_RFC3986
	) . '&category=performance&category=accessibility&category=best-practices&category=seo';
}

/**
 * A Google answer with the performance score and a few audits.
 */
function psi_answer( $score, $extra = array() ) {
	return array_merge(
		array(
			'lighthouseResult' => array(
				'categories' => array(
					'performance'    => array(
						'score'     => $score / 100,
						'auditRefs' => array(
							array(
								'id'    => 'unused-javascript',
								'group' => 'load-opportunities',
							),
							array(
								'id'    => 'render-blocking-resources',
								'group' => 'load-opportunities',
							),
							array(
								'id'    => 'uses-long-cache-ttl',
								'group' => 'diagnostics',
							),
							array(
								'id'    => 'first-contentful-paint',
								'group' => 'metrics',
							),
						),
					),
					'accessibility'  => array( 'score' => 0.91 ),
					'best-practices' => array( 'score' => 1 ),
					'seo'            => array( 'score' => 0.8 ),
				),
				'audits'     => array(
					'first-contentful-paint'    => array(
						'numericValue' => 1234.4,
						'score'        => 0.5,
					),
					'largest-contentful-paint'  => array( 'numericValue' => 3456.7 ),
					'total-blocking-time'       => array( 'numericValue' => 210 ),
					'speed-index'               => array( 'numericValue' => 2900 ),
					'cumulative-layout-shift'   => array( 'numericValue' => 0.12345 ),
					'unused-javascript'         => array(
						'title'        => 'Reduce unused JavaScript [Learn more](https://web.dev/x).',
						'score'        => 0.2,
						'displayValue' => 'Potential savings of 120 KiB',
						'details'      => array( 'overallSavingsMs' => 300 ),
					),
					'render-blocking-resources' => array(
						'title'   => 'Eliminate render-blocking resources',
						'score'   => 0.1,
						'details' => array( 'overallSavingsMs' => 900 ),
					),
					'uses-long-cache-ttl'       => array(
						'title' => 'Serve static assets with an efficient cache policy',
						'score' => 1,
					),
				),
			),
		),
		$extra
	);
}

// --- Reading Google's answer -------------------------------------------------

$parsed = blueworx_psi_parse( psi_answer( 85 ) );
check( 'the performance score is out of 100', $parsed['score'], 85 );
check( 'the other scores are kept', array( $parsed['access'], $parsed['practice'], $parsed['seo'] ), array( 91, 100, 80 ) );
check( 'timings are whole milliseconds', array( $parsed['fcp'], $parsed['lcp'], $parsed['tbt'], $parsed['si'] ), array( 1234, 3457, 210, 2900 ) );
check( 'layout shift is rounded', $parsed['cls'], 0.123 );
check( 'only failing checks are listed to fix, biggest saving first', array_column( $parsed['fix'], 'id' ), array( 'render-blocking-resources', 'unused-javascript' ) );
check( 'a link in a title keeps its words only', $parsed['fix'][1]['title'], 'Reduce unused JavaScript Learn more.' );
check( 'a page Google could not score is an error', isset( blueworx_psi_parse( array( 'lighthouseResult' => array( 'categories' => array( 'performance' => array( 'score' => null ) ) ) ) )['error'] ), true );
check( 'a run that failed is an error', blueworx_psi_parse( array( 'lighthouseResult' => array( 'runtimeError' => array( 'message' => 'The page timed out' ) ) ) )['error'], 'The page timed out' );
check( 'an empty answer is an error', isset( blueworx_psi_parse( null )['error'] ), true );

// --- Which site, which pages -------------------------------------------------

check( 'a public address can be checked', blueworx_psi_site_is_public(), true );
$GLOBALS['filters']['blueworx_psi_site_is_public'] = function ( $ok ) {
	return $ok;
};
check( 'an address without a dot cannot', blueworx_psi_site_is_public(), true );
unset( $GLOBALS['filters']['blueworx_psi_site_is_public'] );

check( 'a path is kept', blueworx_psi_clean_path( '/contact' ), '/contact' );
check( 'a path gains its slash', blueworx_psi_clean_path( 'contact/' ), '/contact/' );
check( 'an address on this site becomes its path, with its query and without its fragment', blueworx_psi_clean_path( 'https://www.example-site.com/shop/?a=1#x' ), '/shop/?a=1' );
check( 'an address on another site is refused', blueworx_psi_clean_path( 'https://evil.example/shop' ), '' );
check( 'odd characters are refused', blueworx_psi_clean_path( '/a b<script>' ), '' );
check( 'going up a folder is refused', blueworx_psi_clean_path( '/a/../b' ), '' );

check( 'with nothing chosen the home page is checked', blueworx_psi_paths(), array( '/' ) );
update_option( 'blueworx_psi_pages', "/contact\n/about\nhttps://other.example/x\n/contact\n" );
check( 'chosen pages follow the home page, once each, and only this site\'s', blueworx_psi_paths(), array( '/', '/contact', '/about' ) );
$GLOBALS['filters']['blueworx_psi_max_pages'] = function () {
	return 2;
};
check( 'the number of pages can be capped', blueworx_psi_paths(), array( '/', '/contact' ) );
unset( $GLOBALS['filters']['blueworx_psi_max_pages'] );

update_option( 'blueworx_psi_pages', "/contact\n/about" );
$jobs = blueworx_psi_jobs();
check( 'every page is checked on a phone and a desktop', count( $jobs ), 6 );
check( 'a job names its address and device', array( $jobs[2]['url'], $jobs[2]['strategy'] ), array( 'https://www.example-site.com/contact', 'mobile' ) );
check( 'the home page address keeps its slash', $jobs[0]['url'], 'https://www.example-site.com/' );

// --- Flags -------------------------------------------------------------------

$now   = array(
	array(
		'path'     => '/',
		'strategy' => 'mobile',
		'score'    => 65,
	),
	array(
		'path'     => '/',
		'strategy' => 'desktop',
		'score'    => 95,
	),
	array(
		'path'     => '/a',
		'strategy' => 'mobile',
		'score'    => 78,
	),
	array(
		'path'     => '/b',
		'strategy' => 'mobile',
		'score'    => 90,
	),
	array(
		'path'     => '/c',
		'strategy' => 'mobile',
		'error'    => 'Google could not be reached.',
	),
);
$then  = array(
	array(
		'path'     => '/',
		'strategy' => 'mobile',
		'score'    => 70,
	),
	array(
		'path'     => '/a',
		'strategy' => 'mobile',
		'score'    => 90,
	),
	array(
		'path'     => '/b',
		'strategy' => 'mobile',
		'score'    => 95,
	),
);
$flags = blueworx_psi_flags( $now, $then, 70 );
check(
	'below the level is flagged, a big fall is flagged, a small one is not, an error is skipped',
	array_map(
		function ( $f ) {
			return $f['path'] . ':' . $f['reason'];
		},
		$flags
	),
	array( '/:below', '/a:drop' )
);
check( 'a fall says what it was before', $flags[1]['previous'], 90 );
check( 'the first round flags only what is below the level', count( blueworx_psi_flags( $now, array(), 70 ) ), 1 );
$GLOBALS['filters']['blueworx_psi_drop_points'] = function () {
	return 3;
};
check( 'the size of a fall that counts can change', count( blueworx_psi_flags( $now, $then, 70 ) ), 3 );
unset( $GLOBALS['filters']['blueworx_psi_drop_points'] );
check( 'the agreed level is 70 until set', blueworx_psi_threshold(), 70 );
update_option( 'blueworx_psi_threshold', 500 );
check( 'and never above 100', blueworx_psi_threshold(), 100 );
update_option( 'blueworx_psi_threshold', 70 );

// --- A round -----------------------------------------------------------------

$GLOBALS['switches']['pagespeed'] = false;
check( 'with the switch off nothing starts', blueworx_psi_start(), 'off' );
$GLOBALS['switches']['pagespeed']                  = true;
$GLOBALS['filters']['blueworx_psi_site_is_public'] = function () {
	return false;
};
check( 'a site Google cannot reach is not checked', blueworx_psi_start(), 'private' );
unset( $GLOBALS['filters']['blueworx_psi_site_is_public'] );

check( 'a round starts', blueworx_psi_start( true ), 'started' );
check( 'it asks for the first check at once', end( $GLOBALS['scheduled'] ), BLUEWORX_PSI_STEP_HOOK );
check( 'it has every check queued', count( blueworx_psi_run()['queue'] ), 6 );
check( 'a second cannot start over it', blueworx_psi_start(), 'running' );

$home = 'https://www.example-site.com';
$GLOBALS['http'][ psi_url( $home . '/', 'mobile' ) ]            = psi_answer( 60 );
$GLOBALS['http'][ psi_url( $home . '/', 'desktop' ) ]           = psi_answer( 92 );
$GLOBALS['http'][ psi_url( $home . '/contact', 'mobile' ) ]     = psi_answer( 88 );
$GLOBALS['http'][ psi_url( $home . '/contact', 'desktop' ) ]    = psi_answer( 99 );
$GLOBALS['http'][ psi_url( $home . '/about', 'mobile' ) ]       = array( 'error' => array( 'message' => 'Quota exceeded for [x](http://y)' ) );
$GLOBALS['http_codes'][ psi_url( $home . '/about', 'mobile' ) ] = 429;
$GLOBALS['http'][ psi_url( $home . '/about', 'desktop' ) ]      = psi_answer( 80 );

$steps = 0;
while ( null !== blueworx_psi_run() && $steps < 20 ) {
	blueworx_psi_step();
	++$steps;
}

$history = blueworx_psi_history();
check( 'the finished round is kept', count( $history ), 1 );
check( 'one transient failure is tried once more, so 7 calls were made', $steps, 7 );
check( 'every check has a result', count( $history[0]['results'] ), 6 );
check( 'a check Google refused is an error, not a score', isset( blueworx_psi_find( $history[0]['results'], '/about', 'mobile' )['error'] ), true );
check( 'and says why without a link', blueworx_psi_find( $history[0]['results'], '/about', 'mobile' )['error'], 'Google answered 429: Too many checks were asked for. Add a Google API key to lift the limit.' );
check( 'the home page phone score is below the level, so flagged', array_column( $history[0]['flags'], 'path' ), array( '/' ) );
check( 'no hub, so a flagged page is emailed', count( $GLOBALS['mail'] ), 1 );
check( 'the alert names the page and the level', false !== strpos( $GLOBALS['mail'][0][2], '/ on mobile: 60, below 70' ), true );
check( 'the alert names the site, decoded', $GLOBALS['mail'][0][1], 'Speed alert: Example & Co' );
check( 'the round is cleared', get_option( 'blueworx_psi_run', null ), null );

// A round with nothing flagged is silent when there is no hub.
$GLOBALS['mail'] = array();
update_option( 'blueworx_psi_pages', '' );
blueworx_psi_start();
$GLOBALS['http'][ psi_url( $home . '/', 'mobile' ) ] = psi_answer( 75 );
while ( null !== blueworx_psi_run() ) {
	blueworx_psi_step();
}
check( 'two rounds are kept', count( blueworx_psi_history() ), 2 );
check( 'a healthy site with no hub sends nothing', $GLOBALS['mail'], array() );

// A fall since the last round is flagged.
$GLOBALS['http'][ psi_url( $home . '/', 'mobile' ) ]  = psi_answer( 75 );
$GLOBALS['http'][ psi_url( $home . '/', 'desktop' ) ] = psi_answer( 78 );
blueworx_psi_start();
while ( null !== blueworx_psi_run() ) {
	blueworx_psi_step();
}
$last = blueworx_psi_history();
$last = $last[ count( $last ) - 1 ];
check( 'a desktop fall of 14 points is flagged though still above the level', array( $last['flags'][0]['strategy'], $last['flags'][0]['reason'], $last['flags'][0]['previous'] ), array( 'desktop', 'drop', 92 ) );

// The history is capped.
update_option( 'blueworx_psi_history', array_fill( 0, 40, $last ) );
blueworx_psi_start();
while ( null !== blueworx_psi_run() ) {
	blueworx_psi_step();
}
check( 'the history keeps 26 rounds', count( blueworx_psi_history() ), 26 );

// A round left half-done for hours does not block the next.
update_option(
	'blueworx_psi_run',
	array(
		'started' => time() - 3 * DAY_IN_SECONDS,
		'updated' => time() - 3 * DAY_IN_SECONDS,
		'queue'   => array( array() ),
		'results' => array(),
	)
);
check( 'a round given up on after two days does not block a new one', blueworx_psi_start(), 'started' );

// Switching off in the middle of a round stops it.
$GLOBALS['switches']['pagespeed'] = false;
blueworx_psi_step();
check( 'switching off ends the round', blueworx_psi_run(), null );
$GLOBALS['switches']['pagespeed'] = true;

// --- Sending to the collector ------------------------------------------------

check( 'an http collector address is refused', blueworx_psi_clean_hub_url( 'http://hub.example.com' ), '' );
check( 'an https one is kept without its slash', blueworx_psi_clean_hub_url( ' https://hub.example.com/ ' ), 'https://hub.example.com' );
check( 'nothing is sent without both address and key', blueworx_psi_hub_configured(), false );
update_option( 'blueworx_psi_hub_url', 'https://hub.example.com' );
update_option( 'blueworx_psi_hub_site_key', 'abcdefghijklmnopqrstuvwxyz012345' );
check( 'with both it is configured', blueworx_psi_hub_configured(), true );

$GLOBALS['mail'] = array();
update_option( 'blueworx_psi_history', array() );
$GLOBALS['http'][ psi_url( $home . '/', 'mobile' ) ] = psi_answer( 50 );
blueworx_psi_start();
while ( null !== blueworx_psi_run() ) {
	blueworx_psi_step();
}
check( 'the round is sent to the collector', $GLOBALS['posts'][0][0], 'https://hub.example.com/wp-json/blueworx/v1/speed-check' );
check( 'with the shared key', $GLOBALS['posts'][0][1]['headers']['Authorization'], 'Bearer abcdefghijklmnopqrstuvwxyz012345' );
check( 'and not followed anywhere else', $GLOBALS['posts'][0][1]['redirection'], 0 );
$sent = json_decode( $GLOBALS['posts'][0][1]['body'], true );
check( 'it says which site and how it did', array( $sent['site'], $sent['name'], count( $sent['flags'] ) ), array( 'https://www.example-site.com/', 'Example & Co', 1 ) );
check( 'once accepted, no email goes out', $GLOBALS['mail'], array() );
check( 'it is remembered as sent', get_option( 'blueworx_psi_sent' )['ok'], true );

$GLOBALS['post_result'] = array( 'code' => 403 );
update_option( 'blueworx_psi_history', array() );
blueworx_psi_start();
while ( null !== blueworx_psi_run() ) {
	blueworx_psi_step();
}
check( 'a collector that refuses it leaves a flagged page emailed', count( $GLOBALS['mail'] ), 1 );
check( 'and is remembered as not sent', get_option( 'blueworx_psi_sent' )['ok'], false );
unset( $GLOBALS['post_result'] );

function clear_sites() {
	foreach ( array_keys( $GLOBALS['options'] ) as $name ) {
		if ( 0 === strpos( $name, BLUEWORX_PSI_SITE_PREFIX ) ) {
			unset( $GLOBALS['options'][ $name ] );
		}
	}
}

// --- The collector -----------------------------------------------------------

function request_with( $key, $body = '' ) {
	$request = new WP_REST_Request();

	if ( null !== $key ) {
		$request->headers['authorization'] = $key;
	}

	$request->body = $body;

	return $request;
}

$GLOBALS['switches']['pagespeed_hub'] = false;
$denied                               = blueworx_psi_hub_permission( request_with( 'Bearer anything' ) );
check( 'a site that is not the collector refuses', array( is_wp_error( $denied ), $denied->get_error_code() ), array( true, 'blueworx_psi_off' ) );

$GLOBALS['switches']['pagespeed_hub'] = true;
check( 'with no key set nothing is let in', is_wp_error( blueworx_psi_hub_permission( request_with( 'Bearer ' ) ) ), true );
check( 'not even an empty key', is_wp_error( blueworx_psi_hub_permission( request_with( null ) ) ), true );
update_option( 'blueworx_psi_hub_key_hash', hash( 'sha256', 'a-collector-key-0123456789abcdef' ) );
check( 'the wrong key is refused', is_wp_error( blueworx_psi_hub_permission( request_with( 'Bearer nope' ) ) ), true );
check( 'a key without the word Bearer is refused', is_wp_error( blueworx_psi_hub_permission( request_with( 'a-collector-key-0123456789abcdef' ) ) ), true );
check( 'the right key is let in', blueworx_psi_hub_permission( request_with( 'Bearer a-collector-key-0123456789abcdef' ) ), true );

$good  = array(
	'site'    => 'https://client-one.example.com/',
	'name'    => '<b>Client One</b>',
	'plugin'  => '1.107.0',
	'level'   => 70,
	'results' => array(
		array(
			'path'     => '/',
			'strategy' => 'mobile',
			'score'    => 55,
			'lcp'      => 4100,
			'fix'      => array( 'big' => 'data' ),
		),
		array(
			'path'     => '/',
			'strategy' => 'desktop',
			'score'    => 120,
		),
		array(
			'path'     => '/x y',
			'strategy' => 'tablet',
			'score'    => 80,
		),
		array(
			'path'     => '/c',
			'strategy' => 'mobile',
			'error'    => 'Google could not be reached.',
		),
		'junk',
	),
	'flags'   => array(
		array(
			'path'     => '/',
			'strategy' => 'mobile',
			'score'    => 55,
			'reason'   => 'below',
		),
		'junk',
	),
);
$reply = blueworx_psi_hub_receive( request_with( 'Bearer x', wp_json_encode( $good ) ) );
check( 'a report is taken', $reply instanceof WP_REST_Response, true );
$all = blueworx_psi_hub_sites();
check( 'it is kept as one report for the site', array( count( $all ), $all[0]['site'] ), array( 1, 'https://client-one.example.com/' ) );
$stored = array( 'client-one.example.com/' => $all[0] );
check( 'markup in the name is removed', $stored['client-one.example.com/']['name'], 'Client One' );
check( 'a score is held to 0-100', $stored['client-one.example.com/']['results'][1]['score'], 100 );
check( 'an odd device becomes mobile, an odd path is stripped', array( $stored['client-one.example.com/']['results'][2]['strategy'], $stored['client-one.example.com/']['results'][2]['path'] ), array( 'mobile', '/xy' ) );
check( 'extra fields are dropped', isset( $stored['client-one.example.com/']['results'][0]['fix'] ), false );
check( 'rubbish rows are dropped', count( $stored['client-one.example.com/']['results'] ), 4 );
check( 'the home page scores are kept as a trend', $stored['client-one.example.com/']['trend'][0]['mobile'], 55 );

blueworx_psi_hub_receive( request_with( 'Bearer x', wp_json_encode( $good ) ) );
check( 'a second report from the same site replaces the first and adds to the trend', array( count( blueworx_psi_hub_sites() ), count( blueworx_psi_hub_sites()[0]['trend'] ) ), array( 1, 2 ) );
check( 'a report with no site is refused', is_wp_error( blueworx_psi_hub_receive( request_with( 'Bearer x', '{"results":[]}' ) ) ), true );
check( 'a body that is not a report is refused', is_wp_error( blueworx_psi_hub_receive( request_with( 'Bearer x', 'nope' ) ) ), true );
$big = blueworx_psi_hub_receive( request_with( 'Bearer x', str_repeat( 'a', BLUEWORX_PSI_HUB_MAX_BYTES + 1 ) ) );
check( 'an oversize body is refused', $big->get_error_code(), 'blueworx_psi_big' );

// --- The combined email ------------------------------------------------------

$sites = array(
	'a' => array(
		'site'    => 'https://a.example.com/',
		'name'    => 'Good Site',
		'time'    => 1000000,
		'level'   => 70,
		'flags'   => array(),
		'results' => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 91,
			),
			array(
				'path'     => '/',
				'strategy' => 'desktop',
				'score'    => 99,
			),
		),
	),
	'b' => array(
		'site'    => 'https://b.example.com/',
		'name'    => 'Slow Site',
		'time'    => 1000000,
		'level'   => 70,
		'flags'   => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 40,
				'reason'   => 'below',
				'previous' => null,
			),
		),
		'results' => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 40,
			),
			array(
				'path'     => '/',
				'strategy' => 'desktop',
				'score'    => 80,
			),
			array(
				'path'     => '/x',
				'strategy' => 'mobile',
				'error'    => 'Google could not be reached.',
			),
		),
	),
	'c' => array(
		'site'    => 'https://c.example.com/',
		'name'    => 'Middle Site',
		'time'    => 1000000,
		'level'   => 70,
		'flags'   => array(
			array(
				'path'     => '/p',
				'strategy' => 'desktop',
				'score'    => 72,
				'reason'   => 'drop',
				'previous' => 90,
			),
		),
		'results' => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 75,
			),
			array(
				'path'     => '/p',
				'strategy' => 'desktop',
				'score'    => 72,
			),
		),
	),
	'd' => array(
		'site'    => 'https://d.example.com/',
		'name'    => 'Gone Quiet',
		'time'    => 1000000 - 11 * DAY_IN_SECONDS,
		'level'   => 70,
		'flags'   => array(),
		'results' => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 10,
			),
		),
	),
);
$text  = blueworx_psi_digest_text( $sites, 1000000 + 100 );
$lines = explode( "\n", $text );
check( 'the title counts the sites and the ones needing attention', $lines[0], 'Weekly Google speed checks: 3 sites, 2 need attention' );
check( 'sites needing attention come first, worst first', array_search( 'Slow Site (https://b.example.com/)', $lines, true ) < array_search( 'Middle Site (https://c.example.com/)', $lines, true ), true );
check( 'a fall is worded as a fall', false !== strpos( $text, '/p on desktop: 72, down from 90' ), true );
check( 'every site is listed, slowest first', strpos( $text, 'Slow Site: 40 / 80' ) < strpos( $text, 'Middle Site: 75 / n/a' ) && strpos( $text, 'Middle Site: 75 / n/a' ) < strpos( $text, 'Good Site: 91 / 99' ), true );
check( 'a site with failed checks says so', false !== strpos( $text, 'Slow Site: 40 / 80, lowest 40 (1 checks could not be made)' ), true );
check( 'a quiet site is listed apart, not among the scores', array( false !== strpos( $text, 'NOT REPORTING FOR OVER 10 DAYS' ), false !== strpos( $text, 'Gone Quiet: ' ) ), array( true, false ) );

clear_sites();
foreach ( $sites as $key => $site ) {
	update_option( BLUEWORX_PSI_SITE_PREFIX . $key, $site );
}
$GLOBALS['mail'] = array();
check( 'the combined email is sent', blueworx_psi_digest_send(), true );
check( 'to the speed report address, as one mail', array( count( $GLOBALS['mail'] ), $GLOBALS['mail'][0][0], $GLOBALS['mail'][0][1] ), array( 1, 'info@blueworx.com', 'Weekly Google speed checks' ) );

// The collector keeps its own result without sending it anywhere.
$GLOBALS['posts'] = array();
clear_sites();
blueworx_psi_deliver(
	array(
		'time'    => 5,
		'level'   => 70,
		'results' => array(
			array(
				'path'     => '/',
				'strategy' => 'mobile',
				'score'    => 90,
			),
		),
		'flags'   => array(),
	)
);
check( 'the collector stores its own round and posts nothing', array( array_column( blueworx_psi_hub_sites(), 'site' ), $GLOBALS['posts'] ), array( array( 'https://www.example-site.com/' ), array() ) );

// --- Saving the settings -----------------------------------------------------

$_POST = array(
	'blueworx_psi_threshold'    => '250',
	'blueworx_psi_pages'        => "/contact\n/contact\nhttps://other.example/x\n/a\n/b\n/c\n/d\n/e",
	'blueworx_psi_api_key'      => ' AIza-Key_123<script> ',
	'blueworx_psi_hub_url'      => 'http://insecure.example.com',
	'blueworx_psi_hub_site_key' => '',
	'blueworx_psi_hub_key'      => 'short',
);
update_option( 'blueworx_psi_hub_key_hash', 'unchanged' );
update_option( 'blueworx_psi_hub_site_key', 'keepme' );
blueworx_save_pagespeed_settings();
check( 'the level is held to 100', get_option( 'blueworx_psi_threshold' ), 100 );
check( 'pages are cleaned, de-duplicated and cut to four', get_option( 'blueworx_psi_pages' ), "/contact\n/a\n/b\n/c" );
check( 'a key keeps only its own characters', get_option( 'blueworx_psi_api_key' ), 'AIza-Key_123' );
check( 'an insecure collector address is not saved', get_option( 'blueworx_psi_hub_url' ), '' );
check( 'an empty key box keeps the saved key', get_option( 'blueworx_psi_hub_site_key' ), 'keepme' );
check( 'a collector key that is too short is refused', get_option( 'blueworx_psi_hub_key_hash' ), 'unchanged' );
$_POST = array( 'blueworx_psi_hub_key' => 'a-collector-key-0123456789abcdef' );
blueworx_save_pagespeed_settings();
check( 'a good collector key is kept only as a hash', get_option( 'blueworx_psi_hub_key_hash' ), hash( 'sha256', 'a-collector-key-0123456789abcdef' ) );

// --- Review fixes ------------------------------------------------------------

delete_option( 'blueworx_psi_api_key' );

check( 'a plain-permalink page keeps its query', blueworx_psi_clean_path( '/?page_id=42' ), '/?page_id=42' );
check( 'and is not the home page', in_array( '/?page_id=42', array( '/' ), true ), false );
check( 'an encoded character is kept', blueworx_psi_clean_path( '/caf%C3%A9/' ), '/caf%C3%A9/' );
check( 'a query with odd characters is refused', blueworx_psi_clean_path( '/?a=<b>' ), '' );
update_option( 'blueworx_psi_pages', "/?page_id=42\n/caf%C3%A9/" );
check( 'such pages are checked after the home page', blueworx_psi_paths(), array( '/', '/?page_id=42', '/caf%C3%A9/' ) );
$_POST = array( 'blueworx_psi_pages' => "/?page_id=42\n/caf%C3%A9/\n/<b>x" );
blueworx_save_pagespeed_settings();
check( 'saving keeps both, as typed', get_option( 'blueworx_psi_pages' ), "/?page_id=42\n/caf%C3%A9/" );
$_POST = array();

$GLOBALS['home_base'] = '/news';
check( 'a site in a folder: the folder is taken off an address once', blueworx_psi_clean_path( 'https://www.example-site.com/news/news/archive/' ), '/news/archive/' );
check( 'a path already relative to the site is left alone', blueworx_psi_clean_path( '/news/archive/' ), '/news/archive/' );
check( 'the home address itself is the home page', blueworx_psi_clean_path( 'https://www.example-site.com/news/' ), '/' );
update_option( 'blueworx_psi_pages', '/news/archive/' );
check( 'the page Google is asked about is the one chosen', blueworx_psi_jobs()[2]['url'], 'https://www.example-site.com/news/news/archive/' );
unset( $GLOBALS['home_base'] );
update_option( 'blueworx_psi_pages', '' );

$GLOBALS['menus'] = array();
function get_nav_menu_locations() {
	return $GLOBALS['menu_locations'];
}
function wp_get_nav_menu_items( $id ) {
	return $GLOBALS['menus'][ $id ];
}
function menu_item( $url, $parent = 0 ) {
	return (object) array(
		'url'              => $url,
		'menu_item_parent' => $parent,
	);
}
$GLOBALS['menu_locations'] = array(
	'footer'  => 1,
	'primary' => 2,
);
$GLOBALS['menus']          = array(
	1 => array( menu_item( 'https://www.example-site.com/privacy/' ) ),
	2 => array( menu_item( 'https://www.example-site.com/' ), menu_item( 'https://www.example-site.com/shop/' ), menu_item( 'https://www.example-site.com/shop/shoes/', 5 ), menu_item( 'https://www.example-site.com/about/' ) ),
);
check( 'the main menu is used before a footer menu, top level only, without the home page', blueworx_psi_menu_paths(), array( '/shop/', '/about/' ) );
$GLOBALS['menu_locations'] = array( 'footer' => 1 );
check( 'a footer menu is the last resort', blueworx_psi_menu_paths(), array( '/privacy/' ) );

// What Lighthouse 13 calls insights.
$insight = psi_answer( 60 );
$insight['lighthouseResult']['categories']['performance']['auditRefs'] = array(
	array(
		'id'    => 'image-delivery-insight',
		'group' => 'insights',
	),
	array(
		'id'    => 'lcp-discovery-insight',
		'group' => 'insights',
	),
	array(
		'id'    => 'font-display-insight',
		'group' => 'insights',
	),
);
$insight['lighthouseResult']['audits']                                 = array(
	'image-delivery-insight' => array(
		'title'         => 'Improve image delivery',
		'score'         => 0.3,
		'metricSavings' => array(
			'LCP' => 800,
			'FCP' => 0,
		),
	),
	'lcp-discovery-insight'  => array(
		'title'         => 'LCP request discovery',
		'score'         => null,
		'metricSavings' => array( 'LCP' => 1500 ),
	),
	'font-display-insight'   => array(
		'title'         => 'Font display',
		'score'         => null,
		'metricSavings' => array( 'FCP' => 10 ),
	),
);
check( 'insights are listed to fix, by what they would save, and one that saves almost nothing is not', array_column( blueworx_psi_parse( $insight )['fix'], 'id' ), array( 'lcp-discovery-insight', 'image-delivery-insight' ) );

// A check cut short by the host.
$GLOBALS['switches']['pagespeed'] = true;
$GLOBALS['scheduled_at']          = array();
$seen                             = array();
update_option( 'blueworx_psi_pages', '' );
blueworx_psi_start();
$GLOBALS['filters']['blueworx_psi_api_key'] = function ( $key ) use ( &$seen ) {
	$run  = blueworx_psi_run();
	$seen = array(
		'current' => isset( $run['current']['tries'] ) ? $run['current']['tries'] : null,
		'booked'  => isset( $GLOBALS['scheduled_at'][ BLUEWORX_PSI_STEP_HOOK ] ) ? $GLOBALS['scheduled_at'][ BLUEWORX_PSI_STEP_HOOK ] - time() : null,
	);

	return $key;
};
blueworx_psi_step();
unset( $GLOBALS['filters']['blueworx_psi_api_key'] );
check( 'while a check runs it is written down as begun', $seen['current'], 1 );
check( 'and a job to carry on is booked for later than Google is given', $seen['booked'] >= 300 && $seen['booked'] <= 301, true );
check( 'once it ends, the next is booked soon instead', $GLOBALS['scheduled_at'][ BLUEWORX_PSI_STEP_HOOK ] - time() <= 20, true );

$run            = blueworx_psi_run();
$cut            = $run['queue'][0];
$cut['tries']   = 1;
$run['current'] = $cut;
array_shift( $run['queue'] );
$run['results'] = array();
update_option( 'blueworx_psi_run', $run );
$left = count( $run['queue'] );
blueworx_psi_step();
check( 'a check cut short is tried again', array( count( blueworx_psi_run()['results'] ), count( blueworx_psi_run()['queue'] ) ), array( 1, $left - 0 ) );

$run            = blueworx_psi_run();
$cut['tries']   = BLUEWORX_PSI_CHECK_TRIES;
$run['current'] = $cut;
$run['results'] = array();
update_option( 'blueworx_psi_run', $run );
blueworx_psi_step();
$failed = blueworx_psi_run()['results'][0];
check( 'one cut short twice is written down as not finished, so it cannot hold the round up', $failed['error'], 'The check did not finish.' );

// A site whose jobs run late still finishes its round.
update_option(
	'blueworx_psi_run',
	array(
		'started' => time() - 5 * HOUR_IN_SECONDS,
		'updated' => time() - 5 * HOUR_IN_SECONDS,
		'queue'   => blueworx_psi_jobs(),
		'results' => array(),
	)
);
check( 'a round five hours old is still running', blueworx_psi_running(), true );
blueworx_psi_step();
check( 'and its next check is made, not dropped', blueworx_psi_run() !== null && count( blueworx_psi_run()['results'] ) === 1, true );
$GLOBALS['scheduled_at'] = array();
blueworx_psi_sync_schedule();
check( 'a round that lost its next job is carried on', isset( $GLOBALS['scheduled_at'][ BLUEWORX_PSI_STEP_HOOK ] ), true );
delete_option( 'blueworx_psi_run' );

// Finding the collector.
update_option( 'blueworx_psi_hub_url', 'https://hub.example.com' );
check( 'both kinds of address are tried', blueworx_psi_hub_endpoints(), array( 'https://hub.example.com/wp-json/blueworx/v1/speed-check', 'https://hub.example.com/?rest_route=/blueworx/v1/speed-check' ) );
update_option( 'blueworx_psi_hub_url', 'https://hub.example.com/?rest_route=/blueworx/v1/speed-check' );
check( 'a full address is used as given', blueworx_psi_hub_endpoints(), array( 'https://hub.example.com/?rest_route=/blueworx/v1/speed-check' ) );
update_option( 'blueworx_psi_hub_url', 'https://hub.example.com' );
$GLOBALS['posts']        = array();
$GLOBALS['post_results'] = array(
	'https://hub.example.com/wp-json/blueworx/v1/speed-check' => array(
		'code' => 404,
		'body' => '',
	),
	'https://hub.example.com/?rest_route=/blueworx/v1/speed-check' => array(
		'code' => 200,
		'body' => '{"stored":true}',
	),
);
check( 'a plain-permalink collector is reached by the second address', blueworx_psi_push( array( 'site' => 'x' ) ), true );
check( 'having tried both', count( $GLOBALS['posts'] ), 2 );
$GLOBALS['posts']        = array();
$GLOBALS['post_results'] = array(
	'https://hub.example.com/wp-json/blueworx/v1/speed-check' => array(
		'code' => 200,
		'body' => '<html>home page</html>',
	),
);
check( 'an answer that does not say it stored the report is not a success', blueworx_psi_push( array( 'site' => 'x' ) ), false );
check( 'and the other address is not tried', count( $GLOBALS['posts'] ), 1 );
$GLOBALS['posts']        = array();
$GLOBALS['post_results'] = array(
	'https://hub.example.com/wp-json/blueworx/v1/speed-check' => array(
		'code' => 403,
		'body' => '{}',
	),
);
check( 'a refused key is not retried elsewhere', array( blueworx_psi_push( array( 'site' => 'x' ) ), count( $GLOBALS['posts'] ) ), array( false, 1 ) );
unset( $GLOBALS['post_results'] );

// Site Protection must let a report through to the key check, and nothing else.
$GLOBALS['switches']['pagespeed_hub'] = true;
$_SERVER['REQUEST_METHOD']            = 'POST';
$_SERVER['CONTENT_TYPE']              = 'application/json';
$_SERVER['SCRIPT_NAME']               = '/index.php';
$_SERVER['REQUEST_URI']               = '/wp-json/blueworx/v1/speed-check';
check( 'a report to the collector is exempt from Site Protection', blueworx_psi_hub_exempt_from_site_protection( true ), false );
$_SERVER['REQUEST_URI'] = '/?rest_route=/blueworx/v1/speed-check';
$_GET['rest_route']     = '/blueworx/v1/speed-check';
check( 'by either kind of address', blueworx_psi_hub_exempt_from_site_protection( true ), false );
$_SERVER['REQUEST_URI'] = '/index.php?rest_route=/blueworx/v1/speed-check';
check( 'or through index.php', blueworx_psi_hub_exempt_from_site_protection( true ), false );

// Nothing may steer a report's request elsewhere.
$_SERVER['REQUEST_URI'] = '/wp-json/blueworx/v1/speed-check?rest_route=/wp/v2/posts&_method=GET';
$_GET                   = array(
	'rest_route' => '/wp/v2/posts',
	'_method'    => 'GET',
);
check( 'the collector address with another route in its query is not exempt', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/wp-json/blueworx/v1/speed-check?x=1';
$_GET                   = array( 'x' => '1' );
check( 'nor with any query at all', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/?rest_route=/blueworx/v1/speed-check&add-to-cart=12';
$_GET                   = array(
	'rest_route'  => '/blueworx/v1/speed-check',
	'add-to-cart' => '12',
);
check( 'the plain address with another argument is not exempt', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_GET = array(
	'rest_route' => '/blueworx/v1/speed-check',
	'_method'    => 'GET',
);
check( 'nor with a method override in the query', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI']                 = '/?rest_route=/blueworx/v1/speed-check';
$_GET                                   = array( 'rest_route' => '/blueworx/v1/speed-check' );
$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GET';
check( 'nor with a method override header', blueworx_psi_hub_exempt_from_site_protection( true ), true );
unset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
$_SERVER['REQUEST_URI'] = '/wp-json/blueworx/v1/speed-check';
$_GET                   = array();
check( 'a clean report is still exempt', blueworx_psi_hub_exempt_from_site_protection( true ), false );

// The address is read as it came, not as a text cleaner would leave it.
$_SERVER['REQUEST_URI'] = '/wp-json/%62lueworx/v1/speed-check';
$_GET                   = array();
check( 'an encoded address is not exempt', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/wp-json/%2Fwp%2Fv2%2Ftemplates%2Fx%2Fblueworx/v1/speed-check';
check( 'nor one that only spells the route once decoded', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/wp-json/<b>/blueworx/v1/speed-check';
check( 'nor one with a tag in it that a cleaner would take out', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/?rest_route=/blueworx/v1/speed-check';
$_GET                   = array( 'rest_route' => '/x/%2Fblueworx/v1/speed-check' );
check( 'a route with encoded characters in the query is not exempt', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_GET = array( 'rest_route' => '/<i>/blueworx/v1/speed-check' );
check( 'nor one with a tag', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_GET = array( 'rest_route' => array( '/blueworx/v1/speed-check' ) );
check( 'nor one given as a list', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_GET = array( 'rest_route' => '/blueworx/v1/speed-check/' );
check( 'a trailing slash on the plain route is fine', blueworx_psi_hub_exempt_from_site_protection( true ), false );
$_SERVER['REQUEST_URI'] = '/wp-json/blueworx/v1/speed-check';
$_GET                   = array();

// The same words on another script's address are not the route.
$_SERVER['REQUEST_URI'] = '/wp-comments-post.php?rest_route=/blueworx/v1/speed-check';
$_SERVER['SCRIPT_NAME'] = '/wp-comments-post.php';
check( 'a comment form with the route in its query is not exempt', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/wp-comments-post.php/wp-json/blueworx/v1/speed-check';
check( 'nor an address that only ends with the route', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/some-page/wp-json/blueworx/v1/speed-check';
check( 'nor on a page that is not the site\'s own route', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI'] = '/shop/?rest_route=/blueworx/v1/speed-check';
check( 'nor the route named on another page', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_URI']  = '/?rest_route=/blueworx/v1/speed-check';
$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
check( 'nor a form post', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['CONTENT_TYPE'] = 'application/json';

// Nothing posted as a form field reaches another plugin from a report.
$_SERVER['REQUEST_URI'] = '/?rest_route=/blueworx/v1/speed-check';
$_GET                   = array( 'rest_route' => '/blueworx/v1/speed-check' );
$_POST                  = array(
	'register' => 'x',
	'email'    => 'a@b.c',
);
$_REQUEST               = array(
	'register'   => 'x',
	'rest_route' => '/blueworx/v1/speed-check',
);
blueworx_psi_hub_isolate_request();
check( 'a report carries no form fields to anyone else', array( $_POST, $_REQUEST ), array( array(), array( 'rest_route' => '/blueworx/v1/speed-check' ) ) );
$_POST                  = array( 'a' => 'b' );
$_SERVER['REQUEST_URI'] = '/contact/';
blueworx_psi_hub_isolate_request();
check( 'any other request keeps its fields', $_POST, array( 'a' => 'b' ) );
$_POST = array();

$_SERVER['REQUEST_URI']    = '/?rest_route=/blueworx/v1/speed-check';
$_SERVER['REQUEST_METHOD'] = 'GET';
check( 'but not a read', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET['rest_route']        = '/wp/v2/users';
$_SERVER['REQUEST_URI']    = '/?rest_route=/wp/v2/users';
check( 'nor any other address', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$_GET['rest_route']                   = '/blueworx/v1/speed-check';
$_SERVER['REQUEST_URI']               = '/?rest_route=/blueworx/v1/speed-check';
$GLOBALS['switches']['pagespeed_hub'] = false;
check( 'nor when the collector is off', blueworx_psi_hub_exempt_from_site_protection( true ), true );
$GLOBALS['switches']['pagespeed_hub'] = true;
unset( $_GET['rest_route'] );

// Reports that arrive together each keep their own place.
clear_sites();
foreach ( array( 'one', 'two', 'three' ) as $name ) {
	blueworx_psi_hub_store(
		array(
			'site'    => "https://$name.example.com/",
			'name'    => $name,
			'time'    => time(),
			'level'   => 70,
			'results' => array(),
			'flags'   => array(),
		)
	);
}
check( 'three sites are three reports', count( blueworx_psi_hub_sites() ), 3 );

// A path as the browser shows it, on a site in a folder.
$GLOBALS['home_base'] = '/news';
check( 'a path copied from the browser loses the folder once, when taken in', blueworx_psi_clean_path( '/news/contact/', true ), '/contact/' );
check( 'a path with no folder is as it was', blueworx_psi_clean_path( '/contact/', true ), '/contact/' );
check( 'the folder itself is the home page', blueworx_psi_clean_path( '/news', true ), '/' );
check( 'a path already kept is left alone', blueworx_psi_clean_path( '/news/contact/' ), '/news/contact/' );
$GLOBALS['menu_locations'] = array( 'primary' => 2 );
$GLOBALS['menus']          = array( 2 => array( menu_item( '/news/contact/' ), menu_item( 'https://www.example-site.com/news/about/' ) ) );
check( 'menu links lose the folder once, written either way', blueworx_psi_menu_paths(), array( '/contact/', '/about/' ) );
$_POST = array( 'blueworx_psi_pages' => "/news/team/\n/news/news/archive/" );
blueworx_save_pagespeed_settings();
check( 'typed paths are saved below the folder, once', get_option( 'blueworx_psi_pages' ), "/team/\n/news/archive/" );
$_POST = array();
check( 'and are asked about at the right address', array_column( array_slice( blueworx_psi_jobs(), 2, 2 ), 'url' ), array( 'https://www.example-site.com/news/team/', 'https://www.example-site.com/news/team/' ) );
unset( $GLOBALS['home_base'] );
$GLOBALS['menu_locations'] = array();
update_option( 'blueworx_psi_pages', '' );

// Saving the screen again does not take the folder off twice.
$GLOBALS['home_base'] = '/news';
update_option(
	'blueworx_psi_pages',
	'/news/archive/
/team/'
);
check(
	'the box shows the pages as a browser does',
	blueworx_psi_pages_for_box(),
	'/news/news/archive/
/news/team/'
);
$_POST = array( 'blueworx_psi_pages' => blueworx_psi_pages_for_box() );
blueworx_save_pagespeed_settings();
check(
	'and saving what it shows changes nothing',
	get_option( 'blueworx_psi_pages' ),
	'/news/archive/
/team/'
);
$_POST = array( 'blueworx_psi_pages' => blueworx_psi_pages_for_box() );
blueworx_save_pagespeed_settings();
check(
	'however many times',
	get_option( 'blueworx_psi_pages' ),
	'/news/archive/
/team/'
);
$_POST = array();
unset( $GLOBALS['home_base'] );
check(
	'on a site in no folder the box shows them as kept',
	blueworx_psi_pages_for_box(),
	'/news/archive/
/team/'
);
update_option( 'blueworx_psi_pages', '' );

// Which sites are listed, and which are forgotten.
clear_sites();
for ( $i = 1; $i <= 305; $i++ ) {
	update_option(
		BLUEWORX_PSI_SITE_PREFIX . sprintf( '%04d', $i ),
		array(
			'site'    => "https://s$i.example.com/",
			'name'    => "s$i",
			'time'    => time() - $i,
			'level'   => 70,
			'results' => array(),
			'flags'   => array(),
		)
	);
}
// The first site to have reported (the lowest row) reported most recently of all.
update_option(
	BLUEWORX_PSI_SITE_PREFIX . '0001',
	array(
		'site'    => 'https://s1.example.com/',
		'name'    => 's1',
		'time'    => time() + 5,
		'level'   => 70,
		'results' => array(),
		'flags'   => array(),
	)
);
$listed = blueworx_psi_hub_sites();
check( 'no more than 300 are listed', count( $listed ), 300 );
check( 'the newest report is first, whenever the site first reported', $listed[0]['name'], 's1' );
check( 'the ones left out are the oldest reports', in_array( 's305', array_column( $listed, 'name' ), true ), false );
update_option(
	BLUEWORX_PSI_SITE_PREFIX . '0300',
	array(
		'site'    => 'https://old.example.com/',
		'name'    => 'old',
		'time'    => time() - 200 * DAY_IN_SECONDS,
		'level'   => 70,
		'results' => array(),
		'flags'   => array(),
	)
);
update_option(
	BLUEWORX_PSI_SITE_PREFIX . '0301',
	array(
		'site'    => 'https://quiet.example.com/',
		'name'    => 'quiet',
		'time'    => time() - 60 * DAY_IN_SECONDS,
		'level'   => 70,
		'results' => array(),
		'flags'   => array(),
	)
);
check( 'a site silent for four months is forgotten, one silent for two is not', array( blueworx_psi_hub_forget_quiet(), isset( $GLOBALS['options'][ BLUEWORX_PSI_SITE_PREFIX . '0300' ] ), isset( $GLOBALS['options'][ BLUEWORX_PSI_SITE_PREFIX . '0301' ] ) ), array( 1, false, true ) );
clear_sites();

finish();
