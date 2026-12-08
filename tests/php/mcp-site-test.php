<?php
/**
 * Connect Claude: full access to the site's own routes (site_request).
 *
 * Drives list_site_routes and site_request against a stand-in for WordPress's
 * REST layer, and the changelog's reading of what a site_request changed. Checks
 * who may use them (administrators only), which routes are never callable, that
 * secrets stay out of the answer, and what the changelog records.
 * tests/mcp-site.spec.js drives the whole thing through a real connection.
 *
 * Run with: php tests/php/mcp-site-test.php
 *
 * @package BlueWorxLabs
 */

// The shared WordPress stand-ins.
require __DIR__ . '/stubs.php';

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test stand-ins.

function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function blueworx_mcp_is_list( $value ) {
	return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
}

function blueworx_mcp_forge_route_blocked( $path ) {
	return false;
}

$GLOBALS['hooks']   = array();
$GLOBALS['admin']   = true;
$GLOBALS['sent']    = array();
$GLOBALS['answers'] = array();

function current_user_can( $capability ) {
	return $GLOBALS['admin'] && 'manage_options' === $capability;
}

class WP_REST_Request {
	public $method;
	public $route;
	public $query      = array();
	public $headers    = array();
	public $body       = null;
	public $attributes = array();

	public function __construct( $method = 'GET', $route = '' ) {
		$this->method = $method;
		$this->route  = $route;
	}

	public function set_query_params( $params ) {
		$this->query = $params;
	}

	public function set_header( $key, $value ) {
		$this->headers[ $key ] = $value;
	}

	public function set_body( $body ) {
		$this->body = $body;
	}

	public function set_attributes( $attributes ) {
		$this->attributes = $attributes;
	}

	public function get_attributes() {
		return $this->attributes;
	}
}

class Fake_Response {
	public $data;
	public $status;
	public $headers;

	public function __construct( $data, $status = 200, $headers = array() ) {
		$this->data    = $data;
		$this->status  = $status;
		$this->headers = $headers;
	}

	public function is_error() {
		return $this->status >= 400;
	}

	public function set_data( $data ) {
		$this->data = $data;
	}

	public function get_data() {
		return $this->data;
	}

	public function get_status() {
		return $this->status;
	}

	public function get_headers() {
		return $this->headers;
	}
}

class Fake_Server {
	public function response_to_data( $response, $embed ) {
		$data = $response->get_data();

		if ( $embed ) {
			$data['_embedded'] = array( 'author' => array( 'id' => 1 ) );
		}

		if ( is_array( $data ) ) {
			$data['_links'] = array( 'self' => array( 'href' => 'x' ) );
		}

		return $data;
	}

	public function get_namespaces() {
		return array( 'wp/v2', 'surecart/v1', 'blueworx-forge/v1' );
	}

	public function get_routes( $namespace = '' ) {
		$open = function ( $methods ) {
			return array( array( 'methods' => array_fill_keys( $methods, true ) ) );
		};
		$all  = array();

		$all['/']                          = $open( array( 'GET' ) );
		$all['/wp/v2/settings']            = $open( array( 'GET', 'POST', 'PUT', 'PATCH' ) );
		$all['/wp/v2/plugins']             = $open( array( 'GET', 'POST' ) );
		$all['/wp/v2/users/(?P<id>[\d]+)'] = $open( array( 'GET', 'POST' ) );
		$all['/wp/v2/pages/(?P<id>[\d]+)'] = $open( array( 'GET', 'POST', 'DELETE' ) );
		$all['/wp/v2/media/(?P<id>[\d]+)'] = $open( array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ) );
		$all['/wp/v2/templates/(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)'] = $open( array( 'GET', 'POST' ) );
		$all['/batch/v1']                           = $open( array( 'POST' ) );
		$all['/surecart/v1/products']               = $open( array( 'GET', 'POST' ) );
		$all['/surecart/v1/products/(?P<id>[^/]+)'] = $open( array( 'GET', 'PATCH', 'DELETE' ) );
		$all['/surecart/v1/files/(?P<path>[\w-]+(?:/[\w-]+)*)/raw'] = $open( array( 'GET' ) );
		$all['/blueworx-forge/v1/people']                           = $open( array( 'GET' ) );

		if ( '' === $namespace ) {
			return $all;
		}

		return array_filter(
			$all,
			function ( $route ) use ( $namespace ) {
				return 0 === strpos( $route, '/' . $namespace . '/' );
			},
			ARRAY_FILTER_USE_KEY
		);
	}
}

function rest_ensure_response( $response ) {
	return $response;
}

function rest_parse_embed_param( $embed ) {
	return true === $embed || '1' === $embed || 'true' === $embed ? true : (array) $embed;
}

function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['hooks'][ $hook ][ $callback ] = true;
}

function remove_filter( $hook, $callback, $priority = 10 ) {
	unset( $GLOBALS['hooks'][ $hook ][ $callback ] );
}

function rest_get_server() {
	return new Fake_Server();
}

function rest_do_request( $request ) {
	$GLOBALS['sent'][] = $request;
	$key               = $request->method . ' ' . $request->route;

	// WordPress hands the matched route's own description to the request.
	if ( isset( $GLOBALS['route_args'][ $key ] ) ) {
		$request->set_attributes( array( 'args' => $GLOBALS['route_args'][ $key ] ) );
	}

	if ( isset( $GLOBALS['answers'][ $key ] ) ) {
		$answer = $GLOBALS['answers'][ $key ];

		return $answer instanceof Closure ? $answer() : $answer;
	}

	return new Fake_Response(
		array(
			'code'    => 'rest_no_route',
			'message' => 'No route was found matching the URL and request method.',
		),
		404
	);
}

