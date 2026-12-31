<?php
/**
 * Times and numbers shown by the plugin, always in English.
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's own text is English whatever the site language is (0.3.6). WordPress's time helpers
 * (human_time_diff, date_i18n, wp_date, number_format_i18n) follow the site language, so a Chinese site showed
 * "20 分 ago" next to English text. These helpers never translate: month names and units are fixed English,
 * times are in the site's time zone (Settings → General).
 */
class HashNut_WC_Time {

	/**
	 * How long ago, as a plain duration: "5 seconds", "20 minutes", "1 hour", "3 days". Drop-in for
	 * human_time_diff( $ts ) (the caller adds "ago").
	 *
	 * @param int      $ts  Unix time.
	 * @param int|null $now Unix time to compare with (default: now).
	 * @return string
	 */
	public static function diff( $ts, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$secs  = abs( $now - (int) $ts );
		$steps = array(
			array( YEAR_IN_SECONDS, 'year' ),
			array( MONTH_IN_SECONDS, 'month' ),
			array( WEEK_IN_SECONDS, 'week' ),
			array( DAY_IN_SECONDS, 'day' ),
			array( HOUR_IN_SECONDS, 'hour' ),
			array( MINUTE_IN_SECONDS, 'minute' ),
		);
		foreach ( $steps as $step ) {
			if ( $secs >= $step[0] ) {
				return self::unit( max( 1, (int) round( $secs / $step[0] ) ), $step[1] );
			}
		}
		return self::unit( max( 1, $secs ), 'second' );
	}

	/**
	 * "20 minutes ago".
	 *
	 * @param int      $ts  Unix time.
	 * @param int|null $now Unix time to compare with (default: now).
	 * @return string
	 */
	public static function ago( $ts, $now = null ) {
		return self::diff( $ts, $now ) . ' ago';
	}

	/**
	 * "Dec 14, 2026, 9:55 AM" in the site's time zone.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function datetime( $ts ) {
		return self::local( $ts )->format( 'M j, Y, g:i A' );
	}

	/**
	 * "Dec 14, 2026" in the site's time zone.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function date( $ts ) {
		return self::local( $ts )->format( 'M j, Y' );
	}

	/**
	 * A number with "," thousands and "." decimals (number_format_i18n follows the site language).
	 *
	 * @param float $n        Number.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	public static function number( $n, $decimals = 0 ) {
		return number_format( (float) $n, max( 0, (int) $decimals ), '.', ',' );
	}

	/**
	 * Unix time in the site's time zone. DateTime::format() never translates month or day names.
	 *
	 * @param int $ts Unix time.
	 * @return DateTimeImmutable
	 */
	private static function local( $ts ) {
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		return ( new DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz );
	}

	/**
	 * "1 minute" / "20 minutes".
	 *
	 * @param int    $n    Count.
	 * @param string $unit Singular unit.
	 * @return string
	 */
	private static function unit( $n, $unit ) {
		return $n . ' ' . $unit . ( 1 === $n ? '' : 's' );
	}
}
