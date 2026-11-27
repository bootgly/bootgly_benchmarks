<?php
// @label: 50 lookups at once (20 ms answers)
// @group: Concurrency
// @opponents: all
// 50 fresh names, each answered after 20 ms. One sample = the whole batch. Bootgly resolves them
// together, one Fiber each on one loop; PHP's native lookups block the process, so a worker can
// only run them one after another.

return [
   'scenario' => 'batch',
   'timeout' => 5.0,
   'lookups' => 20,
   'concurrency' => 50,
   'delay' => 0.02,
];
