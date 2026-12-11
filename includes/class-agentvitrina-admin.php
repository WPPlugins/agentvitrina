<?php
/**
 * Settings page (WooCommerce > AgentVitrina). Admin only; no front-end assets.
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Admin UI. */
class AgentVitrina_Admin {
	/** Hooks. */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
		add_action( 'admin_post_agentvitrina_connect', array( __CLASS__, 'handle_connect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AGENTVITRINA_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_fields' ) );
	}

	/** Connect form handler (email + consent → verification email, or "check connection" → API key). */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'agentvitrina' ) );
		}
		check_admin_referer( 'agentvitrina_connect' );
		$st = 'error';
		if ( isset( $_POST['av_claim'] ) ) {
			$st = AgentVitrina_Sync::connect_claim();
		} else {
			$email = isset( $_POST['av_email'] ) ? sanitize_email( wp_unslash( $_POST['av_email'] ) ) : '';
			if ( is_email( $email ) && ! empty( $_POST['av_terms'] ) ) {
				$st = 202 === AgentVitrina_Sync::connect_start( $email, ! empty( $_POST['av_marketing'] ) ) ? 'sent' : 'error';
			}
		}
		wp_safe_redirect( add_query_arg( 'av_connect', $st, admin_url( 'admin.php?page=agentvitrina' ) ) );
		exit;
	}

	/** Connect panel. */
	private static function connect_panel( $s ) {
		echo '<h2>' . esc_html__( 'Connect to AgentVitrina (optional, free account)', 'agentvitrina' ) . '</h2><p>'
			. esc_html__( 'llms.txt, schema and AI-visit counting work without an account. Connecting sends your catalog to the hosted AgentVitrina service (agent feeds, MCP endpoint, attribution, EU validator) and needs a free account with a verified email. Set the core endpoint below first.', 'agentvitrina' ) . '</p>';
		$msgs = array(
			'sent'      => __( 'Check your inbox to confirm your email, then click "Check connection".', 'agentvitrina' ),
			'pending'   => __( 'Email not confirmed yet.', 'agentvitrina' ),
			'connected' => __( 'Connected. API key stored.', 'agentvitrina' ),
			'error'     => __( 'Could not connect. Check the endpoint, the email and the Terms checkbox.', 'agentvitrina' ),
		);
		$st   = isset( $_GET['av_connect'] ) ? sanitize_key( wp_unslash( $_GET['av_connect'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $msgs[ $st ] ) ) {
			echo '<div class="notice inline notice-' . ( 'connected' === $st || 'sent' === $st ? 'success' : 'warning' ) . '"><p>' . esc_html( $msgs[ $st ] ) . '</p></div>';
		}
		if ( '' !== $s['secret'] && ! get_option( AgentVitrina_Sync::CONNECT_OPTION ) ) {
			echo '<p><strong>' . esc_html__( 'Connected (API key saved).', 'agentvitrina' ) . '</strong></p>';
			return;
		}
		if ( '' === $s['endpoint'] ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="agentvitrina_connect">';
		wp_nonce_field( 'agentvitrina_connect' );
		if ( get_option( AgentVitrina_Sync::CONNECT_OPTION ) ) {
			echo '<p><button class="button button-primary" name="av_claim" value="1">' . esc_html__( 'Check connection', 'agentvitrina' ) . '</button></p>';
		}
		echo '<p><input type="email" name="av_email" class="regular-text" placeholder="you@shop.example"></p>'
			. '<p><label><input type="checkbox" name="av_terms" value="1"> ' . esc_html__( 'I accept the Terms and the Privacy Policy. Required to create the free account or receive the report.', 'agentvitrina' ) . '</label></p>'
			. '<p><label><input type="checkbox" name="av_marketing" value="1"> ' . esc_html__( 'Optional: send me occasional product news and offers from AgentVitrina. I can unsubscribe at any time with one click.', 'agentvitrina' ) . '</label></p>';
		submit_button( __( 'Send verification email', 'agentvitrina' ), 'secondary', 'av_send', false );
		echo '</form>';
	}

	/** Settings link on Plugins screen. */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=agentvitrina' ) ) . '">' . esc_html__( 'Settings', 'agentvitrina' ) . '</a>' );
		return $links;
	}

	/** Menu. */
	public static function menu() {
		add_submenu_page( 'woocommerce', 'AgentVitrina', 'AgentVitrina', 'manage_woocommerce', 'agentvitrina', array( __CLASS__, 'page' ) );
	}

	/** Settings API. */
	public static function settings() {
		register_setting(
			'agentvitrina',
			AgentVitrina_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'AgentVitrina_Settings', 'sanitize' ),
				'default'           => AgentVitrina_Settings::defaults(),
			)
		);
	}

	/** Optional per-product brand override on the product edit screen. */
	public static function product_fields() {
		if ( ! current_user_can( 'edit_products' ) || ! function_exists( 'woocommerce_wp_text_input' ) ) {
			return;
		}
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => '_agentvitrina_brand',
				'label'       => __( 'Brand (AgentVitrina)', 'agentvitrina' ),
				'description' => __( 'Optional override. If empty, the store brand or an existing brand taxonomy is used.', 'agentvitrina' ),
				'desc_tip'    => true,
			)
		);
		echo '</div>';
	}

	/** Save the per-product brand override. */
	public static function save_product_fields( $post_id ) {
		if ( ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		$raw   = isset( $_POST['_agentvitrina_brand'] ) ? wp_unslash( $_POST['_agentvitrina_brand'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verifies the product save nonce; sanitized below.
		$brand = sanitize_text_field( (string) $raw );
		if ( '' === $brand ) {
			delete_post_meta( (int) $post_id, '_agentvitrina_brand' );
		} else {
			update_post_meta( (int) $post_id, '_agentvitrina_brand', $brand );
		}
	}

	/** Status line for per-language llms.txt (Detected environment). */
	private static function llms_lang_status( $s ) {
		if ( empty( $s['llms_lang_prefix'] ) ) {
			return __( 'Off', 'agentvitrina' );
		}
		$langs = AgentVitrina_I18n::languages();
		if ( ! $langs ) {
			return __( 'on (no Polylang/WPML languages detected)', 'agentvitrina' );
		}
		return sprintf(
			/* translators: %s: comma-separated language slugs, e.g. ca, es, en */
			__( 'on — serving /{lang}/llms.txt for: %s (root /llms.txt is never overwritten)', 'agentvitrina' ),
			implode( ', ', $langs )
		);
	}

	/** Select helper. */
	private static function select( $name, $value, $choices ) {
		$h = '<select name="' . esc_attr( AgentVitrina_Settings::OPTION . '[' . $name . ']' ) . '">';
		foreach ( $choices as $k => $label ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $h . '</select>';
	}

	/** Text helper. */
	private static function text( $name, $value, $type = 'text', $ph = '' ) {
		return '<input type="' . esc_attr( $type ) . '" class="regular-text" name="' . esc_attr( AgentVitrina_Settings::OPTION . '[' . $name . ']' ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $ph ) . '" autocomplete="off">';
	}

	/** Checkbox helper. */
	private static function check( $name, $value ) {
		return '<input type="checkbox" value="1" name="' . esc_attr( AgentVitrina_Settings::OPTION . '[' . $name . ']' ) . '"' . checked( 1, (int) $value, false ) . '>';
	}

	/** Page. */
	public static function page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s        = AgentVitrina_Settings::all();
		$physical = file_exists( ABSPATH . 'llms.txt' );
		$seo      = AgentVitrina_Schema::seo_plugin();
		echo '<div class="wrap"><h1>AgentVitrina</h1>';
		if ( AgentVitrina_Settings::is_safe_mode() ) {
			echo '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Safe mode is active.', 'agentvitrina' ) . '</strong> '
				. esc_html__( 'No cookies, no JavaScript, no front-end assets, no remote calls. llms.txt is only served if nothing else serves it, and existing schema is enriched (never duplicated).', 'agentvitrina' ) . '</p></div>';
		} else {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Safe mode is off.', 'agentvitrina' ) . '</strong> '
				. esc_html__( 'A core endpoint is configured (daily catalog push via WP-Cron) and/or standalone JSON-LD is enabled. Clear the endpoint and choose "Enrich" to return to safe mode.', 'agentvitrina' ) . '</p></div>';
		}
		echo '<h2>' . esc_html__( 'Detected environment', 'agentvitrina' ) . '</h2><ul>';
		echo '<li>' . esc_html__( 'Physical llms.txt in site root:', 'agentvitrina' ) . ' <strong>' . ( $physical ? esc_html__( 'yes (ours will never be served at /llms.txt)', 'agentvitrina' ) : esc_html__( 'no', 'agentvitrina' ) ) . '</strong></li>';
		echo '<li>' . esc_html__( 'SEO schema plugin:', 'agentvitrina' ) . ' <strong>' . esc_html( '' === $seo ? __( 'none (WooCommerce structured data)', 'agentvitrina' ) : ( 'yoast' === $seo ? 'Yoast SEO' : 'Rank Math' ) ) . '</strong></li>';
		echo '<li>' . esc_html__( 'Multilingual:', 'agentvitrina' ) . ' <strong>' . esc_html( function_exists( 'pll_current_language' ) ? 'Polylang' : ( has_filter( 'wpml_current_language' ) ? 'WPML' : __( 'none', 'agentvitrina' ) ) ) . '</strong></li>';
		echo '<li>' . esc_html__( 'Per-language llms.txt', 'agentvitrina' ) . ': <strong>' . esc_html( self::llms_lang_status( $s ) ) . '</strong></li>';
		echo '</ul><p class="description">' . esc_html__( 'Snippets or plugins that serve /llms.txt dynamically are detected at request time: in "Auto" mode they always take priority.', 'agentvitrina' ) . '</p>';

		settings_errors( AgentVitrina_Settings::OPTION );
		echo '<form method="post" action="options.php">';
		settings_fields( 'agentvitrina' );
		echo '<table class="form-table" role="presentation">';
		$rows = array(
			__( 'Serve llms.txt', 'agentvitrina' )         => self::select(
				'llms_mode',
				$s['llms_mode'],
				array(
					'auto' => __( 'Auto: only if nothing else serves it (recommended)', 'agentvitrina' ),
					'on'   => __( 'On (still never overrides a physical file or an earlier handler)', 'agentvitrina' ),
					'off'  => __( 'Off', 'agentvitrina' ),
				)
			),
			__( 'Alternative path /agentvitrina-llms.txt', 'agentvitrina' ) => self::check( 'llms_alt_path', $s['llms_alt_path'] ),
			__( 'Per-language variants /{lang}/llms.txt (also when a physical root llms.txt exists; the root file is never overwritten)', 'agentvitrina' ) => self::check( 'llms_lang_prefix', $s['llms_lang_prefix'] ),
			__( 'JSON-LD', 'agentvitrina' )                => self::select(
				'jsonld_mode',
				$s['jsonld_mode'],
				array(
					'enrich'     => __( 'Enrich existing Product schema (recommended)', 'agentvitrina' ),
					'standalone' => __( 'Standalone (only if no SEO plugin; replaces WooCommerce\'s node)', 'agentvitrina' ),
					'off'        => __( 'Off', 'agentvitrina' ),
				)
			),
			__( 'Store brand (used when a product has no brand)', 'agentvitrina' ) => self::text( 'brand', isset( $s['brand'] ) ? $s['brand'] : '', 'text', 'Your brand' ),
			__( 'priceValidUntil (days, 0 = off)', 'agentvitrina' ) => self::text( 'price_valid_days', $s['price_valid_days'], 'number' ),
			__( 'Shipping countries', 'agentvitrina' )     => self::text( 'ship_countries', $s['ship_countries'], 'text', 'ES,FR' ),
			__( 'Flat shipping rate (VAT incl., empty = off)', 'agentvitrina' ) => self::text( 'ship_rate', $s['ship_rate'], 'text', '4.95' ),
			__( 'Handling days (min-max)', 'agentvitrina' ) => self::text( 'ship_handling', $s['ship_handling'], 'text', '0-1' ),
			__( 'Transit days (min-max)', 'agentvitrina' ) => self::text( 'ship_transit', $s['ship_transit'], 'text', '1-3' ),
			__( 'Return window (days, 0 = off)', 'agentvitrina' ) => self::text( 'return_days', $s['return_days'], 'number' ),
			__( 'Return countries', 'agentvitrina' )       => self::text( 'return_countries', $s['return_countries'], 'text', 'ES' ),
			__( 'Count AI agent visits (server-side, user agent only)', 'agentvitrina' ) => self::check( 'agent_log', $s['agent_log'] ),
			__( 'Core endpoint (optional, https)', 'agentvitrina' ) => self::text( 'endpoint', $s['endpoint'], 'url' ),
			__( 'API key (from your AgentVitrina account)', 'agentvitrina' ) => self::text( 'secret', '', 'password', '' !== $s['secret'] ? __( '(saved; leave empty to keep)', 'agentvitrina' ) : '' ),
		);
		foreach ( $rows as $label => $field ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_* above.
		}
		echo '</table>';
		submit_button();
		echo '</form>';

		self::connect_panel( $s );
		echo '<h2>' . esc_html__( 'AI agent visits (last 30 days)', 'agentvitrina' ) . '</h2>';
		$t = AgentVitrina_Agents::totals();
		if ( ! $t ) {
			echo '<p>' . esc_html__( 'No visits recorded yet. Note: full-page caches may serve agents without running PHP.', 'agentvitrina' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:400px"><tbody>';
			foreach ( $t as $a => $n ) {
				echo '<tr><td>' . esc_html( $a ) . '</td><td>' . (int) $n . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
