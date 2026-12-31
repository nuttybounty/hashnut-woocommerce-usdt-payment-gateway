<?php
/**
 * The WooCommerce payment gateway.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * HashNut gateway: creates a HashNut order and sends the buyer to the HashNut payment page. Which currencies and
 * networks the buyer can use, and how long the order stays open, are set in the HashNut dashboard (not here).
 */
class HashNut_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = HashNut_WC_Plugin::GATEWAY_ID;
		$this->has_fields         = true;
		$this->method_title       = __( 'HashNut Crypto', 'hashnut-crypto-for-woocommerce' );
		$this->method_description = __( 'Take stablecoin payments through HashNut. Buyers pay on the HashNut payment page with the currencies and networks you enable in HashNut; orders update automatically. Refunds are made from the HashNut dashboard.', 'hashnut-crypto-for-woocommerce' );
		// No 'refunds': HashNut is non-custodial, so the plugin can't send money back.
		$this->supports = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->icon        = apply_filters( 'hashnut_wc_icon', HASHNUT_WC_URL . 'assets/images/hashnut.svg' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Logo next to the title on the classic checkout (fixed size, so themes don't blow it up).
	 *
	 * @return string
	 */
	public function get_icon() {
		$icon = '';
		if ( $this->icon ) {
			$icon = '<img src="' . esc_url( WC_HTTPS::force_https_url( $this->icon ) ) . '" alt="HashNut" width="28" height="28" style="width:28px;height:28px;max-height:28px;vertical-align:middle;" />';
		}
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied exactly as WC_Payment_Gateway::get_icon() does.
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'                   => array(
				'title'   => __( 'Enable', 'hashnut-crypto-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept crypto with HashNut', 'hashnut-crypto-for-woocommerce' ),
				'default' => 'no',
			),
			'title'                     => array(
				'title'       => __( 'Title', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What buyers see at checkout.', 'hashnut-crypto-for-woocommerce' ),
				'default'     => HashNut_WC_Plugin::default_title(),
				'desc_tip'    => true,
			),
			'description'               => array(
				'title'       => __( 'Description', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title at checkout.', 'hashnut-crypto-for-woocommerce' ),
				'default'     => HashNut_WC_Plugin::default_description(),
				'desc_tip'    => true,
			),
			'section_api'               => array(
				'title' => __( 'Connection', 'hashnut-crypto-for-woocommerce' ),
				'type'  => 'title',
			),
			'mode'                      => array(
				'title'       => __( 'Environment', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					'sandbox'    => __( 'Sandbox (test networks, no real money)', 'hashnut-crypto-for-woocommerce' ),
					'production' => __( 'Production (real money)', 'hashnut-crypto-for-woocommerce' ),
				),
				'default'     => 'sandbox',
				'description' => __( 'Each environment has its own keys and webhook secret in HashNut.', 'hashnut-crypto-for-woocommerce' ),
			),
			'sandbox_api_key'           => array(
				'title'       => __( 'Sandbox secret key', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'password',
				'placeholder' => 'sk_test_…',
				'description' => __( 'HashNut → Developers → API keys (Sandbox).', 'hashnut-crypto-for-woocommerce' ),
			),
			'sandbox_webhook_secret'    => array(
				'title'       => __( 'Sandbox webhook secret', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'password',
				'placeholder' => 'whsec_…',
				'description' => __( 'HashNut → Developers → Webhooks (Sandbox) → Signing secret.', 'hashnut-crypto-for-woocommerce' ),
			),
			'production_api_key'        => array(
				'title'       => __( 'Production secret key', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'password',
				'placeholder' => 'sk_live_…',
				'description' => __( 'HashNut → Developers → API keys (Production).', 'hashnut-crypto-for-woocommerce' ),
			),
			'production_webhook_secret' => array(
				'title'       => __( 'Production webhook secret', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'password',
				'placeholder' => 'whsec_…',
				'description' => __( 'HashNut → Developers → Webhooks (Production) → Signing secret.', 'hashnut-crypto-for-woocommerce' ),
			),
			'webhook_info'              => array(
				'title' => __( 'Webhook URL', 'hashnut-crypto-for-woocommerce' ),
				'type'  => 'hashnut_wc_webhook_info',
			),
			'webhook_status'            => array(
				'title' => __( 'Last webhook', 'hashnut-crypto-for-woocommerce' ),
				'type'  => 'hashnut_wc_webhook_status',
			),
			'api_base_url'              => array(
				'title'       => __( 'API base URL', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'text',
				'default'     => 'https://api.hashnut.com/lite',
				'description' => __( 'The HashNut address. Requests go to this URL + /v1/…', 'hashnut-crypto-for-woocommerce' ),
			),
			'currencies_info'           => array(
				'title'     => __( 'Currencies and networks', 'hashnut-crypto-for-woocommerce' ),
				'type'      => 'hashnut_wc_info',
				'text'      => __( 'Buyers choose from the currencies and networks you enable in HashNut.', 'hashnut-crypto-for-woocommerce' ),
				'link'      => HashNut_WC_Plugin::dashboard_url( '/config?api=1' ),
				'link_text' => __( 'HashNut → Developers → Checkout for API orders', 'hashnut-crypto-for-woocommerce' ),
				'id'        => 'hashnut-wc-currencies-info',
			),
			'expiry_info'               => array(
				'title'     => __( 'Payment window', 'hashnut-crypto-for-woocommerce' ),
				'type'      => 'hashnut_wc_info',
				'text'      => __( 'How long buyers have to pay is set in HashNut. Unpaid orders are cancelled after it.', 'hashnut-crypto-for-woocommerce' ),
				'link'      => HashNut_WC_Plugin::dashboard_url( '/settings/payments' ),
				'link_text' => __( 'HashNut → Settings → Payments', 'hashnut-crypto-for-woocommerce' ),
				'id'        => 'hashnut-wc-expiry-info',
			),

			'section_rate'              => array(
				'title'       => __( 'Exchange rate', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'The order total is converted from your store currency to US dollars. Buyers pay that amount in a USD stablecoin, and USDT and USDC both count 1:1. To accept USDT only, untick USDC in HashNut → Developers → Checkout for API orders.', 'hashnut-crypto-for-woocommerce' ),
			),
			'rate_mode'                 => array(
				'title'   => __( 'Rate', 'hashnut-crypto-for-woocommerce' ),
				'type'    => 'select',
				'options' => array(
					'auto'   => __( 'Market rate (checked every minute, several sources)', 'hashnut-crypto-for-woocommerce' ),
					'manual' => __( 'Manual rate only', 'hashnut-crypto-for-woocommerce' ),
				),
				'default' => 'auto',
			),
			'rate_adjustment'           => array(
				'title'             => __( 'Adjustment (%)', 'hashnut-crypto-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '0',
				'custom_attributes' => array(
					'min'  => '-50',
					'max'  => '50',
					'step' => '0.1',
				),
				'description'       => __( 'Applied to the market rate. −2 lowers the rate by 2%, so buyers pay about 2% more (1 ÷ 0.98 ≈ +2.04%); +2 means they pay about 2% less. Not applied to the fallback rate.', 'hashnut-crypto-for-woocommerce' ),
			),
			'fallback_rate'             => array(
				'title'             => __( 'Manual / fallback rate', 'hashnut-crypto-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => 'any',
				),
				'description'       => __( 'Store currency per 1 USD (stablecoin). Used when no market source answers, and for every order in “Manual rate only”. A fallback rate that hasn’t been changed for 7 days is no longer used; you get an email when it is used.', 'hashnut-crypto-for-woocommerce' ),
			),
			'rate_info'                 => array(
				'title' => __( 'Current rate', 'hashnut-crypto-for-woocommerce' ),
				'type'  => 'hashnut_wc_rate_info',
			),

			'section_advanced'          => array(
				'title' => __( 'Advanced', 'hashnut-crypto-for-woocommerce' ),
				'type'  => 'title',
			),
			'debug'                     => array(
				'title'       => __( 'Debug log', 'hashnut-crypto-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log API calls and webhooks', 'hashnut-crypto-for-woocommerce' ),
				'default'     => 'no',
				/* translators: %s: link to WooCommerce logs. */
				'description' => sprintf( __( 'Logs go to %s (source “hashnut-crypto”). Keys and secrets are never logged.', 'hashnut-crypto-for-woocommerce' ), '<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ) . '">' . esc_html__( 'WooCommerce → Status → Logs', 'hashnut-crypto-for-woocommerce' ) . '</a>' ),
			),
		);
	}

	/**
	 * Read-only row with the webhook URL.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_hashnut_wc_webhook_info_html( $key, $data ) {
		$url = HashNut_WC_Plugin::webhook_url();
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $url ); ?>" onclick="this.select();" id="hashnut-wc-webhook-url" />
				<p class="description"><?php esc_html_e( 'Paste this into HashNut → Developers → Webhooks (in each environment you use), then copy the signing secret here.', 'hashnut-crypto-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Read-only row: when the last signed webhook arrived, and the 5-minute background check.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_hashnut_wc_webhook_status_html( $key, $data ) {
		$last = HashNut_WC_Cron::last_webhook();
		$cron = get_option( 'hashnut_wc_last_cron', null );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp" id="hashnut-wc-webhook-status">
				<?php if ( $last ) : ?>
					<strong>
						<?php
						/* translators: 1: human time difference (e.g. 3 mins), 2: event type (e.g. order.paid). */
						echo esc_html( sprintf( __( '%1$s ago · %2$s', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::diff( (int) $last['at'] ), $last['type'] ) );
						?>
					</strong>
					<span class="description">(<?php echo esc_html( HashNut_WC_Time::datetime( (int) $last['at'] ) ); ?>)</span>
				<?php else : ?>
					<strong><?php esc_html_e( 'Never', 'hashnut-crypto-for-woocommerce' ); ?></strong>
				<?php endif; ?>
				<p class="description">
					<?php
					esc_html_e( 'Recent unpaid orders are also checked with HashNut every 5 minutes, in case a webhook doesn’t arrive.', 'hashnut-crypto-for-woocommerce' );
					if ( is_array( $cron ) && ! empty( $cron['at'] ) ) {
						echo ' ' . esc_html(
							/* translators: %s: human time difference. */
							sprintf( __( 'Last check: %s ago.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::diff( (int) $cron['at'] ) )
						);
					}
					?>
				</p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Info rows aren't saved.
	 *
	 * @return string
	 */
	public function validate_hashnut_wc_webhook_status_field() {
		return '';
	}

	/**
	 * Read-only row: a short note plus a link into the HashNut dashboard.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data (title, text, link, link_text, id).
	 * @return string
	 */
	public function generate_hashnut_wc_info_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp" id="<?php echo esc_attr( isset( $data['id'] ) ? $data['id'] : 'hashnut-wc-' . $key ); ?>">
				<p><?php echo esc_html( $data['text'] ); ?></p>
				<p><a href="<?php echo esc_url( $data['link'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $data['link_text'] ); ?></a></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Info rows aren't saved.
	 *
	 * @return string
	 */
	public function validate_hashnut_wc_info_field() {
		return '';
	}

	/**
	 * Read-only row with the current exchange rate and where it came from.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_hashnut_wc_rate_info_html( $key, $data ) {
		$currency = get_woocommerce_currency();
		$q        = HashNut_WC_Rates::quote( $currency );
		$fb       = HashNut_WC_Rates::fallback_info();
		$refresh  = wp_nonce_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $this->id . '&hashnut_wc_refresh_rate=1' ), 'hashnut_wc_refresh_rate' );
		$why      = array(
			'market'     => __( 'Market rate.', 'hashnut-crypto-for-woocommerce' ),
			'last_known' => __( 'The sources didn’t give a usable answer, so the last good rate (less than an hour old) is used.', 'hashnut-crypto-for-woocommerce' ),
			'fallback'   => __( 'No market rate: your fallback rate is used. Check it is still close to the market.', 'hashnut-crypto-for-woocommerce' ),
			'manual'     => __( '“Manual rate only” is selected.', 'hashnut-crypto-for-woocommerce' ),
		);
		$rules    = array(
			'avg'    => __( 'The sources are within 3% of each other, so their average is used.', 'hashnut-crypto-for-woocommerce' ),
			'min'    => __( 'The sources differ by 3–10%, so the lowest rate is used (buyers pay a little more; your store never gets less).', 'hashnut-crypto-for-woocommerce' ),
			'single' => __( 'Only one source answered.', 'hashnut-crypto-for-woocommerce' ),
		);
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp" id="hashnut-wc-rate-info">
				<?php if ( 'USD' !== strtoupper( $currency ) ) : ?>
					<p class="hashnut-wc-store-currency" style="margin:0 0 4px">
						<?php
						/* translators: %s: store currency code. */
						echo esc_html( sprintf( __( 'Store currency: %s', 'hashnut-crypto-for-woocommerce' ), $currency ) );
						?>
					</p>
				<?php endif; ?>
				<?php if ( $q['ok'] ) : ?>
					<strong><?php echo esc_html( HashNut_WC_Rates::rate_label( $q['rate'], $currency ) ); ?></strong>
					<span class="description">
						<?php
						/* translators: %s: where the rate came from. */
						echo esc_html( sprintf( __( 'Source: %s', 'hashnut-crypto-for-woocommerce' ), $q['source'] ) );
						if ( null !== $q['market_rate'] && abs( $q['market_rate'] - $q['rate'] ) > 0.000001 ) {
							echo ' · ' . esc_html(
								/* translators: %s: market rate before adjustment. */
								sprintf( __( 'market %s before adjustment', 'hashnut-crypto-for-woocommerce' ), ( 'NGN' === strtoupper( $currency ) ? HashNut_WC_Time::number( $q['market_rate'], 2 ) : HashNut_WC_Rates::rate_number( $q['market_rate'] ) ) )
							);
						}
						if ( in_array( $q['kind'], array( 'market', 'last_known' ), true ) ) {
							/* translators: %s: human time difference, e.g. 2 mins. */
							echo ' · ' . esc_html( sprintf( __( 'updated %s ago', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::diff( (int) $q['updated'] ) ) );
						}
						?>
					</span>
				<?php elseif ( ! empty( $q['denied'] ) ) : ?>
					<strong style="color:#b32d2e" class="hashnut-wc-rate-denied"><?php echo esc_html( $q['error'] ); ?></strong>
					<span class="description"><?php esc_html_e( 'HashNut is hidden at checkout.', 'hashnut-crypto-for-woocommerce' ); ?></span>
				<?php elseif ( ! empty( $q['paused'] ) ) : ?>
					<strong style="color:#b32d2e" class="hashnut-wc-rate-paused"><?php echo esc_html( HashNut_WC_Rates::paused_text( $currency ) ); ?></strong>
					<span class="description"><?php esc_html_e( 'HashNut is hidden at checkout until the rate is back.', 'hashnut-crypto-for-woocommerce' ); ?></span>
				<?php else : ?>
					<strong style="color:#b32d2e"><?php esc_html_e( 'No rate available, so HashNut is hidden at checkout.', 'hashnut-crypto-for-woocommerce' ); ?></strong>
				<?php endif; ?>
				<?php if ( 'market' === $q['kind'] && $q['market_rate'] && 'NGN' === strtoupper( $currency ) ) : ?>
					<p class="hashnut-wc-market-line">
						<?php
						$names = array();
						foreach ( (array) $q['sources'] as $s ) {
							if ( null !== $s['rate'] ) {
								$names[] = HashNut_WC_Rates::source_label( $s['id'] );
							}
						}
						/* translators: 1: rate, e.g. 1,492, 2: sources, e.g. "Quidax, Luno". */
						$line = sprintf( __( 'Nigerian market rate %1$s (%2$s)', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::number( $q['market_rate'], 0 ), implode( ', ', $names ) );
						if ( $q['reference'] ) {
							/* translators: 1: rate, e.g. 1,366, 2: signed percentage, e.g. +9.2. */
							$line .= ' · ' . sprintf( __( 'International reference %1$s (%2$s%%)', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::number( (float) $q['reference'], 0 ), ( $q['premium'] >= 0 ? '+' : '' ) . HashNut_WC_Time::number( (float) $q['premium'], 1 ) );
						}
						echo esc_html( $line );
						?>
					</p>
				<?php endif; ?>
				<?php if ( get_option( 'hashnut_wc_adjust_hint' ) ) : ?>
					<?php delete_option( 'hashnut_wc_adjust_hint' ); ?>
					<p class="hashnut-wc-adjust-hint" style="color:#996800;font-weight:600"><?php esc_html_e( 'HashNut now uses the Nigerian market rate. You may not need this adjustment any more.', 'hashnut-crypto-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php if ( 'usd' !== $q['kind'] && ( $q['ok'] || $q['sources'] ) ) : ?>
					<p class="description hashnut-wc-rate-why">
						<?php
						$parts = array();
						if ( isset( $why[ $q['kind'] ] ) ) {
							$parts[] = $why[ $q['kind'] ];
						}
						$rule = '';
						if ( preg_match( '/(?:^|:)(avg|min)\(/', (string) $q['source_id'], $m ) ) {
							$rule = $m[1];
						} elseif ( preg_match( '/^(?:hashnut|local):[a-z]+$/', (string) $q['source_id'] ) ) {
							$rule = 'single';
						}
						if ( 'market' === $q['kind'] && isset( $rules[ $rule ] ) ) {
							$parts[] = $rules[ $rule ];
						}
						echo esc_html( implode( ' ', $parts ) );
						?>
					</p>
					<?php if ( $q['sources'] ) : ?>
						<table class="hashnut-wc-rate-sources" style="margin:6px 0;border-collapse:collapse">
							<?php foreach ( $q['sources'] as $s ) : ?>
								<tr>
									<td style="padding:2px 12px 2px 0"><?php echo esc_html( HashNut_WC_Rates::source_label( $s['id'] ) ); ?></td>
									<td style="padding:2px 12px 2px 0"><?php echo null !== $s['rate'] ? esc_html( ( 'NGN' === strtoupper( $currency ) ? HashNut_WC_Time::number( (float) $s['rate'], 2 ) : HashNut_WC_Rates::rate_number( (float) $s['rate'] ) ) . ' ' . $currency ) : '<span style="color:#b32d2e">' . esc_html( '' !== $s['error'] ? $s['error'] : __( 'no answer', 'hashnut-crypto-for-woocommerce' ) ) . '</span>'; ?></td>
								</tr>
							<?php endforeach; ?>
						</table>
						<?php if ( null !== $q['spread_pct'] ) : ?>
							<p class="description">
								<?php
								/* translators: %s: percentage. */
								echo esc_html( sprintf( __( 'Difference between sources: %s%%', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Time::number( (float) $q['spread_pct'], 2 ) ) );
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $q['warning'] ) && 'usd' !== $q['kind'] ) : ?>
					<p class="description" style="color:#996800"><?php echo esc_html( $q['warning'] ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $q['error'] ) && 'usd' !== $q['kind'] && empty( $q['paused'] ) && empty( $q['denied'] ) ) : ?>
					<p class="description"><?php echo esc_html( $q['error'] ); ?></p>
				<?php endif; ?>
				<?php if ( $fb['rate'] > 0 && 'USD' !== strtoupper( $currency ) ) : ?>
					<p class="description hashnut-wc-fallback-age"<?php echo $fb['stale'] ? ' style="color:#b32d2e;font-weight:600"' : ''; ?>>
						<?php
						if ( $fb['stale'] ) {
							echo esc_html( 'manual' === HashNut_WC_Plugin::setting( 'rate_mode' ) ? __( 'Manual rate is more than 7 days old. Check it is still right.', 'hashnut-crypto-for-woocommerce' ) : __( 'Fallback rate is more than 7 days old, so it won’t be used. Update it to keep a backup.', 'hashnut-crypto-for-woocommerce' ) );
						} else {
							/* translators: 1: rate label, 2: human time difference. */
							echo esc_html( sprintf( __( 'Fallback rate %1$s, last changed %2$s ago.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Rates::rate_label( $fb['rate'], $currency ), HashNut_WC_Time::diff( $fb['changed'] ) ) );
						}
						?>
					</p>
				<?php endif; ?>
				<?php if ( 'USD' !== strtoupper( $currency ) ) : ?>
					<p><a href="<?php echo esc_url( $refresh ); ?>"><?php esc_html_e( 'Refresh rate', 'hashnut-crypto-for-woocommerce' ); ?></a></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Info rows aren't saved.
	 *
	 * @return string
	 */
	public function validate_hashnut_wc_webhook_info_field() {
		return '';
	}

	/**
	 * Info rows aren't saved.
	 *
	 * @return string
	 */
	public function validate_hashnut_wc_rate_info_field() {
		return '';
	}

	/**
	 * API base URL must be http(s).
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_api_base_url_field( $key, $value ) {
		$value = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
		if ( '' === $value ) {
			WC_Admin_Settings::add_error( __( 'Enter the HashNut API base URL (starting with https://).', 'hashnut-crypto-for-woocommerce' ) );
			return $this->get_option( $key );
		}
		return untrailingslashit( $value );
	}

	/**
	 * Adjustment: -50..50.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_rate_adjustment_field( $key, $value ) {
		$n = is_numeric( $value ) ? (float) $value : 0.0;
		return (string) max( -50.0, min( 50.0, $n ) );
	}

	/**
	 * Fallback rate: positive number or empty.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_fallback_rate_field( $key, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$n = is_numeric( $value ) ? (float) $value : 0.0;
		return $n > 0 ? (string) $n : '';
	}

	/**
	 * Warn when a key doesn't look like the right environment's key.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$pairs = array(
			'sandbox_api_key'    => 'sk_test_',
			'production_api_key' => 'sk_live_',
		);
		foreach ( $pairs as $field => $prefix ) {
			$v = trim( (string) $this->get_option( $field ) );
			if ( '' !== $v && 0 !== strpos( $v, $prefix ) ) {
				/* translators: 1: field name, 2: expected prefix. */
				WC_Admin_Settings::add_error( sprintf( __( '%1$s should start with %2$s.', 'hashnut-crypto-for-woocommerce' ), $this->form_fields[ $field ]['title'], $prefix ) );
			}
		}
		HashNut_WC_Rates::clear_cache();
		HashNut_WC_Plugin::announce(); // 0.3.4: HashNut's Apps page shows Connected + this version right after saving.
		return $saved;
	}

	/**
	 * Hide the gateway when it can't take this order.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( ! HashNut_WC_Plugin::api() ) {
			return false;
		}
		$currency = get_woocommerce_currency();
		if ( ! HashNut_WC_Plugin::currency_supported( $currency ) ) {
			return false;
		}
		$q = HashNut_WC_Rates::quote( $currency );
		return (bool) $q['ok'];
	}

	/**
	 * Total being paid right now (cart, or the order on the "Pay for order" page).
	 *
	 * @return float
	 */
	private function current_total() {
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = $order_id ? wc_get_order( $order_id ) : null;
			if ( $order ) {
				return (float) $order->get_total();
			}
		}
		return ( WC()->cart ) ? (float) WC()->cart->get_total( 'edit' ) : 0.0;
	}

	/**
	 * Classic checkout: description + "≈ 12.34 USD at 1 USD = 1,620 NGN" (the buyer picks the stablecoin on the HashNut page).
	 */
	public function payment_fields() {
		$description = $this->get_description();
		if ( $description ) {
			echo wp_kses_post( wpautop( wptexturize( $description ) ) );
		}
		$currency = get_woocommerce_currency();
		$q        = HashNut_WC_Rates::quote( $currency );
		if ( ! $q['ok'] ) {
			return;
		}
		$usd = HashNut_WC_Rates::to_usd( $this->current_total(), $q['rate'] );
		echo '<p class="hashnut-wc-usdt-estimate hashnut-wc-estimate"><strong>' . esc_html( '≈ ' . HashNut_WC_Plugin::amount( $usd ) ) . '</strong>';
		if ( 'USD' !== $currency ) {
			/* translators: %s: rate, e.g. "1 USD = 1,620 NGN". */
			echo ' <span>' . esc_html( sprintf( __( 'at %s', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Rates::rate_label( $q['rate'], $currency ) ) ) . '</span>';
		}
		echo '</p>';
	}

	/**
	 * Site-specific prefix for idempotency keys (two shops on one HashNut account must not collide).
	 *
	 * @return string
	 */
	private function site_tag() {
		return substr( md5( home_url( '/' ) ), 0, 8 );
	}

	/**
	 * Create the HashNut order and redirect the buyer to the HashNut payment page.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $this->fail( __( 'Order not found.', 'hashnut-crypto-for-woocommerce' ) );
		}
		$mode = HashNut_WC_Plugin::mode();
		$api  = HashNut_WC_Plugin::api( $mode );
		if ( ! $api ) {
			return $this->fail( __( 'Crypto payments aren’t set up yet. Please choose another payment method.', 'hashnut-crypto-for-woocommerce' ) );
		}
		$currency = $order->get_currency();
		$q        = HashNut_WC_Rates::quote( $currency );
		if ( ! $q['ok'] ) {
			HashNut_WC_Plugin::log( sprintf( 'Order %d: no exchange rate (%s)', $order_id, $q['error'] ), 'error' );
			return $this->fail( __( 'Crypto payments are unavailable right now. Please choose another payment method.', 'hashnut-crypto-for-woocommerce' ) );
		}
		$usdt    = HashNut_WC_Rates::to_usd( (float) $order->get_total(), $q['rate'] ); // HashNut order amount in USD (paid 1:1 in USDT or USDC).
		$rate_at = (int) $q['updated'] > 0 ? (int) $q['updated'] : time();

		// Buyer came back (e.g. from "Pay for order"): reuse the open HashNut order when the amount is the same.
		$current = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' );
		if ( '' !== $current && HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' ) === $mode ) {
			$existing = $api->get_order( $current );
			if ( ! is_wp_error( $existing ) && isset( $existing['status'] ) ) {
				if ( in_array( $existing['status'], array( 'confirming', 'paid' ), true ) ) {
					return array(
						'result'   => 'success',
						'redirect' => $this->get_return_url( $order ),
					);
				}
				$same_amount = abs( (float) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_usdt_amount' ) - $usdt ) < 0.005;
				$time_left   = isset( $existing['expires_at'] ) ? (int) $existing['expires_at'] - time() : 0;
				if ( 'open' === $existing['status'] && $same_amount && $time_left > 120 && ! empty( $existing['url'] ) && (float) $existing['amount_received'] <= 0 ) {
					$this->remember_due( $order, $current, $currency, (int) round( $usdt * 100 ), $q, $rate_at ); // 0.3.5: the buyer was offered it again for today's total.
					$order->save();
					return $this->pay_result( $order, $existing['url'] );
				}
				// 0.3.0：精确金额单还在有效期内——买家可能已经按应付金额转了：不取消、不新建，带回原来的付款页（那里可以查询是不是已经付过）
				$exact_open = 'open' === $existing['status'] && isset( $existing['match_mode'] ) && 'amount' === $existing['match_mode'] && $time_left > 0;
				if ( $exact_open && $same_amount && ! empty( $existing['url'] ) ) {
					$this->remember_due( $order, $current, $currency, (int) round( $usdt * 100 ), $q, $rate_at );
					$order->save();
					wc_add_notice( __( 'You may have already paid for this order. Check the payment page before paying again.', 'hashnut-crypto-for-woocommerce' ), 'notice' );
					return $this->pay_result( $order, $existing['url'] );
				}
				// Exact-amount orders aren't cancelled: the buyer may already have sent the exact amount, and it can still count. If the amount changed, a new one is created.
				if ( ! $exact_open && 'open' === $existing['status'] && (float) $existing['amount_received'] <= 0 ) {
					$api->cancel_order( $current ); // Free its address; the new order replaces it.
				}
			}
		}

		$attempt = (int) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_attempt' ) + 1;
		$cents   = (int) round( $usdt * 100 );
		$idem    = sprintf( HashNut_WC_Legacy::IDEMPOTENCY_PREFIX . '-%s-%d-%d-%d', $this->site_tag(), $order->get_id(), $attempt, $cents ); // Same format as 0.1.x.
		$number  = preg_replace( '/[^A-Za-z0-9_-]/', '-', (string) $order->get_order_number() );
		// No asset, network or expires_in: the buyer chooses the currency and network from what the merchant enabled in
		// HashNut (Developers → Checkout for API orders), and the order lasts as long as HashNut → Settings → Payments says.
		$body = array(
			'amount'            => $usdt,
			/* translators: %s: order number. */
			'description'       => sprintf( __( 'Order #%s', 'hashnut-crypto-for-woocommerce' ), $order->get_order_number() ),
			'merchant_order_id' => substr( 'wc-' . $number, 0, 64 ),
			'redirect_url'      => $this->get_return_url( $order ),
			// 0.3.0: "← Back to your store" on the HashNut page returns to the checkout (the cart is still there).
			'cancel_url'        => wc_get_checkout_url(),
			'metadata'          => array(
				'wc_order_id'    => (string) $order->get_id(),
				'wc_order_total' => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
				'wc_currency'    => $currency,
				'rate'           => (string) round( $q['rate'], 6 ),
				// 0.3.1: where the rate came from and when (shown on the order in the HashNut dashboard).
				'rate_source'    => (string) $q['source_id'],
				'rate_at'        => gmdate( 'c', $rate_at ),
				'store'          => wp_parse_url( home_url(), PHP_URL_HOST ),
			),
		);
		$res  = $api->create_order( $body, $idem );
		if ( is_wp_error( $res ) || empty( $res['id'] ) || empty( $res['url'] ) || ! preg_match( '#^https?://#i', (string) $res['url'] ) ) {
			$msg = is_wp_error( $res ) ? $res->get_error_message() : 'missing id/url';
			HashNut_WC_Plugin::log( sprintf( 'Order %d: creating HashNut order failed: %s', $order_id, $msg ), 'error' );
			/* translators: %s: error from HashNut. */
			$order->add_order_note( sprintf( __( 'HashNut couldn’t start the payment: %s', 'hashnut-crypto-for-woocommerce' ), $msg ) );
			return $this->fail( __( 'We couldn’t start the crypto payment. Please try again, or choose another payment method.', 'hashnut-crypto-for-woocommerce' ) );
		}

		$hid = sanitize_text_field( $res['id'] );
		$order->update_meta_data( '_hashnut_wc_order_id', $hid );
		$order->add_meta_data( '_hashnut_wc_order_ref', $hid ); // One row per HashNut order (lookup for late/unmatched payments).
		$order->update_meta_data( '_hashnut_wc_mode', $mode );
		$order->update_meta_data( '_hashnut_wc_attempt', $attempt );
		$order->update_meta_data( '_hashnut_wc_checkout_url', esc_url_raw( $res['url'] ) );
		$order->update_meta_data( '_hashnut_wc_usdt_amount', wc_format_decimal( $usdt, 2 ) );
		$order->update_meta_data( '_hashnut_wc_rate', (string) $q['rate'] );
		$order->update_meta_data( '_hashnut_wc_rate_source', (string) $q['source_id'] );
		$order->update_meta_data( '_hashnut_wc_rate_source_label', $q['source'] );
		$order->update_meta_data( '_hashnut_wc_rate_at', gmdate( 'c', $rate_at ) );
		$order->update_meta_data( '_hashnut_wc_wh_tracked', HASHNUT_WC_VERSION ); // 0.3.1: counts for the "no webhooks" check (WOO-WH-ALARM).
		$this->remember_due( $order, $hid, $currency, $cents, $q, $rate_at ); // 0.3.5 (CF-13).
		$order->update_meta_data( '_hashnut_wc_status', isset( $res['status'] ) ? sanitize_key( $res['status'] ) : 'open' );
		$order->add_order_note(
			sprintf(
				/* translators: 1: HashNut order id, 2: amount in USD, 3: rate, 4: rate source, 5: environment. */
				__( 'HashNut payment started (%5$s): order %1$s for %2$s at %3$s (%4$s).', 'hashnut-crypto-for-woocommerce' ),
				$hid,
				HashNut_WC_Plugin::amount( $usdt ),
				HashNut_WC_Rates::rate_label( $q['rate'], $currency ),
				$q['source'],
				'production' === $mode ? 'Production' : 'Sandbox'
			)
			. ' ' . sprintf(
				/* translators: 1: rate, e.g. 1,373.31, 2: currency, 3: machine source, e.g. hashnut:avg(coingecko,coinbase), 4: time (UTC). */
				__( 'Rate: 1 USD = %1$s %2$s · source %3$s · %4$s UTC.', 'hashnut-crypto-for-woocommerce' ),
				HashNut_WC_Rates::rate_plain( $q['rate'] ),
				$currency,
				'' !== (string) $q['source_id'] ? $q['source_id'] : 'unknown',
				gmdate( 'Y-m-d H:i', $rate_at )
			)
		);
		$order->save();
		HashNut_WC_Plugin::log( sprintf( 'Order %d → HashNut %s, %s USD', $order_id, $hid, $usdt ), 'info' );

		return $this->pay_result( $order, $res['url'] );
	}

	/**
	 * 0.3.5 (CF-13): remember what a HashNut order was created for — the store total (whole cents) and currency at
	 * that moment, the USD amount and the rate behind it. When the payment arrives, HashNut_WC_Order_Sync compares this with
	 * the order's total and currency at that time; if the shop changed the order in between, it isn't marked paid.
	 * Meta _hashnut_wc_due: HashNut order id => total_cents, total_units, decimals, total, currency, usd_cents, rate, rate_source, at (last 20).
	 *
	 * @param WC_Order $order    Order (caller saves).
	 * @param string   $hid      HashNut order id.
	 * @param string   $currency Store currency of the order.
	 * @param int      $usd_cents HashNut amount in US cents.
	 * @param array    $q        Quote (rate, source_id).
	 * @param int      $rate_at  Rate time.
	 */
	private function remember_due( $order, $hid, $currency, $usd_cents, array $q, $rate_at ) {
		$due = HashNut_WC_Plugin::meta( $order, '_hashnut_wc_due' );
		$due = is_array( $due ) ? $due : array();
		unset( $due[ $hid ] ); // Keep the newest last.
		$due[ $hid ] = array(
			'total_cents' => HashNut_WC_Order_Sync::cents( $order->get_total() ),
			'total_units' => HashNut_WC_Order_Sync::units( $order->get_total(), HashNut_WC_Order_Sync::store_decimals() ), // 0.3.6: in the store currency's own decimals.
			'decimals'    => HashNut_WC_Order_Sync::store_decimals(),
			'total'       => wc_format_decimal( $order->get_total(), HashNut_WC_Order_Sync::store_decimals() ),
			'currency'    => strtoupper( (string) $currency ),
			'usd_cents'   => (int) $usd_cents,
			'rate'        => (string) $q['rate'],
			'rate_source' => (string) $q['source_id'],
			'at'          => gmdate( 'c', (int) $rate_at ),
		);
		$order->update_meta_data( '_hashnut_wc_due', array_slice( $due, -20, null, true ) );
	}

	/**
	 * Result that sends the buyer to the HashNut payment page (0.3.1: always a full-page redirect; the popup is gone).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $url   HashNut payment page.
	 * @return array
	 */
	private function pay_result( $order, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( $url ),
		);
	}

	/**
	 * Checkout error.
	 *
	 * @param string $message Buyer-facing message.
	 * @return array
	 */
	private function fail( $message ) {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}
}
