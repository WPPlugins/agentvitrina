<?php
/**
 * Optional catalog push to an AgentVitrina core. Off by default: nothing is scheduled or sent unless
 * both an endpoint and a secret are configured. Never runs during page render (WP-Cron only).
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Daily catalog sync. */
class AgentVitrina_Sync {
	const HOOK = 'agentvitrina_daily_sync';

	/** Hooks. */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'update_option_' . AgentVitrina_Settings::OPTION, array( __CLASS__, 'reschedule' ) );
		add_action( 'add_option_' . AgentVitrina_Settings::OPTION, array( __CLASS__, 'reschedule' ) );
	}

	/** Configured? */
	public static function enabled() {
		$s = AgentVitrina_Settings::all();
		return '' !== $s['endpoint'] && '' !== $s['secret'];
	}

	/** Schedule only when configured. */
	public static function reschedule() {
		self::unschedule();
		if ( self::enabled() ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/** Remove the event. */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** B-W3: deactivation/uninstall also drops queued attribution sends (Action Scheduler group "agentvitrina"). */
	public static function unschedule_all() {
		self::unschedule();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'agentvitrina' );
		}
	}

	/** Core language code from a WP/Polylang locale or slug. */
	public static function core_lang( $slug ) {
		$l = strtolower( substr( (string) $slug, 0, 2 ) );
		return in_array( $l, array( 'en', 'fr', 'es', 'it', 'ca' ), true ) ? $l : 'en';
	}

	/** Build the catalog payload (default language). */
	const TITLE_MAX       = 150;
	const DESCRIPTION_MAX = 5000;

	/** Truncate a feed field to $max characters (UTF-8), never inventing text. */
	public static function clip_feed_text( $s, $max ) {
		$t = (string) $s;
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $t, 'UTF-8' ) <= $max ) {
				return $t;
			}
			return rtrim( mb_substr( $t, 0, $max, 'UTF-8' ) );
		}
		if ( strlen( $t ) <= $max ) {
			return $t;
		}
		return rtrim( substr( $t, 0, $max ) );
	}

	/** Clip title (<=150) and description (<=5000) on a catalog product; attach TITLE_TOO_LONG / DESCRIPTION_TOO_LONG. */
	public static function clip_catalog_product( $product ) {
		$issues = ( isset( $product['issues'] ) && is_array( $product['issues'] ) ) ? $product['issues'] : array();
		$limits = array(
			'title'       => array( self::TITLE_MAX, 'TITLE_TOO_LONG' ),
			'description' => array( self::DESCRIPTION_MAX, 'DESCRIPTION_TOO_LONG' ),
		);
		$len    = function ( $s ) {
			return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
		};
		foreach ( $limits as $field => $cfg ) {
			if ( ! isset( $product[ $field ] ) ) {
				continue;
			}
			$max  = $cfg[0];
			$code = $cfg[1];
			if ( is_array( $product[ $field ] ) ) {
				foreach ( $product[ $field ] as $lang => $v ) {
					if ( $len( $v ) > $max ) {
						$issues[]                   = $code;
						$product[ $field ][ $lang ] = self::clip_feed_text( $v, $max );
					}
				}
			} elseif ( $len( $product[ $field ] ) > $max ) {
				$issues[]          = $code;
				$product[ $field ] = self::clip_feed_text( $product[ $field ], $max );
			}
		}
		$g = self::normalize_gtin( isset( $product['gtin'] ) ? $product['gtin'] : null );
		if ( ! empty( $g['invalid'] ) ) {
			$issues[] = 'GTIN_INVALID';
			unset( $product['gtin'] );
		} elseif ( ! empty( $g['gtin'] ) ) {
			$product['gtin'] = $g['gtin'];
		} else {
			unset( $product['gtin'] );
		}
		$issues = array_values( array_unique( $issues ) );
		if ( $issues ) {
			$product['issues'] = $issues;
		}
		return $product;
	}


	/** Money format for ACP/OpenAI feeds: point decimal + ISO code, e.g. "79.99 EUR". */
	public static function format_money( $n, $c ) {
		return number_format( (float) $n, 2, '.', '' ) . ' ' . $c;
	}

	/**
	 * GTIN-8/12/13/14: strip dashes/spaces, verify check-digit. Never invent a code.
	 *
	 * @return array
	 */
	public static function normalize_gtin( $raw ) {
		if ( null === $raw || '' === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
			return array();
		}
		$d = preg_replace( '/[\s-]/', '', (string) $raw );
		if ( ! preg_match( '/^(?:\d{8}|\d{12,14})$/', $d ) ) {
			return array( 'invalid' => true );
		}
		$body = substr( $d, 0, -1 );
		$sum  = 0;
		$len  = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$from_right = $len - 1 - $i;
			$sum       += (int) $body[ $i ] * ( ( 0 === $from_right % 2 ) ? 3 : 1 );
		}
		$want = ( 10 - ( $sum % 10 ) ) % 10;
		if ( $want !== (int) $d[ strlen( $d ) - 1 ] ) {
			return array( 'invalid' => true );
		}
		return array( 'gtin' => $d );
	}

	public static function pick( $map, $lang ) {
		if ( ! is_array( $map ) ) {
			return (string) $map;
		}
		if ( isset( $map[ $lang ] ) && '' !== $map[ $lang ] ) {
			return (string) $map[ $lang ];
		}
		foreach ( array( 'en', 'fr', 'es', 'it', 'ca' ) as $l ) {
			if ( isset( $map[ $l ] ) && '' !== $map[ $l ] ) {
				return (string) $map[ $l ];
			}
		}
		$v = reset( $map );
		return false !== $v ? (string) $v : '';
	}

	private static function csv_field( $s ) {
		$s = (string) $s;
		if ( false === strpbrk( $s, ",\"\n\r" ) ) {
			return $s;
		}
		return '"' . str_replace( '"', '""', $s ) . '"';
	}

	/** ACP flat row: same keys and money/GTIN/clip rules as core acpRow / generic feed. */
	public static function acp_row( $store, $product, $lang = 'en' ) {
		$product  = self::clip_catalog_product( $product );
		$currency = isset( $product['currency'] ) ? $product['currency'] : ( isset( $store['currency'] ) ? $store['currency'] : 'EUR' );
		$price    = null;
		foreach ( array( 'priceGross', 'price', 'priceNet' ) as $k ) {
			if ( isset( $product[ $k ] ) ) {
				$price = $product[ $k ];
				break;
			}
		}
		$gtin  = isset( $product['gtin'] ) ? $product['gtin'] : null;
		$group = isset( $product['groupId'] ) ? $product['groupId'] : null;
		$row   = array(
			'item_id'                => isset( $product['id'] ) ? $product['id'] : '',
			'group_id'               => $group,
			'item_group_id'          => $group,
			'title'                  => self::clip_feed_text( self::pick( isset( $product['title'] ) ? $product['title'] : '', $lang ), self::TITLE_MAX ),
			'description'            => self::clip_feed_text( self::pick( isset( $product['description'] ) ? $product['description'] : '', $lang ), self::DESCRIPTION_MAX ),
			'url'                    => isset( $product['url'] ) ? $product['url'] : null,
			'brand'                  => isset( $product['brand'] ) ? $product['brand'] : null,
			'image_url'              => isset( $product['imageUrl'] ) ? $product['imageUrl'] : null,
			'gtin'                   => $gtin,
			'mpn'                    => isset( $product['mpn'] ) ? $product['mpn'] : null,
			'price'                  => null !== $price ? self::format_money( $price, $currency ) : null,
			'availability'           => isset( $product['availability'] ) ? $product['availability'] : null,
			'inventory_quantity'     => isset( $product['stock'] ) ? $product['stock'] : null,
			'seller_name'            => isset( $store['name'] ) ? $store['name'] : null,
			'seller_url'             => isset( $store['url'] ) ? $store['url'] : null,
			'is_eligible_search'     => true,
			'enable_search'          => true,
			'is_eligible_checkout'   => false,
			'enable_checkout'        => false,
			'listing_has_variations' => (bool) $group,
		);
		$sale  = null;
		if ( isset( $product['salePriceGross'] ) ) {
			$sale = $product['salePriceGross'];
		} elseif ( isset( $product['salePriceNet'] ) ) {
			$sale = $product['salePriceNet'];
		}
		if ( null !== $sale ) {
			$row['sale_price'] = self::format_money( $sale, $currency );
		}
		$country = isset( $store['country'] ) ? $store['country'] : '';
		$rates   = array();
		foreach ( isset( $store['shipping'] ) ? $store['shipping'] : array() as $r ) {
			if ( ( isset( $r['country'] ) ? $r['country'] : '' ) === $country ) {
				$rates[] = $r;
			}
		}
		if ( $rates ) {
			$sp                    = isset( $rates[0]['priceGross'] ) ? $rates[0]['priceGross'] : ( isset( $rates[0]['priceNet'] ) ? $rates[0]['priceNet'] : 0 );
			$row['shipping_price'] = self::format_money( $sp, $currency );
		}
		$out = array();
		foreach ( $row as $k => $v ) {
			if ( null !== $v && '' !== $v ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	public static function acp_jsonl( $store, $products, $lang = 'en' ) {
		$lines = array();
		foreach ( $products as $prod ) {
			$lines[] = wp_json_encode( self::acp_row( $store, $prod, $lang ) );
		}
		return implode( "\n", $lines ) . "\n";
	}

	public static function google_csv( $store, $products, $lang = 'en' ) {
		$headers = array( 'id', 'title', 'description', 'link', 'image_link', 'price', 'availability', 'brand', 'gtin' );
		$out     = implode( ',', $headers ) . "\n";
		foreach ( $products as $prod ) {
			$row   = self::acp_row( $store, $prod, $lang );
			$avail = str_replace( '_', ' ', (string) ( isset( $row['availability'] ) ? $row['availability'] : 'in_stock' ) );
			$vals  = array(
				isset( $row['item_id'] ) ? $row['item_id'] : '',
				isset( $row['title'] ) ? $row['title'] : '',
				isset( $row['description'] ) ? $row['description'] : '',
				isset( $row['url'] ) ? $row['url'] : '',
				isset( $row['image_url'] ) ? $row['image_url'] : '',
				isset( $row['price'] ) ? $row['price'] : '',
				$avail,
				isset( $row['brand'] ) ? $row['brand'] : '',
				isset( $row['gtin'] ) ? $row['gtin'] : '',
			);
			$out  .= implode( ',', array_map( array( __CLASS__, 'csv_field' ), $vals ) ) . "\n";
		}
		return $out;
	}

	public static function google_xml( $store, $products, $lang = 'en' ) {
		$esc   = function ( $s ) {
			return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		};
		$title = $esc( isset( $store['name'] ) ? $store['name'] : 'Catalog' );
		$xml   = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel><title>' . $title . '</title>';
		foreach ( $products as $prod ) {
			$row   = self::acp_row( $store, $prod, $lang );
			$avail = str_replace( '_', ' ', (string) ( isset( $row['availability'] ) ? $row['availability'] : 'in_stock' ) );
			$xml  .= '<item>';
			$xml  .= '<g:id>' . $esc( isset( $row['item_id'] ) ? $row['item_id'] : '' ) . '</g:id>';
			$xml  .= '<title>' . $esc( isset( $row['title'] ) ? $row['title'] : '' ) . '</title>';
			$xml  .= '<description>' . $esc( isset( $row['description'] ) ? $row['description'] : '' ) . '</description>';
			$xml  .= '<link>' . $esc( isset( $row['url'] ) ? $row['url'] : '' ) . '</link>';
			$xml  .= '<g:image_link>' . $esc( isset( $row['image_url'] ) ? $row['image_url'] : '' ) . '</g:image_link>';
			$xml  .= '<g:price>' . $esc( isset( $row['price'] ) ? $row['price'] : '' ) . '</g:price>';
			$xml  .= '<g:availability>' . $esc( $avail ) . '</g:availability>';
			if ( ! empty( $row['brand'] ) ) {
				$xml .= '<g:brand>' . $esc( $row['brand'] ) . '</g:brand>';
			}
			if ( ! empty( $row['gtin'] ) ) {
				$xml .= '<g:gtin>' . $esc( $row['gtin'] ) . '</g:gtin>';
			}
			$xml .= '</item>';
		}
		return $xml . '</channel></rss>';
	}

	public static function payload() {

		$s    = AgentVitrina_Settings::all();
		$lang = self::core_lang( function_exists( 'pll_default_language' ) ? pll_default_language() : get_locale() );
		$args = array(
			'status'     => 'publish',
			'visibility' => 'catalog',
			'limit'      => 1000,
		);
		if ( function_exists( 'pll_default_language' ) ) {
			$args['lang'] = pll_default_language();
		}
		$products = array();
		foreach ( wc_get_products( $args ) as $p ) {
			$gtin       = method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : '';
			$products[] = self::clip_catalog_product(
				array_filter(
					array(
						'id'           => (string) $p->get_id(),
						'sku'          => $p->get_sku(),
						'gtin'         => $gtin,
						'brand'        => (string) apply_filters( 'agentvitrina_product_brand', AgentVitrina_Schema::product_brand( $p ), $p ),
						'title'        => array( $lang => wp_strip_all_tags( $p->get_name() ) ),
						'description'  => array( $lang => wp_strip_all_tags( $p->get_short_description() ) ),
						'url'          => get_permalink( $p->get_id() ),
						'imageUrl'     => (string) wp_get_attachment_url( $p->get_image_id() ),
						'priceNet'     => (float) wc_get_price_excluding_tax( $p ),
						'currency'     => get_woocommerce_currency(),
						'availability' => $p->is_in_stock() ? 'in_stock' : ( $p->is_on_backorder() ? 'backorder' : 'out_of_stock' ),
					),
					function ( $v ) {
						return '' !== $v;
					}
				)
			);
		}
		$country = WC()->countries ? WC()->countries->get_base_country() : '';
		$targets = AgentVitrina_Settings::countries( $s['ship_countries'] );
		return array(
			'store'    => array(
				'name'            => wp_strip_all_tags( get_bloginfo( 'name' ) ),
				'url'             => home_url( '/' ),
				'country'         => $country,
				'currency'        => get_woocommerce_currency(),
				'languages'       => array( $lang ),
				'privacyUrl'      => get_privacy_policy_url(),
				'shipping'        => array(),
				'targetCountries' => $targets ? $targets : array( $country ),
			),
			'products' => $products,
		);
	}

	/** Cron callback. */
	public static function run() {
		if ( ! self::enabled() ) {
			return;
		}
		$s     = AgentVitrina_Settings::all();
		$store = self::store_id();
		wp_remote_post(
			untrailingslashit( $s['endpoint'] ) . '/ingest?store=' . rawurlencode( $store ),
			array(
				'timeout' => 15,
				'headers' => self::auth_headers( true ),
				'body'    => wp_json_encode( self::payload() ),
			)
		);
	}

	/** Optional outer Basic Auth for a staging core (wp-config constant AGENTVITRINA_CORE_BASIC = "user:pass"). */
	public static function auth_headers( $with_key ) {
		$h = array( 'Content-Type' => 'application/json' );
		if ( $with_key ) {
			$h['X-Ingest-Token'] = AgentVitrina_Settings::get( 'secret' );
		}
		if ( defined( 'AGENTVITRINA_CORE_BASIC' ) && '' !== (string) AGENTVITRINA_CORE_BASIC ) {
			$h['Authorization'] = 'Basic ' . base64_encode( (string) AGENTVITRINA_CORE_BASIC ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return $h;
	}

	/** POST one attribution event (per-shop avk_ key or legacy secret). Returns HTTP code (0 = error / not blocking). */
	public static function post_attribution( $body, $blocking = true ) {
		if ( ! self::enabled() ) {
			return 0;
		}
		$r = wp_remote_post(
			untrailingslashit( AgentVitrina_Settings::get( 'endpoint' ) ) . '/attribution',
			array(
				'timeout'  => $blocking ? 5 : 1,
				'blocking' => (bool) $blocking,
				'headers'  => self::auth_headers( true ),
				'body'     => wp_json_encode( $body ),
			)
		);
		return ( $blocking && ! is_wp_error( $r ) ) ? (int) wp_remote_retrieve_response_code( $r ) : 0;
	}

	const CONNECT_OPTION  = 'agentvitrina_connect';
	const CONSENT_VERSION = 'consent-v1-2026-10-30';

	/** Store id exactly as the core derives it: host[:port], "." and ":" → "-", [a-z0-9_-], max 64. */
	public static function store_id( $url = null ) {
		$p    = wp_parse_url( null === $url ? home_url() : $url );
		$host = strtolower( ( isset( $p['host'] ) ? $p['host'] : '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
		$id   = substr( preg_replace( '/[^a-z0-9_-]/', '', str_replace( array( '.', ':' ), '-', $host ) ), 0, 64 );
		return '' === $id ? 'demo' : $id;
	}

	/** POST JSON to the core without the API key (signup / claim). Returns array( code, decoded body ). */
	private static function post_public( $path, $body ) {
		$s = AgentVitrina_Settings::all();
		if ( '' === $s['endpoint'] ) {
			return array( 0, null );
		}
		$r = wp_remote_post(
			untrailingslashit( $s['endpoint'] ) . $path,
			array(
				'timeout' => 15,
				'headers' => self::auth_headers( false ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return array( 0, null );
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), json_decode( (string) wp_remote_retrieve_body( $r ), true ) );
	}

	/** Optional connect: free account + verification email. Local features never depend on it. Returns HTTP code. */
	public static function connect_start( $email, $marketing ) {
		if ( '' === AgentVitrina_Settings::get( 'endpoint' ) ) {
			return 0;
		}
		$nonce = bin2hex( random_bytes( 16 ) );
		$r     = self::post_public(
			'/api/signup',
			array(
				'email'         => $email,
				'lang'          => substr( get_locale(), 0, 2 ),
				'purpose'       => 'account',
				'source'        => 'module',
				'platform'      => 'woocommerce',
				'url'           => home_url( '/' ),
				'connect_nonce' => $nonce,
				'consent'       => array(
					'version'   => self::CONSENT_VERSION,
					'terms'     => true,
					'report'    => false,
					'marketing' => (bool) $marketing,
				),
			)
		);
		if ( 202 === $r[0] ) {
			update_option(
				self::CONNECT_OPTION,
				array(
					'nonce' => $nonce,
					'email' => $email,
				),
				false
			);
		}
		return $r[0];
	}

	/** After the email is confirmed: fetch the per-shop API key once. Returns connected | pending | error. */
	public static function connect_claim() {
		$c = get_option( self::CONNECT_OPTION, array() );
		if ( empty( $c['nonce'] ) ) {
			return 'error';
		}
		$r = self::post_public(
			'/api/connect/claim',
			array(
				'connect_nonce' => $c['nonce'],
				'shop_url'      => home_url( '/' ),
			)
		);
		if ( 200 === $r[0] && is_array( $r[1] ) && isset( $r[1]['api_key'] ) && 0 === strpos( (string) $r[1]['api_key'], 'avk_' ) ) {
			$all           = AgentVitrina_Settings::all();
			$all['secret'] = sanitize_text_field( $r[1]['api_key'] );
			update_option( AgentVitrina_Settings::OPTION, $all, false );
			delete_option( self::CONNECT_OPTION );
			self::reschedule();
			return 'connected';
		}
		return 202 === $r[0] ? 'pending' : 'error';
	}
}
