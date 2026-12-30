<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The read timeout when PHP doesn't have cURL. Guzzle uses PHP's own streams
 * then, which have a limit of their own: `default_socket_timeout`, 60 seconds
 * by default. The server is a real socket on this machine.
 */
final class WithoutCurlTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($server, "could not listen: {$errstr}");
        $this->server = $server;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
    }

    public function testAnAnswerMayTakeLongerThanPhpsOwnLimit(): void
    {
        [$output] = $this->ask(answerAfter: 2.0, phpsLimit: 1, arguments: ['10']);
        self::assertSame('200', $output);
    }

    public function testTheReadTimeoutHoldsWhenPhpsOwnLimitIsHigher(): void
    {
        [$output, $seconds] = $this->ask(answerAfter: null, phpsLimit: 30, arguments: ['1']);
        self::assertStringContainsString('Exception', $output);
        self::assertLessThan(5.0, $seconds);
    }

    public function testTheTimeoutOfAnInjectedClientIsKept(): void
    {
        [$output, $seconds] = $this->ask(answerAfter: null, phpsLimit: 30, arguments: ['20', '1']);
        self::assertStringContainsString('Exception', $output);
        self::assertLessThan(5.0, $seconds);
    }

    public function testARequestThatCouldBeCancelledIsSent(): void
    {
        [$output] = $this->ask(answerAfter: 0.1, phpsLimit: 30, arguments: ['10', 'cancel']);
        self::assertSame('200', $output);
    }

    /** Guzzle 8 refuses requests with cURL options when it can't use cURL. */
    public function testNoCurlOptionsAreSet(): void
    {
        [$process, $output] = $this->start(['options'], phpsLimit: 30);
        $options = explode(' ', (string) stream_get_contents($output));
        proc_close($process);
        self::assertContains('read_timeout', $options);
        self::assertNotContains('curl', $options);
    }

    /**
     * Starts the program without cURL, and answers its request after some seconds, or never.
     *
     * @param  list<string>        $arguments
     * @return array{string, float} What the program printed, and how long it took
     */
    private function ask(?float $answerAfter, int $phpsLimit, array $arguments): array
    {
        self::assertIsResource($this->server);
        $address = (string) stream_socket_get_name($this->server, false);
        [$process, $printed] = $this->start([$address, ...$arguments], $phpsLimit);
        $connection = stream_socket_accept($this->server, 20);
        self::assertNotFalse($connection, 'the program sends a request');
        $started = microtime(true);
        if ($answerAfter !== null) {
            usleep((int) ($answerAfter * 1_000_000));
            @fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
        }
        $output = stream_get_contents($printed);
        $seconds = microtime(true) - $started;
        fclose($connection);
        proc_close($process);

        return [(string) $output, $seconds];
    }

    /**
     * @param  list<string>               $arguments
     * @return array{resource, resource} The process, and what it prints
     */
    private function start(array $arguments, int $phpsLimit): array
    {
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'disable_functions=curl_exec,curl_multi_exec', '-d', "default_socket_timeout={$phpsLimit}",
                __DIR__ . '/fixtures/without_curl.php', ...$arguments,
            ],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        return [$process, $pipes[1]];
    }
}
