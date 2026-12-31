<?php

declare(strict_types=1);

namespace AudD;

use AudD\Errors\AudDConfigurationException;
use AudD\Errors\AudDConnectionException;
use AudD\Internal\HttpClient;
use AudD\Internal\ResponseDecoder;
use AudD\Internal\Retry;
use AudD\Internal\RetryClass;
use AudD\Internal\Source;
use AudD\Internal\SourceBytes;
use AudD\Internal\Timeouts;
use AudD\Models\EnterpriseMatch;
use AudD\Models\RecognitionResult;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Main client for the AudD music recognition API.
 *
 * Quickstart:
 * ```php
 * $audd = new \AudD\AudD(apiToken: 'your-api-token');
 * $r = $audd->recognize('https://audd.tech/example.mp3');
 * if ($r !== null) {
 *     echo $r->artist . ' — ' . $r->title;
 * }
 * ```
 *
 * Resource cleanup: `__destruct` closes the underlying Guzzle client when
 * owned by this instance. Call `$audd->close()` explicitly for early disposal.
 */
final class AudD
{
    private const API_BASE = 'https://api.audd.io';
    private const ENTERPRISE_BASE = 'https://enterprise.audd.io';

    /**
     * Environment variable consulted when apiToken is null/empty.
     */
    public const TOKEN_ENV_VAR = 'AUDD_API_TOKEN';

    private readonly HttpClient $http;
    private readonly HttpClient $enterpriseHttp;

    /** Mutable: rotated by setApiToken(). Read via getApiToken(). */
    private string $apiTokenValue;

    public readonly int $maxRetries;
    public readonly float $backoffFactor;

    /** @var \Closure(AudDEvent): void|null */
    private readonly ?\Closure $onEvent;

    private readonly LoggerInterface $logger;

    private ?Streams $streamsNamespace = null;
    private ?CustomCatalog $customCatalogNamespace = null;
    private ?Advanced $advancedNamespace = null;

    /**
     * Construct an AudD client.
     *
     * The api_token may be omitted (`null` or empty string); in that case the
     * SDK reads the `AUDD_API_TOKEN` environment variable. If neither is set,
     * an `AudDConfigurationException` is thrown — pointing the user to
     * https://dashboard.audd.io for a token.
     *
     * @param int $maxRetries Attempts per call, including the first: `3` sends
     *  a request at most three times, and `0` or `1` sends it once. Which
     *  failures are retried depends on the call (see the README).
     * @param float $backoffFactor Initial backoff in seconds before a retry,
     *  doubled per attempt and jittered.
     * @param \Closure(AudDEvent): void|null $onEvent Optional inspection hook
     *  invoked with `Request`/`Response`/`Exception` events around every
     *  recognize / recognizeEnterprise call. Hook exceptions are swallowed and
     *  routed through `$logger->debug(...)`. The event payload never includes
     *  the api_token or request body bytes.
     * @param LoggerInterface|null $logger Optional PSR-3 logger. When supplied
     *  the SDK emits diagnostic records — onEvent hook failures at `debug`
     *  level, deprecated-parameter (server code 51) notices at `warning`
     *  level. Defaults to `Psr\Log\NullLogger` (silent). The api_token is
     *  never written to the message or context.
     */
    public function __construct(
        ?string $apiToken = null,
        int $maxRetries = 3,
        float $backoffFactor = 0.5,
        ?ClientInterface $httpClient = null,
        ?\Closure $onEvent = null,
        ?LoggerInterface $logger = null,
    ) {
        $resolved = self::resolveToken($apiToken);
        $this->apiTokenValue = $resolved;
        $this->maxRetries = $maxRetries;
        $this->backoffFactor = $backoffFactor;
        $this->onEvent = $onEvent;
        $this->logger = $logger ?? new NullLogger();
        $this->http = new HttpClient(
            apiToken: $resolved,
            connectTimeout: Timeouts::DEFAULT_CONNECT,
            readTimeout: Timeouts::DEFAULT_READ,
            client: $httpClient,
        );
        $this->enterpriseHttp = new HttpClient(
            apiToken: $resolved,
            connectTimeout: Timeouts::ENTERPRISE_CONNECT,
            readTimeout: Timeouts::ENTERPRISE_READ,
            client: $httpClient,
        );
    }

