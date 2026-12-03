<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — Progress_Bar — Laravel/Symfony Opponent
 * --------------------------------------------------------------------------
 *
 * Renders 250,000 Progress Bar iterations using Symfony ProgressBar (via Laravel).
 * Result is written to BENCHMARK_RESULT_FILE (set by the Runner).
 *
 * Setup: run `composer install` inside bootables/laravel/ first.
 */

// ! Fixed terminal width — both components honour COLUMNS. Without it and without a TTY
//   (JSON mode writes to files), Symfony re-runs `stty -a` on every redraw, which measures
//   process spawning instead of rendering.
putenv('COLUMNS=80');

$bootablesDir = __DIR__ . '/../../bootables/laravel';
$bootglyDir = __DIR__ . '/../../../../bootgly';

require $bootablesDir . '/vendor/autoload.php';

// @ Minimal Bootgly autoload for Benchmark class
define('BOOTGLY_ROOT_BASE', $bootglyDir);
define('BOOTGLY_ROOT_DIR', $bootglyDir . DIRECTORY_SEPARATOR);
define('BOOTGLY_WORKING_BASE', BOOTGLY_ROOT_BASE);
define('BOOTGLY_WORKING_DIR', BOOTGLY_ROOT_DIR);
define('BOOTGLY_STORAGE_BASE', BOOTGLY_WORKING_DIR . 'storage');
define('BOOTGLY_STORAGE_DIR', BOOTGLY_STORAGE_BASE . DIRECTORY_SEPARATOR);
spl_autoload_register(function (string $class) {
   $file = implode('/', explode('\\', $class)) . '.php';
   @include(BOOTGLY_ROOT_DIR . $file);
});

use Bootgly\ACI\Tests\Benchmark;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;


Benchmark::$memory = true;

$output = new ConsoleOutput();
$progressBar = new ProgressBar($output, 250000, 0);

$progressBar->setFormat(<<<'TEMPLATE'
%message%
%current%/%max% [%bar%] %percent%%
⏱️ %elapsed% / 🏁 %remaining%
TEMPLATE);

$progressBar->setRedrawFrequency(1);
$progressBar->minSecondsBetweenRedraws(0);
$progressBar->setBarWidth(10);
$progressBar->setBarCharacter('❤️');
$progressBar->setEmptyBarCharacter('🖤');
$progressBar->setProgressCharacter('');

Benchmark::start('progress');

$progressBar->start();

$i = 0;
while ($i++ < 250000) {
   if ($i === 1) $progressBar->setMessage('Performing progress!');
   if ($i === 125000) $progressBar->setMessage('There\'s only half left...');
   if ($i === 249999) $progressBar->setMessage('Finished!!!');
   $progressBar->advance();
}

$progressBar->finish();

Benchmark::stop('progress');
Benchmark::output('progress');
