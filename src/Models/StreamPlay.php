<?php

declare(strict_types=1);

namespace AudD\Models;

/**
 * One stored play of a song on a stream: what the callback for it had, plus
 * `play_id` and `start_time`.
 *
 * `$play_length` is null for streams with `callbacks: 'before'`. `$rawResponse`
 * is the play as the API returned it.
 */
final class StreamPlay extends StreamCallbackMatch
{
    protected const KNOWN = [...parent::KNOWN, 'play_id', 'start_time'];

    /** The ID of the play. It's the same in every request, so you can use it as a key. */
    public readonly ?string $play_id;
    /** When the play started, in seconds since 1970. `$timestamp` has the same time as text, in UTC. */
    public readonly ?int $start_time;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload)
    {
        $this->play_id = self::asString($payload['play_id'] ?? null);
        $this->start_time = self::asInt($payload['start_time'] ?? null);
        parent::__construct($payload);
    }
}
