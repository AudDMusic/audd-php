# audd-php

[![Powered by AudD](https://img.shields.io/badge/Music_Recognition-AudD_API-2a4eef)](https://audd.io)
[![CI](https://github.com/AudDMusic/audd-php/actions/workflows/ci.yml/badge.svg)](https://github.com/AudDMusic/audd-php/actions/workflows/ci.yml)
[![Contract](https://github.com/AudDMusic/audd-php/actions/workflows/contract.yml/badge.svg)](https://github.com/AudDMusic/audd-php/actions/workflows/contract.yml)
[![Packagist](https://img.shields.io/packagist/v/audd/audd.svg)](https://packagist.org/packages/audd/audd)
[![PHP versions](https://img.shields.io/packagist/php-v/audd/audd.svg)](https://packagist.org/packages/audd/audd)

Official PHP SDK for [music recognition API](https://audd.io): identify music from a short audio clip, a long audio file, or a live stream.

The API itself is so simple that it can easily be used even without an SDK: [docs.audd.io](https://docs.audd.io).

## Quickstart

```bash
composer require audd/audd:^1.5.19
```

This version works with Guzzle 7. A new Laravel app already has Guzzle 8: add `-W` to the command there, and Composer installs Guzzle 7 instead.

Get your API token at [dashboard.audd.io](https://dashboard.audd.io). The first 300 requests are free.

Recognize from a URL:

```php
use AudD\AudD;

$audd = new AudD('your-api-token');
$result = $audd->recognize('https://audd.tech/example.mp3');
if ($result !== null) {
    echo $result->artist . ' — ' . $result->title;
}
```

Recognize from a local file:

```php
use AudD\AudD;

$audd = new AudD('your-api-token');
$result = $audd->recognize('/path/to/clip.mp3');
if ($result !== null) {
    echo $result->artist . ' — ' . $result->title;
}
```

`recognize()` accepts a URL, a filesystem path, a PSR-7 `StreamInterface`, a `resource` handle (left open for you to close), or raw bytes wrapped via `AudD::bytes($buf)` — auto-detected. It returns a `RecognitionResult` on a match, or `null` when the clip isn't recognized.

For longer audio files (full-length songs, short-form videos, podcasts, broadcasts, DJ sets), use `recognizeEnterprise($source, limit: ...)` — it returns `list<EnterpriseMatch>`, one per song detected across the file.

## Authentication

Pass the token as a named argument:

```php
$audd = new AudD('your-token');
```

Or omit it and set `AUDD_API_TOKEN` in the environment — the SDK reads it on construction:

```php
putenv('AUDD_API_TOKEN=your-token');
$audd = AudD::fromEnvironment();
```

`AudD::fromEnvironment()` is the explicit factory; plain `new AudD()` does the same env-var lookup but reads less obviously at the call site.

For long-running services that rotate tokens (from a secrets manager, Vault, AWS Parameter Store), call `$audd->setApiToken($newToken)`. Subsequent requests use the new value.

## What you get back

By default `recognize()` returns the core tags plus AudD's universal song link — no metadata-block opt-in needed:

```php
use AudD\AudD;
use AudD\StreamingProvider;

$audd = new AudD();
$result = $audd->recognize('https://audd.tech/example.mp3');
if ($result === null) {
    exit("no match\n");
}

// Core tags
echo $result->artist, ' — ', $result->title, "\n";
echo $result->album, ' / ', $result->release_date, ' / ', $result->label, "\n";

// AudD's universal song page (works in any browser, links into all providers)
echo $result->song_link, "\n";

// Helpers — driven off song_link, work without any return_metadata opt-in
echo $result->thumbnailUrl(), "\n";                                   // cover-art URL, or null
echo $result->streamingUrl(StreamingProvider::SPOTIFY), "\n";         // direct or lis.tn redirect
print_r($result->streamingUrls());                                    // ["spotify" => "...", ...]
```

If you need provider-specific metadata blocks, opt in per call. Request only what you need — each provider you ask for adds latency:

```php
$result = $audd->recognize(
    'https://audd.tech/example.mp3',
    return_metadata: ['apple_music', 'spotify'],
);
echo $result?->apple_music?->url, "\n";  // direct Apple Music link
echo $result?->spotify?->uri, "\n";      // spotify:track:...
echo $result?->previewUrl(), "\n";       // first preview across requested providers, or null
```

Valid `return_metadata` values: `apple_music`, `spotify`, `deezer`, `musicbrainz`. The corresponding properties (`$result->apple_music`, `$result->spotify`, …) are `null` when not requested.

`EnterpriseMatch` (returned by `recognizeEnterprise`) carries the same core tags plus `score`, `isrc`, `upc`. It also tells you where the song plays in the file: `start_seconds` and `end_seconds` are the match's position in your file, in seconds. These are precise because `recognizeEnterprise` requests accurate offsets by default (pass `accurateOffsets: false` to turn that off). Behind them, `start_offset` and `end_offset` are the raw fragment-relative offsets in milliseconds. Access to `isrc`, `upc`, and `score` requires a Startup plan or higher — [contact us](mailto:api@audd.io) for enterprise features.

When a match comes from your [custom catalog](#custom-catalog-advanced), both `RecognitionResult` and `EnterpriseMatch` carry `audio_id` (the ID you uploaded the track under) instead of the public-catalog tags; `isCustomMatch()` and `isPublicMatch()` tell the two apart.

## Reading additional metadata

Every typed model exposes `extras` carrying any fields the SDK doesn't surface as a typed property. This is the supported way to read additional fields the SDK doesn't surface as typed properties:

```php
$result = $audd->recognize('https://audd.tech/example.mp3', return_metadata: ['apple_music']);

// Top-level extras
$genre = $result->extras['genre'] ?? null;

// Nested extras inside a typed metadata block
$artwork = $result->apple_music->extras['artwork'] ?? null;
```

Magic property access falls through to `extras` too — `$result->genre` returns the same value as `$result->extras['genre']`. Per-account custom fields show up here.

For sending arbitrary form fields the typed parameters don't cover, pass `extra_parameters`:

```php
$result = $audd->recognize(
    '/tmp/snippet.wav',
    return_metadata: ['apple_music'],
    extra_parameters: ['my_custom_flag' => '1'],
);
```

Typed parameters win on collision.

## Errors

Every server-side error becomes a typed exception. The hierarchy lets you handle whole families with one `catch`:

```
AudDException                          (base)
├── AudDConnectionException             network / TLS / timeout
├── AudDSerializationException          malformed JSON
├── AudDConfigurationException          missing or empty token
└── AudDApiException                    status=error from server
    ├── AudDAuthenticationException     900 / 901 / 903
    ├── AudDQuotaException              902
    ├── AudDSubscriptionException       904 / 905
    │   └── AudDCustomCatalogAccessException  904 / 905 from customCatalog
    ├── AudDInvalidRequestException     50 / 51 / 600 / 601 / 602 / 700–702 / 906
    ├── AudDInvalidAudioException       300 / 400 / 500
    ├── AudDStreamLimitException        610
    ├── AudDRateLimitException          611
    ├── AudDNotReleasedException        907
    ├── AudDBlockedException            19 / 31337
    ├── AudDNeedsUpdateException        20
    └── AudDServerException              100 / 1000 / unknown
```

Idiomatic catch:

```php
use AudD\AudD;
use AudD\Errors\AudDApiException;
use AudD\Errors\AudDAuthenticationException;
use AudD\Errors\AudDInvalidAudioException;

try {
    $result = (new AudD())->recognize('https://audd.tech/example.mp3');
} catch (AudDAuthenticationException $e) {
    exit("check your token: [#{$e->errorCode}] {$e->apiMessage}\n");
} catch (AudDInvalidAudioException $e) {
    echo "audio rejected: {$e->apiMessage}\n";
} catch (AudDApiException $e) {
    // catch-all for anything the server reported
    echo "AudD #{$e->errorCode}: {$e->apiMessage} (request_id={$e->requestId})\n";
}
```

`match` works equally well for typed dispatch on the exception class:

```php
catch (AudDApiException $e) {
    $action = match (true) {
        $e instanceof AudDAuthenticationException => 'reload-token',
        $e instanceof AudDRateLimitException      => 'back-off',
        $e instanceof AudDInvalidAudioException   => 'skip',
        default                                   => 'log-and-rethrow',
    };
}
```

Every `AudDApiException` carries `errorCode`, `apiMessage`, `httpStatus`, `requestId`, `requestedParams`, `requestMethod`, `brandedMessage`, and `rawResponse` — enough to log a full incident or open a support ticket.

## Logging (PSR-3)

The client accepts an optional `Psr\Log\LoggerInterface`. Pass any PSR-3 implementation — Monolog, Symfony's logger, Laravel's `Log` channel, or a custom one — and the SDK routes diagnostics through it. The default is `NullLogger` (silent), and the api_token is never written to a record.

```php
use AudD\AudD;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

$logger = new Logger('audd');
$logger->pushHandler(new StreamHandler('php://stderr', Logger::DEBUG));

$audd = new AudD(apiToken: 'your-token', logger: $logger);
```

Records emitted: `debug` for `onEvent` hook failures (with the exception in context), and `warning` for warnings the server attaches to a response, such as a deprecated or unknown parameter like a misspelled `return_metadata` value (server code 51, which also raises an `E_USER_DEPRECATED` notice).

## Configuration

```php
use AudD\AudD;
use GuzzleHttp\Client;

$audd = new AudD(
    apiToken: 'your-token',
    maxRetries: 3,                                        // attempts per call, including the first
    backoffFactor: 0.5,                                   // initial backoff seconds (jittered)
    httpClient: new Client(['proxy' => 'http://corp:8080']),
    onEvent: fn ($e) => error_log((string) $e->method),
    logger: $logger,
);
```

**Custom HTTP client.** `httpClient` accepts any `Psr\Http\Client\ClientInterface`. Inject a configured Guzzle client, a Symfony PSR-18 adapter, or your own transport to add proxies, mTLS, custom CA bundles, or shared connection pools.

If the client you inject is a Guzzle client, the SDK passes its timeouts as per-request options, so the `timeout:` argument and the built-in enterprise defaults still apply. Any other PSR-18 client has no channel for per-request timeouts — configure connect/read timeouts on that client directly, and for long enterprise uploads give it a generous read timeout, up to an hour, when you build it.

**Retries.** Calls are classified by cost and retried accordingly:

| Class         | Endpoints                                                    | Retried on                                                                              |
|---------------|--------------------------------------------------------------|-----------------------------------------------------------------------------------------|
| `RECOGNITION` | `recognize`, `recognizeEnterprise`, `advanced->*`            | connection errors, and 5xx responses                                                    |
| `READ`        | `streams->list`, `streams->getCallbackUrl`, longpoll         | any network error, plus 408, 429, and 5xx                                               |
| `MUTATING`    | `streams->setCallbackUrl`, `streams->add`, `streams->delete` | connection errors — never 5xx (the change may already have been applied)                |
| `NONE`        | `customCatalog->add`                                         | never retried automatically: check the error before sending it again (an upload to an `audio_id` that already holds a song replaces it) |

A recognition that times out after the connection was made isn't sent again, because the server may already have the audio. A connection can also break after the audio was sent, and a 5xx response arrives after the upload, so a retry can send the audio again. With `maxRetries: 1`, the SDK makes one attempt per call.

**Inspection.** Pass an `onEvent` closure to receive an `AudDEvent` for every request / response / exception — useful for metrics, distributed tracing, or attaching `requestId` to your application logs. Events never carry the api_token or request bytes; exceptions raised from the hook are swallowed and routed through the PSR-3 logger at `debug` level so observability can't break the request path.

```php
use AudD\AudDEvent;
use AudD\AudDEventKind;

$audd = new AudD(
    apiToken: 'your-token',
    onEvent: function (AudDEvent $e): void {
        if ($e->kind === AudDEventKind::Response) {
            error_log("audd {$e->method} -> {$e->httpStatus} ({$e->elapsedMs}ms)");
        }
    },
);
```

**Timeouts.** Defaults are 30s connect / 60s read for standard endpoints, and 30s connect / 1 hour read for the enterprise endpoint (which can legitimately process multi-hour files). The read timeout is how long a request may go without receiving data. Override it per call with `timeout:` (seconds).

**cURL.** Make sure that PHP has the extension `curl`. Without it, each file is loaded into memory before it's sent.

## Streams

Real-time recognition off radio streams, broadcast feeds, and any other long-running URL. Configure once, then either receive callbacks on your server or poll for events.

```php
$audd->streams()->setCallbackUrl('https://your.server/audd-callback');
$audd->streams()->add('https://your.stream.url/listen.m3u8', radioId: 42);

foreach ($audd->streams()->list() as $stream) {
    echo $stream->radio_id, ' ', $stream->url, ' ', ($stream->stream_running ? 'on' : 'off'), "\n";
}
```

The page behind that URL parses the POST body into a typed result:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use AudD\Errors\AudDSerializationException;
use AudD\Streams;

try {
    $event = Streams::handleCallback(file_get_contents('php://input'));
    if ($event->isMatch()) {
        $song = $event->match->song;
        error_log("{$song->artist} — {$song->title}");
    } elseif ($event->isNotification()) {
        error_log("notification: {$event->notification->notification_message}");
    }
} catch (AudDSerializationException $e) {
    error_log("not a callback: {$e->getMessage()}");
}

// 200 OK in every case: a callback that gets another status is queued and sent again
http_response_code(200);
```

Answer `200 OK` to every POST on the callback path, and log a body you can't read: a callback that gets another status is [put in a queue and sent again](https://docs.audd.io/streams#using-callbacks).

A callback with a match is one play of a song. `$event->match->song` is the top match; `$event->match->alternatives` can have other candidates for the same play, sometimes with a different artist or title.

In a framework, pass `handleCallback()` the PSR-7 request (`ServerRequestInterface`) or the raw body, such as `$request->getContent()` in Laravel and Symfony. An array that is already decoded works too, also with `Streams::parseCallback($array)`. These methods are static and send no request.

`add()` accepts direct stream URLs (DASH, Icecast, HLS, m3u/m3u8) and the shortcuts `twitch:<channel>`, `youtube:<video_id>`, `youtube-ch:<channel_id>`.

### Receiving events without a callback URL (longpoll)

If you can't expose a public callback URL, longpoll instead. AudD still requires a callback URL to be configured for the account (`https://audd.tech/empty/` works as a no-op receiver), and the SDK preflights this for you — pass `skipCallbackCheck: true` to skip if you've already verified.

```php
use AudD\Models\StreamCallbackMatch;
use AudD\Models\StreamCallbackNotification;

$radioId = 1; // any integer you choose — your handle for this stream

$poll = $audd->streams()->longpoll(radioId: $radioId, timeout: 30);
$poll->onMatch(function (StreamCallbackMatch $m): void {
    echo $m->song->artist, ' — ', $m->song->title, "\n";
});
$poll->onNotification(function (StreamCallbackNotification $n): void {
    echo 'notification: ', $n->notification_message, "\n";
});
$poll->onError(function (\Throwable $e): void {
    fwrite(STDERR, $e->getMessage() . "\n");
});
$poll->run();  // blocks until close() or an error ends the subscription
```

`run()` delivers events in the order they happened and keeps polling until you call `close()`. Polls that end with no events are absorbed, so `onMatch` and `onNotification` only fire on real events. Network errors and 408, 429 and 5xx responses don't end the subscription: the loop waits about a second, doubling up to 30 seconds, and polls again. `onError` fires once, when the subscription ends: after 8 failed polls in a row, on any other 4xx, or when the server rejects the request — for example a `timeout` outside 1–120 seconds, reported as `AudDInvalidRequestException` with the server's message.

To stop a long-running worker cleanly, call `close()` from a signal handler. With the SDK's built-in HTTP client, a poll that is waiting on the server is abandoned within about a second; with an injected `httpClient`, `run()` returns when the current poll ends.

```php
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn () => $poll->close());
$poll->run();
```

`deriveLongpollCategory` is a local computation: `MD5(MD5(api_token) + radio_id)` truncated to 9 hex chars. The category alone is sufficient to subscribe — the api_token is never sent over the wire for longpolls.

#### Tokenless consumers

For browser widgets, embedded extensions, or any context where shipping the api_token would leak it: derive the category server-side, ship only the category to the consumer, and have the consumer use `LongpollConsumer` — same callback API, no api_token required:

```php
use AudD\LongpollConsumer;

// $category was derived on your server and shared with this process.
$consumer = new LongpollConsumer(category: 'abc123def');
$poll = $consumer->iterate(timeout: 30);
$poll->onMatch(fn ($m) => print_r($m));
$poll->onError(fn ($e) => fwrite(STDERR, $e->getMessage()));
$poll->run();
```

## Custom catalog (advanced)

> **The custom-catalog endpoint is NOT how you submit audio for music recognition.**
> For recognition, use `recognize()` (or `recognizeEnterprise()` for longer audio files). The custom-catalog endpoint adds songs to your *private* fingerprint database.
> Requires special access — contact api@audd.io. With this access, `recognize()` searches your songs instead of our music database.

```php
$audd->customCatalog()->add(audioId: 42, source: 'https://my.song.mp3');
```

## License

MIT — see [LICENSE](./LICENSE).

## Support

- Documentation: <https://docs.audd.io>
- Tokens: <https://dashboard.audd.io>
- Issues: <https://github.com/AudDMusic/audd-php/issues>
- Email: api@audd.io
