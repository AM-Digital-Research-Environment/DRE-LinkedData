<?php
declare(strict_types=1);

use DRELinkedData\Projection\IdentityLinks;
use DRELinkedData\Projection\ResourceDescription;
use DRELinkedData\Projection\ResourceProjector;
use DRELinkedData\Projection\UriScheme;
use DRELinkedData\Rdf\Format;
use DRELinkedData\Rdf\Serializer\NTriplesSerializer;

/** N-Triples of one projected resource, for line-level assertions. */
function projectedLines(int $id, ?FakeSource $source = null): string
{
    $description = amiraProjector($source)->describeOne($id);
    assertTrue($description !== null, "resource {$id} should be described");
    return (new NTriplesSerializer())->serialize($description->triples);
}

const R = '<' . FIXTURE_BASE . '/resource/';

test('a research item keeps its values and drops Omeka bookkeeping', function (): void {
    $nt = projectedLines(7392);
    assertContainsText(R . '7392> <http://www.w3.org/2000/01/rdf-schema#label> "Volume 8: Yoruba Architecture and Wall Painting" .', $nt);
    assertContainsText(R . '7392> <http://purl.org/dc/terms/title> "Volume 8: Yoruba Architecture and Wall Painting" .', $nt);
    assertContainsText('<http://purl.org/spar/fabio/hasTranslatedTitle> "Volume 8: Yoruba Architecture (translated)"@en .', $nt);
    assertContainsText('<http://am-digital.org/ontology/dre/id> "abg-99-0000" .', $nt);
    assertContainsText('<http://am-digital.org/ontology/dre/collectionUrl> <https://collections.uni-bayreuth.de/example/beier-volume-8> .', $nt);
    assertNotContainsText('omeka.org/s/vocabs/o#', $nt, 'no Omeka internals');
    assertNotContainsText('/api/items/', $nt, 'links use resource URIs, not API URLs');
});

test('an item with no class gets the fallback class; classed items and sets do not', function (): void {
    $type = '<http://www.w3.org/1999/02/22-rdf-syntax-ns#type>';
    assertContainsText(R . '7392> ' . $type . ' <https://schema.org/CreativeWork> .', projectedLines(7392));
    assertNotContainsText('CreativeWork', projectedLines(149));
    assertNotContainsText('CreativeWork', projectedLines(6259));
});

test('an authority file is published as a SKOS concept in the schemes of its item sets', function (): void {
    $nt = projectedLines(2390);
    assertContainsText(R . '2390> <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://www.w3.org/2004/02/skos/core#Concept> .', $nt);
    assertNotContainsText('AuthorityFile', $nt, 'a concept is not a document');
    assertContainsText(R . '2390> <http://www.w3.org/2004/02/skos/core#prefLabel> "Yoruba (African people)" .', $nt);
    assertContainsText(R . '2390> <http://www.w3.org/2004/02/skos/core#inScheme> ' . R . '6260> .', $nt);
    assertNotContainsText('prefLabel', projectedLines(149), 'only concepts get SKOS labels');
});

test('full texts and transcripts are not published', function (): void {
    $nt = projectedLines(7392);
    assertNotContainsText('FULL TEXT', $nt);
    assertNotContainsText('bibo/content', $nt);
});

test('an author list is a real rdf:List in value order, with flat creators', function (): void {
    $nt = projectedLines(7392);
    $rdf = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    $node = static fn (int $n): string => '<' . FIXTURE_BASE . '/resource/7392#authorList-' . $n . '>';
    assertContainsText(R . '7392> <http://purl.org/ontology/bibo/authorList> ' . $node(1) . ' .', $nt);
    assertContainsText($node(1) . ' <' . $rdf . 'first> ' . R . '149> .', $nt);
    assertContainsText($node(1) . ' <' . $rdf . 'rest> ' . $node(2) . ' .', $nt);
    assertContainsText($node(2) . ' <' . $rdf . 'first> "Doe, Jane" .', $nt);
    assertContainsText($node(2) . ' <' . $rdf . 'rest> <' . $rdf . 'nil> .', $nt);
    assertSameValue(1, substr_count($nt, '<http://purl.org/ontology/bibo/authorList>'), 'the list has one head');
    assertContainsText(R . '7392> <http://purl.org/dc/terms/creator> ' . R . '149> .', $nt);
    assertNotContainsText('<http://purl.org/dc/terms/creator> "Doe, Jane"', $nt, 'dcterms:creator wants an agent');
    assertNotContainsText('authorList-3', $nt, 'a hidden author takes no place in the list');
});

