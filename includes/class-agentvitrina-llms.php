<?php
/**
 * llms.txt (llmstxt.org format) that never overrides an existing one.
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Serves /llms.txt only when nothing else does (mode auto), or always unless a physical file / earlier handler exists (mode on). */
class AgentVitrina_Llms {
	const ALT_PATH  = 'agentvitrina-llms.txt';
	const CACHE_TTL = 3600;

	/** Hooks. */
	public static function register() {
		// Very late: any snippet/plugin that serves llms.txt on init / parse_request / template_redirect runs (and exits) first.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), PHP_INT_MAX - 10 );
		add_action( 'save_post_product', array( __CLASS__, 'flush_cache' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Which file is being requested: 'main', 'alt' or ''. Accepts an optional language prefix (/es/llms.txt).
	 *
	 * @param string $request_path Path from REQUEST_URI.
	 * @param string $home_path    Path part of home_url (e.g. '/' or '/shop/').
	 */
	public static function requested( $request_path, $home_path ) {
		$r = self::parse( $request_path, $home_path );
		return $r['which'];
	}

	/**
	 * Pure: array( 'which' => 'main'|'alt'|'', 'lang' => '' | 'es' ). A language-prefixed request (/es/llms.txt)
	 * returns its prefix in 'lang'; whether it may be served is decided by should_serve() (opt-in; a physical root file does not block variants).
	 *
	 * @param string $request_path Path from REQUEST_URI.
	 * @param string $home_path    Path part of home_url.
	 */
	public static function parse( $request_path, $home_path ) {
		$none = array(
			'which' => '',
			'lang'  => '',
		);
		$home = '/' . trim( (string) $home_path, '/' );
		$home = '/' === $home ? '' : $home;
		$p    = (string) $request_path;
		if ( '' !== $home ) {
			if ( 0 !== strpos( $p, $home . '/' ) ) {
				return $none;
			}
			$p = substr( $p, strlen( $home ) );
		}
		if ( preg_match( '#^/(?:([a-z]{2}(?:-[a-z]{2})?)/)?(llms\.txt|' . preg_quote( self::ALT_PATH, '#' ) . ')$#i', $p, $m ) ) {
			return array(
				'which' => 0 === strcasecmp( $m[2], 'llms.txt' ) ? 'main' : 'alt',
				'lang'  => strtolower( (string) $m[1] ),
			);
		}
		return $none;
	}

	/**
	 * Pure decision function (unit-tested).
	 *
	 * @param string $which          'main' | 'alt' | ''.
	 * @param string $mode           off | auto | on.
	 * @param bool   $alt_enabled    Alternative path enabled.
	 * @param bool   $physical       A physical llms.txt exists in ABSPATH.
	 * @param bool   $output_started Headers or output already sent.
	 * @param bool   $claimed        Something else routed the request (not a 404) or a filter says another handler exists.
	 * @param string $lang_prefix    Language prefix of the request ('' = root).
	 * @param bool   $lang_enabled   Setting "serve per-language variants" (default off).
	 * @param bool   $lang_valid     The prefix is an active site language (Polylang / WPML).
	 * @return bool
	 */
	public static function should_serve( $which, $mode, $alt_enabled, $physical, $output_started, $claimed, $lang_prefix = '', $lang_enabled = false, $lang_valid = false ) {
		if ( $output_started || '' === $which ) {
			return false;
		}
		// Language variants: opt-in and a real active language. A physical root file must not block them.
		if ( '' !== $lang_prefix && ( ! $lang_enabled || ! $lang_valid ) ) {
			return false;
		}
		if ( 'alt' === $which ) {
			return (bool) $alt_enabled;
		}
		// A physical root llms.txt only blocks the root /llms.txt (never /{lang}/llms.txt).
		if ( '' === $lang_prefix && $physical ) {
			return false;
		}
		if ( 'off' === $mode ) {
			return false;
		}
		if ( 'auto' === $mode && $claimed ) {
			return false;
		}
		return 'on' === $mode || 'auto' === $mode;
	}

	/**
	 * Site home path without a Polylang/WPML language prefix, so /{lang}/llms.txt keeps its prefix.
	 * home_url() is language-aware once Polylang has detected /es/… and would otherwise make parse() treat it as root.
	 */
	public static function site_home_path() {
		$home = get_option( 'home' );
		if ( ! is_string( $home ) || '' === $home ) {
			if ( function_exists( 'home_url' ) ) {
				$home = home_url( '/' );
			} else {
				return '/';
			}
		}
		$path = wp_parse_url( $home, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path || '/' === $path ) {
			return '/';
		}
		return '/' === substr( $path, -1 ) ? $path : $path . '/';
	}

	/** True if any output buffer already holds content or headers are sent. */
	public static function output_started() {
		if ( headers_sent() ) {
			return true;
		}
		return self::buffers_have_output( (array) ob_get_status( true ) );
	}

	/** Pure (M4): true if any output buffer level (not only the top one) holds content. */
	public static function buffers_have_output( array $levels ) {
		foreach ( $levels as $level ) {
			if ( ! empty( $level['buffer_used'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Runtime wiring. */
	public static function maybe_serve() {
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$req   = self::parse( $uri, self::site_home_path() );
		$which = $req['which'];
		if ( '' === $which ) {
			return;
		}
		$s        = AgentVitrina_Settings::all();
		$physical = file_exists( ABSPATH . 'llms.txt' );
		/**
		 * Lets other code declare that it serves /llms.txt.
		 *
		 * @param bool $claimed Default: request was routed to something other than a 404.
		 */
		$claimed = (bool) apply_filters( 'agentvitrina_llms_txt_claimed', ! is_404() );
		$lang_ok = '' !== $req['lang'] && in_array( $req['lang'], AgentVitrina_I18n::languages(), true );
		if ( ! self::should_serve( $which, $s['llms_mode'], ! empty( $s['llms_alt_path'] ), $physical, self::output_started(), $claimed, $req['lang'], ! empty( $s['llms_lang_prefix'] ), $lang_ok ) ) {
			return;
		}
		if ( '' !== $req['lang'] ) {
			AgentVitrina_I18n::switch_to( $req['lang'] );
		}
		self::discard_buffers();
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo self::build( $req['lang'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain, sanitized in build().
		exit;
	}

	/** Remove cached copies. */
	const KEYS_OPTION = 'agentvitrina_llms_keys';

	/** M5: delete every cached copy by its known key (works with persistent object caches). */
	public static function flush_cache() {
		foreach ( (array) get_option( self::KEYS_OPTION, array() ) as $key ) {
			delete_transient( (string) $key );
		}
		delete_option( self::KEYS_OPTION );
	}

	/** Remember a transient key so it can be deleted later (written only when a new key appears). */
	public static function remember_key( $key ) {
		$keys = (array) get_option( self::KEYS_OPTION, array() );
		if ( ! in_array( $key, $keys, true ) ) {
			$keys[] = $key;
			update_option( self::KEYS_OPTION, array_slice( $keys, -100 ), false );
		}
	}

	/** Markdown-safe single line. */
	public static function clean( $s ) {
		$s = wp_strip_all_tags( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
		$s = preg_replace( '/\s+/u', ' ', $s );
		return trim( str_replace( array( '[', ']', '(', ')' ), array( '', '', '', '' ), $s ) );
	}


	/**
	 * Drop (empty) output buffers opened by other plugins/themes so their
	 * find-and-replace callbacks cannot inject HTML into text/plain llms.txt.
	 * Only called after should_serve() confirmed no buffer holds output.
	 */
	public static function discard_buffers() {
		while ( ob_get_level() > 0 ) {
			if ( ! @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- non-removable buffer.
				break;
			}
		}
	}

	/** Strip HTML tags/entities and collapse whitespace; keeps Markdown link syntax. */
	public static function strip_html( $s ) {
		$s = wp_strip_all_tags( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
		return trim( (string) preg_replace( '/[ \t\r\n]+/u', ' ', $s ) );
	}

	/**
	 * Site tagline (blogdescription) in the requested language: Polylang
	 * pll_translate_string(), else WPML single-string filter, else the stored option.
	 *
	 * @param string $lang Language slug ('' = default).
	 * @return string Plain text.
	 */
	public static function site_tagline( $lang = '' ) {
		$raw  = get_option( 'blogdescription' );
		$raw  = is_string( $raw ) ? $raw : '';
		$lang = strtolower( (string) $lang );
		if ( '' !== $lang && '' !== $raw ) {
			if ( function_exists( 'pll_translate_string' ) ) {
				$tr = pll_translate_string( $raw, $lang );
			} else {
				$tr = apply_filters( 'wpml_translate_single_string', $raw, 'WP', 'Tagline', $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML public hook.
			}
			if ( is_string( $tr ) && '' !== trim( $tr ) ) {
				$raw = $tr;
			}
		}
		return self::clean( $raw );
	}

	/**
	 * Pure (candidate 0.4.4): llms.txt labels in the content language. 'Optional' stays English (llmstxt.org section name).
	 *
	 * @param string $lang Two-letter language ('' or unknown = English).
	 * @return array
	 */
	public static function labels( $lang ) {
		$l = array(
			'en' => array( 'Prices include VAT where applicable (%1$s). Website: %2$s', 'Products', ' (out of stock)', 'terms', 'Privacy', 'privacy policy' ),
			'es' => array( 'Precios con IVA incluido cuando corresponda (%1$s). Tienda: %2$s', 'Productos', ' (agotado)', 'condiciones', 'Privacidad', 'política de privacidad' ),
			'fr' => array( 'Prix TTC le cas échéant (%1$s). Boutique : %2$s', 'Produits', ' (en rupture de stock)', 'conditions', 'Confidentialité', 'politique de confidentialité' ),
			'it' => array( 'Prezzi IVA inclusa ove applicabile (%1$s). Negozio: %2$s', 'Prodotti', ' (esaurito)', 'condizioni', 'Privacy', 'informativa sulla privacy' ),
			'ca' => array( 'Preus amb IVA inclòs quan correspongui (%1$s). Botiga: %2$s', 'Productes', ' (exhaurit)', 'condicions', 'Privadesa', 'política de privadesa' ),
		);
		$k = strtolower( substr( (string) $lang, 0, 2 ) );
		$v = isset( $l[ $k ] ) ? $l[ $k ] : $l['en'];
		return array_combine( array( 'prices', 'products', 'oos', 'terms', 'privacy', 'privacy_policy' ), $v );
	}

	/** Build the file for the current (or requested) language (cached 1 h per language). */
	public static function build( $force_lang = '' ) {
		$lang = '' !== (string) $force_lang ? (string) $force_lang : AgentVitrina_I18n::current_lang();
		$key  = 'agentvitrina_llms_' . ( '' === $lang ? 'default' : sanitize_key( $lang ) ) . '_' . get_woocommerce_currency();
		$hit  = get_transient( $key );
		if ( is_string( $hit ) ) {
			return $hit;
		}
		$t       = self::labels( '' !== $lang ? $lang : get_locale() );
		$lines   = array();
		$lines[] = '# ' . self::clean( get_bloginfo( 'name' ) );
		$lines[] = '';
		$desc    = self::site_tagline( $lang );
		if ( '' !== $desc ) {
			$lines[] = '> ' . $desc;
			$lines[] = '';
		}
		$lines[] = self::strip_html( sprintf( $t['prices'], get_woocommerce_currency(), esc_url_raw( AgentVitrina_I18n::home_url() ) ) );
		$lines[] = '';
		$lines[] = '## ' . $t['products'];
		$lines[] = '';
		foreach ( wc_get_products( AgentVitrina_I18n::product_query_args( (int) apply_filters( 'agentvitrina_llms_limit', 200 ), $lang ) ) as $p ) {
			$price   = wc_get_price_including_tax( $p );
			$lines[] = sprintf(
				'- [%s](%s): %s %s%s',
				self::clean( $p->get_name() ),
				esc_url_raw( get_permalink( $p->get_id() ) ),
				wc_format_decimal( $price, wc_get_price_decimals() ),
				get_woocommerce_currency(),
				$p->is_in_stock() ? '' : $t['oos']
			);
		}
		$opt  = array();
		$tpid = function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0;
		if ( $tpid ) {
			$opt[] = '- [' . self::clean( get_the_title( $tpid ) ) . '](' . esc_url_raw( get_permalink( $tpid ) ) . '): ' . $t['terms'];
		}
		$priv = get_privacy_policy_url();
		if ( $priv ) {
			$opt[] = '- [' . $t['privacy'] . '](' . esc_url_raw( $priv ) . '): ' . $t['privacy_policy'];
		}
		if ( $opt ) {
			$lines[] = '';
			$lines[] = '## Optional';
			$lines[] = '';
			$lines   = array_merge( $lines, $opt );
		}
		$out = implode( "\n", array_map( array( __CLASS__, 'strip_html' ), $lines ) ) . "\n";
		set_transient( $key, $out, self::CACHE_TTL );
		self::remember_key( $key );
		return $out;
	}
}
