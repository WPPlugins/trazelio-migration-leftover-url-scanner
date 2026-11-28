<?php
/**
 * Detects migration leftovers inside a stored value.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure detection logic. It never touches the database, so it can be reused by
 * the scanner, the WP-CLI command and tests.
 */
class Trazelio_Detector {

	/**
	 * Hosts that belong to the current site, without a leading "www.".
	 *
	 * @var string[]
	 */
	private $own_hosts = array();

	/**
	 * Whether the current site is served over HTTPS.
	 *
	 * @var bool
	 */
	private $site_https;

	/**
	 * Hosts that must never be reported, without a leading "www.".
	 *
	 * @var string[]
	 */
	private $ignored_hosts = array();

	/**
	 * Filesystem roots that belong to the current server, using forward slashes.
	 *
	 * @var string[]
	 */
	private $own_paths = array();

	/**
	 * Hosting providers that hand out temporary or staging domains.
	 *
	 * @var string[]
	 */
	private static $staging_suffixes = array(
		'wpengine.com',
		'wpenginepowered.com',
		'kinsta.cloud',
		'flywheelsites.com',
		'flywheelstaging.com',
		'pantheonsite.io',
		'cloudwaysapps.com',
		'wpcomstaging.com',
		'instawp.xyz',
		'instawp.co',
		'instawp.link',
		'tastewp.com',
		'mystagingwebsite.com',
		'myftpupload.com',
		'hostingersite.com',
		'runcloud.link',
		'nxcli.net',
		'wpstagecoach.com',
		'sg-host.com',
		'onrocket.site',
		'rapydapps.cloud',
	);

	/**
	 * Top level domains and suffixes that are only used for local development.
	 *
	 * @var string[]
	 */
	private static $dev_suffixes = array(
		'localhost',
		'local',
		'test',
		'invalid',
		'example',
		'lndo.site',
		'ddev.site',
		'wpdev',
	);

	/**
	 * Constructor.
	 *
	 * @param string[] $own_hosts     Hosts of the current site.
	 * @param bool     $site_https    Whether the site uses HTTPS.
	 * @param string[] $ignored_hosts Hosts to skip.
	 * @param string[] $own_paths     Filesystem roots of the current server.
	 */
	public function __construct( array $own_hosts, $site_https, array $ignored_hosts = array(), array $own_paths = array() ) {
		foreach ( $own_hosts as $host ) {
			$this->own_hosts[] = self::bare_host( $host );
		}
		foreach ( $ignored_hosts as $host ) {
			$host = self::bare_host( $host );
			if ( '' !== $host ) {
				$this->ignored_hosts[] = $host;
			}
		}
		foreach ( $own_paths as $path ) {
			$path = rtrim( str_replace( '\\', '/', (string) $path ), '/' ) . '/';
			if ( '/' !== $path ) {
				$this->own_paths[] = strtolower( $path );
			}
		}
		$this->site_https = (bool) $site_https;
	}

	/**
	 * Lowercases a host, strips a trailing dot and a leading "www.".
	 *
	 * @param string $host Host name, optionally with a port.
	 * @return string
	 */
	public static function bare_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		$host = preg_replace( '~^[a-z]+://~', '', $host );
		$host = preg_replace( '~[/?#].*$~', '', $host );
		$host = rtrim( $host, '.' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host;
	}

	/**
	 * Turns JSON-escaped and URL-encoded slashes into plain ones so one
	 * expression can find every variant of a URL.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function normalize( $value ) {
		return str_ireplace( array( '\\/', '%3A%2F%2F', '%2F' ), array( '/', '://', '/' ), $value );
	}

	/**
	 * Finds leftovers in a value.
	 *
	 * @param string $value Raw stored value (may be serialized or JSON).
	 * @return array[] List of findings with the keys type, key and sample.
	 */
	public function find( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return array();
		}

		$found      = array();
		$normalized = self::normalize( $value );

		if ( false !== strpos( $normalized, '//' ) ) {
			$this->find_urls( $normalized, $found );
		}
		if ( false !== strpbrk( $normalized, '/\\' ) ) {
			$this->find_paths( $normalized, $found );
		}

