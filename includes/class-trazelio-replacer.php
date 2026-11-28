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
 * Replaces the scheme and host of URLs while keeping paths untouched. Works
 * on plain text, JSON-escaped text (page builders) and URL-encoded text, and
 * re-serializes PHP serialized data so string lengths stay valid.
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
	 * Constructor.
	 *
	 * @param string $from_host   Host (and optional port) to replace, exactly as found.
	 * @param string $to_scheme   Target scheme.
	 * @param string $to_host     Target host (and optional port).
	 * @param string $only_scheme Optional scheme filter, used for http to https fixes.
	 */
	public function __construct( $from_host, $to_scheme, $to_host, $only_scheme = '' ) {
		$this->from_host_regex = preg_quote( strtolower( $from_host ), '~' );
		$this->to_scheme       = strtolower( $to_scheme );
		$this->to_host         = strtolower( $to_host );
		$this->only_scheme     = strtolower( $only_scheme );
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

		// Plain "//" and JSON-escaped "\/\/" slashes.
		$value = preg_replace_callback(
			'~(?<![a-z0-9+.\-])(https?:)?(//|\\\\/\\\\/)' . $host . '(?![a-z0-9.\-:])~i',
			function ( $m ) use ( &$count ) {
				return $this->rebuild( $m[1], ':', $m[2], $m[0], $count );
			},
			$value
		);

		// URL-encoded "%3A%2F%2F".
		$value = preg_replace_callback(
			'~(?<![a-z0-9+.\-])(https?%3A)?(%2F%2F)' . $host . '(?![a-z0-9.\-])~i',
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

		$replacement = ( '' === $scheme_part ? '' : $this->to_scheme . $separator ) . $slashes . $this->to_host;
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
