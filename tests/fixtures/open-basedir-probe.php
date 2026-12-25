<?php

/**
 * Isolated open_basedir probe helper for TemporaryArchive::read_stat() and is_absent() tests.
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/src/RegularFileStat.php';
require_once dirname( __DIR__, 2 ) . '/src/TemporaryArchive.php';
require_once dirname( __DIR__, 2 ) . '/src/TemporaryArchiveException.php';
require_once dirname( __DIR__, 2 ) . '/src/WordPressUpgraderSupport.php';

use RAN\UpdaterSupport\V1\TemporaryArchive;
use RAN\UpdaterSupport\V1\WordPressUpgraderSupport;

( static function ( array $args ): void {
	$maintenance_mode = isset( $args[0] ) && '--maintenance' === $args[0];
	$paths            = $maintenance_mode ? array_slice( $args, 1 ) : $args;
	$output           = array();
	foreach ( $paths as $path ) {
		if ( ! is_string( $path ) ) {
			continue;
		}
		$output[ $path ] = $maintenance_mode
			? array( 'maintenance_active' => WordPressUpgraderSupport::is_maintenance_active( $path, 1700001000 ) )
			: array(
				'read_stat' => TemporaryArchive::read_stat( $path ),
				'is_absent' => TemporaryArchive::is_absent( $path ),
			);
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI JSON stdout for isolated subprocess test probe.
	echo json_encode( $output, JSON_THROW_ON_ERROR );
} )( is_array( $_SERVER['argv'] ?? null ) ? array_slice( $_SERVER['argv'], 1 ) : array() );