function sent_writes() {
	return array_values(
		array_filter(
			$GLOBALS['sent'],
			function ( $request ) {
				return 'GET' !== $request->method;
			}
		)
	);
}

function error_of( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : 'no error';
}

require dirname( __DIR__, 2 ) . '/includes/mcp/surecart.php';
require dirname( __DIR__, 2 ) . '/includes/mcp/site.php';
require dirname( __DIR__, 2 ) . '/includes/mcp/changelog.php';

$product = array(
	'id'       => 'a1b2c3d4-e5f6-7890-abcd-ef1234567890',
	'name'     => 'Hoodie',
	'archived' => false,
	'api_key'  => 'sk-live-123',
	'nested'   => array(
		'signing_secret' => 'shh',
		'note'           => 'fine',
	),
);
$path    = '/surecart/v1/products/' . $product['id'];

// ---- Who may use it.
$GLOBALS['admin'] = false;
check(
	'an editor cannot call a route',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'GET',
				'path'   => '/wp/v2/settings',
			)
		)
	),
	'not_administrator'
);
check( 'an editor cannot list the routes', error_of( blueworx_mcp_tool_list_site_routes( array() ) ), 'not_administrator' );
check( 'and nothing reached WordPress', $GLOBALS['sent'], array() );
check( 'an editor gets no record read for the changelog either', blueworx_mcp_site_read( '/wp/v2/settings' ), null );
$GLOBALS['admin'] = true;

// ---- The tools are offered.
$names = array_column( blueworx_mcp_site_tool_definitions(), 'name' );
check( 'both tools are described', $names, array( 'list_site_routes', 'site_request' ) );
check( 'and both have a handler', array_keys( blueworx_mcp_site_tool_handlers() ), $names );

// ---- Paths.
check( 'a route is a plain path', blueworx_mcp_site_plain_path( '/surecart/v1/products/abc-123' ), true );
check( 'a query string is not', blueworx_mcp_site_plain_path( '/wp/v2/pages?x=1' ), false );
check( 'climbing is not', blueworx_mcp_site_plain_path( '/wp/v2/../v1' ), false );
check( 'a doubled slash is not', blueworx_mcp_site_plain_path( '/wp/v2//plugins' ), false );
check( 'it must start with a slash', blueworx_mcp_site_plain_path( 'wp/v2/pages' ), false );
check( 'empty is not', blueworx_mcp_site_plain_path( '' ), false );
check( 'an encoded character is not', blueworx_mcp_site_plain_path( '/wp/v2/%70lugins' ), false );

