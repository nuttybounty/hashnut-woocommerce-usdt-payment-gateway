<?php
/**
 * Names used by version 0.3.6 and earlier (prefix "hnc"). They are only read here, during an update, and never written
 * again. 0.3.7 renamed everything to the "hashnut_wc" prefix for WordPress.org. This is the only file (besides
 * uninstall.php) that knows the old names.
 *
 * - Options: moved once to the new names (migrate()), keeping their values and times; old transients, locks and the
 *   old background check are removed.
 * - Order meta: old orders are not rewritten. Reads go through HashNut_WC_Plugin::meta() and friends, which look at the
 *   new key first and fall back to the old one. New values are written under the new keys only; old keys stay on the
 *   order as history.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Old names and the one-time update from them.
 */
class HashNut_WC_Legacy {

	/**
	 * Old option / transient / meta prefix.
	 */
	const PREFIX = 'hnc_';

	/**
	 * Old order meta prefix.
	 */
	const META_PREFIX = '_hnc_';

	/**
	 * Start of the Idempotency-Key sent to HashNut when creating an order. Not a WordPress name: it is part of what is
	 * sent to HashNut, so it stays exactly as in every earlier version ("hnc-<site>-<order>-<attempt>-<cents>").
	 */
	const IDEMPOTENCY_PREFIX = 'hnc';

	/**
	 * Options moved to the new prefix, with the autoload value the plugin writes them with (true = default autoload).
	 * The same list is removed on uninstall, under both prefixes. last_rate_<currency> is handled separately.
	 */
	const OPTIONS = array(
		'version'            => true,
		'last_webhook'       => false,
		'last_cron'          => false,
		'webhook_since'      => false,
		'fallback_rate_meta' => false,
		'fallback_used'      => false,
		'fallback_mail_at'   => false,
		'hn_not_supported'   => false,
		'hn_currencies_last' => false,
		'announce'           => false,
		'adjust_hint'        => false,
	);

	/**
	 * Transients removed (not moved: they are fetched again). rate_<currency>, hn_rate_<currency> and sync_<order> are
	 * handled separately.
	 */
	const TRANSIENTS = array( 'hn_currencies', 'cron_running', 'webhooks_missing', 'wh_missing' );

	/**
	 * Transient name prefixes that end in a currency code or order id.
	 */
	const TRANSIENT_PREFIXES = array( 'rate_', 'hn_rate_', 'sync_' );

	/**
	 * Old background check hook.
	 */
	const CRON_HOOK = 'hnc_sync_pending';

	/**
	 * Order meta (without prefix) that holds a list; old and new lists are merged when read.
	 */
	const META_LISTS = array( 'note_keys', 'events', 'tx_hashes' );

	/**
	 * Old name of an option, transient or order meta key.
	 *
	 * @param string $name New name ("hashnut_wc_…" or "_hashnut_wc_…").
	 * @return string Old name, or '' when the name has no old version.
	 */
	public static function old_name( $name ) {
		$name = (string) $name;
		if ( 0 === strpos( $name, '_hashnut_wc_' ) ) {
			return self::META_PREFIX . substr( $name, strlen( '_hashnut_wc_' ) );
		}
		if ( 0 === strpos( $name, 'hashnut_wc_' ) ) {
			return self::PREFIX . substr( $name, strlen( 'hashnut_wc_' ) );
		}
		return '';
	}

	/**
	 * Move the options of an earlier version to the new names, once (plugins_loaded, before maybe_upgrade()).
	 * Runs when hashnut_wc_version doesn't exist yet and hnc_version does. The old version number moves too, so
	 * maybe_upgrade() knows which version the store is updating from.
	 *
	 * @return bool False when another request is doing it right now (skip maybe_upgrade() in this request).
	 */
	public static function maybe_migrate() {
		if ( false !== get_option( 'hashnut_wc_version', false ) || false === get_option( self::PREFIX . 'version', false ) ) {
			return true;
		}
		if ( ! self::lock() ) {
			return false;
		}
		try {
			// Check again from the database, inside the lock: another request may have just finished.
			if ( self::db_has( 'hashnut_wc_version' ) || ! self::db_has( self::PREFIX . 'version' ) ) {
				self::forget_cached_options();
				return true;
			}
			self::migrate();
		} finally {
			self::unlock();
		}
		return true;
	}

