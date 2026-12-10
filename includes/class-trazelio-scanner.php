<?php
/**
 * Resumable database scan.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Walks every source in small batches and stores aggregated findings in a
 * non-autoloaded option, so a scan survives page reloads and short PHP time
 * limits.
 */
class Trazelio_Scanner {

	const OPTION = 'trazelio_scan';

	/**
	 * Maximum stored locations per finding.
	 */
	const MAX_LOCATIONS = 200;

	/**
	 * Maximum uploads files checked per finding to confirm an old domain.
	 */
	const MAX_FILE_CHECKS = 5;

	/**
	 * Builds a detector for the current site.
	 *
	 * @return Trazelio_Detector
	 */
	public static function detector() {
		$hosts = array();
		$urls  = array( home_url(), site_url() );
		if ( is_multisite() ) {
			$site_ids = get_sites(
				array(
					'number' => 500,
					'fields' => 'ids',
				)
			);
			foreach ( $site_ids as $site_id ) {
				$site = get_site( $site_id );
				if ( $site ) {
					$urls[] = 'https://' . $site->domain . $site->path;
				}
			}
		}
		foreach ( array_unique( $urls ) as $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			$port = wp_parse_url( $url, PHP_URL_PORT );
			if ( $host ) {
				$hosts[] = $host . ( $port ? ':' . $port : '' );
			}
		}

		$paths = array( ABSPATH, WP_CONTENT_DIR );
		$real  = realpath( ABSPATH );
		if ( $real ) {
			$paths[] = $real;
		}

		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

		return new Trazelio_Detector( $hosts, $https, Trazelio_Plugin::ignored_hosts(), $paths );
	}

	/**
	 * Returns the stored scan state.
	 *
	 * @return array
	 */
	public static function get_state() {
		$state = get_option( self::OPTION, array() );
		if ( ! is_array( $state ) || empty( $state['status'] ) ) {
			$state = self::empty_state( 'idle' );
		}
		return $state;
	}

	/**
	 * A fresh state.
	 *
	 * @param string $status Initial status.
	 * @return array
	 */
	private static function empty_state( $status ) {
		$scanned = array();
		foreach ( Trazelio_Sources::all() as $source ) {
			$scanned[ $source ] = 0;
		}
		return array(
			'status'   => $status,
			'started'  => 0,
			'finished' => 0,
			'source'   => 0,
			'cursor'   => 0,
			'scanned'  => $scanned,
			'items'    => array(),
		);
	}

	/**
	 * Starts a new scan, discarding previous results.
	 *
	 * @return array
	 */
	public static function start() {
		$state            = self::empty_state( 'running' );
		$state['started'] = time();
		self::save( $state );
		return $state;
	}

	/**
	 * Processes one batch.
	 *
	 * @param int $limit Rows per batch.
	 * @return array Updated state.
	 */
	public static function step( $limit = 200 ) {
		$state = self::get_state();
		if ( 'running' !== $state['status'] ) {
			return $state;
		}

		$sources = Trazelio_Sources::all();
		if ( ! isset( $sources[ $state['source'] ] ) ) {
			return self::finish( $state );
		}

		$source   = $sources[ $state['source'] ];
		$rows     = Trazelio_Sources::fetch( $source, $state['cursor'], $limit );
		$detector = self::detector();

		foreach ( $rows as $row ) {
			foreach ( $row['fields'] as $field => $raw ) {
				foreach ( $detector->find( $raw ) as $finding ) {
					self::record( $state, $finding, $source, $row, $field );
				}
			}
			$state['cursor'] = $row['id'];
			++$state['scanned'][ $source ];
		}

		if ( count( $rows ) < $limit ) {
			++$state['source'];
			$state['cursor'] = 0;
			if ( ! isset( $sources[ $state['source'] ] ) ) {
				return self::finish( $state );
			}
		}

		self::save( $state );
		return $state;
	}

	/**
	 * Runs a full scan in one request. Used by WP-CLI.
	 *
	 * @return array
	 */
	public static function run_all() {
		$state = self::start();
		while ( 'running' === $state['status'] ) {
			$state = self::step( 500 );
		}
		return $state;
	}

	/**
	 * Marks a scan as done.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function finish( array $state ) {
		$state['status']   = 'done';
		$state['finished'] = time();
		self::save( $state );
		return $state;
	}

	/**
	 * Adds one finding to the state.
	 *
	 * @param array  $state   State.
	 * @param array  $finding Finding from the detector.
	 * @param string $source  Source identifier.
	 * @param array  $row     Row.
	 * @param string $field   Column.
	 */
	private static function record( array &$state, array $finding, $source, array $row, $field ) {
		$id = $finding['type'] . '|' . $finding['key'];

		if ( ! isset( $state['items'][ $id ] ) ) {
			$state['items'][ $id ] = array(
				'id'          => $id,
				'type'        => $finding['type'],
				'key'         => $finding['key'],
				'count'       => 0,
				'rows'        => 0,
				'sample'      => $finding['sample'],
				'confirmed'   => false,
				'file_checks' => 0,
				'sources'     => array(),
				'locations'   => array(),
			);
		}

		$item           = &$state['items'][ $id ];
		$item['count'] += $finding['count'];
		++$item['rows'];

		if ( ! isset( $item['sources'][ $source ] ) ) {
			$item['sources'][ $source ] = 0;
		}
		++$item['sources'][ $source ];

		if ( count( $item['locations'] ) < self::MAX_LOCATIONS ) {
			$item['locations'][] = array( $source, $row['id'], $field, $row['label'], $row['parent'] );
		}

		if ( ! $item['confirmed'] && 'path' !== $item['type'] && 'insecure' !== $item['type'] && $item['file_checks'] < self::MAX_FILE_CHECKS ) {
			++$item['file_checks'];
			$item['confirmed'] = self::upload_exists_locally( $finding['sample'] );
		}
		unset( $item );
	}

	/**
	 * Whether a foreign uploads URL points at a file that exists in this
	 * site's uploads folder, which proves the host is an old address of this
	 * site rather than an unrelated website.
	 *
	 * @param string $url Sample URL.
	 * @return bool
	 */
	public static function upload_exists_locally( $url ) {
		if ( ! preg_match( '~/wp-content/uploads/([^?#\s"\'<>]+)~i', $url, $m ) ) {
			return false;
		}

		$relative = rawurldecode( $m[1] );
		if ( false !== strpos( $relative, '..' ) || false !== strpos( $relative, "\0" ) ) {
			return false;
		}

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return false;
		}

		return is_file( trailingslashit( $uploads['basedir'] ) . $relative );
	}

	/**
	 * Removes one finding from the stored results, for example after it was fixed.
	 *
	 * @param string $id Item id.
	 */
	public static function forget( $id ) {
		$state = self::get_state();
		if ( isset( $state['items'][ $id ] ) ) {
			unset( $state['items'][ $id ] );
			self::save( $state );
		}
	}

	/**
	 * Removes all findings for a host that is now ignored.
	 *
	 * @param string $host Host.
	 */
	public static function forget_host( $host ) {
		$state = self::get_state();
		$bare  = Trazelio_Detector::bare_host( $host );
		foreach ( $state['items'] as $id => $item ) {
			if ( 'path' !== $item['type'] && Trazelio_Detector::bare_host( $item['key'] ) === $bare ) {
				unset( $state['items'][ $id ] );
			}
		}
		self::save( $state );
	}

	/**
	 * Persists the state without autoloading it.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}
}