// ---- Closed routes.
check( 'switching a plugin on is closed', '' !== blueworx_mcp_site_blocked_reason( 'PUT', '/wp/v2/plugins/akismet/akismet' ), true );
check( 'installing one is closed', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/plugins' ), true );
check( 'reading the plugin list is open', blueworx_mcp_site_blocked_reason( 'GET', '/wp/v2/plugins' ), '' );
check( 'case does not get round it', '' !== blueworx_mcp_site_blocked_reason( 'post', '/WP/V2/Plugins' ), true );
check( 'nor a trailing slash', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/plugins/' ), true );
check( 'creating a user is closed', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/users' ), true );
check( 'changing yourself is closed', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/users/me' ), true );
check( 'reading users is open', blueworx_mcp_site_blocked_reason( 'GET', '/wp/v2/users' ), '' );
check( 'themes are closed to writes', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/themes/twentytwentyfive' ), true );
check( 'application passwords are closed, even to read', '' !== blueworx_mcp_site_blocked_reason( 'GET', '/wp/v2/users/1/application-passwords' ), true );
check( 'the batch route is closed', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/batch/v1' ), true );
check( 'the block directory is closed', '' !== blueworx_mcp_site_blocked_reason( 'GET', '/wp/v2/block-directory/search' ), true );
check( 'Forge goes through forge_request', '' !== blueworx_mcp_site_blocked_reason( 'GET', '/blueworx-forge/v1/people' ), true );
check( 'a longer name that only starts the same is open', blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/pluginsx' ), '' );
check( 'the settings route is open', blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/settings' ), '' );
check( 'SureCart is open', blueworx_mcp_site_blocked_reason( 'DELETE', $path ), '' );
check( 'and pages', blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/pages/5' ), '' );

// ---- Labels.
check( 'a placeholder is named', blueworx_mcp_site_route_label( '/wp/v2/pages/(?P<id>[\d]+)' ), '/wp/v2/pages/{id}' );
check( 'one with brackets inside is still one', blueworx_mcp_site_route_label( '/surecart/v1/files/(?P<path>[\w-]+(?:/[\w-]+)*)/raw' ), '/surecart/v1/files/{path}/raw' );
check( 'a plain route is as it was', blueworx_mcp_site_route_label( '/wp/v2/settings' ), '/wp/v2/settings' );

// ---- Listing.
$groups = blueworx_mcp_tool_list_site_routes( array() );
check( 'no arguments names the groups', array_column( $groups['namespaces'], 'namespace' ), array( 'wp/v2', 'surecart/v1', 'blueworx-forge/v1' ) );

$listed = blueworx_mcp_tool_list_site_routes( array( 'namespace' => 'surecart/v1' ) );
check(
	'a group lists its routes and methods',
	$listed['routes'],
	array(
		array(
			'method' => 'GET',
			'path'   => '/surecart/v1/products',
		),
		array(
			'method' => 'POST',
			'path'   => '/surecart/v1/products',
		),
		array(
			'method' => 'GET',
			'path'   => '/surecart/v1/products/{id}',
		),
		array(
			'method' => 'PATCH',
			'path'   => '/surecart/v1/products/{id}',
		),
		array(
			'method' => 'DELETE',
			'path'   => '/surecart/v1/products/{id}',
		),
		array(
			'method' => 'GET',
			'path'   => '/surecart/v1/files/{path}/raw',
		),
	)
);

$found = blueworx_mcp_tool_list_site_routes( array( 'search' => 'PLUGINS' ) );
check( 'search finds a route whatever the case', array_column( $found['routes'], 'method' ), array( 'GET' ) );

$found = blueworx_mcp_tool_list_site_routes( array( 'search' => 'users' ) );
check( 'a user route lists only what is open', array_column( $found['routes'], 'method' ), array( 'GET' ) );

$found = blueworx_mcp_tool_list_site_routes( array( 'namespace' => 'blueworx-forge/v1' ) );
check( 'Forge routes are not listed here', $found['routes'], array() );

$found = blueworx_mcp_tool_list_site_routes( array( 'search' => 'batch' ) );
check( 'the batch route is not listed', $found['routes'], array() );

// ---- Calling.
$GLOBALS['answers'][ 'PATCH ' . $path ] = new Fake_Response( $product, 200 );
$changed                                = blueworx_mcp_tool_site_request(
	array(
		'method' => 'patch',
		'path'   => $path,
		'body'   => array( 'name' => 'Hoodie 2' ),
		'query'  => array( 'expand' => array( 'prices' ) ),
	)
);
check( 'a SureCart change goes through', error_of( $changed ), 'no error' );
check( 'as the method asked for', sent_writes()[0]->method, 'PATCH' );
check( 'to that route', sent_writes()[0]->route, $path );
check( 'with the body as JSON', json_decode( sent_writes()[0]->body, true ), array( 'name' => 'Hoodie 2' ) );
check( 'and the JSON content type', sent_writes()[0]->headers['Content-Type'], 'application/json' );
check( 'and the query', sent_writes()[0]->query, array( 'expand' => array( 'prices' ) ) );
check( 'the answer carries the record', $changed['data']['name'], 'Hoodie' );
check( 'without a key, however deep', array_key_exists( 'api_key', $changed['data'] ) || array_key_exists( 'signing_secret', $changed['data']['nested'] ), false );
check( 'with what beside it is kept', $changed['data']['nested']['note'], 'fine' );
check( 'a change says it was made', $changed['_log'], array( 'called', 'Site PATCH ' . $path ) );

$GLOBALS['answers']['GET /wp/v2/settings'] = new Fake_Response(
	array( 'title' => 'My site' ),
	200,
	array(
		'X-WP-Total'      => '7',
		'X-WP-TotalPages' => '2',
	)
);
$read                                      = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/settings',
	)
);
check( 'a read gives the settings', $read['data']['title'], 'My site' );
check( 'and the totals', array( $read['total'], $read['total_pages'] ), array( 7, 2 ) );
check( 'a read is not logged as a change', isset( $read['_log'] ), false );

$GLOBALS['answers']['POST /wp/v2/settings'] = new Fake_Response( array( 'title' => 'New name' ), 200 );
$set                                        = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/settings',
		'body'   => array( 'title' => 'New name' ),
	)
);
check( 'a site setting can be changed', $set['data']['title'], 'New name' );

$before = count( $GLOBALS['sent'] );
check(
	'a closed route is refused',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'POST',
				'path'   => '/wp/v2/plugins',
				'body'   => array( 'slug' => 'x' ),
			)
		)
	),
	'blocked_route'
);
check(
	'so is a path with a query string',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'GET',
				'path'   => '/wp/v2/pages?per_page=1',
			)
		)
	),
	'invalid_path'
);
check(
	'an odd method',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'TRACE',
				'path'   => '/wp/v2/pages',
			)
		)
	),
	'invalid_method'
);
check(
	'a query that is not an object',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'GET',
				'path'   => '/wp/v2/pages',
				'query'  => 'x',
			)
		)
	),
	'invalid_query'
);
check(
	'a body that is not an object',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'POST',
				'path'   => '/wp/v2/pages',
				'body'   => 'x',
			)
		)
	),
	'invalid_body'
);
check( 'and none of them reached WordPress', count( $GLOBALS['sent'] ), $before );

$none = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/nothing',
	)
);
check( 'a route that is not there says so', error_of( $none ), 'rest_no_route' );
check( 'and where to look', false !== strpos( $none->get_error_message(), 'list_site_routes' ), true );

$GLOBALS['answers']['POST /wp/v2/pages'] = new Fake_Response(
	array(
		'code'    => 'rest_invalid_param',
		'message' => 'Invalid parameter(s): status',
		'data'    => array( 'params' => array( 'status' => 'Invalid parameter.' ) ),
	),
	400
);
$bad                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages',
		'body'   => array( 'status' => 'x' ),
	)
);
check( 'WordPress\'s own refusal comes back', error_of( $bad ), 'rest_invalid_param' );
check( 'with the field it names, and nothing said about it', array( false !== strpos( $bad->get_error_message(), 'status' ), false === strpos( $bad->get_error_message(), 'Invalid parameter.' ) ), array( true, true ) );

$GLOBALS['answers']['GET /wp/v2/pages/9'] = new Fake_Response( array( 'content' => str_repeat( 'x', BLUEWORX_MCP_SITE_MAX_ANSWER + 10 ) ), 200 );
$huge                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/pages/9',
	)
);
check( 'a huge answer is held back and says so', array( $huge['data'], $huge['truncated'] ), array( array(), true ) );

