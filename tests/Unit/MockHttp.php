<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Test helper: build a Guzzle client backed by a MockHandler with a queue of
 * canned responses.
 */
final class MockHttp
{
    public readonly MockHandler $handler;

    /**
     * @var list<\Psr\Http\Message\RequestInterface>
     */
    public array $history = [];

    public function __construct()
    {
        $this->handler = new MockHandler();
    }

    public function buildClient(): Client
    {
        $stack = HandlerStack::create($this->handler);
        $history = \GuzzleHttp\Middleware::history($this->history);
        $stack->push($history);
        return new Client(['handler' => $stack, 'http_errors' => false]);
    }

    public static function jsonResponse(int $status, mixed $body, array $headers = []): Response
    {
        $defaultHeaders = ['Content-Type' => 'application/json'];
        return new Response(
            $status,
            array_merge($defaultHeaders, $headers),
            json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    public static function rawResponse(int $status, string $body, array $headers = []): Response
    {
        return new Response($status, $headers, $body);
    }

    /** What Guzzle throws when it could not connect: nothing was sent. */
    public static function couldNotConnect(string $message): ConnectException
    {
        return new ConnectException(
            $message,
            new Request('POST', 'https://x'),
            null,
            ['connect_time' => 0.0, 'request_size' => 0], // Guzzle 7 only
        );
    }

    /**
     * What Guzzle throws when the server may have received the request: Guzzle 8
     * a NetworkException, Guzzle 7 a ConnectException with cURL's numbers.
     *
     * @param array<string, int|float> $context
     */
    public static function failedAfterSending(string $message, array $context): TransferException
    {
        $request = new Request('POST', 'https://x');

        return class_exists(NetworkException::class)
            ? new NetworkException($message, $request)
            : new ConnectException($message, $request, null, $context);
    }
}
