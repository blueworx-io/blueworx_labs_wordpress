<?php
/**
 * BlueWorx: Connect Claude — full access to the site's own routes.
 *
 * Two tools open the rest of the site to the administrator who approved the
 * connection: list_site_routes shows every route the site answers (WordPress's
 * own, SureCart's, and any other plugin's), and site_request calls one. That is
 * how Claude changes SureCart's products, prices, settings and other store
 * records, the site's settings, content, and the settings each plugin keeps on
 * its own screens.
 *
 * It works the way forge_request does for Forge: the call runs inside this
 * request through WordPress's own REST layer (rest_do_request()), as the
 * connected administrator, so each route's own permission checks, validation
 * and hooks all apply exactly as they do in the admin. The tools add no way in
 * that the administrator did not already have. On top of that:
 *
 * - Only an administrator can use either tool, checked on every call as well as
 *   when the connection is made.
 * - A few routes are never callable, because they would hand over the site
 *   rather than change it: installing, activating or deleting plugins and
 *   themes, creating or changing users, application passwords, and the batch
 *   route (which could reach any of those). Forge has its own tool.
 * - Anything that looks like a secret is taken out of every answer.
 * - Every change is recorded in the Claude changelog (includes/mcp/changelog.php).
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The most routes list_site_routes names in one answer.
 */
define( 'BLUEWORX_MCP_SITE_MAX_ROUTES', 300 );

/**
 * The most an answer may hold, in bytes of JSON, before it is held back.
 */
define( 'BLUEWORX_MCP_SITE_MAX_ANSWER', 150000 );

/**
 * The HTTP methods site_request may use.
 *
 * @return string[]
 */
function blueworx_mcp_site_methods() {
	return array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );
}

/**
 * Whether a connection was approved with site-wide access.
 *
 * The approval screen says so, and Allow stores it on the connection. A
 * connection approved before that screen said so keeps what it was approved for
 * (content only) until the administrator connects again.
 *
 * @param array $grant The connection.
 * @return bool
 */
function blueworx_mcp_grant_site_access( $grant ) {
	return ! empty( $grant['site_access'] );
}

/**
 * Takes the site tools out of a list of tools, for a connection without site access.
 *
 * @param array $tools Tool definitions.
 * @param array $grant The connection.
 * @return array
 */
function blueworx_mcp_site_tools_for_grant( $tools, $grant ) {
	if ( blueworx_mcp_grant_site_access( $grant ) ) {
		return $tools;
	}

	return array_values(
		array_filter(
			$tools,
			function ( $tool ) {
				return ! isset( blueworx_mcp_site_tool_handlers()[ $tool['name'] ] );
			}
		)
	);
}

/**
 * The refusal for a site tool called on a connection without site access, or null.
 *
 * @param string $name  Tool name.
 * @param array  $grant The connection.
 * @return WP_Error|null
 */
function blueworx_mcp_site_grant_refusal( $name, $grant ) {
	if ( ! isset( blueworx_mcp_site_tool_handlers()[ $name ] ) || blueworx_mcp_grant_site_access( $grant ) ) {
		return null;
	}

	return new WP_Error( 'site_access_not_approved', 'This connection was approved for content only. An administrator can disconnect it on the Connect Claude screen and connect again to allow changes to the settings of the site, SureCart and other plugins.' );
}

/**
 * The refusal for anyone who is not an administrator, or null for one who is.
 *
 * @return WP_Error|null
 */
function blueworx_mcp_site_not_administrator() {
	if ( current_user_can( 'manage_options' ) ) {
		return null;
	}

	return new WP_Error( 'not_administrator', 'Only an administrator can use this tool.' );
}

/**
 * Whether a path is one site_request would take, by its shape alone.
 *
 * Starts with "/", holds only the characters WordPress's routes use, and does
 * not climb with "..", repeat a slash (except in a block template's own id) or
 * carry a query string.
 *
 * @param mixed $path Path.
 * @return bool
 */
