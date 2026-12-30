<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (PHP_SAPI !== 'cli' || getenv('PROXY_DISPOSABLE_INTEGRATION') !== '1'
    || ! str_starts_with((string) getenv('DB_SOCKET'), '/tmp/tp-integration.')) {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
[$body, $authorization] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create('https://localhost/api/v1/control', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $authorization,
], $body);
$response = $kernel->handle($request);
echo $response->getContent();
$kernel->terminate($request, $response);
