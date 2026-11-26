<?php
declare(strict_types=1);

// FrankenPHP worker mode: booted once, then frankenphp_handle_request() serves request after request.
require '/smoke/SmokeApp.php';

ignore_user_abort(true);
$app = new SmokeApp('frankenphp');

$handler = static function () use ($app): void {
    [$status, $body] = $app->handle($_SERVER['REQUEST_URI'] ?? '/');
    http_response_code($status);
    header('Content-Type: application/json');
    echo $body;
};

while (frankenphp_handle_request($handler)) {
    $app->afterRequest();
}