// ---- The changelog.
check( 'a read is not recorded', blueworx_mcp_changelog_tracks( 'site_request', array( 'method' => 'get' ) ), false );
check( 'a write is recorded', blueworx_mcp_changelog_tracks( 'site_request', array( 'method' => 'PATCH' ) ), true );
check( 'a call with no method is recorded, as a failure', blueworx_mcp_changelog_tracks( 'site_request', array() ), true );
check(
	'DELETE is a delete',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'DELETE',
			'path'   => $path,
		)
	),
	'delete'
);
check(
	'PATCH is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'PATCH',
			'path'   => $path,
		)
	),
	'edit'
);
check(
	'PUT is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'PUT',
			'path'   => $path,
		)
	),
	'edit'
);
check(
	'POST to a collection is an add',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/surecart/v1/products',
		)
	),
	'add'
);
check(
	'POST to one record is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/pages/12',
		)
	),
	'edit'
);
check(
	'POST to a SureCart record is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => $path,
		)
	),
	'edit'
);
check(
	'POST to the settings is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/settings',
		)
	),
	'edit'
);
check(
	'POST to a SureCart setup is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/surecart/v1/tax_protocol',
		)
	),
	'edit'
);
check(
	'POST to an action on a record is other',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => $path . '/archive',
		)
	),
	'other'
);

check(
	'the target names the call',
	blueworx_mcp_changelog_target_from_args(
		'site_request',
		array(
			'method' => 'patch',
			'path'   => $path,
		)
	),
	'Site PATCH ' . $path
);
check(
	'a refused path is not written down, whatever is in it',
	blueworx_mcp_changelog_target_from_args(
		'site_request',
		array(
			'method' => 'GET',
			'path'   => '/wp/v2/pages?key=sk-123',
		)
	),
	'Site GET (path refused)'
);

// Before and after, read the way the tool reads.
$GLOBALS['answers'][ 'GET ' . $path ] = new Fake_Response( $product, 200 );
$args                                 = array(
	'method' => 'PATCH',
	'path'   => $path,
	'body'   => array( 'name' => 'Hoodie 2' ),
);
check( 'before is the record as it stands', blueworx_mcp_changelog_snapshot( 'site_request', $args )['name'], 'Hoodie' );

$GLOBALS['answers'][ 'GET ' . $path ] = new Fake_Response( array_merge( $product, array( 'name' => 'Hoodie 2' ) ), 200 );
check( 'after is the record read again', blueworx_mcp_changelog_snapshot( 'site_request', $args, $changed )['name'], 'Hoodie 2' );
check( 'and the same after a failed call, with no answer', blueworx_mcp_changelog_snapshot( 'site_request', $args, null, true )['name'], 'Hoodie 2' );

$GLOBALS['answers']['GET /surecart/v1/products']  = new Fake_Response( array( array( 'id' => 'a' ), array( 'id' => 'b' ) ), 200 );
$GLOBALS['answers']['POST /surecart/v1/products'] = new Fake_Response(
	array(
		'id'   => 'new-1',
		'name' => 'New',
	),
	201
);
$create = array(
	'method' => 'POST',
	'path'   => '/surecart/v1/products',
	'body'   => array( 'name' => 'New' ),
);
$made   = blueworx_mcp_tool_site_request( $create );
check( 'a new record has no before (the collection is not it)', blueworx_mcp_changelog_snapshot( 'site_request', $create ), null );
check( 'and its after is what the route made', blueworx_mcp_changelog_snapshot( 'site_request', $create, $made )['id'], 'new-1' );

unset( $GLOBALS['answers'][ 'GET ' . $path ] );
$GLOBALS['answers'][ 'DELETE ' . $path ] = new Fake_Response(
	array(
		'id'      => $product['id'],
		'deleted' => true,
	),
	200
);
$gone                                    = blueworx_mcp_tool_site_request(
	array(
		'method' => 'DELETE',
		'path'   => $path,
	)
);
check(
	'a deleted record\'s after is what the route said',
	blueworx_mcp_changelog_snapshot(
		'site_request',
		array(
			'method' => 'DELETE',
			'path'   => $path,
		),
		$gone
	)['deleted'],
	true
);

check(
	'a closed route is never read for the changelog',
	blueworx_mcp_changelog_snapshot(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/users/1',
		)
	),
	null
);
check(
	'nor a path that is not plain',
	blueworx_mcp_changelog_snapshot(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/pages?x=1',
		)
	),
	null
);

// ---- Review fixes.

// A connection approved before site access existed keeps content only.
$old = array(
	'client_name' => 'Old',
	'user_id'     => 1,
);
$new = array(
	'client_name' => 'New',
	'user_id'     => 1,
	'site_access' => true,
);
$all = array( array( 'name' => 'list_content' ), array( 'name' => 'list_site_routes' ), array( 'name' => 'site_request' ) );
check( 'an old connection is not shown the site tools', array_column( blueworx_mcp_site_tools_for_grant( $all, $old ), 'name' ), array( 'list_content' ) );
check( 'a new one is shown them all', array_column( blueworx_mcp_site_tools_for_grant( $all, $new ), 'name' ), array( 'list_content', 'list_site_routes', 'site_request' ) );
check( 'an old connection cannot run site_request', error_of( blueworx_mcp_site_grant_refusal( 'site_request', $old ) ), 'site_access_not_approved' );
check( 'nor list_site_routes', error_of( blueworx_mcp_site_grant_refusal( 'list_site_routes', $old ) ), 'site_access_not_approved' );
check( 'it can still run the content tools', blueworx_mcp_site_grant_refusal( 'list_content', $old ), null );
check( 'a new one can run the site tools', blueworx_mcp_site_grant_refusal( 'site_request', $new ), null );

