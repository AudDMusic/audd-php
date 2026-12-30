<?php

declare(strict_types=1);

namespace AudD\Models;

/**
 * A song in your custom catalog.
 */
final class CatalogSong extends ForwardCompatModel
{
    private const KNOWN = ['audio_id', 'duration_ms'];

    /** The ID that you passed to `customCatalog()->add()`. */
    public readonly ?int $audio_id;
    /** How long the song is, in milliseconds. */
    public readonly ?int $duration_ms;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload)
    {
        $this->audio_id = self::asInt($payload['audio_id'] ?? null);
        $this->duration_ms = self::asInt($payload['duration_ms'] ?? null);
        parent::__construct(self::extractExtras($payload, self::KNOWN), $payload);
    }
}
