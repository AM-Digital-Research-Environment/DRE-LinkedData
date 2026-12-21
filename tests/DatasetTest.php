<?php
declare(strict_types=1);

use DRELinkedData\Dataset\DatasetDescription;
use DRELinkedData\Dataset\DatasetSummary;
use DRELinkedData\Dump\ChangeTracker;
use DRELinkedData\Dump\DumpState;
use DRELinkedData\Dump\DumpStore;
use DRELinkedData\Dump\GraphMap;
use DRELinkedData\Projection\IdentityLinks;
use DRELinkedData\Projection\UriScheme;
use DRELinkedData\Rdf\Format;
use DRELinkedData\Rdf\PrefixMap;
use DRELinkedData\Rdf\Serializer\NTriplesSerializer;
use DRELinkedData\Settings\DatasetSettings;
use Omeka\Settings\Settings;

/** @return array<string,mixed> */
function sampleState(): array
{
    return [
        'version' => 1,
        'generated_at' => '2026-10-05T12:00:00Z',
        'triples' => 412345,
        'resources' => ['items' => 10746, 'item_sets' => 61, 'media' => 1670],
        'bytes' => 5242880,
        'sha256' => str_repeat('ab', 32),
        'vocabularies' => ['http://purl.org/dc/terms/', 'http://am-digital.org/ontology/dre/'],
        'linksets' => [
            ['authority' => 'loc', 'predicate' => 'http://www.w3.org/2004/02/skos/core#exactMatch', 'triples' => 646],
            ['authority' => 'wikidata', 'predicate' => 'http://www.w3.org/2002/07/owl#sameAs', 'triples' => 260],
        ],
        'example_resource' => 7392,
    ];
}

function description(): DatasetDescription
{
    return new DatasetDescription(
        new UriScheme(FIXTURE_BASE),
        new IdentityLinks(moduleConfig()['projection']['identity_links']),
        moduleConfig()['dataset']['keywords']
    );
}

test('editorial settings fall back to the site title and reject non-http URIs', function (): void {
    $settings = DatasetSettings::fromSettings(new Settings([
        DatasetSettings::PUBLISHER_NAME => '  Africa Multiple Cluster of Excellence ',
        DatasetSettings::PUBLISHER_URI => 'not a uri',
        DatasetSettings::LICENCE => 'https://creativecommons.org/publicdomain/zero/1.0/',
    ]), 'AMIRA');
    assertSameValue('AMIRA', $settings->title);
    assertSameValue('Africa Multiple Cluster of Excellence', $settings->publisherName);
    assertSameValue(null, $settings->publisherUri);
    assertSameValue('https://creativecommons.org/publicdomain/zero/1.0/', $settings->licence);
});