	/**
	 * The update itself. Caller holds the lock.
	 */
	private static function migrate() {
		global $wpdb;
		self::forget_cached_options();
		$names = array();
		foreach ( self::OPTIONS as $suffix => $autoload ) {
			$names[ $suffix ] = $autoload;
		}
		// Last good rate for every currency the store ever used (not only NGN and USD).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time update.
		$rates = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX . 'last_rate_' ) . '%' ) );
		foreach ( $rates as $old ) {
			$suffix = substr( (string) $old, strlen( self::PREFIX ) );
			if ( preg_match( '/^last_rate_[a-z0-9]{2,10}$/', $suffix ) ) {
				$names[ $suffix ] = false;
			}
		}
		// The version goes last: once hashnut_wc_version exists, everything else has moved.
		$version = $names['version'];
		unset( $names['version'] );
		$names['version'] = $version;
		foreach ( $names as $suffix => $autoload ) {
			self::move_option( self::PREFIX . $suffix, 'hashnut_wc_' . $suffix, $autoload );
		}
		self::clean_up();
	}

	/**
	 * Move one option: same value (times are not touched), not over a value already saved under the new name.
	 *
	 * @param string $old_name Old name.
	 * @param string $new_name New name.
	 * @param bool   $autoload Autoload as the plugin writes it.
	 */
	private static function move_option( $old_name, $new_name, $autoload ) {
		if ( ! self::db_has( $old_name ) ) {
			return;
		}
		if ( ! self::db_has( $new_name ) ) {
			$value = get_option( $old_name );
			if ( $autoload ) {
				add_option( $new_name, $value );
			} else {
				add_option( $new_name, $value, '', false );
			}
		}
		delete_option( $old_name );
	}

	/**
	 * Old caches, locks, background check and empty setting keys. Nothing here holds data that matters.
	 */
	private static function clean_up() {
		global $wpdb;
		foreach ( self::TRANSIENTS as $t ) {
			delete_transient( self::PREFIX . $t );
		}
		// Transients kept in the options table (sites without a persistent object cache). With an object cache they
		// expire on their own (at most an hour); the store currency, NGN and USD are deleted by name below as well.
		foreach ( self::TRANSIENT_PREFIXES as $p ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time update.
			$found = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . self::PREFIX . $p ) . '%' ) );
			foreach ( $found as $row ) {
				$name = substr( (string) $row, strlen( '_transient_' ) );
				if ( preg_match( '/^' . preg_quote( self::PREFIX . $p, '/' ) . '[a-z0-9]{1,20}$/', $name ) ) {
					delete_transient( $name );
				}
			}
		}
		$list = array( 'ngn', 'usd' );
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$list[] = strtolower( (string) get_woocommerce_currency() );
		}
		foreach ( array_unique( $list ) as $c ) {
			delete_transient( self::PREFIX . 'rate_' . $c );
			delete_transient( self::PREFIX . 'hn_rate_' . $c );
		}
		// Per-order locks older than 30 seconds (a younger one may still belong to a running 0.3.6 request).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time update.
		$locks = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX . 'lock_' ) . '%' ), ARRAY_A );
		foreach ( $locks as $row ) {
			if ( preg_match( '/^' . self::PREFIX . 'lock_\d+$/', (string) $row['option_name'] ) && time() - (int) $row['option_value'] > 30 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- same table the lock was written to.
				$wpdb->delete( $wpdb->options, array( 'option_name' => $row['option_name'] ) );
			}
		}
		// The old background check; HashNut_WC_Cron schedules the new one on init.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		// Empty keys left in the settings by old custom field types. Every other setting stays as it is.
		$key   = 'woocommerce_' . HashNut_WC_Plugin::GATEWAY_ID . '_settings';
		$saved = get_option( $key, null );
		if ( is_array( $saved ) ) {
			$clean = $saved;
			foreach ( $saved as $k => $v ) {
				if ( 0 === strpos( (string) $k, self::PREFIX ) && ( '' === $v || null === $v ) ) {
					unset( $clean[ $k ] );
				}
			}
			if ( $clean !== $saved ) {
				update_option( $key, $clean );
			}
		}
	}

	/**
	 * Is the option in the database right now (not the request's option cache)?
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function db_has( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must bypass the cache.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
	}

	/**
	 * Drop this request's cached options, so get_option() reads what the other request wrote.
	 */
	private static function forget_cached_options() {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( array_keys( self::OPTIONS ) as $suffix ) {
			wp_cache_delete( self::PREFIX . $suffix, 'options' );
			wp_cache_delete( 'hashnut_wc_' . $suffix, 'options' );
		}
	}

	/**
	 * Lock for the update (same INSERT IGNORE lock as the per-order lock). Waits up to 5 seconds.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		$end = microtime( true ) + 5;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", 'hashnut_wc_lock_migrate', (string) time() ) );
			if ( 1 === (int) $got ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'hashnut_wc_lock_migrate' ) );
			if ( $since && time() - $since > 30 ) { // Left behind by a request that crashed.
				self::unlock();
				continue;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $end );
		return false;
	}

	/**
	 * Release the update lock.
	 */
	private static function unlock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'hashnut_wc_lock_migrate' ) );
	}

	/**
	 * Every option name the plugin has used, old and new (uninstall). last_rate_<currency> is found separately.
	 *
	 * @return string[]
	 */
	public static function all_option_names() {
		$out = array();
		foreach ( array_keys( self::OPTIONS ) as $suffix ) {
			$out[] = self::PREFIX . $suffix;
			$out[] = 'hashnut_wc_' . $suffix;
		}
		return $out;
	}
}
