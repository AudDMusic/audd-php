<?php

declare(strict_types=1);

namespace AudD;

use AudD\Errors\AudDConnectionException;
use AudD\Internal\HttpClient;
use AudD\Internal\HttpResponse;
use AudD\Internal\ResponseDecoder;
use AudD\Internal\Retry;
use AudD\Internal\Source;
use AudD\Internal\SourceBytes;
use AudD\Internal\Timeouts;
use AudD\Models\CatalogSong;
use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\StreamInterface;

/**
 * Custom-catalog endpoints. Reached via `$audd->customCatalog()->...`.
 *
 * NOT for music recognition — see `add()` method docstring.
 */
final class CustomCatalog
{
    private const API_BASE = 'https://api.audd.io';

    /**
     * @param Retry $retryPolicy The SDK passes a no-retry policy: `add()` is
     *  sent once, and the caller decides whether to send it again.
     *
     * @internal
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Retry $retryPolicy,
        private readonly Retry $readPolicy,
        private readonly Retry $mutatingPolicy,
    ) {
    }

    /**
     * **This is NOT how you submit audio for music recognition.** For
     * recognition, use `$audd->recognize(...)` (or `recognizeEnterprise(...)`
     * to scan beyond the first 12 seconds of a file). This method adds a
     * song to your **private fingerprint catalog** so AudD's recognition can
     * later identify *your own* tracks for *your account only*. Requires special
     * access — contact api@audd.io if you need it enabled. With this access,
     * `recognize()` searches your catalog instead of our music database.
     *
     * Calling this again with the same `$audioId` replaces the song. Track
     * audio_id ↔ song mappings on your side: `list()` returns the IDs that are in
     * the catalog, and `delete()` removes a song.
     *
     * Retry behavior: `add()` is sent once and never retried automatically —
     * any failure, including a transport error, surfaces as an exception.
     * Check the error before sending it again (an upload to an `audio_id`
     * that already holds a song replaces it).
     *
     * The formats and the limits: https://docs.audd.io/upload_audio_endpoint
     *
     * @phpstan-param string|StreamInterface|SourceBytes|resource $source
     */
    public function add(int $audioId, mixed $source): void
    {
        $reopen = Source::prepare($source);

        $this->call('upload', $this->retryPolicy, static function () use ($reopen, $audioId): array {
            [$data, $files] = $reopen();
            $data['audio_id'] = (string) $audioId;
            return [$data, $files ?? []];
        });
    }

    /**
     * All the songs in your catalog, sorted by their `audio_id`. A song that's
     * still being added isn't in the list yet.
     *
     * @return list<CatalogSong>
     */
    public function list(): array
    {
        $result = $this->call('list', $this->readPolicy, static fn (): array => [[], []]);
        $songs = [];
        foreach (is_array($result) ? $result : [] as $row) {
            if (is_array($row)) {
                $songs[] = new CatalogSong($row);
            }
        }
        return $songs;
    }

    /**
     * Remove a song from your catalog. It isn't recognized anymore after that.
     * If there's no song with this `$audioId`, that isn't an error.
     */
    public function delete(int $audioId): void
    {
        $data = ['audio_id' => (string) $audioId];
        $this->call('delete', $this->mutatingPolicy, static fn (): array => [$data, []]);
    }

    /**
     * @param \Closure(): array{array<string, scalar>, array<int, array<string, mixed>>} $fields The form fields and the
     *  files, for each attempt.
     *
     * @return mixed body['result']
     */
    private function call(string $method, Retry $policy, \Closure $fields): mixed
    {
        $do = function () use ($method, $policy, $fields): HttpResponse {
            [$data, $files] = $fields();
            $url = self::API_BASE . "/$method/";
            $sendOnce = $policy->sendsOnce();
            return $files === []
                ? $this->http->postForm($url, $data, Timeouts::CATALOG_READ, $sendOnce)
                : $this->http->postMultipart($url, $data, $files, Timeouts::CATALOG_READ, $sendOnce);
        };

        try {
            $resp = $policy->run($do);
        } catch (TransferException $exc) {
            throw new AudDConnectionException($exc->getMessage(), $exc);
        }
        return ResponseDecoder::decodeOrThrow($resp, customCatalogContext: true)['result'] ?? null;
    }
}
