<?php

declare(strict_types=1);

return array(
	'archive_paths'    => array(
		'path_empty'                      => array( '' ),
		'path_too_long'                   => array( str_repeat( 'a/', 2048 ) . 'a' ),
		'path_absolute'                   => array( '/plugin/main.php' ),
		'path_control_character'          => array( "plugin/\x00main.php", "plugin/\nmain.php", "plugin/\x7fmain.php", "plugin/\u{0085}.php", "plugin/\u{200D}.php", "plugin/\u{202E}.php", "plugin/\u{2028}.php", "plugin/\xff\x00.php" ),
		'path_unsafe_character'           => array( "plugin/\x80.php", "plugin/\xed\xa0\x80.php", 'plugin\\main.php', 'C:/plugin', 'a<b', 'a|b', 'a*b', 'a?b', 'a"b', 'plugin/画像?.svg' ),
		'path_empty_component'            => array( 'plugin//main.php', 'plugin//', 'plugin///x/' ),
		'path_dot_segment'                => array( './plugin', 'plugin/../main.php', 'plugin/./main.php', 'plugin/..', '..' ),
		'component_too_long'              => array( 'plugin/' . str_repeat( 'a', 256 ) ),
		'component_trailing_dot_or_space' => array( 'plugin/main.', 'plugin/main ', 'plugin./main' ),
		'component_reserved_name'         => array( 'plugin/con', 'plugin/NUL.txt', 'plugin/Aux.tar.gz', 'plugin/com0', 'plugin/com1', 'plugin/lpt0', 'plugin/lpt9.log', 'plugin/CONIN$', 'plugin/CONOUT$.txt', 'plugin/nul .txt', 'plugin/CON  .php', 'plugin/COM¹.png', 'plugin/lPt³', 'plugin/com⁰.txt', 'plugin/lpt⁹.log' ),
		'path_root_vcs_marker'            => array( 'plugin/.git', 'plugin/.git/', 'plugin/.git/HEAD', 'plugin/.GIT/config', 'plugin/.svn/entries', 'plugin/.hg', 'plugin/.bzr/branch', '.git/HEAD' ),
	),
	'entry_types'      => array(
		// Each case is origin, attributes, directory.
		'entry_metadata_unavailable' => array( array( null, 0, false ), array( 3, null, false ), array( null, null, true ) ),
		'entry_type_mismatch'        => array( array( 3, 0100644 << 16, true ), array( 3, 0040755 << 16, false ), array( 19, 0100644 << 16, true ), array( 19, 0040755 << 16, false ), array( 0, 0x10, false ), array( 0, 0x20, true ), array( 10, 0x10, false ), array( 10, 0x20, true ), array( 10, 0x80, true ) ),
		'entry_type_special'         => array( array( 3, 0120777 << 16, false ), array( 3, 0020666 << 16, false ), array( 3, 0060660 << 16, false ), array( 19, 0120777 << 16, false ), array( 10, 0x0400, false ), array( 10, 0x0410, true ), array( 10, 0x0420, false ), array( 10, 0x0040, false ) ),
		'entry_origin_unsupported'   => array( array( 1, 0, false ), array( 7, 0, false ), array( 14, 0x10, true ), array( 255, 0, false ) ),
		'entry_volume_label'         => array( array( 0, 0x08, false ), array( 0, 0x18, true ), array( 10, 0x08, false ), array( 10, 0x18, true ) ),
	),
	'repository_paths' => array(
		'path_too_long'                   => array( str_repeat( 'a/', 2048 ) . 'a', ' ' . str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 255 ) . ' ' ),
		'path_control_character'          => array( "packages/plug\0in", "\tpackages", "packages\n", "packages/\u{202E}plugin", "packages/\u{200D}plugin", "packages/\u{2028}plugin" ),
		'path_unsafe_character'           => array( 'packages/a:b', 'packages/a<b', 'packages/a|b', 'packages/a?b', "packages/\xff" ),
		'path_empty'                      => array( '', '   ' ),
		'path_absolute'                   => array( '/packages' ),
		'path_backslash'                  => array( 'packages\\plugin' ),
		'path_drive_letter'               => array( 'C:/packages', 'z:' ),
		'path_empty_component'            => array( 'packages//plugin', 'packages/plugin//' ),
		'path_dot_segment'                => array( 'packages/./plugin', '..', 'packages/../plugin' ),
		'component_too_long'              => array( 'packages/' . str_repeat( 'a', 256 ), str_repeat( 'a', 256 ) ),
		'component_trailing_dot_or_space' => array( 'packages/plugin.', 'packages/plugin /sub', 'packages/x. /sub' ),
		'component_reserved_name'         => array( 'con.txt', 'packages/CON', 'packages/nul.php', 'packages/COM0', 'packages/COM1', 'packages/lpt0', 'packages/CONIN$', 'packages/conout$.txt', 'packages/nul .txt', 'packages/lpt¹', 'packages/com⁰.txt', 'packages/lpt⁹' ),
		'path_encoded_traversal'          => array( 'packages/%2e%2e', 'packages/%252e', 'packages%2fplugin', 'packages%5cplugin', '%2e' ),
		'path_encoded_drive_letter'       => array( 'C%3A/packages', '%43:/packages', 'C%253A/packages' ),
		'path_encoded_control_character'  => array( 'packages/plug%00in', 'packages/plug%2500in', 'packages/%0a', 'packages/%E2%80%AEplugin' ),
		'path_decode_limit'               => array( 'packages/%' . str_repeat( '25', 8 ) . '41' ),
	),
);
