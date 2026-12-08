<?php
/**
 * BlueWorx: Connect Claude — the changelog.
 *
 * A permanent record of every change made through the MCP connection: who
 * (the administrator who approved the connection), which session (one
 * connection is one session — each approval makes a new one), when, what it
 * changed (the record before and after), and whether it worked. Reads are not
 * recorded, or the record would be nothing but reads. A change that was
 * refused or failed is recorded too, with the reason.
 *
 * The short "Recent changes" list on the Connect Claude screen stays as it is;
 * this is the complete record, in a table of its own, with a screen that lists
 * it newest first and filters by person and by session.
 *
 * Writing a record never changes what a tool does: if the record cannot be
 * written, the tool's answer is still returned as it was.
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rows per page on the changelog screen.
 */
const BLUEWORX_MCP_CHANGELOG_PER_PAGE = 25;

/**
 * The option that records which table version this site has.
 */
const BLUEWORX_MCP_CHANGELOG_SCHEMA_OPTION = 'blueworx_mcp_changelog_schema';

/**
 * The table's current shape. Bump when the columns change.
 */
const BLUEWORX_MCP_CHANGELOG_SCHEMA = '1';

/**
 * The most bytes kept for one before or after snapshot.
 */
const BLUEWORX_MCP_CHANGELOG_MAX_SNAPSHOT = 400000;

/**
 * The changelog table's name, with this site's prefix.
 *
 * @return string
 */
function blueworx_mcp_changelog_table() {
	global $wpdb;

	return $wpdb->prefix . 'blueworx_mcp_changelog';
}

/**
 * Creates or updates the changelog table.
 *
 * @return void
 */
function blueworx_mcp_changelog_install() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = blueworx_mcp_changelog_table();
	$charset = $wpdb->get_charset_collate();

	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_name varchar(250) NOT NULL DEFAULT '',
			session_id varchar(40) NOT NULL DEFAULT '',
			client_name varchar(200) NOT NULL DEFAULT '',
			tool varchar(60) NOT NULL DEFAULT '',
			kind varchar(10) NOT NULL DEFAULT 'other',
			action varchar(60) NOT NULL DEFAULT '',
			target text NOT NULL,
			outcome varchar(10) NOT NULL DEFAULT 'worked',
			message text NOT NULL,
			before_data longtext NULL,
			after_data longtext NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY user_id (user_id),
			KEY session_id (session_id)
		) {$charset};"
	);

	update_option( BLUEWORX_MCP_CHANGELOG_SCHEMA_OPTION, BLUEWORX_MCP_CHANGELOG_SCHEMA );
}

/**
 * Whether the table exists, checked once per request.
 *
 * @return bool
 */
