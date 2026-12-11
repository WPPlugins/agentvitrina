<?php
/**
 * schema.org Product: enrich the existing node (Yoast, Rank Math or WooCommerce) and never print a second one.
 * If nobody produced a Product node for the page, print our own once (late wp_footer fallback).
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** JSON-LD coexistence. */
class AgentVitrina_Schema {
	/** True once any Product node was seen (Yoast graph, Rank Math, WooCommerce) or printed by us this request. */
	private static $seen = false;

	/** Test helper / state reset. */
	public static function reset_seen() {
		self::$seen = false;
	}

	/** Mark that a Product node exists for this page. */
	public static function mark_seen() {
		self::$seen = true;
	}

	/** Has a Product node been produced? */
	public static function seen() {
		return self::$seen;
	}

	/** Pure: does a graph (list or keyed array of nodes, or a single node) contain a Product node? */
	public static function graph_has_product( $graph ) {
		if ( ! is_array( $graph ) ) {
			return false;
		}
		if ( self::is_type( $graph, 'Product' ) || ( isset( $graph['@type'] ) && is_array( $graph['@type'] ) && array_intersect( array( 'Product', 'ProductGroup' ), $graph['@type'] ) ) ) {
			return true;
		}
		if ( isset( $graph['@graph'] ) ) {
			return self::graph_has_product( $graph['@graph'] );
		}
		foreach ( $graph as $node ) {
			if ( is_array( $node ) && ( self::is_type( $node, 'Product' ) || self::is_type( $node, 'ProductGroup' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Pure: print our fallback node? Only on a product page, in enrich mode, when nothing else produced one. */
	public static function should_fallback( $mode, $is_product, $seen ) {
		return 'enrich' === $mode && (bool) $is_product && ! $seen;
	}
	/** Hooks according to mode and detected SEO plugins. */
	public static function register() {
		$mode = AgentVitrina_Settings::get( 'jsonld_mode' );
		if ( 'off' === $mode ) {
			return;
		}
		$seo = self::seo_plugin();
		if ( 'standalone' === $mode && '' === $seo ) {
			// Our node replaces WooCommerce's own Product node (one Product node only).
			add_filter( 'woocommerce_structured_data_product', '__return_empty_array', 999 );
			add_action( 'wp_head', array( __CLASS__, 'print_standalone' ), 30 );
			return;
		}
		// Enrich mode (or standalone with an SEO plugin present: fall back to enrich to avoid duplicates).
		add_filter( 'wpseo_schema_product', array( __CLASS__, 'filter_yoast' ), 20 );
		add_filter( 'wpseo_schema_graph', array( __CLASS__, 'detect_graph' ), 999 );
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'filter_rank_math' ), 99, 2 );
		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'filter_woocommerce' ), 20, 2 );
		// B-W1: WooCommerce prints its data at wp_footer (priority 10); our check runs after it.
		add_action( 'wp_footer', array( __CLASS__, 'print_fallback' ), 99 );
	}

	/** Yoast graph: only detects (never modifies). */
	public static function detect_graph( $graph ) {
		if ( self::graph_has_product( $graph ) ) {
			self::mark_seen();
		}
		return $graph;
	}

	/** B-W1: our node only if no plugin/theme hook produced a Product node for this page. */
	public static function print_fallback() {
		$mode = AgentVitrina_Settings::get( 'jsonld_mode' );
		if ( ! self::should_fallback( 'standalone' === $mode ? 'enrich' : $mode, is_object( self::current_product() ), self::seen() ) ) {
			return;
		}
		self::print_standalone();
	}

	/** M2: VAT-inclusive price, or '' for variable products and prices <= 0 (never emit price 0). */
	public static function price_fact( $p ) {
		if ( is_callable( array( $p, 'is_type' ) ) && $p->is_type( array( 'variable', 'grouped' ) ) ) {
			return '';
		}
		$v = (float) wc_get_price_including_tax( $p );
		return $v > 0 ? wc_format_decimal( $v, wc_get_price_decimals() ) : '';
	}

	/** 'yoast' | 'rankmath' | ''. */
	public static function seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) { // M3: our own filter must not count as Yoast.
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) { // M3: same rule for Rank Math.
			return 'rankmath';
		}
		return '';
	}

	/** Product for the current request. */
	private static function current_product() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return null;
		}
		$p = wc_get_product( get_queried_object_id() );
		return $p ? $p : null;
	}

	/** Yoast: wpseo_schema_product. */
	public static function filter_yoast( $data ) {
		$p = self::current_product();
		if ( is_array( $data ) && ! empty( $data ) ) {
			self::mark_seen();
		}
		return ( $p && is_array( $data ) ) ? self::enrich( $data, self::facts( $p ) ) : $data;
	}

	/** Rank Math: rank_math/json_ld (array of entities). */
	public static function filter_rank_math( $data, $jsonld = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Rank Math hook signature.
		$p = self::current_product();
		if ( ! $p || ! is_array( $data ) ) {
			return $data;
		}
		$f = self::facts( $p );
		foreach ( $data as $k => $node ) {
			if ( is_array( $node ) && self::is_type( $node, 'Product' ) ) {
				self::mark_seen();
				$data[ $k ] = self::enrich( $node, $f );
			}
		}
		return $data;
	}

	/** WooCommerce core structured data. */
	public static function filter_woocommerce( $markup, $product = null ) {
		if ( ! is_array( $markup ) || empty( $markup ) || ! $product instanceof WC_Product ) {
			return $markup;
		}
		self::mark_seen();
		return self::enrich( $markup, self::facts( $product ) );
	}

	/** Standalone node (only when no SEO plugin; WooCommerce's node is suppressed). */
	public static function print_standalone() {
		$p = self::current_product();
		if ( ! $p || self::seen() ) {
			return;
		}
		self::mark_seen();
		$f    = self::facts( $p );
		$node = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Product',
			'@id'         => $f['url'] . '#product',
			'name'        => wp_strip_all_tags( $p->get_name() ),
			'url'         => $f['url'],
			'sku'         => $p->get_sku(),
			'description' => wp_strip_all_tags( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ),
			'image'       => wp_get_attachment_url( $p->get_image_id() ),
			'offers'      => self::base_offer( $f ),
		);
		if ( '' === $f['price'] && empty( $f['range'] ) ) {
			unset( $node['offers'] ); // Never an Offer without a price.
		}
		$node = array_filter( self::enrich( $node, $f ) );
		echo '<script type="application/ld+json">' . wp_json_encode( $node, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . "</script>\n";
	}

	/** Pure: Offer, or AggregateOffer (lowPrice/highPrice/offerCount) for variable/grouped products. */
	public static function base_offer( array $f ) {
		if ( ! empty( $f['range'] ) ) {
			return array(
				'@type'         => 'AggregateOffer',
				'url'           => $f['url'],
				'availability'  => $f['availability'],
				'lowPrice'      => $f['range']['low'],
				'highPrice'     => $f['range']['high'],
				'offerCount'    => (int) $f['range']['count'],
				'priceCurrency' => $f['currency'],
			);
		}
		return array(
			'@type'        => 'Offer',
			'url'          => $f['url'],
			'availability' => $f['availability'],
		);
	}

	/**
	 * B-W2: price range of a variable/grouped product as displayed in the shop (respects "display prices in the shop"
	 * incl./excl. tax). Returns [] if not variable/grouped or no positive price.
	 *
	 * @param WC_Product $p Product.
	 */
	public static function price_range( $p ) {
		$prices = array();
		if ( is_callable( array( $p, 'is_type' ) ) && $p->is_type( 'variable' ) && is_callable( array( $p, 'get_variation_prices' ) ) ) {
			$vp     = $p->get_variation_prices( true );
			$prices = isset( $vp['price'] ) ? array_values( (array) $vp['price'] ) : array();
		} elseif ( is_callable( array( $p, 'is_type' ) ) && $p->is_type( 'grouped' ) && is_callable( array( $p, 'get_children' ) ) ) {
			foreach ( $p->get_children() as $cid ) {
				$c = wc_get_product( $cid );
				if ( $c && $c->is_purchasable() ) {
					$prices[] = wc_get_price_to_display( $c );
				}
			}
		}
		return self::range_from_prices( $prices );
	}

	/** Pure: ['low','high','count'] from a list of prices (only > 0), or []. */
	public static function range_from_prices( array $prices ) {
		$prices = array_values(
			array_filter(
				array_map( 'floatval', $prices ),
				function ( $v ) {
					return $v > 0;
				}
			)
		);
		if ( ! $prices ) {
			return array();
		}
		$d = wc_get_price_decimals();
		return array(
			'low'   => wc_format_decimal( min( $prices ), $d ),
			'high'  => wc_format_decimal( max( $prices ), $d ),
			'count' => count( $prices ),
		);
	}

	/**
	 * Facts for a product in the current language and currency.
	 *
	 * @param WC_Product $p Product.
	 */
	public static function facts( $p ) {
		$s     = AgentVitrina_Settings::all();
		$cur   = get_woocommerce_currency();
		$until = '';
		if ( $s['price_valid_days'] > 0 ) {
			$ts   = time() + DAY_IN_SECONDS * (int) $s['price_valid_days'];
			$sale = $p->is_on_sale() ? $p->get_date_on_sale_to() : null;
			if ( $sale && $sale->getTimestamp() < $ts ) {
				$ts = $sale->getTimestamp();
			}
			$until = gmdate( 'Y-m-d', $ts );
		}
		$gtin = method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : '';
		$gtin = (string) apply_filters( 'agentvitrina_product_gtin', $gtin, $p );
		return array(
			'url'          => get_permalink( $p->get_id() ),
			'price'        => self::price_fact( $p ),
			'range'        => self::price_range( $p ),
			'currency'     => $cur,
			'availability' => $p->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
			'valid_until'  => $until,
			'gtin'         => preg_match( '/^\d{8}(\d{4,6})?$/', $gtin ) ? $gtin : '',
			'brand'        => (string) apply_filters( 'agentvitrina_product_brand', self::product_brand( $p ), $p ),
			'shipping'     => self::shipping_details( $s, $cur ),
			'returns'      => self::return_policy( $s ),
		);
	}

	/**
	 * Resolve a product brand: per-product meta, then product_brand / pwb-brand taxonomy, then the store setting.
	 * The agentvitrina_product_brand filter is applied by the caller (facts() and the catalog sync).
	 *
	 * @param WC_Product $p Product.
	 */
	public static function product_brand( $p ) {
		$id = ( is_object( $p ) && is_callable( array( $p, 'get_id' ) ) ) ? (int) $p->get_id() : 0;
		if ( $id ) {
			$meta = get_post_meta( $id, '_agentvitrina_brand', true );
			if ( is_string( $meta ) && '' !== trim( $meta ) ) {
				return trim( $meta );
			}
			foreach ( array( 'product_brand', 'pwb-brand' ) as $tax ) {
				if ( ! taxonomy_exists( $tax ) ) {
					continue;
				}
				$terms = get_the_terms( $id, $tax );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						if ( is_object( $term ) && ! empty( $term->name ) && '' !== trim( (string) $term->name ) ) {
							return trim( (string) $term->name );
						}
					}
				}
			}
		}
		$store = AgentVitrina_Settings::get( 'brand' );
		return is_string( $store ) ? trim( $store ) : '';
	}

	/** OfferShippingDetails list from settings ([] if not configured). */
	public static function shipping_details( $s, $currency ) {
		if ( '' === $s['ship_rate'] || '' === $s['ship_countries'] ) {
			return array();
		}
		$out = array();
		foreach ( AgentVitrina_Settings::countries( $s['ship_countries'] ) as $c ) {
			$d  = array(
				'@type'               => 'OfferShippingDetails',
				'shippingRate'        => array(
					'@type'    => 'MonetaryAmount',
					'value'    => $s['ship_rate'],
					'currency' => $currency,
				),
				'shippingDestination' => array(
					'@type'          => 'DefinedRegion',
					'addressCountry' => $c,
				),
			);
			$dt = array( '@type' => 'ShippingDeliveryTime' );
			foreach ( array(
				'handlingTime' => 'ship_handling',
				'transitTime'  => 'ship_transit',
			) as $prop => $key ) {
				if ( '' !== $s[ $key ] ) {
					list( $min, $max ) = array_map( 'intval', explode( '-', $s[ $key ] ) );
					$dt[ $prop ]       = array(
						'@type'    => 'QuantitativeValue',
						'minValue' => $min,
						'maxValue' => $max,
						'unitCode' => 'DAY',
					);
				}
			}
			if ( count( $dt ) > 1 ) {
				$d['deliveryTime'] = $dt;
			}
			$out[] = $d;
		}
		return $out;
	}

	/** MerchantReturnPolicy from settings ([] if not configured). */
	public static function return_policy( $s ) {
		$cs = AgentVitrina_Settings::countries( $s['return_countries'] );
		if ( (int) $s['return_days'] <= 0 || ! $cs ) {
			return array();
		}
		return array(
			'@type'                => 'MerchantReturnPolicy',
			'applicableCountry'    => count( $cs ) === 1 ? $cs[0] : $cs,
			'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
			'merchantReturnDays'   => (int) $s['return_days'],
		);
	}

	/** Does a node have a given @type (string or array)? */
	public static function is_type( $node, $type ) {
		if ( ! isset( $node['@type'] ) ) {
			return false;
		}
		return in_array( $type, (array) $node['@type'], true );
	}

	/**
	 * Pure function (unit-tested): add only missing fields. Never removes or overwrites.
	 *
	 * @param array $node  Product node.
	 * @param array $f     Facts.
	 */
	public static function enrich( array $node, array $f ) {
		if ( '' !== $f['gtin'] && empty( $node['gtin'] ) && empty( $node['gtin13'] ) && empty( $node['gtin8'] ) && empty( $node['gtin12'] ) && empty( $node['gtin14'] ) ) {
			$node['gtin'] = $f['gtin'];
		}
		if ( ! empty( $f['brand'] ) && empty( $node['brand'] ) ) {
			$node['brand'] = array(
				'@type' => 'Brand',
				'name'  => $f['brand'],
			);
		}
		if ( ! isset( $node['offers'] ) ) {
			return $node;
		}
		if ( isset( $node['offers']['@type'] ) ) {
			$node['offers'] = self::enrich_offer( $node['offers'], $f );
		} elseif ( is_array( $node['offers'] ) ) {
			foreach ( $node['offers'] as $i => $o ) {
				if ( is_array( $o ) ) {
					$node['offers'][ $i ] = self::enrich_offer( $o, $f );
				}
			}
		}
		return $node;
	}

	/** Enrich one Offer (AggregateOffer only gets shipping/returns). */
	public static function enrich_offer( array $o, array $f ) {
		$is_offer = self::is_type( $o, 'Offer' );
		if ( ! $is_offer && ! self::is_type( $o, 'AggregateOffer' ) ) {
			return $o;
		}
		if ( $is_offer ) {
			$spec = isset( $o['priceSpecification'] ) ? $o['priceSpecification'] : null;
			if ( ! isset( $o['price'] ) && ! $spec && '' !== $f['price'] && (float) $f['price'] > 0 ) { // M2.
				$o['price']         = $f['price'];
				$o['priceCurrency'] = $f['currency'];
			}
			if ( is_array( $spec ) ) {
				$o['priceSpecification'] = self::mark_vat( $spec, $f );
			}
			if ( '' !== $f['valid_until'] && empty( $o['priceValidUntil'] ) ) {
				$o['priceValidUntil'] = $f['valid_until'];
			}
		}
		if ( ! $is_offer && ! empty( $f['range'] ) && ! isset( $o['lowPrice'] ) && ! isset( $o['highPrice'] ) ) { // B-W2.
			$o['lowPrice']      = $f['range']['low'];
			$o['highPrice']     = $f['range']['high'];
			$o['offerCount']    = isset( $o['offerCount'] ) ? $o['offerCount'] : (int) $f['range']['count'];
			$o['priceCurrency'] = isset( $o['priceCurrency'] ) ? $o['priceCurrency'] : $f['currency'];
		}
		if ( $f['shipping'] && empty( $o['shippingDetails'] ) ) {
			$o['shippingDetails'] = count( $f['shipping'] ) === 1 ? $f['shipping'][0] : $f['shipping'];
		}
		if ( $f['returns'] && empty( $o['hasMerchantReturnPolicy'] ) ) {
			$o['hasMerchantReturnPolicy'] = $f['returns'];
		}
		return $o;
	}

	/** Set valueAddedTaxIncluded=true on price specs whose price equals our VAT-inclusive price (only if absent). */
	public static function mark_vat( array $spec, array $f ) {
		if ( isset( $spec['@type'] ) || isset( $spec['price'] ) ) {
			if ( ! isset( $spec['valueAddedTaxIncluded'] ) && isset( $spec['price'] ) && (float) $f['price'] > 0 && abs( (float) $spec['price'] - (float) $f['price'] ) < 0.005
				&& ( ! isset( $spec['priceCurrency'] ) || $spec['priceCurrency'] === $f['currency'] ) ) {
				$spec['valueAddedTaxIncluded'] = true;
			}
			return $spec;
		}
		foreach ( $spec as $i => $s ) {
			if ( is_array( $s ) ) {
				$spec[ $i ] = self::mark_vat( $s, $f );
			}
		}
		return $spec;
	}
}