test('a DOI is published bare and linked by its resolver IRI', function (): void {
    $description = amiraProjector()->describeOne(7392);
    $nt = projectedLines(7392);
    assertContainsText(R . '7392> <http://purl.org/ontology/bibo/doi> "10.1017/S0021853721000372" .', $nt);
    assertContainsText(R . '7392> <https://schema.org/sameAs> <https://doi.org/10.1017/S0021853721000372> .', $nt);
    assertContainsText('<http://purl.org/ontology/bibo/doi> "10.1086/ahr/110.2.<123>" .', $nt, 'percent-encoding is undone in the literal');
    assertContainsText('<https://schema.org/sameAs> <https://doi.org/10.1086/ahr/110.2.%3C123%3E> .', $nt, 'and restored in the IRI');
    assertNotContainsText('<http://purl.org/ontology/bibo/doi> <', $nt, 'bibo:doi never holds an IRI');
    assertSameValue(2, count(array_filter($description->identityLinks, static fn (array $link): bool => $link['authority'] === 'doi')));
});

test('coordinates are decimals when they are numbers', function (): void {
    $nt = projectedLines(149);
    assertContainsText('<http://www.w3.org/2003/01/geo/wgs84_pos#lat> "49.92885"^^<http://www.w3.org/2001/XMLSchema#decimal> .', $nt);
    assertContainsText('<http://www.w3.org/2003/01/geo/wgs84_pos#lat> "about 50 degrees north" .', $nt);
});

test('duplicate values collapse to one triple', function (): void {
    $nt = projectedLines(7392);
    assertSameValue(1, substr_count($nt, '<http://purl.org/dc/terms/title> "Volume 8: Yoruba Architecture and Wall Painting"'));
});

test('links to visible resources use resource URIs; links to hidden ones vanish', function (): void {
    $nt = projectedLines(7392);
    assertContainsText(R . '7392> <http://purl.org/dc/terms/subject> ' . R . '2390> .', $nt);
    assertContainsText(R . '7392> <http://id.loc.gov/vocabulary/relators/aut> ' . R . '149> .', $nt);
    assertNotContainsText('9999', $nt, 'a private target must not leak, not even as an id');
});

test('excluded terms are never published, even when marked public', function (): void {
    $nt = projectedLines(7392);
    assertNotContainsText('mongoId', $nt);
    assertNotContainsText('65f1c0ffee', $nt);
    assertNotContainsText('dre/security', $nt);
    assertNotContainsText('4702', $nt);
});

test('numeric timestamps keep their precision as XSD types', function (): void {
    $nt = projectedLines(7392);
    $xsd = 'http://www.w3.org/2001/XMLSchema#';
    assertContainsText('"1975"^^<' . $xsd . 'gYear>', $nt);
    assertContainsText('"1975-03"^^<' . $xsd . 'gYearMonth>', $nt);
    assertContainsText('"1975-03-12"^^<' . $xsd . 'date>', $nt);
    assertContainsText('"1975-03-12T10:30:00"^^<' . $xsd . 'dateTime>', $nt);
    assertContainsText('<http://purl.org/dc/terms/created> "1975-13" .', $nt, 'an impossible month stays a plain literal');
    assertContainsText('"42"^^<' . $xsd . 'integer>', $nt);
});

test('language tags are validated and blank literals skipped', function (): void {
    $nt = projectedLines(7392);
    assertContainsText('"Title with an invalid language tag" .', $nt);
    assertNotContainsText('English language', $nt);
    assertNotContainsText('dc/terms/language', $nt);
});

test('a uri value that is not an IRI is published as a literal', function (): void {
    $nt = projectedLines(7392);
    assertContainsText('<http://purl.org/dc/terms/identifier> "Volume 8: Yoruba Architecture" .', $nt);
    assertContainsText('<http://purl.org/dc/terms/identifier> "KG_00001_NachlassUB" .', $nt);
});