function blueworx_mcp_changelog_table_exists() {
	global $wpdb;

	static $exists = null;

	if ( null === $exists ) {
		$table  = blueworx_mcp_changelog_table();
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	return $exists;
}

/**
 * Makes sure the table is there before a write.
 *
 * @return void
 */
function blueworx_mcp_changelog_ensure_table() {
	if ( ! blueworx_mcp_changelog_table_exists() || BLUEWORX_MCP_CHANGELOG_SCHEMA !== get_option( BLUEWORX_MCP_CHANGELOG_SCHEMA_OPTION ) ) {
		blueworx_mcp_changelog_install();
	}
}

/**
 * The tools that change something, and so are recorded.
 *
 * @return array kind (add, edit, delete) and the plain verb, keyed by tool.
 */
function blueworx_mcp_changelog_tools() {
	return array(
		'create_content'   => array( 'add', 'created' ),
		'update_content'   => array( 'edit', 'updated' ),
		'trash_content'    => array( 'delete', 'moved to bin' ),
		'create_term'      => array( 'add', 'created' ),
		'create_task'      => array( 'add', 'created' ),
		'update_task'      => array( 'edit', 'updated' ),
		'add_task_comment' => array( 'add', 'commented on' ),
		'forge_request'    => array( 'other', 'called' ),
		'site_request'     => array( 'other', 'called' ),
	);
}

/**
 * Whether one call to a tool is a change that must be recorded.
 *
 * @param string $name Tool name.
 * @param array  $args Arguments.
 * @return bool
 */
function blueworx_mcp_changelog_tracks( $name, $args ) {
	if ( ! isset( blueworx_mcp_changelog_tools()[ $name ] ) ) {
		return false;
	}

	// forge_request and site_request read too; only their writes are changes.
	if ( 'forge_request' === $name || 'site_request' === $name ) {
		return 'GET' !== strtoupper( trim( (string) ( $args['method'] ?? '' ) ) );
	}

	return true;
}

/**
 * Works out the kind of change: add, edit, delete or other.
 *
 * @param string $name Tool name.
 * @param array  $args Arguments.
 * @param string $told The kind the tool itself worked out from what happened
 *                     (site_request does, for an autosave), or empty.
 * @return string
 */
function blueworx_mcp_changelog_kind( $name, $args, $told = '' ) {
	if ( in_array( $told, array( 'add', 'edit', 'delete', 'other' ), true ) ) {
		return $told;
	}

	if ( 'forge_request' === $name ) {
		$kinds = array(
			'POST'   => 'add',
			'PUT'    => 'edit',
			'PATCH'  => 'edit',
			'DELETE' => 'delete',
		);

		return $kinds[ strtoupper( trim( (string) ( $args['method'] ?? '' ) ) ) ] ?? 'other';
	}

	if ( 'site_request' === $name ) {
		return blueworx_mcp_changelog_site_kind( strtoupper( trim( (string) ( $args['method'] ?? '' ) ) ), trim( (string) ( $args['path'] ?? '' ) ) );
	}

	return blueworx_mcp_changelog_tools()[ $name ][0] ?? 'other';
}

/**
 * Works out the kind of change a site_request made.
 *
 * PUT and PATCH edit and DELETE deletes. A POST is an add, except where it is
 * plainly aimed at one record (WordPress edits with POST) or at a settings
 * route that has only one record: that is an edit. A POST to an action on a
 * record (".../orders/<id>/cancel") is neither, so it is "other".
 *
 * @param string $method Upper-case HTTP method.
 * @param string $path   Path as given.
 * @return string add, edit, delete or other.
 */
function blueworx_mcp_changelog_site_kind( $method, $path ) {
	$kinds = array(
		'PUT'    => 'edit',
		'PATCH'  => 'edit',
		'DELETE' => 'delete',
	);

	if ( isset( $kinds[ $method ] ) ) {
		return $kinds[ $method ];
	}

	if ( 'POST' !== $method ) {
		return 'other';
	}

	// POST to a record's autosaves saves an autosave: it makes one, or
	// overwrites the one already there, and the path cannot say which, so here
	// it is neither an add nor an edit. site_request works out which from what
	// happened, and says so.
	if ( 1 === preg_match( '#/autosaves$#i', rtrim( $path, '/' ) ) ) {
		return 'other';
	}

	// A block template or template part is named "theme//slug", and WordPress
	// takes "theme/slug" for it too; POST to one edits it.
	if ( 1 === preg_match( '#^/wp/v2/(templates|template-parts)/[^/]#i', $path ) ) {
		return 'edit';
	}

	$segments = array_values( array_filter( explode( '/', strtolower( $path ) ), 'strlen' ) );
	$last     = (string) end( $segments );
	$is_id    = function ( $segment ) {
		return 1 === preg_match( '/^(\d+|[a-f0-9-]{16,})$/', $segment );
	};

	if ( $is_id( $last ) || 1 === preg_match( '/(^|[-_])(settings?|protocol)$/', $last ) ) {
		return 'edit';
	}

	// An id earlier in the path, with something after it, is an action on that record.
	foreach ( array_slice( $segments, 0, -1 ) as $segment ) {
		if ( $is_id( $segment ) ) {
			return 'other';
		}
	}

	return 'add';
}

/**
 * Hides anything that looks like a secret before it is stored.
 *
 * The record shows what changed on the site, never a password or key that
 * happened to be in a request body.
 *
 * @param mixed $data Anything.
 * @return mixed The same shape, with secret values replaced.
 */
function blueworx_mcp_changelog_redact( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}

	foreach ( $data as $key => $value ) {
		if ( is_string( $key ) && preg_match( '/pass(word|wd)?|secret|token|authori[sz]ation|api[_-]?key|credential|private[_-]?key/i', $key ) ) {
			$data[ $key ] = '[hidden]';
		} else {
			$data[ $key ] = blueworx_mcp_changelog_redact( $value );
		}
	}

	return $data;
}

/**
 * Cuts text to at most this many bytes without splitting a character.
 *
 * Written without mbstring, which not every host has.
 *
 * @param string $text  Text.
 * @param int    $bytes Most bytes to keep.
 * @return string
 */
function blueworx_mcp_changelog_cut( $text, $bytes ) {
	$text = (string) $text;

	if ( strlen( $text ) <= $bytes ) {
		return $text;
	}

	$cut = substr( $text, 0, $bytes );

	// A character is at most four bytes, so at most three are cut through.
	$tries = 4;

	while ( $tries > 0 && '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
		$cut = substr( $cut, 0, -1 );
		--$tries;
	}

	return $cut;
}

/**
 * Turns a snapshot into text for the table, or null for none.
 *
 * @param mixed $data Snapshot.
 * @return string|null JSON, shortened if it is very large.
 */
