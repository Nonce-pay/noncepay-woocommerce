<?php
/**
 * Supported coins, read from the API's /v2/assets route and keyed by their v1 ticker route.
 *
 * @package NoncePay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coin catalogue.
 */
final class NoncePay_Coins {

	const TRANSIENT = 'noncepay_info';

	const FALLBACK_OPTION = 'noncepay_info_cache';

	/**
	 * API network => ticker route prefix. Wallet settings and order meta keep the routes.
	 */
	const PREFIXES = array(
		'ethereum'    => 'erc20',
		'bsc'         => 'bep20',
		'polygon'     => 'polygon',
		'base'        => 'base',
		'arbitrum'    => 'arbitrum',
		'optimism'    => 'optimism',
		'avalanche'   => 'avax-c',
		'tron'        => 'trc20',
		'solana'      => 'sol',
		'bitcoin'     => 'btc',
		'litecoin'    => 'ltc',
		'bitcoincash' => 'bch',
		'dogecoin'    => 'doge',
	);

	/**
	 * Native coins whose route has no prefix: route => API network.
	 */
	const BARE = array(
		'eth'  => 'ethereum',
		'trx'  => 'tron',
		'btc'  => 'bitcoin',
		'ltc'  => 'litecoin',
		'bch'  => 'bitcoincash',
		'doge' => 'dogecoin',
	);

	const POPULAR = array(
		'trc20/usdt',
		'bep20/usdt',
		'erc20/usdt',
		'base/usdc',
		'polygon/usdc',
		'arbitrum/usdc',
		'sol/usdc',
		'btc',
		'eth',
		'ltc',
		'trx',
		'sol/sol',
		'bep20/bnb',
		'doge',
	);

	/**
	 * Returns every supported coin keyed by ticker route, popular coins first.
	 *
	 * Each coin: ticker, symbol, network, network_label, minimum (decimal string or '').
	 *
	 * @return array
	 */
	public static function all() {
		$coins = get_transient( self::TRANSIENT );
		if ( false === $coins ) {
			$coins = self::fetch();
		}
		if ( ! is_array( $coins ) || ! $coins ) {
			$fallback = get_option( self::FALLBACK_OPTION );
			$coins    = is_array( $fallback ) && $fallback ? $fallback : self::defaults();
		}

		foreach ( $coins as $ticker => $coin ) {
			$coins[ $ticker ]['network_label'] = self::network_label( $coin['network'] );
		}

		$sorted = array();
		foreach ( self::POPULAR as $ticker ) {
			if ( isset( $coins[ $ticker ] ) ) {
				$sorted[ $ticker ] = $coins[ $ticker ];
			}
		}
		return $sorted + $coins;
	}

	/**
	 * Returns one coin, or null.
	 *
	 * @param string $ticker Ticker route.
	 * @return array|null
	 */
	public static function get( $ticker ) {
		$coins = self::all();
		return isset( $coins[ $ticker ] ) ? $coins[ $ticker ] : null;
	}

	/**
	 * Underscore form used in callbacks (trc20_usdt).
	 *
	 * @param string $ticker Ticker route.
	 * @return string
	 */
	public static function callback_coin( $ticker ) {
		return str_replace( '/', '_', $ticker );
	}

	/**
	 * API asset and network of a ticker route: trc20/usdt => usdt, tron.
	 *
	 * @param string $ticker Ticker route.
	 * @return array{0: string, 1: string}
	 */
	public static function pair( $ticker ) {
		if ( isset( self::BARE[ $ticker ] ) ) {
			return array( $ticker, self::BARE[ $ticker ] );
		}
		$parts   = explode( '/', $ticker, 2 );
		$network = array_search( $parts[0], self::PREFIXES, true );
		return array( isset( $parts[1] ) ? $parts[1] : '', false === $network ? '' : $network );
	}

	/**
	 * Ticker route of an API asset and network: usdt, tron => trc20/usdt.
	 *
	 * @param string $asset   API asset.
	 * @param string $network API network.
	 * @return string Empty for an unknown network.
	 */
	public static function route( $asset, $network ) {
		if ( isset( self::BARE[ $asset ] ) && self::BARE[ $asset ] === $network ) {
			return $asset;
		}
		return isset( self::PREFIXES[ $network ] ) ? self::PREFIXES[ $network ] . '/' . $asset : '';
	}

	/**
	 * Human label, such as "USDT (Tron TRC-20)".
	 *
	 * @param array $coin Coin.
	 * @return string
	 */
	public static function label( $coin ) {
		/* translators: 1: coin symbol, 2: network name */
		return sprintf( __( '%1$s (%2$s)', 'noncepay-for-woocommerce' ), $coin['symbol'], $coin['network_label'] );
	}

