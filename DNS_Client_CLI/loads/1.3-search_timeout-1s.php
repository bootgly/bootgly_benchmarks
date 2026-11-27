<?php
// @label: Search timeout, then as-is (1 s per try)
// @group: Search
// @opponents: all
// The same path as the 0.3 s load, with the 1 s per try the search-list spec uses now.

return [
   'scenario' => 'search-timeout',
   'timeout' => 1.0,
   'lookups' => 40,
];
