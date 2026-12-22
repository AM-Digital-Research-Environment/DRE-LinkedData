<?php
declare(strict_types=1);

namespace DRELinkedData\Dump;

/**
 * The dump's home under Omeka's files/ directory.
 *
 * files/ is the one tree that is both persistent and writable in the immutable
 * Docker layout (DreVisualizations, which writes into its own asset/ directory,
 * needs a dedicated volume for exactly that reason). Layout:
 *
 *   files/dre-linked-data/dump.nt.gz        the published dump
 *   files/dre-linked-data/dump.nq.gz        the same graph as N-Quads, one named graph per kind
 *   files/dre-linked-data/state.json        what the last successful run produced
 *   files/dre-linked-data/.dump-*.part      a dump being written
 *   files/dre-linked-data/.lock             held while a run is in progress
 *   files/dre-linked-data/.publish.lock     held while a finished run is swapped in
 *
 * A run writes to part files, writes the new state to a part file too, then
 * renames the N-Quads dump, the N-Triples dump and the state into place one
 * right after the other, so a reader sees either the previous dump or the new
 * one, never half of one. The renames hold the publication lock exclusively,
 * and the dump route reads the state and opens the file under its shared side
 * ({@see openPublished()}), so the state's checksum, the route's ETag, always
 * describes the file it streams. That lock is apart from the run lock: a run
 * takes minutes, and downloads go on meanwhile. The dot-files are refused by
 * the web server's hidden-file rule, so an in-progress dump is never served.
 */
final class DumpStore
{
    public const DIRECTORY = 'dre-linked-data';
    private const DUMP = 'dump.nt.gz';
    private const NQUADS = 'dump.nq.gz';
    private const STATE = 'state.json';
    private const LOCK = '.lock';
    private const PUBLISH_LOCK = '.publish.lock';

    private readonly string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/\\');
    }

    public static function inFilesPath(string $filesPath): self
    {
        return new self(rtrim($filesPath, '/\\') . '/' . self::DIRECTORY);
    }

    public function dumpPath(): string
    {
        return $this->directory . '/' . self::DUMP;
    }

    public function nquadsPath(): string
    {
        return $this->directory . '/' . self::NQUADS;
    }

    public function hasDump(): bool
    {
        return is_file($this->dumpPath());
    }

    /**
     * The state of the published dump, or null when there is none (never
     * generated, or the state file is missing or unreadable).
     *
     */
    public function state(): ?DumpState
    {
        $path = $this->directory . '/' . self::STATE;
        if (!$this->hasDump() || !is_file($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        $state = is_string($json) ? json_decode($json, true) : null;
        return is_array($state) ? DumpState::fromArray($state) : null;
    }

    /**
     * Take the run lock without waiting.
     *
     * @return resource|null the lock handle, or null when another run holds it
     */
    public function lock()
    {
        $this->ensureDirectory();
        $handle = @fopen($this->directory . '/' . self::LOCK, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open the dump lock file in ' . $this->directory);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @param resource $handle */
    public function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function partPath(): string
    {
        $this->ensureDirectory();
        return $this->directory . '/.dump-' . bin2hex(random_bytes(6)) . '.part';
    }

    /**
     * Move finished part files into place and record their state. The N-Quads
     * dump moves first: the N-Triples dump and state.json, which loaders poll,
     * then never describe an older N-Quads file than their own.
     */
    public function publish(string $partPath, DumpState $state, ?string $nquadsPartPath = null): void
    {
        // Everything that can fail slowly happens before the dump moves.
        $statePart = $this->directory . '/.state-' . bin2hex(random_bytes(6)) . '.part';
        $json = json_encode(
            $state->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        );
        if (@file_put_contents($statePart, $json . "\n", LOCK_EX) === false) {
            @unlink($statePart);
            throw new \RuntimeException('Unable to write the dump state in ' . $this->directory);
        }
        $lock = @fopen($this->directory . '/' . self::PUBLISH_LOCK, 'c');
        if ($lock === false) {
            @unlink($statePart);
            throw new \RuntimeException('Unable to open the publication lock file in ' . $this->directory);
        }
        // Waits only for readers between reading the state and opening a file.
        flock($lock, LOCK_EX);
        try {
            $this->swapIn($partPath, $statePart, $nquadsPartPath);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The published state and a handle on the file it describes, opened
     * together under the publication lock so a dump swapped in meanwhile
     * cannot pair the old state with the new file. The lock is released
     * before this returns: streaming the file holds nothing, and a new dump
     * renamed over it leaves the open handle on the old one.
     *
     * Without the lock file (no dump published since it was introduced) or
     * with an unreadable one, it opens the files without locking.
     *
     * @return array{0:DumpState,1:resource}|null null when there is no dump,
     *                                             or its file cannot be opened
     */
    public function openPublished(bool $nquads = false): ?array
    {
        $lock = @fopen($this->directory . '/' . self::PUBLISH_LOCK, 'r');
        if ($lock !== false) {
            flock($lock, LOCK_SH);
        }
        try {
            $state = $this->state();
            $handle = $state !== null ? @fopen($nquads ? $this->nquadsPath() : $this->dumpPath(), 'rb') : false;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        return $state !== null && $handle !== false ? [$state, $handle] : null;
    }

    private function swapIn(string $partPath, string $statePart, ?string $nquadsPartPath): void
    {
        if ($nquadsPartPath !== null && !@rename($nquadsPartPath, $this->nquadsPath())) {
            @unlink($statePart);
            throw new \RuntimeException('Unable to move the new N-Quads dump into place at ' . $this->nquadsPath());
        }
        if (!@rename($partPath, $this->dumpPath())) {
            @unlink($statePart);
            throw new \RuntimeException('Unable to move the new dump into place at ' . $this->dumpPath());
        }
        if (!@rename($statePart, $this->directory . '/' . self::STATE)) {
            @unlink($statePart);
            throw new \RuntimeException('Unable to write the dump state in ' . $this->directory);
        }
    }

    public function discard(string $partPath): void
    {
        if (is_file($partPath)) {
            @unlink($partPath);
        }
    }

    /** Remove part files an earlier run left behind. Only for the holder of the run lock. */
    public function discardParts(): void
    {
        foreach (is_dir($this->directory) ? (scandir($this->directory) ?: []) : [] as $entry) {
            if (preg_match('~^\.(?:dump|state)-[0-9a-f]+\.part$~', $entry) === 1) {
                $this->discard($this->directory . '/' . $entry);
            }
        }
    }

    /** Remove everything the module wrote (uninstall). */
    public function clear(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (scandir($this->directory) ?: [] as $entry) {
            $path = $this->directory . '/' . $entry;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($this->directory);
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create the dump directory ' . $this->directory);
        }
    }
}
