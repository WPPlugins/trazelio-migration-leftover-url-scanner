<?php
/**
 * Plugin Name:       Trazelio – Migration URL Scanner & Mixed Content Fixer
 * Plugin URI:        https://wordpress.org/plugins/trazelio-migration-leftover-url-scanner/
 * Description:       Finds old domains, staging and localhost URLs, insecure http:// links and foreign server paths left in the database after a site migration, and fixes them safely with serialization-aware replacement and one-click rollback.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Muhammad Mujahid Sarfraz
 * Author URI:        https://profiles.wordpress.org/mujahidwp/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trazelio-migration-leftover-url-scanner
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TRAZELIO_VERSION', '1.0.1' );
define( 'TRAZELIO_DB_VERSION', '1' );
define( 'TRAZELIO_FILE', __FILE__ );
define( 'TRAZELIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRAZELIO_URL', plugin_dir_url( __FILE__ ) );

require_once TRAZELIO_DIR . 'includes/class-trazelio-detector.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-replacer.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-sources.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-scanner.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-fixer.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-rest.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-admin.php';
require_once TRAZELIO_DIR . 'includes/class-trazelio-plugin.php';

register_activation_hook( __FILE__, array( 'Trazelio_Plugin', 'activate' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once TRAZELIO_DIR . 'includes/class-trazelio-cli.php';
}

Trazelio_Plugin::instance();
