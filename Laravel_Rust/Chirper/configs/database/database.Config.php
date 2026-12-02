<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ADI\Databases\SQL\Config as ADIConfig;
use Bootgly\API\Environment\Configs\Config;
use Bootgly\API\Environment\Configs\Config\Types;


// Chirper (Laravel Rust comparison) — MySQL only, plaintext localhost connection.
return new Config(scope: 'database')
   ->Enabled->bind(key: 'DB_ENABLED', default: true, cast: Types::Boolean)
   ->Default->bind(key: 'DB_CONNECTION', default: 'mysql')
   ->Connections
      ->MySQL
         ->Driver->bind(key: '', default: 'mysql')
         ->Host->bind(key: 'DB_HOST', default: '127.0.0.1')
         ->Port->bind(key: 'DB_PORT', default: 3307, cast: Types::Integer)
         ->Database->bind(key: 'DB_NAME', default: 'chirper_bootgly')
         ->Username->bind(key: 'DB_USER', default: 'root')
         ->Password->bind(key: 'DB_PASS', default: '')
         ->Timeout->bind(key: 'DB_TIMEOUT', default: ADIConfig::DEFAULT_TIMEOUT, cast: Types::Float)
         ->Statements->bind(key: 'DB_STATEMENTS', default: ADIConfig::DEFAULT_STATEMENTS, cast: Types::Integer)
         ->Secure
            ->Mode->bind(key: 'DB_SSLMODE', default: ADIConfig::SECURE_DISABLE)
            ->Verify->bind(key: 'DB_SSLVERIFY', default: false, cast: Types::Boolean)
            ->Peer->bind(key: 'DB_SSLPEER', default: null)
            ->CAFile->bind(key: 'DB_SSLCAFILE', default: ADIConfig::DEFAULT_SECURE_CAFILE)
            ->Key->bind(key: 'DB_SERVER_PUBLIC_KEY', default: ADIConfig::DEFAULT_SECURE_KEY)
            ->up()
         ->Pool
            ->Min->bind(key: 'DB_POOL_MIN', default: ADIConfig::DEFAULT_POOL_MIN, cast: Types::Integer)
            ->Max->bind(key: 'DB_POOL_MAX', default: 5, cast: Types::Integer)
            ->up()
         ->Routing
            ->Sticky->bind(key: 'DB_ROUTING_STICKY', default: ADIConfig::DEFAULT_ROUTING_STICKY, cast: Types::Float)
            ->up()
         ->up()
      ->up();
