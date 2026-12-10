<?php
/**
 * Serialization-safe URL host replacement.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces the scheme and host of URLs, and optionally the folder the old site lived in
 * (for example http://localhost/mysite becomes https://example.com). Works on plain text,
 * JSON-escaped text (page builders) and URL-encoded text, and re-serializes PHP serialized
 * data so string lengths stay valid.
 */
class Trazelio_Replacer {

	/**
	 * Regex fragment matching the host that is being replaced.
	 *
	 * @var string
	 */
	private $from_host_regex;

	/**
	 * Replacement scheme, "http" or "https".
	 *
	 * @var string
	 */
	private $to_scheme;

	/**
	 * Replacement host, optionally with a port.
	 *
	 * @var string
	 */
	private $to_host;

	/**
	 * When set, only URLs that use this scheme are changed.
	 *
	 * @var string
	 */
	private $only_scheme;

	/**
	 * Folder of the old site, for example "/mysite". Empty when the old site lived at the root.
	 *
	 * @var string
	 */
	private $from_path;

	/**
	 * Folder of the new site, for example "/blog". Empty for the root.
	 *
	 * @var string
	 */
	private $to_path;

	/**
	 * Constructor.
	 *
	 * @param string $from_host   Host (and optional port) to replace, exactly as found.
	 * @param string $to_scheme   Target scheme.
	 * @param string $to_host     Target host (and optional port).
	 * @param string $only_scheme Optional scheme filter, used for http to https fixes.
	 * @param string $from_path   Optional folder of the old site, for example "/mysite".
	 * @param string $to_path     Optional folder of the new site.
	 */
	public function __construct( $from_host, $to_scheme, $to_host, $only_scheme = '', $from_path = '', $to_path = '' ) {
		$this->from_host_regex = preg_quote( strtolower( $from_host ), '~' );
		$this->to_scheme       = strtolower( $to_scheme );
		$this->to_host         = strtolower( $to_host );
		$this->only_scheme     = strtolower( $only_scheme );
		$this->from_path       = self::clean_path( $from_path );
		$this->to_path         = self::clean_path( $to_path );
	}

	/**
	 * A folder as "/a/b", or an empty string for the root.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function clean_path( $path ) {
		$path = trim( (string) $path, "/ \t" );
		return '' === $path ? '' : '/' . $path;
	}

	/**
	 * Regex for the old folder written with a given slash style. The folder must end at a
	 * path boundary, so "/mysite" never matches "/mysite2".
	 *
	 * @param string $slash Slash style as a regex: "/", JSON "\\/" or URL-encoded "%2F".
	 * @return string
	 */
	private function path_regex( $slash ) {
		if ( '' === $this->from_path ) {
			return '';
		}
		$parts = array();
		foreach ( explode( '/', ltrim( $this->from_path, '/' ) ) as $part ) {
			$parts[] = preg_quote( $part, '~' );
		}
		return '(' . $slash . implode( $slash, $parts ) . ')(?![A-Za-z0-9_\-]|\.[A-Za-z0-9])';
	}

	/**
	 * The new folder written in the same slash style as the match.
	 *
	 * @param string $slashes Matched double slash: "//", "\/\/" or "%2F%2F".
	 * @return string
	 */
	private function new_path( $slashes ) {
		if ( '' === $this->to_path ) {
			return '';
		}
		$slash = substr( $slashes, 0, (int) ( strlen( $slashes ) / 2 ) );
		return str_replace( '/', $slash, $this->to_path );
	}

	/**
	 * Replaces URLs inside a plain string.
	 *
	 * @param string $value Value.
	 * @param int    $count Incremented by the number of replacements.
	 * @return string
	 */
	public function replace_string( $value, &$count ) {
		$host = $this->from_host_regex;

		// Plain "//" slashes, then JSON-escaped "\/\/" slashes. A ":" right before "//" means another
		// scheme such as ftp:// and is left alone. A dot that ends a sentence is not part of the host.
		$styles = array(
			'//'         => '/',
			'\\\\/\\\\/' => '\\\\/',
		);
		foreach ( $styles as $double => $single ) {
			$path  = $this->path_regex( $single );
			$value = preg_replace_callback(
				'~(?<![a-z0-9+.\-:])(https?:)?(' . $double . ')' . $host . ( '' === $path ? '(?![a-z0-9\-:]|\.[a-z0-9])' : '(?![a-z0-9\-:.])' . $path ) . '~i',
				function ( $m ) use ( &$count ) {
					return $this->rebuild( $m[1], ':', $m[2], $m[0], $count );
				},
				$value
			);
		}

		// URL-encoded "%3A%2F%2F".
		$value = preg_replace_callback(
			'~(?<![a-z0-9+.\-])(https?%3A)?(%2F%2F)' . $host . ( '' === $this->from_path ? '(?![a-z0-9.\-])' : '(?![a-z0-9.\-])' . $this->path_regex( '%2F' ) ) . '~i',
			function ( $m ) use ( &$count ) {
				return $this->rebuild( $m[1], substr( $m[1], -3 ), $m[2], $m[0], $count );
			},
			$value
		);

		return $value;
	}

