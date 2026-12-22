<?php
declare(strict_types=1);

namespace DRELinkedData\Dump;

/**
 * One gzipped, line-based part file, which either holds every line it was
 * given or fails.
 *
 * A full disk is easy to miss here: `gzwrite()` answers with a short count or
 * 0 rather than false, and what zlib still buffers is written by `gzclose()`,
 * which reports success whether or not that worked. So each write is checked
 * against its length, and {@see finish()} reads the closed file back and
 * compares it with what went in. That costs one decompression per run, small
 * beside the queries that produced the lines.
 */
final class GzipLines
{
    /** @var resource|null null once closed */
    private $handle;

    private int $lines = 0;
    private int $bytes = 0;

    public function __construct(private readonly string $path)
    {
        $handle = gzopen($path, 'wb6');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open ' . $path . ' for writing.');
        }
        $this->handle = $handle;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Append whole lines, each ending in a line feed. */
    public function write(string $lines): void
    {
        if ($lines === '') {
            return;
        }
        if ($this->handle === null || gzwrite($this->handle, $lines) !== strlen($lines)) {
            throw new \RuntimeException('Writing to ' . $this->path . ' failed; is the disk full?');
        }
        $this->lines += substr_count($lines, "\n");
        $this->bytes += strlen($lines);
    }

    /** Close the file and check that it holds everything written to it. */
    public function finish(): void
    {
        $this->close();

        $handle = @gzopen($this->path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to read back ' . $this->path . '.');
        }
        $lines = 0;
        $bytes = 0;
        try {
            while (!gzeof($handle)) {
                $chunk = @gzread($handle, 1 << 20);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $lines += substr_count($chunk, "\n");
                $bytes += strlen($chunk);
            }
        } finally {
            gzclose($handle);
        }
        if ($lines !== $this->lines || $bytes !== $this->bytes || $this->trailerSize() !== ($this->bytes & 0xFFFFFFFF)) {
            throw new \RuntimeException(sprintf(
                '%s is incomplete: it holds %d of the %d lines written; is the disk full?',
                $this->path,
                $lines,
                $this->lines
            ));
        }
    }

    /** Close without checking, for a run that is abandoned. Safe to repeat. */
    public function close(): void
    {
        if ($this->handle !== null) {
            gzclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * The uncompressed size a gzip file states in its last four bytes. A file
     * cut inside its trailer still decompresses here, but `gunzip` and
     * Apache Jena reject it.
     */
    private function trailerSize(): int
    {
        $tail = (string) @file_get_contents($this->path, false, null, max(0, (int) filesize($this->path) - 4));
        $size = strlen($tail) === 4 ? unpack('V', $tail) : false;
        return $size !== false ? (int) $size[1] : -1;
    }
}
