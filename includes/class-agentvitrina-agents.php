<?php
/**
 * Server-side AI agent visit counter (user agent only; no cookies, no JS, no IPs stored).
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

/** Counter in one small custom table (day, agent, hits), created only when enabled. */
class AgentVitrina_Agents {
	const OPTION   = 'agentvitrina_agent_log'; // Legacy 0.2.0 option, removed on upgrade/uninstall.
	const MAX_DAYS = 30;
	const MAX_LAST = 20;

	const TABLE      = 'agentvitrina_agent_hits';
	const DB_VERSION = '1';
	const DB_OPTION  = 'agentvitrina_db_version';

	/**
	 * Known AI agent user-agent tokens => label. Matched as whole product tokens (M8), so a page title or a
	 * browser UA that merely contains "Gemini" is not counted. Google tokens are the documented ones:
	 * Google-GeminiNotebook (former Google-NotebookLM), Google-Agent, Google-CloudVertexBot.
	 */
	public static function signatures() {
		return array(
			'ChatGPT-User'          => 'chatgpt-user',
			'OAI-SearchBot'         => 'oai-searchbot',
			'GPTBot'                => 'gptbot',
			'Perplexity-User'       => 'perplexity-user',
			'PerplexityBot'         => 'perplexitybot',
			'Claude-User'           => 'claude-user',
			'Claude-SearchBot'      => 'claude-searchbot',
			'ClaudeBot'             => 'claudebot',
			'Google-GeminiNotebook' => 'google-gemininotebook',
			'Google-NotebookLM'     => 'google-gemininotebook',
			'Google-Agent'          => 'google-agent',
			'Google-CloudVertexBot' => 'google-vertex',
			'MistralAI-User'        => 'mistral-user',
			'Applebot-Extended'     => 'applebot-extended',
			'Amazonbot'             => 'amazonbot',
			'meta-externalagent'    => 'meta-externalagent',
			'Bytespider'            => 'bytespider',
			'CCBot'                 => 'ccbot',
			'DuckAssistBot'         => 'duckassistbot',
		);
	}

	/** Hooks. B2: nothing is hooked unless the counter is enabled (off by default). */
	public static function register() {
		add_action( 'update_option_' . AgentVitrina_Settings::OPTION, array( __CLASS__, 'on_settings' ), 10, 2 );
		add_action( 'add_option_' . AgentVitrina_Settings::OPTION, array( __CLASS__, 'on_settings_add' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'drop_legacy' ) );
		if ( AgentVitrina_Settings::get( 'agent_log' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'track' ), 0 );
		}
	}

	/** Pure: user agent → label or ''. Token must be delimited (start, space, ';', '(' before; '/', ';', ')', space, end after). */
	public static function detect( $ua ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return '';
		}
		foreach ( self::signatures() as $needle => $label ) {
			if ( preg_match( '#(?:^|[\s;(,])' . preg_quote( $needle, '#' ) . '(?=$|[\s;/),])#i', $ua ) ) {
				return $label;
			}
		}
		return '';
	}

	/** Remove the 0.2.0 option-based log (admin only). */
	public static function drop_legacy() {
		if ( false !== get_option( self::OPTION, false ) ) {
			delete_option( self::OPTION );
		}
	}

	/** Full table name. */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/** Create the counter table (only when the counter is switched on). */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (\n day date NOT NULL,\n agent varchar(40) NOT NULL,\n hits bigint(20) unsigned NOT NULL DEFAULT 0,\n PRIMARY KEY  (day,agent)\n) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	/** Settings changed: create table when the counter gets enabled. */
	public static function on_settings( $old_value, $new_value ) {
		if ( is_array( $new_value ) && ! empty( $new_value['agent_log'] ) && self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install();
		}
	}

	/** First save of settings. */
	public static function on_settings_add( $name, $value ) {
		self::on_settings( null, $value );
	}

	/**
	 * Pure: the single atomic statement for one hit. INSERT ... ON DUPLICATE KEY UPDATE hits = hits + 1 is one
	 * row-locked statement in MySQL/MariaDB: concurrent requests never lose counts (no read-modify-write in PHP).
	 */
	public static function increment_sql( $table ) {
		return "INSERT INTO {$table} (day, agent, hits) VALUES (%s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1";
	}

	/** Runtime: count the request if it comes from a known AI agent. One SQL statement per agent hit; nothing for humans. */
	public static function track() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$ua    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$agent = self::detect( $ua );
		if ( '' === $agent ) {
			return;
		}
		self::record( $agent, gmdate( 'Y-m-d' ) );
	}

	/** Atomic increment + occasional pruning to MAX_DAYS. */
	public static function record( $agent, $day ) {
		global $wpdb;
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return; // Table not installed: never create tables on a front-end request.
		}
		$t = self::table();
		// Table name is $wpdb->prefix + a class constant (never user input); all values go through prepare().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( self::increment_sql( $t ), $day, substr( (string) $agent, 0, 40 ) ) );
		if ( 1 === wp_rand( 1, 200 ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $t, gmdate( 'Y-m-d', strtotime( $day ) - self::MAX_DAYS * DAY_IN_SECONDS ) ) );
		}
	}

	/** Totals per agent over the last MAX_DAYS days. */
	public static function totals() {
		global $wpdb;
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			return array();
		}
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT agent, SUM(hits) AS n FROM %i WHERE day >= %s GROUP BY agent ORDER BY n DESC', $t, gmdate( 'Y-m-d', time() - self::MAX_DAYS * DAY_IN_SECONDS ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['agent'] ] = (int) $r['n'];
		}
		return $out;
	}
}