test('item-set membership and media use schema.org, apart from dcterms:isPartOf', function (): void {
    $nt = projectedLines(7392);
    assertContainsText(R . '7392> <https://schema.org/isPartOf> ' . R . '6259> .', $nt);
    assertContainsText(R . '7392> <https://schema.org/associatedMedia> ' . R . '8001> .', $nt);
    assertContainsText(R . '7392> <https://schema.org/associatedMedia> ' . R . '8002> .', $nt);
    assertNotContainsText('<http://purl.org/dc/terms/isPartOf> ' . R . '6259>', $nt);
});

test('an item set is typed as a collection', function (): void {
    $nt = projectedLines(6259);
    assertContainsText(R . '6259> <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <http://purl.org/dc/dcmitype/Collection> .', $nt);
    assertContainsText('"Beier estate"', $nt);
});

test('an uploaded file is published by URL, never by its original filename', function (): void {
    $nt = projectedLines(8001);
    assertContainsText(R . '8001> <http://www.w3.org/1999/02/22-rdf-syntax-ns#type> <https://schema.org/MediaObject> .', $nt);
    assertContainsText(R . '8001> <https://schema.org/encodesCreativeWork> ' . R . '7392> .', $nt);
    assertContainsText('<https://schema.org/contentUrl> <' . FIXTURE_BASE . '/files/original/a1b2c3.jpg> .', $nt);
    assertContainsText('<https://schema.org/encodingFormat> "image/jpeg" .', $nt);
    assertNotContainsText('KG_00001_scan_internal', $nt);
    assertNotContainsText('schema.org/url>', $nt);
});

test('a web-ingested media points at its source', function (): void {
    $nt = projectedLines(8002);
    assertContainsText('<https://schema.org/url> <https://www.youtube.com/watch?v=abc123> .', $nt);
    assertNotContainsText('contentUrl', $nt);
});

test('authority identifiers become identity links, by template', function (): void {
    $person = amiraProjector()->describeOne(149);
    assertContainsText(R . '149> <http://www.w3.org/2002/07/owl#sameAs> <https://d-nb.info/gnd/124120881> .', projectedLines(149));
    assertSameValue([['authority' => 'gnd', 'predicate' => 'http://www.w3.org/2002/07/owl#sameAs']], $person->identityLinks);

    $subject = projectedLines(2390);
    assertContainsText(R . '2390> <http://www.w3.org/2004/02/skos/core#exactMatch> <http://id.loc.gov/authorities/subjects/sh85149367> .', $subject);
    assertNotContainsText('sameAs', $subject, 'an authority concept is matched, not identical');
    assertContainsText('<http://purl.org/dc/terms/identifier> "https://www.youtube.com/playlist?list=PLDlHB4qY36WjCq9RIsxLzeckaPB7nQxz9" .', $subject);
    assertContainsText(R . '2390> <http://www.w3.org/2000/01/rdf-schema#seeAlso> <https://www.youtube.com/playlist?list=PLDlHB4qY36WjCq9RIsxLzeckaPB7nQxz9> .', $subject, 'a URI that is no identity stays a link');
    assertSameValue(1, substr_count($subject, 'exactMatch'), 'the YouTube playlist is an identifier, not an identity');
});

test('wikidata page URLs are linked by their entity IRI', function (): void {
    $source = amiraSource();
    $source->valueRows[] = [
        'resource_id' => 149, 'property_id' => 10, 'type' => 'uri', 'lang' => null, 'value' => 'Q707283',
        'uri' => 'https://www.wikidata.org/wiki/Q707283', 'value_resource_id' => null, 'target_visible' => 0,
    ];
    assertContainsText('<http://www.w3.org/2002/07/owl#sameAs> <http://www.wikidata.org/entity/Q707283> .', projectedLines(149, $source));
});

test('a batch asks for its own properties and classes, once', function (): void {
    $source = amiraSource();
    amiraProjector($source)->describe([149, 6259, 7392]);

    assertSameValue(1, count($source->propertyRequests), 'one lookup per batch, not per resource');
    $requested = $source->propertyRequests[0];
    sort($requested);
    assertSameValue([1, 3, 7, 10, 12, 106, 110, 111, 112, 200, 346, 500, 660, 661, 663, 666], $requested, 'exactly the properties the batch uses');
    assertSameValue(1, count($source->classRequests), 'one class lookup per batch');
    $classes = $source->classRequests[0];
    sort($classes);
    assertSameValue([5, 40], $classes, 'the person\'s class and that of the linked subject');

    amiraProjector($source)->describe([]);
    assertSameValue(1, count($source->propertyRequests), 'an empty batch looks nothing up');
});

