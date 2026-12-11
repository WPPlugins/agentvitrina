<?php
/**
 * Order attribution to AI assistants (0.4.0). Server-side only: no cookies, no JS. Active only when the shop is
 * connected to the core (endpoint + key). Source order: utm_source, then referrer host, then user-initiated agent UA.
 * Sources: WooCommerce's own order attribution meta (WC 8.5+), else an already-started WC session, else the checkout request.
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Detects the AI source, stores it on the order and sends paid orders once to the core. */
class AgentVitrina_Attribution {
	const META_SRC  = '_agentvitrina_src';
	const META_SENT = '_agentvitrina_attr_sent';
	const SESS_KEY  = 'agentvitrina_src';
	const AS_HOOK   = 'agentvitrina_send_attribution';

	/** Referrer hosts → agent label (same table as the PrestaShop module). */
	public static function ref_hosts() {
		return array(
			'chatgpt.com'           => 'chatgpt',
			'chat.openai.com'       => 'chatgpt',
			'perplexity.ai'         => 'perplexity',
			'gemini.google.com'     => 'gemini',
			'copilot.microsoft.com' => 'copilot',
			'claude.ai'             => 'claude',
		);
	}

	/** User-initiated agent UA tokens (a person asked the assistant to open the shop) → label. Crawlers are not sources. */
	public static function user_agents() {
		return array(
			'ChatGPT-User'    => 'chatgpt',
			'Perplexity-User' => 'perplexity',
			'Claude-User'     => 'claude',
			'MistralAI-User'  => 'mistral',
			'Google-Agent'    => 'gemini',
		);
	}

	/** Pure: utm_source → referrer → UA. Returns label or ''. */
	public static function detect( $utm, $referrer, $ua ) {
		$utm    = strtolower( trim( (string) $utm ) );
		$labels = array_unique( array_values( self::ref_hosts() ) );
		if ( '' !== $utm ) {
			foreach ( $labels as $a ) {
				if ( $utm === $a || $utm === $a . '.com' || $utm === $a . '.ai' ) {
					return $a;
				}
			}
			if ( 'chatgpt.com' === $utm || 'openai' === $utm || 'chat.openai.com' === $utm ) {
				return 'chatgpt';
			}
			$p = wp_parse_url( ( false === strpos( $utm, '://' ) ? 'https://' : '' ) . $utm, PHP_URL_HOST );
			if ( $p ) {
				$l = self::host_label( $p );
				if ( '' !== $l ) {
					return $l;
				}
			}
		}
		$host = (string) wp_parse_url( (string) $referrer, PHP_URL_HOST );
		if ( '' !== $host ) {
			$l = self::host_label( $host );
			if ( '' !== $l ) {
				return $l;
			}
		}
		$ua = (string) $ua;
		foreach ( self::user_agents() as $tok => $label ) {
			if ( '' !== $ua && preg_match( '#(?:^|[^A-Za-z0-9-])' . preg_quote( $tok, '#' ) . '(?:[^A-Za-z0-9-]|$)#i', $ua ) ) {
				return $label;
			}
		}
		return '';
	}

	/** Pure: host (or subdomain of) a known AI host → label. */
	public static function host_label( $host ) {
		$host = strtolower( (string) $host );
		foreach ( self::ref_hosts() as $h => $a ) {
			if ( $host === $h || substr( $host, -strlen( '.' . $h ) ) === '.' . $h ) {
				return $a;
			}
		}
		return '';
	}

	/** Pure: source from WooCommerce's own order attribution meta (array of meta key => value). */
	public static function from_wc_meta( $meta ) {
		$g   = function ( $k ) use ( $meta ) {
			return isset( $meta[ '_wc_order_attribution_' . $k ] ) ? (string) $meta[ '_wc_order_attribution_' . $k ] : '';
		};
		$ref = '' !== $g( 'referrer' ) ? $g( 'referrer' ) : $g( 'session_entry' );
		$utm = $g( 'utm_source' );
		if ( '' === $utm && '' !== $g( 'session_entry' ) ) {
			$q = wp_parse_url( $g( 'session_entry' ), PHP_URL_QUERY );
			if ( $q ) {
				parse_str( $q, $qs );
				$utm = isset( $qs['utm_source'] ) ? (string) $qs['utm_source'] : '';
			}
		}
		return self::detect( $utm, $ref, $g( 'user_agent' ) );
	}

