<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Benchmark\Chirper\router;


use const GET;
use const JSON_UNESCAPED_SLASHES;
use function array_fill;
use function array_keys;
use function ceil;
use function count;
use function ctype_digit;
use function implode;
use function is_string;
use function json_encode;
use function max;
use function str_replace;
use function substr;
use DateTimeInterface;
use Generator;
use Throwable;

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/*
 * Chirper — the same JSON API as Laravel's 2026 framework benchmark
 * (laravel/laravel-framework-benchmarking-2026), issuing the same SQL the
 * Laravel Rust app issues per request:
 *   feed:   COUNT(*) → page of 50 chirps → authors IN (...)
 *   detail: chirp by id → authors IN (id)
 * plus TechEmpower-style /plaintext and /json.
 */

$base = 'http://127.0.0.1:8001';
$path = "{$base}/api/v1/chirps";
$perPage = 50;

$Time = static function (null|string|DateTimeInterface $value): null|string {
   // : MySQL DATETIME (binary protocol → DateTimeImmutable) → RFC 3339 UTC,
   //   the format Laravel Rust serializes
   if ($value instanceof DateTimeInterface) {
      return $value->format('Y-m-d\\TH:i:s\\Z');
   }

   return $value === null ? null : str_replace(' ', 'T', substr($value, 0, 19)) . 'Z';
};

$Author = static function (array $row) use ($Time): array {
   return [
      'id' => (int) $row['id'],
      'username' => $row['username'],
      'created_at' => $Time($row['created_at']),
      'updated_at' => $Time($row['updated_at']),
   ];
};

$Chirp = static function (array $row, null|array $Author) use ($Time): array {
   return [
      'id' => (int) $row['id'],
      'text' => $row['text'],
      'author_id' => (int) $row['author_id'],
      'created_at' => $Time($row['created_at']),
      'updated_at' => $Time($row['updated_at']),
      'author' => $Author,
   ];
};

$Authors = static function (Response $Response, array $ids) use ($Author): array {
   $marks = implode(', ', array_fill(0, count($ids), '?'));
   $Result = $Response->Database->fetch(
      "SELECT authors.*, authors.id AS laravel_through_key FROM authors WHERE authors.id IN ({$marks})",
      $ids
   );

   $Authors = [];
   foreach ($Result->rows as $row) {
      $Authors[(int) $row['id']] = $Author($row);
   }

   return $Authors;
};

$Plaintext = static function (Request $Request, Response $Response) {
   return $Response->Plaintext->send(body: 'Hello, World!');
};

$Json = static function (Request $Request, Response $Response) {
   return $Response->JSON->send('{"message":"Hello, World!"}');
};

$Feed = static function (Request $Request, Response $Response)
use ($Authors, $Chirp, $path, $perPage) {
   $page = $Request->queries['page'] ?? '1';
   $page = is_string($page) && ctype_digit($page) ? max(1, (int) $page) : 1;

   return $Response->defer(function (Response $Response)
   use ($Authors, $Chirp, $page, $path, $perPage): void {
      try {
         $Database = $Response->Database;

         $total = (int) $Database->fetch('SELECT COUNT(*) AS aggregate FROM chirps')->row['aggregate'];
         $offset = ($page - 1) * $perPage;
         // ! Bound LIMIT/OFFSET — a prepared statement, like Laravel Rust's
         $rows = $Database->fetch(
            'SELECT chirps.* FROM chirps ORDER BY chirps.id DESC LIMIT ? OFFSET ?',
            [$perPage, $offset]
         )->rows;

         $ids = [];
         foreach ($rows as $row) {
            $ids[(int) $row['author_id']] = true;
         }
         $Map = $ids === [] ? [] : $Authors($Response, array_keys($ids));

         $data = [];
         foreach ($rows as $row) {
            $data[] = $Chirp($row, $Map[(int) $row['author_id']] ?? null);
         }

         $last = max(1, (int) ceil($total / $perPage));
         $count = count($data);

         $links = [[
            'url' => $page > 1 ? "{$path}?page=" . ($page - 1) : null,
            'label' => '&laquo; Previous',
            'page' => $page > 1 ? $page - 1 : null,
            'active' => false,
         ]];
         for ($number = 1; $number <= $last; $number++) {
            $links[] = [
               'url' => "{$path}?page={$number}",
               'label' => (string) $number,
               'page' => $number,
               'active' => $number === $page,
            ];
         }
         $links[] = [
            'url' => $page < $last ? "{$path}?page=" . ($page + 1) : null,
            'label' => 'Next &raquo;',
            'page' => $page < $last ? $page + 1 : null,
            'active' => false,
         ];

         $Response->JSON->send(json_encode([
            'current_page' => $page,
            'data' => $data,
            'first_page_url' => "{$path}?page=1",
            'from' => $count > 0 ? $offset + 1 : null,
            'last_page' => $last,
            'last_page_url' => "{$path}?page={$last}",
            'links' => $links,
            'next_page_url' => $page < $last ? "{$path}?page=" . ($page + 1) : null,
            'path' => $path,
            'per_page' => $perPage,
            'prev_page_url' => $page > 1 ? "{$path}?page=" . ($page - 1) : null,
            'to' => $count > 0 ? $offset + $count : null,
            'total' => $total,
         ], JSON_UNESCAPED_SLASHES) ?: '{}');
      }
      catch (Throwable $Throwable) {
         $Response(code: 500, body: $Throwable->getMessage());
      }
   });
};

$Show = function (Request $Request, Response $Response) use ($Authors, $Chirp) {
   $id = $this->Params->id;

   if (is_string($id) === false || ctype_digit($id) === false) {
      return $Response(code: 404, body: 'Not Found');
   }

   return $Response->defer(function (Response $Response) use ($Authors, $Chirp, $id): void {
      try {
         $row = $Response->Database->fetch(
            'SELECT chirps.* FROM chirps WHERE chirps.id = ? LIMIT 1',
            [(int) $id]
         )->row;

         if ($row === []) {
            $Response(code: 404, body: 'Not Found');
            return;
         }

         $Map = $Authors($Response, [(int) $row['author_id']]);

         $Response->JSON->send(json_encode(
            $Chirp($row, $Map[(int) $row['author_id']] ?? null),
            JSON_UNESCAPED_SLASHES
         ) ?: '{}');
      }
      catch (Throwable $Throwable) {
         $Response(code: 500, body: $Throwable->getMessage());
      }
   });
};


return static function
(Request $Request, Response $Response, Router $Router)
use ($Plaintext, $Json, $Feed, $Show): Generator
{
   yield $Router->route('/plaintext', $Plaintext, GET);
   yield $Router->route('/json', $Json, GET);
   yield $Router->route('/up', static function (Request $Request, Response $Response) {
      return $Response(body: '');
   }, GET);

   yield $Router->route('/api/v1/chirps', $Feed, GET);
   yield $Router->route('/api/v1/chirps/:id', $Show, GET);

   yield $Router->route('/*', static function (Request $Request, Response $Response) {
      return $Response(code: 404, body: 'Not Found');
   });
};
