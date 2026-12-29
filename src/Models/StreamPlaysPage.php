<?php

declare(strict_types=1);

namespace AudD\Models;

/**
 * One page of stored plays.
 */
final class StreamPlaysPage extends ForwardCompatModel
{
    private const KNOWN = ['plays', 'next_cursor'];

    /** @var list<StreamPlay> */
    public readonly array $plays;
    /** Pass it as `cursor` to get the next page. Null on the last page. */
    public readonly ?string $next_cursor;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload)
    {
        $plays = [];
        if (isset($payload['plays']) && is_array($payload['plays'])) {
            foreach ($payload['plays'] as $entry) {
                if (is_array($entry) && ($entry === [] || !array_is_list($entry))) {
                    $plays[] = new StreamPlay($entry);
                }
            }
        }
        $this->plays = $plays;
        $cursor = self::asString($payload['next_cursor'] ?? null);
        $this->next_cursor = $cursor === '' ? null : $cursor;
        parent::__construct(self::extractExtras($payload, self::KNOWN), $payload);
    }
}