    /**
     * Build an AudD client purely from the `AUDD_API_TOKEN` environment
     * variable. Equivalent to `new AudD()` (which also consults the env)
     * but communicates intent at the call site.
     */
    public static function fromEnvironment(
        int $maxRetries = 3,
        float $backoffFactor = 0.5,
        ?ClientInterface $httpClient = null,
        ?\Closure $onEvent = null,
        ?LoggerInterface $logger = null,
    ): self {
        return new self(
            apiToken: null,
            maxRetries: $maxRetries,
            backoffFactor: $backoffFactor,
            httpClient: $httpClient,
            onEvent: $onEvent,
            logger: $logger,
        );
    }

    /**
     * Read-only view of the current api_token (rotated by setApiToken).
     */
    public function getApiToken(): string
    {
        return $this->apiTokenValue;
    }

    /**
     * Rotate the api_token used for subsequent requests. PHP is single-threaded
     * per request so no lock is needed — in-flight requests already hold the
     * value they were started with on the cURL handle.
     *
     * @throws AudDConfigurationException If `$newToken` is empty.
     */
    public function setApiToken(string $newToken): void
    {
        if ($newToken === '') {
            throw new AudDConfigurationException(
                'setApiToken: new token must be a non-empty string.',
            );
        }
        $this->apiTokenValue = $newToken;
        $this->http->setApiToken($newToken);
        $this->enterpriseHttp->setApiToken($newToken);
    }

    /**
     * Resolve api_token: explicit arg → AUDD_API_TOKEN env → throw.
     */
    private static function resolveToken(?string $apiToken): string
    {
        if ($apiToken !== null && $apiToken !== '') {
            return $apiToken;
        }
        $env = getenv(self::TOKEN_ENV_VAR);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $env = $_ENV[self::TOKEN_ENV_VAR] ?? null;
        if (is_string($env) && $env !== '') {
            return $env;
        }
        throw new AudDConfigurationException(
            'AudD api_token not supplied and ' . self::TOKEN_ENV_VAR . ' env var is unset. '
            . 'Get a token at https://dashboard.audd.io and pass it as '
            . 'new \\AudD\\AudD(apiToken: ...) or set ' . self::TOKEN_ENV_VAR . '.',
        );
    }

    /**
     * Wrap a binary string so `recognize(...)` / `recognizeEnterprise(...)` /
     * `customCatalog()->add(...)` treat it as raw audio bytes rather than a URL
     * or a filesystem path.
     *
     * ```php
     * $result = $audd->recognize(AudD::bytes($clipBytes));
     * ```
     */
    public static function bytes(string $bytes): SourceBytes
    {
        return Source::bytes($bytes);
    }

    public function streams(): Streams
    {
        return $this->streamsNamespace ??= new Streams(
            $this->http,
            $this->readPolicy(),
            $this->mutatingPolicy(),
            fn (): string => $this->apiTokenValue,
        );
    }

    public function customCatalog(): CustomCatalog
    {
        // custom_catalog.add is sent once and never retried automatically;
        // the caller decides whether to send it again.
        return $this->customCatalogNamespace ??= new CustomCatalog(
            $this->http,
            $this->noRetryPolicy(),
            $this->readPolicy(),
            $this->mutatingPolicy(),
        );
    }

    public function advanced(): Advanced
    {
        // Advanced calls (e.g. findLyrics) are metered like recognize, so they
        // use the RECOGNITION retry policy.
        return $this->advancedNamespace ??= new Advanced(
            $this->http,
            $this->recognitionPolicy(),
        );
    }

