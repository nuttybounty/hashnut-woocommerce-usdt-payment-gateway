<?php
/**
 * Minimal HashNut API client (/v1).
 *
 * @package HashNut_Crypto_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the HashNut merchant API with a secret key.
 */
class HashNut_WC_API {

	/**
	 * API root ending in /v1.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Secret key (sk_test_… / sk_live_…). Never logged.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Constructor.
	 *
	 * @param string $base_url API base URL from settings.
	 * @param string $key      Secret key.
	 */
	public function __construct( $base_url, $key ) {
		$this->base = self::api_root( $base_url );
		$this->key  = $key;
	}

	/**
	 * Normalize the configured base URL to the /v1 root.
	 * "https://host" → "https://host/v1"; "https://host/demo-api" → "https://host/demo-api/v1"; "…/v1" stays.
	 *
	 * @param string $base_url Base URL.
	 * @return string
	 */
	public static function api_root( $base_url ) {
		$base = untrailingslashit( trim( (string) $base_url ) );
		if ( ! preg_match( '#/v1$#', $base ) ) {
			$base .= '/v1';
		}
		return $base;
	}

	/**
	 * Create an order.
	 *
	 * @param array  $body            Request body.
	 * @param string $idempotency_key Idempotency-Key header.
	 * @return array|WP_Error Order object.
	 */
	public function create_order( array $body, $idempotency_key ) {
		return $this->request( 'POST', '/orders', $body, $idempotency_key );
	}

	/**
	 * Get an order.
	 *
	 * @param string $id HashNut order id.
	 * @return array|WP_Error
	 */
	public function get_order( $id ) {
		return $this->request( 'GET', '/orders/' . rawurlencode( $id ) );
	}

	/**
	 * Cancel an order that hasn't received money.
	 *
	 * @param string $id HashNut order id.
	 * @return array|WP_Error
	 */
	public function cancel_order( $id ) {
		return $this->request( 'POST', '/orders/' . rawurlencode( $id ) . '/cancel', array() );
	}

	/**
	 * Check in with HashNut (0.3.4): a cheap read-only request with the API key, so HashNut's Apps page shows this
	 * store as Connected and the installed version right after activation, an update or saving the settings — not
	 * only after the next order. Failures are ignored on purpose (nothing is shown, the store is not affected).
	 *
	 * @return void
	 */
	public function ping() {
		wp_remote_get(
			$this->base . '/orders?limit=1',
			array(
				'timeout' => 3,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
					'User-Agent'    => 'HashNut-Crypto-for-WooCommerce/' . HASHNUT_WC_VERSION . '; ' . home_url( '/' ),
				),
			)
		);
	}

	/**
	 * Send a request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $path   Path under /v1.
	 * @param array|null  $body   JSON body.
	 * @param string|null $idem   Idempotency key.
	 * @return array|WP_Error Decoded JSON on 2xx.
	 */
	private function request( $method, $path, $body = null, $idem = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'HashNut-Crypto-for-WooCommerce/' . HASHNUT_WC_VERSION . '; ' . home_url( '/' ),
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		if ( $idem ) {
			$args['headers']['Idempotency-Key'] = $idem;
		}

		$url = $this->base . $path;
		HashNut_WC_Plugin::log( sprintf( 'API %s %s', $method, $path ), 'debug' );
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			HashNut_WC_Plugin::log( sprintf( 'API %s %s failed: %s', $method, $path, $res->get_error_message() ), 'error' );
			return new WP_Error( 'hashnut_wc_unreachable', $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$err     = is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();
			$message = isset( $err['message'] ) ? (string) $err['message'] : 'HTTP ' . $code;
			$ecode   = isset( $err['code'] ) ? (string) $err['code'] : 'http_' . $code;
			HashNut_WC_Plugin::log( sprintf( 'API %s %s → %d %s: %s', $method, $path, $code, $ecode, $message ), 'error' );
			return new WP_Error(
				'hashnut_wc_api_error',
				$message,
				array(
					'status' => $code,
					'code'   => $ecode,
				)
			);
		}
		if ( ! is_array( $data ) ) {
			HashNut_WC_Plugin::log( sprintf( 'API %s %s → %d with a non-JSON body', $method, $path, $code ), 'error' );
			return new WP_Error( 'hashnut_wc_bad_response', 'Unexpected response from HashNut.' );
		}
		return $data;
	}
}