test('describe() returns visible resources only, keyed by id', function (): void {
    $descriptions = amiraProjector()->describe([7392, 424242, 6259]);
    assertSameValue([6259, 7392], array_keys($descriptions));
    assertSameValue(ResourceDescription::ITEM_SET, $descriptions[6259]->kind);
    assertSameValue('item-set', $descriptions[6259]->siteController());
    assertSameValue(null, amiraProjector()->describeOne(424242));
});

test('a resource document states what it describes, when, and under what licence', function (): void {
    $projector = amiraProjector();
    $triples = $projector->document($projector->describeOne(7392), Format::Turtle, 'https://creativecommons.org/publicdomain/zero/1.0/');
    $nt = (new NTriplesSerializer())->serialize($triples);
    $document = '<' . FIXTURE_BASE . '/resource/7392.ttl>';
    assertContainsText($document . ' <http://xmlns.com/foaf/0.1/primaryTopic> ' . R . '7392> .', $nt);
    assertContainsText($document . ' <http://purl.org/dc/terms/modified> "2026-06-09T05:37:09Z"^^<http://www.w3.org/2001/XMLSchema#dateTime> .', $nt);
    assertContainsText($document . ' <http://purl.org/dc/terms/license> <https://creativecommons.org/publicdomain/zero/1.0/> .', $nt);
    assertContainsText($document . ' <http://rdfs.org/ns/void#inDataset> <' . FIXTURE_BASE . '/linked-data/void#dataset> .', $nt);

    $unlicensed = (new NTriplesSerializer())->serialize($projector->document($projector->describeOne(7392), Format::Turtle));
    assertNotContainsText('license', $unlicensed, 'no licence is claimed when none is configured');
});

test('dcterms:identifier holds literals; the link lives in the identity predicate', function (): void {
    $nt = projectedLines(149);
    $identifier = '<http://purl.org/dc/terms/identifier>';
    assertContainsText(R . '149> ' . $identifier . ' "https://d-nb.info/gnd/124120881" .', $nt, 'the URI, as a string');
    assertContainsText(R . '149> ' . $identifier . ' "GND 124120881" .', $nt, 'and its label, which is not lost');
    assertNotContainsText($identifier . ' <', $nt, 'dcterms:identifier never holds an IRI (its range is rdfs:Literal)');
    assertContainsText(R . '149> <http://www.w3.org/2002/07/owl#sameAs> <https://d-nb.info/gnd/124120881> .', $nt);
    assertNotContainsText('seeAlso', $nt, 'an identity needs no seeAlso');
    assertNotContainsText($identifier . ' <', projectedLines(7392));
    assertNotContainsText($identifier . ' <', projectedLines(2390));
});

test('the label comes from public values only, never from Omeka\'s title column', function (): void {
    $nt = projectedLines(7400);
    assertNotContainsText('Secret working title', $nt, 'resource.title holds the private title value');
    assertNotContainsText('rdf-schema#label', $nt, 'no public title, no label');
    assertNotContainsText('prefLabel', $nt);
});

test('the label follows the template\'s title property, skipping blank values', function (): void {
    $nt = projectedLines(7401);
    assertContainsText(R . '7401> <http://www.w3.org/2000/01/rdf-schema#label> "Template title" .', $nt);
    assertNotContainsText('rdf-schema#label> "Generic title"', $nt);
    assertContainsText('<http://purl.org/dc/terms/title> "Generic title" .', $nt, 'dcterms:title itself is still published');
});

