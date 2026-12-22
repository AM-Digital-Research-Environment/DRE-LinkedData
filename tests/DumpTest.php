<?php
declare(strict_types=1);

use DRELinkedData\Dump\ChangeTracker;
use DRELinkedData\Dump\DumpGenerator;
use DRELinkedData\Dump\DumpState;
use DRELinkedData\Dump\DumpStore;
use DRELinkedData\Dump\GraphMap;
use DRELinkedData\Dump\GzipLines;
use DRELinkedData\Rdf\PrefixMap;
use DRELinkedData\Rdf\Serializer\NTriplesSerializer;
use DRELinkedData\Settings\DatasetSettings;
use Omeka\Settings\Settings;

require_once __DIR__ . '/fixtures/full-disk.php';

function dumpGenerator(DumpStore $store, MemoryLogger $logger, int $batchSize = 2, ?FakeSource $source = null): DumpGenerator
{
    $source ??= amiraSource();
    return new DumpGenerator(
        amiraProjector($source),
        $source,
        $store,
        PrefixMap::withVocabularies($source->vocabularyRows),
        $logger,
        $batchSize,
        new GraphMap(moduleConfig()['dump']['graphs']),
        fixtureUris()
    );
}

/** Every fixture resource id, in order. */
function fixtureIds(): array
{
    $ids = array_map(static fn (array $row): int => (int) $row['id'], amiraSource()->resourceRows);
    sort($ids);
    return $ids;
}

test('the dump is the concatenation of every resource document, gzipped', function (): void {
    $dir = tempDirectory('dump');
    try {
        $store = new DumpStore($dir);
        $logger = new MemoryLogger();
        $state = dumpGenerator($store, $logger)->generate();
        assertTrue($state !== null, 'generation should succeed');

        $expected = '';
        foreach (amiraProjector()->describe(fixtureIds()) as $description) {
            $expected .= (new NTriplesSerializer())->serialize($description->triples);
        }
        $written = gzdecode((string) file_get_contents($store->dumpPath()));
        assertSameValue($expected, $written, 'batching must not change the output');

        assertSameValue(substr_count($expected, "\n"), $state->triples);
        assertSameValue(['items' => 5, 'item_sets' => 2, 'media' => 2], $state->resources());
        assertSameValue(filesize($store->dumpPath()), $state->bytes);
        assertSameValue(hash_file('sha256', $store->dumpPath()), $state->sha256);
        assertSameValue(7392, $state->exampleResource, 'the richest item is the example');
        $classes = array_column($state->classes, 'entities', 'class');
        assertSameValue(3, $classes['https://schema.org/CreativeWork'] ?? null, 'the three untyped items get the fallback class');
        assertSameValue(2, $classes['http://purl.org/dc/dcmitype/Collection'] ?? null);
        assertSameValue(2, $classes['https://schema.org/MediaObject'] ?? null);
        assertSameValue(1, $classes['http://xmlns.com/foaf/0.1/Person'] ?? null);
        assertSameValue('https://schema.org/CreativeWork', $state->classes[0]['class'], 'most frequent first');
        assertSameValue(['items' => 5, 'item_sets' => 2, 'media' => 2], $state->resources());
        assertSameValue([
            ['authority' => 'doi', 'predicate' => 'https://schema.org/sameAs', 'triples' => 2],
            ['authority' => 'gnd', 'predicate' => 'http://www.w3.org/2002/07/owl#sameAs', 'triples' => 1],
            ['authority' => 'loc', 'predicate' => 'http://www.w3.org/2004/02/skos/core#exactMatch', 'triples' => 1],
        ], $state->linksets);
        assertTrue(in_array('http://am-digital.org/ontology/dre/', $state->vocabularies, true));
        assertTrue(in_array('https://schema.org/', $state->vocabularies, true));
        assertTrue(in_array('http://www.w3.org/2004/02/skos/core#', $state->vocabularies, true));
        assertTrue(in_array('http://purl.org/ontology/bibo/', $state->vocabularies, true));
        assertTrue(!in_array('http://xmlns.com/foaf/0.1/', $state->vocabularies, true) || str_contains($expected, 'xmlns.com/foaf'), 'only vocabularies in use are listed');
        assertSameValue($state->toArray(), $store->state()?->toArray(), 'the state on disk is what generate() returned');
        assertSameValue([], glob($dir . '/.*.part') ?: [], 'no part files are left behind');
        assertTrue(str_contains($logger->records['info'][0] ?? '', 'wrote ' . $state->triples . ' triples for 9 resources'));
        assertNotContainsText('Secret working title', $written, 'a private title never reaches the dump');
        assertContainsText('<http://xmlns.com/foaf/0.1/isPrimaryTopicOf> <' . FIXTURE_BASE . '/s/amira/item/7392> .', $written);
        assertContainsText('<' . FIXTURE_BASE . '/s/amira/item/7392> <http://purl.org/dc/terms/modified> ', $written, 'per-resource modification dates');
    } finally {
        removeDirectory($dir);
    }
});

