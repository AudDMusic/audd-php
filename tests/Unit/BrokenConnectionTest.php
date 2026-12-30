<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use AudD\AudD;
use AudD\Errors\AudDConnectionException;
use AudD\Internal\Source;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * How often a file is sent when the server receives it whole and then closes
 * the connection without an answer, and when there is no connection at all. The
 * connections are real, to a server on this machine, so the errors are the ones
 * cURL and Guzzle report.
 */
final class BrokenConnectionTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $output = null;

    protected function setUp(): void
    {
        if (!\extension_loaded('curl')) {
            self::markTestSkipped('ext-curl is required');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function testRecognizeSendsTheFileOnce(): void
    {
        $audd = $this->clientForAServerThatAnswers(0);
        $this->assertConnectionException(static fn () => $audd->recognize(Source::bytes('audio')));
        self::assertSame(1, $this->requestsReceived());
    }

    public function testRecognizeTriesAgainWhenItCannotConnect(): void
    {
        $attempts = 0;
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapRequest(static function (RequestInterface $r) use (&$attempts) {
            $attempts++;
            return $r->withUri(new Uri('http://127.0.0.1:1/')); // nothing listens there
        }));
        $audd = new AudD(apiToken: 'test', backoffFactor: 0.001, httpClient: new Client(['handler' => $stack]));
        $this->assertConnectionException(static fn () => $audd->recognize(Source::bytes('audio')));
        self::assertSame(3, $attempts);
    }

    public function testStreamsListIsSentAgain(): void
    {
        $audd = $this->clientForAServerThatAnswers(0);
        $this->assertConnectionException(static fn () => $audd->streams()->list());
        self::assertSame(3, $this->requestsReceived());
    }

    public function testRecognizeEnterpriseSendsEachFileOnceWhenTheConnectionWasKeptOpen(): void
    {
        $audd = $this->clientForAServerThatAnswers(1);
        $audd->recognizeEnterprise(Source::bytes('first'), limit: 1);
        $this->assertConnectionException(static fn () => $audd->recognizeEnterprise(Source::bytes('second'), limit: 1));
        self::assertSame(2, $this->requestsReceived());
    }

    public function testCustomCatalogAddSendsEachFileOnceWhenTheConnectionWasKeptOpen(): void
    {
        $audd = $this->clientForAServerThatAnswers(1);
        $audd->customCatalog()->add(1, Source::bytes('first'));
        $this->assertConnectionException(static fn () => $audd->customCatalog()->add(2, Source::bytes('second')));
        self::assertSame(2, $this->requestsReceived());
    }

    public function testCustomCatalogDeleteIsSentOnceWhenTheConnectionWasKeptOpen(): void
    {
        $audd = $this->clientForAServerThatAnswers(1);
        $audd->customCatalog()->delete(1);
        $this->assertConnectionException(static fn () => $audd->customCatalog()->delete(2));
        self::assertSame(2, $this->requestsReceived());
    }

    public function testStreamsDeleteIsSentOnceWhenTheConnectionWasKeptOpen(): void
    {
        $audd = $this->clientForAServerThatAnswers(1);
        $audd->streams()->delete(1);
        $this->assertConnectionException(static fn () => $audd->streams()->delete(2));
        self::assertSame(2, $this->requestsReceived());
    }

    public function testRecognizeSendsEachFileOnceWhenOnlyOneAttemptIsAllowed(): void
    {
        $audd = $this->clientForAServerThatAnswers(1, maxRetries: 1);
        $audd->recognize(Source::bytes('first'));
        $this->assertConnectionException(static fn () => $audd->recognize(Source::bytes('second')));
        self::assertSame(2, $this->requestsReceived());
    }

    /** Starts the server; every request of the returned client goes to it. */
    private function clientForAServerThatAnswers(int $requests, int $maxRetries = 3): AudD
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/breaking_server.php', (string) $requests],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->output = $pipes[1];
        $address = trim((string) fgets($this->output));
        self::assertNotSame('', $address, 'the server did not start');

        $stack = HandlerStack::create();
        $stack->push(Middleware::mapRequest(
            static fn (RequestInterface $r) => $r->withUri(new Uri("http://{$address}/")),
        ));

        return new AudD(
            apiToken: 'test',
            maxRetries: $maxRetries,
            backoffFactor: 0.001,
            httpClient: new Client(['handler' => $stack]),
        );
    }

    private function assertConnectionException(\Closure $call): void
    {
        try {
            $call();
        } catch (AudDConnectionException) {
            return;
        }
        self::fail('expected an AudDConnectionException');
    }

    private function requestsReceived(): int
    {
        self::assertIsResource($this->process);
        self::assertIsResource($this->output);
        proc_terminate($this->process);
        return substr_count((string) stream_get_contents($this->output), "request\n");
    }
}
