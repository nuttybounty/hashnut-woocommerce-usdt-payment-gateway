<?php
/**
 * Uninstall: remove settings and caches, under the current names and the names 0.3.6 and earlier used
 * (HashNut_WC_Legacy). Order data (notes, HashNut ids) is kept.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-hashnut-wc-legacy.php';

delete_option( 'woocommerce_hashnut_crypto_settings' );
foreach ( HashNut_WC_Legacy::all_option_names() as $hashnut_wc_name ) {
	delete_option( $hashnut_wc_name );
}

global $wpdb;
foreach ( array( 'hashnut_wc_', HashNut_WC_Legacy::PREFIX ) as $hashnut_wc_prefix ) {
	// Last good rate for every currency the store used (0.3.6 and earlier only removed NGN and USD).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
	$hashnut_wc_rates = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $hashnut_wc_prefix . 'last_rate_' ) . '%' ) );
	foreach ( $hashnut_wc_rates as $hashnut_wc_name ) {
		delete_option( $hashnut_wc_name );
	}
	foreach ( HashNut_WC_Legacy::TRANSIENTS as $hashnut_wc_t ) {
		delete_transient( $hashnut_wc_prefix . $hashnut_wc_t );
	}
	foreach ( HashNut_WC_Legacy::TRANSIENT_PREFIXES as $hashnut_wc_p ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$hashnut_wc_found = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . $hashnut_wc_prefix . $hashnut_wc_p ) . '%' ) );
		foreach ( $hashnut_wc_found as $hashnut_wc_row ) {
			delete_transient( substr( (string) $hashnut_wc_row, strlen( '_transient_' ) ) );
		}
	}
	foreach ( array( 'ngn', 'usd' ) as $hashnut_wc_c ) {
		delete_transient( $hashnut_wc_prefix . 'rate_' . $hashnut_wc_c );
		delete_transient( $hashnut_wc_prefix . 'hn_rate_' . $hashnut_wc_c );
	}
}
wp_clear_scheduled_hook( 'hashnut_wc_sync_pending' );
wp_clear_scheduled_hook( HashNut_WC_Legacy::CRON_HOOK );