function blueworx_mcp_changelog_encode( $data ) {
	if ( null === $data ) {
		return null;
	}

	$json = wp_json_encode( blueworx_mcp_changelog_redact( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

	if ( ! is_string( $json ) ) {
		return null;
	}

	if ( strlen( $json ) > BLUEWORX_MCP_CHANGELOG_MAX_SNAPSHOT ) {
		return wp_json_encode(
			array(
				'_shortened' => true,
				'_start'     => blueworx_mcp_changelog_cut( $json, BLUEWORX_MCP_CHANGELOG_MAX_SNAPSHOT ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	return $json;
}

/**
 * Reads the record a change is about, as it is right now.
 *
 * Taken just before a change (for "before") and just after it (for "after").
 * Returns null where there is nothing to read — a new item has no "before" —
 * or where reading it fails; the record is still written without it.
 *
 * @param string     $name   Tool name.
 * @param array      $args   Tool arguments.
 * @param array|null $result The tool's answer, once it has one.
 * @param bool       $after  Whether this is the "after" read, for a call that failed and so has no answer.
 * @return array|null Snapshot.
 */
function blueworx_mcp_changelog_snapshot( $name, $args, $result = null, $after = false ) {
	$after = $after || null !== $result;

	try {
		switch ( $name ) {
			case 'create_content':
			case 'update_content':
			case 'trash_content':
				$type = blueworx_mcp_resolve_type( $args );
				$id   = null !== $result ? absint( $result['id'] ?? 0 ) : absint( $args['id'] ?? 0 );

				if ( is_wp_error( $type ) || ! $id ) {
					return null;
				}

				$item = blueworx_mcp_rest( 'GET', $type['route'] . '/' . $id, array( 'context' => 'edit' ) );

				return is_wp_error( $item ) ? null : blueworx_mcp_shape_item( $item, true );

			case 'create_task':
			case 'update_task':
				// Forge trims the ID it is given, so the same is done here.
				$id = trim( null !== $result ? (string) ( $result['id'] ?? '' ) : (string) ( $args['id'] ?? '' ) );
				$id = 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ? $id : '';

				// The task as Forge reports it, the whole view (its gate answers
				// too), the same on both sides. What Forge reports is what it
				// saved: nothing the caller merely asked for is copied in.
				$task = blueworx_mcp_changelog_forge_record( '' === $id ? '' : '/work-items/' . $id );

				// The names of the changes Forge confirmed, from the tool's own
				// answer.
				$saved = null !== $result && 'update_task' === $name && ! empty( $result['changed'] ) && is_array( $result['changed'] ) ? $result['changed'] : null;

				return blueworx_mcp_changelog_forge_after( $task, $saved );

			case 'site_request':
				return blueworx_mcp_changelog_site_snapshot( $args, $result, $after );

			case 'forge_request':
				$record = blueworx_mcp_changelog_forge_record_path( $args );

				if ( '' !== $record ) {
					// The record the write is about, read again the same way
					// on both sides, so an unchanged field never looks removed.
					$data  = blueworx_mcp_changelog_forge_record( $record );
					$saved = null;

					// A write to something under the record (a comment, an
					// answer) may not show in the record itself, so what Forge
					// answered with is written down beside it. A write to the
					// record itself is already in it.
					if ( null !== $result && isset( $result['data'] ) && trim( (string) ( $args['path'] ?? '' ) ) !== $record ) {
						$saved = $result['data'];
					}

					// Not stored twice: an answer that is the very task just read
					// (a status move returns it) adds nothing.
					if ( is_array( $saved ) && is_array( $data ) && isset( $saved['item']['id'], $data['item']['id'] ) && $saved['item']['id'] === $data['item']['id'] ) {
						$saved = null;
					}

					return blueworx_mcp_changelog_forge_after( $data, $saved );
				}

				// A route that does not name a record (a new one is made): the
				// answer is the record.
				if ( null !== $result && isset( $result['data'] ) && is_array( $result['data'] ) ) {
					return $result['data'];
				}

				return null;
		}
	} catch ( Throwable $error ) {
		return null;
	}

	// create_term, add_task_comment: the answer is the record.
	if ( null !== $result ) {
		unset( $result['_log'] );

		return $result;
	}

	return null;
}

/**
 * Reads the record a site_request is about, as it is right now.
 *
 * The record is whatever a plain GET of the same path gives (a product, the
 * site's settings). Where that is a list, or cannot be read, the write is not
 * about one existing record, so there is no "before"; and the "after" is the
 * answer the route gave (a new record, a deleted one's last state).
 *
 * @param array      $args   site_request arguments.
 * @param array|null $result The tool's answer, once it has one.
 * @param bool       $after  Whether this is the "after" read.
 * @return array|null
 */
function blueworx_mcp_changelog_site_snapshot( $args, $result, $after ) {
	$path   = isset( $args['path'] ) && is_string( $args['path'] ) ? trim( $args['path'] ) : '';
	$method = strtoupper( trim( (string) ( $args['method'] ?? '' ) ) );

	if ( ! blueworx_mcp_site_plain_path( $path ) || '' !== blueworx_mcp_site_blocked_reason( $method, $path ) ) {
		return null;
	}

	$record = blueworx_mcp_site_read( $path );

	if ( ! $after || null !== $record ) {
		return $record;
	}

	// The record is gone or was never a single record: what the route said.
	if ( null !== $result && isset( $result['data'] ) && is_array( $result['data'] ) ) {
		return $result['data'];
	}

	return null;
}

/**
 * Whether a path is one forge_request would take, by the same rules.
 *
 * Starts with "/", holds only the characters Forge's routes use, does not climb
 * with "..", and does not spell the namespace out again.
 *
 * @param string $path Path.
 * @return bool
 */
function blueworx_mcp_changelog_plain_path( $path ) {
	$namespace = defined( 'BLUEWORX_MCP_FORGE_NAMESPACE' ) ? BLUEWORX_MCP_FORGE_NAMESPACE : 'blueworx-forge/v1';

	return '' !== $path
		&& '/' === $path[0]
		&& 1 === preg_match( '#^[A-Za-z0-9_./-]+$#', $path )
		&& 1 !== preg_match( '#(^|/)\.\.?(/|$)#', $path )
		&& 0 !== strpos( $path, '/' . strtok( $namespace, '/' ) . '/' );
}

/**
 * Finds the record a Forge write is about, from the path it was given.
 *
 * A path under a work item is about that work item, however deep it goes (a
 * confirmation, an answer, a move). Any other record is the path itself, for a
 * PUT, PATCH or DELETE. Only a plain path is accepted; anything stranger is
 * left for forge_request's own checks to refuse.
 *
 * @param array $args forge_request arguments.
 * @return string Path of the record, or an empty string.
 */
function blueworx_mcp_changelog_forge_record_path( $args ) {
	$method = strtoupper( trim( (string) ( $args['method'] ?? '' ) ) );
	$path   = trim( (string) ( $args['path'] ?? '' ) );

	if ( 1 !== preg_match( '#^/[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $path ) || ! blueworx_mcp_changelog_plain_path( $path ) || blueworx_mcp_forge_route_blocked( $path ) ) {
		return '';
	}

	if ( 1 === preg_match( '#^/work-items/([A-Za-z0-9_-]+)(/|$)#', $path, $found ) ) {
		return '/work-items/' . $found[1];
	}

	return in_array( $method, array( 'PUT', 'PATCH', 'DELETE' ), true ) ? $path : '';
}

/**
 * Builds the "after" for a Forge record, with what Forge confirmed it saved.
 *
 * When the record cannot be read again, what Forge confirmed is still kept, and
 * the snapshot says the read failed, so the fields are not shown as removed.
 *
 * @param array|null $record The record as read, or null.
 * @param mixed      $saved  What Forge confirmed it saved, or null.
 * @return array|null
 */
function blueworx_mcp_changelog_forge_after( $record, $saved ) {
	if ( null === $record ) {
		return null === $saved ? null : array(
			'_read_failed' => true,
			'_saved'       => $saved,
		);
	}

	if ( null !== $saved ) {
		$record['_saved'] = $saved;
	}

	return $record;
}

/**
 * Reads one Forge record, or null if it cannot be read.
 *
 * @param string $path Path of the record, such as /work-items/wi_1.
 * @return array|null The record as Forge gives it, whole.
 */
function blueworx_mcp_changelog_forge_record( $path ) {
	if ( '' === $path || ! blueworx_mcp_forge_active() ) {
		return null;
	}

	$data = blueworx_mcp_forge_request( 'GET', $path );

	if ( is_wp_error( $data ) || ! is_array( $data ) ) {
		return null;
	}

	return $data;
}

/**
 * Says what a call was about, for a call that failed before it gave an answer.
 *
 * @param string $name Tool name.
 * @param array  $args Tool arguments.
 * @return string
 */
function blueworx_mcp_changelog_target_from_args( $name, $args ) {
	$parts = array();

	if ( 'forge_request' === $name ) {
		$path = trim( (string) ( $args['path'] ?? '' ) );

		// A path Forge would refuse may carry anything, such as a key in a
		// query string, so only a plain one is written down.
		if ( ! blueworx_mcp_changelog_plain_path( $path ) ) {
			$path = '(path refused)';
		}

		return 'Forge ' . strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $args['method'] ?? '' ) ) ) . ' ' . $path;
	}

	if ( 'site_request' === $name ) {
		$path = trim( (string) ( $args['path'] ?? '' ) );

		// A path that is refused may carry anything, such as a key in a query
		// string, so only a plain one is written down.
		if ( ! blueworx_mcp_site_plain_path( $path ) ) {
			$path = '(path refused)';
		}

		return 'Site ' . strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $args['method'] ?? '' ) ) ) . ' ' . $path;
	}

	foreach ( array( 'type', 'taxonomy' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ) {
			$parts[] = (string) $args[ $key ];
		}
	}

	foreach ( array( 'id', 'name', 'title', 'task_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ) {
			$parts[] = ( 'id' === $key || 'task_id' === $key ? '#' : '' ) . (string) $args[ $key ];
			break;
		}
	}

	return implode( ' ', $parts );
}

/**
 * Writes one record. Never throws and never changes the tool's answer.
 *
 * @param array $row {
 *     The record.
 *
 *     @type array       $grant   The grant the call was made under, with 'grant_id'.
 *     @type string      $tool    Tool name.
 *     @type array       $args    Tool arguments.
 *     @type string      $outcome 'worked' or 'failed'.
 *     @type string      $message Why it failed, or empty.
 *     @type string      $target  What it was done to.
 *     @type string      $kind    The kind of change, where the tool worked it out (optional).
 *     @type string      $action  Plain verb, e.g. "updated".
 *     @type array|null  $before  Record before.
 *     @type array|null  $after   Record after.
 * }
 * @return void
 */
function blueworx_mcp_changelog_record( $row ) {
	global $wpdb;

	// A database problem here must never print into the tool's JSON answer, so
	// the database's own error display is switched off for the write and put
	// back as it was.
	$suppressed = $wpdb->suppress_errors( true );
	$showing    = $wpdb->hide_errors();

	try {
		blueworx_mcp_changelog_ensure_table();

		$grant   = (array) $row['grant'];
		$user_id = (int) ( $grant['user_id'] ?? 0 );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		$tool    = (string) $row['tool'];

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			blueworx_mcp_changelog_table(),
			array(
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'user_id'     => $user_id,
				'user_name'   => $user ? blueworx_mcp_changelog_cut( $user->display_name, 250 ) : '',
				'session_id'  => blueworx_mcp_changelog_cut( $grant['grant_id'] ?? '', 40 ),
				'client_name' => blueworx_mcp_changelog_cut( $grant['client_name'] ?? '', 200 ),
				'tool'        => blueworx_mcp_changelog_cut( $tool, 60 ),
				'kind'        => blueworx_mcp_changelog_kind( $tool, (array) $row['args'], (string) ( $row['kind'] ?? '' ) ),
				'action'      => blueworx_mcp_changelog_cut( $row['action'], 60 ),
				'target'      => blueworx_mcp_changelog_cut( $row['target'], 2000 ),
				'outcome'     => 'failed' === $row['outcome'] ? 'failed' : 'worked',
				'message'     => blueworx_mcp_changelog_cut( $row['message'], 2000 ),
				'before_data' => blueworx_mcp_changelog_encode( $row['before'] ),
				'after_data'  => blueworx_mcp_changelog_encode( $row['after'] ),
			)
		);
	} catch ( Throwable $error ) {
		unset( $error );
	}

	$wpdb->suppress_errors( $suppressed );

	if ( $showing ) {
		$wpdb->show_errors();
	}
}