// A plugin's own words are not passed on; WordPress's are.
$GLOBALS['route_args']['PATCH /surecart/v1/products/bad'] = array(
	'name'  => array(),
	'price' => array(),
);
$GLOBALS['answers']['PATCH /surecart/v1/products/bad']    = new Fake_Response(
	array(
		'code'    => 'plugin_failed',
		'message' => 'Could not sign in with key sk-live-SECRET',
		'data'    => array( 'params' => array( 'price' => 'x' ) ),
	),
	422
);
$plugin = blueworx_mcp_tool_site_request(
	array(
		'method' => 'PATCH',
		'path'   => '/surecart/v1/products/bad',
		'body'   => array( 'name' => 'x' ),
	)
);
check( 'a plugin\'s refusal keeps its code', error_of( $plugin ), 'plugin_failed' );
check( 'but not its words', false === strpos( $plugin->get_error_message(), 'SECRET' ), true );
check( 'it gives the status and the field it refused', array( false !== strpos( $plugin->get_error_message(), 'HTTP 422' ), false !== strpos( $plugin->get_error_message(), 'price' ) ), array( true, true ) );

// A value in the query or body cannot stand in for the one in the path.
$before = count( $GLOBALS['sent'] );
$clash  = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/5',
		'body'   => array( 'id' => 9 ),
	)
);
check( 'an id in the body is refused when the path has one', error_of( $clash ), 'conflicting_parameter' );
$clash = blueworx_mcp_tool_site_request(
	array(
		'method' => 'DELETE',
		'path'   => '/wp/v2/pages/5',
		'query'  => array( 'ID' => 9 ),
	)
);
check( 'whatever its case, in the query', error_of( $clash ), 'conflicting_parameter' );
check( 'and nothing was sent', count( $GLOBALS['sent'] ), $before );
check( 'the path\'s own placeholders are found', blueworx_mcp_site_path_params( '/surecart/v1/products/abc' ), array( 'id' ) );
check( 'a collection has none, so an id may be sent', blueworx_mcp_site_path_params( '/wp/v2/settings' ), array() );

// A request WordPress ends with wp_die() becomes a refusal.
$GLOBALS['answers']['DELETE /wp/v2/pages/5'] = function () {
	$handler = isset( $GLOBALS['hooks']['wp_die_json_handler']['blueworx_mcp_site_die_callback'] ) ? blueworx_mcp_site_die_callback() : 'none';
	call_user_func( $handler, 'This is a Commerce page. <b>It cannot be deleted.</b>' );
};
$died                                        = blueworx_mcp_tool_site_request(
	array(
		'method' => 'DELETE',
		'path'   => '/wp/v2/pages/5',
	)
);
check( 'a wp_die() comes back as a refusal', error_of( $died ), 'request_stopped' );
check( 'in words of our own, not the guard\'s', $died->get_error_message(), 'WordPress stopped this change: a guard on the site refused it (for example, a page the site is served from cannot be deleted). Check the item in the WordPress admin.' );
check( 'and wp_die() is put back', $GLOBALS['hooks']['wp_die_json_handler'], array() );

// Files stay out.
check( 'nothing is uploaded or imported', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/media' ), true );
check( 'nor an image edited into a new file', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/media/5/edit' ), true );
check( 'nor post-processed', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/media/5/post-process' ), true );
check( 'the media list can be read', blueworx_mcp_site_blocked_reason( 'GET', '/wp/v2/media' ), '' );
check( 'an item\'s details can be edited', blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/media/5' ), '' );

// A block template's own id has a doubled slash, and nothing else may.
check( 'a template id is a plain path', blueworx_mcp_site_plain_path( '/wp/v2/templates/twentytwentyfive//home' ), true );
check( 'so is a template part', blueworx_mcp_site_plain_path( '/wp/v2/template-parts/twentytwentyfive//header' ), true );
check( 'and its revisions', blueworx_mcp_site_plain_path( '/wp/v2/templates/twentytwentyfive//home/revisions' ), true );
check( 'a second doubled slash is not', blueworx_mcp_site_plain_path( '/wp/v2/templates/twentytwentyfive//home//x' ), false );
check( 'a doubled slash elsewhere is not', blueworx_mcp_site_plain_path( '/wp/v2/pages//5' ), false );
check( 'nor a template route that climbs', blueworx_mcp_site_plain_path( '/wp/v2/templates/a//../b' ), false );
check( 'a template id is not a way round a closed route', '' !== blueworx_mcp_site_blocked_reason( 'POST', '/wp/v2/plugins' ), true );

// The answer goes through WordPress's response steps.
$GLOBALS['answers']['GET /wp/v2/pages/12'] = new Fake_Response( array( 'id' => 12 ), 200 );
$plain                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/pages/12',
	)
);
check( 'links are left out', array_key_exists( '_links', $plain['data'] ), false );

// ---- Review round 2.

// Files: details can be edited, nothing added or deleted, and the list shows what is open.
check( 'a media item cannot be deleted', '' !== blueworx_mcp_site_blocked_reason( 'DELETE', '/wp/v2/media/5' ), true );
check( 'its details can be edited', blueworx_mcp_site_blocked_reason( 'PATCH', '/wp/v2/media/5' ), '' );
$media = blueworx_mcp_tool_list_site_routes( array( 'search' => 'media' ) );
check( 'the list shows the media edits that are open', array_column( $media['routes'], 'method' ), array( 'GET', 'POST', 'PUT', 'PATCH' ) );

// Templates in a theme's folder.
check( 'a template in a theme folder is a plain path', blueworx_mcp_site_plain_path( '/wp/v2/templates/vendor/theme//home' ), true );
check( 'and its template part', blueworx_mcp_site_plain_path( '/wp/v2/template-parts/vendor/theme//header' ), true );
check( 'but not a doubled slash before the theme', blueworx_mcp_site_plain_path( '/wp/v2/templates//theme//home' ), false );
check(
	'POST to a template edits it',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates/theme//home',
		)
	),
	'edit'
);
check(
	'POST to the template list adds one',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates',
		)
	),
	'add'
);