test('every resource is the primary topic of its record page, dated', function (): void {
    $foaf = '<http://xmlns.com/foaf/0.1/isPrimaryTopicOf>';
    $page = static fn (string $path): string => '<' . FIXTURE_BASE . '/s/amira/' . $path . '>';
    assertContainsText(R . '7392> ' . $foaf . ' ' . $page('item/7392') . ' .', projectedLines(7392));
    assertContainsText(R . '6259> ' . $foaf . ' ' . $page('item-set/6259') . ' .', projectedLines(6259));
    assertContainsText(R . '8001> ' . $foaf . ' ' . $page('media/8001') . ' .', projectedLines(8001));
    assertContainsText($page('item/7392') . ' <http://purl.org/dc/terms/modified> "2026-06-09T05:37:09Z"^^<http://www.w3.org/2001/XMLSchema#dateTime> .', projectedLines(7392));
    assertContainsText($page('media/8001') . ' <http://purl.org/dc/terms/modified> "2026-03-26T10:11:06Z"^^<http://www.w3.org/2001/XMLSchema#dateTime> .', projectedLines(8001), 'never modified: the creation date');

    $config = moduleConfig()['projection'];
    $siteless = new ResourceProjector(amiraSource(), new UriScheme(FIXTURE_BASE), new IdentityLinks($config['identity_links']), $config);
    $nt = (new NTriplesSerializer())->serialize($siteless->describeOne(7392)->triples);
    assertNotContainsText('isPrimaryTopicOf', $nt, 'no site, no page');
});

test('an item set that holds concepts is a SKOS concept scheme', function (): void {
    $type = '<http://www.w3.org/1999/02/22-rdf-syntax-ns#type>';
    assertContainsText(R . '6260> ' . $type . ' <http://www.w3.org/2004/02/skos/core#ConceptScheme> .', projectedLines(6260));
    assertContainsText(R . '6260> ' . $type . ' <http://purl.org/dc/dcmitype/Collection> .', projectedLines(6260));
    assertNotContainsText('ConceptScheme', projectedLines(6259), 'a collection of research items is not a scheme');
});

test('impossible calendar dates are not typed; leap days are', function (): void {
    $nt = projectedLines(7400);
    $xsd = 'http://www.w3.org/2001/XMLSchema#';
    assertContainsText('<http://purl.org/dc/terms/created> "2021-02-31" .', $nt);
    assertContainsText('"2024-02-29"^^<' . $xsd . 'date>', $nt);
    assertContainsText('<http://purl.org/dc/terms/created> "2023-02-29T10:00" .', $nt);
    assertSameValue(null, ResourceProjector::literal('numeric:timestamp', '2021-04-31')->datatype);
    assertSameValue($xsd . 'date', ResourceProjector::literal('numeric:timestamp', '2000-02-29')->datatype);
    assertSameValue(null, ResourceProjector::literal('numeric:timestamp', '1900-02-29')->datatype);
});

test('numeric intervals of calendar dates are typed EDTF, keeping their lexical form', function (): void {
    $edtf = 'http://id.loc.gov/datatypes/edtf/EDTF';
    assertContainsText('<http://purl.org/dc/terms/created> "1975-03/1980"^^<' . $edtf . '> .', projectedLines(7400));
    $literal = ResourceProjector::literal('numeric:interval', ' 1975-03-12/1980 ', 'en');
    assertSameValue(['1975-03-12/1980', null, $edtf], [$literal->value, $literal->language, $literal->datatype]);
    assertSameValue($edtf, ResourceProjector::literal('numeric:interval', '1950-01-01/1962-01-01')->datatype);
    // Not EDTF level 0: a time, an impossible date, an open end, a five-digit or negative year.
    foreach (['1975-03-12T10:30/1980', '2021-02-31/2022', '2019/..', '12000/12001', '-0500/-0400', '1975'] as $value) {
        $literal = ResourceProjector::literal('numeric:interval', $value);
        assertSameValue([$value, null], [$literal->value, $literal->datatype], $value);
    }
});