function blueworx_mcp_site_plain_path( $path ) {
	if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] ) {
		return false;
	}

	// A theme's folder may have a space or an accented letter in its name, which
	// WordPress accepts in a block template's id and nowhere else. An accent can
	// be stored as its own character after the letter (as macOS names folders),
	// so a letter takes any accents that follow it; an accent on its own does not
	// pass. Done without the intl extension, which not every host has.
	$check = $path;

	if ( 1 === preg_match( '#^(/wp/v2/(?:templates|template-parts)/)(.*)$#s', $path, $parts ) ) {
		$id = preg_replace( '/\p{L}\p{M}*|[\p{N} ]/u', '_', $parts[2] );

		if ( ! is_string( $id ) ) {
			return false;
		}

		$check = $parts[1] . $id;
	}

	if ( 1 !== preg_match( '#^[A-Za-z0-9_./-]+$#', $check ) || 1 === preg_match( '#(^|/)\.\.?(/|$)#', $check ) ) {
		return false;
	}

	$path = $check;

	// WordPress names a block template "theme//slug" (the theme may sit in a
	// folder, "vendor/theme//slug"), so one doubled slash is taken in those
	// routes, and nowhere else.
	if ( 1 === preg_match( '#^/wp/v2/(templates|template-parts)/[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*//[A-Za-z0-9_.-]+#', $path ) ) {
		$path = preg_replace( '#//#', '/', $path, 1 );
	}

	return false === strpos( $path, '//' );
}

/**
 * The routes that are never callable, with the reason each is kept out.
 *
 * Each entry: the path it starts at, the methods it is closed to ('*' for all,
 * or 'write' for everything except GET), and the reason.
 *
 * @return array[]
 */
function blueworx_mcp_site_blocked_routes() {
	return array(
		array( '/batch', '*', 'The batch route can reach any other route, including the ones that are closed.' ),
		array( '/wp/v2/plugins', 'write', 'Installing, switching on, switching off and deleting plugins is not offered to Claude. Do it from the WordPress Plugins screen.' ),
		array( '/wp/v2/themes', 'write', 'Changing themes is not offered to Claude. Do it from the WordPress Appearance screen.' ),
		array( '/wp/v2/users', 'write', 'Creating or changing users, roles and passwords is not offered to Claude. Do it from the WordPress Users screen.' ),
		array( '/wp/v2/block-directory', '*', 'Installing plugins from the block directory is not offered to Claude.' ),
		array( '/blueworx-forge/', '*', 'Forge has its own tools: use forge_request and list_forge_routes.' ),
	);
}

/**
 * Why a call is not allowed to go ahead, or an empty string when it is.
 *
 * Compared in lower case, with any trailing slash gone, because WordPress
 * matches routes without regard to case.
 *
 * @param string $method HTTP method.
 * @param string $path   Path, already checked with blueworx_mcp_site_plain_path().
 * @return string The reason, or an empty string.
 */
function blueworx_mcp_site_blocked_reason( $method, $path ) {
	$path   = strtolower( rtrim( $path, '/' ) );
	$method = strtoupper( $method );

	if ( false !== strpos( $path, '/application-passwords' ) ) {
		return 'Application passwords cannot be made or changed by Claude.';
	}

	// Files stay out of reach: nothing is added to or deleted from the media
	// library (an upload, an import from an address, an edited copy). A single
	// item's details can still be read and edited.
	if ( 'GET' !== $method && ( '/wp/v2/media' === $path || 0 === strpos( $path, '/wp/v2/media/' ) ) && ! ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) && 1 === preg_match( '#^/wp/v2/media/\d+$#', $path ) ) ) {
		return 'Adding files to the media library, or deleting them, is not offered to Claude. An item\'s details can be edited.';
	}

	foreach ( blueworx_mcp_site_blocked_routes() as $blocked ) {
		list( $start, $methods, $reason ) = $blocked;

		$start = rtrim( $start, '/' );

		if ( $path !== $start && 0 !== strpos( $path, $start . '/' ) ) {
			continue;
		}

		if ( '*' === $methods || 'GET' !== $method ) {
			return $reason;
		}
	}

	return '';
}

/**
 * Turns a route pattern into the form site_request takes.
 *
 * "/wp/v2/posts/(?P<id>[\d]+)" becomes "/wp/v2/posts/{id}". Walks the pattern so
 * a placeholder with brackets inside it is still one placeholder.
 *
 * @param string $route Route pattern as WordPress stores it.
 * @return string
 */
