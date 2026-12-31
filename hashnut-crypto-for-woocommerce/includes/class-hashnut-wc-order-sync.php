<?php
/**
 * Apply HashNut order state to WooCommerce orders (used by webhooks and the return-page check).
 *
 * Status mapping:
 *   paid (incl. paid_late / overpaid / accepted_underpayment) → payment_complete() + note
 *     … but the order's total or currency changed after that HashNut order was created (0.3.5) → On hold + note
 *   confirming                                                 → note only
 *   open + underpaid                                           → On hold + note (received / remaining)
 *   awaiting_review (0.3.6): time ran out, a payment waits for the merchant's review in HashNut → On hold + note
 *                                                              (no cancel, stock kept; then paid → Processing, expired → Cancelled)
 *   expired / canceled (not paid)                              → Cancelled + note (Woo restocks)
 *   refunds                                                    → note per refund; fully refunded → Refunded
 *   unmatched payments                                         → note: check HashNut → Unclaimed
 *
 * Everything is idempotent: each note has a key stored on the order, and state changes are checked first.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order state sync.
 */
class HashNut_WC_Order_Sync {

	/**
	 * True while we change an order ourselves (so our cancel hook doesn't call HashNut back).
	 *
	 * @var bool
	 */
	private static $applying = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'sync_on_return' ) );
		add_action( 'woocommerce_thankyou_' . HashNut_WC_Plugin::GATEWAY_ID, array( __CLASS__, 'thankyou_message' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ), 10, 2 );
	}

	/**
	 * All HashNut order ids ever created for a Woo order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function hashnut_ids( $order ) {
		$ids = array();
		foreach ( HashNut_WC_Plugin::meta_rows( $order, '_hashnut_wc_order_ref' ) as $v ) {
			$ids[] = (string) $v;
		}
		$cur = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' );
		if ( '' !== $cur ) {
			$ids[] = $cur;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Find the Woo order for a HashNut order id. Uses metadata.wc_order_id when given, but always checks
	 * that the order really belongs to that HashNut id.
	 *
	 * @param string     $hashnut_id  HashNut order id.
	 * @param int|string $wc_order_id Hint from metadata.
	 * @return WC_Order|null
	 */
	public static function find_order( $hashnut_id, $wc_order_id = 0 ) {
		$hashnut_id = (string) $hashnut_id;
		if ( '' === $hashnut_id || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $hashnut_id ) ) {
			return null;
		}
		$candidates = array();
		if ( absint( $wc_order_id ) ) {
			$candidates[] = absint( $wc_order_id );
		}
		$found      = wc_get_orders(
			array(
				'limit'      => 2,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					// 0.3.7: orders started before the update carry the old key (see HashNut_WC_Legacy).
					'relation' => 'OR',
					array(
						'key'   => '_hashnut_wc_order_ref',
						'value' => $hashnut_id,
					),
					array(
						'key'   => HashNut_WC_Legacy::old_name( '_hashnut_wc_order_ref' ),
						'value' => $hashnut_id,
					),
				),
			)
		);
		$candidates = array_unique( array_merge( $candidates, (array) $found ) );
		foreach ( $candidates as $id ) {
			$order = wc_get_order( $id );
			if ( $order && HashNut_WC_Plugin::GATEWAY_ID === $order->get_payment_method() && in_array( $hashnut_id, self::hashnut_ids( $order ), true ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Per-order lock so a webhook and the return-page check don't apply the same change twice.
	 *
	 * @param int $order_id Order id.
	 * @param int $wait     Seconds to wait for the lock.
	 * @return bool
	 */
	public static function lock( $order_id, $wait = 5 ) {
		global $wpdb;
		$name = 'hashnut_wc_lock_' . (int) $order_id;
		$end  = microtime( true ) + $wait;
		do {
			// INSERT IGNORE is atomic (option_name is unique); add_option() is not (it upserts), so two
			// webhooks arriving together could both "get" the lock.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) time() ) );
			if ( 1 === (int) $got ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( $since && time() - $since > 30 ) { // Stale lock from a crashed request.
				self::unlock( $order_id );
				continue;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $end );
		return false;
	}

	/**
	 * Release the lock.
	 *
	 * @param int $order_id Order id.
	 */
	public static function unlock( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'hashnut_wc_lock_' . (int) $order_id ) );
	}

	/**
	 * Re-read an order from the database (call after taking the lock: an earlier read in this request may be stale
	 * if another request changed the order in the meantime).
	 *
	 * @param int $order_id Order id.
	 * @return WC_Order|false
	 */
	public static function fresh_order( $order_id ) {
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) && function_exists( 'wc_get_container' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Cache not available; the deletes below are enough.
			}
		}
		// Targeted deletes only: a full cache flush would hit every site on shared object caches (WordPress.com).
		clean_post_cache( $order_id );
		wp_cache_delete( $order_id, 'post_meta' );
		wp_cache_delete( $order_id, 'orders' );
		return wc_get_order( $order_id );
	}

	/**
	 * Add a note only once per key.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Dedupe key.
	 * @param string   $note  Note text.
	 * @return bool True when the note was added now.
	 */
	private static function note_once( $order, $key, $note ) {
		$keys = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_note_keys' );
		if ( in_array( $key, $keys, true ) ) {
			return false;
		}
		$keys[] = $key;
		$order->update_meta_data( '_hashnut_wc_note_keys', array_slice( $keys, -200 ) );
		$order->add_order_note( $note );
		return true;
	}

	/**
	 * Change the order status and add our note as a note of its own. update_status( $to, $note ) would append
	 * WooCommerce's "Order status changed from … to …" (in the site language) to our English text in one note.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $to    New status.
	 * @param string   $note  Note text.
	 */
	private static function set_status( $order, $to, $note ) {
		$order->update_status( $to );
		$order->add_order_note( $note );
	}

	/**
	 * Has this webhook event already been handled for this order?
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $event_id Event id.
	 * @return bool
	 */
	public static function seen_event( $order, $event_id ) {
		return '' !== $event_id && in_array( $event_id, HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_events' ), true );
	}

	/**
	 * Remember a handled event id (keeps the last 50).
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $event_id Event id.
	 */
	public static function remember_event( $order, $event_id ) {
		if ( '' === $event_id ) {
			return;
		}
		$ids   = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_events' );
		$ids[] = $event_id;
		$order->update_meta_data( '_hashnut_wc_events', array_slice( array_values( array_unique( $ids ) ), -50 ) );
	}

	/**
	 * Apply a HashNut order object to the Woo order. Caller holds the lock and saves.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $obj    HashNut order object (webhook data.object or GET /v1/orders/:id).
	 * @param string   $source "webhook:<type>" or "return".
	 * @return string What happened (for logs/tests).
	 */
	public static function apply( $order, array $obj, $source ) {
		$hid = isset( $obj['id'] ) ? (string) $obj['id'] : '';
		if ( '' === $hid || ! in_array( $hid, self::hashnut_ids( $order ), true ) ) {
			return 'ignored: HashNut id does not belong to this order';
		}
		self::$applying = true;
		try {
			return self::apply_inner( $order, $obj, $hid, $source );
		} finally {
			self::$applying = false;
		}
	}

	/**
	 * Mapping logic.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $obj    HashNut order object.
	 * @param string   $hid    HashNut order id.
	 * @param string   $source Source.
	 * @return string
	 */
	private static function apply_inner( $order, array $obj, $hid, $source ) {
		$status    = isset( $obj['status'] ) ? sanitize_key( $obj['status'] ) : '';
		$exception = isset( $obj['exception'] ) && is_string( $obj['exception'] ) ? sanitize_key( $obj['exception'] ) : '';
		$amount    = isset( $obj['amount'] ) ? (float) $obj['amount'] : 0.0;
		$received  = isset( $obj['amount_received'] ) ? (float) $obj['amount_received'] : 0.0;
		// 0.3.0：精确金额单——买家被要求转一个带尾数的金额（例如 29.0037），备注里写清应付金额和尾数（只写一次）
		if ( isset( $obj['match_mode'] ) && 'amount' === $obj['match_mode'] && isset( $obj['amount_tail'] ) && (float) $obj['amount_tail'] > 0 && ! empty( $obj['amount_due'] ) ) {
			self::note_once(
				$order,
				'due:' . $hid,
				sprintf(
					/* translators: 1: amount due with currency, 2: extra digits. */
					__( 'HashNut asked the buyer to send exactly %1$s (the extra %2$s identifies this payment).', 'hashnut-crypto-for-woocommerce' ),
					sanitize_text_field( (string) $obj['amount_due'] ) . ' ' . ( isset( $obj['asset'] ) ? sanitize_text_field( (string) $obj['asset'] ) : '' ),
					sanitize_text_field( (string) $obj['amount_tail'] )
				)
			);
		}
		$network = isset( $obj['network'] ) ? HashNut_WC_Plugin::network_name( (string) $obj['network'] ) : '';
		$asset   = isset( $obj['asset'] ) ? sanitize_text_field( (string) $obj['asset'] ) : ''; // What the buyer actually paid with (USDT, USDC…).
		$current = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' );
		$is_cur  = ( $hid === $current );
		$hashes  = self::tx_hashes( $obj );
		$did     = array();

		if ( $hashes ) {
			$all = array_values( array_unique( array_merge( HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_tx_hashes' ), $hashes ) ) );
			$order->update_meta_data( '_hashnut_wc_tx_hashes', $all );
		}
		if ( $is_cur && $status ) {
			$order->update_meta_data( '_hashnut_wc_status', $status );
		}

		switch ( $status ) {
			case 'paid':
				if ( ! $order->is_paid() && ! $order->has_status( 'refunded' ) ) {
					if ( ! $is_cur ) {
						// An earlier HashNut order for this Woo order got paid (e.g. late): that's the one that counts.
						$order->update_meta_data( '_hashnut_wc_order_id', $hid );
						$order->update_meta_data( '_hashnut_wc_status', $status );
					}
					$note = sprintf(
						/* translators: 1: amount and currency (e.g. "12.50 USDC"), 2: network, 3: HashNut order id, 4: transaction hashes. */
						__( 'HashNut payment received: %1$s on %2$s (HashNut order %3$s). Transaction: %4$s', 'hashnut-crypto-for-woocommerce' ),
						HashNut_WC_Plugin::amount( $received, $asset ),
						$network,
						$hid,
						$hashes ? implode( ', ', $hashes ) : '—'
					);
					$extra = self::exception_text( $exception, $amount, $received, $asset );
					if ( $extra ) {
						$note .= ' ' . $extra;
					}
					self::note_once( $order, 'paid:' . $hid, $note );
					$order->update_meta_data( '_hashnut_wc_paid_exception', $exception );
					$held = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_paid_after_cancel' );
					if ( $order->has_status( 'cancelled' ) || '' !== $held ) {
						// The order was already cancelled (e.g. it expired and the buyer paid late). Its stock may be gone,
						// so don't restart fulfilment automatically: hold it for the merchant. Remembered in meta so a
						// repeated paid event or the return-page sync doesn't complete it later.
						if ( '' === $held ) {
							$order->update_meta_data( '_hashnut_wc_paid_after_cancel', $hid );
							$order->set_transaction_id( $hid );
							$keys   = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_note_keys' );
							$keys[] = 'paid-after-cancel:' . $hid;
							$order->update_meta_data( '_hashnut_wc_note_keys', $keys );
							self::set_status( $order, 'on-hold', __( 'Payment received after this order was cancelled. Check stock, then process the order manually or refund the payment in HashNut.', 'hashnut-crypto-for-woocommerce' ) );
							$did[] = 'on-hold: paid after cancel';
						} else {
							$did[] = 'no change: paid after cancel, waiting for the merchant';
						}
					} elseif ( '' !== (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_paid_changed' ) ) {
						$did[] = 'no change: order changed after the payment started, waiting for the merchant';
					} else {
						$changed = self::changed_since_start( $order, $hid, $obj );
						if ( $changed ) {
							// 0.3.5 (CF-13): the shop changed the order (total or currency) after this HashNut order was
							// created, so the payment was for something else. Don't mark it paid: hold it for the merchant.
							// Remembered in meta so a repeated event, the return-page check or the background check
							// doesn't complete it later.
							$order->update_meta_data( '_hashnut_wc_paid_changed', $hid );
							$order->set_transaction_id( $hid );
							self::note_once( $order, 'paid-changed:' . $hid, self::changed_note( $changed, $hid, HashNut_WC_Plugin::amount( $received, $asset ) ) );
							if ( ! $order->has_status( 'on-hold' ) ) {
								$order->update_status( 'on-hold' );
							}
							$did[] = 'on-hold: order changed after the payment started';
						} else {
							$order->payment_complete( $hid );
							$did[] = 'payment_complete';
						}
					}
				} elseif ( 'overpaid' === $exception ) {
					self::note_once( $order, 'overpaid:' . $hid, self::exception_text( 'overpaid', $amount, $received, $asset ) );
				}
				$did[] = self::apply_refunds( $order, $obj, $hid, $exception );
				break;

			case 'confirming':
				if ( self::note_once(
					$order,
					'confirming:' . $hid,
					/* translators: 1: amount and currency, 2: network. */
					sprintf( __( 'HashNut has seen the payment (%1$s on %2$s) and is waiting for network confirmations.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $received, $asset ), $network )
				) ) {
					$did[] = 'note:confirming';
				}
				break;

			case 'open':
				$underpaid = ( 'underpaid' === $exception || ! empty( $obj['underpaid'] ) ) && $received > 0;
				if ( $underpaid && ! $order->is_paid() ) {
					$note = sprintf(
						/* translators: 1: received, 2: expected, 3: remaining. */
						__( 'HashNut: the buyer paid %1$s of %2$s. %3$s still to pay before the payment window closes.', 'hashnut-crypto-for-woocommerce' ),
						HashNut_WC_Plugin::amount( $received, $asset ),
						HashNut_WC_Plugin::amount( $amount, $asset ),
						HashNut_WC_Plugin::amount( max( 0, $amount - $received ), $asset )
					);
					$key = 'underpaid:' . $hid . ':' . wc_format_decimal( $received, 6 );
					if ( $order->has_status( 'pending' ) ) {
						$keys   = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_note_keys' );
						$keys[] = $key;
						$order->update_meta_data( '_hashnut_wc_note_keys', $keys );
						self::set_status( $order, 'on-hold', $note );
						$did[] = 'on-hold';
					} elseif ( self::note_once( $order, $key, $note ) ) {
						$did[] = 'note:underpaid';
					}
				}
				break;

			case 'awaiting_review':
				// 0.3.6: the HashNut order ran out of time while a payment that may belong to it is waiting for the merchant to
				// confirm it in HashNut. Don't cancel or restock: hold the order. order.paid then completes it (Processing);
				// order.expired cancels it as before.
				if ( ! $is_cur ) {
					$did[] = 'ignored: older HashNut order';
					break;
				}
				if ( $order->is_paid() || ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					break;
				}
				$review       = isset( $obj['review_payments'] ) && is_array( $obj['review_payments'] ) ? $obj['review_payments'] : array();
				$review_asset = isset( $review[0]['asset'] ) ? sanitize_text_field( (string) $review[0]['asset'] ) : $asset;
				$in_review    = isset( $obj['amount_in_review'] ) ? (float) $obj['amount_in_review'] : 0.0;
				$note         = $in_review > 0
					? sprintf(
						/* translators: %s: amount and currency (e.g. "12.50 USDT"). */
						__( 'HashNut received %s. Waiting for you to confirm it in HashNut.', 'hashnut-crypto-for-woocommerce' ),
						HashNut_WC_Plugin::amount( $in_review, $review_asset )
					)
					: __( 'HashNut received a payment. Waiting for you to confirm it in HashNut.', 'hashnut-crypto-for-woocommerce' );
				$key = 'review-hold:' . $hid;
				if ( $order->has_status( 'on-hold' ) ) {
					if ( self::note_once( $order, $key, $note ) ) {
						$did[] = 'note:awaiting-review';
					}
				} else {
					$keys   = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_note_keys' );
					$keys[] = $key;
					$order->update_meta_data( '_hashnut_wc_note_keys', $keys );
					self::set_status( $order, 'on-hold', $note );
					$did[] = 'on-hold: awaiting review';
				}
				break;

			case 'expired':
			case 'canceled':
				if ( ! $is_cur ) {
					$did[] = 'ignored: older HashNut order';
					break;
				}
				if ( $order->is_paid() || ! $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					break;
				}
				if ( $received > 0 ) {
					$note = sprintf(
						/* translators: 1: received, 2: expected. */
						__( 'HashNut payment window closed with only %1$s of %2$s received. The money is under HashNut → Unclaimed: accept it as paid or refund it there.', 'hashnut-crypto-for-woocommerce' ),
						HashNut_WC_Plugin::amount( $received, $asset ),
						HashNut_WC_Plugin::amount( $amount, $asset )
					);
				} elseif ( 'expired' === $status ) {
					$note = __( 'HashNut payment expired without a payment.', 'hashnut-crypto-for-woocommerce' );
				} else {
					$note = __( 'HashNut payment was canceled.', 'hashnut-crypto-for-woocommerce' );
				}
				$keys   = HashNut_WC_Plugin::meta_list( $order, '_hashnut_wc_note_keys' );
				$keys[] = 'closed:' . $hid;
				$order->update_meta_data( '_hashnut_wc_note_keys', $keys );
				self::set_status( $order, 'cancelled', $note );
				$did[] = 'cancelled';
				break;
		}

		$order->save();
		$result = trim( implode( ', ', array_filter( $did ) ) );
		HashNut_WC_Plugin::log( sprintf( 'Order %d ← HashNut %s (%s, %s%s): %s', $order->get_id(), $hid, $source, $status, $exception ? '/' . $exception : '', $result ? $result : 'no change' ), 'info' );
		return $result ? $result : 'no change';
	}

	/**
	 * Amount in whole cents (0.3.5): amounts are compared as integers, never as floats.
	 *
	 * @param mixed $v Amount (number or numeric string, at most 2 decimals for NGN / USD).
	 * @return int
	 */
	public static function cents( $v ) {
		return (int) round( (float) $v * 100 );
	}

	/**
	 * 0.3.6: the store's price decimals (JPY 0, KWD 3, most others 2), 0–4.
	 *
	 * @return int
	 */
	public static function store_decimals() {
		return function_exists( 'wc_get_price_decimals' ) ? max( 0, min( 4, (int) wc_get_price_decimals() ) ) : 2;
	}

	/**
	 * 0.3.6: amount in whole units of the store currency's smallest step (decimals 0 → 1 JPY, 3 → 0.001 KWD), as an
	 * integer, so a change of 1 JPY or 0.004 KWD is seen (cents() would miss the KWD one).
	 *
	 * @param mixed $v        Amount.
	 * @param int   $decimals Decimals.
	 * @return int
	 */
	public static function units( $v, $decimals ) {
		return (int) round( (float) $v * pow( 10, (int) $decimals ) );
	}

	/**
	 * 0.3.5 (CF-13): did the shop change the order's total or currency after this HashNut order was created?
	 * Compares what was stored at checkout (_hashnut_wc_due, see HashNut_WC_Gateway::remember_due) with the order now: whole cents
	 * and currency code. Orders started before 0.3.5 have nothing stored; for those HashNut's own record of what the
	 * order was created for is used (metadata wc_order_total / wc_currency, sent by every version since 0.2.0). With
	 * neither there is nothing to compare, and the order is handled as before.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $hid   HashNut order id that was paid.
	 * @param array    $obj   HashNut order object.
	 * 0.3.6: compared in the store currency's own decimals (total_units + decimals stored at checkout); entries stored by
	 * 0.3.5 only have whole cents and are compared in cents as before.
	 * @return array|null null when unchanged (or unknown); else was_units, now_units, decimals, was_currency, now_currency, usd_cents, rate, from.
	 */
	public static function changed_since_start( $order, $hid, array $obj ) {
		$due  = HashNut_WC_Plugin::meta( $order, '_hashnut_wc_due' );
		$b    = ( is_array( $due ) && isset( $due[ $hid ] ) && is_array( $due[ $hid ] ) && isset( $due[ $hid ]['total_cents'], $due[ $hid ]['currency'] ) ) ? $due[ $hid ] : null;
		$from = 'order';
		if ( $b ) {
			$dec   = isset( $b['total_units'], $b['decimals'] ) ? (int) $b['decimals'] : 2;
			$units = isset( $b['total_units'], $b['decimals'] ) ? (int) $b['total_units'] : (int) $b['total_cents'];
		} else {
			$md = isset( $obj['metadata'] ) && is_array( $obj['metadata'] ) ? $obj['metadata'] : array();
			if ( ! isset( $md['wc_order_total'], $md['wc_currency'] ) || ! is_numeric( $md['wc_order_total'] ) || '' === (string) $md['wc_currency'] ) {
				return null;
			}
			$dec   = self::store_decimals();
			$units = self::units( $md['wc_order_total'], $dec );
			$b     = array(
				'total_cents' => self::cents( $md['wc_order_total'] ),
				'currency'    => sanitize_text_field( (string) $md['wc_currency'] ),
				'usd_cents'   => isset( $obj['amount'] ) ? self::cents( $obj['amount'] ) : 0,
				'rate'        => isset( $md['rate'] ) ? sanitize_text_field( (string) $md['rate'] ) : '',
			);
			$from  = 'hashnut';
		}
		$was_units = $units;
		$was_cur   = strtoupper( (string) $b['currency'] );
		$now_units = self::units( $order->get_total(), $dec );
		$now_cur   = strtoupper( (string) $order->get_currency() );
		if ( $was_units === $now_units && $was_cur === $now_cur ) {
			return null;
		}
		return array(
			'was_units'    => $was_units,
			'now_units'    => $now_units,
			'decimals'     => $dec,
			'was_currency' => $was_cur,
			'now_currency' => $now_cur,
			'usd_cents'    => isset( $b['usd_cents'] ) ? (int) $b['usd_cents'] : 0,
			'rate'         => isset( $b['rate'] ) ? (string) $b['rate'] : '',
			'from'         => $from,
		);
	}

	/**
	 * Note for a payment that arrived after the order changed (0.3.5).
	 *
	 * @param array  $c    Result of changed_since_start().
	 * @param string $hid  HashNut order id.
	 * @param string $paid What the buyer paid, e.g. "12.50 USDT".
	 * @return string
	 */
	private static function changed_note( array $c, $hid, $paid ) {
		$dec   = isset( $c['decimals'] ) ? (int) $c['decimals'] : 2;
		$money = function ( $units, $cur ) use ( $dec ) {
			return number_format( $units / pow( 10, $dec ), $dec, '.', ',' ) . ' ' . $cur; // 0.3.6: for example 1,500 JPY, 12.345 KWD or 20,000.00 NGN.
		};
		$basis = $money( $c['was_units'], $c['was_currency'] );
		if ( $c['usd_cents'] > 0 && 'USD' !== $c['was_currency'] && '' !== $c['rate'] && is_numeric( $c['rate'] ) ) {
			/* translators: 1: store total at checkout, 2: USD amount, 3: rate, 4: store currency. */
			$basis = sprintf( __( '%1$s (%2$s at 1 USD = %3$s %4$s)', 'hashnut-crypto-for-woocommerce' ), $basis, number_format( $c['usd_cents'] / 100, 2, '.', ',' ) . ' USD', HashNut_WC_Rates::rate_plain( $c['rate'] ), $c['was_currency'] );
		}
		return sprintf(
			/* translators: 1: HashNut order id, 2: what it was created for, 3: order total now, 4: amount paid. */
			__( 'Not marked as paid: this order changed after the HashNut payment started. HashNut order %1$s was for %2$s; the order now totals %3$s. The buyer paid %4$s. Check the order, then process it manually or refund the payment in HashNut.', 'hashnut-crypto-for-woocommerce' ),
			$hid,
			$basis,
			$money( $c['now_units'], $c['now_currency'] ),
			$paid
		);
	}

	/**
	 * Notes for refunds HashNut recorded; Refunded status when fully refunded.
	 *
	 * @param WC_Order $order     Order.
	 * @param array    $obj       HashNut order object.
	 * @param string   $hid       HashNut id.
	 * @param string   $exception Exception.
	 * @return string
	 */
	private static function apply_refunds( $order, array $obj, $hid, $exception ) {
		$did     = array();
		$asset   = isset( $obj['asset'] ) ? sanitize_text_field( (string) $obj['asset'] ) : '';
		$refunds = isset( $obj['refunds'] ) && is_array( $obj['refunds'] ) ? $obj['refunds'] : array();
		foreach ( $refunds as $r ) {
			if ( ! is_array( $r ) || empty( $r['transaction'] ) ) {
				continue;
			}
			$tx     = sanitize_text_field( (string) $r['transaction'] );
			$amt    = isset( $r['amount'] ) ? (float) $r['amount'] : 0.0;
			$status = isset( $r['status'] ) ? sanitize_key( $r['status'] ) : 'confirmed';
			if ( 'pending' === $status ) {
				/* translators: 1: amount, 2: transaction hash. */
				$note = sprintf( __( 'HashNut recorded a refund of %1$s (transaction %2$s). Waiting for on-chain confirmation.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $amt, $asset ), $tx );
			} elseif ( 'invalid' === $status ) {
				/* translators: 1: amount, 2: transaction hash. */
				$note = sprintf( __( 'A HashNut refund of %1$s (transaction %2$s) couldn’t be verified on-chain and no longer counts. Check HashNut.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $amt, $asset ), $tx );
			} else {
				/* translators: 1: amount, 2: transaction hash. */
				$note = sprintf( __( 'Refunded %1$s in HashNut (transaction %2$s).', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $amt, $asset ), $tx );
			}
			if ( self::note_once( $order, 'refund:' . $tx . ':' . $status, $note ) ) {
				$did[] = 'note:refund:' . $status;
			}
		}
		if ( 'refunded' === $exception && $order->is_paid() && ! $order->has_status( 'refunded' ) ) {
			self::set_status( $order, 'refunded', __( 'Fully refunded in HashNut.', 'hashnut-crypto-for-woocommerce' ) );
			$did[] = 'refunded';
		}
		return implode( ', ', $did );
	}

	/**
	 * Explanation for HashNut "exception" values on a paid order.
	 *
	 * @param string $exception Exception.
	 * @param float  $amount    Expected.
	 * @param float  $received  Received.
	 * @param string $asset     Currency from HashNut.
	 * @return string
	 */
	private static function exception_text( $exception, $amount, $received, $asset = '' ) {
		switch ( $exception ) {
			case 'paid_late':
				return __( 'Late payment: the buyer paid after the payment window closed, and HashNut matched it to this order.', 'hashnut-crypto-for-woocommerce' );
			case 'overpaid':
				/* translators: 1: received, 2: expected. */
				return sprintf( __( 'Overpaid: received %1$s for %2$s. Check HashNut → Unclaimed to refund the difference.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $received, $asset ), HashNut_WC_Plugin::amount( $amount, $asset ) );
			case 'accepted_underpayment':
				/* translators: 1: received, 2: expected. */
				return sprintf( __( 'Underpayment accepted in HashNut: received %1$s of %2$s.', 'hashnut-crypto-for-woocommerce' ), HashNut_WC_Plugin::amount( $received, $asset ), HashNut_WC_Plugin::amount( $amount, $asset ) );
			case 'matched_manually':
				return __( 'This payment was matched to the order manually in HashNut.', 'hashnut-crypto-for-woocommerce' );
		}
		return '';
	}

	/**
	 * Transaction hashes from a HashNut order object.
	 *
	 * @param array $obj Order object.
	 * @return string[]
	 */
	private static function tx_hashes( array $obj ) {
		$out = array();
		if ( isset( $obj['transactions'] ) && is_array( $obj['transactions'] ) ) {
			foreach ( $obj['transactions'] as $t ) {
				if ( is_array( $t ) && ! empty( $t['hash'] ) ) {
					$out[] = sanitize_text_field( (string) $t['hash'] );
				}
			}
		}
		return $out;
	}

	/**
	 * 0.3.0: a payment may belong to this order and needs the merchant's confirmation in HashNut (payment.needs_review).
	 * Adds a note once per payment and reason; never changes the order status.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $p     Review object.
	 * @return string
	 */
	public static function note_review( $order, array $p ) {
		$id     = isset( $p['id'] ) ? sanitize_text_field( (string) $p['id'] ) : '';
		$reason = isset( $p['reason'] ) ? sanitize_key( $p['reason'] ) : '';
		$tx     = ! empty( $p['transaction'] ) ? sanitize_text_field( (string) $p['transaction'] ) : '—';
		$n      = isset( $p['candidates'] ) && is_array( $p['candidates'] ) ? count( $p['candidates'] ) : 0;
		$note   = sprintf(
			/* translators: 1: amount and currency, 2: number of possible orders, 3: transaction hash or —, 4: reason code. */
			__( 'HashNut: a payment of %1$s may belong to this order (one of %2$d possible orders, transaction %3$s, reason %4$s). Nothing has changed yet. Confirm it in HashNut → Unclaimed. The order is updated after you confirm.', 'hashnut-crypto-for-woocommerce' ),
			HashNut_WC_Plugin::amount( isset( $p['amount'] ) ? (float) $p['amount'] : 0, isset( $p['asset'] ) ? (string) $p['asset'] : '' ),
			max( 1, $n ),
			$tx,
			$reason
		);
		$added = self::note_once( $order, 'review:' . ( '' !== $id ? $id : $tx ) . ':' . $reason, $note );
		$order->save();
		return $added ? 'note:review' : 'no change';
	}

	/**
	 * Note for an unmatched payment linked to one of our HashNut orders.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $p     Unmatched payment object.
	 * @return string
	 */
	public static function note_unmatched( $order, array $p ) {
		$id     = isset( $p['id'] ) ? sanitize_text_field( (string) $p['id'] ) : '';
		$status = isset( $p['status'] ) ? sanitize_key( $p['status'] ) : '';
		$kind   = isset( $p['kind'] ) ? sanitize_key( $p['kind'] ) : '';
		$note   = sprintf(
			/* translators: 1: kind (e.g. overpaid), 2: amount, 3: status, 4: transaction or —. */
			__( 'HashNut: a payment for this order needs review (%1$s, %2$s, status %3$s, transaction %4$s). Check HashNut → Unclaimed.', 'hashnut-crypto-for-woocommerce' ),
			$kind,
			HashNut_WC_Plugin::amount( isset( $p['amount'] ) ? (float) $p['amount'] : 0, isset( $p['asset'] ) ? (string) $p['asset'] : '' ),
			$status,
			! empty( $p['transaction'] ) ? sanitize_text_field( (string) $p['transaction'] ) : '—'
		);
		$added = self::note_once( $order, 'unmatched:' . $id . ':' . $status, $note );
		$order->save();
		return $added ? 'note:unmatched' : 'no change';
	}

	/**
	 * Return page: ask HashNut once in case the webhook is late.
	 */
	public static function sync_on_return() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key is the check.
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $key ) || HashNut_WC_Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}
		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return;
		}
		self::sync_from_api( $order, 'return' );
	}

	/**
	 * GET /v1/orders/:id and apply it (throttled to once per 10 s per order).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $source Source label.
	 * @return string
	 */
	public static function sync_from_api( $order, $source ) {
		$hid = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' );
		if ( '' === $hid ) {
			return 'no HashNut order';
		}
		$throttle = 'hashnut_wc_sync_' . $order->get_id();
		if ( get_transient( $throttle ) ) {
			return 'throttled';
		}
		set_transient( $throttle, 1, 10 );
		$mode = HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' ) ? (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' ) : HashNut_WC_Plugin::mode();
		$api  = HashNut_WC_Plugin::api( $mode );
		if ( ! $api ) {
			return 'no API key';
		}
		$obj = $api->get_order( $hid );
		if ( is_wp_error( $obj ) ) {
			return 'error: ' . $obj->get_error_message();
		}
		if ( ! self::lock( $order->get_id(), 3 ) ) {
			return 'locked';
		}
		try {
			$fresh = self::fresh_order( $order->get_id() ); // Re-read inside the lock.
			return self::apply( $fresh, $obj, $source );
		} finally {
			self::unlock( $order->get_id() );
		}
	}

	/**
	 * Thank-you page message while the payment isn't complete.
	 *
	 * @param int $order_id Order id.
	 */
	public static function thankyou_message( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		$status = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_status' );
		$url    = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_checkout_url' );
		echo '<div class="woocommerce-info hashnut-wc-thankyou">';
		if ( $order->has_status( 'cancelled' ) ) {
			esc_html_e( 'This payment window has closed. If you already sent money, contact the store with your transaction hash.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( '' !== (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_paid_changed' ) ) {
			// 0.3.5 (CF-13): paid, but the order had changed since the payment started; the store checks it by hand.
			esc_html_e( 'We received your payment. The store needs to check this order before processing it and will contact you if anything else is needed.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( 'confirming' === $status ) {
			esc_html_e( 'We’ve seen your payment and are waiting for network confirmations. This page updates when you reload it, and we’ll email you when it’s confirmed.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( 'awaiting_review' === $status ) {
			// 0.3.6: the payment arrived and the store is confirming it in HashNut.
			esc_html_e( 'We received your payment. The store is confirming it, so please don’t pay again.', 'hashnut-crypto-for-woocommerce' );
		} elseif ( $order->has_status( 'on-hold' ) ) {
			esc_html_e( 'We received part of your payment. Please pay the rest on the payment page before it expires.', 'hashnut-crypto-for-woocommerce' );
			if ( $url ) {
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Return to the payment page', 'hashnut-crypto-for-woocommerce' ) . '</a>';
			}
		} else {
			esc_html_e( 'We haven’t received your payment yet. If you’ve paid, it will be confirmed automatically in a few minutes.', 'hashnut-crypto-for-woocommerce' );
			if ( $url && 'open' === $status ) {
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Return to the payment page', 'hashnut-crypto-for-woocommerce' ) . '</a>';
			}
		}
		echo '</div>';
	}

	/**
	 * Merchant (or Woo's unpaid-order timeout) cancelled the order: cancel the open HashNut order too,
	 * so the buyer can't pay a cancelled order.
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_cancelled( $order_id, $order = null ) {
		if ( self::$applying ) {
			return;
		}
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order || HashNut_WC_Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}
		$hid = (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_order_id' );
		if ( '' === $hid || ! in_array( (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_status' ), array( 'open', '' ), true ) ) {
			return;
		}
		$api = HashNut_WC_Plugin::api( HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' ) ? (string) HashNut_WC_Plugin::meta( $order, '_hashnut_wc_mode' ) : null );
		if ( ! $api ) {
			return;
		}
		$res = $api->cancel_order( $hid );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message. */
			$order->add_order_note( sprintf( __( 'Couldn’t cancel the HashNut payment: %s. Check HashNut before refunding or shipping.', 'hashnut-crypto-for-woocommerce' ), $res->get_error_message() ) );
		} else {
			$order->update_meta_data( '_hashnut_wc_status', 'canceled' );
			$order->add_order_note( __( 'HashNut payment canceled because the order was cancelled.', 'hashnut-crypto-for-woocommerce' ) );
			$order->save();
		}
	}
}
