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
			'nested'   => array( 'access_token' => 'abc', 'note' => 'fine' ),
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
check( 'without cutting a letter in half', mb_check_encoding( $big['_start'], 'UTF-8' ), true );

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

check( 'a failed content call says what it was about', blueworx_mcp_changelog_target_from_args( 'update_content', array( 'type' => 'page', 'id' => 12 ) ), 'page #12' );
check( 'a failed Forge request says what it was about', blueworx_mcp_changelog_target_from_args( 'forge_request', array( 'method' => 'delete', 'path' => '/work-items/wi_1' ) ), 'Forge DELETE /work-items/wi_1' );

finish();
