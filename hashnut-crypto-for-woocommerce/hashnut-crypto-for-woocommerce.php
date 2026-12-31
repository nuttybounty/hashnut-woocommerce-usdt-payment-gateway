<?php
/**
 * Plugin Name:          HashNut Crypto for WooCommerce
 * Plugin URI:           https://hashnut.com
 * Description:          Accept stablecoin payments (such as USDT and USDC) in WooCommerce through HashNut, a non-custodial crypto payments service. Buyers pay on the HashNut payment page, using the currencies and networks you enable in HashNut, and orders update automatically.
 * Version:              0.3.7
 * Requires at least:    6.3
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               HashNut
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          hashnut-crypto-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.4
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

/*
 * HashNut Crypto for WooCommerce is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

defined( 'ABSPATH' ) || exit;

define( 'HASHNUT_WC_VERSION', '0.3.7' );
define( 'HASHNUT_WC_FILE', __FILE__ );
define( 'HASHNUT_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'HASHNUT_WC_URL', plugin_dir_url( __FILE__ ) );

/**
 * Declare compatibility with HPOS (custom order tables) and the Cart/Checkout blocks.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded (WooCommerce must be active).
 */
function hashnut_wc_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'HashNut Crypto for WooCommerce needs WooCommerce to be installed and active.', 'hashnut-crypto-for-woocommerce' ) . '</p></div>';
			}
		);
		return;
	}

	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-time.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-legacy.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-plugin.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-api.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-rates.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-gateway.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-order-sync.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-webhook.php';
	require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-cron.php';

	HashNut_WC_Plugin::init();
}
add_action( 'plugins_loaded', 'hashnut_wc_init', 11 );

/**
 * Deactivation: stop the background order check. (It is scheduled again on the next page load after activation.)
 */
function hashnut_wc_deactivate() {
	wp_clear_scheduled_hook( 'hashnut_wc_sync_pending' );
}
register_deactivation_hook( __FILE__, 'hashnut_wc_deactivate' );

/**
 * Activation: tell HashNut which version is installed on the next admin page load (0.3.4, APPS-WOO-VER).
 * The plugin's classes aren't loaded yet during activation, so only a flag is set here.
 */
function hashnut_wc_activate() {
	update_option( 'hashnut_wc_announce', 'activate', false );
}
register_activation_hook( __FILE__, 'hashnut_wc_activate' );

/**
 * "Settings" link on the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function hashnut_wc_action_links( $links ) {
	$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=hashnut_crypto' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'hashnut-crypto-for-woocommerce' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'hashnut_wc_action_links' );
