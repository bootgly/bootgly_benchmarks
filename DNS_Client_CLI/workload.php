<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI — Shared workload
 * --------------------------------------------------------------------------
 *
 * The single lookup workload every opponent runs, inside a private user +
 * network + mount namespace (`unshare -rnm`, started by the DNS_Client
 * runner). Requiring this file:
 *
 *   1. boots the framework (no platform) and the resolver specs' fixtures;
 *   2. brings the namespace's loopback up and starts the specs' fake
 *      nameserver (`tests/fixtures/Nameserver.php`) on an ephemeral port;
 *   3. routes 127.0.0.1:53 (UDP + TCP) to that port with an nft DNAT rule —
 *      the libc resolver behind PHP's native functions only speaks port 53;
 *   4. bind-mounts its own resolv.conf, nsswitch.conf and hosts over /etc —
 *      in this namespace only: the machine's files are never read or changed.
 *
 * It returns a closure the opponent calls with a factory of its clients:
 *
 *   (require 'workload.php')(static fn (array $Context): array => [
 *      'lookup' => fn (string $name): array{0: list<string>, 1: float, 2?: float},     // addresses, end, start
 *      'dial'   => fn (string $name, int $port): array{0: bool, 1: float, 2?: float},  // connected, end, start
 *      'batch'  => fn (list<string> $names): list<array{0: list<string>, 1: float, 2?: float}>,
 *   ]);
 *
 * A client returns its own start when part of the call is not the lookup's
 * cost (building a test event loop a worker already has); else the workload's
 * stamp before the call counts.
 *
 * `$Context`: `Harness` (the fixture), `timeout` (seconds per try), `port`
 * (the nameserver port the clients must use: 53), `budget` (seconds after
 * which an event loop cuts a lookup that never ends). Every clock read is
 * microtime(true), the clock the fake stamps each received query with (`at`).
 * The samples land in BENCHMARK_RESULT_FILE as JSON.
 */

// @ BOOTGLY_DIR env overrides the default sibling checkout.
$bootglyDir = getenv('BOOTGLY_DIR') ?: __DIR__ . '/../../bootgly';
$bootglyDir = realpath($bootglyDir) ?: $bootglyDir;

// ? Inputs
$loadFile = (string) getenv('BENCHMARK_DNS_LOAD');
$resultFile = (string) getenv('BENCHMARK_RESULT_FILE');
if ($loadFile === '' || is_file($loadFile) === false || $resultFile === '') {
   fwrite(STDERR, "DNS_Client_CLI workload: BENCHMARK_DNS_LOAD and BENCHMARK_RESULT_FILE are required.\n");
   exit(2);
}

// ? Only inside a user namespace of its own: never route or mount on the host
$uidMap = preg_split('/\s+/', trim((string) @file_get_contents('/proc/self/uid_map')));
if (posix_geteuid() !== 0 || $uidMap === ['0', '0', '4294967295']) {
   fwrite(STDERR, "DNS_Client_CLI workload: run it through `unshare -rnm` (the DNS_Client runner does).\n");
   exit(2);
}

// @ Boot the framework (no platform) and the resolver specs' fixtures
$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_WORKING_BASE', $bootglyDir);
define('BOOTGLY_WORKING_DIR', $bootglyDir . DIRECTORY_SEPARATOR);
require "{$bootglyDir}/autoboot.php";
require_once "{$bootglyDir}/Bootgly/WPI/Nodes/DNS_Client_CLI/tests/fixtures/Nameserver.php";
require_once "{$bootglyDir}/Bootgly/WPI/Nodes/DNS_Client_CLI/tests/fixtures/Harness.php";

use Bootgly\ABI\Data\DNS;
use Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures\Harness;