test('a stopped run leaves the previous dump in place', function (): void {
    $dir = tempDirectory('dump-stop');
    try {
        $store = new DumpStore($dir);
        $first = dumpGenerator($store, new MemoryLogger())->generate();
        $before = file_get_contents($store->dumpPath());

        $logger = new MemoryLogger();
        $polls = 0;
        $result = dumpGenerator($store, $logger)->generate(static function () use (&$polls): bool {
            return ++$polls > 1;
        });
        assertSameValue(null, $result);
        assertSameValue($before, file_get_contents($store->dumpPath()));
        assertSameValue($first?->toArray(), $store->state()?->toArray());
        assertSameValue([], glob($dir . '/.*.part') ?: []);
        assertTrue(isset($logger->records['notice']), 'the stop is logged');
    } finally {
        removeDirectory($dir);
    }
});

test('a run the disk cuts short fails and leaves the previous dump in place', function (): void {
    foreach (['a reported short write' => true, 'a write lost without a word' => false] as $case => $reported) {
        $dir = tempDirectory('dump-full-disk');
        try {
            $store = new DumpStore($dir);
            $first = dumpGenerator($store, new MemoryLogger())->generate();
            $before = [file_get_contents($store->dumpPath()), file_get_contents($store->nquadsPath())];

            $error = null;
            $GLOBALS['fullDiskWritten'] = 0;
            $GLOBALS['fullDisk'] = ['bytes' => 5000, 'reported' => $reported];
            try {
                dumpGenerator($store, new MemoryLogger())->generate();
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            } finally {
                $GLOBALS['fullDisk'] = null;
            }
            assertTrue($GLOBALS['fullDiskWritten'] > 5000, 'the disk filled up during the run');
            assertContainsText('is the disk full?', (string) $error, $case);
            assertSameValue($before, [file_get_contents($store->dumpPath()), file_get_contents($store->nquadsPath())], $case);
            assertSameValue($first?->toArray(), $store->state()?->toArray(), $case);
            assertSameValue([], glob($dir . '/.*.part') ?: [], 'the partial files are removed');
            assertTrue(dumpGenerator($store, new MemoryLogger())->generate() !== null, 'the lock is released');
        } finally {
            removeDirectory($dir);
        }
    }
});

test('a part file cut short after it was closed is not accepted', function (): void {
    $dir = tempDirectory('dump-cut');
    try {
        $lines = str_repeat("<urn:a> <urn:p> \"one\" .\n", 500);
        $whole = new GzipLines($dir . '/whole.gz');
        $whole->write($lines);
        $whole->finish();
        assertSameValue($lines, gzdecode((string) file_get_contents($dir . '/whole.gz')));
        $empty = new GzipLines($dir . '/empty.gz');
        $empty->finish();

        // In the data, and in the trailer, where the lines still decompress.
        foreach ([20, 3] as $cut) {
            $part = new GzipLines($dir . '/cut.gz');
            $part->write($lines);
            $part->close();
            $bytes = (string) file_get_contents($dir . '/cut.gz');
            file_put_contents($dir . '/cut.gz', substr($bytes, 0, -$cut));
            $refused = false;
            try {
                $part->finish();
            } catch (RuntimeException) {
                $refused = true;
            }
            assertTrue($refused, "{$cut} bytes missing");
        }
    } finally {
        removeDirectory($dir);
    }
});