function blueworx_mcp_site_route_label( $route ) {
	$out = '';
	$len = strlen( $route );
	$i   = 0;

	while ( $i < $len ) {
		if ( '(' !== $route[ $i ] || '(?P<' !== substr( $route, $i, 4 ) ) {
			$out .= $route[ $i ];
			++$i;
			continue;
		}

		$end  = strpos( $route, '>', $i );
		$name = false === $end ? '' : substr( $route, $i + 4, $end - $i - 4 );
		$out .= '{' . $name . '}';

		// Skip to the bracket that closes this one.
		$depth = 0;

		for ( ; $i < $len; $i++ ) {
			if ( '\\' === $route[ $i ] ) {
				++$i;
			} elseif ( '(' === $route[ $i ] ) {
				++$depth;
			} elseif ( ')' === $route[ $i ] && 0 === --$depth ) {
				++$i;
				break;
			}
		}
	}

	return $out;
}

/**
 * Describes the two site tools, for tools/list.
 *
 * @return array Tool definitions.
 */
function blueworx_mcp_site_tool_definitions() {
	return array(
		array(
			'name'        => 'list_site_routes',
			'title'       => 'List site routes',
			'description' => 'Lists what this site can be asked to do, so site_request can be used. With no arguments it names the groups of routes (core WordPress under wp/v2, SureCart under surecart/v1, and each other plugin\'s own). Give a namespace (e.g. "surecart/v1") and/or search words (e.g. "products", "settings") to list the routes, each with its methods and its path, where {placeholders} are filled in when calling. Closed routes are not listed. Administrators only. Read only.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'namespace' => array(
						'type'        => 'string',
						'description' => 'Only this group of routes, e.g. "wp/v2" or "surecart/v1".',
					),
					'search'    => array(
						'type'        => 'string',
						'description' => 'Only routes whose path holds these words.',
					),
				),
			),
			'annotations' => array(
				'readOnlyHint'  => true,
				'openWorldHint' => false,
			),
		),
		array(
			'name'        => 'site_request',
			'title'       => 'Call a site route',
			'description' => 'Calls any route of this site as the administrator who connected Claude: change SureCart (products, prices, coupons, store settings and other store records, under /surecart/v1), the site\'s settings (/wp/v2/settings), content of any kind, and the settings other plugins keep on their own screens. The route\'s own permission checks and validation apply, and every change is recorded in the Claude changelog. Use list_site_routes to find the route and what it takes; read a record with GET before changing it. Send the fields to change as "body" (an object) and anything that belongs in the address after "?" as "query" (an object, e.g. {"force": true} or {"per_page": 20}). Never offered: installing, switching on or deleting plugins and themes, creating or changing users, application passwords, and the batch route. Administrators only.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'method' => array(
						'type'        => 'string',
						'enum'        => blueworx_mcp_site_methods(),
						'description' => 'GET reads. POST adds, and updates on WordPress routes. PUT and PATCH change. DELETE removes.',
					),
					'path'   => array(
						'type'        => 'string',
						'description' => 'The route, starting with "/", with any placeholder filled in and no "?" part, e.g. "/surecart/v1/products/<id>" or "/wp/v2/settings".',
					),
					'query'  => array(
						'type'        => 'object',
						'description' => 'Parameters that belong in the address after "?".',
					),
					'body'   => array(
						'type'        => 'object',
						'description' => 'The fields to send, as a JSON object.',
					),
				),
				'required'   => array( 'method', 'path' ),
			),
			'annotations' => array(
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'openWorldHint'   => false,
			),
		),
	);
}

/**
 * Maps the site tool names to the functions that run them.
 *
 * @return array Callables keyed by tool name.
 */
function blueworx_mcp_site_tool_handlers() {
	return array(
		'list_site_routes' => 'blueworx_mcp_tool_list_site_routes',
		'site_request'     => 'blueworx_mcp_tool_site_request',
	);
}

/**
 * Stops a request that WordPress ends with wp_die(), and says so.
 *
 * Some guards (a page a plugin built cannot be deleted) end the whole request
 * rather than return an error, which would leave Claude with no answer and the
 * changelog with no record. While a site_request runs, wp_die() throws instead,
 * and the caller turns that into an ordinary refusal.
 *
 * @param string|WP_Error $message The message wp_die() was given.
 * @return void
 * @throws RuntimeException Always.
 */