	/**
	 * Builds the replacement for one match.
	 *
	 * @param string $scheme_part Matched scheme including its separator, may be empty.
	 * @param string $separator   Separator used after the scheme (":" or "%3A").
	 * @param string $slashes     Matched slashes.
	 * @param string $original    Full match.
	 * @param int    $count       Replacement counter.
	 * @return string
	 */
	private function rebuild( $scheme_part, $separator, $slashes, $original, &$count ) {
		$scheme = strtolower( substr( $scheme_part, 0, 5 ) );
		$scheme = rtrim( $scheme, ':%' );

		if ( '' !== $this->only_scheme && $scheme !== $this->only_scheme ) {
			return $original;
		}

		$replacement = ( '' === $scheme_part ? '' : $this->to_scheme . $separator ) . $slashes . $this->to_host . $this->new_path( $slashes );
		if ( $replacement === $original ) {
			return $original;
		}

		++$count;
		return $replacement;
	}

	/**
	 * Replaces URLs inside a raw database value, which may be PHP serialized.
	 *
	 * @param string $raw    Raw value.
	 * @param int    $count  Incremented by the number of replacements.
	 * @param bool   $unsafe Set to true when the value holds objects that cannot be rewritten safely.
	 * @return string The new raw value. Unchanged when $unsafe is true.
	 */
	public function replace_raw( $raw, &$count, &$unsafe ) {
		$local = 0;
		$new   = $this->replace_maybe_serialized( (string) $raw, $local, $unsafe );
		if ( $unsafe ) {
			return (string) $raw;
		}
		$count += $local;
		return $new;
	}

	/**
	 * Handles one string that may contain serialized data.
	 *
	 * @param string $value  Value.
	 * @param int    $count  Replacement counter.
	 * @param bool   $unsafe Unsafe flag.
	 * @return string
	 */
	private function replace_maybe_serialized( $value, &$count, &$unsafe ) {
		if ( ! is_serialized( $value ) ) {
			return $this->replace_string( $value, $count );
		}

		// Only plain objects may be restored. Any other class becomes
		// __PHP_Incomplete_Class, which is detected below, so no code of other
		// plugins is ever run while the data is inspected.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Rewriting serialized data needs the real structure; classes are restricted and broken data is handled below.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => array( 'stdClass' ) ) );
		if ( false === $data && 'b:0;' !== trim( $value ) ) {
			// Broken serialized data: a string replacement would only make it worse.
			$unsafe = true;
			return $value;
		}

		$before = $count;
		$data   = $this->replace_value( $data, $count, $unsafe );
		if ( $unsafe || $count === $before ) {
			return $value;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Re-serializes the data that was read above.
		return serialize( $data );
	}

	/**
	 * Recursively replaces URLs in unserialized data.
	 *
	 * @param mixed $data   Data.
	 * @param int   $count  Replacement counter.
	 * @param bool  $unsafe Unsafe flag.
	 * @return mixed
	 */
	private function replace_value( $data, &$count, &$unsafe ) {
		if ( is_string( $data ) ) {
			return $this->replace_maybe_serialized( $data, $count, $unsafe );
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				$data[ $key ] = $this->replace_value( $item, $count, $unsafe );
				if ( $unsafe ) {
					break;
				}
			}
			return $data;
		}

		if ( is_object( $data ) ) {
			if ( ! ( $data instanceof stdClass ) ) {
				$unsafe = true;
				return $data;
			}
			foreach ( get_object_vars( $data ) as $key => $item ) {
				$data->$key = $this->replace_value( $item, $count, $unsafe );
				if ( $unsafe ) {
					break;
				}
			}
		}

		return $data;
	}
}