	/**
	 * Whether a wallet address looks valid for a coin's chain. The API validates it for real at checkout.
	 *
	 * @param string $ticker  Ticker route.
	 * @param string $address Address.
	 * @return bool
	 */
	public static function looks_valid( $ticker, $address ) {
		switch ( self::family( $ticker ) ) {
			case 'evm':
				return (bool) preg_match( '/^0x[0-9a-fA-F]{40}$/', $address );
			case 'tron':
				return (bool) preg_match( '/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address );
			case 'solana':
				return (bool) preg_match( '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address );
			default:
				return (bool) preg_match( '/^(bitcoincash:)?[0-9A-Za-z]{25,90}$/', $address );
		}
	}

	/**
	 * Address family of a ticker.
	 *
	 * @param string $ticker Ticker route.
	 * @return string evm, tron, solana or utxo.
	 */
	public static function family( $ticker ) {
		$network = strtok( $ticker, '/' );
		if ( in_array( $network, array( 'trx', 'trc20' ), true ) ) {
			return 'tron';
		}
		if ( 'sol' === $network ) {
			return 'solana';
		}
		if ( in_array( $network, array( 'btc', 'ltc', 'bch', 'doge' ), true ) ) {
			return 'utxo';
		}
		return 'evm';
	}

	/**
	 * Fetches /v2/assets and caches the reduced catalogue.
	 *
	 * @return array
	 */
	private static function fetch() {
		$assets = NoncePay_API::assets();
		if ( is_wp_error( $assets ) || ! isset( $assets['data'] ) || ! is_array( $assets['data'] ) ) {
			set_transient( self::TRANSIENT, array(), 5 * MINUTE_IN_SECONDS );
			return array();
		}

		$coins = array();
		foreach ( $assets['data'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['asset'], $entry['network'] ) || ! is_string( $entry['asset'] ) || ! is_string( $entry['network'] ) || ! preg_match( '/^[a-z0-9.]+$/', $entry['asset'] ) ) {
				continue;
			}
			$ticker = self::route( $entry['asset'], $entry['network'] );
			if ( '' !== $ticker ) {
				$coins[ $ticker ] = self::coin( $ticker, strtok( $ticker, '/' ), strtoupper( $entry['asset'] ), $entry );
			}
		}

		if ( $coins ) {
			set_transient( self::TRANSIENT, $coins, HOUR_IN_SECONDS );
			update_option( self::FALLBACK_OPTION, $coins, false );
		}
		return $coins;
	}

	/**
	 * Builds a coin entry.
	 *
	 * @param string $ticker  Ticker route.
	 * @param string $network Route prefix.
	 * @param string $symbol  Display symbol.
	 * @param array  $data    /v2/assets entry.
	 * @return array
	 */
	private static function coin( $ticker, $network, $symbol, $data ) {
		$minimum = NoncePay_Decimal::parse( isset( $data['minimum_amount'] ) ? $data['minimum_amount'] : null );
		return array(
			'ticker'        => $ticker,
			'symbol'        => sanitize_text_field( $symbol ),
			'network'       => $network,
			'minimum'       => null === $minimum ? '' : $minimum,
		);
	}

	/**
	 * Built-in list used when /v2/assets has never been reachable.
	 *
	 * @return array
	 */
	private static function defaults() {
		$symbols = array(
			'trc20/usdt'    => 'USDT',
			'bep20/usdt'    => 'USDT',
			'erc20/usdt'    => 'USDT',
			'base/usdc'     => 'USDC',
			'polygon/usdc'  => 'USDC',
			'arbitrum/usdc' => 'USDC',
			'sol/usdc'      => 'USDC',
			'btc'           => 'BTC',
			'eth'           => 'ETH',
			'ltc'           => 'LTC',
			'trx'           => 'TRX',
			'sol/sol'       => 'SOL',
			'bep20/bnb'     => 'BNB',
			'doge'          => 'DOGE',
		);
		$coins   = array();
		foreach ( $symbols as $ticker => $symbol ) {
			$network          = strtok( $ticker, '/' );
			$coins[ $ticker ] = array(
				'ticker'        => $ticker,
				'symbol'        => $symbol,
				'network'       => $network,
				'minimum'       => '',
			);
		}
		return $coins;
	}

	/**
	 * Human network name.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	private static function network_label( $network ) {
		$labels = array(
			'btc'      => __( 'Bitcoin', 'noncepay-for-woocommerce' ),
			'eth'      => __( 'Ethereum', 'noncepay-for-woocommerce' ),
			'erc20'    => __( 'Ethereum ERC-20', 'noncepay-for-woocommerce' ),
			'bep20'    => __( 'BNB Smart Chain BEP-20', 'noncepay-for-woocommerce' ),
			'trx'      => __( 'Tron', 'noncepay-for-woocommerce' ),
			'trc20'    => __( 'Tron TRC-20', 'noncepay-for-woocommerce' ),
			'polygon'  => __( 'Polygon', 'noncepay-for-woocommerce' ),
			'base'     => __( 'Base', 'noncepay-for-woocommerce' ),
			'arbitrum' => __( 'Arbitrum One', 'noncepay-for-woocommerce' ),
			'optimism' => __( 'Optimism', 'noncepay-for-woocommerce' ),
			'avax-c'   => __( 'Avalanche C-Chain', 'noncepay-for-woocommerce' ),
			'sol'      => __( 'Solana', 'noncepay-for-woocommerce' ),
			'ltc'      => __( 'Litecoin', 'noncepay-for-woocommerce' ),
			'bch'      => __( 'Bitcoin Cash', 'noncepay-for-woocommerce' ),
			'doge'     => __( 'Dogecoin', 'noncepay-for-woocommerce' ),
		);
		return isset( $labels[ $network ] ) ? $labels[ $network ] : ucfirst( $network );
	}
}
