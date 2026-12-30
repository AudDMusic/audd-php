<?php

declare(strict_types=1);

// A program for WithoutCurlTest, which starts it without cURL's functions.
// Usage: php without_curl.php <address> <read timeout> [<timeout of an injected Guzzle client>]
//        php without_curl.php <address> <read timeout> cancel
//        php without_curl.php options
//
// It asks the server at this address once, and prints the status of the answer or the error. With `cancel`, it's a
// request that could be cancelled. With `options`, it asks nobody, and prints the names of the options that Guzzle gets.

use AudD\Internal\HttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;

require __DIR__ . '/../../../vendor/autoload.php';

if ($argv[1] === 'options') {
    $handler = static function ($request, array $options) {
        echo implode(' ', array_keys($options));

        return Create::promiseFor(new Response(200, [], '{}'));
    };
    (new HttpClient('token', client: new Client(['handler' => $handler])))->get('http://127.0.0.1:9/', []);
    exit;
}

[, $address, $readTimeout] = $argv;
$cancel = ($argv[3] ?? '') === 'cancel' ? static fn (): bool => false : null;
$client = isset($argv[3]) && !$cancel ? new Client(['timeout' => (float) $argv[3]]) : null;
$http = new HttpClient('token', connectTimeout: 2.0, readTimeout: (float) $readTimeout, client: $client);
try {
    echo $http->get("http://{$address}/", [], cancel: $cancel)->httpStatus;
} catch (Throwable $e) {
    echo $e::class, ': ', $e->getMessage();
}