function blueworx_mcp_site_die_handler( $message ) {
	unset( $message );

	blueworx_mcp_site_stopped( true );

	throw new RuntimeException( 'wp_die' );
}

/**
 * Remembers that a guard ended the request with wp_die() during this call.
 *
 * @param bool|null $set True when it happens, false to start afresh, null to ask.
 * @return bool
 */
function blueworx_mcp_site_stopped( $set = null ) {
	static $stopped = false;

	if ( null !== $set ) {
		$stopped = $set;
	}

	return $stopped;
}

/**
 * Asks wp_die() to throw while a call runs, or puts it back.
 *
 * @param bool $on True to take over, false to put wp_die() back.
 * @return void
 */
function blueworx_mcp_site_catch_die( $on ) {
	$hooks = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler', 'wp_die_xml_handler' );

	foreach ( $hooks as $hook ) {
		if ( $on ) {
			add_filter( $hook, 'blueworx_mcp_site_die_callback', 9999 );
		} else {
			remove_filter( $hook, 'blueworx_mcp_site_die_callback', 9999 );
		}
	}
}

/**
 * The filter that swaps wp_die()'s handler for the throwing one.
 *
 * @return string Handler name.
 */
function blueworx_mcp_site_die_callback() {
	return 'blueworx_mcp_site_die_handler';
}

/**
 * Names the placeholders a path fills in, as WordPress will read them.
 *
 * "/wp/v2/pages/12" fills in "id". WordPress lets a value in the query or body
 * take the place of one from the path, so the same names must not be sent
 * there, or the call would change one record while the changelog named another.
 *
 * @param string $path Path.
 * @return string[] Lower-case placeholder names.
 */
function blueworx_mcp_site_path_params( $path ) {
	$names = array();

	foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
		$matches = array();

		if ( 1 === @preg_match( '@^' . $route . '$@i', $path, $matches ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a plugin's route pattern may not be valid; it then simply does not match.
			foreach ( array_keys( $matches ) as $key ) {
				if ( is_string( $key ) ) {
					$names[] = strtolower( $key );
				}
			}
		}
	}

	return array_values( array_unique( $names ) );
}

/**
 * Runs one request through WordPress's own REST layer, as the current user.
 *
 * The answer is made into plain arrays (a route that hands back model objects,
 * as SureCart does, gives what an HTTP caller would see), then goes through the
 * same steps as one sent over HTTP (rest_post_dispatch, so "_fields" works, and
 * rest_pre_echo_response). A refusal keeps its code, and its message only where
 * WordPress itself wrote it (with anything key-like hidden): a plugin's own
 * message could hold anything, so for those the code, the status and the names
 * of the fields it refused are given. What a guard said when it ended the
 * request is never passed on.
 *
 * @param string     $method HTTP method.
 * @param string     $path   Path.
 * @param array      $query  Query parameters.
 * @param array|null $body   Body fields, or null.
 * @return array|WP_Error array( 'status', 'data', 'headers' ), or why it was refused.
 * @throws RuntimeException Never out of this function: a guard that ends the request is caught here and returned as a refusal.
 */
