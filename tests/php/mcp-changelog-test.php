<?php
/**
 * Connect Claude changelog: which calls are recorded, and how a record is shaped.
 *
 * Reads are never recorded; every add, edit and delete is, including a forge_request
 * that writes. Secrets are hidden, a very large record is shortened, and only the
 * fields that changed are shown. tests/mcp-changelog.spec.js drives the whole thing
 * through a real connection and the admin screen.
 *
 * Run with: php tests/php/mcp-changelog-test.php
 *
 * @package BlueWorxLabs
 */

// The shared WordPress stand-ins.
require __DIR__ . '/stubs.php';

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test stand-in for Forge's own list of routes it will not call; none are blocked here.
function blueworx_mcp_forge_route_blocked( $path ) {
	return false;
}
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

require dirname( __DIR__, 2 ) . '/includes/mcp/changelog.php';

check( 'creating content is recorded', blueworx_mcp_changelog_tracks( 'create_content', array() ), true );
check( 'editing content is recorded', blueworx_mcp_changelog_tracks( 'update_content', array() ), true );
check( 'moving content to the bin is recorded', blueworx_mcp_changelog_tracks( 'trash_content', array() ), true );
check( 'commenting on a task is recorded', blueworx_mcp_changelog_tracks( 'add_task_comment', array() ), true );
check( 'listing content is not recorded', blueworx_mcp_changelog_tracks( 'list_content', array() ), false );
check( 'reading a task is not recorded', blueworx_mcp_changelog_tracks( 'get_task', array() ), false );
check( 'a read through forge_request is not recorded', blueworx_mcp_changelog_tracks( 'forge_request', array( 'method' => 'get' ) ), false );
check( 'a write through forge_request is recorded', blueworx_mcp_changelog_tracks( 'forge_request', array( 'method' => 'PATCH' ) ), true );
check( 'a forge_request with no method is recorded, as a failure', blueworx_mcp_changelog_tracks( 'forge_request', array() ), true );

check( 'create is an add', blueworx_mcp_changelog_kind( 'create_content', array() ), 'add' );
check( 'update is an edit', blueworx_mcp_changelog_kind( 'update_task', array() ), 'edit' );
check( 'trash is a delete', blueworx_mcp_changelog_kind( 'trash_content', array() ), 'delete' );
check( 'forge_request DELETE is a delete', blueworx_mcp_changelog_kind( 'forge_request', array( 'method' => 'delete' ) ), 'delete' );
check( 'forge_request PATCH is an edit', blueworx_mcp_changelog_kind( 'forge_request', array( 'method' => 'PATCH' ) ), 'edit' );
check( 'forge_request POST is an add', blueworx_mcp_changelog_kind( 'forge_request', array( 'method' => 'POST' ) ), 'add' );

$redacted = blueworx_mcp_changelog_redact(
	array(
		'title' => 'Hello',
		'body'  => array(
			'api_key'  => 'sk-123',
			'Password' => 'hunter2',
			'nested'   => array(
				'access_token' => 'abc',
				'note'         => 'fine',
			),
		),
	)
);
check( 'ordinary fields are kept', $redacted['title'], 'Hello' );
check( 'a key is hidden', $redacted['body']['api_key'], '[hidden]' );
check( 'a password is hidden, whatever its case', $redacted['body']['Password'], '[hidden]' );
check( 'a token is hidden deep inside', $redacted['body']['nested']['access_token'], '[hidden]' );
check( 'and what sits beside it is kept', $redacted['body']['nested']['note'], 'fine' );

check( 'nothing stores as null', blueworx_mcp_changelog_encode( null ), null );
check( 'a small record is stored whole', json_decode( blueworx_mcp_changelog_encode( array( 'a' => 1 ) ), true ), array( 'a' => 1 ) );
$big = json_decode( blueworx_mcp_changelog_encode( array( 'content' => str_repeat( 'é', BLUEWORX_MCP_CHANGELOG_MAX_SNAPSHOT ) ) ), true );
check( 'a very large record is shortened and says so', $big['_shortened'] ?? false, true );
check( 'without cutting a letter in half', 1 === preg_match( '//u', $big['_start'] ), true );

list( $old, $new ) = blueworx_mcp_changelog_changed_only(
	array(
		'id'      => 5,
		'title'   => 'Old',
		'content' => 'Same',
	),
	array(
		'id'      => 5,
		'title'   => 'New',
		'content' => 'Same',
	)
);
check( 'only the changed field is shown before', $old, array( 'title' => 'Old' ) );
check( 'and after', $new, array( 'title' => 'New' ) );

list( $old, $new ) = blueworx_mcp_changelog_changed_only( null, array( 'id' => 9 ) );
check( 'a new item has no before', $old, null );
check( 'and shows everything after', $new, array( 'id' => 9 ) );