test('the VoID description carries the dump, the counts and the linksets', function (): void {
    $settings = new DatasetSettings('AMIRA', 'Research data of the Africa Multiple Cluster.', 'University of Bayreuth', 'http://www.wikidata.org/entity/Q317070', 'https://creativecommons.org/publicdomain/zero/1.0/');
    $nt = (new NTriplesSerializer())->serialize(description()->triples($settings, DumpState::fromArray(sampleState()), FIXTURE_BASE . '/s/amira', Format::Turtle));

    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset>';
    $void = 'http://rdfs.org/ns/void#';
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void.ttl> <http://xmlns.com/foaf/0.1/primaryTopic> ' . $dataset . ' .', $nt);
    assertContainsText($dataset . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <' . $void . 'Dataset> .', $nt);
    assertContainsText($dataset . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://www.w3.org/ns/dcat#Dataset> .', $nt);
    assertContainsText($dataset . ' <' . $void . 'triples> "412345"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText($dataset . ' <' . $void . 'entities> "12477"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText($dataset . ' <' . $void . 'uriSpace> "' . FIXTURE_BASE . '/resource/" .', $nt);
    assertContainsText($dataset . ' <' . $void . 'dataDump> <' . FIXTURE_BASE . '/linked-data/dump.nt.gz> .', $nt);
    assertContainsText($dataset . ' <' . $void . 'exampleResource> <' . FIXTURE_BASE . '/resource/7392> .', $nt);
    assertContainsText($dataset . ' <' . $void . 'vocabulary> <http://am-digital.org/ontology/dre/> .', $nt);
    assertContainsText($dataset . ' <http://purl.org/dc/terms/publisher> <http://www.wikidata.org/entity/Q317070> .', $nt);
    assertContainsText('<http://www.wikidata.org/entity/Q317070> <http://xmlns.com/foaf/0.1/name> "University of Bayreuth" .', $nt);
    assertContainsText($dataset . ' <http://purl.org/dc/terms/license> <https://creativecommons.org/publicdomain/zero/1.0/> .', $nt);
    assertContainsText($dataset . ' <http://www.w3.org/ns/dcat#landingPage> <' . FIXTURE_BASE . '/s/amira> .', $nt);

    $distribution = '<' . FIXTURE_BASE . '/linked-data/void#dump>';
    assertContainsText($distribution . ' <http://www.w3.org/ns/dcat#byteSize> "5242880"^^<http://www.w3.org/2001/XMLSchema#nonNegativeInteger> .', $nt);
    assertContainsText($distribution . ' <http://www.w3.org/ns/dcat#mediaType> <http://www.iana.org/assignments/media-types/application/n-triples> .', $nt);

    $wikidata = '<' . FIXTURE_BASE . '/linked-data/void#links-wikidata-sameAs>';
    assertContainsText($dataset . ' <' . $void . 'subset> ' . $wikidata . ' .', $nt);
    $wikidataSet = '<' . FIXTURE_BASE . '/linked-data/void#dataset-wikidata>';
    assertContainsText($wikidata . ' <' . $void . 'objectsTarget> ' . $wikidataSet . ' .', $nt);
    assertContainsText($wikidataSet . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <' . $void . 'Dataset> .', $nt);
    assertContainsText($wikidataSet . ' <http://purl.org/dc/terms/title> "Wikidata" .', $nt);
    assertContainsText($wikidataSet . ' <http://xmlns.com/foaf/0.1/homepage> <https://www.wikidata.org/> .', $nt);
    assertContainsText($wikidataSet . ' <' . $void . 'uriSpace> "http://www.wikidata.org/entity/" .', $nt);
    assertSameValue(3, substr_count($nt, '<http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <' . $void . 'Dataset> .'), 'ours, plus one node per target dataset');
    assertContainsText($wikidata . ' <' . $void . 'linkPredicate> <http://www.w3.org/2002/07/owl#sameAs> .', $nt);
    assertContainsText($wikidata . ' <' . $void . 'triples> "260"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void#links-loc-exactMatch> <' . $void . 'linkPredicate> <http://www.w3.org/2004/02/skos/core#exactMatch> .', $nt);
});

test('before the first dump the description claims no counts and no distribution', function (): void {
    $settings = new DatasetSettings('AMIRA', '', 'Africa Multiple', null, null);
    $nt = (new NTriplesSerializer())->serialize(description()->triples($settings, null, null, null));
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void> <http://xmlns.com/foaf/0.1/primaryTopic>', $nt);
    assertContainsText('void#uriSpace>', $nt);
    assertNotContainsText('dataDump', $nt);
    assertNotContainsText('void#triples', $nt);
    assertNotContainsText('void#dataset> <http://purl.org/dc/terms/license>', $nt, 'no licence set, none claimed for the data');
    $publisher = '<' . FIXTURE_BASE . '/linked-data/void#publisher>';
    assertContainsText($publisher . ' <http://xmlns.com/foaf/0.1/name> "Africa Multiple" .', $nt, 'a name-only publisher gets a minted agent IRI');
});

test('Creative Commons licences get their short names', function (): void {
    assertSameValue('CC0 1.0', DatasetSummary::licenceLabel('https://creativecommons.org/publicdomain/zero/1.0/'));
    assertSameValue('CC BY 4.0', DatasetSummary::licenceLabel('https://creativecommons.org/licenses/by/4.0/'));
    assertSameValue('CC BY-SA 4.0', DatasetSummary::licenceLabel('http://creativecommons.org/licenses/by-sa/4.0/legalcode'));
    assertSameValue('Public Domain Mark 1.0', DatasetSummary::licenceLabel('https://creativecommons.org/publicdomain/mark/1.0/'));
    assertSameValue('https://opendatacommons.org/licenses/odbl/1-0/', DatasetSummary::licenceLabel('https://opendatacommons.org/licenses/odbl/1-0/'));
});

test('the summary gives templates everything they show', function (): void {
    $dir = tempDirectory('summary');
    try {
        $store = new DumpStore($dir);
        $summary = new DatasetSummary($store, new UriScheme(FIXTURE_BASE . '/'), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap());
        $settings = new DatasetSettings('AMIRA', 'About.', '', null, null);

        $empty = $summary->build($settings);
        assertSameValue(false, $empty['available']);
        assertSameValue(null, $empty['example']);
        assertSameValue(FIXTURE_BASE . '/resource/{id}', $empty['uriPattern']);
        assertSameValue(4, count($empty['void']));
        assertSameValue('RDF/XML', $empty['void'][3]['label']);
        assertSameValue(null, $empty['changes']);

        file_put_contents($dir . '/dump.nt.gz', gzencode("<a:b> <a:c> <a:d> .\n"));
        file_put_contents($dir . '/state.json', json_encode(sampleState()));
        $full = $summary->build($settings);
        assertSameValue(true, $full['available']);
        assertSameValue(['items' => 10746, 'itemSets' => 61, 'media' => 1670], $full['resources']);
        assertSameValue(7392, $full['example']['id']);
        assertSameValue(FIXTURE_BASE . '/resource/7392.jsonld', $full['example']['documents'][2]['url']);
        assertSameValue(['label' => 'Library of Congress', 'predicate' => 'skos:exactMatch', 'triples' => 646], $full['linksets'][0]);
        assertSameValue(['prefix' => 'dcterms', 'namespace' => 'http://purl.org/dc/terms/'], $full['vocabularies'][0]);
        assertSameValue(['prefix' => '', 'namespace' => 'http://am-digital.org/ontology/dre/'], $full['vocabularies'][1]);
        assertSameValue(8001, $summary->build($settings, 8001)['example']['id'], 'an editor-chosen example wins');

        $checked = new DatasetSummary($store, new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap(), static fn (int $id): bool => amiraSource()->isVisible($id));
        assertSameValue(8001, $checked->build($settings, 8001)['example']['id'], 'a public example is kept');
        assertSameValue(7392, $checked->build($settings, 9999)['example']['id'], 'a private or missing example falls back to the dump\'s');
    } finally {
        removeDirectory($dir);
    }
});

test('the DCAT description has a contact point, issue date, keywords, checksum and English labels', function (): void {
    $settings = new DatasetSettings('AMIRA', 'Research data.', 'Africa Multiple Cluster of Excellence', null, 'https://creativecommons.org/publicdomain/zero/1.0/', 'dre@example.org');
    $state = DumpState::fromArray(sampleState() + ['first_generated_at' => '2026-10-01T08:00:00Z']);
    $nt = (new NTriplesSerializer())->serialize(description()->triples($settings, $state, null, null));
    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset>';
    $contact = '<' . FIXTURE_BASE . '/linked-data/void#contact>';
    $checksum = '<' . FIXTURE_BASE . '/linked-data/void#dump-sha256>';
    $xsd = 'http://www.w3.org/2001/XMLSchema#';

    assertContainsText($dataset . ' <http://purl.org/dc/terms/title> "AMIRA"@en .', $nt);
    assertContainsText($dataset . ' <http://purl.org/dc/terms/description> "Research data."@en .', $nt);
    assertContainsText($dataset . ' <http://www.w3.org/ns/dcat#keyword> "research data"@en .', $nt);
    assertContainsText($dataset . ' <http://www.w3.org/ns/dcat#contactPoint> ' . $contact . ' .', $nt);
    assertContainsText($contact . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://www.w3.org/2006/vcard/ns#Kind> .', $nt);
    assertContainsText($contact . ' <http://www.w3.org/2006/vcard/ns#hasEmail> <mailto:dre@example.org> .', $nt);
    assertContainsText($contact . ' <http://www.w3.org/2006/vcard/ns#fn> "Africa Multiple Cluster of Excellence" .', $nt);
    assertContainsText($dataset . ' <http://purl.org/dc/terms/issued> "2026-10-01T08:00:00Z"^^<' . $xsd . 'dateTime> .', $nt);
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void#dump> <http://spdx.org/rdf/terms#checksum> ' . $checksum . ' .', $nt);
    assertContainsText($checksum . ' <http://spdx.org/rdf/terms#algorithm> <http://spdx.org/rdf/terms#checksumAlgorithm_sha256> .', $nt);
    assertContainsText($checksum . ' <http://spdx.org/rdf/terms#checksumValue> "' . str_repeat('ab', 32) . '"^^<' . $xsd . 'hexBinary> .', $nt);
    assertContainsText('<http://purl.org/dc/terms/title> "N-Triples dump (gzip)"@en .', $nt);
    assertContainsText($dataset . ' <http://rdfs.org/ns/void#feature> <http://www.w3.org/ns/formats/RDF_XML> .', $nt);

    $none = (new NTriplesSerializer())->serialize(description()->triples(new DatasetSettings('AMIRA', '', '', null, null), DumpState::fromArray(sampleState()), null, null));
    assertNotContainsText('contactPoint', $none, 'no address, no contact point');
    assertNotContainsText('vcard', $none);
});

test('a contact email must be an address', function (): void {
    assertSameValue('dre@example.org', DatasetSettings::fromSettings(new Settings([DatasetSettings::CONTACT_EMAIL => ' dre@example.org ']), 'x')->contactEmail);
    assertSameValue(null, DatasetSettings::fromSettings(new Settings([DatasetSettings::CONTACT_EMAIL => 'not an address']), 'x')->contactEmail);
    assertSameValue(null, DatasetSettings::fromSettings(new Settings(), 'x')->contactEmail);
    foreach (array_merge(DatasetSettings::KEYS, DatasetSettings::INTERNAL_KEYS) as $key) {
        assertTrue(str_starts_with($key, 'dre_ld_'), $key);
    }
    assertTrue(!in_array(DatasetSettings::CHANGES, DatasetSettings::KEYS, true), 'the form must never overwrite the change record');
});

test('a configured SPARQL endpoint is advertised in VoID and DCAT, dump or not', function (): void {
    $endpoint = 'https://data.example.org/sparql';
    $settings = new DatasetSettings('AMIRA', '', '', null, null, null, $endpoint);
    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset>';
    $service = '<' . FIXTURE_BASE . '/linked-data/void#sparql>';
    foreach ([DumpState::fromArray(sampleState()), null] as $state) {
        $nt = (new NTriplesSerializer())->serialize(description()->triples($settings, $state, null, null));
        assertContainsText($dataset . ' <http://rdfs.org/ns/void#sparqlEndpoint> <' . $endpoint . '> .', $nt);
        assertContainsText($service . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://www.w3.org/ns/dcat#DataService> .', $nt);
        assertContainsText($service . ' <http://www.w3.org/ns/dcat#endpointURL> <' . $endpoint . '> .', $nt);
        assertContainsText($service . ' <http://www.w3.org/ns/dcat#servesDataset> ' . $dataset . ' .', $nt);
        assertContainsText($service . ' <http://purl.org/dc/terms/conformsTo> <https://www.w3.org/TR/sparql11-protocol/> .', $nt);
    }

    $none = (new NTriplesSerializer())->serialize(description()->triples(new DatasetSettings('AMIRA', '', '', null, null), DumpState::fromArray(sampleState()), null, null));
    assertNotContainsText('sparqlEndpoint', $none, 'no endpoint configured, none advertised');
    assertNotContainsText('DataService', $none);
});

test('the SPARQL endpoint setting must be an http(s) URI', function (): void {
    assertSameValue('https://data.example.org/sparql', DatasetSettings::fromSettings(new Settings([DatasetSettings::SPARQL_ENDPOINT => ' https://data.example.org/sparql ']), 'x')->sparqlEndpoint);
    assertSameValue(null, DatasetSettings::fromSettings(new Settings([DatasetSettings::SPARQL_ENDPOINT => 'localhost:7878']), 'x')->sparqlEndpoint);
    assertSameValue(null, DatasetSettings::fromSettings(new Settings(), 'x')->sparqlEndpoint);
    assertTrue(in_array(DatasetSettings::SPARQL_ENDPOINT, DatasetSettings::KEYS, true), 'the form edits it, and uninstall deletes it');
});

test('the page block offers the SPARQL endpoint with a runnable example', function (): void {
    $dir = tempDirectory('summary-sparql');
    try {
        $summary = new DatasetSummary(new DumpStore($dir), new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap());
        assertSameValue(null, $summary->build(new DatasetSettings('AMIRA', '', '', null, null))['sparql']);

        $sparql = $summary->build(new DatasetSettings('AMIRA', '', '', null, null, null, 'https://data.example.org/sparql'))['sparql'];
        assertSameValue('https://data.example.org/sparql', $sparql['endpoint']);
        assertSameValue(DatasetSummary::EXAMPLE_QUERY, $sparql['query']);
        assertTrue(str_starts_with($sparql['url'], 'https://data.example.org/sparql?query=SELECT%20'), $sparql['url']);
        parse_str((string) parse_url($sparql['url'], PHP_URL_QUERY), $query);
        assertSameValue(DatasetSummary::EXAMPLE_QUERY, $query['query'] ?? null, 'the link must carry the query intact');

        assertSameValue(count(DatasetSummary::EXAMPLE_QUERIES), count($sparql['examples']));
        $all = implode("\n", array_column($sparql['examples'], 'query'));
        assertContainsText('GRAPH <' . FIXTURE_BASE . '/linked-data/void#graph-publications> {', $all);
        assertNotContainsText('{graph:', $all, 'every graph placeholder is filled in');
        assertSameValue(DatasetSummary::EXAMPLE_QUERY, $sparql['examples'][0]['query'], 'the default example comes first');
        assertSameValue($sparql['url'], $sparql['examples'][0]['url']);
        foreach ($sparql['examples'] as $example) {
            assertSameValue(['label', 'query', 'url'], array_keys($example));
            parse_str((string) parse_url($example['url'], PHP_URL_QUERY), $query);
            assertSameValue($example['query'], $query['query'] ?? null, $example['label']);
            // Each example runs as copied: every prefix it uses is declared.
            preg_match_all('/(?<![\w?<])([a-z]+):\w/', preg_replace('/<[^>]*>|"[^"]*"/', '', $example['query']), $used);
            foreach (array_unique($used[1]) as $prefix) {
                assertTrue(str_contains($example['query'], 'PREFIX ' . $prefix . ':'), $example['label'] . ' uses ' . $prefix . ': undeclared');
            }
        }

        $withQuery = $summary->build(new DatasetSettings('AMIRA', '', '', null, null, null, 'https://data.example.org/sparql?dataset=amira'))['sparql'];
        assertTrue(str_starts_with($withQuery['url'], 'https://data.example.org/sparql?dataset=amira&query='), $withQuery['url']);
        // A graph this instance does not configure takes its example with it.
        $summaryWith = static fn (array $graphs): DatasetSummary => new DatasetSummary(new DumpStore($dir), new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap(), null, null, new GraphMap($graphs));
        assertSameValue(count(DatasetSummary::EXAMPLE_QUERIES) - 1, count($summaryWith(['list' => ['persons' => ['title' => 'Persons']]])->examples()));
        assertSameValue(count(DatasetSummary::EXAMPLE_QUERIES), count($summaryWith(moduleConfig()['dump']['graphs'])->examples()));
    } finally {
        removeDirectory($dir);
    }
});

test('no example query names an IRI of one instance', function (): void {
    foreach (DatasetSummary::EXAMPLE_QUERIES as $example) {
        preg_match_all('~<([^>]+)>~', $example['query'], $iris);
        foreach ($iris[1] as $iri) {
            assertTrue(!str_contains($iri, '/resource/') && !str_contains($iri, '/linked-data/'), $example['label'] . ' hard-codes ' . $iri);
        }
    }
    // The dre: namespace is the ontology's, the one the class mapping uses.
    $researchItem = moduleConfig()['projection']['template_classes'][10][0];
    foreach (DatasetSummary::EXAMPLE_QUERIES as $example) {
        if (preg_match('~PREFIX dre: <([^>]+)>~', $example['query'], $match)) {
            assertSameValue($researchItem, $match[1] . 'ResearchItem', $example['label']);
        }
    }
});

test('the landing page is the Linked open data page, the homepage only without one', function (): void {
    $settings = new DatasetSettings('AMIRA', 'About.', 'Africa Multiple', null, null);
    $page = FIXTURE_BASE . '/s/amira/page/linked-open-data';
    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset>';
    $with = (new NTriplesSerializer())->serialize(description()->triples($settings, DumpState::fromArray(sampleState()), FIXTURE_BASE . '/s/amira', Format::Turtle, $page));
    assertContainsText($dataset . ' <http://www.w3.org/ns/dcat#landingPage> <' . $page . '> .', $with);
    assertContainsText($dataset . ' <http://xmlns.com/foaf/0.1/homepage> <' . FIXTURE_BASE . '/s/amira> .', $with);
    if (str_contains($with, '<http://www.w3.org/ns/dcat#landingPage> <' . FIXTURE_BASE . '/s/amira>')) {
        throw new RuntimeException('The homepage must not also be a landing page when the block page exists.');
    }
});

test('the description is a void:DatasetDescription with its own licence and date', function (): void {
    $settings = new DatasetSettings('AMIRA', '', '', null, 'https://creativecommons.org/licenses/by/4.0/');
    $document = '<' . FIXTURE_BASE . '/linked-data/void.ttl>';
    $nt = (new NTriplesSerializer())->serialize(description()->triples($settings, DumpState::fromArray(sampleState()), null, Format::Turtle));
    assertContainsText($document . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://rdfs.org/ns/void#DatasetDescription> .', $nt);
    assertContainsText($document . ' <http://xmlns.com/foaf/0.1/primaryTopic> <' . FIXTURE_BASE . '/linked-data/void#dataset> .', $nt);
    assertContainsText($document . ' <http://purl.org/dc/terms/license> <https://creativecommons.org/publicdomain/zero/1.0/> .', $nt, 'the description is CC0, whatever the data\'s licence');
    assertContainsText($document . ' <http://purl.org/dc/terms/modified> "2026-10-05T12:00:00Z"^^<http://www.w3.org/2001/XMLSchema#dateTime> .', $nt);
    $count = static fn (?Format $format): int => count(description()->triples($settings, DumpState::fromArray(sampleState()), null, $format));
    assertSameValue($count(null), $count(Format::JsonLd), 'every format of the description says as much as the negotiated one');
    $document = '<' . FIXTURE_BASE . '/linked-data/void>';
    $before = (new NTriplesSerializer())->serialize(description()->triples($settings, null, null, null));
    assertContainsText($document . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://rdfs.org/ns/void#DatasetDescription> .', $before);
    assertNotContainsText($document . ' <http://purl.org/dc/terms/modified>', $before, 'no dump, no date');
});

test('the DCAT-AP profile keys are stated when set, and only as IRIs', function (): void {
    $profile = [
        'languages' => ['http://publications.europa.eu/resource/authority/language/ENG'],
        'themes' => ['http://publications.europa.eu/resource/authority/data-theme/EDUC', 'not an iri'],
        'accrual_periodicity' => 'http://publications.europa.eu/resource/authority/frequency/WEEKLY',
        'spatial' => [],
        'description_licence' => 'https://example.org/licence',
    ];
    $description = new DatasetDescription(new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), [], null, $profile);
    $nt = (new NTriplesSerializer())->serialize($description->triples(new DatasetSettings('AMIRA', '', '', null, null), null, null, null));
    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset> ';
    assertContainsText($dataset . '<http://purl.org/dc/terms/language> <http://publications.europa.eu/resource/authority/language/ENG> .', $nt);
    assertContainsText($dataset . '<http://www.w3.org/ns/dcat#theme> <http://publications.europa.eu/resource/authority/data-theme/EDUC> .', $nt);
    assertContainsText($dataset . '<http://purl.org/dc/terms/accrualPeriodicity> <http://publications.europa.eu/resource/authority/frequency/WEEKLY> .', $nt);
    assertNotContainsText('not an iri', $nt);
    assertNotContainsText('dc/terms/spatial', $nt, 'unset, left out');
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void> <http://purl.org/dc/terms/license> <https://example.org/licence> .', $nt);
    // The shipped configuration sets none of them: they are editorial choices.
    $shipped = (new NTriplesSerializer())->serialize((new DatasetDescription(new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), [], null, moduleConfig()['dataset']))->triples(new DatasetSettings('AMIRA', '', '', null, null), null, null, null));
    foreach (['dc/terms/language', 'dcat#theme', 'accrualPeriodicity', 'dc/terms/spatial'] as $term) {
        assertNotContainsText($term, $shipped);
    }
});

test('each class is a void:classPartition with its count', function (): void {
    $state = sampleState() + ['classes' => [
        ['class' => 'http://xmlns.com/foaf/0.1/Person', 'entities' => 2390],
        ['class' => 'https://schema.org/Person', 'entities' => 3],
        ['class' => 'not an iri', 'entities' => 1],
    ]];
    $nt = (new NTriplesSerializer())->serialize(description()->triples(new DatasetSettings('AMIRA', '', '', null, null), DumpState::fromArray($state), null, null));
    $partition = '<' . FIXTURE_BASE . '/linked-data/void#class-Person>';
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void#dataset> <http://rdfs.org/ns/void#classPartition> ' . $partition . ' .', $nt);
    assertContainsText($partition . ' <http://rdfs.org/ns/void#class> <http://xmlns.com/foaf/0.1/Person> .', $nt);
    assertContainsText($partition . ' <http://rdfs.org/ns/void#entities> "2390"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void#class-Person-' . substr(sha1('https://schema.org/Person'), 0, 8) . '> <http://rdfs.org/ns/void#class> <https://schema.org/Person> .', $nt, 'a second Person is told apart');
    assertSameValue(2, substr_count($nt, 'void#classPartition>'), 'not the malformed class');
});

test('the site homepage is built on the base URI, like every IRI of the VoID', function (): void {
    assertSameValue(FIXTURE_BASE . '/s/amira', (new UriScheme(FIXTURE_BASE . '/'))->siteHome('amira'));
    assertSameValue(FIXTURE_BASE . '/s/a%20b', (new UriScheme(FIXTURE_BASE))->siteHome('a b'));
});

test('pages follow a site that DRE Site URLs moves; identifiers stay on the base', function (): void {
    $plain = new UriScheme(FIXTURE_BASE, static fn (): string => 'amira');
    assertSameValue(FIXTURE_BASE . '/s/amira/item/5', $plain->page(5, 'item'));
    assertSameValue(FIXTURE_BASE . '/s/amira/page/about', $plain->sitePage('amira', 'about'));
    $off = new UriScheme(FIXTURE_BASE, static fn (): string => 'amira', static fn (string $slug): ?string => null);
    assertSameValue(FIXTURE_BASE . '/s/amira/item/5', $off->page(5, 'item'), 'rules off: as without the module');
    assertSameValue(FIXTURE_BASE . '/s/amira', $off->siteHome('amira'));

    $urls = ['amira' => 'https://data.example/amira', 'wm2w' => 'https://wm2w.example/'];
    $moved = static fn (string $default): UriScheme => new UriScheme(
        FIXTURE_BASE,
        static fn (): string => $default,
        static fn (string $slug): ?string => $urls[$slug] ?? null
    );
    assertSameValue('https://data.example/amira/item/5', $moved('amira')->page(5, 'item'));
    assertSameValue('https://wm2w.example/item/5', $moved('wm2w')->page(5, 'item'), 'a site at the root of a host: one slash');
    assertSameValue('https://wm2w.example/media/7', $moved('wm2w')->page(7, 'media'));
    assertSameValue('https://wm2w.example/', $moved('wm2w')->siteHome('wm2w'));
    assertSameValue('https://wm2w.example/page/about', $moved('wm2w')->sitePage('wm2w', 'about'));
    assertSameValue(FIXTURE_BASE . '/resource/5', $moved('wm2w')->resource(5)->value, 'the identifier does not move');
});

test('dataset() follows the helper contract', function (): void {
    $dir = tempDirectory('dataset');
    try {
        $store = new DumpStore($dir);
        $summary = new DatasetSummary($store, new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap());
        $settings = new DatasetSettings('AMIRA', 'About.', 'Africa Multiple', 'http://www.wikidata.org/entity/Q141717295', 'https://creativecommons.org/publicdomain/zero/1.0/');

        $before = $summary->dataset($settings);
        assertSameValue(['uri', 'void', 'landingPage', 'title', 'description', 'licence', 'publisher', 'modified', 'triples', 'entities', 'distributions', 'sparqlEndpoint'], array_keys($before));
        assertSameValue(null, $before['sparqlEndpoint']);
        assertSameValue('https://data.example.org/sparql', $summary->dataset(new DatasetSettings('AMIRA', '', '', null, null, null, 'https://data.example.org/sparql'))['sparqlEndpoint']);
        assertSameValue(null, $before['landingPage']);
        assertSameValue(FIXTURE_BASE . '/s/amira/page/linked-open-data', $summary->dataset($settings, FIXTURE_BASE . '/s/amira/page/linked-open-data')['landingPage']);
        assertSameValue(FIXTURE_BASE . '/linked-data/void#dataset', $before['uri']);
        assertSameValue(FIXTURE_BASE . '/linked-data/void', $before['void']);
        assertSameValue(['name' => 'Africa Multiple', 'uri' => 'http://www.wikidata.org/entity/Q141717295'], $before['publisher']);
        assertSameValue([null, null, null, []], [$before['modified'], $before['triples'], $before['entities'], $before['distributions']]);

        file_put_contents($dir . '/dump.nt.gz', gzencode("<a:b> <a:c> <a:d> .\n"));
        file_put_contents($dir . '/state.json', json_encode(sampleState()));
        $after = $summary->dataset($settings);
        assertSameValue('2026-10-05T12:00:00Z', $after['modified']);
        assertSameValue(412345, $after['triples']);
        assertSameValue(12477, $after['entities']);
        assertSameValue([[
            'label' => 'N-Triples dump (gzip)',
            'url' => FIXTURE_BASE . '/linked-data/dump.nt.gz',
            'type' => 'application/n-triples',
            'encoding' => 'application/gzip',
            'bytes' => 5242880,
        ]], $after['distributions']);
        assertSameValue(null, $summary->dataset(new DatasetSettings('AMIRA', '', '', null, null))['licence']);
    } finally {
        removeDirectory($dir);
    }
});

test('the summary says when the dump is out of date', function (): void {
    $dir = tempDirectory('summary-stale');
    try {
        $store = new DumpStore($dir);
        file_put_contents($dir . '/dump.nt.gz', gzencode("<a:b> <a:c> <a:d> .\n"));
        file_put_contents($dir . '/state.json', json_encode(['started_at' => '2026-10-05T11:59:00Z'] + sampleState()));
        $settings = new Settings([DatasetSettings::CHANGES => ['since' => '2026-10-06T08:00:00Z', 'count' => 7, 'last' => '2026-10-06T09:00:00Z']]);
        $summary = new DatasetSummary($store, new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap(), null, new ChangeTracker($settings, $store));
        $built = $summary->build(new DatasetSettings('AMIRA', '', '', null, null));
        assertSameValue(['since' => '2026-10-06T08:00:00Z', 'count' => 7], $built['changes']);

        $settings->set(DatasetSettings::CHANGES, ['since' => '2026-10-04T08:00:00Z', 'count' => 3, 'last' => '2026-10-04T09:00:00Z']);
        assertSameValue(null, $summary->build(new DatasetSettings('AMIRA', '', '', null, null))['changes'], 'changes before the dump started are in it');
    } finally {
        removeDirectory($dir);
    }
});

test('the VoID describes the N-Quads dump and each named graph as a subset', function (): void {
    $state = sampleState() + [
        'nquads_bytes' => 6000000,
        'nquads_sha256' => str_repeat('cd', 32),
        'graphs' => [
            ['graph' => 'research-items', 'triples' => 100000, 'entities' => 3800],
            ['graph' => 'persons', 'triples' => 20000, 'entities' => 2373],
        ],
    ];
    $description = new DatasetDescription(
        new UriScheme(FIXTURE_BASE),
        new IdentityLinks(moduleConfig()['projection']['identity_links']),
        [],
        new DRELinkedData\Dump\GraphMap(moduleConfig()['dump']['graphs'])
    );
    $settings = new DatasetSettings('AMIRA', '', '', null, null);
    $nt = (new NTriplesSerializer())->serialize($description->triples($settings, DumpState::fromArray($state), null, null));
    $void = 'http://rdfs.org/ns/void#';
    $dataset = '<' . FIXTURE_BASE . '/linked-data/void#dataset>';
    $nquads = '<' . FIXTURE_BASE . '/linked-data/void#dump-nquads>';
    assertContainsText($dataset . ' <http://www.w3.org/ns/dcat#distribution> ' . $nquads . ' .', $nt);
    assertContainsText($nquads . ' <http://www.w3.org/ns/dcat#downloadURL> <' . FIXTURE_BASE . '/linked-data/dump.nq.gz> .', $nt);
    assertContainsText($nquads . ' <http://www.w3.org/ns/dcat#mediaType> <http://www.iana.org/assignments/media-types/application/n-quads> .', $nt);
    assertContainsText($nquads . ' <http://www.w3.org/ns/dcat#byteSize> "6000000"^^<http://www.w3.org/2001/XMLSchema#nonNegativeInteger> .', $nt);
    assertContainsText('"' . str_repeat('cd', 32) . '"^^<http://www.w3.org/2001/XMLSchema#hexBinary>', $nt);
    assertNotContainsText($void . 'dataDump> <' . FIXTURE_BASE . '/linked-data/dump.nq.gz>', $nt, 'the copy is not a second part of the dataset');

    $graph = '<' . FIXTURE_BASE . '/linked-data/void#graph-research-items>';
    assertContainsText($dataset . ' <' . $void . 'subset> ' . $graph . ' .', $nt);
    assertContainsText($graph . ' <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <' . $void . 'Dataset> .', $nt);
    assertContainsText($graph . ' <http://purl.org/dc/terms/title> "Research items"@en .', $nt);
    assertContainsText($graph . ' <' . $void . 'triples> "100000"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText($graph . ' <' . $void . 'entities> "3800"^^<http://www.w3.org/2001/XMLSchema#integer> .', $nt);
    assertContainsText('<' . FIXTURE_BASE . '/linked-data/void#graph-persons> <http://purl.org/dc/terms/title> "Persons"@en .', $nt);

    $old = (new NTriplesSerializer())->serialize($description->triples($settings, DumpState::fromArray(sampleState()), null, null));
    assertNotContainsText('dump-nquads', $old, 'a dump made before the N-Quads file advertises none');
    assertNotContainsText('#graph-', $old);
});

test('the summary and the helper offer the N-Quads dump after the N-Triples one', function (): void {
    $dir = tempDirectory('summary-nquads');
    try {
        $store = new DumpStore($dir);
        $summary = new DatasetSummary(
            $store,
            new UriScheme(FIXTURE_BASE),
            new IdentityLinks(moduleConfig()['projection']['identity_links']),
            static fn (): PrefixMap => new PrefixMap(),
            null,
            null,
            new DRELinkedData\Dump\GraphMap(moduleConfig()['dump']['graphs'])
        );
        $settings = new DatasetSettings('AMIRA', '', '', null, null);
        file_put_contents($dir . '/dump.nt.gz', gzencode("<a:b> <a:c> <a:d> .\n"));
        file_put_contents($dir . '/state.json', json_encode(sampleState()));
        assertSameValue(null, $summary->build($settings)['nquads'], 'an older dump has no N-Quads twin');
        assertSameValue(1, count($summary->dataset($settings)['distributions']));

        file_put_contents($dir . '/state.json', json_encode(sampleState() + [
            'nquads_bytes' => 6000000,
            'nquads_sha256' => str_repeat('cd', 32),
            'graphs' => [['graph' => 'places', 'triples' => 3000, 'entities' => 282]],
        ]));
        $nquads = $summary->build($settings)['nquads'];
        assertSameValue(FIXTURE_BASE . '/linked-data/dump.nq.gz', $nquads['url']);
        assertSameValue(6000000, $nquads['bytes']);
        assertSameValue([[
            'graph' => 'places', 'triples' => 3000, 'entities' => 282,
            'uri' => FIXTURE_BASE . '/linked-data/void#graph-places', 'title' => 'Places',
        ]], $nquads['graphs']);
        $distributions = $summary->dataset($settings)['distributions'];
        assertSameValue('N-Triples dump (gzip)', $distributions[0]['label'], 'the first entry is unchanged');
        assertSameValue([
            'label' => 'N-Quads dump (gzip)',
            'url' => FIXTURE_BASE . '/linked-data/dump.nq.gz',
            'type' => 'application/n-quads',
            'encoding' => 'application/gzip',
            'bytes' => 6000000,
        ], $distributions[1]);
    } finally {
        removeDirectory($dir);
    }
});

test('the modelling guide names only configured graphs and declared prefixes', function (): void {
    $graphs = moduleConfig()['dump']['graphs']['list'];
    $named = [];
    foreach (DatasetSummary::MODEL_KINDS as $kind) {
        foreach (explode(', ', $kind['graph']) as $graph) {
            assertTrue(isset($graphs[$graph]), $kind['label'] . ' names an unknown graph: ' . $graph);
            $named[$graph] = true;
        }
    }
    assertSameValue([], array_values(array_diff(array_keys($graphs), array_keys($named), ['other'])), 'every graph but the default is explained');
    $known = array_merge(array_keys(DRELinkedData\Rdf\Vocab::PREFIXES), ['bibo', 'fabio', 'frapo', 'marcrel', 'dre', 'geo']);
    foreach (array_merge(array_column(DatasetSummary::MODEL_KINDS, 'classes'), array_column(DatasetSummary::MODEL_LINKS, 'predicate')) as $terms) {
        preg_match_all('/\b([a-z]+):\w/', $terms, $used);
        foreach ($used[1] as $prefix) {
            assertTrue(in_array($prefix, $known, true), "{$terms} uses an unknown prefix {$prefix}");
        }
    }
    $model = (new DatasetSummary(new DumpStore(sys_get_temp_dir() . '/dre-ld-none'), new UriScheme(FIXTURE_BASE), new IdentityLinks(moduleConfig()['projection']['identity_links']), static fn (): PrefixMap => new PrefixMap()))
        ->build(new DatasetSettings('AMIRA', '', '', null, null))['model'];
    assertSameValue(FIXTURE_BASE . '/linked-data/void#graph-{name}', $model['graphPattern']);
    assertSameValue(DatasetSummary::MODEL_LINKS, $model['links']);
});
