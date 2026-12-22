<?php
/**
 * Uninstall: remove BlueWorx support access, BlueWorx: External, and their
 * feature options.
 *
 * The support account itself must not survive uninstall, so that part requires
 * includes/support-access.php to reuse its existing removal routine rather than
 * reimplementing it here. Invited external accounts are treated differently —
 * see the comment beside their cleanup below.
 *
 * The retired client roles are not handled here: the 1.45.0 migration in
 * includes/upgrade.php clears them on upgrade, well before any uninstall.
 *
 * On a network every site has its own settings, roles and support window, so
 * the per-site part runs on each site in turn. User meta is shared by the whole
 * network and is cleared once, after every site is done.
 *
 * @package BlueWorxLabs
 */

// Only run from WordPress's uninstall flow.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// BlueWorx Support Access: blueworx_support_remove_account() is required from
// includes/support-access.php rather than reimplemented here because it
// already knows the account's login and how to tear it down safely, and the
// account itself (not just a role definition) must not survive uninstall.
// blueworx_delete_owned_account() comes from the same file, and
// blueworx_for_each_site() from includes/site-helpers.php. Requiring it is safe in this context: at the top level it only
// defines constants and functions and registers hooks that never fire during
// uninstall (no admin_init, init or REST request is in flight), so nothing it
// references executes here except the functions called explicitly below.
//
// Not when the BlueWorx theme is the active theme: it has already loaded its
// own copy of these functions, and loading this one too stops PHP with
// "cannot redeclare", so the delete fails. The theme's copy does the same job.
if ( ! function_exists( 'blueworx_support_remove_account' ) ) {
	require_once __DIR__ . '/includes/support-access.php';
}

require_once __DIR__ . '/includes/site-helpers.php';

// A site on the BlueWorx theme still uses every setting and account below, so
// deleting the old plugin after moving to the theme leaves that site alone.
$blueworx_theme_in_use = false;

blueworx_for_each_site(
	function () use ( &$blueworx_theme_in_use ) {
		if ( blueworx_labs_theme_takes_over() ) {
			$blueworx_theme_in_use = true;
			return;
		}

		blueworx_uninstall_site();
	},
	true
);

// The per-user meta the invitations wrote. User meta belongs to the whole
// network rather than to one site, so this runs once, not per site, and not
// at all while a site on the theme may still have guest viewers.
if ( ! $blueworx_theme_in_use ) {
	delete_metadata( 'user', 0, '_blueworx_external_invited_by', '', true );
	delete_metadata( 'user', 0, '_blueworx_external_invited_at', '', true );
	delete_metadata( 'user', 0, '_blueworx_external_expires_at', '', true );
	delete_metadata( 'user', 0, '_blueworx_external_note', '', true );
	delete_metadata( 'user', 0, '_blueworx_external_last_seen', '', true );
}

/**
 * Removes the Klaviyo connection's settings, queue and memory.
 *
 * The one wildcard here: queued jobs and per-subscription memory are named by a
 * hash, so there is no list to work from. The prefix is this feature's alone.
 *
 * @return void
 */
function blueworx_uninstall_klaviyo() {
	global $wpdb;

	wp_clear_scheduled_hook( 'blueworx_klaviyo_tick' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall; a family of rows no API can list.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'blueworx_klaviyo_' ) . '%' ) );

	delete_option( 'blueworx_feature_klaviyo' );
}

/**
 * Removes the plugin's settings, role and accounts from the current site.
 *
 * Run once on a single site, and once on every site of a network.
 *
 * @return void
 */
