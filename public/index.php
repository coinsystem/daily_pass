<?php

declare(strict_types=1);

use Daily\Shared\ApiError;
use Daily\Shared\Runtime;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

require dirname(__DIR__).'/vendor/autoload.php';
$request = Request::createFromGlobals();
try {
    $db = Runtime::database();
    $path = $request->getPathInfo();
    $method = $request->getMethod();
    if ($path === '/health/ready' && $method === 'GET') {
        $db->fetchOne('SELECT 1');
        $response = new JsonResponse(['ready' => true]);
    } else {
        $data = $request->query->all();
        if ($method === 'POST') {
            if ($request->getContentTypeFormat() !== 'json') {
                throw new ApiError('Expected application/json', 415);
            }
            $data = json_decode($request->getContent(), true);
            if (! is_array($data) || ! str_starts_with(ltrim($request->getContent()), '{')) {
                throw new ApiError('Expected a JSON object', 400);
            }
        }
        $app = getenv('APP_ROLE') === 'service'
            ? (new Daily\Service\Application($db))->api()
            : new Daily\Mock\Platform($db, Runtime::http('http://nginx:8080'));
        $response = $app->handle($method, $path, $data);
    }
} catch (ApiError $e) {
    $response = new JsonResponse(['statusCode' => 'ERROR', 'statusDetail' => $e->getMessage()], $e->getCode());
} catch (Throwable $e) {
    error_log('Request failed: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
    $response = new JsonResponse(['statusCode' => 'ERROR', 'statusDetail' => 'Service unavailable'], 503);
}
$response->send();
