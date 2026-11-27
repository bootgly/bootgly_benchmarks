<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly Benchmarks — DNS_Client_CLI case options
 * --------------------------------------------------------------------------
 */

return [
   'burners' => [
      'type' => 'int',
      'default' => 0,
      'vary' => true,
      'description' => 'CPU burner processes per core while a load runs (0 = idle; sweep: 0,2)',
   ],
   'lookups' => [
      'type' => 'int',
      'default' => 0,
      'vary' => false,
      'description' => 'Measured lookups per load (default: 0 = the count each load declares)',
   ],
];