test('a run clears the part files a killed run left, and nothing else', function (): void {
    $dir = tempDirectory('dump-leftovers');
    try {
        $store = new DumpStore($dir);
        file_put_contents($store->partPath(), 'half a dump');
        file_put_contents($dir . '/.state-0a1b2c.part', '{');
        file_put_contents($dir . '/keep.part', 'not ours');
        dumpGenerator($store, new MemoryLogger())->generate();
        assertSameValue([], glob($dir . '/.*.part') ?: []);
        assertTrue(is_file($dir . '/keep.part'), 'other files are left alone');
    } finally {
        removeDirectory($dir);
    }
});

test('a dump knows whether the same records are still published', function (): void {
    $dir = tempDirectory('dump-membership');
    try {
        $store = new DumpStore($dir);
        $source = amiraSource();
        // Batches of two, where the check reads thousands at a time.
        dumpGenerator($store, new MemoryLogger(), 2, $source)->generate();
        $state = $store->state();
        $generator = dumpGenerator($store, new MemoryLogger(), 250, $source);
        assertTrue($state !== null && !$generator->membershipChanged($state), 'nothing moved');

        array_pop($source->resourceRows);
        assertTrue($generator->membershipChanged($state), 'a record left without an event');

        $older = $state->toArray();
        unset($older['membership']);
        assertTrue(dumpGenerator($store, new MemoryLogger())->membershipChanged(DumpState::fromArray($older)), 'a dump without one is taken again');
    } finally {
        removeDirectory($dir);
    }
});

test('a second run does nothing while the first holds the lock', function (): void {
    $dir = tempDirectory('dump-lock');
    try {
        $store = new DumpStore($dir);
        $lock = $store->lock();
        assertTrue($lock !== null, 'the first lock is granted');
        $logger = new MemoryLogger();
        assertSameValue(null, dumpGenerator($store, $logger)->generate());
        assertTrue(!$store->hasDump());
        assertTrue(isset($logger->records['warn']));
        $store->unlock($lock);
        assertTrue(dumpGenerator($store, new MemoryLogger())->generate() !== null, 'free again after unlock');
    } finally {
        removeDirectory($dir);
    }
});

/** Publish a one-file dump holding $ntriples, as a run would. */
function publishDump(DumpStore $store, string $ntriples, string $at): DumpState
{
    $part = $store->partPath();
    file_put_contents($part, gzencode($ntriples, 6));
    $state = new DumpState($at, $at, bytes: (int) filesize($part), sha256: (string) hash_file('sha256', $part));
    $store->publish($part, $state);
    return $state;
}

test('a download opens the published state and its own file together', function (): void {
    $dir = tempDirectory('dump-open');
    try {
        $store = new DumpStore($dir);
        assertSameValue(null, $store->openPublished(), 'nothing published');

        $state = publishDump($store, "<urn:a> <urn:p> \"one\" .\n", '2026-12-01T10:00:00Z');
        $opened = $store->openPublished();
        assertTrue($opened !== null, 'the dump opens');
        [$read, $handle] = $opened;
        assertSameValue($state->sha256, $read->sha256);
        assertSameValue($state->sha256, hash('sha256', (string) stream_get_contents($handle)), 'the state describes the open file');
        fclose($handle);
        assertSameValue(null, $store->openPublished(nquads: true), 'no N-Quads file');

        // The shared lock is released before the stream: a publication need not wait for it.
        $lock = fopen($dir . '/.publish.lock', 'r');
        assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'the publication lock is free after opening');
        flock($lock, LOCK_UN);
        fclose($lock);
    } finally {
        removeDirectory($dir);
    }
});