// _embed is not offered; _fields is for reading.
$before = count( $GLOBALS['sent'] );
check(
	'_embed is refused',
	error_of(
		blueworx_mcp_tool_site_request(
			array(
				'method' => 'GET',
				'path'   => '/wp/v2/pages/12',
				'query'  => array( '_embed' => '1' ),
			)
		)
	),
	'embed_not_offered'
);
check( 'and nothing was sent', count( $GLOBALS['sent'] ), $before );
$GLOBALS['answers']['POST /wp/v2/pages'] = new Fake_Response(
	array(
		'id'    => 31,
		'title' => 'New',
	),
	201
);
blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages',
		'query'  => array( '_fields' => 'title' ),
		'body'   => array(
			'_fields' => 'title',
			'title'   => 'New',
		),
	)
);
$sent = sent_writes();
check( '_fields is dropped from a change, so the whole record is kept', array( isset( end( $sent )->query['_fields'] ), isset( json_decode( end( $sent )->body, true )['_fields'] ) ), array( false, false ) );


// The last steps WordPress takes before it answers.
$GLOBALS['answers']['GET /wp/v2/pages/40']    = new Fake_Response(
	array(
		'id'          => 40,
		'secret_note' => 'x',
	),
	200
);
$GLOBALS['filters']['rest_pre_echo_response'] = function ( $data ) {
	unset( $data['secret_note'] );
	return $data;
};
$echoed                                       = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/pages/40',
	)
);
check( 'the site\'s own last filter applies', array_key_exists( 'secret_note', $echoed['data'] ), false );
unset( $GLOBALS['filters']['rest_pre_echo_response'] );

// A route that answers with an object does not break the field filter, and a filter that fails does not lose the answer.
$GLOBALS['answers']['PATCH /surecart/v1/products/obj'] = new Fake_Response(
	(object) array(
		'id'   => 'obj',
		'name' => 'Obj',
	),
	200
);
$GLOBALS['filters']['rest_post_dispatch']              = function ( $response ) {
	$data             = $response->get_data();
	$data['filtered'] = true;
	$response->set_data( $data );
	return $response;
};
$object = blueworx_mcp_tool_site_request(
	array(
		'method' => 'PATCH',
		'path'   => '/surecart/v1/products/obj',
		'body'   => array( 'name' => 'Obj' ),
	)
);
check( 'the filter meets an array, not an object', array( $object['data']['id'], $object['data']['filtered'] ), array( 'obj', true ) );
$GLOBALS['filters']['rest_post_dispatch'] = function () {
	throw new Exception( 'a plugin filter broke' );
};
$object                                   = blueworx_mcp_tool_site_request(
	array(
		'method' => 'PATCH',
		'path'   => '/surecart/v1/products/obj',
		'body'   => array( 'name' => 'Obj' ),
	)
);
check( 'a filter that breaks leaves the answer out, and says the change went through', array( $object['data'], $object['withheld'] ), array( null, true ) );
unset( $GLOBALS['filters']['rest_post_dispatch'] );

// ---- Review round 3.

// Nobody's error wording is passed on, whatever code it comes with.
$GLOBALS['answers']['POST /wp/v2/pages/77'] = new Fake_Response(
	array(
		'code'    => 'rest_custom_failure',
		'message' => 'Login failed for admin with password hunter2',
	),
	403
);
$leak                                       = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/77',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'a rest_ code keeps its code', error_of( $leak ), 'rest_custom_failure' );
check( 'but not its words', array( false === strpos( $leak->get_error_message(), 'hunter2' ), false !== strpos( $leak->get_error_message(), 'HTTP 403' ) ), array( true, true ) );

// A text answer goes through the same filters.
$GLOBALS['answers']['GET /wp/v2/pages/text']  = new Fake_Response( 'secret text', 200 );
$GLOBALS['filters']['rest_pre_echo_response'] = function ( $data ) {
	return is_string( $data ) ? 'filtered' : $data;
};
$text = blueworx_mcp_tool_site_request(
	array(
		'method' => 'GET',
		'path'   => '/wp/v2/pages/text',
	)
);
check( 'a text answer is filtered too', $text['data'], 'filtered' );
unset( $GLOBALS['filters']['rest_pre_echo_response'] );

// A filter that turns a success into an error is reported as one.
$GLOBALS['answers']['PATCH /surecart/v1/products/late'] = new Fake_Response( array( 'id' => 'late' ), 200 );
$GLOBALS['filters']['rest_post_dispatch']               = function ( $response ) {
	$response->status = 403;
	$response->data   = array(
		'code'    => 'blocked_by_site',
		'message' => 'secret reason',
	);
	return $response;
};
$late = blueworx_mcp_tool_site_request(
	array(
		'method' => 'PATCH',
		'path'   => '/surecart/v1/products/late',
		'body'   => array( 'name' => 'x' ),
	)
);
check( 'the final status is the one reported', array( error_of( $late ), false !== strpos( $late->get_error_message(), 'HTTP 403' ), false === strpos( $late->get_error_message(), 'secret reason' ) ), array( 'blocked_by_site', true, true ) );
unset( $GLOBALS['filters']['rest_post_dispatch'] );

// A large new record is still named.
$GLOBALS['answers']['POST /wp/v2/pages'] = new Fake_Response(
	array(
		'id'      => 88,
		'slug'    => 'big',
		'content' => str_repeat( 'x', BLUEWORX_MCP_SITE_MAX_ANSWER + 10 ),
	),
	201
);
$big                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages',
		'body'   => array( 'title' => 'Big' ),
	)
);
check(
	'a large answer keeps the short fields, such as the id',
	array( $big['data'], $big['truncated'] ),
	array(
		array(
			'id'   => 88,
			'slug' => 'big',
		),
		true,
	)
);
check(
	'and the changelog sees them',
	blueworx_mcp_changelog_snapshot(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/pages',
		),
		$big
	)['id'],
	88
);

