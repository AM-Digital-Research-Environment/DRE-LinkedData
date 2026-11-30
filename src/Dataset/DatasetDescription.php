<?php
declare(strict_types=1);

namespace DRELinkedData\Dataset;

use DRELinkedData\Dump\DumpState;
use DRELinkedData\Dump\GraphMap;
use DRELinkedData\Projection\IdentityLinks;
use DRELinkedData\Projection\UriScheme;
use DRELinkedData\Rdf\Format;
use DRELinkedData\Rdf\Iri;
use DRELinkedData\Rdf\Literal;
use DRELinkedData\Rdf\Triple;
use DRELinkedData\Rdf\Vocab;
use DRELinkedData\Settings\DatasetSettings;

/**
 * The VoID + DCAT description served at /linked-data/void.
 *
 * VoID is what Linked Data tooling reads (URI space, dump, vocabularies,
 * linksets to other datasets); DCAT is what data catalogues harvest (title,
 * publisher, licence, a distribution with media type and size). Both describe
 * the same dataset node, so one document serves both audiences.
 *
 * Title, description and keywords are tagged `@en`: the editorial settings
 * are written in English. A contact point (a vCard with the configured email)
 * is stated only when an address is configured; dcterms:issued is the first
 * dump ever published, and the distribution carries its SHA-256 as an
 * spdx:Checksum, as DCAT 3 recommends. A configured SPARQL endpoint is stated
 * twice over: void:sparqlEndpoint for Linked Data tools, and a dcat:DataService
 * serving the dataset for catalogues.
 *
 * The N-Quads dump is a second dcat:Distribution, and each of its named
 * graphs a void:subset of the dataset whose node is the graph's own name, with
 * its title and figures. void:dataDump names only the N-Triples file: VoID
 * reads several dumps as parts of one dataset, and these two are copies.
 *
 * The document itself is a void:DatasetDescription with its own licence (CC0
 * by default: a description is meant to be copied into catalogues). DCAT-AP's
 * language, theme, accrual periodicity and spatial coverage are stated from
 * optional configuration (`dataset.languages`, `themes`,
 * `accrual_periodicity`, `spatial`), each an IRI, and left out when unset.
 * Each class the dump uses is a void:classPartition with its count.
 *
 * The figures come from the last dump run's state, so they describe exactly
 * the file a client will download. Before the first run the description still
 * says what the dataset is and where its resources live, just without counts
 * or a distribution.
 */
final class DatasetDescription
{
    private const SPARQL_PROTOCOL = 'https://www.w3.org/TR/sparql11-protocol/';

    private const CC0 = 'https://creativecommons.org/publicdomain/zero/1.0/';

    /**
     * DCAT-AP properties of the dataset, from the configuration key named.
     * Each takes absolute IRIs only: EU vocabulary IRIs for language, theme
     * and frequency, a place (GeoNames, Wikidata) for spatial coverage.
     */
    private const PROFILE = [
        'languages' => [Vocab::DCTERMS, 'language'],
        'themes' => [Vocab::DCAT, 'theme'],
        'accrual_periodicity' => [Vocab::DCTERMS, 'accrualPeriodicity'],
        'spatial' => [Vocab::DCTERMS, 'spatial'],
    ];

    /**
     * @param string[] $keywords dcat:keyword values
     * @param array<string,mixed> $profile the rest of the 'dataset' config block:
     *        the PROFILE keys and `description_licence`
     */
    public function __construct(
        private readonly UriScheme $uris,
        private readonly IdentityLinks $identityLinks,
        private readonly array $keywords = [],
        private readonly ?GraphMap $graphs = null,
        private readonly array $profile = [],
    ) {
    }

