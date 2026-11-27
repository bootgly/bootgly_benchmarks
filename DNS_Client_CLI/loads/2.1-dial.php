<?php
// @label: Dial by name (5 s per try)
// @group: Dial
// @opponents: all
// Resolve `www<i>.example` (answered 127.0.0.1, AAAA NODATA) and connect to a local listener.
// Bootgly: resolve() then connect to the address; PHP: stream_socket_client() with the name
// (getaddrinfo, then connect).

return [
   'scenario' => 'dial',
   'timeout' => 5.0,
   'lookups' => 400,
];
