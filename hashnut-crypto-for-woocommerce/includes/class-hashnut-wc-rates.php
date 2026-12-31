<?php
/**
 * Exchange rate: store currency per 1 USD. Buyers pay in a USD stablecoin (USDT or USDC, whichever they pick on the
 * HashNut page); both count 1:1 with USD. The market price is the USDT/NGN price.
 *
 * 0.3.3 — the rate is the Nigerian market rate: what USDT actually sells for in Nigeria (local exchanges Quidax and Luno).
 * The international reference (CoinGecko, Coinbase; about 9% lower) is only a safety check: a market rate below it, or
 * more than 25% above it, is treated as a source error. Before 0.3.3 the international price itself was used, so
 * buyers paid about 9% more than the goods were worth locally.
 *
 * Order of preference (automatic mode):
 *   1. HashNut's rate service (GET {API base}/v1/rates/usdt-ngn). HashNut checks several sources every minute and
 *      applies the rules below; cached here for 1 minute.
 *   2. If HashNut can't be reached: the same sources asked from this site (Quidax, Luno; reference CoinGecko, Coinbase), same rules,
 *      cached for 5 minutes.
 *   3. The last good market rate, if it is less than an hour old.
 *   4. The merchant's fallback rate, if it was changed in the last 7 days (the merchant is told when it is used).
 *   5. Nothing: HashNut is hidden at checkout and the admin sees a notice.
 * The merchant's +/- percentage is applied to market rates (steps 1–3), not to the fallback rate.
 *
 * Rules for combining sources (same as the HashNut server, server/rates.mjs):
 *   - sources within 3% of each other: average;
 *   - 3%–10% apart: the lowest rate (fewer NGN per USD → the buyer pays a little more, the store never gets less),
 *     with a warning for the admin;
 *   - more than 10% apart, or only one source left and it moved more than 5% from the last good rate: treat it as a
 *     source error and use the last good rate (≤ 1 hour old).
 * Manual mode always uses the merchant's rate. USD stores use 1:1.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exchange-rate lookup and USD amount maths.
 */
class HashNut_WC_Rates {

	const CACHE_TTL         = 300;  // Rate from this site's own source checks: 5 minutes.
	const HASHNUT_TTL       = 60;   // Rate from HashNut: 1 minute (HashNut refreshes every minute).
	const FAIL_TTL          = 60;   // After everything fails, don't retry for 1 minute (keeps checkout fast).
	const LAST_KNOWN_MAX    = 3600; // Use the last good market rate for up to 1 hour.
	const AGREE_PCT         = 3.0;  // Sources this close: average.
	const DISAGREE_PCT      = 10.0; // Up to this far apart: lowest rate + warning; beyond: source error.
	const SINGLE_JUMP_PCT   = 5.0;  // One source left and it moved this much from the last good rate: source error.
	const GUARD_MAX_PREMIUM = 25.0; // Market rate more than this % above the international reference (or below it): source error.
	const FALLBACK_MAX_AGE  = 604800; // Fallback rate not changed for 7 days: no longer used.
	const FALLBACK_MAIL_GAP = 86400;  // At most one "fallback rate used" email a day.

	/**
	 * Per-request memo.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Currencies the gateway can price.
	 *
	 * @return string[]
	 */
	public static function supported_currencies() {
		$list = array( 'NGN', 'USD' );
		foreach ( self::hashnut_currencies() as $c ) {
			if ( ! in_array( $c, $list, true ) ) {
				$list[] = $c;
			}
		}
		return (array) apply_filters( 'hashnut_wc_supported_currencies', $list );
	}

	/**
	 * 0.3.6 (multi-currency): is this store currency one HashNut can price? NGN and USD always; anything else when
	 * HashNut's list (GET /v1/rates/currencies) says so. NGN / USD stores never ask for the list.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function is_supported( $currency ) {
		$currency = strtoupper( (string) $currency );
		if ( in_array( $currency, array( 'NGN', 'USD' ), true ) ) {
			return in_array( $currency, (array) apply_filters( 'hashnut_wc_supported_currencies', array( 'NGN', 'USD' ) ), true );
		}
		if ( self::is_denied( $currency ) ) {
			return false;
		}
		return in_array( $currency, self::supported_currencies(), true );
	}

	/**
	 * 0.3.6: currencies HashNut doesn't support at all (stores in sanctioned regions), even with a manual rate. HashNut's
	 * list (not_supported in GET /v1/rates/currencies) when it has answered, otherwise the default below.
	 *
	 * @return string[]
	 */
	public static function denied_currencies() {
		$hn = get_option( 'hashnut_wc_hn_not_supported', null );
		return is_array( $hn ) ? $hn : array( 'RUB', 'BYN', 'IRR', 'KPW', 'SYP', 'CUP' );
	}

	/**
	 * Is this a currency HashNut doesn't support at all? (NGN / USD never.)
	 *
	 * @param string $currency Currency.
	 * @return bool
	 */
	public static function is_denied( $currency ) {
		$currency = strtoupper( (string) $currency );
		if ( in_array( $currency, array( 'NGN', 'USD' ), true ) ) {
			return false;
		}
		self::hashnut_currencies(); // Refreshes HashNut's not_supported list (cached for an hour).
		return in_array( $currency, self::denied_currencies(), true );
	}

	/**
	 * "HashNut doesn't support RUB stores."
	 *
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function denied_text( $currency ) {
		return sprintf( "HashNut doesn't support %s stores.", strtoupper( (string) $currency ) );
	}

	/**
	 * Currencies HashNut has a rate for (GET /v1/rates/currencies), cached for an hour. When HashNut can't be reached:
	 * the last list it gave; if it never answered, every national currency (ISO 4217) — the site's own sources
	 * (CoinGecko + Coinbase) then decide, and with fewer than two answers there is simply no rate.
	 *
	 * @return string[]
	 */
	public static function hashnut_currencies() {
		$cached = get_transient( 'hashnut_wc_hn_currencies' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		list( $code, $body ) = self::get( HashNut_WC_API::api_root( HashNut_WC_Plugin::setting( 'api_base_url' ) ) . '/rates/currencies' );
		$data                = 200 === $code ? json_decode( (string) $body, true ) : null;
		$list                = array();
		if ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
			foreach ( $data['data'] as $row ) {
				$c = is_array( $row ) && isset( $row['currency'] ) ? strtoupper( (string) $row['currency'] ) : '';
				if ( preg_match( '/^[A-Z]{3}$/', $c ) ) {
					$list[] = $c;
				}
			}
		}
		if ( is_array( $data ) && isset( $data['not_supported'] ) && is_array( $data['not_supported'] ) ) {
			$deny = array();
			foreach ( $data['not_supported'] as $c ) {
				if ( is_string( $c ) && preg_match( '/^[A-Z]{3}$/', strtoupper( $c ) ) ) {
					$deny[] = strtoupper( $c );
				}
			}
			update_option( 'hashnut_wc_hn_not_supported', $deny, false );
		}
		if ( $list ) {
			update_option( 'hashnut_wc_hn_currencies_last', $list, false );
			set_transient( 'hashnut_wc_hn_currencies', $list, HOUR_IN_SECONDS );
			return $list;
		}
		$last = get_option( 'hashnut_wc_hn_currencies_last', null );
		$list = is_array( $last ) && $last ? $last : self::iso_fiat();
		set_transient( 'hashnut_wc_hn_currencies', $list, self::FAIL_TTL ); // Try HashNut again in a minute.
		return $list;
	}