    /**
     * Recognize an audio sample by URL, file path, PSR-7 stream,
     * resource handle, or wrapped raw bytes (AudD::bytes($buf)). The first
     * 12 seconds of audio are analyzed; use recognizeEnterprise() to scan
     * beyond that.
     *
     * Returns null when the server returned status=success with result=null
     * (no match found) — distinct from raising an error.
     *
     * @phpstan-param string|StreamInterface|SourceBytes|resource $source
     *
     * @param string|list<string>|null $return_metadata  Comma-string or list of metadata keys:
     *                                           apple_music, spotify, deezer, musicbrainz.
     * @param array<string, string>    $extra_parameters Additional form fields
     *                                                   the typed params don't cover. Typed params win on collision.
     */
    public function recognize(
        mixed $source,
        string|array|null $return_metadata = null,
        ?string $market = null,
        ?float $timeout = null,
        array $extra_parameters = [],
    ): ?RecognitionResult {
        $reopen = Source::prepare($source);
        $ret = self::formatReturn($return_metadata);
        $url = self::API_BASE . '/';
        $sendOnce = $this->recognitionPolicy()->sendsOnce();

        $do = function () use ($reopen, $ret, $market, $timeout, $extra_parameters, $sendOnce): \AudD\Internal\HttpResponse {
            [$data, $files] = $reopen();
            // extra_parameters first; typed params win on collision.
            foreach ($extra_parameters as $k => $v) {
                $data[$k] = $v;
            }
            if ($ret !== null) {
                $data['return'] = $ret;
            }
            if ($market !== null) {
                $data['market'] = $market;
            }
            if ($files !== null) {
                return $this->http->postMultipart(self::API_BASE . '/', $data, $files, $timeout, $sendOnce);
            }
            return $this->http->postForm(self::API_BASE . '/', $data, $timeout, $sendOnce);
        };

        $this->safeEmit(new AudDEvent(
            kind: AudDEventKind::Request,
            method: 'recognize',
            url: $url,
        ));
        $started = hrtime(true);

        try {
            $resp = $this->recognitionPolicy()->run($do);
        } catch (TransferException | AudDConnectionException $exc) {
            $this->safeEmit(new AudDEvent(
                kind: AudDEventKind::Exception,
                method: 'recognize',
                url: $url,
                elapsedMs: self::elapsedMs($started),
                extras: ['error_type' => $exc::class],
            ));
            throw $exc instanceof AudDConnectionException
                ? $exc
                : new AudDConnectionException($exc->getMessage(), $exc);
        }

        $this->safeEmit(new AudDEvent(
            kind: AudDEventKind::Response,
            method: 'recognize',
            url: $url,
            requestId: $resp->requestId,
            httpStatus: $resp->httpStatus,
            elapsedMs: self::elapsedMs($started),
        ));

        $body = ResponseDecoder::decodeOrThrow($resp, logger: $this->logger);
        $result = $body['result'] ?? null;
        // A song is a JSON object; json_decode turns that into an array that isn't a list.
        // A list has all the matches in a custom catalog (`all=true`): the first one counts.
        if (is_array($result) && array_is_list($result)) {
            $result = $result[0] ?? null;
        }
        if (!is_array($result) || array_is_list($result)) {
            return null;
        }
        return new RecognitionResult($result);
    }

