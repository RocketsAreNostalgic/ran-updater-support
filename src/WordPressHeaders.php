<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use RuntimeException;

/** Extract header occurrences from WordPress plugin PHP and theme CSS bytes. */
final class WordPressHeaders {

	public const MAX_BYTES = 8192;

	/**
	 * Scan the first 8 KiB using WordPress-style, case-insensitive header labels.
	 *
	 * Each requested key maps to its occurrences in file order. Absent keys are
	 * omitted. Empty values, "0", and identical duplicates are retained.
	 *
	 * @param string                $contents Source bytes.
	 * @param array<string, string> $labels   Result keys mapped to their on-disk labels.
	 * @throws RuntimeException When the header regular expression engine fails.
	 * @return array<string, non-empty-list<string>>
	 */
	public static function parse( string $contents, array $labels ): array {
		$contents = substr( $contents, 0, self::MAX_BYTES );
		$contents = str_replace( array( "\r\n", "\r" ), "\n", $contents );

		$headers = array();
		foreach ( $labels as $key => $label ) {
			$pattern = '/^[ \t]*(?:<\?(?:php)?)?[ \t\/*#@]*'
				. preg_quote( $label, '/' ) . ':(.*?)(?:[ \t\f]*(?:\*\/|\?>)|$)/mi';
			$matched = preg_match_all( $pattern, $contents, $matches );
			if ( false === $matched ) {
				throw new RuntimeException( 'The WordPress header scan failed.' );
			}
			$values = $matches[1] ?? array();
			if ( array() !== $values ) {
				$headers[ $key ] = array_map(
					static fn ( string $value ): string => trim( $value, " \t\v" ),
					$values
				);
			}
		}

		return $headers;
	}

	/**
	 * Return the first requested label key that appears more than once in the first MAX_BYTES, or null.
	 *
	 * Scans the full 8 KiB header window (aligned with WordPress Core get_file_data()) in the
	 * caller's $labels key order rather than stopping at the first comment block.
	 *
	 * @param string                $contents Source bytes.
	 * @param array<string, string> $labels   Result keys mapped to their on-disk labels.
	 * @throws RuntimeException When the header regular expression engine fails.
	 */
	public static function first_duplicate( string $contents, array $labels ): ?string {
		$parsed = self::parse( $contents, $labels );
		foreach ( $labels as $key => $label ) {
			unset( $label );
			if ( 1 < count( $parsed[ $key ] ?? array() ) ) {
				return $key;
			}
		}

		return null;
	}
}