// A theme folder with a space in its name.
check( 'a template in a folder with a space is a plain path', blueworx_mcp_site_plain_path( '/wp/v2/templates/My Themes/theme//home' ), true );
check( 'a space elsewhere is not', blueworx_mcp_site_plain_path( '/wp/v2/pages/a b' ), false );
check(
	'POST to the autosaves of a template is neither an add nor an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates/theme//home/autosaves',
		)
	),
	'other'
);
check(
	'POST to the template itself is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates/theme//home',
		)
	),
	'edit'
);

// ---- Review round 4.

// A 204 carries nothing.
$GLOBALS['answers']['DELETE /wp/v2/pages/204'] = new Fake_Response( array( 'id' => 204 ), 200 );
$GLOBALS['filters']['rest_post_dispatch']      = function ( $response ) {
	$response->status = 204;
	return $response;
};
$empty = blueworx_mcp_tool_site_request(
	array(
		'method' => 'DELETE',
		'path'   => '/wp/v2/pages/204',
	)
);
check( 'a 204 has no data', array( $empty['status'], $empty['data'] ), array( 204, null ) );

// A filter can change the status of an error too.
$GLOBALS['answers']['POST /wp/v2/pages/400'] = new Fake_Response(
	array(
		'code'    => 'bad_thing',
		'message' => 'x',
	),
	400
);
$GLOBALS['filters']['rest_post_dispatch']    = function ( $response ) {
	$response->status = 422;
	return $response;
};
$changed                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/400',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'the filtered status of an error is reported', false !== strpos( $changed->get_error_message(), 'HTTP 422' ), true );

// Whatever a filter throws, a change that was made is still reported as made.
$GLOBALS['answers']['POST /wp/v2/pages']  = new Fake_Response( array( 'id' => 5 ), 201 );
$GLOBALS['filters']['rest_post_dispatch'] = function () {
	throw new RuntimeException( 'a plugin filter broke' );
};
$made                                     = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'a RuntimeException from a filter does not turn a success into a failure', array( is_wp_error( $made ), $made['withheld'], $made['status'] ), array( false, true, 201 ) );
unset( $GLOBALS['filters']['rest_post_dispatch'] );

// A failure inside the route itself says it may have gone through.
$GLOBALS['answers']['POST /wp/v2/pages/boom'] = function () {
	throw new LogicException( 'secret internals' );
};
$boom = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/boom',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'a crash inside WordPress is a failure that says so, without its words', array( error_of( $boom ), false === strpos( $boom->get_error_message(), 'secret' ), false !== strpos( $boom->get_error_message(), 'may or may not' ) ), array( 'request_failed', true, true ) );

// Missing fields are named.
$GLOBALS['route_args']['POST /wp/v2/pages/missing'] = array(
	'title'  => array( 'required' => true ),
	'status' => array( 'required' => true ),
);
$GLOBALS['answers']['POST /wp/v2/pages/missing']    = new Fake_Response(
	array(
		'code'    => 'rest_missing_callback_param',
		'message' => 'Missing parameter(s): title, status',
		'data'    => array( 'params' => array( 'title', 'status' ) ),
	),
	400
);
$missing = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/missing',
		'body'   => array( 'x' => 1 ),
	)
);
check( 'the names of missing fields are given', false !== strpos( $missing->get_error_message(), 'title, status' ), true );

// The id is kept, wherever it is.
$many = array();
for ( $i = 0; $i < 60; $i++ ) {
	$many[ 'field_' . $i ] = 'v';
}
$many['id']                                   = 321;
$many['content']                              = str_repeat( 'x', BLUEWORX_MCP_SITE_MAX_ANSWER + 10 );
$GLOBALS['answers']['POST /wp/v2/pages/many'] = new Fake_Response( $many, 200 );
$kept = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/many',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'the id of a large answer is kept after many other fields', $kept['data']['id'], 321 );

// Accented letters in a theme folder.
check( 'an accented theme folder is a plain path', blueworx_mcp_site_plain_path( '/wp/v2/templates/Café Theme//home' ), true );
check( 'an accent elsewhere is not', blueworx_mcp_site_plain_path( '/wp/v2/pages/café' ), false );
check( 'broken text is not', blueworx_mcp_site_plain_path( '/wp/v2/templates/' . chr( 255 ) . '//home' ), false );

// ---- Review round 5.

// A filter that marks an error as a success does not make it one.
$GLOBALS['answers']['POST /wp/v2/pages/masked'] = new Fake_Response(
	array(
		'code'    => 'plugin_refused',
		'message' => 'Refused for owner hunter2',
	),
	403
);
$GLOBALS['filters']['rest_post_dispatch']       = function ( $response ) {
	$response->status = 200;
	return $response;
};
$masked = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/masked',
		'body'   => array( 'title' => 'x' ),
	)
);
unset( $GLOBALS['filters']['rest_post_dispatch'] );
check(
	'an error a filter marks 200 is still a failure, with its own status and without its words',
	array( error_of( $masked ), is_wp_error( $masked ) && false !== strpos( $masked->get_error_message(), 'HTTP 403' ), is_wp_error( $masked ) && false === strpos( $masked->get_error_message(), 'hunter2' ) ),
	array( 'plugin_refused', true, true )
);

