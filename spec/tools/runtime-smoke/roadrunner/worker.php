<?php
declare(strict_types=1);

// RoadRunner: the PHP worker process is booted once, then waitRequest() serves request after request.
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

require '/roadrunner/vendor/autoload.php';
require '/smoke/SmokeApp.php';

$app = new SmokeApp('roadrunner');
$factory = new Psr17Factory();
$worker = new PSR7Worker(Worker::create(), $factory, $factory, $factory);

while ($request = $worker->waitRequest()) {
    $uri = $request->getUri();
    [$status, $body] = $app->handle($uri->getPath() . ('' === $uri->getQuery() ? '' : '?' . $uri->getQuery()));
    $worker->respond(new Response($status, ['Content-Type' => 'application/json'], $body));
    $app->afterRequest();
}
