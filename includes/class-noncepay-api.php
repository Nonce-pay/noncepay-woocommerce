<?php
/**
 * Client for the NoncePay HTTP API.
 *
 * @package NoncePay
 */

defined( 'ABSPATH' ) || exit;

/**
 * API client. Every method returns the decoded response array or a WP_Error.
 */
final class NoncePay_API {

	const BASE_URL = 'https://api.noncepay.app';

	const PUBKEY_OPTION = 'noncepay_pubkey';

	const PUBKEY_RETRY = 'noncepay_pubkey_retry';

	/**
	 * Creates (or returns the existing) payment address for a webhook URL.
	 *
	 * @param string $ticker      Ticker route, such as trc20/usdt.
	 * @param string $webhook_url Webhook URL.
	 * @param string $address     Merchant wallet.
	 * @param array  $metadata    String values echoed in every event.
	 * @return array|WP_Error
	 */
	public static function create( $ticker, $webhook_url, $address, $metadata ) {
		list( $asset, $network ) = NoncePay_Coins::pair( $ticker );
		return self::request(
			'POST',
			'/v2/addresses',
			array(
				'asset'           => $asset,
				'network'         => $network,
				'destination'     => $address,
				'webhook_url'     => $webhook_url,
				'notify_detected' => true,
				'metadata'        => $metadata,
			)
		);
	}

	/**
	 * Converts a fiat amount into the coin.
	 *
	 * @param string $ticker   Ticker route.
	 * @param string $value    Decimal amount.
	 * @param string $currency Fiat code.
	 * @return array|WP_Error
	 */
	public static function convert( $ticker, $value, $currency ) {
		list( $asset, $network ) = NoncePay_Coins::pair( $ticker );
		return self::request(
			'GET',
			'/v2/convert',
			array(
				'amount'  => $value,
				'from'    => strtolower( $currency ),
				'to'      => $asset,
				'network' => $network,
			)
		);
	}