function blueworx_mcp_site_dispatch( $method, $path, $query = array(), $body = null ) {
	$request = new WP_REST_Request( $method, $path );

	if ( ! empty( $query ) ) {
		$request->set_query_params( $query );
	}

	if ( null !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}

	blueworx_mcp_site_stopped( false );
	blueworx_mcp_site_catch_die( true );

	try {
		$response = rest_do_request( $request );
		$failed   = $response->is_error();
		$status   = (int) $response->get_status();
		$withheld = false;
		$masked   = false;
		$data     = null;
		$original = null;

		try {
			// Plain arrays first, so the filters below never meet a model object.
			// The request has already done its work here, so a record that cannot
			// be made into JSON leaves the answer out, not the outcome.
			$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );
			$original = $data;
			$response->set_data( $data );

			// The steps WordPress takes before it answers over HTTP, for an
			// error as much as an answer, so "_fields" works and a site's own
			// filters apply, whatever the shape of the answer.
			$server   = rest_get_server();
			$response = rest_ensure_response( apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), $server, $request ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, applied as the REST server does.

			// A filter may turn an answer into an error, and may change an
			// error's status, and then the final status is the one reported.
			// It cannot turn an error into a success: the request still failed,
			// so it is reported as the error it was.
			if ( $response->is_error() ) {
				$failed = true;
				$status = (int) $response->get_status();
			} elseif ( $failed ) {
				$masked = true;
			} else {
				$status = (int) $response->get_status();
			}

			$shaped = $server->response_to_data( $response, false );

			// The links are noise.
			if ( is_array( $shaped ) ) {
				unset( $shaped['_links'] );
			}

			$shaped = apply_filters( 'rest_pre_echo_response', $shaped, $server, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, applied as the REST server does.
			$data   = json_decode( (string) wp_json_encode( $shaped ), true );
		} catch ( Throwable $error ) {
			// A filter that fails, whatever it throws, may have been there to hide
			// something, so the unfiltered answer is not shown. What the request
			// did is kept as it stood: a change that was made is still reported
			// as made, so nobody repeats it.
			unset( $error );

			$withheld = true;
			$data     = null;
		}

		// WordPress sends nothing with a 204.
		if ( 204 === $status ) {
			$data = null;
		}
	} catch ( Throwable $error ) {
		unset( $error );

		if ( blueworx_mcp_site_stopped() ) {
			// Whatever the guard said is not passed on: it could hold anything.
			return new WP_Error( 'request_stopped', 'WordPress stopped this change: a guard on the site refused it (for example, a page the site is served from cannot be deleted). Check the item in the WordPress admin.' );
		}

		return new WP_Error( 'request_failed', 'The request failed inside WordPress before it answered, so it may or may not have gone through. Read the record to check before trying again.' );
	} finally {
		blueworx_mcp_site_catch_die( false );
	}

	if ( $failed ) {
		// An error a filter dressed up as a success is read as WordPress gave it.
		$refusal = $masked ? $original : $data;
		$code    = is_array( $refusal ) && isset( $refusal['code'] ) ? preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $refusal['code'] ) : 'request_failed';
		$code    = '' === $code ? 'request_failed' : $code;

		if ( 'rest_no_route' === $code ) {
			return new WP_Error( $code, 'No route answers ' . $method . ' ' . $path . '. list_site_routes shows the routes and the methods each takes.' );
		}

		// The wording of an error is never passed on, whoever wrote it: a plugin
		// can use any code, and its message could hold a password. What is given
		// is the code, the status, and the names of the fields it refused.
		$fields = is_array( $refusal ) && ! empty( $refusal['data']['params'] ) && is_array( $refusal['data']['params'] ) ? $refusal['data']['params'] : array();
		// A list of names (the fields that are missing) or a map keyed by name (the fields refused).
		$names = blueworx_mcp_is_list( $fields ) ? array_values( array_filter( $fields, 'is_string' ) ) : array_keys( $fields );
		$names = blueworx_mcp_site_known_fields( $names, $request, $query, $body );
		$named = ! empty( $names ) ? ' Fields it did not accept: ' . implode( ', ', $names ) . '.' : '';
		$why   = array(
			400 => 'It did not accept the request.',
			401 => 'Not signed in for that.',
			403 => 'Not allowed.',
			404 => 'Not found.',
			405 => 'That method is not allowed there.',
			409 => 'It conflicts with what is already there.',
			422 => 'It did not accept what was sent.',
		);

		return new WP_Error( $code, 'The route refused that (' . $code . ', HTTP ' . $status . '). ' . ( $why[ $status ] ?? 'Read the record, or use list_site_routes, to see what it takes.' ) . $named );
	}

	return array(
		'status'   => $status,
		'data'     => $data,
		'withheld' => $withheld,
		'headers'  => method_exists( $response, 'get_headers' ) ? (array) $response->get_headers() : array(),
	);
}

/**
 * A field's name, cut down to plain characters, or an empty string.
 *
 * @param mixed $name Field name.
 * @return string
 */
function blueworx_mcp_site_field_name( $name ) {
	return substr( (string) preg_replace( '/[^A-Za-z0-9_.\[\]-]/', '', (string) $name ), 0, 60 );
}

