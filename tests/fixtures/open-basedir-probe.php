<?php

/**
 * Isolated open_basedir probe helper for TemporaryArchive::read_stat() and is_absent() tests.
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/src/RegularFileStat.php';
require_once dirname( __DIR__, 2 ) . '/src/TemporaryArchive.php';
require_once dirname( __DIR__, 2 ) . '/src/TemporaryArchiveException.php';

use RAN\UpdaterSupport\V1\TemporaryArchive;

( static function ( array $paths ): void {
	$output = array();
	foreach ( $paths as $path ) {
		if ( ! is_string( $path ) ) {
			continue;
		}
		$output[ $path ] = array(
			'read_stat' => TemporaryArchive::read_stat( $path ),
			'is_absent' => TemporaryArchive::is_absent( $path ),
		);
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI JSON stdout for isolated subprocess test probe.
	echo json_encode( $output, JSON_THROW_ON_ERROR );
} )( is_array( $_SERVER['argv'] ?? null ) ? array_slice( $_SERVER['argv'], 1 ) : array() );