check(
	'a failed content call says what it was about',
	blueworx_mcp_changelog_target_from_args(
		'update_content',
		array(
			'type' => 'page',
			'id'   => 12,
		)
	),
	'page #12'
);
check(
	'a failed Forge request says what it was about',
	blueworx_mcp_changelog_target_from_args(
		'forge_request',
		array(
			'method' => 'delete',
			'path'   => '/work-items/wi_1',
		)
	),
	'Forge DELETE /work-items/wi_1'
);
check(
	'a refused Forge path is never written down, so a key pasted into it is not kept',
	blueworx_mcp_changelog_target_from_args(
		'forge_request',
		array(
			'method' => 'GET',
			'path'   => '/work-items?api_key=sk-secret',
		)
	),
	'Forge GET (path refused)'
);

check(
	'a write under a work item is about that work item',
	blueworx_mcp_changelog_forge_record_path(
		array(
			'method' => 'post',
			'path'   => '/work-items/wi_9/confirm-client',
		)
	),
	'/work-items/wi_9'
);
check(
	'a PATCH of another record is about that record',
	blueworx_mcp_changelog_forge_record_path(
		array(
			'method' => 'PATCH',
			'path'   => '/people/p_1',
		)
	),
	'/people/p_1'
);
check(
	'a POST that makes something new has no record to read first',
	blueworx_mcp_changelog_forge_record_path(
		array(
			'method' => 'POST',
			'path'   => '/work-items',
		)
	),
	''
);
check(
	'a path with a query string is not read',
	blueworx_mcp_changelog_forge_record_path(
		array(
			'method' => 'PATCH',
			'path'   => '/people/p_1?x=1',
		)
	),
	''
);

check( 'a plain path is accepted', blueworx_mcp_changelog_plain_path( '/work-items/wi_1' ), true );
check( 'short path segments are fine', blueworx_mcp_changelog_plain_path( '/a/b/c1' ), true );
check( 'a dotted name is not a climb', blueworx_mcp_changelog_plain_path( '/files/v1.2' ), true );
check( 'a single dot segment is refused', blueworx_mcp_changelog_plain_path( '/work-items/./x' ), false );
check(
	'a short record path is still read',
	blueworx_mcp_changelog_forge_record_path(
		array(
			'method' => 'PUT',
			'path'   => '/x/y',
		)
	),
	'/x/y'
);
check( 'a path with a query string is not', blueworx_mcp_changelog_plain_path( '/work-items?x=1' ), false );
check( 'a path that climbs is not', blueworx_mcp_changelog_plain_path( '/work-items/../x' ), false );
check( 'a path that spells the namespace again is not', blueworx_mcp_changelog_plain_path( '/blueworx-forge/v1/people' ), false );
check(
	'and is not written down, so nothing pasted into it is kept',
	blueworx_mcp_changelog_target_from_args(
		'forge_request',
		array(
			'method' => 'GET',
			'path'   => '/blueworx-forge/v1/sk-secret',
		)
	),
	'Forge GET (path refused)'
);

$unread = blueworx_mcp_changelog_forge_after( null, array( 'comment' => 'Hi' ) );
check( 'a record that could not be read says so', $unread['_read_failed'], true );
check( 'and keeps what Forge confirmed', $unread['_saved'], array( 'comment' => 'Hi' ) );
check( 'nothing read and nothing confirmed stays nothing', blueworx_mcp_changelog_forge_after( null, null ), null );
check( 'a record read fine is not altered when nothing was confirmed', blueworx_mcp_changelog_forge_after( array( 'id' => 1 ), null ), array( 'id' => 1 ) );

$beside = blueworx_mcp_changelog_forge_after( array( 'id' => 1 ), array( 'x' ) );
check( 'what Forge confirmed sits beside the record', $beside['_saved'], array( 'x' ) );

list( $old, $new ) = blueworx_mcp_changelog_changed_only(
	array(
		'id'    => 1,
		'title' => 'A',
	),
	$unread
);
check( 'an unread after is not compared, so no field looks removed', array( $old, isset( $new['_saved'] ) ), array( null, true ) );

check( 'short text is left alone', blueworx_mcp_changelog_cut( 'abc', 10 ), 'abc' );
check( 'long text is cut to the size', strlen( blueworx_mcp_changelog_cut( str_repeat( 'a', 50 ), 10 ) ), 10 );
$cut = blueworx_mcp_changelog_cut( str_repeat( 'é', 10 ), 5 );
check( 'text is never cut through a letter', array( 1 === preg_match( '//u', $cut ), strlen( $cut ) ), array( true, 4 ) );

finish();
