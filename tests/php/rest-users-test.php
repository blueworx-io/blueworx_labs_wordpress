<?php
/**
 * Who may read the user routes over REST.
 *
 * The rule is pure — a route, and whether the caller may list users — so it is
 * checked here rather than by driving a browser. The one case a browser would
 * add is covered by tests/rest-users.spec.js, which proves an anonymous fetch of
 * /wp/v2/users is actually refused on a running site.
 *
 * Run with: php tests/php/rest-users-test.php
 *
 * @package BlueWorxLabs
 */

// The shared WordPress stand-ins.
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

function blueworx_feature_enabled( $feature ) {
	return ! empty( $GLOBALS['features'][ $feature ] );
}

// phpcs:enable Squiz.Commenting.FunctionComment.Missing

$GLOBALS['features']['rest_users'] = true;

require __DIR__ . '/../../includes/security-hardening.php';

echo "Which routes the rule covers\n";

check(
	'the user collection is covered',
	blueworx_rest_users_route_is_restricted( '/wp/v2/users' ),
	true
);

check(
	'so is a single user by ID',
	blueworx_rest_users_route_is_restricted( '/wp/v2/users/1' ),
	true
);

check(
	'and so is anything else hanging off the collection',
	blueworx_rest_users_route_is_restricted( '/wp/v2/users/1/application-passwords' ),
	true
);

check(
	'the caller asking about itself is not covered',
	blueworx_rest_users_route_is_restricted( '/wp/v2/users/me' ),
	false
);

check(
	'nor is an unrelated route that merely starts the same way',
	blueworx_rest_users_route_is_restricted( '/wp/v2/posts' ),
	false
);

check(
	'a route named users under another namespace is left alone',
	blueworx_rest_users_route_is_restricted( '/surecart/v1/users' ),
	false
);

check(
	'a different letter case does not slip past, because core matches routes without regard to case',
	blueworx_rest_users_route_is_restricted( '/WP/v2/Users' ),
	true
);

check(
	'and the caller asking about itself stays exempt in any case',
	blueworx_rest_users_route_is_restricted( '/wp/v2/users/ME' ),
	false
);

echo "\nWho is refused\n";

check(
	'an anonymous caller is refused the collection',
	blueworx_rest_users_request_denied( '/wp/v2/users', false ),
	true
);

check(
	'a signed-in caller is allowed through, and core decides what they see',
	blueworx_rest_users_request_denied( '/wp/v2/users', true ),
	false
);

check(
	'an anonymous caller is refused a single user too',
	blueworx_rest_users_request_denied( '/wp/v2/users/1', false ),
	true
);

check(
	'but never its own record, which wp-admin fetches on every page load',
	blueworx_rest_users_request_denied( '/wp/v2/users/me', false ),
	false
);

check(
	'and no other route is touched, whoever is asking',
	blueworx_rest_users_request_denied( '/wp/v2/posts', false ),
	false
);

echo "\nThe hook is registered when the feature is on\n";

check(
	'on rest_pre_dispatch, whatever the setting was when the file loaded',
	isset( $GLOBALS['hooks']['rest_pre_dispatch']['callback'] ) ? $GLOBALS['hooks']['rest_pre_dispatch']['callback'] : null,
	'blueworx_restrict_rest_users'
);

check(
	'taking all three arguments, or the route would be invisible',
	$GLOBALS['hooks']['rest_pre_dispatch']['args'],
	3
);

check(
	'ahead of support access, which answers for its own account first',
	$GLOBALS['hooks']['rest_pre_dispatch']['priority'] < 10,
	true
);

echo "\nThe route list can be widened\n";

$GLOBALS['filters']['blueworx_rest_user_routes'] = function ( $routes ) {
	$routes[] = '/wp/v2/authors';
	return $routes;
};

check(
	'a site can name another route that exposes the same data',
	blueworx_rest_users_route_is_restricted( '/wp/v2/authors' ),
	true
);

unset( $GLOBALS['filters']['blueworx_rest_user_routes'] );

echo "\nExisting sites are not changed underneath their owners\n";

// The real migration file. It only defines functions and registers one hook at
// include time, so it loads cleanly against the stubs.
require __DIR__ . '/../../includes/upgrade.php';

check(
	'a site that has run this plugin before is opted out',
	blueworx_should_opt_out_of_new_default( true ),
	true
);

check(
	'a fresh install is left to inherit the safer default',
	blueworx_should_opt_out_of_new_default( false ),
	false
);

$GLOBALS['options'] = array( 'blueworx_labs_db_version' => 9 );
blueworx_migrate_rest_users_default();

check(
	'upgrading from 1.56.0 writes the feature off explicitly',
	isset( $GLOBALS['options']['blueworx_feature_rest_users'] ) ? $GLOBALS['options']['blueworx_feature_rest_users'] : null,
	'0'
);

$GLOBALS['options'] = array();
blueworx_migrate_rest_users_default();

check(
	'a fresh install has nothing written, so the default stands',
	isset( $GLOBALS['options']['blueworx_feature_rest_users'] ),
	false
);

$GLOBALS['options'] = array(
	'blueworx_labs_db_version'    => 9,
	'blueworx_feature_rest_users' => '1',
);
blueworx_migrate_rest_users_default();

check(
	'a choice already made is never overwritten',
	$GLOBALS['options']['blueworx_feature_rest_users'],
	'1'
);

echo "\nSites the old upgrade switched off are protected again\n";

// 1.57.0 wrote this option to '0' on every site that already ran the plugin,
// so on live sites the public user list stayed open even though the feature is
// meant to be on.
$GLOBALS['options'] = array(
	'blueworx_labs_db_version'    => 14,
	'blueworx_feature_rest_users' => '0',
);
blueworx_migrate_rest_users_back_on();

check(
	'a site the old upgrade wrote off is switched on',
	$GLOBALS['options']['blueworx_feature_rest_users'],
	'1'
);

$GLOBALS['options'] = array( 'blueworx_labs_db_version' => 14 );
blueworx_migrate_rest_users_back_on();

check(
	'a site with nothing stored is left to the default (on)',
	isset( $GLOBALS['options']['blueworx_feature_rest_users'] ),
	false
);

$GLOBALS['options'] = array(
	'blueworx_labs_db_version'    => 14,
	'blueworx_feature_rest_users' => '1',
);
blueworx_migrate_rest_users_back_on();

check(
	'a site already on stays on',
	$GLOBALS['options']['blueworx_feature_rest_users'],
	'1'
);

check(
	'the upgrade version moved on so the step runs once',
	blueworx_get_labs_db_version() >= 15,
	true
);

finish();
