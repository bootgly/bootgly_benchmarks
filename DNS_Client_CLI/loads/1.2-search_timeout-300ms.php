<?php
// @label: Search timeout, then as-is (0.3 s per try)
// @group: Search
// @opponents: bootgly
// `to<i>` with search `a.test`, `b.test` and ndots 1: the `to<i>.a.test` candidate is dropped
// (A and AAAA), its try times out, the timeout ends the search list, and the bare `to<i>` is
// asked as-is and answered. 0.3 s per try: the budget the search-list spec used before it
// moved to 1 s. A lookup that returns no address missed the as-is try's budget.
// Bootgly only: libc's resolv.conf timeout is whole seconds (1 s at least).

return [
   'scenario' => 'search-timeout',
   'timeout' => 0.3,
   'lookups' => 100,
];
