<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\InvalidRepositoryPathException;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;

final class RepositoryRelativePathTest extends TestCase {

	public static int $preg_match_calls        = 0;
	public static int $fail_preg_match_on_call = 0;

	public function test_accepts_exact_path_and_component_byte_limits(): void {
		$max_component = 'packages/' . str_repeat( 'a', RepositoryRelativePath::MAX_COMPONENT_BYTES );
		self::assertSame( $max_component, RepositoryRelativePath::normalize( $max_component ) );

		$path_4096 = str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 254 ) . '/a';
		self::assertSame( RepositoryRelativePath::MAX_PATH_BYTES, strlen( $path_4096 ) );
		self::assertSame( $path_4096, RepositoryRelativePath::normalize( $path_4096 ) );

		$path_4096_with_slash = str_repeat( str_repeat( 'a', 255 ) . '/', 16 );
		self::assertSame( RepositoryRelativePath::MAX_PATH_BYTES, strlen( $path_4096_with_slash ) );
		self::assertSame( substr( $path_4096_with_slash, 0, -1 ), RepositoryRelativePath::normalize( $path_4096_with_slash ) );
	}

	public function test_rejects_oversized_paths_and_components_with_fixed_reasons(): void {
		$oversized_path = str_repeat( str_repeat( 'a', 255 ) . '/', 16 ) . 'a';
		self::assertSame( RepositoryRelativePath::MAX_PATH_BYTES + 1, strlen( $oversized_path ) );
		$this->assert_rejected_with_reason( $oversized_path, 'path_too_long' );

		$space_padded_4097 = ' ' . str_repeat( str_repeat( 'a', 255 ) . '/', 15 ) . str_repeat( 'a', 255 ) . ' ';
		self::assertSame( RepositoryRelativePath::MAX_PATH_BYTES + 1, strlen( $space_padded_4097 ) );
		$this->assert_rejected_with_reason( $space_padded_4097, 'path_too_long' );

		$oversized_segment = 'packages/' . str_repeat( 'b', RepositoryRelativePath::MAX_COMPONENT_BYTES + 1 );
		$this->assert_rejected_with_reason( $oversized_segment, 'component_too_long' );
	}

	public function test_length_limits_precede_later_scanning_and_decoding_rules(): void {
		$oversized_with_control = str_repeat( 'a', RepositoryRelativePath::MAX_PATH_BYTES ) . "\0";
		$this->assert_rejected_with_reason( $oversized_with_control, 'path_too_long' );

		$oversized_encoded_segment = 'packages/' . str_repeat( 'a', RepositoryRelativePath::MAX_COMPONENT_BYTES - 2 ) . '%2f';
		self::assertSame( RepositoryRelativePath::MAX_COMPONENT_BYTES + 1, strlen( substr( $oversized_encoded_segment, 9 ) ) );
		$this->assert_rejected_with_reason( $oversized_encoded_segment, 'component_too_long' );
	}

	/** @return array<string, array{int, string, string}> */
	public static function pcre_failure_cases(): array {
		return array(
			'raw control check'      => array( 1, 'packages/plugin', 'path_control_character' ),
			'raw drive-letter check' => array( 2, 'packages/plugin', 'path_drive_letter' ),
			'decoded drive check'    => array( 3, '%41bc/plugin', 'path_encoded_drive_letter' ),
			'decoded control check'  => array( 4, '%41bc/plugin', 'path_encoded_control_character' ),
		);
	}

	#[DataProvider( 'pcre_failure_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fails_closed_when_pcre_returns_false( int $call_number, string $input, string $expected_reason ): void {
		$probe = tempnam( sys_get_temp_dir(), 'ran-pcre-probe-' );
		self::assertIsString( $probe );
		$code = <<<'PHP'
<?php
declare(strict_types=1);
namespace RAN\UpdaterSupport\V1;
use RAN\UpdaterSupport\V1\Tests\RepositoryRelativePathTest;
function preg_match( string $pattern, string $subject ): int|false {
	$call = ++RepositoryRelativePathTest::$preg_match_calls;
	if ( RepositoryRelativePathTest::$fail_preg_match_on_call === $call ) {
		return false;
	}
	return \preg_match( $pattern, $subject );
}
PHP;
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an isolated process-only probe outside maintained PHPStan symbol scope.
			self::assertSame( strlen( $code ), file_put_contents( $probe, $code ) );
			require_once $probe;
			self::$preg_match_calls        = 0;
			self::$fail_preg_match_on_call = $call_number;
			$this->assert_rejected_with_reason( $input, $expected_reason );
		} finally {
			if ( is_file( $probe ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the isolated temporary probe file.
				unlink( $probe );
			}
		}
	}

	private function assert_rejected_with_reason( string $input, string $expected_reason ): void {
		try {
			RepositoryRelativePath::normalize( $input );
			self::fail( 'Expected InvalidRepositoryPathException for reason: ' . $expected_reason );
		} catch ( InvalidRepositoryPathException $exception ) {
			self::assertSame( InvalidRepositoryPathException::MESSAGE, $exception->getMessage() );
			self::assertSame( $expected_reason, $exception->reason() );
		}
	}
}
