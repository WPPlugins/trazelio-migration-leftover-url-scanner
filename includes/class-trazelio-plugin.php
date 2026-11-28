<?php
/**
 * Plugin bootstrap.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires hooks and holds the small settings API.
 */
class Trazelio_Plugin {

	const SETTINGS = 'trazelio_settings';

	/**
	 * Singleton instance.
	 *
	 * @var Trazelio_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the instance.
	 *
	 * @return Trazelio_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( 'Trazelio_Rest', 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'admin_menu', array( 'Trazelio_Admin', 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( 'Trazelio_Admin', 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRAZELIO_FILE ), array( 'Trazelio_Admin', 'action_links' ) );
	}

	/**
	 * Activation: create the backup table.
	 */
	public static function activate() {
		Trazelio_Fixer::install_table();
		if ( false === get_option( self::SETTINGS ) ) {
			add_option( self::SETTINGS, array( 'ignored_hosts' => self::default_ignored_hosts() ), '', false );
		}
	}

	/**
	 * Creates the table on sites where the plugin was network activated or
	 * updated without running the activation hook.
	 */
	public static function maybe_upgrade() {
		if ( TRAZELIO_DB_VERSION !== get_option( 'trazelio_db_version' ) ) {
			self::activate();
		}
	}

	/**
	 * Hosts that are known to serve legitimate WordPress paths for every site.
	 *
	 * @return string[]
	 */
	public static function default_ignored_hosts() {
		return array( 'wordpress.org', 'w.org', 'wordpress.com', 'wp.com', 'gravatar.com', 'jetpack.com' );
	}

	/**
	 * Ignored hosts from the settings.
	 *
	 * @return string[]
	 */
	public static function ignored_hosts() {
		$settings = get_option( self::SETTINGS, array() );
		if ( ! is_array( $settings ) || ! isset( $settings['ignored_hosts'] ) || ! is_array( $settings['ignored_hosts'] ) ) {
			return self::default_ignored_hosts();
		}
		return $settings['ignored_hosts'];
	}

	/**
	 * Saves ignored hosts.
	 *
	 * @param string[] $hosts Hosts.
	 */
	public static function save_ignored_hosts( array $hosts ) {
		$settings = get_option( self::SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['ignored_hosts'] = array_values( array_unique( $hosts ) );
		update_option( self::SETTINGS, $settings, false );
	}

	/**
	 * Parses a list of hosts separated by new lines, commas or spaces.
	 *
	 * @param string $text Raw text.
	 * @return string[]
	 */
	public static function parse_hosts( $text ) {
		$hosts = array();
		foreach ( preg_split( '~[\s,]+~', (string) $text ) as $host ) {
			$host = Trazelio_Detector::bare_host( sanitize_text_field( $host ) );
			if ( '' !== $host && preg_match( '~^[a-z0-9.\-]+(?::\d{1,5})?$~', $host ) ) {
				$hosts[] = $host;
			}
		}
		return array_values( array_unique( $hosts ) );
	}
}
