<?php

declare(strict_types=1);

namespace AudD\Tests\Unit;

use AudD\AudD;
use AudD\Errors\AudDConnectionException;
use AudD\Errors\AudDCustomCatalogAccessException;
use AudD\Errors\AudDException;
use AudD\Errors\AudDInvalidAudioException;
use AudD\Errors\AudDRateLimitException;
use AudD\Errors\AudDServerException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomCatalogTest extends TestCase
{
    private MockHttp $mock;

    /** A client whose requests get these answers, one after the other. */
    private function audd(mixed ...$answers): AudD
    {
        $this->mock = new MockHttp();
        $this->mock->handler->append(...$answers);

        return new AudD('tk', maxRetries: 3, backoffFactor: 0.0, httpClient: $this->mock->buildClient());
    }

    private static function success(mixed $result): Response
    {
        return MockHttp::jsonResponse(200, ['status' => 'success', 'result' => $result]);
    }

    private static function failure(int $code): Response
    {
        return MockHttp::jsonResponse(200, [
            'status' => 'error',
            'error' => ['error_code' => $code, 'error_message' => 'a reason'],
        ]);
    }

    /** @return list<array{string, array<string, string>}> */
    private function asked(): array
    {
        $asked = [];
        foreach ($this->mock->history as ['request' => $request]) {
            parse_str((string) $request->getBody(), $fields);
            $asked[] = [(string) $request->getUri(), $fields];
        }

        return $asked;
    }

    public function testListReturnsTheSongs(): void
    {
        $songs = $this->audd(self::success([
            ['audio_id' => 7, 'duration_ms' => 238034, 'added' => '2026-12-30'],
            ['audio_id' => 5_000_000_000, 'duration_ms' => 215102],
        ]))->customCatalog()->list();

        self::assertSame([7, 5_000_000_000], array_map(static fn ($s) => $s->audio_id, $songs));
        self::assertSame([238034, 215102], array_map(static fn ($s) => $s->duration_ms, $songs));
        self::assertSame(['added' => '2026-12-30'], $songs[0]->extras);
        self::assertSame(['audio_id' => 5_000_000_000, 'duration_ms' => 215102], $songs[1]->rawResponse);
        self::assertSame([['https://api.audd.io/list/', ['api_token' => 'tk']]], $this->asked());
    }

    /** @return iterable<string, array{mixed, list<array{?int, ?int}>}> */
    public static function oddResults(): iterable
    {
        yield 'an empty catalog' => [[], []];
        yield 'no result' => [null, []];
        yield 'a text' => ['nothing', []];
        yield 'odd entries' => [
            [['audio_id' => '7', 'duration_ms' => '238034'], '?', null, ['audio_id' => 8]],
            [[7, 238034], [8, null]],
        ];
    }

    /** @param list<array{?int, ?int}> $expected */
    #[DataProvider('oddResults')]
    public function testListNeverFailsOverAnOddResult(mixed $result, array $expected): void
    {
        $songs = $this->audd(self::success($result))->customCatalog()->list();
        self::assertSame($expected, array_map(static fn ($s) => [$s->audio_id, $s->duration_ms], $songs));
    }

    public function testDeleteSendsTheId(): void
    {
        $this->audd(self::success(null))->customCatalog()->delete(5_000_000_000);
        self::assertSame(
            [['https://api.audd.io/delete/', ['audio_id' => '5000000000', 'api_token' => 'tk']]],
            $this->asked(),
        );
    }

    /** `list` is repeated like every read, `delete` only if nothing was sent, and `add` never. */
    public function testWhatIsSentAgain(): void
    {
        $broken = MockHttp::failedAfterSending('reset', ['connect_time' => 0.1, 'request_size' => 200]);
        $none = MockHttp::couldNotConnect('refused');
        foreach (['list' => [3, 3, 3], 'delete' => [1, 1, 3], 'add' => [1, 1, 1]] as $method => $expected) {
            $arguments = ['list' => [], 'delete' => [7], 'add' => [7, 'https://x.mp3']][$method];
            foreach ([new Response(502), $broken, $none] as $i => $answer) {
                $catalog = $this->audd($answer, $answer, $answer)->customCatalog();
                try {
                    $catalog->$method(...$arguments);
                    self::fail('expected an exception');
                } catch (AudDException $e) {
                    self::assertInstanceOf($i === 0 ? AudDServerException::class : AudDConnectionException::class, $e);
                }
                self::assertCount($expected[$i], $this->mock->history, "$method, answer $i");
            }
        }
    }

    public function testEveryMethodSaysThatTheAccountHasNoAccess(): void
    {
        $catalog = $this->audd(self::failure(905), self::failure(905), self::failure(905))->customCatalog();
        $calls = [
            static fn () => $catalog->add(1, 'https://x.mp3'),
            static fn () => $catalog->list(),
            static fn () => $catalog->delete(1),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('expected an exception');
            } catch (AudDCustomCatalogAccessException $e) {
                self::assertSame(905, $e->errorCode);
                self::assertStringStartsWith('Using a custom catalog requires', $e->apiMessage);
                self::assertStringContainsString('api@audd.io', $e->apiMessage);
            }
        }
    }

    public function testAFileThatIsTooLargeForAnUpload(): void
    {
        try {
            $this->audd(new Response(413, [], '<html></html>'))->customCatalog()->add(1, AudD::bytes('audio'));
            self::fail('expected an exception');
        } catch (AudDInvalidAudioException $e) {
            self::assertSame(413, $e->httpStatus);
            self::assertMatchesRegularExpression('/too large.*URL/', $e->apiMessage);
        }
    }

    public function testTooManyUploadsAtOnce(): void
    {
        $this->expectException(AudDRateLimitException::class);
        $this->audd(self::failure(614))->customCatalog()->add(1, 'https://x.mp3');
    }

    /** The API can take a minute to answer. */
    public function testTheTimeLimitIsAboveTheOneOfTheApi(): void
    {
        $catalog = $this->audd(...array_map(self::success(...), [null, null, [], null]))->customCatalog();
        $catalog->add(1, 'https://x.mp3');
        $catalog->add(2, AudD::bytes('audio'));
        $catalog->list();
        $catalog->delete(1);

        $options = array_column($this->mock->history, 'options');
        self::assertSame([90.0, 90.0, 90.0, 90.0], array_column($options, 'read_timeout'));
        if (\extension_loaded('curl')) {
            $curl = array_column($options, 'curl');
            self::assertSame([90, 90, 90, 90], array_column($curl, CURLOPT_LOW_SPEED_TIME));
        }
    }
}