/** A project and a research section with their periods, and a research item with one. */
function periodSource(): FakeSource
{
    $source = labelsSource();
    $source->propertyMap += [
        40 => ['iri' => 'http://purl.org/dc/terms/temporal', 'term' => 'dcterms:temporal'],
    ];
    $source->classMap += [44 => 'http://purl.org/cerif/frapo/ResearchGroup'];
    $source->resourceRows[] = [
        'id' => 153, 'resource_type' => DRELinkedData\Projection\OmekaSource::ITEM, 'title' => 'Arts and Aesthetics',
        'resource_class_id' => 44, 'resource_template_id' => 7, 'title_property_id' => null,
        'created' => '2026-03-26 10:11:06', 'modified' => '2026-06-09 05:37:09',
    ];
    $value = static fn (int $resource, string $type, string $text): array => [
        'resource_id' => $resource, 'property_id' => 40, 'type' => $type, 'lang' => null, 'value' => $text,
        'uri' => null, 'value_resource_id' => null, 'target_visible' => 0, 'target_class_id' => null,
    ];
    array_push(
        $source->valueRows,
        $value(152, 'numeric:interval', '2021-10-01/2023-10'),
        $value(153, 'numeric:interval', '2019/..'),
        $value(7392, 'numeric:interval', '1950/1962'),
        $value(152, 'literal', '2010/2012'),
    );
    return $source;
}

test('a project\'s or a section\'s period also gives comparable start and end dates', function (): void {
    $xsd = 'http://www.w3.org/2001/XMLSchema#';
    $project = projectedLines(152, periodSource());
    assertContainsText(R . '152> <http://purl.org/dc/terms/temporal> "2021-10-01/2023-10"^^<http://id.loc.gov/datatypes/edtf/EDTF> .', $project, 'the interval stays');
    assertContainsText(R . '152> <https://schema.org/startDate> "2021-10-01"^^<' . $xsd . 'date> .', $project);
    assertContainsText(R . '152> <https://schema.org/endDate> "2023-10"^^<' . $xsd . 'gYearMonth> .', $project);
    assertSameValue(1, substr_count($project, '<https://schema.org/startDate>'), 'a plain literal value gives no bounds');
    $section = projectedLines(153, periodSource());
    assertContainsText(R . '153> <https://schema.org/startDate> "2019"^^<' . $xsd . 'gYear> .', $section);
    assertNotContainsText('endDate', $section, 'an open end is left out');
    assertNotContainsText('startDate', projectedLines(7392, periodSource()), 'a research item keeps its interval whole');
});

/**
 * The fixture plus what the role and class rules need: an organisation, a
 * place and a Type of Resource record, and research item 7392 linking them
 * through MARC relators and dcterms:type.
 */
function rolesSource(): FakeSource
{
    $source = amiraSource();
    $source->propertyMap += [
        8 => ['iri' => 'http://purl.org/dc/terms/type', 'term' => 'dcterms:type'],
        501 => ['iri' => 'http://id.loc.gov/vocabulary/relators/spn', 'term' => 'marcrel:spn'],
        502 => ['iri' => 'http://id.loc.gov/vocabulary/relators/pup', 'term' => 'marcrel:pup'],
        503 => ['iri' => 'http://id.loc.gov/vocabulary/relators/ctb', 'term' => 'marcrel:ctb'],
        504 => ['iri' => 'http://id.loc.gov/vocabulary/relators/ivr', 'term' => 'marcrel:ivr'],
    ];
    $source->classMap += [
        42 => 'http://xmlns.com/foaf/0.1/Organization',
        43 => 'http://purl.org/dc/terms/Location',
    ];
    $row = static fn (int $id, int $template, int $class, string $title): array => [
        'id' => $id, 'resource_type' => DRELinkedData\Projection\OmekaSource::ITEM, 'title' => $title,
        'resource_class_id' => $class, 'resource_template_id' => $template, 'title_property_id' => null,
        'created' => '2026-03-26 10:11:06', 'modified' => '2026-06-09 05:37:09',
    ];
    array_push(
        $source->resourceRows,
        $row(150, 2, 42, 'Iwalewahaus'),
        $row(151, 3, 43, 'Oshogbo'),
        $row(8, 6, 5, 'Text'),
    );
    $link = static fn (int $property, int $target, int $visible, ?int $class): array => [
        'resource_id' => 7392, 'property_id' => $property, 'type' => 'resource:item', 'lang' => null,
        'value' => null, 'uri' => null, 'value_resource_id' => $target, 'target_visible' => $visible,
        'target_class_id' => $class,
    ];
    array_push(
        $source->valueRows,
        $link(8, 8, 1, 5),          // Type of Resource: Text
        $link(501, 150, 1, 42),     // sponsor: an organisation
        $link(502, 151, 1, 43),     // place of publication: not an agent
        $link(503, 149, 1, 40),     // contributor: the author again
        $link(504, 149, 1, 40),     // interviewer: an RDA creator role
        $link(503, 9998, 0, 40),    // contributor hidden from the public
    );
    return $source;
}

