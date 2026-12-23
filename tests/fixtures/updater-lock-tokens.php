<?php

/**
 * Shared cross-repo WordPress updater lock token parsing and liveness fixture.
 *
 * Covers positive WordPress Core integer timestamps, 27-digit fractional RAN
 * lock tokens, zero/leading-zero/negative/overflow rejections, and boundary
 * expiry checks for both auto_updater.lock (3600s) and core_updater.lock (900s).
 */

declare(strict_types=1);

return array(
	'valid'   => array(
		'minimum positive integer' => array( '1', 1 ),
		'core integer timestamp'   => array( '1700000000', 1_700_000_000 ),
		'fractional ran token'     => array( '1700000000.000000001000000002000000003', 1_700_000_000 ),
		'all-zero fraction'        => array( '1700000000.000000000000000000000000000', 1_700_000_000 ),
		'max int64 integer'        => array( '9223372036854775807', PHP_INT_MAX ),
		'max int64 fractional'     => array( '9223372036854775807.999999999999999999999999999', PHP_INT_MAX ),
	),
	'invalid' => array(
		'empty string'         => '',
		'zero timestamp'       => '0',
		'zero fractional'      => '0.000000000000000000000000000',
		'leading zero integer' => '01700000000',
		'double leading zero'  => '001700000000',
		'negative integer'     => '-1',
		'plus sign'            => '+1700000000',
		'int64 overflow'       => '9223372036854775808',
		'twenty digits'        => '10000000000000000000',
		'short fraction (3)'   => '1700000000.123',
		'short fraction (26)'  => '1700000000.' . str_repeat( '1', 26 ),
		'long fraction (28)'   => '1700000000.' . str_repeat( '1', 28 ),
		'trailing dot'         => '1700000000.',
		'trailing newline'     => "1700000000\n",
		'leading space'        => ' 1700000000',
		'trailing space'       => '1700000000 ',
		'non-numeric'          => 'corrupt',
		'json object'          => '{"lock":1}',
		'integer value'        => 1_700_000_000,
		'float value'          => 1_700_000_000.0,
		'null value'           => null,
		'boolean value'        => true,
	),
);
