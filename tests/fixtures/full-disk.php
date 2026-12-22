<?php
declare(strict_types=1);

/**
 * A disk that fills up, for the dump tests.
 *
 * PHP looks for a function in the calling namespace before the global one, so
 * this gzwrite() is the one DumpGenerator's files are written with. It passes
 * everything on until a test sets $GLOBALS['fullDisk']. Required before the
 * first dump of the test run, since PHP remembers which function it found.
 */

namespace DRELinkedData\Dump;

/** @param resource $stream */
function gzwrite($stream, string $data): int|false
{
    $disk = $GLOBALS['fullDisk'] ?? null;
    if ($disk === null || ($GLOBALS['fullDiskWritten'] += strlen($data)) <= $disk['bytes']) {
        return \gzwrite($stream, $data);
    }
    // Either zlib reports the short write, or it had buffered the data and
    // only the final flush, which reports nothing, lost it.
    return $disk['reported'] ? 0 : strlen($data);
}
