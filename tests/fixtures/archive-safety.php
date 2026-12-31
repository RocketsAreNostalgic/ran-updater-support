<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test fixture variables model isolated CLI or WordPress state; declaration prefixes remain checked.


declare(strict_types=1);

$path_bytes = static function ( int $length ): string {
	$parts = array();
	while ( $length > 255 ) {
		$part    = min( 255, $length - 2 );
		$parts[] = str_repeat( 'a', $part );
		$length -= $part + 1;
	}
	$parts[] = str_repeat( 'a', $length );
	return implode( '/', $parts );
};

$polyglot_zip_bytes = static function ( string $local_name, string $central_name, string $payload ): string {
	$crc       = crc32( $payload );
	$length    = strlen( $payload );
	$lfh       = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $length, $length, strlen( $local_name ), 0 ) . $local_name . $payload;
	$cd_offset = strlen( $lfh );
	$cdh       = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0, 0, 0, 0, $crc, $length, $length, strlen( $central_name ), 0, 0, 0, 0, 0100644 << 16, 0 ) . $central_name;
	$eocd      = pack( 'VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen( $cdh ), $cd_offset, 0 );

	return $lfh . $cdh . $eocd;
};

return array(
	'paths'        => array(
		'empty path'             => array( '', null ),
		'file'                   => array(
			'plugin/main.php',
			array(
				'path'      => 'plugin/main.php',
				'directory' => false,
			),
		),
		'directory'              => array(
			'plugin/',
			array(
				'path'      => 'plugin',
				'directory' => true,
			),
		),
		'single trailing slash'  => array(
			'plugin/main.php/',
			array(
				'path'      => 'plugin/main.php',
				'directory' => true,
			),
		),
		'double trailing slash'  => array( 'plugin//', null ),
		'dot'                    => array( './plugin/main.php', null ),
		'dot dot'                => array( 'plugin/../main.php', null ),
		'embedded traversal'     => array( 'plugin/safe/../main.php', null ),
		'empty component'        => array( 'plugin//main.php', null ),
		'absolute path'          => array( '/plugin/main.php', null ),
		'windows drive'          => array( 'C:/plugin/main.php', null ),
		'nul byte'               => array( "plugin/\x00main.php", null ),
		'newline'                => array( "plugin/\nmain.php", null ),
		'control byte'           => array( "plugin/\x01main.php", null ),
		'literal UTF8'           => array( "plugin/\xc3\xa9.php", null ),
		'invalid UTF8'           => array( "plugin/\xc3\x28.php", null ),
		'non ascii byte'         => array( "plugin/\x80main.php", null ),
		'percent encoded UTF8'   => array(
			'plugin/%E2%82%AC.php',
			array(
				'path'      => 'plugin/%E2%82%AC.php',
				'directory' => false,
			),
		),
		'dash underscore dotted' => array(
			'plugin/a-b_c.1.php',
			array(
				'path'      => 'plugin/a-b_c.1.php',
				'directory' => false,
			),
		),
		'backslash'              => array( 'plugin\\main.php', null ),
		'colon'                  => array( 'plugin:main.php', null ),
		'windows reserved'       => array( 'plugin/CON.txt', null ),
		'windows reserved AUX'   => array( 'plugin/AUX', null ),
		'windows reserved PRN'   => array( 'plugin/PRN', null ),
		'windows reserved COM'   => array( 'plugin/COM1.dat', null ),
		'windows reserved COM0'  => array( 'plugin/COM0', null ),
		'windows reserved LPT'   => array( 'plugin/LPT9', null ),
		'windows reserved LPT0'  => array( 'plugin/lpt0.txt', null ),
		'windows reserved CONIN' => array( 'plugin/CONIN$', null ),
		'reserved CONOUT'        => array( 'plugin/conout$.log', null ),
		'windows space dot NUL'  => array( 'plugin/nul .txt', null ),
		'root vcs git file'      => array( 'plugin/.git', null ),
		'root vcs git dir'       => array( 'plugin/.git/', null ),
		'root vcs git child'     => array( 'plugin/.git/HEAD', null ),
		'root vcs git upper'     => array( 'plugin/.GIT/config', null ),
		'root vcs svn'           => array( 'plugin/.svn/entries', null ),
		'root vcs hg'            => array( 'plugin/.hg/', null ),
		'root vcs bzr'           => array( 'plugin/.bzr/branch', null ),
		'root gitignore ok'      => array(
			'plugin/.gitignore',
			array(
				'path'      => 'plugin/.gitignore',
				'directory' => false,
			),
		),
		'root github dir ok'     => array(
			'plugin/.github/ci.yml',
			array(
				'path'      => 'plugin/.github/ci.yml',
				'directory' => false,
			),
		),
		'nested vcs ok'          => array(
			'plugin/vendor/lib/.git/HEAD',
			array(
				'path'      => 'plugin/vendor/lib/.git/HEAD',
				'directory' => false,
			),
		),
		'trailing dot'           => array( 'plugin/main.', null ),
		'trailing space'         => array( 'plugin/main ', null ),
		'less than'              => array( 'plugin/<main', null ),
		'greater than'           => array( 'plugin/>main', null ),
		'quote'                  => array( 'plugin/"main', null ),
		'pipe'                   => array( 'plugin/|main', null ),
		'question'               => array( 'plugin/?main', null ),
		'asterisk'               => array( 'plugin/*main', null ),
		'component 255'          => array(
			str_repeat( 'a', 255 ),
			array(
				'path'      => str_repeat( 'a', 255 ),
				'directory' => false,
			),
		),
		'component 256'          => array( str_repeat( 'a', 256 ), null ),
		'path 1024'              => array(
			$path_bytes( 1024 ),
			array(
				'path'      => $path_bytes( 1024 ),
				'directory' => false,
			),
		),
		'path 1025'              => array(
			$path_bytes( 1025 ),
			array(
				'path'      => $path_bytes( 1025 ),
				'directory' => false,
			),
		),
		'path 2048'              => array(
			$path_bytes( 2048 ),
			array(
				'path'      => $path_bytes( 2048 ),
				'directory' => false,
			),
		),
		'path 4096'              => array(
			$path_bytes( 4096 ),
			array(
				'path'      => $path_bytes( 4096 ),
				'directory' => false,
			),
		),
		'path 4097'              => array( $path_bytes( 4097 ), null ),
	),
	'metadata'     => array(
		'missing origin'                       => array( null, 0, false, 'entry_metadata_unavailable' ),
		'missing attributes'                   => array( 3, null, false, 'entry_metadata_unavailable' ),
		'unix unspecified file'                => array( 3, 0, false, null ),
		'unix unspecified directory'           => array( 3, 0, true, null ),
		'unix regular file'                    => array( 3, 0100000 << 16, false, null ),
		'unix regular directory mismatch'      => array( 3, 0100000 << 16, true, 'entry_type_mismatch' ),
		'unix directory'                       => array( 3, 0040000 << 16, true, null ),
		'unix directory file mismatch'         => array( 3, 0040000 << 16, false, 'entry_type_mismatch' ),
		'unix symlink'                         => array( 3, 0120000 << 16, false, 'entry_type_special' ),
		'unix character device'                => array( 3, 0020000 << 16, false, 'entry_type_special' ),
		'unix block device'                    => array( 3, 0060000 << 16, false, 'entry_type_special' ),
		'unix fifo'                            => array( 3, 0010000 << 16, false, 'entry_type_special' ),
		'unix socket'                          => array( 3, 0140000 << 16, false, 'entry_type_special' ),
		'macos unspecified file'               => array( 19, 0, false, null ),
		'macos unspecified directory'          => array( 19, 0, true, null ),
		'macos regular file'                   => array( 19, 0100644 << 16, false, null ),
		'macos regular directory mismatch'     => array( 19, 0100644 << 16, true, 'entry_type_mismatch' ),
		'macos directory'                      => array( 19, ( 0040755 << 16 ) | 0x10, true, null ),
		'macos directory file mismatch'        => array( 19, 0040755 << 16, false, 'entry_type_mismatch' ),
		'macos symlink'                        => array( 19, 0120777 << 16, false, 'entry_type_special' ),
		'macos fifo'                           => array( 19, 0010644 << 16, false, 'entry_type_special' ),
		'dos zero file'                        => array( 0, 0, false, null ),
		'dos zero directory'                   => array( 0, 0, true, null ),
		'dos directory'                        => array( 0, 0x10, true, null ),
		'dos directory file mismatch'          => array( 0, 0x10, false, 'entry_type_mismatch' ),
		'dos non-directory file'               => array( 0, 0x20, false, null ),
		'dos non-directory directory mismatch' => array( 0, 0x20, true, 'entry_type_mismatch' ),
		'dos volume'                           => array( 0, 0x08, false, 'entry_volume_label' ),
		'dos reparse point'                    => array( 0, 0x0400, false, 'entry_type_special' ),
		'dos reparse directory'                => array( 0, 0x0410, true, 'entry_type_special' ),
		'dos reparse file'                     => array( 0, 0x0420, false, 'entry_type_special' ),
		'dos device'                           => array( 0, 0x0040, false, 'entry_type_special' ),
		'dos ignores unix high word'           => array( 0, 0120000 << 16, false, null ),
		'ntfs zero file'                       => array( 10, 0, false, null ),
		'ntfs zero directory'                  => array( 10, 0, true, null ),
		'ntfs directory'                       => array( 10, 0x10, true, null ),
		'ntfs directory file mismatch'         => array( 10, 0x10, false, 'entry_type_mismatch' ),
		'ntfs archive file'                    => array( 10, 0x20, false, null ),
		'ntfs archive directory mismatch'      => array( 10, 0x20, true, 'entry_type_mismatch' ),
		'ntfs normal file'                     => array( 10, 0x80, false, null ),
		'ntfs normal directory mismatch'       => array( 10, 0x80, true, 'entry_type_mismatch' ),
		'ntfs not content indexed file'        => array( 10, 0x2020, false, null ),
		'ntfs not content indexed directory'   => array( 10, 0x2010, true, null ),
		'ntfs volume'                          => array( 10, 0x08, false, 'entry_volume_label' ),
		'ntfs reparse point'                   => array( 10, 0x0400, false, 'entry_type_special' ),
		'ntfs reparse directory'               => array( 10, 0x0410, true, 'entry_type_special' ),
		'ntfs reparse file'                    => array( 10, 0x0420, false, 'entry_type_special' ),
		'ntfs device'                          => array( 10, 0x0040, false, 'entry_type_special' ),
		'ntfs ignores unix high word'          => array( 10, 0120000 << 16, false, null ),
		'unknown origin'                       => array( 7, 0, false, 'entry_origin_unsupported' ),
	),
	'collisions'   => array(
		'explicit directory with child'      => array(
			array(
				array(
					'path'      => 'plugin',
					'directory' => true,
				),
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
			),
			null,
		),
		'case duplicate'                     => array(
			array(
				array(
					'path'      => 'plugin/Main.php',
					'directory' => false,
				),
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
			),
			'path_duplicate',
		),
		'file before child'                  => array(
			array(
				array(
					'path'      => 'plugin',
					'directory' => false,
				),
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
		'child before file'                  => array(
			array(
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
				array(
					'path'      => 'plugin',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
		'case file before child'             => array(
			array(
				array(
					'path'      => 'Plugin',
					'directory' => false,
				),
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
		'case child before file'             => array(
			array(
				array(
					'path'      => 'plugin/main.php',
					'directory' => false,
				),
				array(
					'path'      => 'PLUGIN',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
		'file sibling before child'          => array(
			array(
				array(
					'path'      => 'a',
					'directory' => false,
				),
				array(
					'path'      => 'a!',
					'directory' => false,
				),
				array(
					'path'      => 'a/child',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
		'file sibling reversed before child' => array(
			array(
				array(
					'path'      => 'a/child',
					'directory' => false,
				),
				array(
					'path'      => 'a!',
					'directory' => false,
				),
				array(
					'path'      => 'a',
					'directory' => false,
				),
			),
			'file_parent_collision',
		),
	),
	'sizes'        => array(
		'empty file'                     => array( 0, 0, false, 100, 131072, null ),
		'empty directory'                => array( 0, 0, true, 100, 131072, null ),
		'directory with payload'         => array( 1, 1, true, 100, 131072, 'entry_directory_payload' ),
		'negative uncompressed size'     => array( -1, 10, false, 100, 131072, 'entry_size_invalid' ),
		'negative compressed size'       => array( 10, -1, false, 100, 131072, 'entry_size_invalid' ),
		'small compressible asset ok'    => array( 32768, 64, false, 100, 131072, null ),
		'just below floor ok'            => array( 131071, 1, false, 100, 131072, null ),
		'at floor exact ratio boundary'  => array( 131100, 1311, false, 100, 131072, null ),
		'at floor over ratio boundary'   => array( 131101, 1311, false, 100, 131072, 'entry_compression_ratio' ),
		'at floor zero compressed size'  => array( 131072, 0, false, 100, 131072, 'entry_compression_ratio' ),
		'zero floor enforces small file' => array( 101, 1, false, 100, 0, 'entry_compression_ratio' ),
		'overflow-safe large compressed' => array( PHP_INT_MAX, PHP_INT_MAX, false, 100, 131072, null ),
	),
	'polyglot_zip' => array(
		'central_name' => 'plugin/ok1.php',
		'local_name'   => 'plugin/CON.php',
		'bytes'        => $polyglot_zip_bytes(
			'plugin/CON.php',
			'plugin/ok1.php',
			"<?php\n/* Plugin Name: Test\n * Version: 1.0.0 */\n"
		),
	),
);
