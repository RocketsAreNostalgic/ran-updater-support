<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;

final class PluginFileIdentifierTest extends TestCase {

	#[DataProvider( 'identifiers' )]
	public function test_validates_relative_path_shape( string $value, bool $expected ): void {
		self::assertSame( $expected, PluginFileIdentifier::is_valid( $value ) );
		if ( $expected ) {
			self::assertNull( ArchiveSafety::path_failure( $value ) );
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function identifiers(): array {
		$max_segment     = str_repeat( 'a', PluginFileIdentifier::MAX_COMPONENT_BYTES );
		$max_php_segment = str_repeat( 'a', PluginFileIdentifier::MAX_COMPONENT_BYTES - 4 ) . '.php';
		$max_path        = str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 250 ) . '/a.php';
		$over_max_path   = str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 251 ) . '/a.php';

		return array(
			'root level'                  => array( 'main.php', true ),
			'single directory'            => array( 'Package/main.PHP', true ),
			'nested mixed case'           => array( 'Package-1/src_v2/includes/Boot.Main.pHp', true ),
			'numeric segments'            => array( '0/0.php', true ),
			'reserved lookalike console'  => array( 'console/main.php', true ),
			'reserved lookalike com10'    => array( 'com10/main.php', true ),
			'reserved lookalike suffix'   => array( 'my.con/null.php', true ),
			'exact component byte limit'  => array( $max_segment . '/' . $max_php_segment, true ),
			'exact path byte limit'       => array( $max_path, true ),
			'over path byte limit'        => array( $over_max_path, false ),
			'over directory byte limit'   => array( $max_segment . 'a/main.php', false ),
			'over filename byte limit'    => array( 'pkg/' . str_repeat( 'a', PluginFileIdentifier::MAX_COMPONENT_BYTES - 3 ) . '.php', false ),
			'trailing dot directory'      => array( 'a./main.php', false ),
			'nested trailing dot'         => array( 'pkg/sub./main.php', false ),
			'double trailing dot'         => array( 'a../main.php', false ),
			'windows reserved con dir'    => array( 'con/main.php', false ),
			'windows reserved CON dir'    => array( 'CON/main.php', false ),
			'windows reserved prn nested' => array( 'pkg/prn/main.php', false ),
			'windows reserved aux dotted' => array( 'aux.dir/main.php', false ),
			'windows reserved nul file'   => array( 'nul.php', false ),
			'windows reserved NUL file'   => array( 'pkg/NUL.PHP', false ),
			'windows reserved com0 dir'   => array( 'com0/main.php', false ),
			'windows reserved com1 file'  => array( 'pkg/com1.php', false ),
			'windows reserved COM9 ext'   => array( 'pkg/COM9.inc.php', false ),
			'windows reserved lpt0 file'  => array( 'lpt0.php', false ),
			'windows reserved lpt1 dir'   => array( 'lpt1/main.php', false ),
			'windows reserved lpt9 file'  => array( 'pkg/lpt9.php', false ),
			'empty'                       => array( '', false ),
			'absolute'                    => array( '/pkg/main.php', false ),
			'drive path'                  => array( 'C:/pkg/main.php', false ),
			'stream wrapper'              => array( 'file://pkg/main.php', false ),
			'backslash'                   => array( 'pkg\main.php', false ),
			'empty segment'               => array( 'pkg//main.php', false ),
			'dot segment'                 => array( 'pkg/./main.php', false ),
			'parent segment'              => array( 'pkg/../main.php', false ),
			'encoded separator'           => array( 'pkg/%2Fmain.php', false ),
			'extension only'              => array( 'pkg/.php', false ),
			'other extension'             => array( 'pkg/main.php.txt', false ),
			'trailing slash'              => array( 'pkg/main.PHP/', false ),
			'trailing newline'            => array( "pkg/main.php\n", false ),
			'embedded null byte'          => array( "pkg/main\0.php", false ),
			'whitespace'                  => array( 'pkg /main.php', false ),
			'non-ASCII directory'         => array( 'páckage/main.php', false ),
		);
	}

	public function test_byte_limit_boundaries_match_declared_constants(): void {
		$max_path      = str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 250 ) . '/a.php';
		$over_max_path = str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 251 ) . '/a.php';
		self::assertSame( PluginFileIdentifier::MAX_PATH_BYTES, strlen( $max_path ) );
		self::assertSame( PluginFileIdentifier::MAX_PATH_BYTES + 1, strlen( $over_max_path ) );
		self::assertTrue( PluginFileIdentifier::is_valid( $max_path ) );
		self::assertFalse( PluginFileIdentifier::is_valid( $over_max_path ) );
	}
}
