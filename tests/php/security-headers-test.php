<?php
/**
 * Browser security headers sent on front-end pages.
 *
 * The rules are pure — which headers, and when to hold them back — so they are
 * checked here. tests/security-headers.spec.js proves a running site sends them.
 *
 * Run with: php tests/php/security-headers-test.php
 *
 * @package BlueWorxLabs
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

require __DIR__ . '/stubs.php';

$GLOBALS['hooks'] = array();

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test stubs mirror core signatures.

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $hook ] = array(
		'callback' => $callback,
		'priority' => $priority,
		'args'     => $args,
	);
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	add_filter( $hook, $callback, $priority, $args );
}

function remove_action() {}

function blueworx_feature_enabled( $feature ) {
	return ! empty( $GLOBALS['features'][ $feature ] );
}

function is_ssl() {
	return ! empty( $GLOBALS['ssl'] );
}

function current_user_can( $cap ) {
	return ! empty( $GLOBALS['can_edit'] );
}

function is_customize_preview() {
	return ! empty( $GLOBALS['customizer'] );
}

// phpcs:enable Squiz.Commenting.FunctionComment.Missing

$GLOBALS['features']['security_headers'] = true;

require __DIR__ . '/../../includes/security-hardening.php';

echo "Which headers go out\n";

$GLOBALS['ssl'] = true;
$https          = blueworx_security_headers();

check( 'X-Frame-Options allows only the same site', $https['X-Frame-Options'], 'SAMEORIGIN' );
check( 'X-Content-Type-Options is nosniff', $https['X-Content-Type-Options'], 'nosniff' );
check( 'Referrer-Policy is strict-origin-when-cross-origin', $https['Referrer-Policy'], 'strict-origin-when-cross-origin' );
check( 'Strict-Transport-Security is sent over HTTPS', isset( $https['Strict-Transport-Security'] ), true );
check(
	'and lasts at least six months',
	(bool) preg_match( '/max-age=(\d+)/', $https['Strict-Transport-Security'], $m ) && (int) $m[1] >= 15552000,
	true
);

$GLOBALS['ssl'] = false;
$http           = blueworx_security_headers();

check( 'Strict-Transport-Security is never sent over plain HTTP', isset( $http['Strict-Transport-Security'] ), false );
check( 'the other three still go out over HTTP', count( $http ), 3 );

echo "\nAdded to the page headers\n";

$out = blueworx_add_security_headers( array( 'Content-Type' => 'text/html' ) );
check( 'existing headers are kept', $out['Content-Type'], 'text/html' );
check( 'the new ones are added', $out['X-Frame-Options'], 'SAMEORIGIN' );

$out = blueworx_add_security_headers( array( 'x-frame-options' => 'DENY' ) );
check( 'a header another plugin already set wins, whatever its letter case', $out['x-frame-options'], 'DENY' );
check( 'and is not sent twice', isset( $out['X-Frame-Options'] ), false );

check( 'a non-array is passed through untouched', blueworx_add_security_headers( null ), null );

echo "\nWhen the headers are held back\n";

$GLOBALS['customizer'] = true;
check(
	'not in the customizer preview',
	blueworx_add_security_headers( array() ),
	array()
);
$GLOBALS['customizer'] = false;

$_GET['elementor-preview'] = '12';

check(
	'a stranger adding the Elementor parameter to a public page still gets the headers',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	true
);

define( 'ELEMENTOR_VERSION', '3.0.0' );

check(
	'the parameter alone is not enough while nobody who can edit is signed in',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	true
);

$GLOBALS['can_edit'] = true;
check(
	"an editor in Elementor's preview frame is left alone",
	blueworx_add_security_headers( array() ),
	array()
);
$GLOBALS['can_edit'] = false;
unset( $_GET['elementor-preview'] );

$GLOBALS['filters']['blueworx_security_headers'] = function ( $headers ) {
	unset( $headers['X-Frame-Options'] );
	return $headers;
};
check(
	'a site can drop one through the filter',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	false
);
unset( $GLOBALS['filters']['blueworx_security_headers'] );

echo "\nThe hook is registered when the feature is on\n";

check(
	'on wp_headers, which only front-end page requests use',
	isset( $GLOBALS['hooks']['wp_headers']['callback'] ) ? $GLOBALS['hooks']['wp_headers']['callback'] : null,
	'blueworx_add_security_headers'
);

check(
	'handing the filter the WP object as well, to spot embeds',
	$GLOBALS['hooks']['wp_headers']['args'],
	2
);

finish();
