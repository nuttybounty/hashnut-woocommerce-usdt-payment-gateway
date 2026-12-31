<?php
/**
 * Background check (WP-Cron, every 5 minutes): asks HashNut about recent orders that are still Pending payment or
 * On hold, in case a webhook never arrived (wrong webhook URL or secret, a firewall, the buyer closed the page).
 * Uses the same code as the return-page check (HashNut_WC_Order_Sync::sync_from_api: per-order throttle and lock).
 *
 * Also remembers when the last signed webhook arrived, for the settings page and the admin notice.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fallback order check and webhook health.
 */
class HashNut_WC_Cron {

	const HOOK     = 'hashnut_wc_sync_pending';
	const SCHEDULE = 'hashnut_wc_every_5_minutes';
	const WINDOW   = DAY_IN_SECONDS; // Only orders created in the last 24 hours.
	const MAX      = 50;             // Orders per run (newest first).
	// 0.3.1: new cache key. 0.3.0 cached "missing = yes" (counting orders from before the upgrade) under hashnut_wc_webhooks_missing
	// for 10 minutes; reading it after the update showed the false alarm (WOO-WH-ALARM).
	const MISSING_KEY = 'hashnut_wc_wh_missing';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval -- 5 minutes on purpose: the fallback check for missed webhooks.
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * "Every 5 minutes" schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (HashNut Crypto)', 'hashnut-crypto-for-woocommerce' ),
		);
		return $schedules;
	}

	/**
	 * Schedule the check while the plugin is active (also after updating by uploading a new zip, when no
	 * activation hook runs). Deactivation clears it (hashnut_wc_deactivate).
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Check recent unpaid HashNut orders.
	 *
	 * @return array Summary (also saved in the hashnut_wc_last_cron option): at, checked, results (order id → result).
	 */
	public static function run() {
		$summary = array(
			'at'      => time(),
			'checked' => 0,
			'results' => array(),
		);
		if ( 'yes' !== HashNut_WC_Plugin::setting( 'enabled' ) ) {
			$summary['skipped'] = 'disabled';
			update_option( 'hashnut_wc_last_cron', $summary, false );
			return $summary;
		}
		// Two cron runners started at once (busy shop): the second one stops here. The per-order lock still protects each order.
		if ( get_transient( 'hashnut_wc_cron_running' ) ) {
			$summary['skipped'] = 'running';
			return $summary;
		}
		set_transient( 'hashnut_wc_cron_running', 1, 4 * MINUTE_IN_SECONDS );
		try {
			$ids = wc_get_orders(
				array(
					'limit'          => self::MAX,
					'return'         => 'ids',
					'type'           => 'shop_order',
					'payment_method' => HashNut_WC_Plugin::GATEWAY_ID,
					'status'         => array( 'wc-pending', 'wc-on-hold' ),
					'date_created'   => '>' . ( time() - self::WINDOW ),
					'orderby'        => 'date',
					'order'          => 'DESC',
				)
			);
			foreach ( (array) $ids as $id ) {
				$order = wc_get_order( $id );
				if ( ! $order || '' === (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' ) ) {
					continue;
				}
				// Paid after it was cancelled, or paid after the order changed (0.3.5): waiting for the merchant on purpose
				// (see HashNut_WC_Order_Sync::apply_inner).
				if ( '' !== (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_paid_after_cancel' ) || '' !== (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_paid_changed' ) ) {
					continue;
				}
				++$summary['checked'];
				$summary['results'][ $id ] = HashNut_WC_Order_Sync::sync_from_api( $order, 'cron' );
			}
		} finally {
			delete_transient( 'hashnut_wc_cron_running' );
		}
		update_option( 'hashnut_wc_last_cron', $summary, false );
		if ( $summary['checked'] ) {
			HashNut_WC_Plugin::log( sprintf( 'Background check: %d order(s): %s', $summary['checked'], wp_json_encode( $summary['results'] ) ), 'info' );
		}
		return $summary;
	}

	/**
	 * A correctly signed webhook arrived.
	 *
	 * @param string $type  Event type.
	 * @param array  $modes Modes whose secret matched.
	 */
	public static function webhook_received( $type, array $modes ) {
		update_option(
			'hashnut_wc_last_webhook',
			array(
				'at'    => time(),
				'type'  => sanitize_text_field( (string) $type ),
				'modes' => array_values( array_map( 'sanitize_key', $modes ) ),
			),
			false
		);
		delete_transient( self::MISSING_KEY );
	}

	/**
	 * Last webhook: array( at, type, modes ) or null when none was ever received.
	 *
	 * @return array|null
	 */
	public static function last_webhook() {
		$w = get_option( 'hashnut_wc_last_webhook', null );
		return is_array( $w ) && ! empty( $w['at'] ) ? $w : null;
	}

	/**
	 * No webhook in the last 24 hours although there were HashNut orders that should have produced one: created in the
	 * last 24 hours and at least an hour ago (by then HashNut has sent order.paid or order.expired; payment windows are
	 * at most 60 minutes). Cached for 10 minutes; a webhook clears the cache.
	 *
	 * @return bool
	 */
	public static function webhooks_missing() {
		$last = self::last_webhook();
		if ( $last && time() - (int) $last['at'] < self::WINDOW ) {
			return false;
		}
		$cached = get_transient( self::MISSING_KEY );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		// 0.3.1 (WOO-WH-ALARM): only orders created since this version started recording (they carry _hashnut_wc_wh_tracked;
		// see hashnut_wc_webhook_since). Orders from 0.2.0 / 0.3.0 don't count: those versions didn't record webhooks.
		$ids     = wc_get_orders(
			array(
				'limit'          => 1,
				'return'         => 'ids',
				'type'           => 'shop_order',
				'payment_method' => HashNut_WC_Plugin::GATEWAY_ID,
				'date_created'   => ( time() - self::WINDOW ) . '...' . ( time() - HOUR_IN_SECONDS ),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one row, cached 10 minutes.
					'relation' => 'OR', // 0.3.7: orders started before the update carry the old key (see HashNut_WC_Legacy).
					array(
						'key'     => '_hashnut_wc_wh_tracked',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => HashNut_WC_Legacy::old_name( '_hashnut_wc_wh_tracked' ),
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$missing = ! empty( $ids );
		set_transient( self::MISSING_KEY, $missing ? 'yes' : 'no', 10 * MINUTE_IN_SECONDS );
		return $missing;
	}
}