	/** Pure: payload for core POST /attribution. Amount in integer cents. */
	public static function payload( $store_id, $agent, $order_id, $total, $currency ) {
		return array(
			'store_id'     => (string) $store_id,
			'agent'        => substr( (string) $agent, 0, 32 ),
			'kind'         => 'order',
			'order_id'     => substr( (string) $order_id, 0, 64 ),
			'amount_cents' => (int) round( (float) $total * 100 ),
			'currency'     => strtoupper( substr( (string) $currency, 0, 3 ) ),
		);
	}

	/** Pure: should a paid-status order be sent? */
	public static function should_send( $connected, $src, $sent ) {
		return (bool) $connected && '' !== (string) $src && ! $sent;
	}

	/** Hooks: nothing at all unless the shop is connected (off by default). */
	public static function register() {
		if ( ! AgentVitrina_Sync::enabled() ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'remember' ), 1 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'capture' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid' ), 20 );
		add_action( self::AS_HOOK, array( __CLASS__, 'send' ) );
	}

	/** Request signals: utm_source, referrer, UA. */
	private static function request_source() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$utm = isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '';
		// phpcs:enable
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return self::detect( $utm, $ref, $ua );
	}

	/** Only an already-started WC session is used (never starts one, never sets a cookie). */
	private static function session() {
		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'has_session' ) && WC()->session->has_session() ) {
			return WC()->session;
		}
		return null;
	}

	/** Front end: remember the first AI source in an existing WC session. */
	public static function remember() {
		$s = self::session();
		if ( ! $s || '' !== (string) $s->get( self::SESS_KEY ) ) {
			return;
		}
		$src = self::request_source();
		if ( '' !== $src ) {
			$s->set( self::SESS_KEY, $src );
		}
	}

	/** Checkout: store the source on the order (WC attribution meta → session → checkout request). */
	public static function capture( $order ) {
		if ( ! is_object( $order ) || '' !== (string) $order->get_meta( self::META_SRC ) ) {
			return;
		}
		$meta = array();
		foreach ( array( 'utm_source', 'referrer', 'session_entry', 'user_agent' ) as $k ) {
			$meta[ '_wc_order_attribution_' . $k ] = (string) $order->get_meta( '_wc_order_attribution_' . $k );
		}
		$src = self::from_wc_meta( $meta );
		if ( '' === $src ) {
			$s = self::session();
			if ( $s ) {
				$src = (string) $s->get( self::SESS_KEY );
			}
		}
		if ( '' === $src ) {
			$src = self::request_source();
		}
		if ( '' !== $src ) {
			$order->update_meta_data( self::META_SRC, $src );
			$order->save_meta_data();
		}
	}

	/** Paid status: queue the send once (meta guard). */
	public static function on_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::should_send( AgentVitrina_Sync::enabled(), $order->get_meta( self::META_SRC ), $order->get_meta( self::META_SENT ) ) ) {
			return;
		}
		$order->update_meta_data( self::META_SENT, 'queued' );
		$order->save_meta_data();
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::AS_HOOK, array( (int) $order_id ), 'agentvitrina' );
		} else {
			self::send( $order_id, false );
		}
	}

	const META_TRIES = '_agentvitrina_attr_tries';
	const MAX_TRIES  = 3;

	/** Send to the core. Action Scheduler: blocking, 5 s timeout, up to 3 tries (1 h apart) on failure; else fire-and-forget. */
	public static function send( $order_id, $blocking = true ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'sent' === $order->get_meta( self::META_SENT ) ) {
			return;
		}
		$body = self::payload( AgentVitrina_Sync::store_id(), $order->get_meta( self::META_SRC ), $order->get_order_number(), $order->get_total(), $order->get_currency() );
		$code = AgentVitrina_Sync::post_attribution( $body, $blocking );
		if ( ! $blocking || ( $code >= 200 && $code < 300 ) ) {
			$order->update_meta_data( self::META_SENT, 'sent' );
			$order->save_meta_data();
			return;
		}
		$tries = (int) $order->get_meta( self::META_TRIES ) + 1;
		$order->update_meta_data( self::META_TRIES, $tries );
		if ( $tries >= self::MAX_TRIES ) {
			$order->update_meta_data( self::META_SENT, 'failed' ); // Stop: never loops.
		} elseif ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::AS_HOOK, array( (int) $order_id ), 'agentvitrina' );
		}
		$order->save_meta_data();
	}
}
