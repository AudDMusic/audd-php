<?php

declare(strict_types=1);

namespace AudD\Models;

use AudD\StreamingProvider;

/**
 * One match from the enterprise endpoint. Carries score + offset bounds.
 * Public-DB matches expose artist/title/etc.; custom-DB matches (your own
 * fingerprint catalog) expose audio_id instead.
 *
 * Streaming URLs come from the lis.tn redirect only. Enterprise responses
 * carry per-provider metadata blocks only when requested with `return`; they
 * aren't typed here and land in `extras`.
 */
final class EnterpriseMatch extends ForwardCompatModel
{
    private const KNOWN = [
        'score', 'timecode', 'audio_id', 'artist', 'title', 'album', 'release_date',
        'label', 'isrc', 'upc', 'song_link', 'start_offset', 'end_offset',
        'start_seconds', 'end_seconds',
    ];

    /**
     * Match confidence, 0–100. Absent on enterprise responses that don't
     * compute a score (e.g. the metadata-only path) — null in that case,
     * never silently 0.
     */
    public readonly ?int $score;
    public readonly string $timecode;
    /** Custom-catalog match identifier (the audio_id you uploaded the track under). */
    public readonly ?int $audio_id;
    public readonly ?string $artist;
    public readonly ?string $title;
    public readonly ?string $album;
    public readonly ?string $release_date;
    public readonly ?string $label;
    public readonly ?string $isrc;
    public readonly ?string $upc;
    public readonly ?string $song_link;
    public readonly ?int $start_offset;
    public readonly ?int $end_offset;

    /**
     * Where this match plays in the user's file, in seconds. The enterprise
     * `result` is a list of chunks, each tagged with its `offset` (the chunk's
     * position in the file); the fragment-relative `start_offset`/`end_offset`
     * (ms) are added to that file anchor to give a precise file-relative time.
     * Null when the chunk offset was absent or unparseable; `end_seconds` also
     * when the match has no `end_offset`.
     */
    public readonly ?float $start_seconds;
    public readonly ?float $end_seconds;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload)
    {
        $this->score = self::asInt($payload['score'] ?? null);
        $this->timecode = self::asString($payload['timecode'] ?? null) ?? '';
        $this->audio_id = self::asInt($payload['audio_id'] ?? null);
        $this->artist = self::asString($payload['artist'] ?? null);
        $this->title = self::asString($payload['title'] ?? null);
        $this->album = self::asString($payload['album'] ?? null);
        $this->release_date = self::asString($payload['release_date'] ?? null);
        $this->label = self::asString($payload['label'] ?? null);
        $this->isrc = self::asString($payload['isrc'] ?? null);
        $this->upc = self::asString($payload['upc'] ?? null);
        $this->song_link = self::asString($payload['song_link'] ?? null);
        $this->start_offset = self::asInt($payload['start_offset'] ?? null);
        $this->end_offset = self::asInt($payload['end_offset'] ?? null);
        $this->start_seconds = self::asFloat($payload['start_seconds'] ?? null);
        $this->end_seconds = self::asFloat($payload['end_seconds'] ?? null);
        parent::__construct(self::extractExtras($payload, self::KNOWN), $payload);
    }

    /**
     * True for custom-catalog matches (audio_id is set).
     */
    public function isCustomMatch(): bool
    {
        return $this->audio_id !== null;
    }

    /**
     * True for AudD public-catalog matches (artist or title set, no audio_id).
     */
    public function isPublicMatch(): bool
    {
        return $this->audio_id === null && ($this->artist !== null || $this->title !== null);
    }

    public function thumbnailUrl(): ?string
    {
        return self::lisTnRedirect($this->song_link, 'thumb');
    }

    /**
     * Lis.tn redirect URL for a streaming provider (`?spotify`, `?apple`,
     * `?deezer`, `?youtube`). Returns null when `song_link` is not on
     * `lis.tn`, and always for Napster. Unlike RecognitionResult there is no
     * direct-URL fallback from metadata blocks.
     */
    public function streamingUrl(StreamingProvider $provider): ?string
    {
        $key = $provider->lisTnKey();
        return $key === null ? null : self::lisTnRedirect($this->song_link, $key);
    }

    /**
     * Every provider's lis.tn redirect URL, keyed by provider value. Empty
     * array when `song_link` is not on `lis.tn`.
     *
     * @return array<string, string>
     */
    public function streamingUrls(): array
    {
        $out = [];
        foreach (StreamingProvider::cases() as $p) {
            $url = $this->streamingUrl($p);
            if ($url !== null) {
                $out[$p->value] = $url;
            }
        }
        return $out;
    }

    private static function lisTnRedirect(?string $songLink, string $key): ?string
    {
        if ($songLink === null || $songLink === '') {
            return null;
        }
        $parsed = parse_url($songLink);
        if (!is_array($parsed) || ($parsed['host'] ?? null) !== 'lis.tn') {
            return null;
        }
        $sep = isset($parsed['query']) && $parsed['query'] !== '' ? '&' : '?';
        return $songLink . $sep . $key;
    }
}
