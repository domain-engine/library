<?php
declare(strict_types=1);

// Swoole: one worker process booted once; every request runs in a coroutine, and with the hooks below a coroutine
// waiting for I/O lets another request of the same worker run meanwhile.
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;

require '/smoke/SmokeApp.php';

$server = new Server('0.0.0.0', 8080);
$server->set(['worker_num' => 1, 'enable_coroutine' => true, 'hook_flags' => SWOOLE_HOOK_ALL, 'log_level' => SWOOLE_LOG_WARNING]);

$app = null;
$server->on('workerStart', static function () use (&$app): void {
    $app = new SmokeApp('swoole');
});
$server->on('request', static function (Request $request, Response $response) use (&$app): void {
    $uri = $request->server['request_uri'] . (isset($request->server['query_string']) ? '?' . $request->server['query_string'] : '');
    [$status, $body] = $app->handle($uri);
    $response->status($status);
    $response->header('Content-Type', 'application/json');
    $response->end($body);
    $app->afterRequest();
});

$server->start();
