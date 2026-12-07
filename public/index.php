<?php

/*
 * HTTP front controller.
 *
 * Every web request reaches this file: it honours maintenance mode, loads the
 * Composer autoloader, builds the application from bootstrap/app.php and lets
 * Laravel dispatch the request to a route. It contains no application logic.
 */

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