test('a role link to a person or organisation is also a generic creator or contributor', function (): void {
    $nt = projectedLines(7392, rolesSource());
    $creator = '<http://purl.org/dc/terms/creator>';
    $contributor = '<http://purl.org/dc/terms/contributor>';
    assertContainsText(R . '7392> <http://id.loc.gov/vocabulary/relators/spn> ' . R . '150> .', $nt, 'the role itself stays');
    assertContainsText(R . '7392> ' . $contributor . ' ' . R . '150> .', $nt, 'a sponsor is a contributor');
    assertContainsText(R . '7392> ' . $contributor . ' ' . R . '149> .', $nt, 'marcrel:ctb is a contributor');
    assertContainsText(R . '7392> ' . $creator . ' ' . R . '149> .', $nt);
    assertSameValue(1, substr_count($nt, R . '7392> ' . $creator . ' ' . R . '149> .'), 'author list, marcrel:aut and marcrel:ivr state one creator triple');
    assertNotContainsText($contributor . ' ' . R . '151>', $nt, 'a place is not an agent');
    assertNotContainsText($creator . ' ' . R . '151>', $nt);
    assertNotContainsText('9998', $nt, 'a hidden agent stays out entirely');
});

test('a role link is generalised only from a role vocabulary', function (): void {
    $config = moduleConfig()['projection'];
    $config['agent_roles']['property_namespaces'] = [];
    $projector = new ResourceProjector(rolesSource(), fixtureUris(), new IdentityLinks($config['identity_links']), $config);
    $nt = (new NTriplesSerializer())->serialize($projector->describeOne(7392)->triples);
    assertNotContainsText('<http://purl.org/dc/terms/contributor>', $nt);
    assertSameValue(1, substr_count($nt, '<http://purl.org/dc/terms/creator>'), 'only the author list\'s creator remains');
});

test('a research item is a dre:ResearchItem with the DCMI Type of its Type of Resource', function (): void {
    $type = '<http://www.w3.org/1999/02/22-rdf-syntax-ns#type>';
    $nt = projectedLines(7392, rolesSource());
    assertContainsText(R . '7392> ' . $type . ' <https://schema.org/CreativeWork> .', $nt, 'the fallback class stays');
    assertContainsText(R . '7392> ' . $type . ' <https://data.africamultiple.uni-bayreuth.de/ontology/dre#ResearchItem> .', $nt);
    assertContainsText(R . '7392> ' . $type . ' <http://purl.org/dc/dcmitype/Text> .', $nt);
    assertContainsText(R . '7392> <http://purl.org/dc/terms/type> ' . R . '8> .', $nt, 'the link itself stays');
    assertNotContainsText('dcmitype/Text', projectedLines(7392), 'no type value, no DCMI Type');
    assertNotContainsText('ResearchItem', projectedLines(7401), 'other templates are not research items');
    assertNotContainsText('ResearchItem', projectedLines(149, rolesSource()));
});

test('a hidden Type of Resource gives no class', function (): void {
    $source = rolesSource();
    foreach ($source->valueRows as $i => $row) {
        if ($row['resource_id'] === 7392 && $row['property_id'] === 8) {
            $source->valueRows[$i]['target_visible'] = 0;
        }
    }
    assertNotContainsText('dcmitype/Text', projectedLines(7392, $source));
});

/**
 * Labels and affiliations: a person affiliated to an organisation and to a
 * project, an organisation, a project, and a language concept with its ISO
 * code and a French alternative, a URI alternative and a blank one.
 */
