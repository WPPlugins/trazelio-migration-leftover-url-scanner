<?php
/**
 * Admin screen.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Tools → Trazelio screen. The screen is rendered by
 * assets/js/admin.js on top of the REST API.
 */
class Trazelio_Admin {

	const SLUG = 'trazelio';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Adds the menu item.
	 */
	public static function menu() {
		self::$hook = (string) add_management_page(
			__( 'Trazelio – Migration Leftover URL Scanner', 'trazelio-migration-leftover-url-scanner' ),
			__( 'Trazelio', 'trazelio-migration-leftover-url-scanner' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Adds a "Scan" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'tools.php?page=' . self::SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Scan', 'trazelio-migration-leftover-url-scanner' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueues the screen assets.
	 *
	 * @param string $hook Current hook suffix.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}

		wp_enqueue_style( 'trazelio-admin', TRAZELIO_URL . 'assets/css/admin.css', array(), TRAZELIO_VERSION );
		wp_enqueue_script( 'trazelio-admin', TRAZELIO_URL . 'assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), TRAZELIO_VERSION, true );
		wp_set_script_translations( 'trazelio-admin', 'trazelio-migration-leftover-url-scanner' );

		$home   = home_url();
		$config = array(
			'home'         => $home,
			'https'        => 'https' === wp_parse_url( $home, PHP_URL_SCHEME ),
			'ignoredHosts' => Trazelio_Plugin::ignored_hosts(),
		);
		wp_add_inline_script( 'trazelio-admin', 'window.trazelioConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Renders the screen shell.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap trazelio">
			<h1><?php esc_html_e( 'Trazelio – Migration Leftover URL Scanner', 'trazelio-migration-leftover-url-scanner' ); ?></h1>
			<p class="trazelio-intro">
				<?php
				printf(
					/* translators: %s: current site address. */
					esc_html__( 'Finds addresses in your database that do not belong to %s: old domains, staging and localhost links, insecure http:// links and server paths from a previous host.', 'trazelio-migration-leftover-url-scanner' ),
					'<code>' . esc_html( home_url() ) . '</code>'
				);
				?>
			</p>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Trazelio keeps its own backup of every value it changes, but always take a full database backup before applying a fix.', 'trazelio-migration-leftover-url-scanner' ); ?></p>
			</div>
			<div id="trazelio-app" aria-live="polite">
				<p><?php esc_html_e( 'Loading…', 'trazelio-migration-leftover-url-scanner' ); ?></p>
			</div>
			<noscript><p><?php esc_html_e( 'Trazelio needs JavaScript to run.', 'trazelio-migration-leftover-url-scanner' ); ?></p></noscript>
		</div>
		<?php
	}
}