    /**
     * @param DumpState|null $state the published dump's state, null before the first run
     * @param Format|null $format the document's own format, or null when it
     *                            was served at the negotiated, extension-less URL
     * @param string|null $landingPage the page carrying the Linked open data
     *                                 block ({@see LandingPage}); the homepage
     *                                 stands in when there is none
     * @return Triple[]
     */
    public function triples(DatasetSettings $settings, ?DumpState $state, ?string $homepage, ?Format $format, ?string $landingPage = null): array
    {
        $triples = [];
        $add = static function (Iri $subject, string $namespace, string $local, Iri|Literal $object) use (&$triples): void {
            $triples[] = new Triple($subject, Vocab::iri($namespace, $local), $object);
        };
        $dataset = $this->uris->dataset();
        $integer = static fn (int $value): Literal => new Literal((string) $value, null, Vocab::XSD . 'integer');

        // The description as a document: what it describes, and under what
        // terms it may be reused (VoID §6.1). Its served format is a copy.
        $document = new Iri($this->uris->voidDocument());
        $add($document, Vocab::RDF, 'type', Vocab::iri(Vocab::VOID, 'DatasetDescription'));
        $add($document, Vocab::FOAF, 'primaryTopic', $dataset);
        $descriptionLicence = (string) ($this->profile['description_licence'] ?? self::CC0);
        if (Iri::isAbsolute($descriptionLicence)) {
            $add($document, Vocab::DCTERMS, 'license', new Iri($descriptionLicence));
        }
        if ($format !== null) {
            $add(new Iri($this->uris->voidDocument($format)), Vocab::FOAF, 'primaryTopic', $dataset);
        }

        $add($dataset, Vocab::RDF, 'type', Vocab::iri(Vocab::VOID, 'Dataset'));
        $add($dataset, Vocab::RDF, 'type', Vocab::iri(Vocab::DCAT, 'Dataset'));
        if ($settings->title !== '') {
            $add($dataset, Vocab::DCTERMS, 'title', new Literal($settings->title, 'en'));
        }
        if ($settings->description !== '') {
            $add($dataset, Vocab::DCTERMS, 'description', new Literal($settings->description, 'en'));
        }
        foreach ($this->keywords as $keyword) {
            if (is_string($keyword) && trim($keyword) !== '') {
                $add($dataset, Vocab::DCAT, 'keyword', new Literal(trim($keyword), 'en'));
            }
        }
        if ($settings->contactEmail !== null) {
            $contact = $this->uris->contactPoint();
            $add($dataset, Vocab::DCAT, 'contactPoint', $contact);
            $add($contact, Vocab::RDF, 'type', Vocab::iri(Vocab::VCARD, 'Kind'));
            if ($settings->publisherName !== '') {
                $add($contact, Vocab::VCARD, 'fn', new Literal($settings->publisherName));
            }
            $add($contact, Vocab::VCARD, 'hasEmail', new Iri('mailto:' . $settings->contactEmail));
        }

        // dcterms:publisher wants an agent, not a string: a configured IRI, or
        // a minted one when only a name is known.
        $publisher = $settings->publisherUri !== null
            ? new Iri($settings->publisherUri)
            : ($settings->publisherName !== '' ? new Iri($this->uris->voidDocument() . '#publisher') : null);
        if ($publisher !== null) {
            $add($dataset, Vocab::DCTERMS, 'publisher', $publisher);
            $add($publisher, Vocab::RDF, 'type', Vocab::iri(Vocab::FOAF, 'Agent'));
            if ($settings->publisherName !== '') {
                $add($publisher, Vocab::FOAF, 'name', new Literal($settings->publisherName));
            }
        }
        if ($settings->licence !== null) {
            $add($dataset, Vocab::DCTERMS, 'license', new Iri($settings->licence));
        }
        foreach (self::PROFILE as $key => [$namespace, $local]) {
            foreach ((array) ($this->profile[$key] ?? []) as $value) {
                if (is_string($value) && Iri::isAbsolute(trim($value))) {
                    $add($dataset, $namespace, $local, new Iri(trim($value)));
                }
            }
        }
        if ($homepage !== null && $homepage !== '') {
            $add($dataset, Vocab::FOAF, 'homepage', new Iri($homepage));
        }
        // The dataset's own page, where its figures, dump and URIs are
        // explained, is what a catalogue should link to, not the site's home.
        $landing = $landingPage !== null && $landingPage !== '' ? $landingPage : $homepage;
        if ($landing !== null && $landing !== '') {
            $add($dataset, Vocab::DCAT, 'landingPage', new Iri($landing));
        }

        $add($dataset, Vocab::VOID, 'uriSpace', new Literal($this->uris->resourceSpace()));
        foreach (Format::cases() as $served) {
            $add($dataset, Vocab::VOID, 'feature', new Iri($served->formatIri()));
        }

        // The endpoint runs outside the module, so it is stated only when one
        // is configured, and then whether or not a dump has been made yet.
        if ($settings->sparqlEndpoint !== null) {
            $endpoint = new Iri($settings->sparqlEndpoint);
            $add($dataset, Vocab::VOID, 'sparqlEndpoint', $endpoint);
            $service = $this->uris->sparqlService();
            $add($service, Vocab::RDF, 'type', Vocab::iri(Vocab::DCAT, 'DataService'));
            $add($service, Vocab::DCTERMS, 'title', new Literal('SPARQL endpoint', 'en'));
            $add($service, Vocab::DCAT, 'endpointURL', $endpoint);
            $add($service, Vocab::DCTERMS, 'conformsTo', new Iri(self::SPARQL_PROTOCOL));
            $add($service, Vocab::DCAT, 'servesDataset', $dataset);
        }

        if ($state === null) {
            return $triples;
        }

        $modified = Literal::dateTime($state->generatedAt);
        $issued = Literal::dateTime($state->firstGeneratedAt);
        if ($issued !== null) {
            $add($dataset, Vocab::DCTERMS, 'issued', $issued);
        }
        if ($modified !== null) {
            $add($dataset, Vocab::DCTERMS, 'modified', $modified);
            // The description is rewritten with the figures it carries.
            $add($document, Vocab::DCTERMS, 'modified', $modified);
        }
        $add($dataset, Vocab::VOID, 'triples', $integer($state->triples));
        $add($dataset, Vocab::VOID, 'entities', $integer($state->entities()));
        $add($dataset, Vocab::VOID, 'dataDump', new Iri($this->uris->dump()));
        foreach ($state->vocabularies as $namespace) {
            if (Iri::isAbsolute($namespace)) {
                $add($dataset, Vocab::VOID, 'vocabulary', new Iri($namespace));
            }
        }
        if ($state->exampleResource !== null) {
            $add($dataset, Vocab::VOID, 'exampleResource', $this->uris->resource($state->exampleResource));
        }

        $distribution = $this->uris->distribution();
        $add($dataset, Vocab::DCAT, 'distribution', $distribution);
        $add($distribution, Vocab::RDF, 'type', Vocab::iri(Vocab::DCAT, 'Distribution'));
        $add($distribution, Vocab::DCTERMS, 'title', new Literal('N-Triples dump (gzip)', 'en'));
        $add($distribution, Vocab::DCAT, 'accessURL', new Iri($this->uris->dump()));
        $add($distribution, Vocab::DCAT, 'downloadURL', new Iri($this->uris->dump()));
        $add($distribution, Vocab::DCAT, 'mediaType', new Iri(Vocab::IANA_MEDIA . Format::NTriples->mediaType()));
        $add($distribution, Vocab::DCAT, 'compressFormat', new Iri(Vocab::IANA_MEDIA . 'application/gzip'));
        if ($state->bytes !== null) {
            $add($distribution, Vocab::DCAT, 'byteSize', new Literal((string) $state->bytes, null, Vocab::XSD . 'nonNegativeInteger'));
        }
        $sha256 = strtolower((string) $state->sha256);
        if (preg_match('~^[0-9a-f]{64}$~', $sha256)) {
            $checksum = $this->uris->distributionChecksum();
            $add($distribution, Vocab::SPDX, 'checksum', $checksum);
            $add($checksum, Vocab::RDF, 'type', Vocab::iri(Vocab::SPDX, 'Checksum'));
            $add($checksum, Vocab::SPDX, 'algorithm', Vocab::iri(Vocab::SPDX, 'checksumAlgorithm_sha256'));
            $add($checksum, Vocab::SPDX, 'checksumValue', new Literal($sha256, null, Vocab::XSD . 'hexBinary'));
        }
        if ($modified !== null) {
            $add($distribution, Vocab::DCTERMS, 'modified', $modified);
        }
        if ($settings->licence !== null) {
            $add($distribution, Vocab::DCTERMS, 'license', new Iri($settings->licence));
        }

        if ($state->nquadsSha256 !== null) {
            $nquads = $this->uris->nquadsDistribution();
            $add($dataset, Vocab::DCAT, 'distribution', $nquads);
            $add($nquads, Vocab::RDF, 'type', Vocab::iri(Vocab::DCAT, 'Distribution'));
            $add($nquads, Vocab::DCTERMS, 'title', new Literal('N-Quads dump (gzip), one named graph per kind of record', 'en'));
            $add($nquads, Vocab::DCAT, 'accessURL', new Iri($this->uris->dumpNquads()));
            $add($nquads, Vocab::DCAT, 'downloadURL', new Iri($this->uris->dumpNquads()));
            $add($nquads, Vocab::DCAT, 'mediaType', new Iri(Vocab::IANA_MEDIA . 'application/n-quads'));
            $add($nquads, Vocab::DCAT, 'compressFormat', new Iri(Vocab::IANA_MEDIA . 'application/gzip'));
            if ($state->nquadsBytes !== null) {
                $add($nquads, Vocab::DCAT, 'byteSize', new Literal((string) $state->nquadsBytes, null, Vocab::XSD . 'nonNegativeInteger'));
            }
            $nquadsSha = strtolower($state->nquadsSha256);
            if (preg_match('~^[0-9a-f]{64}$~', $nquadsSha)) {
                $checksum = $this->uris->nquadsChecksum();
                $add($nquads, Vocab::SPDX, 'checksum', $checksum);
                $add($checksum, Vocab::RDF, 'type', Vocab::iri(Vocab::SPDX, 'Checksum'));
                $add($checksum, Vocab::SPDX, 'algorithm', Vocab::iri(Vocab::SPDX, 'checksumAlgorithm_sha256'));
                $add($checksum, Vocab::SPDX, 'checksumValue', new Literal($nquadsSha, null, Vocab::XSD . 'hexBinary'));
            }
            if ($modified !== null) {
                $add($nquads, Vocab::DCTERMS, 'modified', $modified);
            }
            if ($settings->licence !== null) {
                $add($nquads, Vocab::DCTERMS, 'license', new Iri($settings->licence));
            }
        }

        // Each named graph is a subset; its node is the graph name itself.
        $titles = $this->graphs?->titles() ?? [];
        foreach ($state->graphs as $graph) {
            $node = $this->uris->graph($graph['graph']);
            $add($dataset, Vocab::VOID, 'subset', $node);
            $add($node, Vocab::RDF, 'type', Vocab::iri(Vocab::VOID, 'Dataset'));
            $add($node, Vocab::DCTERMS, 'title', new Literal($titles[$graph['graph']] ?? $graph['graph'], 'en'));
            $add($node, Vocab::VOID, 'triples', $integer($graph['triples']));
            $add($node, Vocab::VOID, 'entities', $integer($graph['entities']));
        }

        // One partition per class, named by its local name, which a second
        // class of the same name disambiguates with a short hash of its IRI.
        $names = [];
        foreach ($state->classes as $class) {
            if (!Iri::isAbsolute($class['class'])) {
                continue;
            }
            $name = (string) preg_replace('~^.*[/#]~', '', $class['class']);
            $name = $name !== '' ? $name : 'class';
            if (isset($names[$name])) {
                $name .= '-' . substr(sha1($class['class']), 0, 8);
            }
            $names[$name] = true;
            $node = $this->uris->classPartition($name);
            $add($dataset, Vocab::VOID, 'classPartition', $node);
            $add($node, Vocab::VOID, 'class', new Iri($class['class']));
            $add($node, Vocab::VOID, 'entities', $integer($class['entities']));
        }

        // A linkset's objectsTarget is a dataset, not a website: each authority
        // gets one void:Dataset node, described by its homepage and URI space.
        $authorities = $this->identityLinks->authorities();
        $targets = [];
        foreach ($state->linksets as $linkset) {
            $authority = $linkset['authority'];
            $predicate = $linkset['predicate'];
            if ($authority === '' || !Iri::isAbsolute($predicate)) {
                continue;
            }
            $node = $this->uris->linkset($authority, $predicate);
            $add($dataset, Vocab::VOID, 'subset', $node);
            $add($node, Vocab::RDF, 'type', Vocab::iri(Vocab::VOID, 'Linkset'));
            $add($node, Vocab::VOID, 'subjectsTarget', $dataset);
            if (isset($authorities[$authority])) {
                $target = $this->uris->linkTarget($authority);
                $add($node, Vocab::VOID, 'objectsTarget', $target);
                $targets[$authority] = $target;
            }
            $add($node, Vocab::VOID, 'linkPredicate', new Iri($predicate));
            $add($node, Vocab::VOID, 'triples', $integer($linkset['triples']));
        }
        foreach ($targets as $authority => $target) {
            $definition = $authorities[$authority];
            $add($target, Vocab::RDF, 'type', Vocab::iri(Vocab::VOID, 'Dataset'));
            if (($definition['label'] ?? '') !== '') {
                $add($target, Vocab::DCTERMS, 'title', new Literal((string) $definition['label']));
            }
            if (Iri::isAbsolute((string) ($definition['dataset'] ?? ''))) {
                $add($target, Vocab::FOAF, 'homepage', new Iri((string) $definition['dataset']));
            }
            if (Iri::isAbsolute((string) ($definition['uri_space'] ?? ''))) {
                $add($target, Vocab::VOID, 'uriSpace', new Literal((string) $definition['uri_space']));
            }
        }

        return $triples;
    }
}
