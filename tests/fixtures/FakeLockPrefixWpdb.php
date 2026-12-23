<?php

declare(strict_types=1);

namespace RAN\UpdaterSupport\V1\Tests\Fixtures;

/** Multisite wpdb test double implementing get_blog_prefix(). */
final class FakeLockPrefixWpdb extends FakeLockWpdb {

	public function get_blog_prefix( int $blog_id ): string {
		return 1 === $blog_id ? $this->base_prefix : $this->base_prefix . $blog_id . '_';
	}
}