/**
 * Splits a snapshot into what changed, for showing.
 *
 * When both sides are records, only the fields whose value differs are kept,
 * so a one-word edit to a long page shows as one field, not the whole page.
 *
 * @param array|null $before Record before.
 * @param array|null $after  Record after.
 * @return array array( before, after ), each an array or null.
 */
function blueworx_mcp_changelog_changed_only( $before, $after ) {
	// An "after" that could not be read again says only what Forge confirmed;
	// comparing it with the full "before" would show every field as removed.
	if ( is_array( $after ) && ! empty( $after['_read_failed'] ) ) {
		return array( null, $after );
	}

	if ( ! is_array( $before ) || ! is_array( $after ) ) {
		return array( $before, $after );
	}

	$keys = array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) );
	$old  = array();
	$new  = array();

	foreach ( $keys as $key ) {
		$was = $before[ $key ] ?? null;
		$is  = $after[ $key ] ?? null;

		if ( $was !== $is ) {
			if ( array_key_exists( $key, $before ) ) {
				$old[ $key ] = $was;
			}

			if ( array_key_exists( $key, $after ) ) {
				$new[ $key ] = $is;
			}
		}
	}

	return array( $old, $new );
}

/**
 * The filters on the current request, cleaned.
 *
 * @return array user, session, outcome, page.
 */
