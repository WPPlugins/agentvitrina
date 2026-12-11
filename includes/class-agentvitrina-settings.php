<?php
/**
 * Settings storage (one non-autoloaded option).
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Settings access with defaults and validation. */
class AgentVitrina_Settings {
	const OPTION = 'agentvitrina_settings';

	/** Defaults: safe mode (no remote calls, no standalone schema, llms.txt only if nobody else serves it). */
	public static function defaults() {
		return array(
			'llms_mode'        => 'auto',   // off | auto | on.
			'llms_alt_path'    => 0,        // Serve /agentvitrina-llms.txt.
			'llms_lang_prefix' => 0,        // serve /{lang}/llms.txt variants (opt-in; root file is never overwritten).
			'jsonld_mode'      => 'enrich', // off | enrich | standalone.
			'brand'            => '',       // Store-level brand; empty = do not emit unless a product override/taxonomy exists.
			'price_valid_days' => 0,        // M1: 0 = do not emit priceValidUntil.
			'return_days'      => 0,        // 0 = do not add a return policy.
			'return_countries' => '',       // e.g. "ES,FR".
			'ship_countries'   => '',       // e.g. "ES,FR".
			'ship_rate'        => '',       // Flat shipping price incl. VAT, '' = do not add shipping details.
			'ship_handling'    => '',       // "min-max" days.
			'ship_transit'     => '',       // "min-max" days.
			'agent_log'        => 0,        // B2: server-side AI agent visit counter, off by default.
			'endpoint'         => '',
			'secret'           => '',
		);
	}

	/** Get all settings. */
	public static function all() {
		$v = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $v ) ? $v : array() );
	}

	/** Get one setting. */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Sanitize posted settings. */
	public static function sanitize( $in ) {
		$d                       = self::defaults();
		$in                      = is_array( $in ) ? $in : array();
		$out                     = array();
		$out['llms_mode']        = in_array( isset( $in['llms_mode'] ) ? $in['llms_mode'] : '', array( 'off', 'auto', 'on' ), true ) ? $in['llms_mode'] : $d['llms_mode'];
		$out['jsonld_mode']      = in_array( isset( $in['jsonld_mode'] ) ? $in['jsonld_mode'] : '', array( 'off', 'enrich', 'standalone' ), true ) ? $in['jsonld_mode'] : $d['jsonld_mode'];
		$out['llms_alt_path']    = empty( $in['llms_alt_path'] ) ? 0 : 1;
		$out['llms_lang_prefix'] = empty( $in['llms_lang_prefix'] ) ? 0 : 1;
		$out['agent_log']        = empty( $in['agent_log'] ) ? 0 : 1;
		$out['brand']            = isset( $in['brand'] ) ? sanitize_text_field( (string) $in['brand'] ) : '';
		if ( strlen( $out['brand'] ) > 191 ) {
			$out['brand'] = substr( $out['brand'], 0, 191 );
		}
		$out['price_valid_days'] = max( 0, min( 365, (int) ( isset( $in['price_valid_days'] ) ? $in['price_valid_days'] : 0 ) ) );
		$out['return_days']      = max( 0, min( 365, (int) ( isset( $in['return_days'] ) ? $in['return_days'] : 0 ) ) );
		foreach ( array( 'return_countries', 'ship_countries' ) as $k ) {
			$out[ $k ] = implode( ',', self::countries( isset( $in[ $k ] ) ? $in[ $k ] : '' ) );
		}
		$out['ship_rate']     = ( isset( $in['ship_rate'] ) && '' !== trim( (string) $in['ship_rate'] ) ) ? (string) max( 0, (float) str_replace( ',', '.', $in['ship_rate'] ) ) : '';
		$out['ship_handling'] = self::range( isset( $in['ship_handling'] ) ? $in['ship_handling'] : '' );
		$out['ship_transit']  = self::range( isset( $in['ship_transit'] ) ? $in['ship_transit'] : '' );
		$out['endpoint']      = isset( $in['endpoint'] ) ? esc_url_raw( trim( (string) $in['endpoint'] ), array( 'https' ) ) : '';
		if ( isset( $in['endpoint'] ) && '' !== trim( (string) $in['endpoint'] ) && '' === $out['endpoint'] && function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, 'agentvitrina_endpoint', __( 'The core endpoint was rejected: it must be a valid https:// URL. The endpoint has been cleared.', 'agentvitrina' ), 'error' );
		}
		$old           = self::get( 'secret' );
		$out['secret'] = ( isset( $in['secret'] ) && '' !== $in['secret'] ) ? sanitize_text_field( $in['secret'] ) : $old;
		return $out;
	}

	/** Parse "ES, fr" → ['ES','FR']. */
	public static function countries( $s ) {
		$r = array();
		foreach ( explode( ',', strtoupper( (string) $s ) ) as $c ) {
			$c = trim( $c );
			if ( preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$r[] = $c;
			}
		}
		return array_values( array_unique( $r ) );
	}

	/** Parse "1-3" → "1-3" or ''. */
	public static function range( $s ) {
		return preg_match( '/^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*$/', (string) $s, $m ) && (int) $m[1] <= (int) $m[2] ? $m[1] . '-' . $m[2] : '';
	}

	/** Safe mode = no remote calls configured and no standalone schema. */
	public static function is_safe_mode() {
		$s = self::all();
		return '' === $s['endpoint'] && 'standalone' !== $s['jsonld_mode'];
	}
}