test('a dump is not swapped in while a download pairs the state with its file', function (): void {
    $dir = tempDirectory('dump-publish-lock');
    try {
        $store = new DumpStore($dir);
        // Two dumps of the same compressed size: the size check alone cannot tell them apart.
        $first = publishDump($store, "<urn:a> <urn:p> \"one\" .\n", '2026-12-01T10:00:00Z');
        $second = "<urn:a> <urn:p> \"two\" .\n";
        assertSameValue(strlen(gzencode($second, 6)), $first->bytes, 'the fixtures share a size');

        // Another process (a download) holds the shared side between reading
        // the state and opening the file.
        $reader = proc_open(
            [PHP_BINARY, '-n', '-r', '$h = fopen($argv[1], "r"); flock($h, LOCK_SH); echo "held\n"; usleep(700000); flock($h, LOCK_UN);', '--', $dir . '/.publish.lock'],
            [1 => ['pipe', 'w']],
            $pipes
        );
        assertTrue(is_resource($reader), 'the reader process starts');
        assertSameValue("held\n", fgets($pipes[1]), 'the reader holds the lock');

        $started = microtime(true);
        $state = publishDump($store, $second, '2026-12-01T11:00:00Z');
        $waited = microtime(true) - $started;
        fclose($pipes[1]);
        proc_close($reader);

        assertTrue($waited > 0.4, sprintf('the publication waits for the reader (%.2f s)', $waited));
        assertSameValue($state->sha256, $store->state()?->sha256, 'then swaps in');
        assertTrue($state->sha256 !== $first->sha256);
    } finally {
        removeDirectory($dir);
    }
});

test('the store reports no state without a dump, and clear() removes everything', function (): void {
    $dir = tempDirectory('dump-clear');
    $store = new DumpStore($dir . '/dre-linked-data');
    assertSameValue(null, $store->state());
    file_put_contents($store->partPath(), 'x');
    $store->clear();
    assertTrue(!is_dir($dir . '/dre-linked-data'));
    removeDirectory($dir);
});

