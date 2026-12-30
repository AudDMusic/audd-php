<?php

declare(strict_types=1);

namespace AudD;

use AudD\Errors\AudDApiException;
use AudD\Errors\AudDBlockedException;
use AudD\Errors\AudDConnectionException;
use AudD\Errors\AudDInvalidRequestException;
use AudD\Errors\AudDSerializationException;
use AudD\Errors\AudDServerException;
use AudD\Errors\ErrorMapping;
use AudD\Internal\HttpClient;
use AudD\Internal\HttpResponse;
use AudD\Internal\Retry;
use AudD\Internal\Timeouts;
use AudD\Models\CallbackEvent;
use AudD\Models\Stream;
use AudD\Models\StreamCallbackMatch;
use AudD\Models\StreamCallbackNotification;
use AudD\Models\StreamPlay;
use AudD\Models\StreamPlaysPage;
use AudD\Models\StreamReportFile;
use AudD\Models\StreamReportRow;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Streams namespace — real-time recognition stream management, stored plays
 * and airplay reports. Reached via `$audd->streams()->...`.
 *
 * Longpoll preflight: by default `longpoll(...)` performs a one-time
 * `getCallbackUrl()` preflight. If the server returns code 19 (no callback
 * URL configured), this raises AudDInvalidRequestException with a
 * remediation hint. Pass `skipCallbackCheck: true` to skip.
 */
final class Streams
{
    private const API_BASE = 'https://api.audd.io';
    private const NO_CALLBACK_ERROR_CODE = 19;
    private const NO_CALLBACK_MESSAGE =
        'No callback URL is configured for this account. '
        . 'Set one with $audd->streams()->setCallbackUrl(...).';
    private const PREFLIGHT_HINT =
        "Longpoll won't deliver events because no callback URL is configured for this account. "
        . 'Set one first via $audd->streams()->setCallbackUrl(...) — `https://audd.tech/empty/` is fine '
        . "if you only want longpolling and don't need a real receiver. "
        . 'To skip this check, pass skipCallbackCheck=true.';
    private const HTTP_CLIENT_ERROR_FLOOR = 400;
    private const PART_SECONDS = 90 * 86400;
    /** A longer range for `plays` is a mistake, such as a date that means "no end". */
    private const YEARS_100_SECONDS = 36_525 * 86400;
    /** As seconds, a larger number is a time after the year 5000, so it's in milliseconds. */
    private const MAX_SECONDS = 100_000_000_000;

    /** @var \Closure(): string */
    private readonly \Closure $apiTokenGetter;

    /**
     * @param \Closure(): string $apiTokenGetter Resolves the current api_token
     *                                           on each call (so token rotation
     *                                           via AudD::setApiToken is picked
     *                                           up by deriveLongpollCategory).
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Retry $readPolicy,
        private readonly Retry $mutatingPolicy,
        \Closure $apiTokenGetter,
    ) {
        $this->apiTokenGetter = $apiTokenGetter;
    }

    public function deriveLongpollCategory(int $radioId): string
    {
        return Helpers::deriveLongpollCategory(($this->apiTokenGetter)(), $radioId);
    }

    /**
     * Parse a callback body into a typed `CallbackEvent`. Exactly one
     * of `$result->match`/`$result->notification` is non-null on success.
     *
     * Accepts a parsed associative array — for raw bytes or a PSR-7 request,
     * use `handleCallback(...)` instead.
     *
     * @param array<string, mixed> $body
     *
     * @throws AudDSerializationException When the body contains neither a
     *                                    `result` nor a `notification` block,
     *                                    or when those blocks are malformed.
     */
    public static function parseCallback(array $body): CallbackEvent
    {
        $notification = $body['notification'] ?? null;
        if (is_array($notification) && !array_is_list($notification)) {
            $notif = new StreamCallbackNotification($notification, $body['time'] ?? null);
            return new CallbackEvent(match: null, notification: $notif);
        }
        if (isset($body['result']) && is_array($body['result'])) {
            /** @var array<string, mixed> $result */
            $result = $body['result'];
            if (!isset($result['results']) || !is_array($result['results']) || $result['results'] === []) {
                throw new AudDSerializationException(
                    'callback result.results is empty',
                    self::asJsonText($body),
                );
            }
            $match = new StreamCallbackMatch($result);
            return new CallbackEvent(match: $match, notification: null);
        }
        throw new AudDSerializationException(
            'callback body has neither result nor notification',
            self::asJsonText($body),
        );
    }