	/**
	 * Returns a PNG QR code for an address and amount.
	 *
	 * @param string $ticker  Ticker route.
	 * @param string $address Payment address.
	 * @param string $value   Coin amount.
	 * @param int    $size    Pixels.
	 * @return string|WP_Error PNG bytes.
	 */
	public static function qrcode( $ticker, $address, $value, $size = 300 ) {
		list( , $network ) = NoncePay_Coins::pair( $ticker );
		$response          = wp_remote_get(
			self::url(
				'/v2/qrcode',
				array(
					'network' => $network,
					'address' => $address,
					'amount'  => $value,
					'size'    => $size,
				)
			),
			array(
				'timeout'    => 15,
				'user-agent' => 'NoncePay-for-WooCommerce/' . NONCEPAY_VERSION,
			)
		);
		$body = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || "\x89PNG" !== substr( $body, 0, 4 ) ) {
			NoncePay_Logger::error( 'NoncePay API /v2/qrcode returned no PNG.' );
			return new WP_Error( 'noncepay_bad_response', 'No QR code' );
		}
		return $body;
	}

	/**
	 * Returns every supported asset.
	 *
	 * @return array|WP_Error
	 */
	public static function assets() {
		return self::request( 'GET', '/v2/assets' );
	}

	/**
	 * Returns the PEM public key that signs callbacks.
	 *
	 * Sites may pin the key by defining NONCEPAY_PUBLIC_KEY_PEM in wp-config.php.
	 *
	 * @param bool $refresh Fetch it again even when cached.
	 * @return string Empty when unavailable.
	 */
	public static function public_key( $refresh = false ) {
		if ( defined( 'NONCEPAY_PUBLIC_KEY_PEM' ) && is_string( NONCEPAY_PUBLIC_KEY_PEM ) && '' !== NONCEPAY_PUBLIC_KEY_PEM ) {
			return NONCEPAY_PUBLIC_KEY_PEM;
		}
		$cached = get_option( self::PUBKEY_OPTION );
		if ( is_array( $cached ) && ! empty( $cached['pem'] ) && ( ! $refresh || time() - (int) $cached['fetched_at'] < HOUR_IN_SECONDS ) ) {
			return (string) $cached['pem'];
		}
		$fallback = is_array( $cached ) && ! empty( $cached['pem'] ) ? (string) $cached['pem'] : '';
		if ( get_transient( self::PUBKEY_RETRY ) ) {
			return $fallback;
		}
		$response = self::request( 'GET', '/v2/public-key' );
		if ( is_wp_error( $response ) || empty( $response['pem'] ) || ! is_string( $response['pem'] ) ) {
			NoncePay_Logger::error( 'Could not fetch the NoncePay public key.' );
			set_transient( self::PUBKEY_RETRY, 1, 15 * MINUTE_IN_SECONDS );
			return $fallback;
		}
		update_option(
			self::PUBKEY_OPTION,
			array(
				'pem'        => $response['pem'],
				'fetched_at' => time(),
			),
			false
		);
		return $response['pem'];
	}

	/**
	 * Whether the public key is pinned in wp-config.php.
	 *
	 * @return bool
	 */
	public static function public_key_is_pinned() {
		return defined( 'NONCEPAY_PUBLIC_KEY_PEM' ) && is_string( NONCEPAY_PUBLIC_KEY_PEM ) && '' !== NONCEPAY_PUBLIC_KEY_PEM;
	}

	/**
	 * Performs a request: GET with query parameters, POST with a JSON body.
	 *
	 * @param string $method GET or POST.
	 * @param string $path   Path without trailing slash.
	 * @param array  $params Query parameters (GET) or JSON body (POST).
	 * @return array|WP_Error Errors carry the API error code and param in their data.
	 */
	private static function request( $method, $path, $params = array() ) {
		$args = array(
			'method'     => $method,
			'timeout'    => 15,
			'user-agent' => 'NoncePay-for-WooCommerce/' . NONCEPAY_VERSION,
			'headers'    => array( 'Accept' => 'application/json' ),
		);
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $params );
		}
		$response = wp_remote_request( self::url( $path, 'GET' === $method ? $params : array() ), $args );

		if ( is_wp_error( $response ) ) {
			NoncePay_Logger::error( sprintf( 'NoncePay API %s unreachable: %s', $path, $response->get_error_message() ) );
			return new WP_Error( 'noncepay_unreachable', __( 'The crypto payment service is unreachable. Please try again in a moment.', 'noncepay-for-woocommerce' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			NoncePay_Logger::error( sprintf( 'NoncePay API %s answered HTTP %d with a non-JSON body.', $path, $code ) );
			return new WP_Error( 'noncepay_bad_response', __( 'The crypto payment service returned an unexpected response. Please try again in a moment.', 'noncepay-for-woocommerce' ) );
		}

		if ( $code < 200 || $code > 299 ) {
			$error = isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
			$api   = isset( $error['code'] ) && is_string( $error['code'] ) ? $error['code'] : '';
			$text  = isset( $error['message'] ) && is_string( $error['message'] ) ? $error['message'] : 'HTTP ' . $code;
			$param = isset( $error['param'] ) && is_string( $error['param'] ) ? $error['param'] : '';
			NoncePay_Logger::error( sprintf( 'NoncePay API %s error (HTTP %d, %s%s): %s', $path, $code, $api, '' !== $param ? ', ' . $param : '', $text ) );
			return new WP_Error(
				'noncepay_api_error',
				$text,
				array(
					'status' => $code,
					'code'   => $api,
					'param'  => $param,
				)
			);
		}

		NoncePay_Logger::debug( sprintf( 'NoncePay API %s OK.', $path ) );
		return $body;
	}

	/**
	 * Full API URL.
	 *
	 * @param string $path  Path.
	 * @param array  $query Query parameters.
	 * @return string
	 */
	private static function url( $path, $query = array() ) {
		$url = untrailingslashit( (string) apply_filters( 'noncepay_api_base_url', self::BASE_URL ) ) . $path;
		return $query ? $url . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : $url;
	}

	/**
	 * API error code of a failed request, such as webhook_url_in_use.
	 *
	 * @param WP_Error $error Error returned by a request.
	 * @return string
	 */
	public static function error_code( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
	}
}