test('the state records when the run started and when the dataset was first issued', function (): void {
    $dir = tempDirectory('dump-issued');
    try {
        $store = new DumpStore($dir);
        $first = dumpGenerator($store, new MemoryLogger())->generate();
        assertTrue(preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~', (string) $first?->startedAt) === 1);
        assertSameValue($first?->generatedAt, $first?->firstGeneratedAt, 'the first run issues the dataset');

        // Pretend the first run was long ago; a new run keeps that date.
        file_put_contents($dir . '/state.json', json_encode(['first_generated_at' => '2020-01-01T00:00:00Z'] + (array) $first?->toArray()));
        $second = dumpGenerator($store, new MemoryLogger())->generate();
        assertSameValue('2020-01-01T00:00:00Z', $second?->firstGeneratedAt);
        assertSameValue([], glob($dir . '/.*.part') ?: [], 'state and dump parts are both renamed into place');
    } finally {
        removeDirectory($dir);
    }
});

test('the state reads leniently and round-trips', function (): void {
    $state = DumpState::fromArray([
        'generated_at' => '2026-10-05T12:00:00Z',
        'triples' => '12',
        'resources' => ['items' => 3, 'item_sets' => 'x'],
        'bytes' => 'not a number',
        'vocabularies' => ['https://schema.org/', 42],
        'linksets' => ['junk', ['authority' => 'gnd', 'predicate' => 'http://www.w3.org/2002/07/owl#sameAs', 'triples' => 5]],
        'example_resource' => 0,
        'classes' => [['class' => 'http://xmlns.com/foaf/0.1/Person', 'entities' => '4'], 'junk', ['entities' => 2]],
    ]);
    assertSameValue([['class' => 'http://xmlns.com/foaf/0.1/Person', 'entities' => 4]], $state->classes);
    assertSameValue(12, $state->triples);
    assertSameValue(['items' => 3, 'item_sets' => 0, 'media' => 0], $state->resources());
    assertSameValue(3, $state->entities());
    assertSameValue(null, $state->bytes, 'a malformed size is unknown, not zero');
    assertSameValue(['https://schema.org/'], $state->vocabularies);
    assertSameValue([['authority' => 'gnd', 'predicate' => 'http://www.w3.org/2002/07/owl#sameAs', 'triples' => 5]], $state->linksets);
    assertSameValue(null, $state->exampleResource);
    assertSameValue('2026-10-05T12:00:00Z', $state->since(), 'without a start time, the end time');
    assertSameValue($state->toArray(), DumpState::fromArray($state->toArray())->toArray());
    assertSameValue(DumpState::VERSION, $state->toArray()['version']);
});

test('changes are counted once per process and restart after the next dump', function (): void {
    $dir = tempDirectory('dump-changes');
    try {
        $store = new DumpStore($dir);
        $settings = new Settings();
        $now = '2026-10-01T10:00:00Z';
        $tracker = new ChangeTracker($settings, $store, static function () use (&$now): string {
            return $now;
        });

        $tracker->record();
        $tracker->record(2);
        assertSameValue(null, $settings->get(DatasetSettings::CHANGES), 'nothing is written before the flush');
        $tracker->flush();
        assertSameValue(['since' => $now, 'count' => 3, 'last' => $now], $settings->get(DatasetSettings::CHANGES));
        assertSameValue(['since' => $now, 'count' => 3], $tracker->pending(null), 'no dump at all: everything is pending');

        // A dump that starts after the changes contains them; the record stays.
        $state = new DumpState('2026-10-01T11:05:00Z', '2026-10-01T11:00:00Z');
        file_put_contents($dir . '/dump.nt.gz', gzencode(''));
        file_put_contents($dir . '/state.json', json_encode($state->toArray()));
        assertSameValue(null, $tracker->pending($state));

        // A change while the dump ran is pending, counted afresh from itself.
        $now = '2026-10-01T11:02:00Z';
        $tracker->record();
        $tracker->flush();
        assertSameValue(['since' => $now, 'count' => 1, 'last' => $now], $settings->get(DatasetSettings::CHANGES));
        assertSameValue(['since' => $now, 'count' => 1], $tracker->pending($state));

        // Later changes add to that count.
        $now = '2026-10-02T09:00:00Z';
        $tracker->record(2);
        $tracker->flush();
        assertSameValue(['since' => '2026-10-01T11:02:00Z', 'count' => 3], $tracker->pending($state));
    } finally {
        removeDirectory($dir);
    }
});

test('a change saved while a dump runs is still pending once it is published', function (): void {
    $dir = tempDirectory('dump-interleaved');
    try {
        $store = new DumpStore($dir);
        assertTrue(dumpGenerator($store, new MemoryLogger())->generate() !== null, 'an earlier dump');
        $table = new \ArrayObject([
            DatasetSettings::CHANGES => ['since' => '2020-01-01T00:00:00Z', 'count' => 12, 'last' => '2020-01-02T00:00:00Z'],
        ]);
        // The job process: Omeka's bootstrap reads the locale, which loads
        // and caches every setting, the old change record included.
        $job = new ProcessSettings($table);
        $job->get('locale');
        assertTrue($job->get(DatasetSettings::CHANGES) !== null, 'the job holds the old record');

        $saved = false;
        $state = dumpGenerator($store, new MemoryLogger())->generate(static function () use (&$saved, $table, $store): bool {
            if (!$saved) {
                // An editor's request, between two batches.
                $editor = new ChangeTracker(new ProcessSettings($table), $store);
                $editor->record();
                $editor->flush();
                $saved = true;
            }
            return false;
        });
        assertTrue($state !== null);
        assertTrue($saved, 'the editor saved during the run');

        // Any later request sees the save as newer than the dump.
        $pending = (new ChangeTracker(new ProcessSettings($table), $store))->pending($store->state());
        assertSameValue(1, $pending['count'] ?? null, 'the save is still pending');
    } finally {
        removeDirectory($dir);
    }
});

test('the N-Quads dump holds the same statements, one named graph per kind of record', function (): void {
    $dir = tempDirectory('dump-nquads');
    try {
        $store = new DumpStore($dir);
        $state = dumpGenerator($store, new MemoryLogger())->generate();
        assertTrue($state !== null, 'generation should succeed');
        assertTrue(is_file($store->nquadsPath()), 'the N-Quads dump is published beside the N-Triples one');
        assertSameValue(filesize($store->nquadsPath()), $state->nquadsBytes);
        assertSameValue(hash_file('sha256', $store->nquadsPath()), $state->nquadsSha256);

        $triples = explode("\n", trim((string) gzdecode((string) file_get_contents($store->dumpPath()))));
        $quads = explode("\n", trim((string) gzdecode((string) file_get_contents($store->nquadsPath()))));
        assertSameValue(count($triples), count($quads), 'one quad per triple');
        $graphOf = [];
        foreach ($quads as $i => $quad) {
            assertTrue((bool) preg_match('~^(.*) <(' . preg_quote(FIXTURE_BASE, '~') . '/linked-data/void#graph-[a-z-]+)> \.$~', $quad, $m), "quad {$i} names a graph: {$quad}");
            assertSameValue($triples[$i], $m[1] . ' .', 'the quad is the triple plus its graph');
            if (preg_match('~^<' . preg_quote(FIXTURE_BASE, '~') . '/resource/(\d+)> ~', $quad, $s)) {
                $graphOf[(int) $s[1]][$m[2]] = true;
            }
        }
        $graph = static fn (string $key): string => FIXTURE_BASE . '/linked-data/void#graph-' . $key;
        foreach ($graphOf as $id => $graphs) {
            assertSameValue(1, count($graphs), "resource {$id} sits in exactly one graph");
        }
        assertSameValue([$graph('persons')], array_keys($graphOf[149]));
        assertSameValue([$graph('concepts')], array_keys($graphOf[2390]));
        assertSameValue([$graph('research-items')], array_keys($graphOf[7392]));
        assertSameValue([$graph('item-sets')], array_keys($graphOf[6259]));
        assertSameValue([$graph('media')], array_keys($graphOf[8001]));
        assertSameValue([$graph('other')], array_keys($graphOf[7401]), 'a template no graph names goes to the default graph');

        $counts = array_column($state->graphs, null, 'graph');
        assertSameValue(['research-items', 'persons', 'concepts', 'item-sets', 'media', 'other'], array_keys($counts), 'in configured order, empty graphs left out');
        assertSameValue(['graph' => 'persons', 'triples' => count(array_filter($quads, static fn (string $q): bool => str_ends_with($q, '#graph-persons> .'))), 'entities' => 1], $counts['persons']);
        assertSameValue($state->triples, array_sum(array_column($state->graphs, 'triples')));
        assertSameValue($state->entities(), array_sum(array_column($state->graphs, 'entities')));
        assertSameValue([], glob($dir . '/.*.part') ?: [], 'no part files are left behind');
    } finally {
        removeDirectory($dir);
    }
});

test('publications go to their graph by item set, whatever their template', function (): void {
    $map = new GraphMap(moduleConfig()['dump']['graphs']);
    $item = static fn (?int $template, array $sets): DRELinkedData\Projection\ResourceDescription => new DRELinkedData\Projection\ResourceDescription(1, 'item', null, [], [], $template, $sets);
    assertSameValue('publications', $map->graphFor($item(31, [29918])));
    assertSameValue('publications', $map->graphFor($item(null, [5, 29918])));
    assertSameValue('research-items', $map->graphFor($item(10, [29918])), 'the template wins over the item set');
    assertSameValue('other', $map->graphFor($item(99, [5])));
    assertSameValue('Subjects and other concepts', $map->titles()['concepts']);
});
