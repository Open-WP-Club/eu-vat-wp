<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes its
 * settings and data, unless "Keep data when the plugin is deleted" is ticked
 * in its settings. On multisite every site is cleaned up.
 *
 * VAT numbers saved on orders stay: they belong to the order records.
 *
 * @package WP_EU_VAT
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the plugin's data from the current site.
 */
function eu_vat_uninstall_site() {
	global $wpdb;

	if ( 'yes' === get_option( 'eu_vat_keep_data' ) ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'eu_vat_' ) . '%' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_vat_validation_' ) . '%', $wpdb->esc_like( '_transient_timeout_vat_validation_' ) . '%' ) );

	delete_option( 'eu_vat_keep_data' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $eu_vat_site_id ) {
		switch_to_blog( $eu_vat_site_id );
		eu_vat_uninstall_site();
		restore_current_blog();
	}
} else {
	eu_vat_uninstall_site();
}