function blueworx_mcp_changelog_filters() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters on a GET screen; nothing is changed.
	$outcome = isset( $_GET['outcome'] ) ? sanitize_key( wp_unslash( $_GET['outcome'] ) ) : '';

	return array(
		'user'    => isset( $_GET['cl_user'] ) ? absint( $_GET['cl_user'] ) : 0,
		'session' => isset( $_GET['cl_session'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_GET['cl_session'] ) ) ) : '',
		'outcome' => in_array( $outcome, array( 'worked', 'failed' ), true ) ? $outcome : '',
		'page'    => isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1,
	);
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}

/**
 * Reads one page of records, newest first.
 *
 * @param array $filters From blueworx_mcp_changelog_filters().
 * @return array rows and total.
 */
function blueworx_mcp_changelog_query( $filters ) {
	global $wpdb;

	if ( ! blueworx_mcp_changelog_table_exists() ) {
		return array(
			'rows'  => array(),
			'total' => 0,
		);
	}

	$table = blueworx_mcp_changelog_table();
	$where = array( '1=1' );

	if ( $filters['user'] > 0 ) {
		$where[] = $wpdb->prepare( 'user_id = %d', $filters['user'] );
	}

	if ( '' !== $filters['session'] ) {
		$where[] = $wpdb->prepare( 'session_id = %s', $filters['session'] );
	}

	if ( '' !== $filters['outcome'] ) {
		$where[] = $wpdb->prepare( 'outcome = %s', $filters['outcome'] );
	}

	$sql    = implode( ' AND ', $where );
	$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$sql}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each clause above is prepared.
	$offset = ( max( 1, (int) $filters['page'] ) - 1 ) * BLUEWORX_MCP_CHANGELOG_PER_PAGE;

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT * FROM {$table} WHERE {$sql} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each clause above is prepared.
			BLUEWORX_MCP_CHANGELOG_PER_PAGE,
			$offset
		),
		ARRAY_A
	);

	return array(
		'rows'  => is_array( $rows ) ? $rows : array(),
		'total' => $total,
	);
}