// Only real field names are named from a plugin's error.
$GLOBALS['route_args']['POST /wp/v2/pages/private'] = array( 'title' => array() );
$GLOBALS['answers']['POST /wp/v2/pages/private']    = new Fake_Response(
	array(
		'code' => 'plugin_refused',
		'data' => array( 'params' => array( 'title', 'sk-live-PRIVATE1', 'colour' ) ),
	),
	400
);
$private = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/private',
		'body'   => array( 'colour' => 'red' ),
	)
);
check(
	'a list names only the route\'s fields and those sent, never another value in it',
	array( false !== strpos( $private->get_error_message(), 'title, colour' ), false === strpos( $private->get_error_message(), 'PRIVATE1' ) ),
	array( true, true )
);
$GLOBALS['answers']['POST /wp/v2/pages/private'] = new Fake_Response(
	array(
		'code' => 'plugin_refused',
		'data' => array(
			'params' => array(
				'title'            => 'bad',
				'sk-live-PRIVATE2' => 'bad',
			),
		),
	),
	400
);
$private = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages/private',
		'body'   => array( 'colour' => 'red' ),
	)
);
check(
	'and a map the same, by its keys',
	array( false !== strpos( $private->get_error_message(), 'accept: title.' ), false === strpos( $private->get_error_message(), 'PRIVATE2' ) ),
	array( true, true )
);

/**
 * A record that cannot be made into JSON does not turn a change that was made into a failure.
 */
class Unencodable_Record implements JsonSerializable {
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		throw new RuntimeException( 'cannot encode' );
	}
}
$GLOBALS['answers']['POST /wp/v2/pages'] = new Fake_Response( new Unencodable_Record(), 201 );
$made                                    = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/pages',
		'body'   => array( 'title' => 'x' ),
	)
);
check( 'an answer that cannot be encoded is left out, and the change is still reported as made', array( is_wp_error( $made ), is_array( $made ) ? $made['withheld'] : null, is_array( $made ) ? $made['status'] : null ), array( false, true, 201 ) );

// An accent stored apart from its letter.
check( 'a theme folder with a separate accent is a plain path', blueworx_mcp_site_plain_path( "/wp/v2/templates/Cafe\u{0301} Theme//home" ), true );
check( 'an accent with no letter before it is not', blueworx_mcp_site_plain_path( "/wp/v2/templates/\u{0301}x//home" ), false );
check( 'nor a separate accent outside a template id', blueworx_mcp_site_plain_path( "/wp/v2/pages/cafe\u{0301}" ), false );

// A new autosave is an add, one that overwrites is an edit.
$autosaves = array(
	'method' => 'POST',
	'path'   => '/wp/v2/posts/12/autosaves',
	'body'   => array( 'content' => 'x' ),
);
check(
	'POST to the autosaves of a template with a single-slash id is not an add',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates/theme/home/autosaves',
		)
	),
	'other'
);
check(
	'POST to a template with a single-slash id is an edit',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates/theme/home',
		)
	),
	'edit'
);
check(
	'POST to make a template is still an add',
	blueworx_mcp_changelog_kind(
		'site_request',
		array(
			'method' => 'POST',
			'path'   => '/wp/v2/templates',
		)
	),
	'add'
);
check( 'the kind the tool worked out is used', blueworx_mcp_changelog_kind( 'site_request', $autosaves, 'add' ), 'add' );
check( 'a made-up kind is not', blueworx_mcp_changelog_kind( 'site_request', $autosaves, 'boom' ), 'other' );

$GLOBALS['answers']['GET /wp/v2/posts/12/autosaves']  = new Fake_Response(
	array(
		array(
			'id'     => 101,
			'parent' => 12,
		),
	),
	200
);
$GLOBALS['answers']['POST /wp/v2/posts/12/autosaves'] = new Fake_Response(
	array(
		'id'     => 101,
		'parent' => 12,
	),
	200
);
check( 'an autosave that overwrites the one there is an edit', blueworx_mcp_tool_site_request( $autosaves )['_log'][2] ?? null, 'edit' );
$GLOBALS['answers']['POST /wp/v2/posts/12/autosaves'] = new Fake_Response(
	array(
		'id'     => 102,
		'parent' => 12,
	),
	200
);
check( 'a new autosave is an add', blueworx_mcp_tool_site_request( $autosaves )['_log'][2] ?? null, 'add' );
$GLOBALS['answers']['POST /wp/v2/posts/12/autosaves'] = new Fake_Response(
	array(
		'id'     => 12,
		'parent' => 0,
	),
	200
);
check( 'an autosave of a draft saves the draft itself, an edit', blueworx_mcp_tool_site_request( $autosaves )['_log'][2] ?? null, 'edit' );
$GLOBALS['answers']['GET /wp/v2/templates/theme/home/autosaves']  = new Fake_Response( array(), 200 );
$GLOBALS['answers']['POST /wp/v2/templates/theme/home/autosaves'] = new Fake_Response( array( 'id' => 'theme//home' ), 200 );
$autosave = blueworx_mcp_tool_site_request(
	array(
		'method' => 'POST',
		'path'   => '/wp/v2/templates/theme/home/autosaves',
		'body'   => array( 'content' => 'x' ),
	)
);
check( 'a template autosave that saves the template itself is an edit, whichever slash', $autosave['_log'][2] ?? null, 'edit' );
unset( $GLOBALS['answers']['GET /wp/v2/posts/12/autosaves'] );
$GLOBALS['answers']['POST /wp/v2/posts/12/autosaves'] = new Fake_Response( array( 'id' => 103 ), 200 );
check( 'when the autosaves there cannot be read, it is neither', blueworx_mcp_tool_site_request( $autosaves )['_log'][2] ?? null, 'other' );
check( 'any other change carries no kind of its own', array( isset( $made['_log'] ), isset( $made['_log'][2] ) ), array( true, false ) );

finish();
