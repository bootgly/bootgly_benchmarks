<?php
// @label: As-is answer (5 s per try)
// @group: Lookup
// @opponents: all
// A dotted name (`www<i>.example`, ndots 1) is asked as-is first and answered at once.
// The per-try timeout is generous, so no reply is cut: this is the uncensored single-try
// latency, the baseline the per-try budgets are compared against.

return [
   'scenario' => 'as-is',
   'timeout' => 5.0,
   'lookups' => 400,
];