function blueworx_uninstall_site() {
	delete_option( 'blueworx_translate_languages' );
	delete_option( 'blueworx_translate_position' );
	delete_option( 'blueworx_translate_label' );
	delete_option( 'blueworx_translate_exclusions' );
	delete_option( 'blueworx_translate_display' );
	delete_option( 'blueworx_translate_audience' );
	delete_option( 'blueworx_translate_roles' );
	delete_option( 'blueworx_translate_admin_only' );

	delete_option( 'blueworx_tracking_gtm' );
	delete_option( 'blueworx_tracking_ga' );
	delete_option( 'blueworx_tracking_meta' );

	blueworx_uninstall_klaviyo();

	// The email log: its table, its clear-out and its switches.
	global $wpdb;
	wp_clear_scheduled_hook( 'blueworx_email_log_prune' );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}blueworx_email_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall; the table name is built from the prefix.
	delete_option( 'blueworx_email_log_schema' );
	delete_option( 'blueworx_feature_email_log' );
	delete_option( 'blueworx_feature_email_sender' );
	delete_option( 'blueworx_feature_security_headers' );

	// BlueWorx Support Access: the managed account, the role, and every option
	// the feature created. On a network the account is shared, and is deleted
	// outright on the last site that still has it.
	blueworx_support_remove_account();

	delete_option( 'blueworx_support_key_hash' );
	delete_option( 'blueworx_support_access_until' );
	delete_option( 'blueworx_support_data_until' );
	delete_option( 'blueworx_support_log' );

	// Not deleted: the per-IP throttle transient (blueworx_support_fail_<md5(ip)>).
	// It is keyed by hashed caller address, not by a name this file can enumerate,
	// so removing it would require a wildcard query against wp_options — exactly
	// the kind of broad delete this file avoids elsewhere. Any stale transient
	// expires on its own within BLUEWORX_SUPPORT_LOCKOUT (900) seconds, and it
	// blocks nothing once the key hash above is gone, so leaving it is safe.

	// BlueWorx: External — remove the feature option and the role definition.
	// The role slug is written as a literal rather than via
	// includes/external-access.php's functions: the plugin is not loaded during
	// uninstall, so they do not exist here (the same reason
	// blueworx_support_remove_account() above is required in explicitly rather
	// than referenced by name alone).
	//
	// On a single site the invited accounts are already gone by the time this
	// runs, and that is deliberate. WordPress always deactivates a plugin before
	// it uninstalls it, and blueworx_external_on_deactivate() deletes every
	// invited account on the way out: an external account is
	// administrator-shaped, and the only thing making it read-only is this
	// plugin's own request-layer block. Left standing with the plugin off, it
	// would be a working administrator login. So the accounts go with the code
	// that narrows them, and what is left to clear here is the role definition
	// and the switch.
	//
	// A network is the exception. The plugin can be deleted there while still
	// switched on for individual sites, which never get that deactivation, so
	// any viewer still on this site is deleted here instead.
	if ( is_multisite() ) {
		$viewers = get_users(
			array(
				'role'   => 'blueworx_external',
				'fields' => 'ID',
			)
		);

		foreach ( (array) $viewers as $viewer_id ) {
			blueworx_delete_owned_account( $viewer_id );
		}
	}

	delete_option( 'blueworx_feature_external_access' );

	remove_role( 'blueworx_external' );

	// Connect Claude: every client registration, connection and log entry, and
	// the switch. The one-time codes are transients that expire within minutes.
	delete_option( 'blueworx_feature_mcp' );
	delete_option( 'blueworx_mcp_clients' );
	delete_option( 'blueworx_mcp_grants' );
	delete_option( 'blueworx_mcp_last_used' );
	delete_option( 'blueworx_mcp_revoked_at' );
	delete_option( 'blueworx_mcp_log' );
	delete_option( 'blueworx_mcp_changelog_schema' );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}blueworx_mcp_changelog" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall; the table name is built from the prefix.

	// Bot control: the three switches and their settings. The per-visitor counters
	// are transients keyed by a hash of the address, so they cannot be listed;
	// they expire within the day on their own.
	delete_option( 'blueworx_feature_probe_block' );
	delete_option( 'blueworx_feature_missing_page_limit' );
	delete_option( 'blueworx_feature_crawler_rules' );
	delete_option( 'blueworx_probe_status' );
	delete_option( 'blueworx_missing_page_limit' );
	delete_option( 'blueworx_missing_page_pause' );
	delete_option( 'blueworx_missing_page_paused_until' );

	// Speed defaults: the switches, settings, log, sample and weekly events.
	foreach ( array( 'guest_page_cache', 'guest_cart_checks', 'surerank_link_checks', 'crawl_delay', 'weekly_cleanup', 'slow_log', 'speed_report' ) as $blueworx_speed_key ) {
		delete_option( 'blueworx_feature_' . $blueworx_speed_key );
	}

	delete_option( 'blueworx_slow_threshold' );
	delete_option( 'blueworx_slow_log' );
	delete_option( 'blueworx_speed_sample' );
	delete_option( 'blueworx_speed_report_to' );
	delete_option( 'blueworx_speed_report_last' );
	delete_option( 'blueworx_cleanup_last' );
	wp_clear_scheduled_hook( 'blueworx_weekly_cleanup' );
	wp_clear_scheduled_hook( 'blueworx_weekly_cleanup_more' );
	wp_clear_scheduled_hook( 'blueworx_weekly_speed_report' );

	// Google speed checks and the collector: switches, settings, results and events.
	foreach ( array( 'blueworx_feature_pagespeed', 'blueworx_feature_pagespeed_hub', 'blueworx_psi_threshold', 'blueworx_psi_pages', 'blueworx_psi_api_key', 'blueworx_psi_hub_url', 'blueworx_psi_hub_site_key', 'blueworx_psi_hub_key_hash', 'blueworx_psi_history', 'blueworx_psi_run', 'blueworx_psi_sent', 'blueworx_psi_digest_last' ) as $blueworx_psi_option ) {
		delete_option( $blueworx_psi_option );
	}

	// Each collected site's report is an option of its own, named from a fixed start.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'blueworx_psi_site_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall; the table name is core's own.

	wp_clear_scheduled_hook( 'blueworx_weekly_pagespeed' );
	wp_clear_scheduled_hook( 'blueworx_pagespeed_step' );
	wp_clear_scheduled_hook( 'blueworx_weekly_pagespeed_digest' );
}