    /**
     * Recognize a long file (hours, days) on the enterprise endpoint.
     *
     * Returns an empty list when no matches were found. Uses 1-hour read
     * timeout by default for multi-GB uploads. Always pass `limit=1` (or
     * higher) when invoking this against the live API in dev/testing.
     *
     * @phpstan-param string|StreamInterface|SourceBytes|resource $source
     *
     * @param string|list<string>|null $return_metadata
     * @param array<string, string>    $extra_parameters Additional form fields
     *                                                   the typed params don't cover. Typed params win on collision.
     *
     * @return list<EnterpriseMatch>
     */
    public function recognizeEnterprise(
        mixed $source,
        string|array|null $return_metadata = null,
        ?int $skip = null,
        ?int $every = null,
        ?int $limit = null,
        ?int $skipFirstSeconds = null,
        ?bool $useTimecode = null,
        ?bool $accurateOffsets = null,
        ?float $timeout = null,
        array $extra_parameters = [],
    ): array {
        $reopen = Source::prepare($source);
        $ret = self::formatReturn($return_metadata);
        // Accurate offsets are on by default — the file-relative start_seconds /
        // end_seconds are only as precise as the server's offsets allow. The
        // caller can still opt out by passing accurateOffsets: false explicitly.
        $extra = self::buildEnterpriseFields(
            $ret,
            $skip,
            $every,
            $limit,
            $skipFirstSeconds,
            $useTimecode,
            $accurateOffsets ?? true,
        );
        $url = self::ENTERPRISE_BASE . '/';

        $do = function () use ($reopen, $extra, $timeout, $extra_parameters): \AudD\Internal\HttpResponse {
            [$data, $files] = $reopen();
            // extra_parameters first; typed fields override on collision.
            foreach ($extra_parameters as $k => $v) {
                $data[$k] = $v;
            }
            foreach ($extra as $k => $v) {
                $data[$k] = $v;
            }
            if ($files !== null) {
                return $this->enterpriseHttp->postMultipart(
                    self::ENTERPRISE_BASE . '/',
                    $data,
                    $files,
                    $timeout,
                    sendOnce: true,
                );
            }
            return $this->enterpriseHttp->postForm(self::ENTERPRISE_BASE . '/', $data, $timeout, sendOnce: true);
        };

        $this->safeEmit(new AudDEvent(
            kind: AudDEventKind::Request,
            method: 'recognizeEnterprise',
            url: $url,
        ));
        $started = hrtime(true);

        try {
            $resp = $this->recognitionPolicy()->run($do);
        } catch (TransferException | AudDConnectionException $exc) {
            $this->safeEmit(new AudDEvent(
                kind: AudDEventKind::Exception,
                method: 'recognizeEnterprise',
                url: $url,
                elapsedMs: self::elapsedMs($started),
                extras: ['error_type' => $exc::class],
            ));
            throw $exc instanceof AudDConnectionException
                ? $exc
                : new AudDConnectionException($exc->getMessage(), $exc);
        }

        $this->safeEmit(new AudDEvent(
            kind: AudDEventKind::Response,
            method: 'recognizeEnterprise',
            url: $url,
            requestId: $resp->requestId,
            httpStatus: $resp->httpStatus,
            elapsedMs: self::elapsedMs($started),
        ));

        $body = ResponseDecoder::decodeOrThrow($resp, logger: $this->logger);
        $chunks = $body['result'] ?? [];
        if (!is_array($chunks)) {
            return [];
        }
        $out = [];
        foreach ($chunks as $chunk) {
            if (!is_array($chunk)) {
                continue;
            }
            $songs = $chunk['songs'] ?? [];
            if (!is_array($songs)) {
                continue;
            }
            $base = self::offsetToSeconds(self::asOptString($chunk['offset'] ?? null));
            foreach ($songs as $song) {
                if (!is_array($song)) {
                    continue;
                }
                if ($base !== null) {
                    // Anchor the fragment-relative ms offsets to the chunk's
                    // position in the user's file. A missing start counts as
                    // 0 ms; without an end offset, the end is unknown.
                    $start = self::asOptInt($song['start_offset'] ?? null) ?? 0;
                    $end = self::asOptInt($song['end_offset'] ?? null) ?? 0;
                    // Add whole milliseconds and divide once: 24 + 9.02 is
                    // 33.019999999999996, 33020 / 1000 is 33.02.
                    $baseMs = round($base * 1000);
                    $song['start_seconds'] = ($baseMs + $start) / 1000;
                    $song['end_seconds'] = $end !== 0 ? ($baseMs + $end) / 1000 : null;
                }
                $out[] = new EnterpriseMatch($song);
            }
        }
        return $out;
    }

