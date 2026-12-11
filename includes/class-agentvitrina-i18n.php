<?php
/**
 * Polylang / WPML helpers (optional; no hard dependency).
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Multilingual helpers. */
class AgentVitrina_I18n {
	/** Current language slug or ''. */
	public static function current_lang() {
		if ( function_exists( 'pll_current_language' ) ) {
			$l = pll_current_language( 'slug' );
			return $l ? (string) $l : '';
		}
		if ( has_filter( 'wpml_current_language' ) ) {
			$l = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public hook.
			return $l ? (string) $l : '';
		}
		return '';
	}

	/** Switch current language so /{lang}/llms.txt content matches the URL prefix. */
	public static function switch_to( $lang ) {
		$lang = strtolower( (string) $lang );
		if ( '' === $lang ) {
			return;
		}
		if ( function_exists( 'PLL' ) ) {
			$pll = PLL();
			if ( is_object( $pll ) && isset( $pll->model ) && method_exists( $pll->model, 'get_language' ) ) {
				$obj = $pll->model->get_language( $lang );
				if ( $obj ) {
					$pll->curlang = $obj;
				}
			}
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'wpml_switch_language', $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public hook.
		}
	}

	/** Product ids in the given or current language only (Polylang/WPML filter wc_get_products by language). */
	public static function product_query_args( $limit, $lang = null ) {
		$args = array(
			'status'     => 'publish',
			'visibility' => 'catalog',
			'limit'      => (int) $limit,
			'orderby'    => 'date',
			'order'      => 'DESC',
		);
		if ( null === $lang ) {
			$lang = self::current_lang();
		}
		if ( '' !== $lang && function_exists( 'pll_current_language' ) ) {
			$args['lang'] = $lang;
		}
		return $args;
	}

	/** Home URL for the current language. */
	public static function home_url() {
		if ( function_exists( 'pll_home_url' ) ) {
			return pll_home_url();
		}
		return apply_filters( 'wpml_home_url', home_url( '/' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public hook.
	}

	/** Active language slugs (Polylang / WPML), or array() if not multilingual. */
	public static function languages() {
		if ( function_exists( 'pll_languages_list' ) ) {
			return array_map( 'strtolower', (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		}
		$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public hook.
		if ( is_array( $wpml ) ) {
			return array_map( 'strtolower', array_keys( $wpml ) );
		}
		return array();
	}
}
