<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Benchmark\Chirper;


use function getenv;

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Projects\Project;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs as ServerConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events as HTTP_Server_Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Configs as ResponseConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database as DatabaseResource;


return new Project(
   name: 'Benchmark Chirper',
   description: 'Laravel Rust comparison (Chirper API + plaintext/json)',
   version: '1.0.0',
   author: 'Bootgly',
   exportable: false,

   boot: function (array $arguments = [], array $options = []): void {
      $Handler = require __DIR__ . '/router/chirper.SAPI.php';

      $Server = new HTTP_Server_CLI(Modes::Daemon);
      $Server
         ->configure(
            new ServerConfigs(
               host: '127.0.0.1',
               port: getenv('PORT') ? (int) getenv('PORT') : 8001,
               workers: getenv('BOOTGLY_WORKERS') ? (int) getenv('BOOTGLY_WORKERS') : 1,
            ),
            new ResponseConfigs(
               Resources: [
                  'Database' => DatabaseResource::provide(__DIR__ . '/configs/'),
               ]
            )
         )
         ->on(HTTP_Server_Events::RequestReceived, $Handler)
         ->start();
   }
);