function labelsSource(): FakeSource
{
    $source = rolesSource();
    $source->propertyMap += [
        30 => ['iri' => 'http://purl.org/dc/terms/alternative', 'term' => 'dcterms:alternative'],
    ];
    $row = static fn (int $id, int $template, int $class, string $title): array => [
        'id' => $id, 'resource_type' => DRELinkedData\Projection\OmekaSource::ITEM, 'title' => $title,
        'resource_class_id' => $class, 'resource_template_id' => $template, 'title_property_id' => null,
        'created' => '2026-03-26 10:11:06', 'modified' => '2026-06-09 05:37:09',
    ];
    array_push($source->resourceRows, $row(152, 5, 41, 'Taiwo Shango'), $row(2391, 6, 5, 'Yoruba'));
    $value = static fn (int $resource, int $property, ?string $text, ?int $link = null, ?int $class = null, ?string $lang = null, ?string $uri = null): array => [
        'resource_id' => $resource, 'property_id' => $property, 'type' => $link !== null ? 'resource:item' : ($uri !== null ? 'uri' : 'literal'),
        'lang' => $lang, 'value' => $text, 'uri' => $uri, 'value_resource_id' => $link,
        'target_visible' => $link !== null ? 1 : 0, 'target_class_id' => $class,
    ];
    array_push(
        $source->valueRows,
        $value(149, 33, null, 150, 42),            // person → organisation: an affiliation
        $value(149, 33, null, 152, 41),            // person → project: not one
        $value(150, 1, 'Iwalewahaus'),
        $value(152, 1, 'Taiwo Shango'),
        $value(2391, 1, 'Yoruba'),
        $value(2391, 30, 'yor'),
        $value(2391, 30, 'Yorouba', null, null, 'fr'),
        $value(2391, 30, 'ISO 639-3', null, null, null, 'https://iso639-3.sil.org/code/yor'),
        $value(2391, 30, '  '),
        $value(7392, 30, 'Beier, volume 8'),       // not a concept: no altLabel
    );
    return $source;
}

test('agents and projects are named with foaf:name; other records are not', function (): void {
    $name = '<http://xmlns.com/foaf/0.1/name>';
    assertContainsText(R . '149> ' . $name . ' "Ulli Beier" .', projectedLines(149, labelsSource()));
    assertContainsText(R . '150> ' . $name . ' "Iwalewahaus" .', projectedLines(150, labelsSource()));
    assertContainsText(R . '152> ' . $name . ' "Taiwo Shango" .', projectedLines(152, labelsSource()));
    assertNotContainsText($name, projectedLines(7392, labelsSource()), 'a research item is not named');
    assertNotContainsText($name, projectedLines(2391, labelsSource()), 'a concept is not named');
    assertNotContainsText($name, projectedLines(151, labelsSource()), 'a place is not named');
});

test('a concept\'s literal alternative titles are its skos:altLabels', function (): void {
    $nt = projectedLines(2391, labelsSource());
    $alt = '<http://www.w3.org/2004/02/skos/core#altLabel>';
    assertContainsText(R . '2391> ' . $alt . ' "yor" .', $nt);
    assertContainsText(R . '2391> ' . $alt . ' "Yorouba"@fr .', $nt);
    assertContainsText(R . '2391> <http://purl.org/dc/terms/alternative> "yor" .', $nt, 'the alternative title stays');
    assertSameValue(2, substr_count($nt, $alt), 'not the URI, not the blank value');
    assertNotContainsText($alt, projectedLines(7392, labelsSource()), 'only concepts get alternative labels');
});

test('a person\'s link to an organisation is also org:memberOf', function (): void {
    $nt = projectedLines(149, labelsSource());
    $memberOf = '<http://www.w3.org/ns/org#memberOf>';
    assertContainsText(R . '149> <http://purl.org/dc/terms/isPartOf> ' . R . '150> .', $nt, 'the link itself stays');
    assertContainsText(R . '149> ' . $memberOf . ' ' . R . '150> .', $nt);
    assertNotContainsText($memberOf . ' ' . R . '152>', $nt, 'a project is not an organisation');
    assertNotContainsText($memberOf, projectedLines(7392, labelsSource()), 'a research item is not a member');
});

test('a media with thumbnails states its medium thumbnail; one without states none', function (): void {
    $scan = projectedLines(8001);
    assertContainsText(R . '8001> <https://schema.org/thumbnailUrl> <' . FIXTURE_BASE . '/files/medium/a1b2c3.jpg> .', $scan);
    assertNotContainsText('thumbnailUrl', projectedLines(8002), 'the YouTube media has no stored thumbnail');
});