		return array_values( $found );
	}

	/**
	 * Collects URL based findings.
	 *
	 * @param string $normalized Normalized value.
	 * @param array  $found      Findings, keyed by type and key.
	 */
	private function find_urls( $normalized, array &$found ) {
		$pattern = '~(?<![a-z0-9+.\-])(https?:)?//((?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)(:\d{1,5})?([/?#][^\s"\'<>\\\\]*)?~i';
		if ( ! preg_match_all( $pattern, $normalized, $matches, PREG_SET_ORDER ) ) {
			return;
		}

		foreach ( $matches as $match ) {
			$scheme = isset( $match[1] ) ? strtolower( rtrim( $match[1], ':' ) ) : '';
			$host   = strtolower( $match[2] );
			$port   = isset( $match[3] ) ? $match[3] : '';
			$path   = isset( $match[4] ) ? $match[4] : '';

			// A protocol-relative match needs something that looks like a real host.
			if ( '' === $scheme && false === strpos( $host, '.' ) && 'localhost' !== $host ) {
				continue;
			}

			$key  = $host . $port;
			$type = $this->classify( self::bare_host( $key ), $scheme, $path );
			if ( null === $type ) {
				continue;
			}

			$this->add( $found, $type, $key, $match[0] );
		}
	}

	/**
	 * Decides what kind of leftover a URL is.
	 *
	 * @param string $bare   Host without "www.".
	 * @param string $scheme Scheme, empty for protocol-relative URLs.
	 * @param string $path   Path, query and fragment.
	 * @return string|null Finding type or null when the URL is fine.
	 */
	public function classify( $bare, $scheme, $path ) {
		if ( in_array( $bare, $this->own_hosts, true ) ) {
			return ( $this->site_https && 'http' === $scheme ) ? 'insecure' : null;
		}

		if ( $this->is_ignored( $bare ) ) {
			return null;
		}

		if ( self::is_dev_host( $bare ) ) {
			return 'dev';
		}

		if ( self::is_staging_host( $bare ) ) {
			return 'staging';
		}

		if ( preg_match( '~/wp-(?:content|includes|admin|json)(?:/|$)|[?&](?:p|page_id|attachment_id)=\d~i', $path ) ) {
			return 'foreign';
		}

		return null;
	}

	/**
	 * Whether a host is on the ignore list (exact or as a parent domain).
	 *
	 * @param string $bare Host without "www.".
	 * @return bool
	 */
	private function is_ignored( $bare ) {
		$plain = preg_replace( '~:\d+$~', '', $bare );
		foreach ( $this->ignored_hosts as $ignored ) {
			if ( $bare === $ignored || $plain === $ignored || self::ends_with( $plain, '.' . $ignored ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a host is only reachable on a developer machine or private network.
	 *
	 * @param string $bare Host without "www.".
	 * @return bool
	 */
	public static function is_dev_host( $bare ) {
		$plain = preg_replace( '~:\d+$~', '', $bare );

		if ( preg_match( '~^(?:127\.\d+\.\d+\.\d+|0\.0\.0\.0|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(?:1[6-9]|2\d|3[01])\.\d+\.\d+)$~', $plain ) ) {
			return true;
		}

		foreach ( self::$dev_suffixes as $suffix ) {
			if ( $plain === $suffix || self::ends_with( $plain, '.' . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a host looks like a staging or temporary hosting domain.
	 *
	 * @param string $bare Host without "www.".
	 * @return bool
	 */
	public static function is_staging_host( $bare ) {
		$plain = preg_replace( '~:\d+$~', '', $bare );

		foreach ( self::$staging_suffixes as $suffix ) {
			if ( self::ends_with( $plain, '.' . $suffix ) ) {
				return true;
			}
		}

		$labels = explode( '.', $plain );
		if ( count( $labels ) >= 3 && preg_match( '~^(?:staging|stage|stg|dev|develop|test|testing|qa|uat|preprod|preview)\d*$|staging~', $labels[0] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Collects absolute filesystem paths that point at another server.
	 *
	 * @param string $normalized Normalized value.
	 * @param array  $found      Findings, keyed by type and key.
	 */
	private function find_paths( $normalized, array &$found ) {
		$pattern = '~(?<![A-Za-z0-9_.:/\\\\-])(/home\d*/[A-Za-z0-9_.\-]+/|/var/www/(?:vhosts/[A-Za-z0-9_.\-]+/)?|/srv/(?:www|http)/|/Users/[A-Za-z0-9_.\-]+/|/Applications/MAMP/|[A-Za-z]:[\\\\/]+(?:xampp|wamp64|wamp|laragon|MAMP|inetpub|Users)[\\\\/])~';
		if ( ! preg_match_all( $pattern, $normalized, $matches ) ) {
			return;
		}

		foreach ( $matches[1] as $root ) {
			$compare = strtolower( preg_replace( '~[\\\\/]+~', '/', $root ) );
			$own     = false;
			foreach ( $this->own_paths as $own_path ) {
				if ( 0 === strpos( $own_path, $compare ) ) {
					$own = true;
					break;
				}
			}
			if ( ! $own ) {
				$this->add( $found, 'path', $compare, $root );
			}
		}
	}

	/**
	 * Adds or counts a finding.
	 *
	 * @param array  $found  Findings.
	 * @param string $type   Finding type.
	 * @param string $key    Host or path root.
	 * @param string $sample Matched text.
	 */
	private function add( array &$found, $type, $key, $sample ) {
		$id = $type . '|' . $key;
		if ( isset( $found[ $id ] ) ) {
			++$found[ $id ]['count'];
			return;
		}
		$found[ $id ] = array(
			'type'   => $type,
			'key'    => $key,
			'count'  => 1,
			'sample' => substr( $sample, 0, 200 ),
		);
	}

	/**
	 * PHP 7.4 compatible str_ends_with().
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	private static function ends_with( $haystack, $needle ) {
		$length = strlen( $needle );
		return $length <= strlen( $haystack ) && substr( $haystack, -$length ) === $needle;
	}
}
