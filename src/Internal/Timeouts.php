<?php

declare(strict_types=1);

namespace AudD\Internal;

/**
 * Default timeouts in seconds.
 *
 * @internal
 */
final class Timeouts
{
    public const DEFAULT_CONNECT = 30.0;
    public const DEFAULT_READ = 60.0;

    public const ENTERPRISE_CONNECT = 30.0;
    public const ENTERPRISE_READ = 3600.0;

    public const LONGPOLL_CONNECT = 10.0;
    public const LONGPOLL_READ = 120.0;

    /** The API gives up after 1 minute for stored plays and after 2 minutes for a report. */
    public const PLAYS_READ = 90.0;
    public const REPORT_READ = 150.0;

    /** The API can take 1 minute to add a song to a custom catalog. */
    public const CATALOG_READ = 90.0;
}