/**
 * The people and the sessions that have made changes, for the filters.
 *
 * @return array users (id => name) and sessions (id => label).
 */
function blueworx_mcp_changelog_filter_choices() {
	global $wpdb;

	$out = array(
		'users'    => array(),
		'sessions' => array(),
	);

	if ( ! blueworx_mcp_changelog_table_exists() ) {
		return $out;
	}

	$table = blueworx_mcp_changelog_table();

	$users = $wpdb->get_results( "SELECT user_id, MAX(user_name) AS user_name FROM {$table} GROUP BY user_id ORDER BY user_name ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built from the prefix.

	foreach ( (array) $users as $user ) {
		$name = blueworx_mcp_user_name( (int) $user['user_id'] );

		if ( __( 'Deleted user', 'blueworx-labs-wordpress' ) === $name && '' !== $user['user_name'] ) {
			$name = $user['user_name'];
		}

		$out['users'][ (int) $user['user_id'] ] = $name;
	}

	$sessions = $wpdb->get_results( "SELECT session_id, MAX(client_name) AS client_name, MIN(created_at) AS first_at, MAX(user_name) AS user_name FROM {$table} GROUP BY session_id ORDER BY first_at DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built from the prefix.

	foreach ( (array) $sessions as $session ) {
		$first = strtotime( $session['first_at'] . ' UTC' );

		$out['sessions'][ $session['session_id'] ] = sprintf(
			/* translators: 1: app name, 2: person, 3: date and time the session first made a change, 4: short session ID. */
			__( '%1$s · %2$s · from %3$s · %4$s', 'blueworx-labs-wordpress' ),
			'' !== $session['client_name'] ? $session['client_name'] : __( 'Unknown app', 'blueworx-labs-wordpress' ),
			'' !== $session['user_name'] ? $session['user_name'] : __( 'Unknown person', 'blueworx-labs-wordpress' ),
			blueworx_local_date( (int) $first, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			substr( (string) $session['session_id'], 0, 6 )
		);
	}

	return $out;
}

/**
 * Renders the changelog screen.
 *
 * @return void
 */
function blueworx_render_mcp_changelog_page() {
	$filters = blueworx_mcp_changelog_filters();
	$result  = blueworx_mcp_changelog_query( $filters );
	$choices = blueworx_mcp_changelog_filter_choices();
	$on      = blueworx_feature_enabled( 'mcp' );
	$rows    = $result['rows'];
	$total   = (int) $result['total'];
	$active  = $filters['user'] > 0 || '' !== $filters['session'] || '' !== $filters['outcome'];

	blueworx_open_admin_page(
		array(
			'title'   => __( 'Claude changelog', 'blueworx-labs-wordpress' ),
			'lede'    => __( 'Every add, edit and delete made through the Claude connection: who made it, in which session, when, what it changed and whether it worked.', 'blueworx-labs-wordpress' ),
			'actions' => blueworx_ds_button(
				array(
					'label'   => __( 'Connect Claude', 'blueworx-labs-wordpress' ),
					'href'    => admin_url( 'admin.php?page=blueworx-mcp' ),
					'variant' => 'secondary',
					'size'    => 'sm',
				)
			),
		)
	);

	if ( ! $on ) {
		echo wp_kses(
			blueworx_ds_notice(
				array(
					'tone'  => 'info',
					'title' => __( 'Connect Claude is switched off', 'blueworx-labs-wordpress' ),
					'text'  => __( 'Nothing new is recorded while it is off. What was recorded before is still shown below.', 'blueworx-labs-wordpress' ),
				)
			),
			blueworx_ds_allowed_html()
		);
	}

	echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles">';
	echo '<p class="bw-card__eyebrow">' . esc_html__( 'Newest first', 'blueworx-labs-wordpress' ) . '</p>';
	echo '<h2 class="bw-card__title">' . esc_html__( 'Changes', 'blueworx-labs-wordpress' ) . '</h2>';
	echo '</div></div>';

	// The filter bar.
	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="bw-toolbar" data-testid="bw-mcp-changelog-filters">';
	echo '<input type="hidden" name="page" value="blueworx-mcp-changelog" />';

	echo '<div class="bw-toolbar__group">';
	echo '<label class="screen-reader-text" for="bw-mcp-changelog-user">' . esc_html__( 'Person', 'blueworx-labs-wordpress' ) . '</label>';
	echo blueworx_ds_select( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The design system helper escapes everything it emits.
		array(
			'name'     => 'cl_user',
			'id'       => 'bw-mcp-changelog-user',
			'selected' => (string) $filters['user'],
			'options'  => array( '0' => __( 'Everyone', 'blueworx-labs-wordpress' ) ) + array_map( 'strval', $choices['users'] ),
		)
	);
	echo '</div>';

	echo '<div class="bw-toolbar__group">';
	echo '<label class="screen-reader-text" for="bw-mcp-changelog-session">' . esc_html__( 'Session', 'blueworx-labs-wordpress' ) . '</label>';
	echo blueworx_ds_select( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The design system helper escapes everything it emits.
		array(
			'name'     => 'cl_session',
			'id'       => 'bw-mcp-changelog-session',
			'selected' => $filters['session'],
			'options'  => array( '' => __( 'Every session', 'blueworx-labs-wordpress' ) ) + $choices['sessions'],
		)
	);
	echo '</div>';

	echo '<div class="bw-toolbar__group">';
	echo '<label class="screen-reader-text" for="bw-mcp-changelog-outcome">' . esc_html__( 'Result', 'blueworx-labs-wordpress' ) . '</label>';
	echo blueworx_ds_select( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The design system helper escapes everything it emits.
		array(
			'name'     => 'outcome',
			'id'       => 'bw-mcp-changelog-outcome',
			'selected' => $filters['outcome'],
			'options'  => array(
				''       => __( 'Worked and failed', 'blueworx-labs-wordpress' ),
				'worked' => __( 'Worked', 'blueworx-labs-wordpress' ),
				'failed' => __( 'Failed', 'blueworx-labs-wordpress' ),
			),
		)
	);
	echo '</div>';

	echo '<div class="bw-toolbar__group">';
	echo blueworx_ds_button( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The design system helper escapes everything it emits.
		array(
			'label' => __( 'Filter', 'blueworx-labs-wordpress' ),
			'type'  => 'submit',
			'size'  => 'sm',
		)
	);

	if ( $active ) {
		echo blueworx_ds_button( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The design system helper escapes everything it emits.
			array(
				'label'   => __( 'Reset', 'blueworx-labs-wordpress' ),
				'href'    => admin_url( 'admin.php?page=blueworx-mcp-changelog' ),
				'variant' => 'ghost',
				'size'    => 'sm',
			)
		);
	}

	echo '</div></form>';

	if ( empty( $rows ) ) {
		echo '<div class="bw-card__body">';
		echo wp_kses(
			blueworx_ds_empty_state(
				array(
					'icon'  => 'clock',
					'title' => $active
						? __( 'Nothing matches those filters', 'blueworx-labs-wordpress' )
						: __( 'No changes yet', 'blueworx-labs-wordpress' ),
					'text'  => $active
						? __( 'Choose another person or session, or reset the filters.', 'blueworx-labs-wordpress' )
						: __( 'Every add, edit and delete Claude makes from now on is listed here.', 'blueworx-labs-wordpress' ),
				)
			),
			blueworx_ds_allowed_html()
		);
		echo '</div></section>';
		blueworx_close_admin_page();
		return;
	}

	echo '<div style="overflow-x:auto"><table class="bw-table" data-testid="bw-mcp-changelog-table"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'When', 'blueworx-labs-wordpress' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Who', 'blueworx-labs-wordpress' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'What', 'blueworx-labs-wordpress' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Result', 'blueworx-labs-wordpress' ) . '</th>';
	echo '</tr></thead><tbody>';

	foreach ( $rows as $row ) {
		blueworx_mcp_changelog_render_row( $row );
	}

	echo '</tbody></table></div>';

	blueworx_mcp_changelog_render_pager( $filters, $total, count( $rows ) );

	echo '</section>';

	blueworx_close_admin_page();
}

/**
 * Pretty-prints a snapshot for the page, or says there is none.
 *
 * @param array|null $data Snapshot.
 * @return string
 */
function blueworx_mcp_changelog_pretty( $data ) {
	if ( null === $data ) {
		return '—';
	}

	return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
}

/**
 * One row of the table.
 *
 * @param array $row A row from blueworx_mcp_changelog_query().
 * @return void
 */
function blueworx_mcp_changelog_render_row( $row ) {
	$time   = strtotime( $row['created_at'] . ' UTC' );
	$failed = 'failed' === $row['outcome'];
	$name   = blueworx_mcp_user_name( (int) $row['user_id'] );

	if ( __( 'Deleted user', 'blueworx-labs-wordpress' ) === $name && '' !== $row['user_name'] ) {
		$name = $row['user_name'];
	}

	$before = '' !== (string) $row['before_data'] ? json_decode( (string) $row['before_data'], true ) : null;
	$after  = '' !== (string) $row['after_data'] ? json_decode( (string) $row['after_data'], true ) : null;

	list( $before, $after ) = blueworx_mcp_changelog_changed_only( $before, $after );

	echo '<tr data-testid="bw-mcp-changelog-row" data-outcome="' . esc_attr( $row['outcome'] ) . '" data-kind="' . esc_attr( $row['kind'] ) . '" data-session="' . esc_attr( $row['session_id'] ) . '">';

	echo '<td><span class="bw-table__primary">' . esc_html( $time ? blueworx_local_date( $time, 'j M H:i:s' ) : '—' ) . '</span>';
	echo '<span class="bw-table__sub">' . esc_html( $time ? blueworx_local_date( $time, 'Y' ) : '' ) . '</span></td>';

	echo '<td><span class="bw-table__primary">' . esc_html( $name ) . '</span>';
	echo '<span class="bw-table__sub">' . esc_html( ( '' !== $row['client_name'] ? $row['client_name'] : __( 'Unknown app', 'blueworx-labs-wordpress' ) ) . ' · ' . substr( (string) $row['session_id'], 0, 6 ) ) . '</span></td>';

	echo '<td><span class="bw-table__primary">' . esc_html( ucfirst( $row['action'] ) . ( '' !== $row['target'] ? ': ' . $row['target'] : '' ) ) . '</span>';

	if ( null !== $before || null !== $after ) {
		echo '<details class="bw-table__sub"><summary>' . esc_html__( 'Before and after', 'blueworx-labs-wordpress' ) . '</summary>';
		echo '<div><strong>' . esc_html__( 'Before', 'blueworx-labs-wordpress' ) . '</strong>';
		echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:240px;overflow:auto" data-testid="bw-mcp-changelog-before">' . esc_html( blueworx_mcp_changelog_pretty( $before ) ) . '</pre></div>';
		echo '<div><strong>' . esc_html__( 'After', 'blueworx-labs-wordpress' ) . '</strong>';
		echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:240px;overflow:auto" data-testid="bw-mcp-changelog-after">' . esc_html( blueworx_mcp_changelog_pretty( $after ) ) . '</pre></div>';
		echo '</details>';
	}

	echo '</td>';

	echo '<td>';
	echo wp_kses(
		$failed
			? blueworx_ds_badge( __( 'Failed', 'blueworx-labs-wordpress' ), 'danger', true )
			: blueworx_ds_badge( __( 'Worked', 'blueworx-labs-wordpress' ), 'success', true ),
		blueworx_ds_allowed_html()
	);

	if ( $failed && '' !== $row['message'] ) {
		echo '<span class="bw-table__sub">' . esc_html( $row['message'] ) . '</span>';
	}

	echo '</td></tr>';
}

/**
 * The strip under the table: the count and previous/next.
 *
 * @param array $filters From blueworx_mcp_changelog_filters().
 * @param int   $total   Rows matching the filters.
 * @param int   $shown   Rows on this page.
 * @return void
 */
function blueworx_mcp_changelog_render_pager( $filters, $total, $shown ) {
	$page  = max( 1, (int) $filters['page'] );
	$pages = max( 1, (int) ceil( $total / BLUEWORX_MCP_CHANGELOG_PER_PAGE ) );
	$first = ( $page - 1 ) * BLUEWORX_MCP_CHANGELOG_PER_PAGE + 1;

	$url = function ( $to ) use ( $filters ) {
		return add_query_arg(
			array(
				'page'       => 'blueworx-mcp-changelog',
				'cl_user'    => $filters['user'] > 0 ? $filters['user'] : false,
				'cl_session' => '' !== $filters['session'] ? $filters['session'] : false,
				'outcome'    => '' !== $filters['outcome'] ? $filters['outcome'] : false,
				'paged'      => $to > 1 ? $to : false,
			),
			admin_url( 'admin.php' )
		);
	};

	echo '<div class="bw-tablefoot"><span>' . esc_html(
		sprintf(
			/* translators: 1: first row number, 2: last row number, 3: total rows. */
			__( 'Showing %1$s–%2$s of %3$s', 'blueworx-labs-wordpress' ),
			number_format_i18n( $first ),
			number_format_i18n( $first + $shown - 1 ),
			number_format_i18n( $total )
		)
	) . '</span>';

	if ( $pages > 1 ) {
		echo '<nav class="bw-pager" aria-label="' . esc_attr__( 'Pages', 'blueworx-labs-wordpress' ) . '">';
		echo '<span class="bw-pager__of">' . esc_html(
			sprintf(
				/* translators: 1: current page, 2: total pages. */
				__( 'Page %1$s of %2$s', 'blueworx-labs-wordpress' ),
				number_format_i18n( $page ),
				number_format_i18n( $pages )
			)
		) . '</span><span class="bw-pager__btns">';

		if ( $page > 1 ) {
			echo '<a class="bw-pager__btn" href="' . esc_url( $url( $page - 1 ) ) . '">' . esc_html__( 'Previous', 'blueworx-labs-wordpress' ) . '</a>';
		} else {
			echo '<button type="button" class="bw-pager__btn" disabled>' . esc_html__( 'Previous', 'blueworx-labs-wordpress' ) . '</button>';
		}

		if ( $page < $pages ) {
			echo '<a class="bw-pager__btn" href="' . esc_url( $url( $page + 1 ) ) . '">' . esc_html__( 'Next', 'blueworx-labs-wordpress' ) . '</a>';
		} else {
			echo '<button type="button" class="bw-pager__btn" disabled>' . esc_html__( 'Next', 'blueworx-labs-wordpress' ) . '</button>';
		}

		echo '</span></nav>';
	}

	echo '</div>';
}
