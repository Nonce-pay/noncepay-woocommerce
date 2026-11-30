<?php
/**
 * Fake NoncePay API v2 for the integration tests, served by `php -S` in the fakeapi service.
 * Every request is appended to /tmp/fake-api.log as one JSON line; addresses are kept in /tmp/fake-api.json
 * so the same webhook URL with another destination answers 409 webhook_url_in_use, as the real API.
 *
 * @package NoncePay
 */

$noncepay_path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$noncepay_method = $_SERVER['REQUEST_METHOD'];
$noncepay_body   = file_get_contents( 'php://input' );
parse_str( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY ), $noncepay_query );
file_put_contents( '/tmp/fake-api.log', json_encode( array( $noncepay_method, $_SERVER['REQUEST_URI'], $noncepay_body ) ) . "\n", FILE_APPEND );

function noncepay_fake_json( $status, $body ) {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $body );
	exit;
}

function noncepay_fake_error( $status, $code, $param = null ) {
	noncepay_fake_json(
		$status,
		array(
			'error' => array(
				'code'    => $code,
				'message' => $code,
				'param'   => $param,
			),
		)
	);
}

$noncepay_assets = array(
	array( 'usdt', 'tron', '10', 6 ),
	array( 'trx', 'tron', '10', 6 ),
	array( 'usdt', 'bsc', '1', 18 ),
	array( 'bnb', 'bsc', '0.001', 18 ),
	array( 'usdc', 'solana', '1', 6 ),
	array( 'btc', 'bitcoin', '0.00008', 8 ),
	array( 'eth', 'ethereum', '0.0015', 18 ),
);

switch ( true ) {
	case 'GET' === $noncepay_method && '/v2/assets' === $noncepay_path:
		$noncepay_data = array();
		foreach ( $noncepay_assets as $noncepay_asset ) {
			$noncepay_data[] = array(
				'object'         => 'asset',
				'asset'          => $noncepay_asset[0],
				'network'        => $noncepay_asset[1],
				'decimals'       => $noncepay_asset[3],
				'minimum_amount' => $noncepay_asset[2],
			);
		}
		noncepay_fake_json(
			200,
			array(
				'data'        => $noncepay_data,
				'next_cursor' => null,
			)
		);
		// No break: noncepay_fake_json exits.
	case 'GET' === $noncepay_method && '/v2/convert' === $noncepay_path:
		if ( 'isk' === ( $noncepay_query['from'] ?? '' ) ) {
			noncepay_fake_error( 400, 'invalid_currency', 'from' );
		}
		// 1 fiat unit = 1 coin, so the quoted amount is the order total.
		noncepay_fake_json(
			200,
			array(
				'object'           => 'conversion',
				'amount'           => $noncepay_query['amount'],
				'from'             => $noncepay_query['from'],
				'to'               => $noncepay_query['to'],
				'network'          => $noncepay_query['network'],
				'converted_amount' => $noncepay_query['amount'],
				'rate'             => '1',
			)
		);
		// No break: noncepay_fake_json exits.
	case 'GET' === $noncepay_method && '/v2/qrcode' === $noncepay_path:
		header( 'Content-Type: image/png' );
		echo base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
		exit;
	case 'GET' === $noncepay_method && '/v2/public-key' === $noncepay_path:
		noncepay_fake_json(
			200,
			array(
				'object' => 'public_key',
				'pem'    => file_get_contents( '/test-keys/public.pem' ),
			)
		);
		// No break: noncepay_fake_json exits.
	case 'POST' === $noncepay_method && '/v2/addresses' === $noncepay_path:
		$noncepay_req = json_decode( $noncepay_body, true );
		if ( 'application/json' !== ( $_SERVER['CONTENT_TYPE'] ?? '' ) || ! is_array( $noncepay_req ) ) {
			noncepay_fake_error( 400, 'invalid_request' );
		}
		if ( 'TBadWalletBadWalletBadWalletBadWa' === $noncepay_req['destination'] ) {
			noncepay_fake_error( 400, 'invalid_destination', 'destination' );
		}
		$noncepay_store = is_readable( '/tmp/fake-api.json' ) ? json_decode( file_get_contents( '/tmp/fake-api.json' ), true ) : array();
		$noncepay_key   = $noncepay_req['network'] . ' ' . $noncepay_req['webhook_url'];
		$noncepay_seed  = substr( md5( $noncepay_key ), 0, 22 );
		$noncepay_new   = ! isset( $noncepay_store[ $noncepay_key ] );
		if ( ! $noncepay_new && $noncepay_store[ $noncepay_key ] !== $noncepay_req ) {
			noncepay_fake_error( 409, 'webhook_url_in_use', 'webhook_url' );
		}
		$noncepay_store[ $noncepay_key ] = $noncepay_req;
		file_put_contents( '/tmp/fake-api.json', json_encode( $noncepay_store ) );
		$noncepay_min = '1';
		foreach ( $noncepay_assets as $noncepay_asset ) {
			if ( $noncepay_asset[0] === $noncepay_req['asset'] && $noncepay_asset[1] === $noncepay_req['network'] ) {
				$noncepay_min = $noncepay_asset[2];
			}
		}
		noncepay_fake_json(
			$noncepay_new ? 201 : 200,
			array(
				'object'          => 'address',
				'id'              => 'addr_' . $noncepay_seed,
				'deposit_address' => 'TDeposit' . $noncepay_seed . 'xxxx',
				'asset'           => $noncepay_req['asset'],
				'network'         => $noncepay_req['network'],
				'destination'     => array(
					array(
						'address' => $noncepay_req['destination'],
						'share'   => '1',
					),
				),
				'webhook_url'     => $noncepay_req['webhook_url'],
				'notify_detected' => true,
				'minimum_amount'  => $noncepay_min,
				'metadata'        => $noncepay_req['metadata'] ?? array(),
			)
		);
		// No break: noncepay_fake_json exits.
	default:
		noncepay_fake_error( 404, 'not_found' );
}