/**
 * The names an error gave that are really fields, cut down to plain characters.
 *
 * A plugin can put anything in its error's list of fields, a private value too,
 * so a name is only passed on when the route describes a field by it or the
 * call sent one.
 *
 * @param array           $names   Names the error gave.
 * @param WP_REST_Request $request The request, which WordPress has given the matched route's description.
 * @param array           $query   Query parameters sent.
 * @param array|null      $body    Body fields sent, or null.
 * @return string[]
 */
function blueworx_mcp_site_known_fields( $names, $request, $query, $body ) {
	$route = method_exists( $request, 'get_attributes' ) ? (array) $request->get_attributes() : array();
	$known = array_merge(
		isset( $route['args'] ) && is_array( $route['args'] ) ? array_keys( $route['args'] ) : array(),
		array_keys( (array) $query ),
		is_array( $body ) ? array_keys( $body ) : array()
	);
	$known = array_map( 'strval', $known );
	$found = array();

	foreach ( $names as $name ) {
		if ( is_scalar( $name ) && in_array( (string) $name, $known, true ) ) {
			$found[] = blueworx_mcp_site_field_name( $name );
		}
	}

	return array_values( array_unique( array_filter( $found ) ) );
}

/**
 * The short plain fields of a record, for an answer too large to show whole.
 *
 * @param mixed $data The answer.
 * @return array|null Short scalar fields (and the count, for a list), or null.
 */
function blueworx_mcp_site_brief( $data ) {
	if ( ! is_array( $data ) ) {
		return null;
	}

	if ( blueworx_mcp_is_list( $data ) ) {
		return array( 'items' => count( $data ) );
	}

	$brief = array();

	// What names the record comes first, so it is never cut off.
	foreach ( array( 'id', 'ID', 'slug', 'name', 'status' ) as $key ) {
		if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && ( ! is_string( $data[ $key ] ) || strlen( $data[ $key ] ) <= 200 ) ) {
			$brief[ $key ] = $data[ $key ];
		}
	}

	foreach ( $data as $key => $value ) {
		if ( isset( $brief[ $key ] ) ) {
			continue;
		}

		if ( is_scalar( $value ) && ( ! is_string( $value ) || strlen( $value ) <= 200 ) ) {
			$brief[ $key ] = $value;
		}

		if ( count( $brief ) >= 40 ) {
			break;
		}
	}

	return $brief;
}

/**
 * Reads one record by a plain GET, for the changelog. Never throws.
 *
 * @param string $path Path of the record.
 * @return array|null The record, or null when it cannot be read, or the path is a list of them.
 */
function blueworx_mcp_site_read( $path ) {
	if ( ! blueworx_mcp_site_plain_path( $path ) || '' !== blueworx_mcp_site_blocked_reason( 'GET', $path ) || null !== blueworx_mcp_site_not_administrator() ) {
		return null;
	}

	try {
		$answer = blueworx_mcp_site_dispatch( 'GET', $path );
	} catch ( Throwable $error ) {
		return null;
	}

	if ( is_wp_error( $answer ) || ! is_array( $answer['data'] ) || array() === $answer['data'] ) {
		return null;
	}

	// A list is a collection, not the record a write is about.
	if ( blueworx_mcp_is_list( $answer['data'] ) ) {
		return null;
	}

	return $answer['data'];
}

