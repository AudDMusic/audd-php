<?php

declare(strict_types=1);

namespace AudD\Models;

/**
 * How often one song was played. Which fields are set depends on `groupBy`.
 */
final class StreamReportRow extends ForwardCompatModel
{
    private const KNOWN = [
        'radio_id', 'date', 'artist', 'title', 'album', 'label', 'isrc', 'upc',
        'audio_id', 'plays', 'play_length',
    ];

    /** The stream, if the report is grouped by stream. */
    public readonly ?int $radio_id;
    /** The day (`YYYY-MM-DD`) in the time zone of the report, if it is grouped by day. */
    public readonly ?string $date;
    public readonly string $artist;
    public readonly string $title;
    public readonly string $album;
    public readonly string $label;
    public readonly string $isrc;
    public readonly string $upc;
    /** The `audio_id` of a song from your custom catalog; null for other songs. */
    public readonly ?int $audio_id;
    public readonly int $plays;
    /**
     * For how long the song was played in all of these plays together, in
     * seconds. Plays without a length count as 0, for example all plays of
     * streams with `callbacks: 'before'`.
     */
    public readonly int $play_length;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload)
    {
        $this->radio_id = self::asInt($payload['radio_id'] ?? null);
        $this->date = self::asString($payload['date'] ?? null);
        $this->artist = self::asString($payload['artist'] ?? null) ?? '';
        $this->title = self::asString($payload['title'] ?? null) ?? '';
        $this->album = self::asString($payload['album'] ?? null) ?? '';
        $this->label = self::asString($payload['label'] ?? null) ?? '';
        $this->isrc = self::asString($payload['isrc'] ?? null) ?? '';
        $this->upc = self::asString($payload['upc'] ?? null) ?? '';
        $this->audio_id = self::asInt($payload['audio_id'] ?? null);
        $this->plays = self::asInt($payload['plays'] ?? null) ?? 0;
        $this->play_length = self::asInt($payload['play_length'] ?? null) ?? 0;
        parent::__construct(self::extractExtras($payload, self::KNOWN), $payload);
    }
}
