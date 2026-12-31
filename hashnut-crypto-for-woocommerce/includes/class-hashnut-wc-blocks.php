<?php
/**
 * Cart/Checkout blocks integration.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the HashNut payment method with the block checkout.
 */
final class HashNut_WC_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name (matches the gateway id).
	 *
	 * @var string
	 */
	protected $name = 'hashnut_crypto';

	/**
	 * Load settings.
	 */
	public function initialize() {
		$this->settings = HashNut_WC_Plugin::settings();
	}

	/**
	 * Shown when enabled; Woo also hides it when the gateway's is_available() says no.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled' );
	}

	/**
	 * Script for the checkout block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'hashnut-wc-blocks',
			HASHNUT_WC_URL . 'assets/js/hashnut-wc-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			HASHNUT_WC_VERSION,
			true
		);
		wp_set_script_translations( 'hashnut-wc-blocks', 'hashnut-crypto-for-woocommerce', HASHNUT_WC_DIR . 'languages' );
		return array( 'hashnut-wc-blocks' );
	}

	/**
	 * Data for the script (title, description, rate for the USD estimate).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$currency = get_woocommerce_currency();
		$q        = HashNut_WC_Rates::quote( $currency );
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway  = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
		return array(
			'title'       => $this->get_setting( 'title' ) ? $this->get_setting( 'title' ) : HashNut_WC_Plugin::default_title(),
			'description' => $this->get_setting( 'description' ),
			'icon'        => $gateway && $gateway->icon ? $gateway->icon : HASHNUT_WC_URL . 'assets/images/hashnut.svg',
			'currency'    => $currency,
			'rate'        => $q['ok'] ? (float) $q['rate'] : 0,
			'rateLabel'   => $q['ok'] && 'USD' !== $currency ? HashNut_WC_Rates::rate_label( $q['rate'], $currency ) : '',
			'supports'    => $gateway ? array_values( array_filter( $gateway->supports, array( $gateway, 'supports' ) ) ) : array( 'products' ),
		);
	}
}
