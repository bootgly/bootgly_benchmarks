<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI — PHP native functions
 * --------------------------------------------------------------------------
 *
 * PHP's own resolution, through the C library, against the same fake
 * nameserver: inside the workload's sandbox, libc reads the namespace's
 * resolv.conf (127.0.0.1, search `a.test b.test`, ndots 1, one attempt, the
 * load's timeout rounded up to whole seconds — libc's floor is 1 s).
 *
 * - lookup  gethostbynamel() — IPv4 only, so it asks A alone
 * - dial    stream_socket_client('tcp://{name}:{port}') — getaddrinfo()
 *           (A and AAAA), then a blocking connect
 * - batch   gethostbynamel() name after name: both block the process, so a
 *           worker can only serialize them
 */

$Workload = require __DIR__ . '/../../workload.php';


$Workload(static function (array $Context): array {
   $Lookup = static function (string $name): array {
      $Addresses = gethostbynamel($name);

      return [$Addresses === false ? [] : $Addresses, microtime(true)];
   };

   return [
      'lookup' => $Lookup,
      'batch' => static fn (array $names): array => array_map($Lookup, array_values($names)),
      'dial' => static function (string $name, int $port): array {
         $Socket = @stream_socket_client("tcp://{$name}:{$port}", $errno, $error, 5.0);
         $end = microtime(true);
         if ($Socket === false) {
            return [false, $end];
         }
         fclose($Socket);

         return [true, $end];
      },
   ];
});

exit(0);
