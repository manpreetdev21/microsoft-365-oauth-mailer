<?php
/**
 * Removes everything this plugin created, and nothing else.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete this plugin's options and transients for the current site.
 *
 * @return void
 */
function m365om_uninstall_site(): void {
	global $wpdb;

	$options = array(
		'm365om_settings',
		'm365om_access_token',
		'm365om_refresh_token',
		'm365om_token_expires',
		'm365om_account',
		'm365om_auth_error',
		'm365om_log',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Plugin transients: OAuth state values and one-shot admin notices.
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_m365om_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_m365om_' ) . '%'
		)
	);

	foreach ( (array) $names as $name ) {
		if ( str_starts_with( $name, '_transient_timeout_' ) ) {
			continue;
		}

		delete_transient( substr( $name, strlen( '_transient_' ) ) );
	}
}

if ( is_multisite() ) {
	$m365om_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $m365om_site_ids as $m365om_site_id ) {
		switch_to_blog( (int) $m365om_site_id );
		m365om_uninstall_site();
		restore_current_blog();
	}

	unset( $m365om_site_ids, $m365om_site_id );
} else {
	m365om_uninstall_site();
}