    public function close(): void
    {
        $this->http->close();
        $this->enterpriseHttp->close();
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Invoke `onEvent` swallowing any exception so observability never breaks
     * the request path. Hook errors are routed through the PSR-3 logger at
     * `debug` level (defaults to `NullLogger` — silent).
     */
    private function safeEmit(AudDEvent $event): void
    {
        $hook = $this->onEvent;
        if ($hook === null) {
            return;
        }
        try {
            $hook($event);
        } catch (\Throwable $exc) {
            $this->logger->debug(
                'audd: onEvent hook threw',
                ['exception' => $exc],
            );
        }
    }

    /**
     * Convert a hrtime(true) start point (nanoseconds) into elapsed
     * milliseconds.
     */
    private static function elapsedMs(int $startedNs): float
    {
        return (hrtime(true) - $startedNs) / 1_000_000.0;
    }

    private function readPolicy(): Retry
    {
        return new Retry(RetryClass::READ, $this->maxRetries, $this->backoffFactor);
    }

    private function recognitionPolicy(): Retry
    {
        return new Retry(RetryClass::RECOGNITION, $this->maxRetries, $this->backoffFactor);
    }

    private function mutatingPolicy(): Retry
    {
        return new Retry(RetryClass::MUTATING, $this->maxRetries, $this->backoffFactor);
    }

    private function noRetryPolicy(): Retry
    {
        // maxAttempts=1 → exactly one attempt, no retries. Used for
        // custom_catalog.add, which the caller re-sends only after checking
        // the error.
        return new Retry(RetryClass::NONE, maxAttempts: 1, backoffFactor: $this->backoffFactor);
    }

    /**
     * @param string|list<string>|null $return_metadata
     */
    private static function formatReturn(string|array|null $return_metadata): ?string
    {
        if ($return_metadata === null) {
            return null;
        }
        if (is_string($return_metadata)) {
            return $return_metadata;
        }
        return implode(',', $return_metadata);
    }

    /**
     * @return array<string, string>
     */
    private static function buildEnterpriseFields(
        ?string $returnStr,
        ?int $skip,
        ?int $every,
        ?int $limit,
        ?int $skipFirstSeconds,
        ?bool $useTimecode,
        ?bool $accurateOffsets,
    ): array {
        $fields = [];
        if ($returnStr !== null) {
            $fields['return'] = $returnStr;
        }
        foreach (
            [
                'skip' => $skip,
                'every' => $every,
                'limit' => $limit,
                'skip_first_seconds' => $skipFirstSeconds,
            ] as $k => $v
        ) {
            if ($v !== null) {
                $fields[$k] = (string) $v;
            }
        }
        if ($useTimecode !== null) {
            $fields['use_timecode'] = $useTimecode ? 'true' : 'false';
        }
        if ($accurateOffsets !== null) {
            $fields['accurate_offsets'] = $accurateOffsets ? 'true' : 'false';
        }
        return $fields;
    }

    /**
     * Parse a chunk `offset` to seconds. Accepts "SS", "MM:SS", "HH:MM:SS" or a
     * bare numeric (seconds). Returns null on anything unparseable. Never throws.
     */
    private static function offsetToSeconds(?string $offset): ?float
    {
        if ($offset === null) {
            return null;
        }
        $offset = trim($offset);
        if ($offset === '') {
            return null;
        }
        if (str_contains($offset, ':')) {
            $parts = explode(':', $offset);
            if (count($parts) > 3) {
                return null;
            }
            $total = 0.0;
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '' || !is_numeric($part)) {
                    return null;
                }
                $total = $total * 60 + (float) $part;
            }
            return $total;
        }
        return is_numeric($offset) ? (float) $offset : null;
    }

    private static function asOptString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return null;
    }

    private static function asOptInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return null;
    }
}
