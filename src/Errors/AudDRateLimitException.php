<?php

declare(strict_types=1);

namespace AudD\Errors;

/**
 * 611 — per-stream daily rate limit (and HTTP 429); 613 — too many test callbacks;
 * 614 — too many uploads to your custom catalog at the same time.
 */
final class AudDRateLimitException extends AudDApiException
{
}
