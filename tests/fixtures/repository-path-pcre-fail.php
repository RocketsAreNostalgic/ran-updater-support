<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1;

use RAN\UpdaterSupport\V1\Tests\RepositoryRelativePathTest;

/**
 * Simulate a PCRE engine failure on a chosen preg_match() call in isolated tests.
 */
function preg_match( string $pattern, string $subject ): int|false {
	$call = ++RepositoryRelativePathTest::$preg_match_calls;
	if ( RepositoryRelativePathTest::$fail_preg_match_on_call === $call ) {
		return false;
	}

	return \preg_match( $pattern, $subject );
}