    /**
     * Higher-level callback parser that accepts a PSR-7 ServerRequest, raw
     * bytes, or a pre-decoded array. Reads the request body when a PSR-7
     * request is supplied. Returns the same `CallbackEvent` as
     * `parseCallback()`.
     *
     * @param ServerRequestInterface|StreamInterface|string|array<string, mixed> $bodyOrRequest
     *
     * @throws AudDSerializationException When the body cannot be decoded or
     *                                    contains neither `result` nor
     *                                    `notification`.
     */
    public static function handleCallback(mixed $bodyOrRequest): CallbackEvent
    {
        if ($bodyOrRequest instanceof ServerRequestInterface) {
            $bodyOrRequest = (string) $bodyOrRequest->getBody();
        } elseif ($bodyOrRequest instanceof StreamInterface) {
            $bodyOrRequest = (string) $bodyOrRequest;
        }
        if (is_string($bodyOrRequest)) {
            try {
                $decoded = json_decode($bodyOrRequest, associative: true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exc) {
                throw new AudDSerializationException(
                    'callback body is not valid JSON: ' . $exc->getMessage(),
                    $bodyOrRequest,
                );
            }
            if (!is_array($decoded)) {
                throw new AudDSerializationException(
                    'callback body did not parse to an associative array',
                    $bodyOrRequest,
                );
            }
            $bodyOrRequest = $decoded;
        }
        if (!is_array($bodyOrRequest)) {
            throw new AudDSerializationException(
                'handleCallback: unsupported body type ' . get_debug_type($bodyOrRequest),
                '',
            );
        }
        /** @var array<string, mixed> $bodyOrRequest */
        return self::parseCallback($bodyOrRequest);
    }

    /**
     * @param string|list<string>|null $returnMetadata
     * @param array<string, string>    $extraParameters Additional form fields the
     *                                                  typed params don't cover. Typed params (`url`) win on collision.
     */
    public function setCallbackUrl(
        string $url,
        string|array|null $returnMetadata = null,
        array $extraParameters = [],
    ): void {
        $url = Helpers::addReturnToUrl($url, $returnMetadata);
        $data = $extraParameters;
        $data['url'] = $url;
        $this->postFor('setCallbackUrl', $data, $this->mutatingPolicy);
    }

    /**
     * The callback URL configured for this account.
     *
     * @throws AudDBlockedException With `errorCode` 19 when no callback URL is
     *                              configured; the message says so and names
     *                              `setCallbackUrl(...)`.
     */
    public function getCallbackUrl(): string
    {
        try {
            $result = $this->postFor('getCallbackUrl', [], $this->readPolicy);
        } catch (AudDBlockedException $exc) {
            if ($exc->errorCode !== self::NO_CALLBACK_ERROR_CODE) {
                throw $exc;
            }
            throw new AudDBlockedException(
                errorCode: $exc->errorCode,
                apiMessage: self::NO_CALLBACK_MESSAGE . ' [Server message: ' . $exc->apiMessage . ']',
                httpStatus: $exc->httpStatus,
                requestId: $exc->requestId,
                requestedParams: $exc->requestedParams,
                requestMethod: $exc->requestMethod,
                brandedMessage: $exc->brandedMessage,
                rawResponse: $exc->rawResponse,
            );
        }
        return is_string($result) ? $result : (string) $result;
    }

    /**
     * Add a new real-time stream subscription.
     *
     * Accepts direct stream URLs (DASH, Icecast, HLS, m3u/m3u8) and shortcuts:
     * `twitch:<channel>`, `youtube:<video_id>`, `youtube-ch:<channel_id>`.
     *
     * @param string|null $callbacks Pass `"before"` to deliver callbacks at song start
     *                               instead of song end.
     * @param array<string, string> $extraParameters Additional form fields the typed
     *                                               params don't cover. Typed params
     *                                               (`url`, `radio_id`, `callbacks`)
     *                                               win on collision.
     */
    public function add(
        string $url,
        int $radioId,
        ?string $callbacks = null,
        array $extraParameters = [],
    ): void {
        $data = $extraParameters;
        $data['url'] = $url;
        $data['radio_id'] = (string) $radioId;
        if ($callbacks !== null) {
            $data['callbacks'] = $callbacks;
        }
        $this->postFor('addStream', $data, $this->mutatingPolicy);
    }

    public function setUrl(int $radioId, string $url): void
    {
        $this->postFor(
            'setStreamUrl',
            ['radio_id' => (string) $radioId, 'url' => $url],
            $this->mutatingPolicy,
        );
    }

    public function delete(int $radioId): void
    {
        $this->postFor(
            'deleteStream',
            ['radio_id' => (string) $radioId],
            $this->mutatingPolicy,
        );
    }

    /**
     * @return list<Stream>
     */
    public function list(): array
    {
        $result = $this->postFor('getStreams', [], $this->readPolicy);
        if (!is_array($result)) {
            return [];
        }
        $out = [];
        foreach ($result as $row) {
            if (is_array($row)) {
                $out[] = new Stream($row);
            }
        }
        return $out;
    }

    /**
     * All the plays of your streams in a time range, one after another.
     *
     * AudD stores the plays of all streams for 13 months, if the account has a
     * callback URL (the first ones are from December 19, 2026). The pages are
     * requested while you iterate:
     *
     * ```php
     * $day = new \DateTimeImmutable('2026-12-20 UTC');
     * foreach ($audd->streams()->plays(7, fromTime: $day, toTime: $day->modify('+1 day')) as $play) {
     *     echo $play->timestamp, ' ', $play->song->artist, ' — ', $play->song->title, "\n";
     * }
     * ```
     *
     * @param int|string|array<int|string>|null $radioId  One stream or several. All of your
     *                                                    streams by default, also the ones
     *                                                    you've deleted.
     * @param \DateTimeInterface|int|null       $fromTime Plays that started at this moment or
     *                                                    later: a date object, or seconds since
     *                                                    1970. 24 hours before `$toTime` by
     *                                                    default. The range can be of any length.
     * @param \DateTimeInterface|int|null       $toTime   Plays that started before this moment.
     *                                                    Now by default.
     * @param 'asc'|'desc'                      $order    `asc` for the oldest plays first,
     *                                                    `desc` for the newest.
     * @param int                               $pageSize How many plays each request asks for,
     *                                                    up to 1000. A larger number is faster,
     *                                                    but if your callbacks have data from
     *                                                    Apple Music or Spotify, 1000 plays can
     *                                                    take more than 100 MB of memory.
     * @param array<string, string>             $extraParameters Additional form fields the typed
     *                                                           params don't cover. Typed params
     *                                                           win on collision.
     *
     * @return \Generator<int, StreamPlay>
     */
    public function plays(
        int|string|array|null $radioId = null,
        \DateTimeInterface|int|null $fromTime = null,
        \DateTimeInterface|int|null $toTime = null,
        string $order = 'asc',
        int $pageSize = 100,
        array $extraParameters = [],
    ): \Generator {
        // Checked here, because a function with `yield` doesn't run before the first play is read.
        $radioId = self::radioIds($radioId);
        $parts = self::partsOf(self::seconds('fromTime', $fromTime), self::seconds('toTime', $toTime), $order);

        return $this->allPlays($radioId, $parts, $order, $pageSize, $extraParameters);
    }

    /**
     * One page of the plays of your streams. `plays()` gets all the pages.
     *
     * For the next page, pass `cursor: $page->next_cursor`. The time range can
     * be up to 93 days long here.
     *
     * @param int|string|array<int|string>|null $radioId
     * @param 'asc'|'desc'|null                 $order
     * @param int|null                          $limit How many plays you want on the page, up
     *                                                 to 1000 (100 by default).
     * @param array<string, string>             $extraParameters Additional form fields the typed
     *                                                           params don't cover. Typed params
     *                                                           win on collision.
     */
    public function playsPage(
        int|string|array|null $radioId = null,
        \DateTimeInterface|int|null $fromTime = null,
        \DateTimeInterface|int|null $toTime = null,
        ?string $order = null,
        ?int $limit = null,
        ?string $cursor = null,
        array $extraParameters = [],
    ): StreamPlaysPage {
        return $this->requestPlays($extraParameters, [
            'radio_id' => self::radioIds($radioId),
            'from_time' => self::seconds('fromTime', $fromTime),
            'to_time' => self::seconds('toTime', $toTime),
            'order' => $order,
            'limit' => $limit,
            'cursor' => $cursor,
        ]);
    }

    /**
     * How often each song was played, as rows.
     *
     * @param \DateTimeInterface|int            $fromTime Plays that started at this moment or
     *                                                    later: a date object, or seconds since
     *                                                    1970.
     * @param \DateTimeInterface|int            $toTime   Plays that started before this moment.
     *                                                    The range can be up to 93 days long.
     * @param int|string|array<int|string>|null $radioId  One stream or several. All of your
     *                                                    streams by default.
     * @param string|array<string>|null         $groupBy  `stream,song,day` (default),
     *                                                    `stream,song`, `song,day`, or `song`.
     *                                                    An array of these words works, too.
     * @param string|null                       $timezone The time zone for the days, for example
     *                                                    `Europe/Berlin`. `UTC` by default.
     * @param array<string, string>             $extraParameters Additional form fields the typed
     *                                                           params don't cover. Typed params
     *                                                           win on collision.
     *
     * @return list<StreamReportRow>
     */
    public function report(
        \DateTimeInterface|int $fromTime,
        \DateTimeInterface|int $toTime,
        int|string|array|null $radioId = null,
        string|array|null $groupBy = null,
        ?string $timezone = null,
        array $extraParameters = [],
    ): array {
        $resp = $this->requestReport($extraParameters, $fromTime, $toTime, $radioId, $groupBy, $timezone);
        $rows = self::decodeStreamsResponse($resp)['rows'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row === [] || !array_is_list($row))) {
                $out[] = new StreamReportRow($row);
            }
        }
        return $out;
    }

    /**
     * The same report as `report()` as a CSV or Excel file.
     *
     * ```php
     * $file = $audd->streams()->reportFile($start, $end, format: 'xlsx');
     * file_put_contents($file->filename, $file->content);
     * ```
     *
     * @param 'csv'|'xlsx'                      $format
     * @param int|string|array<int|string>|null $radioId
     * @param string|array<string>|null         $groupBy
     * @param array<string, string>             $extraParameters
     */
    public function reportFile(
        \DateTimeInterface|int $fromTime,
        \DateTimeInterface|int $toTime,
        string $format,
        int|string|array|null $radioId = null,
        string|array|null $groupBy = null,
        ?string $timezone = null,
        array $extraParameters = [],
    ): StreamReportFile {
        $resp = $this->requestReport($extraParameters, $fromTime, $toTime, $radioId, $groupBy, $timezone, $format);
        if ($resp->httpStatus >= self::HTTP_CLIENT_ERROR_FLOOR
            || in_array($resp->contentType, ['', 'application/json', 'text/html'], true)
        ) {
            self::decodeStreamsResponse($resp); // throws, unless it's JSON without an error
            throw new AudDSerializationException("Expected a {$format} file, got JSON", $resp->rawText);
        }
        preg_match('/filename="?([^";]+)/', $resp->contentDisposition, $found);
        // Only the name: a folder in it would be a surprise for somebody who saves the file.
        $name = trim((string) preg_replace('~.*[/\\\\]~', '', $found[1] ?? ''), '. ');

        return new StreamReportFile($resp->rawText, $name === '' ? "audd-airplay.{$format}" : $name);
    }

    /**
     * Open a long-poll subscription. Pass `radioId` (the common case — derives
     * the 9-char category locally from the api_token) or `category` (the
     * tokenless path — accepts a pre-derived category string e.g. shipped to
     * a browser/mobile/embedded client). Exactly one of the two is required.
     *
     * Returns a `LongpollPoll` handle: register `onMatch` / `onNotification` /
     * `onError` callbacks, then call `run()` to drive the loop until you call
     * `close()` or an error ends the subscription. `LongpollPoll` describes
     * the responses, retries and stopping.
     *
     * On entry runs a one-time `getCallbackUrl()` preflight unless
     * `$skipCallbackCheck` is true — catches the silent-failure mode where
     * the account has no callback URL set.
     *
     * @param int|null $sinceTime Server timestamp (ms) to resume after; only
     *                            newer events are delivered.
     * @param int      $timeout   Seconds the server holds each poll open
     *                            waiting for events, 1 to 120.
     *
     * @throws AudDInvalidRequestException When neither or both of `$category`
     *                                     and `$radioId` are supplied, or when
     *                                     the preflight detects no callback
     *                                     URL is configured.
     */
    public function longpoll(
        ?string $category = null,
        ?int $radioId = null,
        ?int $sinceTime = null,
        int $timeout = 50,
        bool $skipCallbackCheck = false,
    ): LongpollPoll {
        if ($category !== null && $radioId !== null) {
            throw new AudDInvalidRequestException(
                errorCode: 0,
                apiMessage: 'longpoll(): pass exactly one of $category or $radioId, not both.',
                httpStatus: 0,
            );
        }
        if ($category === null && $radioId === null) {
            throw new AudDInvalidRequestException(
                errorCode: 0,
                apiMessage: 'longpoll(): one of $category or $radioId is required.',
                httpStatus: 0,
            );
        }
        if ($radioId !== null) {
            $category = $this->deriveLongpollCategory($radioId);
        }
        /** @var string $category */

        if (!$skipCallbackCheck) {
            try {
                $this->getCallbackUrl();
            } catch (AudDApiException $exc) {
                if ($exc->errorCode === self::NO_CALLBACK_ERROR_CODE) {
                    throw new AudDInvalidRequestException(
                        errorCode: 0,
                        apiMessage: self::PREFLIGHT_HINT,
                        httpStatus: $exc->httpStatus,
                        requestId: $exc->requestId,
                    );
                }
                throw $exc;
            }
        }

        $params = ['category' => $category, 'timeout' => (string) $timeout];
        if ($sinceTime !== null) {
            $params['since_time'] = (string) $sinceTime;
        }

        return new LongpollPoll(
            url: self::API_BASE . '/longpoll/',
            params: $params,
            http: $this->http,
            policy: $this->readPolicy,
        );
    }

    /**
     * @param list<array{int|null, int|null}> $parts
     * @param array<string, string>           $extra
     *
     * @return \Generator<int, StreamPlay>
     */
    private function allPlays(
        ?string $radioId,
        array $parts,
        string $order,
        int $pageSize,
        array $extra,
    ): \Generator {
        // The cursor stands for these, and the API refuses other values.
        $extraWithCursor = array_diff_key($extra, ['radio_id' => 0, 'from_time' => 0, 'to_time' => 0, 'order' => 0]);
        foreach ($parts as [$from, $to]) {
            $fields = [
                'radio_id' => $radioId,
                'from_time' => $from,
                'to_time' => $to,
                'order' => $order,
                'limit' => $pageSize,
            ];
            do {
                $page = $this->requestPlays(isset($fields['cursor']) ? $extraWithCursor : $extra, $fields);
                // `yield from` would start the keys of each page at 0 again.
                foreach ($page->plays as $play) {
                    yield $play;
                }
                $fields = ['cursor' => $page->next_cursor, 'limit' => $pageSize];
                unset($page); // makes room for the next one
            } while ($fields['cursor'] !== null);
        }
    }

    /**
     * @param array<string, string>      $extra
     * @param array<string, scalar|null> $fields
     */
    private function requestPlays(array $extra, array $fields): StreamPlaysPage
    {
        $fields = self::typedWin($extra, $fields);
        $resp = $this->send('getStreamPlays', $fields, $this->readPolicy, Timeouts::PLAYS_READ);
        $result = self::decodeStreamsResponse($resp);

        return new StreamPlaysPage(is_array($result) ? $result : []);
    }

    /**
     * @param array<string, string>             $extra
     * @param int|string|array<int|string>|null $radioId
     * @param string|array<string>|null         $groupBy
     */
    private function requestReport(
        array $extra,
        \DateTimeInterface|int $fromTime,
        \DateTimeInterface|int $toTime,
        int|string|array|null $radioId,
        string|array|null $groupBy,
        ?string $timezone,
        ?string $format = null,
    ): HttpResponse {
        return $this->send('getStreamReport', self::typedWin($extra, [
            'from_time' => self::seconds('fromTime', $fromTime),
            'to_time' => self::seconds('toTime', $toTime),
            'radio_id' => self::radioIds($radioId),
            'group_by' => is_array($groupBy) ? implode(',', $groupBy) : $groupBy,
            'timezone' => $timezone,
            'format' => $format,
        ]), $this->readPolicy, Timeouts::REPORT_READ);
    }

    /**
     * The extra parameters and the typed ones that were given.
     *
     * @param array<string, string>      $extra
     * @param array<string, scalar|null> $typed
     *
     * @return array<string, scalar>
     */
    private static function typedWin(array $extra, array $typed): array
    {
        return array_replace($extra, array_filter($typed, static fn (mixed $value): bool => $value !== null));
    }

    /**
     * The `radio_id` field: one ID, or several separated by commas.
     *
     * @param int|string|array<int|string>|null $radioId
     */
    private static function radioIds(int|string|array|null $radioId): ?string
    {
        if ($radioId === null) {
            return null;
        }
        $ids = implode(',', (array) $radioId);
        if ($ids === '') {
            throw new AudDInvalidRequestException(
                errorCode: 0,
                apiMessage: '$radioId is empty. Leave it out to ask for all of your streams.',
                httpStatus: 0,
            );
        }
        return $ids;
    }

    /**
     * A date object or seconds since 1970 as whole seconds since 1970.
     */
    private static function seconds(string $name, \DateTimeInterface|int|null $time): ?int
    {
        if ($time instanceof \DateTimeInterface) {
            return $time->getTimestamp();
        }
        if ($time > self::MAX_SECONDS) {
            throw new AudDInvalidRequestException(
                errorCode: 0,
                apiMessage: '$' . $name . ' is in milliseconds. Pass seconds since 1970, or a date object.',
                httpStatus: 0,
            );
        }
        return $time;
    }

    /**
     * The ranges to ask for one after another, in the order of the plays. One
     * request can ask for at most 93 days. The parts of a longer range are a
     * bit shorter, so a clock that is wrong by some hours doesn't matter.
     *
     * @return list<array{int|null, int|null}>
     */
    private static function partsOf(?int $from, ?int $to, string $order): array
    {
        $end = $to ?? time();
        if ($from !== null && $end - $from > self::YEARS_100_SECONDS) {
            throw new AudDInvalidRequestException(
                errorCode: 0,
                apiMessage: '$fromTime and $toTime are more than 100 years apart. '
                    . 'Leave $toTime out to get the plays until now.',
                httpStatus: 0,
            );
        }
        $parts = [];
        // A rest of up to a day goes into the last part. A part of only a few seconds could begin
        // in the future for the API, if the clock of this computer is a bit fast.
        while ($from !== null && $end - $from > self::PART_SECONDS + 86400) {
            $parts[] = [$from, $from + self::PART_SECONDS];
            $from += self::PART_SECONDS;
        }
        $parts[] = [$from, $to];

        return $order === 'desc' ? array_reverse($parts) : $parts;
    }

    /**
     * @param array<string, scalar> $data
     *
     * @return mixed The body['result'] value (string for getCallbackUrl, list for getStreams, null otherwise).
     */
    private function postFor(string $path, array $data, Retry $policy): mixed
    {
        return self::decodeStreamsResponse($this->send($path, $data, $policy));
    }

    /**
     * @param array<string, scalar> $data
     */
    private function send(string $path, array $data, Retry $policy, ?float $timeout = null): HttpResponse
    {
        $do = function () use ($path, $data, $policy, $timeout): HttpResponse {
            $url = self::API_BASE . '/' . $path . '/';
            return $this->http->postForm($url, $data, $timeout, sendOnce: $policy->sendsOnce());
        };
        try {
            return $policy->run($do);
        } catch (TransferException $exc) {
            throw new AudDConnectionException($exc->getMessage(), $exc);
        }
    }

    /**
     * @return mixed body['result']
     */
    private static function decodeStreamsResponse(HttpResponse $resp): mixed
    {
        $body = $resp->jsonBody;
        if (!is_array($body)) {
            throw new AudDSerializationException('Unparseable response', $resp->rawText);
        }
        if (($body['status'] ?? null) === 'error') {
            ErrorMapping::raiseFromErrorResponse($body, $resp->httpStatus, $resp->requestId);
        }
        if (($body['status'] ?? null) === 'success') {
            return $body['result'] ?? null;
        }
        throw new AudDServerException(
            errorCode: 0,
            apiMessage: 'Unexpected response status: ' . var_export($body['status'] ?? null, true),
            httpStatus: $resp->httpStatus,
            requestId: $resp->requestId,
            rawResponse: $body,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function asJsonText(array $body): string
    {
        try {
            return (string) json_encode($body, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
    }
}
