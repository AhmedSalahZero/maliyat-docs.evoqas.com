<?php

// ══════════════════════════════════════════════════════════════════
//  One request, sent from its own PHP process with its own database
//  connection, for ConcurrentRequestsTest.
//
//  php send_request.php <user id> <method> <url> <json body>
//                       <start delay ms> <hold after validation ms>
//                       <form request class>
//
//  "hold" pauses this request right after its form was validated and
//  before the controller writes: the moment two real requests overlap.
//  Prints {"status": ..., "errors": {...}}.
// ══════════════════════════════════════════════════════════════════

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

[, $userId, $method, $url, $json, $startDelayMs, $holdMs, $requestClass] = $argv;

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

usleep((int) $startDelayMs * 1000);

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if ((int) $holdMs > 0) {
    $app->afterResolving($requestClass, fn () => usleep((int) $holdMs * 1000));
}

$request = Request::create($url, $method, json_decode($json, true));
$app->instance('request', $request);
$app['auth']->guard('web')->setUser(User::findOrFail((int) $userId));

$response = $kernel->handle($request);

$errors = $app['session.store']->get('errors')?->getBag('default')->toArray() ?? [];

echo json_encode(['status' => $response->getStatusCode(), 'errors' => $errors]);

$kernel->terminate($request, $response);
