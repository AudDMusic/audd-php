<?php

declare(strict_types=1);

namespace AudD\Models;

/**
 * An airplay report as a CSV or Excel file.
 */
final class StreamReportFile
{
    public function __construct(
        /** The bytes of the file. */
        public readonly string $content,
        /** A name for the file, for example `audd-airplay-20261201-20261231.csv`. */
        public readonly string $filename,
    ) {
    }

    /**
     * What `var_dump()` and `print_r()` show: a report can be very long.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['content' => strlen($this->content) . ' bytes', 'filename' => $this->filename];
    }
}