	/**
	 * National currencies (ISO 4217, 2026; no metals, funds or test codes). Same list as the HashNut server.
	 *
	 * @return string[]
	 */
	public static function iso_fiat() {
		return explode( ' ', 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX UYU UZS VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG' );
	}

	/**
	 * Plausible range for a market rate (anything outside is treated as a bad answer).
	 *
	 * @param string $currency Currency.
	 * @return float[] [min, max]
	 */
	public static function sane_range( $currency ) {
		$ranges = array( 'NGN' => array( 100.0, 100000.0 ) );
		$range  = isset( $ranges[ $currency ] ) ? $ranges[ $currency ] : array( 0.000001, 1.0e9 );
		return (array) apply_filters( 'hashnut_wc_sane_rate_range', $range, $currency );
	}

	/**
	 * Market sources this site asks itself when HashNut can't be reached (0.3.3: the Nigerian market rate — local
	 * exchanges, no keys). All of them are asked; the rules combine them.
	 *
	 * @param string $currency Currency.
	 * @return array[] Each: id, label, url, parser (callable).
	 */
	public static function sources( $currency ) {
		$sources = array();
		if ( 'NGN' === strtoupper( $currency ) ) {
			$sources[] = array(
				'id'     => 'quidax',
				'label'  => 'Quidax',
				'url'    => 'https://openapi.quidax.io/exchange-open-api/api/v1/markets/tickers/usdtngn',
				'parser' => array( __CLASS__, 'parse_quidax' ),
			);
			$sources[] = array(
				'id'     => 'luno',
				'label'  => 'Luno',
				'url'    => 'https://api.luno.com/api/1/ticker?pair=USDTNGN',
				'parser' => array( __CLASS__, 'parse_luno' ),
			);
		} elseif ( 'USD' !== strtoupper( $currency ) ) {
			// 0.3.6: other store currencies — CoinGecko + Coinbase (HashNut also uses Wise, which needs a key this site
			// doesn't have). Combined with decide_fx(): both needed and within 3%.
			$sources[] = array(
				'id'     => 'coingecko',
				'label'  => 'CoinGecko',
				'url'    => 'https://api.coingecko.com/api/v3/simple/price?ids=tether&vs_currencies=' . rawurlencode( strtolower( $currency ) ),
				'parser' => array( __CLASS__, 'parse_coingecko' ),
			);
			$sources[] = array(
				'id'     => 'coinbase',
				'label'  => 'Coinbase',
				'url'    => 'https://api.coinbase.com/v2/exchange-rates?currency=USDT',
				'parser' => array( __CLASS__, 'parse_coinbase' ),
			);
		}
		return (array) apply_filters( 'hashnut_wc_rate_sources', $sources, $currency );
	}

	/**
	 * International reference (0.3.3): only a safety check for the market rate, never used to price orders.
	 *
	 * @param string $currency Currency (lowercased in URLs).
	 * @return array[] Each: id, label, url, parser (callable).
	 */
	public static function reference_sources( $currency ) {
		$c = strtolower( $currency );
		return (array) apply_filters(
			'hashnut_wc_rate_reference_sources',
			array(
				array(
					'id'     => 'coingecko',
					'label'  => 'CoinGecko',
					'url'    => 'https://api.coingecko.com/api/v3/simple/price?ids=tether&vs_currencies=' . rawurlencode( $c ),
					'parser' => array( __CLASS__, 'parse_coingecko' ),
				),
				array(
					'id'     => 'coinbase',
					'label'  => 'Coinbase',
					'url'    => 'https://api.coinbase.com/v2/exchange-rates?currency=USDT',
					'parser' => array( __CLASS__, 'parse_coinbase' ),
				),
			),
			$currency
		);
	}

	/**
	 * Readable name for a source id ("coingecko" → "CoinGecko").
	 *
	 * @param string $id Source id.
	 * @return string
	 */
	public static function source_label( $id ) {
		$names = array(
			'coingecko' => 'CoinGecko',
			'quidax'    => 'Quidax',
			'luno'      => 'Luno',
			'wise'      => 'Wise',
			'coinbase'  => 'Coinbase',
		);
		return isset( $names[ $id ] ) ? $names[ $id ] : (string) $id;
	}

	/**
	 * Parse CoinGecko simple/price: {"tether":{"ngn":1612.34}}.
	 *
	 * @param string $body     Raw JSON.
	 * @param string $currency Currency.
	 * @return float|null
	 */
	public static function parse_coingecko( $body, $currency ) {
		$data = json_decode( (string) $body, true );
		$c    = strtolower( $currency );
		if ( ! is_array( $data ) || ! isset( $data['tether'] ) || ! is_array( $data['tether'] ) || ! isset( $data['tether'][ $c ] ) ) {
			return null;
		}
		return self::number( $data['tether'][ $c ] );
	}

	/**
	 * Price in a ticker: "last" (or "last_trade" / "price"), else the middle of buy/sell (bid/ask).
	 *
	 * @param mixed $t Ticker array.
	 * @return float|null
	 */
	private static function ticker_price( $t ) {
		if ( ! is_array( $t ) ) {
			return null;
		}
		foreach ( array( 'last', 'last_trade', 'price', 'last_price' ) as $k ) {
			if ( isset( $t[ $k ] ) && null !== self::number( $t[ $k ] ) ) {
				return self::number( $t[ $k ] );
			}
		}
		$b = isset( $t['buy'] ) ? self::number( $t['buy'] ) : ( isset( $t['bid'] ) ? self::number( $t['bid'] ) : null );
		$s = isset( $t['sell'] ) ? self::number( $t['sell'] ) : ( isset( $t['ask'] ) ? self::number( $t['ask'] ) : null );
		return ( null !== $b && null !== $s ) ? ( $b + $s ) / 2 : null;
	}

	/**
	 * Parse Quidax (openapi.quidax.io): {"status":"success","data":{"usdtngn":{"ticker":{"last":1495.5,…}}}}.
	 * The older shape {"data":{"ticker":{…}}} is read too.
	 *
	 * @param string $body     Raw JSON.
	 * @param string $currency Currency (unused; the ticker is USDT/NGN).
	 * @return float|null
	 */
	public static function parse_quidax( $body, $currency = 'NGN' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) || ( isset( $data['status'] ) && 'success' !== $data['status'] ) || ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return null;
		}
		$d = $data['data'];
		if ( isset( $d['usdtngn']['ticker'] ) ) {
			return self::ticker_price( $d['usdtngn']['ticker'] );
		}
		return isset( $d['ticker'] ) ? self::ticker_price( $d['ticker'] ) : null;
	}

	/**
	 * Parse Luno ticker: {"pair":"USDTNGN","last_trade":"1495.00","bid":"…","ask":"…","status":"ACTIVE"}.
	 *
	 * @param string $body     Raw JSON.
	 * @param string $currency Currency (unused; the ticker is USDT/NGN).
	 * @return float|null
	 */
	public static function parse_luno( $body, $currency = 'NGN' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		if ( isset( $data['pair'] ) && 'USDTNGN' !== strtoupper( (string) $data['pair'] ) ) {
			return null;
		}
		if ( isset( $data['status'] ) && 'ACTIVE' !== strtoupper( (string) $data['status'] ) ) {
			return null;
		}
		return self::ticker_price( $data );
	}

	/**
	 * Parse Coinbase exchange-rates: {"data":{"currency":"USDT","rates":{"NGN":"1364.67",…}}}.
	 *
	 * @param string $body     Raw JSON.
	 * @param string $currency Currency.
	 * @return float|null
	 */
	public static function parse_coinbase( $body, $currency ) {
		$data = json_decode( (string) $body, true );
		$c    = strtoupper( $currency );
		if ( ! is_array( $data ) || ! isset( $data['data']['rates'][ $c ] ) ) {
			return null;
		}
		if ( isset( $data['data']['currency'] ) && 'USDT' !== strtoupper( (string) $data['data']['currency'] ) ) {
			return null;
		}
		return self::number( $data['data']['rates'][ $c ] );
	}

	/**
	 * Parse HashNut's rate service (GET /v1/rates/usdt-ngn).
	 *
	 * @param string $body Raw JSON.
	 * @return array|null rate, rule, source (e.g. "avg(coingecko,coinbase)"), updated, sources, spread_pct, warning
	 */
	public static function parse_hashnut( $body ) {
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) || ! isset( $data['object'] ) || 'rate' !== $data['object'] ) {
			return null;
		}
		$rate = isset( $data['rate'] ) ? self::number( $data['rate'] ) : null;
		if ( null === $rate || ( isset( $data['status'] ) && 'unavailable' === $data['status'] ) ) {
			return null;
		}
		$sources = array();
		if ( isset( $data['sources'] ) && is_array( $data['sources'] ) ) {
			foreach ( $data['sources'] as $s ) {
				if ( ! is_array( $s ) || empty( $s['id'] ) ) {
					continue;
				}
				$sources[] = array(
					'id'    => sanitize_key( $s['id'] ),
					'rate'  => isset( $s['rate'] ) ? self::number( $s['rate'] ) : null,
					'error' => isset( $s['error'] ) ? sanitize_text_field( (string) $s['error'] ) : '',
				);
			}
		}
		return array(
			'rate'       => $rate,
			'rule'       => isset( $data['rule'] ) ? sanitize_key( $data['rule'] ) : '',
			'source'     => isset( $data['source'] ) ? preg_replace( '/[^a-z0-9_(),:.-]/', '', strtolower( (string) $data['source'] ) ) : '',
			'updated'    => isset( $data['updated'] ) ? (int) $data['updated'] : time(),
			'sources'    => $sources,
			'spread_pct' => isset( $data['spread_pct'] ) && is_numeric( $data['spread_pct'] ) ? (float) $data['spread_pct'] : null,
			'warning'    => isset( $data['warning'] ) ? sanitize_text_field( (string) $data['warning'] ) : '',
			// 0.3.3: the international reference HashNut checked the market rate against (older servers don't send it).
			'reference'  => isset( $data['reference']['rate'] ) && null !== self::number( $data['reference']['rate'] ) ? self::number( $data['reference']['rate'] ) : null,
			'premium'    => isset( $data['premium_pct'] ) && is_numeric( $data['premium_pct'] ) ? (float) $data['premium_pct'] : null,
		);
	}

	/**
	 * Safety check (0.3.3, same as the HashNut server): the market rate against the international reference.
	 *
	 * @param float      $market    Market rate.
	 * @param float|null $reference Reference rate, or null when the reference couldn't be read (no check then).
	 * @return array|null null when fine; else kind (low|high), premium_pct, warning.
	 */
	public static function guard( $market, $reference ) {
		if ( ! ( $market > 0 ) || ! ( $reference > 0 ) ) {
			return null;
		}
		$premium = ( $market / $reference - 1 ) * 100;
		if ( $premium < 0 ) {
			return array(
				'kind'        => 'low',
				'premium_pct' => round( $premium, 2 ),
				/* translators: 1: market rate, 2: reference rate. */
				'warning'     => sprintf( __( 'The Nigerian market rate (%1$s) is below the international reference (%2$s), so it was not used.', 'hashnut-crypto-for-woocommerce' ), number_format( $market, 2, '.', '' ), number_format( $reference, 2, '.', '' ) ),
			);
		}
		if ( $premium > self::GUARD_MAX_PREMIUM ) {
			return array(
				'kind'        => 'high',
				'premium_pct' => round( $premium, 2 ),
				/* translators: 1: market rate, 2: percentage, 3: reference rate. */
				'warning'     => sprintf( __( 'The Nigerian market rate (%1$s) is %2$s%% above the international reference (%3$s). That is more than 25%%, so it was not used.', 'hashnut-crypto-for-woocommerce' ), number_format( $market, 2, '.', '' ), number_format( $premium, 1 ), number_format( $reference, 2, '.', '' ) ),
			);
		}
		return null;
	}

	/**
	 * Positive finite number from a JSON value (number or numeric string), else null.
	 *
	 * @param mixed $v Value.
	 * @return float|null
	 */
	private static function number( $v ) {
		if ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( trim( $v ) ) ) ) {
			$f = (float) $v;
			return ( is_finite( $f ) && $f > 0 ) ? $f : null;
		}
		return null;
	}

	/**
	 * A rate as a whole number of 1e-8 units (0.3.5, CF-11). The 3% / 10% / 5% checks compare whole numbers, not
	 * floating-point percentages: (1545 / 1500 - 1) * 100 is 3.0000000000000027 in floating point, so "exactly 3%"
	 * used to count as "more than 3%" (same for exactly 10% and exactly 5%). The HashNut server converts the same way.
	 *
	 * @param float $x Rate.
	 * @return int
	 */
	private static function rate_units( $x ) {
		return (int) round( (float) $x * 1e8 );
	}

	/**
	 * $hi is at most $pct % above $lo (exactly $pct % counts as within): hi * 100 <= lo * (100 + pct).
	 *
	 * @param float     $hi  Higher rate.
	 * @param float     $lo  Lower rate.
	 * @param int|float $pct Whole percent.
	 * @return bool
	 */
	public static function within_pct( $hi, $lo, $pct ) {
		return self::rate_units( $hi ) * 100 <= self::rate_units( $lo ) * ( 100 + (int) $pct );
	}

	/**
	 * $r moved more than $pct % away from $base (exactly $pct % does not count): |r - base| * 100 > base * pct.
	 *
	 * @param float     $r    Rate now.
	 * @param float     $base Last good rate.
	 * @param int|float $pct  Whole percent.
	 * @return bool
	 */
	public static function moved_more_than_pct( $r, $base, $pct ) {
		$a = self::rate_units( $r );
		$b = self::rate_units( $base );
		return abs( $a - $b ) * 100 > $b * (int) $pct;
	}

	/**
	 * Combine source answers with the rules (pure; the HashNut server uses the same rules).
	 *
	 * @param array      $answers   Each: id, rate (float|null).
	 * @param float|null $last_good Last good rate (≤ 1 hour old), or null.
	 * @return array ok, rate, rule (avg|min|single|disagree|single_jump|none), ids (used), spread_pct, warning
	 */
	public static function decide( array $answers, $last_good = null ) {
		$valid = array();
		foreach ( $answers as $a ) {
			if ( isset( $a['rate'] ) && null !== $a['rate'] && $a['rate'] > 0 ) {
				$valid[ $a['id'] ] = (float) $a['rate'];
			}
		}
		$out = array(
			'ok'         => false,
			'rate'       => 0.0,
			'rule'       => 'none',
			'ids'        => array_keys( $valid ),
			'spread_pct' => null,
			'warning'    => '',
		);
		if ( ! $valid ) {
			return $out;
		}
		if ( 1 === count( $valid ) ) {
			$rate = (float) reset( $valid );
			if ( $last_good > 0 && is_finite( (float) $last_good ) && self::moved_more_than_pct( $rate, $last_good, self::SINGLE_JUMP_PCT ) ) {
				$out['rule']    = 'single_jump';
				$out['warning'] = sprintf( 'Only %1$s answered and it moved %2$s%% from the last good rate.', self::source_label( key( $valid ) ), number_format( abs( $rate / $last_good - 1 ) * 100, 1 ) );
				return $out;
			}
			return array_merge(
				$out,
				array(
					'ok'   => true,
					'rate' => $rate,
					'rule' => 'single',
				)
			);
		}
		$min               = min( $valid );
		$max               = max( $valid );
		$spread            = ( $max / $min - 1 ) * 100;
		$out['spread_pct'] = round( $spread, 2 );
		if ( self::within_pct( $max, $min, self::AGREE_PCT ) ) {
			$out['ok']   = true;
			$out['rate'] = array_sum( $valid ) / count( $valid );
			$out['rule'] = 'avg';
			return $out;
		}
		if ( self::within_pct( $max, $min, self::DISAGREE_PCT ) ) {
			$low            = array_search( $min, $valid, true );
			$out['ok']      = true;
			$out['rate']    = $min;
			$out['rule']    = 'min';
			$out['warning'] = sprintf( 'Rate sources differ by %1$s%%; using the lowest (%2$s) so the store never gets less.', number_format( $spread, 1 ), self::source_label( $low ) );
			return $out;
		}
		$out['rule']    = 'disagree';
		$out['warning'] = sprintf( 'Rate sources differ by %s%% (more than 10%%), so they were not used.', number_format( $spread, 1 ) );
		return $out;
	}

	/**
	 * 0.3.6: rules for store currencies other than USD / NGN (pure; same as the HashNut server, server/rates-fx.mjs decideFx).
	 *   - at least two fresh answers (age ≤ 10 minutes);
	 *   - three: any answer more than 3% from the median is left out; the rest averaged if within 3% of each other;
	 *   - two: averaged if within 3%; otherwise no rate (the caller then uses the last good rate ≤ 1 hour old).
	 * 3% is compared with integers (exactly 3% counts as agreeing).
	 *
	 * @param array $answers Each: id, rate (float|null), age (seconds, optional; 0 = just now).
	 * @return array ok, rate, rule (avg|disagree|outlier|few), ids (used), dropped, spread_pct, warning
	 */
	public static function decide_fx( array $answers ) {
		$valid = array();
		foreach ( $answers as $a ) {
			$age = isset( $a['age'] ) ? (int) $a['age'] : 0;
			if ( isset( $a['rate'] ) && null !== $a['rate'] && $a['rate'] > 0 && $age <= 600 ) {
				$valid[ $a['id'] ] = (float) $a['rate'];
			}
		}
		$out   = array(
			'ok'         => false,
			'rate'       => 0.0,
			'rule'       => 'few',
			'ids'        => array_keys( $valid ),
			'dropped'    => array(),
			'spread_pct' => null,
			'warning'    => '',
		);
		$names = function ( $ids ) {
			return implode( ', ', array_map( array( __CLASS__, 'source_label' ), $ids ) );
		};
		if ( count( $valid ) < 2 ) {
			$out['warning'] = $valid ? sprintf( 'Only %s has a fresh rate (at least two sources are needed).', $names( array_keys( $valid ) ) ) : 'No source has a fresh rate.';
			return $out;
		}
		$kept = $valid;
		if ( count( $valid ) >= 3 ) {
			$sorted = array_values( $valid );
			sort( $sorted );
			$median = $sorted[ (int) floor( count( $sorted ) / 2 ) ];
			$kept   = array();
			foreach ( $valid as $id => $r ) {
				if ( self::moved_more_than_pct( $r, $median, self::AGREE_PCT ) ) {
					$out['dropped'][] = $id;
				} else {
					$kept[ $id ] = $r;
				}
			}
			if ( count( $kept ) < 2 ) {
				$out['rule']    = 'outlier';
				$out['warning'] = sprintf( '%s are all more than 3%% apart.', $names( array_keys( $valid ) ) );
				return $out;
			}
		}
		$min               = min( $kept );
		$max               = max( $kept );
		$out['ids']        = array_keys( $kept );
		$out['spread_pct'] = round( ( $max / $min - 1 ) * 100, 2 );
		$drop              = $out['dropped'] ? ' ' . sprintf( '%s was more than 3%% from the median and was left out.', $names( $out['dropped'] ) ) : '';
		if ( self::within_pct( $max, $min, self::AGREE_PCT ) ) {
			$out['ok']      = true;
			$out['rate']    = array_sum( $kept ) / count( $kept );
			$out['rule']    = 'avg';
			$out['warning'] = trim( $drop );
			return $out;
		}
		$out['rule']    = 'disagree';
		$out['warning'] = sprintf( '%1$s differ by %2$s%% (more than 3%%), so they were not used.', $names( array_keys( $kept ) ), number_format( $out['spread_pct'], 2 ) ) . $drop;
		return $out;
	}

	/**
	 * Machine-readable source for a decision: "avg(coingecko,coinbase)", "min(coingecko,coinbase)", "coingecko".
	 *
	 * @param array $d Result of decide().
	 * @return string
	 */
	public static function rule_source( array $d ) {
		if ( 'single' === $d['rule'] ) {
			return (string) reset( $d['ids'] );
		}
		return $d['rule'] . '(' . implode( ',', $d['ids'] ) . ')';
	}

	/**
	 * Readable source for a decision: "CoinGecko", "CoinGecko + Coinbase (average)", "Coinbase (lowest of CoinGecko, Coinbase)".
	 *
	 * @param array $d Result of decide().
	 * @return string
	 */
	public static function rule_label( array $d ) {
		$names = array_map( array( __CLASS__, 'source_label' ), $d['ids'] );
		if ( 'single' === $d['rule'] ) {
			return (string) reset( $names );
		}
		if ( 'avg' === $d['rule'] ) {
			/* translators: %s: source names joined with " + ". */
			return sprintf( __( '%s (average)', 'hashnut-crypto-for-woocommerce' ), implode( ' + ', $names ) );
		}
		/* translators: %s: source names. */
		return sprintf( __( 'lowest of %s', 'hashnut-crypto-for-woocommerce' ), implode( ', ', $names ) );
	}

	/**
	 * HTTP GET with a short timeout. Returns [code, body] or [0, error message].
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private static function get( $url ) {
		$res = wp_remote_get(
			$url,
			array(
				'timeout' => 4,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 0, $res->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ) );
	}

	/**
	 * Last good market rate for a currency (≤ 1 hour old), or null.
	 *
	 * @param string $currency Currency.
	 * @return array|null
	 */
	public static function last_good( $currency ) {
		$last = get_option( 'hashnut_wc_last_rate_' . strtolower( $currency ) );
		if ( is_array( $last ) && ! empty( $last['ok'] ) && time() - (int) $last['updated'] <= self::LAST_KNOWN_MAX ) {
			return $last;
		}
		return null;
	}

	/**
	 * Ask HashNut's rate service (NGN only). Cached for a minute.
	 *
	 * @param string $currency Currency.
	 * @return array|null Parsed answer, or null when HashNut has no usable rate.
	 */
	public static function hashnut_rate( $currency ) {
		if ( 'USD' === $currency ) {
			return null;
		}
		$cache_key = 'hashnut_wc_hn_rate_' . strtolower( $currency );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return empty( $cached['ok'] ) ? null : $cached['data'];
		}
		list( $code, $body ) = self::get( HashNut_WC_API::api_root( HashNut_WC_Plugin::setting( 'api_base_url' ) ) . '/rates/usdt-' . strtolower( $currency ) );
		$data                = 200 === $code ? self::parse_hashnut( $body ) : null;
		list( $min, $max )   = self::sane_range( $currency );
		if ( $data && ( $data['rate'] < $min || $data['rate'] > $max ) ) {
			$data = null;
		}
		// 0.3.6: for currencies other than NGN, HashNut answering "no rate right now" (or "no rate for this currency")
		// means paused — this site doesn't override it with its own sources. Only when HashNut can't be reached does
		// the site ask CoinGecko + Coinbase itself.
		$paused = false;
		if ( ! $data && 'NGN' !== $currency ) {
			$raw    = json_decode( (string) $body, true );
			$paused = is_array( $raw ) && ( ( 200 === $code && isset( $raw['object'] ) && 'rate' === $raw['object'] ) || ( 404 === $code && isset( $raw['error']['code'] ) && 'unsupported_currency' === $raw['error']['code'] ) );
		}
		if ( ! $data ) {
			HashNut_WC_Plugin::log( $paused ? 'HashNut has no ' . $currency . ' rate right now; HashNut is paused for this currency.' : 'HashNut rate service unavailable (' . ( $code ? 'HTTP ' . $code : $body ) . '); asking the sources directly.', 'warning' );
		}
		set_transient(
			$cache_key,
			array(
				'ok'     => (bool) $data,
				'data'   => $data,
				'paused' => $paused,
			),
			$data ? self::HASHNUT_TTL : self::FAIL_TTL
		);
		return $data;
	}

	/**
	 * 0.3.6: did HashNut say it has no rate for this currency right now (last answer, cached for a minute)?
	 *
	 * @param string $currency Currency.
	 * @return bool
	 */
	public static function hashnut_paused( $currency ) {
		$cached = get_transient( 'hashnut_wc_hn_rate_' . strtolower( $currency ) );
		return is_array( $cached ) && ! empty( $cached['paused'] );
	}

	/**
	 * "Rates for EUR are paused — checking again in a minute".
	 *
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function paused_text( $currency ) {
		return sprintf( 'Rates for %s are paused, checking again in a minute', strtoupper( (string) $currency ) );
	}

	/**
	 * Market rate: HashNut first, then this site's own source checks. Cached. Failure is non-fatal (ok=false).
	 *
	 * @param string $currency Currency.
	 * @return array ok, rate, source (label), source_id, updated, error, warning, rule, spread_pct, sources, via
	 */
	public static function market_rate( $currency ) {
		$currency = strtoupper( $currency );
		$hn       = self::hashnut_rate( $currency );
		if ( $hn ) {
			$label = array_map( array( __CLASS__, 'source_label' ), self::ids_in( $hn['source'] ) );
			$out   = array(
				'ok'         => true,
				'rate'       => (float) $hn['rate'],
				/* translators: %s: sources HashNut used, e.g. "CoinGecko + Coinbase". */
				'source'     => sprintf( __( 'HashNut (%s)', 'hashnut-crypto-for-woocommerce' ), $label ? implode( ' + ', $label ) : $hn['rule'] ),
				'source_id'  => 'hashnut:' . ( '' !== $hn['source'] ? $hn['source'] : $hn['rule'] ),
				'updated'    => $hn['updated'],
				'error'      => '',
				'warning'    => $hn['warning'],
				'rule'       => $hn['rule'],
				'spread_pct' => $hn['spread_pct'],
				'sources'    => $hn['sources'],
				'via'        => 'hashnut',
				'reference'  => $hn['reference'],
				'premium'    => $hn['premium'],
			);
			if ( 'last_good' !== $hn['rule'] ) {
				update_option( 'hashnut_wc_last_rate_' . strtolower( $currency ), $out, false );
			}
			return $out;
		}

		$fx = 'NGN' !== $currency; // 0.3.6: other store currencies.
		if ( $fx && self::hashnut_paused( $currency ) ) {
			return array(
				'ok'         => false,
				'rate'       => 0.0,
				'source'     => '',
				'source_id'  => '',
				'updated'    => time(),
				'error'      => self::paused_text( $currency ) . '.',
				'warning'    => '',
				'rule'       => 'paused',
				'spread_pct' => null,
				'sources'    => array(),
				'via'        => 'hashnut',
				'reference'  => null,
				'premium'    => null,
				'paused'     => true,
			);
		}

		$cache_key = 'hashnut_wc_rate_' . strtolower( $currency );
		$cached    = get_transient( $cache_key );
		// 0.3.1: only our own format (0.2.0 / 0.3.0 cached a different shape under the same key for up to 5 minutes).
		if ( is_array( $cached ) && isset( $cached['ok'], $cached['via'] ) ) {
			return $cached;
		}

		list( $min, $max ) = self::sane_range( $currency );
		$errors            = array();
		$answers           = self::ask( self::sources( $currency ), $currency, $min, $max, $errors );
		$ref_answers       = $fx ? array() : self::ask( self::reference_sources( $currency ), $currency, $min, $max, $errors );
		$ref               = self::decide( $ref_answers );
		$ref_rate          = $ref['ok'] ? (float) $ref['rate'] : null;
		$last              = self::last_good( $currency );
		$d                 = $fx ? self::decide_fx( $answers ) : self::decide( $answers, $last ? (float) $last['rate'] : null );
		$g                 = ( $d['ok'] && ! $fx ) ? self::guard( (float) $d['rate'], $ref_rate ) : null;
		if ( $g ) {
			$d['ok']      = false;
			$d['rule']    = 'guard_' . $g['kind'];
			$d['warning'] = $g['warning'];
		}
		$premium = ( $d['ok'] && $ref_rate ) ? round( ( (float) $d['rate'] / $ref_rate - 1 ) * 100, 2 ) : null;
		if ( $d['ok'] ) {
			$out = array(
				'ok'         => true,
				'rate'       => (float) $d['rate'],
				'source'     => self::rule_label( $d ),
				'source_id'  => 'local:' . self::rule_source( $d ),
				'updated'    => time(),
				'error'      => implode( '; ', $errors ),
				'warning'    => $d['warning'],
				'rule'       => $d['rule'],
				'spread_pct' => $d['spread_pct'],
				'sources'    => $answers,
				'via'        => 'local',
				'reference'  => $ref_rate,
				'premium'    => $premium,
			);
			set_transient( $cache_key, $out, self::CACHE_TTL );
			update_option( 'hashnut_wc_last_rate_' . strtolower( $currency ), $out, false );
			return $out;
		}

		$out = array(
			'ok'         => false,
			'rate'       => 0.0,
			'source'     => '',
			'source_id'  => '',
			'updated'    => time(),
			'error'      => trim( implode( '; ', $errors ) . ( $d['warning'] ? ' ' . $d['warning'] : '' ) ),
			'warning'    => $d['warning'],
			'rule'       => $d['rule'],
			'spread_pct' => $d['spread_pct'],
			'sources'    => $answers,
			'via'        => 'local',
			'reference'  => $ref_rate,
			'premium'    => null,
		);
		HashNut_WC_Plugin::log( 'Exchange rate sources failed: ' . $out['error'], 'warning' );
		set_transient( $cache_key, $out, self::FAIL_TTL );
		return $out;
	}

	/**
	 * Ask a list of sources (each once) and read their rates.
	 *
	 * @param array  $sources  sources() / reference_sources().
	 * @param string $currency Currency.
	 * @param float  $min      Plausible minimum.
	 * @param float  $max      Plausible maximum.
	 * @param array  $errors   Collects "Label: error" lines.
	 * @return array[] Each: id, rate (float|null), error.
	 */
	private static function ask( array $sources, $currency, $min, $max, array &$errors ) {
		$answers = array();
		foreach ( $sources as $src ) {
			list( $code, $body ) = self::get( $src['url'] );
			$rate                = null;
			$error               = '';
			if ( 0 === $code ) {
				$error = $body;
			} elseif ( 200 !== $code ) {
				$error = 'HTTP ' . $code . ( 429 === $code ? ' (rate limited)' : '' );
			} else {
				$rate = is_callable( $src['parser'] ) ? call_user_func( $src['parser'], $body, $currency ) : null;
				if ( null === $rate ) {
					$error = 'unexpected response';
				} elseif ( $rate < $min || $rate > $max ) {
					$error = 'rate out of range (' . $rate . ')';
					$rate  = null;
				}
			}
			if ( '' !== $error ) {
				$errors[] = $src['label'] . ': ' . $error;
			}
			$answers[] = array(
				'id'    => $src['id'],
				'rate'  => $rate,
				'error' => $error,
			);
		}
		return $answers;
	}

	/**
	 * Source ids inside "avg(coingecko,coinbase)" / "coingecko" / "last_good(avg(coingecko,coinbase))" (older ones may name quidax).
	 *
	 * @param string $s Source string.
	 * @return string[]
	 */
	private static function ids_in( $s ) {
		preg_match_all( '/(coingecko|quidax|coinbase|luno|wise)/', (string) $s, $m );
		return array_values( array_unique( $m[1] ) );
	}

	/**
	 * The merchant's fallback rate and when it was last changed. The time is kept in a separate option and restarted
	 * whenever the rate changes (settings form, wp-cli or upgrade). A rate found without a time (upgrade from 0.3.0)
	 * starts its 7 days now.
	 *
	 * @return array rate (0 = none), changed (unix), age (seconds), stale (bool)
	 */
	public static function fallback_info() {
		$rate = (float) HashNut_WC_Plugin::setting( 'fallback_rate' );
		$meta = get_option( 'hashnut_wc_fallback_rate_meta', null );
		if ( $rate > 0 && ( ! is_array( $meta ) || abs( (float) $meta['rate'] - $rate ) > 1e-9 ) ) {
			$meta = array(
				'rate'    => $rate,
				'changed' => time(),
			);
			update_option( 'hashnut_wc_fallback_rate_meta', $meta, false );
		}
		$changed = $rate > 0 && is_array( $meta ) ? (int) $meta['changed'] : 0;
		$age     = $changed ? max( 0, time() - $changed ) : 0;
		return array(
			'rate'    => $rate,
			'changed' => $changed,
			'age'     => $age,
			'stale'   => $rate > 0 && $age > self::FALLBACK_MAX_AGE,
		);
	}

	/**
	 * The rate to use right now for a currency.
	 *
	 * @param string|null $currency Currency (defaults to the store currency).
	 * @return array ok, rate (store currency per 1 USD, after adjustment), kind (usd|market|last_known|fallback|manual),
	 *               source (label), source_id (machine: "hashnut:avg(coingecko,coinbase)", "local:coingecko", "fallback"…),
	 *               market_rate, updated, error, warning, sources, spread_pct, fallback (fallback_info)
	 */
	public static function quote( $currency = null ) {
		$currency = strtoupper( $currency ? $currency : get_woocommerce_currency() );
		if ( isset( self::$memo[ $currency ] ) ) {
			return self::$memo[ $currency ];
		}
		$q                       = self::compute_quote( $currency );
		self::$memo[ $currency ] = $q;
		return $q;
	}

	/**
	 * Uncached quote computation.
	 *
	 * @param string $currency Currency.
	 * @return array
	 */
	private static function compute_quote( $currency ) {
		$base = array(
			'ok'          => false,
			'rate'        => 0.0,
			'kind'        => '',
			'source'      => '',
			'source_id'   => '',
			'market_rate' => null,
			'updated'     => time(),
			'error'       => '',
			'warning'     => '',
			'sources'     => array(),
			'spread_pct'  => null,
			'fallback'    => null,
			'reference'   => null,
			'premium'     => null,
		);
		if ( 'USD' === $currency ) {
			return array_merge(
				$base,
				array(
					'ok'        => true,
					'rate'      => 1.0,
					'kind'      => 'usd',
					'source'    => __( 'USD store: 1:1', 'hashnut-crypto-for-woocommerce' ),
					'source_id' => 'usd',
				)
			);
		}
		if ( self::is_denied( $currency ) ) {
			return array_merge(
				$base,
				array(
					'error'  => self::denied_text( $currency ),
					'denied' => true,
				)
			);
		}
		if ( ! self::is_supported( $currency ) ) {
			/* translators: %s: currency code. */
			return array_merge( $base, array( 'error' => sprintf( __( 'HashNut can’t price orders in %s.', 'hashnut-crypto-for-woocommerce' ), $currency ) ) );
		}

		$fb               = self::fallback_info();
		$base['fallback'] = $fb;
		$adjust           = (float) HashNut_WC_Plugin::setting( 'rate_adjustment' );

		if ( 'manual' === HashNut_WC_Plugin::setting( 'rate_mode' ) ) {
			if ( $fb['rate'] > 0 ) {
				return array_merge(
					$base,
					array(
						'ok'        => true,
						'rate'      => $fb['rate'],
						'kind'      => 'manual',
						'source'    => __( 'Manual rate', 'hashnut-crypto-for-woocommerce' ),
						'source_id' => 'manual',
						'updated'   => $fb['changed'],
					)
				);
			}
			return array_merge( $base, array( 'error' => __( 'Manual rate is selected but no rate is set.', 'hashnut-crypto-for-woocommerce' ) ) );
		}

		$m = self::market_rate( $currency );
		if ( $m['ok'] ) {
			$kind = ( 'hashnut' === $m['via'] && 'last_good' === $m['rule'] ) ? 'last_known' : 'market';
			return array_merge(
				$base,
				array(
					'ok'          => true,
					'rate'        => self::adjust( $m['rate'], $adjust ),
					'kind'        => $kind,
					'source'      => $m['source'],
					'source_id'   => $m['source_id'],
					'market_rate' => $m['rate'],
					'updated'     => $m['updated'],
					'error'       => $m['error'],
					'warning'     => $m['warning'],
					'sources'     => $m['sources'],
					'spread_pct'  => $m['spread_pct'],
					'reference'   => isset( $m['reference'] ) ? $m['reference'] : null,
					'premium'     => isset( $m['premium'] ) ? $m['premium'] : null,
				)
			);
		}

		$last = self::last_good( $currency );
		if ( $last ) {
			return array_merge(
				$base,
				array(
					'ok'          => true,
					'rate'        => self::adjust( (float) $last['rate'], $adjust ),
					'kind'        => 'last_known',
					/* translators: %s: rate source name, e.g. CoinGecko. */
					'source'      => sprintf( __( '%s (last known rate)', 'hashnut-crypto-for-woocommerce' ), $last['source'] ),
					'source_id'   => 'last_good:' . ( isset( $last['source_id'] ) ? $last['source_id'] : strtolower( (string) $last['source'] ) ),
					'market_rate' => (float) $last['rate'],
					'updated'     => (int) $last['updated'],
					'error'       => $m['error'],
					'warning'     => $m['warning'],
					'sources'     => $m['sources'],
					'spread_pct'  => $m['spread_pct'],
				)
			);
		}

		if ( $fb['rate'] > 0 && ! $fb['stale'] ) {
			self::note_fallback_used( $currency, $fb, $m['error'] );
			return array_merge(
				$base,
				array(
					'ok'        => true,
					'rate'      => $fb['rate'],
					'kind'      => 'fallback',
					'source'    => __( 'Fallback rate (market sources unavailable)', 'hashnut-crypto-for-woocommerce' ),
					'source_id' => 'fallback',
					'updated'   => $fb['changed'],
					'error'     => $m['error'],
					'warning'   => $m['warning'],
					'sources'   => $m['sources'],
				)
			);
		}
		$err = $m['error'] ? $m['error'] : __( 'No exchange rate available.', 'hashnut-crypto-for-woocommerce' );
		if ( $fb['stale'] ) {
			$err .= ' ' . __( 'Fallback rate is more than 7 days old, so it isn’t used.', 'hashnut-crypto-for-woocommerce' );
		}
		return array_merge(
			$base,
			array(
				'error'   => trim( $err ),
				'warning' => $m['warning'],
				'sources' => $m['sources'],
				'paused'  => ! empty( $m['paused'] ) || 'NGN' !== $currency, // 0.3.6: other currencies with no rate show "Rates for X are paused".
			)
		);
	}

	/**
	 * The fallback rate was used: remember it (admin notice for 24 hours) and email the store admin at most once a day.
	 *
	 * @param string $currency Currency.
	 * @param array  $fb       fallback_info().
	 * @param string $error    Why the market rate failed.
	 */
	private static function note_fallback_used( $currency, array $fb, $error ) {
		update_option(
			'hashnut_wc_fallback_used',
			array(
				'at'       => time(),
				'currency' => $currency,
				'rate'     => $fb['rate'],
				'error'    => (string) $error,
			),
			false
		);
		$last_mail = (int) get_option( 'hashnut_wc_fallback_mail_at', 0 );
		if ( time() - $last_mail < self::FALLBACK_MAIL_GAP ) {
			return;
		}
		update_option( 'hashnut_wc_fallback_mail_at', time(), false );
		$to = (string) get_option( 'admin_email' );
		if ( '' === $to ) {
			return;
		}
		$store = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: store name. */
		$subject = sprintf( __( '[%s] HashNut is using your fallback exchange rate', 'hashnut-crypto-for-woocommerce' ), $store );
		$lines   = array(
			/* translators: 1: rate, e.g. "1 USD = 1,373 NGN", 2: days since it was changed. */
			sprintf( __( 'The market rate sources didn’t answer, so new crypto orders are priced with your fallback rate: %1$s (last changed %2$s days ago).', 'hashnut-crypto-for-woocommerce' ), self::rate_label( $fb['rate'], $currency ), HashNut_WC_Time::number( $fb['age'] / DAY_IN_SECONDS, 1 ) ),
			/* translators: %s: error from the rate sources. */
			sprintf( __( 'Why: %s', 'hashnut-crypto-for-woocommerce' ), '' !== $error ? $error : __( 'no answer', 'hashnut-crypto-for-woocommerce' ) ),
			__( 'Check that the fallback rate is still close to the market. After 7 days without a change it is no longer used, and HashNut is hidden at checkout until a market rate is available.', 'hashnut-crypto-for-woocommerce' ),
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . HashNut_WC_Plugin::GATEWAY_ID ),
		);
		wp_mail( $to, $subject, implode( "\n\n", $lines ) );
		HashNut_WC_Plugin::log( 'Fallback exchange rate used; admin emailed.', 'warning' );
	}

	/**
	 * Apply the merchant's percentage to a market rate (store currency per 1 USD).
	 * −2 → 1 USD counts as 2% fewer units of store currency, so the USD amount (store total ÷ rate) goes up by
	 * 1 ÷ 0.98 − 1 ≈ 2.04%: buyers pay about 2% more. +2 → they pay about 2% less (1 − 1 ÷ 1.02 ≈ 1.96%).
	 *
	 * @param float $rate    Market rate.
	 * @param float $percent Adjustment in percent.
	 * @return float
	 */
	public static function adjust( $rate, $percent ) {
		$percent = max( -50.0, min( 50.0, (float) $percent ) );
		return (float) $rate * ( 1 + $percent / 100 );
	}

	/**
	 * Store-currency amount → USD (the HashNut order amount), rounded UP to the cent (HashNut amounts have 2 decimals;
	 * never undercharge). USDT and USDC both count 1:1.
	 *
	 * @param float $amount Amount in store currency.
	 * @param float $rate   Store currency per 1 USD.
	 * @return float
	 */
	public static function to_usd( $amount, $rate ) {
		if ( $rate <= 0 ) {
			return 0.0;
		}
		$cents = (int) ceil( round( (float) $amount / (float) $rate * 100, 6 ) );
		return (float) max( 1, $cents ) / 100;
	}

	/**
	 * Old name of to_usd() (0.1.x), kept so custom code calling it keeps working.
	 *
	 * @param float $amount Amount in store currency.
	 * @param float $rate   Store currency per 1 USD.
	 * @return float
	 */
	public static function to_usdt( $amount, $rate ) {
		return self::to_usd( $amount, $rate );
	}

	/**
	 * "1 USD = 1,620 NGN" (2 decimals only when needed).
	 *
	 * @param float  $rate     Rate.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function rate_label( $rate, $currency ) {
		return '1 USD = ' . self::rate_number( $rate ) . ' ' . $currency;
	}

	/**
	 * A rate for notes (not translated, no locale): 1,373.31 (10 and up, 2 decimals — same as before 0.3.6);
	 * 0.921345 (below 10: up to 6 decimals, trailing zeros dropped — EUR, KWD and similar).
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	public static function rate_plain( $rate ) {
		$rate = (float) $rate;
		if ( $rate >= 10 || abs( $rate - round( $rate, 2 ) ) < 1e-9 ) {
			return number_format( $rate, 2, '.', ',' ); // Same as before 0.3.6 (NGN, USD 1.00).
		}
		return rtrim( rtrim( number_format( $rate, 6, '.', ',' ), '0' ), '.' );
	}

	/**
	 * A rate for people to read: 1,620 / 1,620.50 (10 and up, 2 decimals only when needed); 7.1234 / 0.9213 (below 10,
	 * 4 decimals — EUR, KWD and similar would read 0.92 / 0.31 otherwise). Display only; orders use the full rate.
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	public static function rate_number( $rate ) {
		$rate = (float) $rate;
		if ( $rate < 10 && abs( $rate - round( $rate ) ) >= 0.00005 ) {
			return HashNut_WC_Time::number( $rate, 4 );
		}
		$dec = ( abs( $rate - round( $rate ) ) < 0.005 ) ? 0 : 2;
		return HashNut_WC_Time::number( $rate, $dec );
	}

	/**
	 * Clear caches (settings saved / "Refresh rate").
	 */
	public static function clear_cache() {
		// 0.3.6: the store currency plus NGN / USD (no HTTP call for HashNut's whole list here).
		$list = array( 'NGN', 'USD' );
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$list[] = strtoupper( get_woocommerce_currency() );
		}
		delete_transient( 'hashnut_wc_hn_currencies' );
		foreach ( array_unique( $list ) as $c ) {
			delete_transient( 'hashnut_wc_rate_' . strtolower( $c ) );
			delete_transient( 'hashnut_wc_hn_rate_' . strtolower( $c ) );
		}
		self::$memo = array();
	}

	/**
	 * Forget this request's memo only (tests: the next quote() reads the cached rate again).
	 */
	public static function reset_memo() {
		self::$memo = array();
	}
}
