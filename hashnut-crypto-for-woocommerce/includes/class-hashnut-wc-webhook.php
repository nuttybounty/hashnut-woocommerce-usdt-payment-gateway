<?php
/**
 * Webhook endpoint: POST /wp-json/hashnut-crypto/v1/webhook
 *
 * Signature: header "HashNut-Signature: t=<unix>,v1=<hex>" where hex = HMAC-SHA256(secret, "<t>.<raw body>").
 * Events older than 5 minutes are rejected.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook receiver.
 */
class HashNut_WC_Webhook {

	const TOLERANCE = 300;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Register the REST route. Authentication is the HMAC signature, checked in the callback.
	 */
	public static function register_route() {
		register_rest_route(
			'hashnut-crypto/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Which modes' secrets sign this body? Empty array = invalid.
	 *
	 * @param string $raw    Raw body.
	 * @param string $header Signature header.
	 * @param array  $secrets Secrets keyed by mode.
	 * @param int    $now    Current time.
	 * @return array|WP_Error Modes that match, or error.
	 */
	public static function verify( $raw, $header, array $secrets, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$t    = null;
		$sigs = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] && ctype_digit( $kv[1] ) ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$sigs[] = strtolower( $kv[1] );
			}
		}
		if ( null === $t || ! $sigs ) {
			return new WP_Error( 'bad_signature', 'Missing or malformed HashNut-Signature header.' );
		}
		if ( abs( $now - $t ) > self::TOLERANCE ) {
			return new WP_Error( 'stale_signature', 'Signature timestamp is outside the 5-minute window.' );
		}
		$modes = array();
		foreach ( $secrets as $mode => $secret ) {
			$expected = hash_hmac( 'sha256', $t . '.' . $raw, $secret );
			foreach ( $sigs as $s ) {
				if ( hash_equals( $expected, $s ) ) {
					$modes[] = $mode;
					break;
				}
			}
		}
		if ( ! $modes ) {
			return new WP_Error( 'bad_signature', 'Signature does not match.' );
		}
		return $modes;
	}

	/**
	 * JSON reply.
	 *
	 * @param int   $status HTTP status.
	 * @param array $body   Body.
	 * @return WP_REST_Response
	 */
	private static function reply( $status, array $body ) {
		return new WP_REST_Response( $body, $status );
	}

	/**
	 * Handle a delivery.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		$raw     = (string) $request->get_body();
		$secrets = HashNut_WC_Plugin::webhook_secrets();
		if ( ! $secrets ) {
			HashNut_WC_Plugin::log( 'Webhook rejected: no webhook secret configured.', 'warning' );
			return self::reply( 400, array( 'error' => 'not_configured' ) );
		}
		$modes = self::verify( $raw, (string) $request->get_header( 'hashnut_signature' ), $secrets );
		if ( is_wp_error( $modes ) ) {
			HashNut_WC_Plugin::log( 'Webhook rejected: ' . $modes->get_error_message(), 'warning' );
			return self::reply( 400, array( 'error' => $modes->get_error_code() ) );
		}

		$evt = json_decode( $raw, true );
		if ( ! is_array( $evt ) || empty( $evt['type'] ) || ! isset( $evt['data']['object'] ) || ! is_array( $evt['data']['object'] ) ) {
			return self::reply( 400, array( 'error' => 'bad_payload' ) );
		}
		$type     = sanitize_text_field( (string) $evt['type'] );
		$event_id = isset( $evt['id'] ) ? sanitize_text_field( (string) $evt['id'] ) : sanitize_text_field( (string) $request->get_header( 'hashnut_event_id' ) );
		$obj      = $evt['data']['object'];
		HashNut_WC_Cron::webhook_received( $type, $modes );
		HashNut_WC_Plugin::log( sprintf( 'Webhook %s %s (%s)', $type, $event_id, implode( '/', $modes ) ), 'debug' );

		if ( 'test.ping' === $type ) {
			return self::reply( 200, array( 'received' => true ) );
		}

		if ( 'payment.needs_review' === $type ) {
			// 0.3.0：一笔付款可能属于几张订单，需要商户在 HashNut 里确认。只给候选订单加备注，不改状态。
			$done = array();
			foreach ( isset( $obj['candidates'] ) && is_array( $obj['candidates'] ) ? $obj['candidates'] : array() as $c ) {
				$hid   = isset( $c['order'] ) ? (string) $c['order'] : '';
				$order = '' !== $hid ? HashNut_WC_Order_Sync::find_order( $hid ) : null;
				if ( ! $order || ! self::mode_ok( $order, $modes ) ) {
					continue;
				}
				$id = $order->get_id();
				if ( ! HashNut_WC_Order_Sync::lock( $id ) ) {
					return self::reply( 503, array( 'error' => 'busy' ) ); // HashNut retries later.
				}
				try {
					$done[] = HashNut_WC_Order_Sync::note_review( HashNut_WC_Order_Sync::fresh_order( $id ), $obj );
				} finally {
					HashNut_WC_Order_Sync::unlock( $id );
				}
			}
			return self::reply(
				200,
				array(
					'received' => true,
					'result'   => $done ? implode( ',', $done ) : 'no order',
				)
			);
		}

		if ( 0 === strpos( $type, 'payment.unmatched' ) ) {
			$hid = isset( $obj['order'] ) ? (string) $obj['order'] : '';
			if ( '' === $hid ) {
				return self::reply(
					200,
					array(
						'received' => true,
						'result'   => 'no order',
					)
				);
			}
			$order = HashNut_WC_Order_Sync::find_order( $hid );
			if ( ! $order || ! self::mode_ok( $order, $modes ) ) {
				return self::reply(
					200,
					array(
						'received' => true,
						'result'   => 'unknown order',
					)
				);
			}
			return self::locked(
				$order,
				$event_id,
				function ( $o ) use ( $obj ) {
					return HashNut_WC_Order_Sync::note_unmatched( $o, $obj );
				}
			);
		}

		if ( 0 !== strpos( $type, 'order.' ) ) {
			return self::reply(
				200,
				array(
					'received' => true,
					'result'   => 'ignored type',
				)
			);
		}
		$hid   = isset( $obj['id'] ) ? (string) $obj['id'] : '';
		$hint  = isset( $obj['metadata']['wc_order_id'] ) ? $obj['metadata']['wc_order_id'] : 0;
		$order = HashNut_WC_Order_Sync::find_order( $hid, $hint );
		if ( ! $order || ! self::mode_ok( $order, $modes ) ) {
			// Not ours (another shop on the same HashNut account, or a deleted order): acknowledge so HashNut stops retrying.
			return self::reply(
				200,
				array(
					'received' => true,
					'result'   => 'unknown order',
				)
			);
		}
		return self::locked(
			$order,
			$event_id,
			function ( $o ) use ( $obj, $type ) {
				return HashNut_WC_Order_Sync::apply( $o, $obj, 'webhook:' . $type );
			}
		);
	}

	/**
	 * The event must be signed with the secret of the environment the order was created in.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $modes Modes whose secret matched.
	 * @return bool
	 */
	private static function mode_ok( $order, array $modes ) {
		$m = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' );
		return '' === $m || in_array( $m, $modes, true );
	}

	/**
	 * Run a change under the order lock, once per event id.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $event_id Event id.
	 * @param callable $callback       Receives a fresh order; returns a result string.
	 * @return WP_REST_Response
	 */
	private static function locked( $order, $event_id, $callback ) {
		$id = $order->get_id();
		if ( ! HashNut_WC_Order_Sync::lock( $id ) ) {
			return self::reply( 503, array( 'error' => 'busy' ) ); // HashNut retries later.
		}
		try {
			$fresh = HashNut_WC_Order_Sync::fresh_order( $id );
			if ( HashNut_WC_Order_Sync::seen_event( $fresh, $event_id ) ) {
				return self::reply(
					200,
					array(
						'received' => true,
						'result'   => 'duplicate',
					)
				);
			}
			$result = call_user_func( $callback, $fresh );
			$fresh  = wc_get_order( $id );
			HashNut_WC_Order_Sync::remember_event( $fresh, $event_id );
			$fresh->save();
			return self::reply(
				200,
				array(
					'received' => true,
					'result'   => $result,
				)
			);
		} finally {
			HashNut_WC_Order_Sync::unlock( $id );
		}
	}
}
