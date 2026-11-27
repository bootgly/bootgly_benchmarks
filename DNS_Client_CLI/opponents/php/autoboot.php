<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI — PHP native functions
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Benchmark\Opponent;


/** @var \Bootgly\ACI\Tests\Benchmark\Runner $Runner */

$Runner->add(new Opponent(
   name: 'PHP',
   version: fn () => 'v' . PHP_VERSION,
   script: __DIR__ . '/php.php',
));
