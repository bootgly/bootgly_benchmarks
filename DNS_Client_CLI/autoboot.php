<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI (resolver lookup latency)
 * --------------------------------------------------------------------------
 *
 * Lookup latency of the async resolver node `Bootgly\WPI\Nodes\DNS_Client_CLI`
 * against the resolver specs' loopback fake nameserver, idle and under CPU
 * load (`--burners=N` per core, sweepable: `--burners=0,2`). Each load is one
 * resolution path; the result is a latency distribution plus how many
 * lookups missed their per-try budget — not a throughput race.
 */

// @ Select runner
$runnerType = strtolower(getenv('BENCHMARK_RUNNER') ?: 'dns_client');

$runnerFile = match ($runnerType) {
   'dns_client' => 'DNS_Client',
   default      => ucfirst($runnerType),
};
$Runner = include __DIR__ . "/../runners/{$runnerFile}.php";

// ? Load set — explicit `default` required (single-set case, no silent default).
//   Skipped under --help (BENCHMARK_HELP), which only needs the Runner options.
$loadSet = strtolower((string) getenv('BENCHMARK_LOAD_SET'));
if (getenv('BENCHMARK_HELP') !== '1' && $loadSet !== 'default') {
   fwrite(STDERR,
      "DNS_Client_CLI benchmark: single load set 'default'. "
      . "Pass --loads=default:<indexes> (e.g. --loads=default:*).\n"
   );
   exit(1);
}

// @ Load PHP loads
$Runner->load(__DIR__ . '/loads');

// @ Auto-register opponents — each folder self-registers via its own autoboot.php
foreach (glob(__DIR__ . '/opponents/*/autoboot.php') as $opponentFile) {
   require $opponentFile;
}

return $Runner;