/**
 * Tool: list the routes this site answers.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function blueworx_mcp_tool_list_site_routes( $args ) {
	$refused = blueworx_mcp_site_not_administrator();

	if ( $refused ) {
		return $refused;
	}

	$server    = rest_get_server();
	$search    = isset( $args['search'] ) && is_scalar( $args['search'] ) ? strtolower( trim( (string) $args['search'] ) ) : '';
	$namespace = isset( $args['namespace'] ) && is_scalar( $args['namespace'] ) ? trim( (string) $args['namespace'], " \t\n\r/" ) : '';

	if ( '' === $search && '' === $namespace ) {
		$groups = array();

		foreach ( $server->get_namespaces() as $name ) {
			$groups[] = array(
				'namespace' => (string) $name,
				'routes'    => count( $server->get_routes( (string) $name ) ),
			);
		}

		return array(
			'namespaces' => $groups,
			'note'       => 'Give a namespace and/or search words to list the routes in it.',
		);
	}

	$found = array();

	foreach ( $server->get_routes( $namespace ) as $route => $handlers ) {
		$path = blueworx_mcp_site_route_label( (string) $route );

		if ( '/' === $path || ( '' !== $search && false === strpos( strtolower( $path ), $search ) ) ) {
			continue;
		}

		$methods = array();

		foreach ( (array) $handlers as $handler ) {
			foreach ( array_keys( (array) ( $handler['methods'] ?? array() ) ) as $method ) {
				$methods[ (string) $method ] = true;
			}
		}

		foreach ( array_keys( $methods ) as $method ) {
			// A placeholder stands for any one value, so a real-looking one is tried.
			if ( '' !== blueworx_mcp_site_blocked_reason( $method, preg_replace( '/\{[^}]+\}/', '1', $path ) ) ) {
				continue;
			}

			$found[] = array(
				'method' => $method,
				'path'   => $path,
			);
		}
	}

	$total = count( $found );

	return array(
		'routes'    => array_slice( $found, 0, BLUEWORX_MCP_SITE_MAX_ROUTES ),
		'total'     => $total,
		'truncated' => $total > BLUEWORX_MCP_SITE_MAX_ROUTES,
		'note'      => 'Call one with site_request, filling in each {placeholder}. Read a record with GET before changing it.',
	);
}

/**
 * Tool: call any route of the site as the connected administrator.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function blueworx_mcp_tool_site_request( $args ) {
	$refused = blueworx_mcp_site_not_administrator();

	if ( $refused ) {
		return $refused;
	}

	$method = strtoupper( trim( (string) ( $args['method'] ?? '' ) ) );

	if ( ! in_array( $method, blueworx_mcp_site_methods(), true ) ) {
		return new WP_Error( 'invalid_method', 'Use one of ' . implode( ', ', blueworx_mcp_site_methods() ) . '.' );
	}

	$path = isset( $args['path'] ) && is_string( $args['path'] ) ? trim( $args['path'] ) : '';

	if ( ! blueworx_mcp_site_plain_path( $path ) ) {
		return new WP_Error( 'invalid_path', 'Give the route starting with "/", with any placeholder filled in and nothing after a "?", e.g. "/wp/v2/settings". list_site_routes shows them.' );
	}

	$closed = blueworx_mcp_site_blocked_reason( $method, $path );

	if ( '' !== $closed ) {
		return new WP_Error( 'blocked_route', $closed );
	}

	$query = $args['query'] ?? array();

	if ( ! is_array( $query ) ) {
		return new WP_Error( 'invalid_query', 'query must be an object of parameters.' );
	}

	$body = array_key_exists( 'body', $args ) ? $args['body'] : null;

	if ( null !== $body && ! is_array( $body ) ) {
		return new WP_Error( 'invalid_body', 'body must be a JSON object.' );
	}

	// "_embed" makes WordPress fetch other records on its own, which would get
	// round the closed routes, so it is not offered.
	if ( isset( $query['_embed'] ) || ( is_array( $body ) && isset( $body['_embed'] ) ) ) {
		return new WP_Error( 'embed_not_offered', '"_embed" is not offered. Read the linked record with its own call.' );
	}

	// A change always answers with the whole record, so the changelog keeps it:
	// "_fields" is for reading.
	if ( 'GET' !== $method ) {
		unset( $query['_fields'] );

		if ( is_array( $body ) ) {
			unset( $body['_fields'] );
		}
	}

	// WordPress lets a value in the query or body take the place of one from the
	// path, which would change one record while the changelog named another.
	$taken = array_intersect( blueworx_mcp_site_path_params( $path ), array_map( 'strtolower', array_map( 'strval', array_merge( array_keys( $query ), is_array( $body ) ? array_keys( $body ) : array() ) ) ) );

	if ( ! empty( $taken ) ) {
		return new WP_Error( 'conflicting_parameter', 'The path already gives "' . implode( '", "', $taken ) . '", so it cannot be sent in the query or body too. Put it in the path only.' );
	}

	// Saving an autosave makes one, or overwrites the one already there, and
	// only the autosaves there beforehand can tell the changelog which.
	$autosave = 'POST' === $method && 1 === preg_match( '#/autosaves/?$#i', $path );
	$earlier  = $autosave ? blueworx_mcp_site_autosave_ids( $path ) : null;

	$answer = blueworx_mcp_site_dispatch( $method, $path, $query, $body );

	if ( is_wp_error( $answer ) ) {
		return $answer;
	}

	$data = blueworx_mcp_surecart_scrub( $answer['data'] );
	$out  = array(
		'method' => $method,
		'path'   => $path,
		'status' => $answer['status'],
	);

	foreach ( $answer['headers'] as $name => $value ) {
		if ( 'x-wp-total' === strtolower( (string) $name ) ) {
			$out['total'] = (int) $value;
		} elseif ( 'x-wp-totalpages' === strtolower( (string) $name ) ) {
			$out['total_pages'] = (int) $value;
		}
	}

	$size = strlen( (string) wp_json_encode( $data ) );

	if ( ! empty( $answer['withheld'] ) ) {
		$out['data']     = null;
		$out['withheld'] = true;
		$out['note']     = 'A filter on the site stopped the answer from being shown, so it is left out. The request itself went through; read the record to check it.';
	} elseif ( $size > BLUEWORX_MCP_SITE_MAX_ANSWER ) {
		// What identifies the record is kept (its id and the other short plain
		// fields), so a large new page is still named in the changelog.
		$out['data']      = blueworx_mcp_site_brief( $data );
		$out['truncated'] = true;
		$out['note']      = 'The answer is too large to show (' . $size . ' bytes)' . ( 'GET' === $method ? '. Ask for less: a smaller per_page, a page number, or "_fields" to name the fields wanted.' : ', but the request went through.' );
	} else {
		$out['data'] = $data;
	}

	if ( 'GET' !== $method ) {
		$out['_log'] = array( 'called', 'Site ' . $method . ' ' . $path );

		if ( $autosave ) {
			$out['_log'][] = blueworx_mcp_site_autosave_kind( $path, $earlier, $answer['data'] );
		}
	}

	return $out;
}

/**
 * The ids of the autosaves a record has now, or null when they cannot be read.
 *
 * @param string $path The record's autosaves route, e.g. "/wp/v2/posts/12/autosaves".
 * @return string[]|null Ids, compared with blueworx_mcp_site_autosave_key().
 */