return static function (Closure $Factory) use ($loadFile, $resultFile): void {
   /** @var array{scenario:string,timeout:float,lookups:int,concurrency?:int,delay?:float} $Load */
   $Load = require $loadFile;
   $lookups = (int) getenv('BENCHMARK_DNS_LOOKUPS');
   $lookups = $lookups > 0 ? $lookups : (int) $Load['lookups'];
   $timeout = (float) $Load['timeout'];
   $scenario = (string) $Load['scenario'];
   if (in_array($scenario, ['as-is', 'search-timeout', 'dial', 'batch'], true) === false) {
      fwrite(STDERR, "DNS_Client_CLI workload: unknown scenario '{$scenario}'.\n");
      exit(2);
   }

   // ! A step of the sandbox that fails stops the run: a half-built sandbox would ask the host
   $Run = static function (string $command): void {
      exec("{$command} 2>&1", $output, $status);
      if ($status !== 0) {
         throw new RuntimeException("DNS_Client_CLI workload: `{$command}` failed: " . implode(' ', $output));
      }
   };

   $Run('ip link set lo up');
   $Harness = Harness::start('bench-dns');
   $NS = $Harness->Nameserver;
   $Server = null;

   try {
      // @ 127.0.0.1:53 → the fake's port, for every opponent alike
      $port = $NS->port;
      $Run('nft add table ip bench');
      $Run("nft add chain ip bench out '{ type nat hook output priority -100; }'");
      $Run("nft add rule ip bench out ip daddr 127.0.0.1 udp dport 53 dnat to 127.0.0.1:{$port}");
      $Run("nft add rule ip bench out ip daddr 127.0.0.1 tcp dport 53 dnat to 127.0.0.1:{$port}");

      // @ This namespace's resolver files (libc reads them on the first lookup)
      $seconds = max(1, (int) ceil($timeout));
      $files = [
         'resolv.conf' => "nameserver 127.0.0.1\nsearch a.test b.test\noptions ndots:1 timeout:{$seconds} attempts:1\n",
         'nsswitch.conf' => "hosts: files dns\n",
         'hosts' => "127.0.0.1 localhost\n::1 localhost\n",
      ];
      foreach ($files as $file => $contents) {
         $path = $Harness->write($file, $contents);
         $Run('mount --bind ' . escapeshellarg($path) . ' ' . escapeshellarg("/etc/{$file}"));
      }

      // ! The dial target: a listener the dials connect to (accepted and closed after each)
      $Server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         stream_context_create(['socket' => ['backlog' => 1024]]));
      if ($Server === false) {
         throw new RuntimeException("DNS_Client_CLI workload: cannot listen ({$error})");
      }
      $local = (string) stream_socket_get_name($Server, false);
      $target = (int) substr($local, (int) strrpos($local, ':') + 1);

      // ! A lookup that never ends is cut by the harness: every try, plus slack
      $budget = $timeout * 4 + 5.0;
      $Clients = $Factory(['Harness' => $Harness, 'timeout' => $timeout, 'port' => 53, 'budget' => $budget]);

      // # One sample: script the fake, run the client, read what the fake received
      $Sample = static function (string $tag) use ($Clients, $NS, $Server, $target, $scenario, $Load): array {
         $NS->reset();
         $A = static fn (string $name, string $IP, float $delay = 0.0): array => [
            'answers' => [[$name, DNS::TYPE_A, 60, $IP]], 'delay' => $delay,
         ];

         // @ Batch: N names at once, each answered after the same delay
         if ($scenario === 'batch') {
            $names = [];
            for ($k = 0; $k < (int) ($Load['concurrency'] ?? 50); $k++) {
               $names[] = "b{$tag}-{$k}.example";
               $NS->script("b{$tag}-{$k}.example", DNS::TYPE_A, $A("b{$tag}-{$k}.example", '192.0.2.25', (float) ($Load['delay'] ?? 0.0)));
            }
            $start = microtime(true);
            $Outcomes = $Clients['batch']($names);
            $end = max(array_map(static fn (array $Outcome): float => $Outcome[1], $Outcomes) ?: [microtime(true)]);
            $starts = array_filter(array_map(static fn (array $Outcome): float => (float) ($Outcome[2] ?? 0.0), $Outcomes));
            $start = $starts === [] ? $start : min($starts);
            $ok = count($Outcomes) === count($names);
            foreach ($Outcomes as $Outcome) {
               $ok = $ok && $Outcome[0] === ['192.0.2.25'];
            }

            return [
               'ok' => $ok, 'empty' => false,
               'total' => (int) round(($end - $start) * 1e9), 'lead' => null, 'reply' => null,
            ];
         }

         // @ One name: as-is, after a dropped search-list try, or dialed
         $name = match ($scenario) {
            'search-timeout' => "to{$tag}",
            default => "www{$tag}.example",
         };
         if ($scenario === 'search-timeout') {
            $NS->script("{$name}.a.test", DNS::TYPE_A, ['drop' => true]);
            $NS->script("{$name}.a.test", DNS::TYPE_AAAA, ['drop' => true]);
         }
         if ($scenario === 'dial') {
            // ! A connectable answer, and a NODATA AAAA (getaddrinfo asks both)
            $NS->script($name, DNS::TYPE_A, $A($name, '127.0.0.1'));
            $NS->script($name, DNS::TYPE_AAAA, ['answers' => []]);
         }
         else {
            $NS->script($name, DNS::TYPE_A, $A($name, '192.0.2.25'));
         }

         $start = microtime(true);
         if ($scenario === 'dial') {
            $Outcome = $Clients['dial']($name, $target);
            [$connected, $end] = $Outcome;
            $start = (float) ($Outcome[2] ?? 0.0) ?: $start;
            $ok = $connected;
            $empty = $connected === false;
            // ! Drain the accept queue
            while (($Accepted = @stream_socket_accept($Server, 0)) !== false) {
               fclose($Accepted);
            }
         }
         else {
            $Outcome = $Clients['lookup']($name);
            [$Addresses, $end] = $Outcome;
            $start = (float) ($Outcome[2] ?? 0.0) ?: $start;
            $ok = $Addresses === ['192.0.2.25'];
            $empty = $Addresses === [];
         }

         // @ The first time the as-is name reached the fake
         $arrival = null;
         foreach ($NS->log() as $Query) {
            if ($Query['name'] === $name) {
               $arrival = (float) $Query['at'];
               break;
            }
         }

         return [
            'ok' => $ok,
            'empty' => $empty,
            'total' => (int) round(($end - $start) * 1e9),
            'lead' => $arrival === null ? null : (int) round(($arrival - $start) * 1e9),
            'reply' => $arrival === null ? null : (int) round(($end - $arrival) * 1e9),
         ];
      };

      // @ Warm up autoload, opcache, libc and the fake (unrecorded; fresh names: no cache answers)
      for ($i = 0; $i < 3; $i++) {
         $Sample("w{$i}");
      }

      // @@ Measure
      $samples = [];
      $wall = microtime(true);
      for ($i = 0; $i < $lookups; $i++) {
         $samples[] = $Sample((string) $i);
      }
      $wall = microtime(true) - $wall;

      file_put_contents($resultFile, json_encode([
         'scenario' => $scenario,
         'timeout' => $timeout,
         'lookups' => $lookups,
         'concurrency' => $scenario === 'batch' ? (int) ($Load['concurrency'] ?? 50) : 1,
         'wall' => $wall,
         'samples' => $samples,
      ], JSON_THROW_ON_ERROR));
   }
   finally {
      if (is_resource($Server)) {
         fclose($Server);
      }
      $Harness->stop();
   }
};
