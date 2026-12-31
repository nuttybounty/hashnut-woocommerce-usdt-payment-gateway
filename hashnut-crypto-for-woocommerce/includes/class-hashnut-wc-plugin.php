<?php
/**
 * Plugin wiring: hooks, settings helpers, logging, admin notices.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Static helpers shared by the gateway, webhook and order sync.
 */
class HashNut_WC_Plugin {

	const GATEWAY_ID = 'hashnut_crypto';

	/**
	 * Register all hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'add_gateway' ) );
		// WooCommerce fires woocommerce_blocks_loaded during plugins_loaded, before we boot (priority 11).
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_blocks_support();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_blocks_support' ) );
		}
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh_rate' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_announce' ) );

		// 0.3.7: options saved by 0.3.6 and earlier move to the new names first, including the old version number, so
		// maybe_upgrade() sees which version the store is updating from. While another request is moving them, wait for it.
		if ( HashNut_WC_Legacy::maybe_migrate() ) {
			self::maybe_upgrade();
		}
		HashNut_WC_Webhook::init();
		HashNut_WC_Order_Sync::init();
		HashNut_WC_Cron::init();
	}

	/**
	 * One-time settings migration when the plugin is updated by uploading a new zip (no activation hook runs then).
	 *
	 * 0.2.0: the currency, networks and payment window now come from HashNut. Saved title/description that are
	 * still the old 0.1.x defaults (which said "USDT") switch to the new defaults; text the merchant changed is kept.
	 * The old "Payment window" setting is removed.
	 */
	public static function maybe_upgrade() {
		$from = (string) get_option( 'hashnut_wc_version', '' );
		if ( version_compare( $from, HASHNUT_WC_VERSION, '>=' ) ) {
			return;
		}
		$key   = 'woocommerce_' . self::GATEWAY_ID . '_settings';
		$saved = get_option( $key, null );
		if ( is_array( $saved ) && version_compare( $from ? $from : '0', '0.2.0', '<' ) ) {
			$same = function ( $value, $old ) {
				$norm = function ( $s ) {
					return trim( str_replace( array( '’', '&#8217;', '&rsquo;' ), "'", html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) ) );
				};
				return $norm( $value ) === $norm( $old );
			};
			if ( isset( $saved['title'] ) && $same( $saved['title'], 'Pay with USDT (crypto)' ) ) {
				$saved['title'] = self::default_title();
			}
			if ( isset( $saved['description'] ) && $same( $saved['description'], 'You’ll pay in USDT on the secure HashNut payment page and can choose your network there.' ) ) {
				$saved['description'] = self::default_description();
			}
			unset( $saved['order_expiry'] );
			update_option( $key, $saved );
		}
		// 0.3.1: the popup is gone (every checkout redirects to the HashNut page); drop the old setting.
		$saved = get_option( $key, null );
		if ( is_array( $saved ) && array_key_exists( 'checkout_display', $saved ) ) {
			unset( $saved['checkout_display'] );
			update_option( $key, $saved );
		}
		// 0.3.1 (WOO-WH-ALARM): start counting "no webhooks" from now. Orders created before this version don't count,
		// so updating from 0.2.0 / 0.3.0 doesn't raise a false alarm.
		if ( ! get_option( 'hashnut_wc_webhook_since' ) ) {
			update_option( 'hashnut_wc_webhook_since', time(), false );
		}
		// Cached "no webhooks" answers: 0.3.0's (counted orders from before the update) and our own from an earlier install
		// (downgrade and update again). Work it out fresh.
		delete_transient( 'hashnut_wc_webhooks_missing' );
		delete_transient( HashNut_WC_Cron::MISSING_KEY );
		HashNut_WC_Rates::clear_cache(); // Rates cached by the old version have a different shape.
		if ( version_compare( $from ? $from : '0', '0.3.3', '<' ) ) {
			// 0.3.3: the rate is now the Nigerian market rate. A "last good rate" saved by an older version is the
			// international price (about 9% lower) — drop it, so it is never mistaken for a jump or used as the last known rate.
			$last = get_option( 'hashnut_wc_last_rate_ngn' );
			if ( is_array( $last ) && ! preg_match( '/quidax|luno|wise/', isset( $last['source_id'] ) ? (string) $last['source_id'] : '' ) ) {
				delete_option( 'hashnut_wc_last_rate_ngn' );
			}
			// The merchant may have added an adjustment to make up for the international price. Never change it for them;
			// show a one-time hint on the settings page instead.
			$saved = get_option( $key, null );
			if ( is_array( $saved ) && isset( $saved['rate_adjustment'] ) && abs( (float) $saved['rate_adjustment'] ) > 1e-9 ) {
				update_option( 'hashnut_wc_adjust_hint', 1, false );
			}
		}
		// 0.3.4: check in with HashNut on the next admin page load, so the Apps page shows the new version right away.
		update_option( 'hashnut_wc_announce', 'update', false );
		update_option( 'hashnut_wc_version', HASHNUT_WC_VERSION );
	}

	/**
	 * After activation or an update: check in with HashNut once (admin pages only, so shoppers never wait for it).
	 *
	 * @return void
	 */
	public static function maybe_announce() {
		if ( ! get_option( 'hashnut_wc_announce' ) ) {
			return;
		}
		delete_option( 'hashnut_wc_announce' );
		self::announce();
	}

	/**
	 * Check in with HashNut with every key that's configured (Sandbox and Production), so both environments know
	 * this store and its plugin version. Errors are ignored.
	 *
	 * @return void
	 */
	public static function announce() {
		foreach ( array( 'sandbox', 'production' ) as $mode ) {
			$api = self::api( $mode );
			if ( $api ) {
				$api->ping();
			}
		}
	}

	/**
	 * Default checkout title. Generic on purpose: the currencies are chosen in HashNut, not here.
	 *
	 * @return string
	 */
	public static function default_title() {
		return __( 'Pay with crypto (stablecoins)', 'hashnut-crypto-for-woocommerce' );
	}

	/**
	 * Default checkout description.
	 *
	 * @return string
	 */
	public static function default_description() {
		return __( 'You’ll pay on the secure HashNut page and choose the currency and network there.', 'hashnut-crypto-for-woocommerce' );
	}

	/**
	 * Link into the HashNut dashboard (e.g. "/settings/payments").
	 *
	 * @param string $path Path starting with "/".
	 * @return string
	 */
	public static function dashboard_url( $path ) {
		$base = (string) apply_filters( 'hashnut_wc_dashboard_url', 'https://business.hashnut.com' );
		return untrailingslashit( $base ) . $path;
	}

	/**
	 * Add the gateway to WooCommerce.
	 *
	 * @param array $gateways Gateway class names.
	 * @return array
	 */
	public static function add_gateway( $gateways ) {
		$gateways[] = 'HashNut_WC_Gateway';
		return $gateways;
	}

	/**
	 * Register the block-checkout integration.
	 */
	public static function register_blocks_support() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once HASHNUT_WC_DIR . 'includes/class-hashnut-wc-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new HashNut_WC_Blocks() );
			}
		);
	}

	/**
	 * Saved gateway settings merged with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'enabled'                   => 'no',
			'title'                     => '',
			'description'               => '',
			'mode'                      => 'sandbox',
			'sandbox_api_key'           => '',
			'production_api_key'        => '',
			'sandbox_webhook_secret'    => '',
			'production_webhook_secret' => '',
			'api_base_url'              => 'https://api.hashnut.com/lite',
			'rate_mode'                 => 'auto',
			'rate_adjustment'           => '0',
			'fallback_rate'             => '',
			'debug'                     => 'no',
		);
		$saved    = get_option( 'woocommerce_' . self::GATEWAY_ID . '_settings', array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function setting( $key ) {
		$s = self::settings();
		return isset( $s[ $key ] ) ? (string) $s[ $key ] : '';
	}

	/**
	 * Read one of our order meta values (0.3.7). Orders from 0.3.6 and earlier carry the old key (HashNut_WC_Legacy): use
	 * the new key when it exists on the order, else the old one. "Exists", not "has a value", so a value cleared under the
	 * new key stays cleared. Values are written under the new key only.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   New meta key ("_hashnut_wc_…").
	 * @return mixed '' when neither key exists.
	 */
	public static function meta( $order, $key ) {
		if ( $order->meta_exists( $key ) ) {
			return $order->get_meta( $key );
		}
		$old = HashNut_WC_Legacy::old_name( $key );
		if ( '' !== $old && $order->meta_exists( $old ) ) {
			return $order->get_meta( $old );
		}
		return '';
	}

	/**
	 * A list kept in order meta (note keys, webhook event ids, transaction hashes): old and new lists together, old first,
	 * so an order started before the update doesn't get a note twice or take a repeated webhook for a new one.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   New meta key.
	 * @return array
	 */
	public static function meta_list( $order, $key ) {
		$out = array();
		foreach ( array( HashNut_WC_Legacy::old_name( $key ), $key ) as $k ) {
			$v = '' !== $k ? $order->get_meta( $k ) : '';
			if ( is_array( $v ) ) {
				$out = array_merge( $out, array_values( $v ) );
			}
		}
		return array_values( array_unique( $out, SORT_REGULAR ) );
	}

	/**
	 * Values of a meta key stored as one row per value (the HashNut order ids of an order), old and new rows together.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   New meta key.
	 * @return array
	 */
	public static function meta_rows( $order, $key ) {
		$out = array();
		foreach ( array( HashNut_WC_Legacy::old_name( $key ), $key ) as $k ) {
			if ( '' === $k ) {
				continue;
			}
			foreach ( $order->get_meta( $k, false ) as $m ) {
				$out[] = $m->value;
			}
		}
		return $out;
	}

	/**
	 * Active mode: "sandbox" or "production".
	 *
	 * @return string
	 */
	public static function mode() {
		return 'production' === self::setting( 'mode' ) ? 'production' : 'sandbox';
	}

	/**
	 * API client for a mode (defaults to the active mode).
	 *
	 * @param string|null $mode Mode.
	 * @return HashNut_WC_API|null Null when no key is configured.
	 */
	public static function api( $mode = null ) {
		$mode = $mode ? $mode : self::mode();
		$key  = trim( self::setting( $mode . '_api_key' ) );
		if ( '' === $key ) {
			return null;
		}
		return new HashNut_WC_API( self::setting( 'api_base_url' ), $key );
	}

	/**
	 * Webhook signing secrets that are configured, keyed by mode.
	 *
	 * @return array
	 */
	public static function webhook_secrets() {
		$out = array();
		foreach ( array( 'sandbox', 'production' ) as $m ) {
			$s = trim( self::setting( $m . '_webhook_secret' ) );
			if ( '' !== $s ) {
				$out[ $m ] = $s;
			}
		}
		return $out;
	}

	/**
	 * URL HashNut should send webhooks to.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return rest_url( 'hashnut-crypto/v1/webhook' );
	}

	/**
	 * Log a message. Debug/info messages only when debug logging is on; errors always.
	 * Never pass API keys or secrets here.
	 *
	 * @param string $message Message.
	 * @param string $level   WC log level.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( 'error' !== $level && 'warning' !== $level && 'yes' !== self::setting( 'debug' ) ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'hashnut-crypto' ) );
		}
	}

	/**
	 * Is the store currency one HashNut can price (NGN with a rate, or USD 1:1)?
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function currency_supported( $currency ) {
		return HashNut_WC_Rates::is_supported( $currency );
	}

	/**
	 * Admin notices when the gateway is enabled but can't work.
	 */
	public static function admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'yes' !== self::setting( 'enabled' ) ) {
			return;
		}
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID );
		self::other_gateways_notice();
		$problems = array();
		$currency = get_woocommerce_currency();
		if ( HashNut_WC_Rates::is_denied( $currency ) ) {
			$problems[] = HashNut_WC_Rates::denied_text( $currency ) . ' ' . __( 'It is hidden at checkout.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( ! self::currency_supported( $currency ) ) {
			/* translators: %s: store currency code. */
			$problems[] = sprintf( __( 'Your store currency is %s. HashNut has no exchange rate for it, so it is hidden at checkout (supported currencies: business.hashnut.com/docs/woocommerce).', 'hashnut-crypto-for-woocommerce' ), $currency );
		}
		if ( '' === trim( self::setting( self::mode() . '_api_key' ) ) ) {
			$problems[] = 'production' === self::mode()
				? __( 'Add your Production secret key (sk_live_…).', 'hashnut-crypto-for-woocommerce' )
				: __( 'Add your Sandbox secret key (sk_test_…).', 'hashnut-crypto-for-woocommerce' );
		}
		if ( '' === trim( self::setting( self::mode() . '_webhook_secret' ) ) ) {
			$problems[] = __( 'Add the webhook signing secret so orders update automatically.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( HashNut_WC_Cron::webhooks_missing() ) {
			$problems[] = __( 'No webhooks from HashNut in the last 24 hours, although you had orders. Check the webhook URL and signing secret in HashNut → Developers → Webhooks. Until then, orders are checked every 5 minutes.', 'hashnut-crypto-for-woocommerce' );
		}
		self::rate_notices( $currency, $settings_url );
		if ( ! $problems ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HashNut Crypto:', 'hashnut-crypto-for-woocommerce' ) . '</strong> ';
		echo esc_html( implode( ' ', $problems ) );
		echo ' <a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Open HashNut Crypto settings', 'hashnut-crypto-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Exchange-rate notices (0.3.1): no usable rate (HashNut hidden, red), fallback rate used in the last 24 hours, or
	 * sources that disagree (3–10%: lowest used).
	 *
	 * @param string $currency     Store currency.
	 * @param string $settings_url Settings link.
	 */
	private static function rate_notices( $currency, $settings_url ) {
		if ( ! self::currency_supported( $currency ) || 'USD' === strtoupper( $currency ) || ! self::api() ) {
			return;
		}
		$q    = HashNut_WC_Rates::quote( $currency );
		$link = ' <a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Open HashNut Crypto settings', 'hashnut-crypto-for-woocommerce' ) . '</a>';
		if ( ! $q['ok'] ) {
			echo '<div class="notice notice-error hashnut-wc-rate-notice"><p><strong>' . esc_html__( 'HashNut Crypto is hidden at checkout:', 'hashnut-crypto-for-woocommerce' ) . '</strong> ';
			echo esc_html( __( 'there is no usable exchange rate.', 'hashnut-crypto-for-woocommerce' ) . ' ' . $q['error'] . ' ' . __( 'Set a current fallback rate to take crypto payments again.', 'hashnut-crypto-for-woocommerce' ) );
			echo $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
			return;
		}
		$used = get_option( 'hashnut_wc_fallback_used', null );
		if ( 'fallback' === $q['kind'] || ( is_array( $used ) && time() - (int) $used['at'] < DAY_IN_SECONDS ) ) {
			$fb = HashNut_WC_Rates::fallback_info();
			echo '<div class="notice notice-warning hashnut-wc-rate-notice"><p><strong>' . esc_html__( 'HashNut Crypto:', 'hashnut-crypto-for-woocommerce' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: rate label, 2: human time difference. */
					__( 'The market rate sources didn’t answer, so orders were priced with your fallback rate (%1$s, last changed %2$s ago). Check it is still close to the market.', 'hashnut-crypto-for-woocommerce' ),
					HashNut_WC_Rates::rate_label( $fb['rate'] > 0 ? $fb['rate'] : (float) $used['rate'], $currency ),
					$fb['changed'] ? HashNut_WC_Time::diff( $fb['changed'] ) : '—'
				)
			);
			echo $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
			return;
		}
		if ( '' !== (string) $q['warning'] ) {
			echo '<div class="notice notice-warning hashnut-wc-rate-notice"><p><strong>' . esc_html__( 'HashNut Crypto:', 'hashnut-crypto-for-woocommerce' ) . '</strong> ' . esc_html( $q['warning'] ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is escaped.
		}
	}

	/**
	 * Other enabled payment methods that look like HashNut (e.g. the older "HashNut Payment Gateway for WooCommerce").
	 *
	 * @return WC_Payment_Gateway[]
	 */
	public static function other_hashnut_gateways() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return array();
		}
		$out = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( self::GATEWAY_ID === $id || ! is_object( $gateway ) || 'yes' !== $gateway->enabled ) {
				continue;
			}
			$haystack = strtolower( $id . ' ' . get_class( $gateway ) . ' ' . $gateway->get_method_title() . ' ' . $gateway->get_title() );
			if ( false !== strpos( $haystack, 'hashnut' ) ) {
				$out[] = $gateway;
			}
		}
		return $out;
	}

	/**
	 * Warn when another HashNut gateway is enabled too: buyers would see two HashNut options.
	 */
	private static function other_gateways_notice() {
		$others = self::other_hashnut_gateways();
		if ( ! $others ) {
			return;
		}
		$names = array();
		foreach ( $others as $gateway ) {
			$names[] = $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->id;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout' );
		echo '<div class="notice notice-warning hashnut-wc-other-gateway"><p><strong>' . esc_html__( 'HashNut Crypto:', 'hashnut-crypto-for-woocommerce' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %s: names of the other payment methods. */
				__( 'Another HashNut payment method is also enabled (%s), so buyers will see two HashNut options at checkout. Once HashNut Crypto is set up, disable the old one.', 'hashnut-crypto-for-woocommerce' ),
				implode( ', ', $names )
			)
		);
		echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Payment methods', 'hashnut-crypto-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * "Refresh rate" link on the settings page (nonce-protected).
	 */
	public static function maybe_refresh_rate() {
		if ( ! isset( $_GET['hashnut_wc_refresh_rate'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
			return;
		}
		check_admin_referer( 'hashnut_wc_refresh_rate' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hashnut-crypto-for-woocommerce' ) );
		}
		HashNut_WC_Rates::clear_cache();
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID ) );
		exit;
	}

	/**
	 * Format an amount for display: "12.50 USDC". The currency comes from HashNut (the order or payment's `asset`);
	 * before the buyer has paid it isn't known yet, so amounts are shown in USD.
	 *
	 * @param float|string $amount Amount.
	 * @param string       $asset  Currency code from HashNut (e.g. "USDT", "USDC"); empty → "USD".
	 * @return string
	 */
	public static function amount( $amount, $asset = '' ) {
		// Up to 6 decimals (on-chain amounts can be 2.499999), never fewer than 2.
		$s   = number_format( (float) $amount, 6, '.', ',' );
		$s   = rtrim( rtrim( $s, '0' ), '.' );
		$dot = strpos( $s, '.' );
		if ( false === $dot ) {
			$s .= '.00';
		} elseif ( strlen( $s ) - $dot - 1 < 2 ) {
			$s .= '0';
		}
		$asset = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $asset ) );
		return $s . ' ' . ( '' !== $asset ? $asset : 'USD' );
	}

	/**
	 * Readable network name for a HashNut network id ("solana-devnet" → "Solana Devnet"). Unknown ids are shown as-is.
	 *
	 * @param string $id Network id from HashNut.
	 * @return string
	 */
	public static function network_name( $id ) {
		$names = array(
			'ethereum'         => 'Ethereum',
			'ethereum-sepolia' => 'Ethereum Sepolia',
			'polygon'          => 'Polygon',
			'polygon-amoy'     => 'Polygon Amoy',
			'bsc'              => 'BNB Chain',
			'bsc-testnet'      => 'BNB Chain Testnet',
			'tron'             => 'Tron',
			'tron-nile'        => 'Tron Nile',
			'solana'           => 'Solana',
			'solana-devnet'    => 'Solana Devnet',
		);
		$id    = sanitize_text_field( (string) $id );
		return isset( $names[ $id ] ) ? $names[ $id ] : $id;
	}
}