function blueworx_mcp_site_autosave_ids( $path ) {
	$answer = blueworx_mcp_site_dispatch( 'GET', $path );

	if ( is_wp_error( $answer ) || ! is_array( $answer['data'] ) || ! blueworx_mcp_is_list( $answer['data'] ) ) {
		return null;
	}

	$ids = array();

	foreach ( $answer['data'] as $item ) {
		if ( is_array( $item ) && isset( $item['id'] ) && is_scalar( $item['id'] ) ) {
			$ids[] = blueworx_mcp_site_autosave_key( $item['id'] );
		}
	}

	return $ids;
}

/**
 * An id as it is compared: a template's "theme//slug" and "theme/slug" are one.
 *
 * @param mixed $id Id.
 * @return string
 */
function blueworx_mcp_site_autosave_key( $id ) {
	return strtolower( str_replace( '//', '/', (string) $id ) );
}

/**
 * What saving an autosave did, for the changelog.
 *
 * "edit" when it overwrote an autosave that was there, or saved the record
 * itself (WordPress saves a draft straight into the draft for its own author,
 * and answers with the draft); "add" when it made a new autosave; "other" when
 * that cannot be told.
 *
 * @param string        $path    The autosaves route that was called.
 * @param string[]|null $earlier The autosaves there before, or null when they could not be read.
 * @param mixed         $data    What the route answered.
 * @return string add, edit or other.
 */
function blueworx_mcp_site_autosave_kind( $path, $earlier, $data ) {
	if ( ! is_array( $data ) || ! isset( $data['id'] ) || ! is_scalar( $data['id'] ) || '' === (string) $data['id'] ) {
		return 'other';
	}

	$id     = '/' . blueworx_mcp_site_autosave_key( $data['id'] );
	$record = blueworx_mcp_site_autosave_key( (string) preg_replace( '#/autosaves/?$#i', '', $path ) );

	if ( substr( $record, -strlen( $id ) ) === $id ) {
		return 'edit';
	}

	if ( null === $earlier ) {
		return 'other';
	}

	return in_array( substr( $id, 1 ), $earlier, true ) ? 'edit' : 'add';
}
