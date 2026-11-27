<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI — Bootgly resolver node
 * --------------------------------------------------------------------------
 *
 * `Bootgly\WPI\Nodes\DNS_Client_CLI::resolve()` in a Fiber on a worker-like
 * event loop (the resolver specs' Harness), asking 127.0.0.1:53 — the fake
 * nameserver, through the workload's sandbox. The configuration never reads
 * the machine's files: search `a.test b.test`, ndots 1, one attempt, and a
 * system resolver that never answers.
 *
 * - lookup  one resolve() per loop run
 * - dial    resolve(), then a blocking connect to `tcp://{IP}:{port}` (the
 *           dial the client adopts in 1.4.0; until then emulated here)
 * - batch   every name resolved at once, one Fiber each, on one loop
 *
 * Start and end are stamped inside the Fiber: a worker's loop already runs,
 * so building the fresh test loop Harness::run() needs is not the lookup's
 * cost, and Harness::run() only notices a finished Fiber on its 5 ms tick.
 */

$Workload = require __DIR__ . '/../../workload.php';

use Bootgly\ABI\IO\Resolver;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures\Harness;


$Workload(static function (array $Context): array {
   /** @var Harness $Harness */
   $Harness = $Context['Harness'];
   $budget = (float) $Context['budget'];

   $Silent = new Resolver(
      Lookup: static fn (string $host): false => false,
      List: static fn (string $host): false => false,
      Query: static fn (string $host): false => false
   );
   $DNS = new DNS_Client_CLI()->configure($Harness->configure([
      'port' => (int) $Context['port'],
      'search' => ['a.test', 'b.test'], 'ndots' => 1, 'timeout' => (float) $Context['timeout'],
      'Resolver' => $Silent,
   ]));
   $Bridge = static fn (mixed $value = null): mixed => Fiber::suspend($value);

   // # Resolve every name at once on a fresh loop: [addresses, end, start] per name
   $Resolve = static function (array $names) use ($DNS, $Bridge, $budget): array {
      $Outcomes = [];
      $Tasks = [];
      foreach ($names as $index => $name) {
         $Outcomes[$index] = [[], 0.0, 0.0];
         $Tasks[] = static function () use ($DNS, $Bridge, $name, $index, &$Outcomes): void {
            $start = microtime(true);
            $Outcomes[$index][2] = $start;
            $Addresses = $DNS->resolve($name, $Bridge);
            $Outcomes[$index] = [$Addresses, microtime(true), $start];
         };
      }
      Harness::run($Tasks, $budget);

      // ! A Fiber cut by the budget never stamped its end: it ends now, unanswered
      foreach ($Outcomes as $index => $Outcome) {
         if ($Outcome[1] === 0.0) {
            $Outcomes[$index] = [[], microtime(true), $Outcome[2]];
         }
      }

      return array_values($Outcomes);
   };

   return [
      'lookup' => static fn (string $name): array => $Resolve([$name])[0],
      'batch' => $Resolve,
      'dial' => static function (string $name, int $port) use ($DNS, $Bridge, $budget): array {
         $connected = false;
         $start = 0.0;
         $end = 0.0;
         Harness::run([
            static function () use ($DNS, $Bridge, $name, $port, &$connected, &$start, &$end): void {
               $start = microtime(true);
               $Addresses = $DNS->resolve($name, $Bridge);
               if ($Addresses !== []) {
                  $Socket = @stream_socket_client("tcp://{$Addresses[0]}:{$port}", $errno, $error, 5.0);
                  if ($Socket !== false) {
                     $connected = true;
                     fclose($Socket);
                  }
               }
               $end = microtime(true);
            },
         ], $budget);

         return [$connected, $end === 0.0 ? microtime(true) : $end, $start];
      },
   ];
});

exit(0);
