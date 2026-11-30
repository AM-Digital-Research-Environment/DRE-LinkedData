<?php
declare(strict_types=1);

namespace DRELinkedData\Projection;

use DRELinkedData\Rdf\Format;
use DRELinkedData\Rdf\Iri;
use DRELinkedData\Rdf\Literal;
use DRELinkedData\Rdf\Triple;
use DRELinkedData\Rdf\TripleSet;
use DRELinkedData\Rdf\Vocab;

/**
 * Projects Omeka resources into clean RDF.
 *
 * What a consumer gets, compared with Omeka's own `?format=turtle`:
 *
 *   • Subjects and links use the module's {@see UriScheme}, not `/api/items/{id}`.
 *   • Omeka bookkeeping (o:owner, o:resource_template, o:is_public, …) is gone;
 *     the resource class, the title as rdfs:label and the property values remain.
 *     The label is the first *public* value of the title property (the
 *     template's, else dcterms:title), never Omeka's resource.title column,
 *     which is filled from the first title value even when it is private.
 *   • Each resource is foaf:isPrimaryTopicOf its record page on the default
 *     site, and that page is dcterms:modified when the record last changed.
 *   • Literals carry their language tag, and Numeric Data Types values become
 *     xsd:gYear / gYearMonth / date / dateTime / integer / duration (only when
 *     they are real calendar values: 2021-02-31 stays a plain literal).
 *     Intervals (`1975-03/1980`) have no XSD type: they are typed EDTF, and
 *     on a project or a research section the period also gives
 *     schema:startDate / schema:endDate, which a query can compare.
 *   • Authority identifiers also yield owl:sameAs / skos:exactMatch links
 *     ({@see IdentityLinks}); a DOI is published bare, as bibo:doi expects,
 *     with a schema:sameAs link to its https://doi.org/ IRI. Properties whose
 *     range is a literal (dcterms:identifier) state a URI value as a string,
 *     plus its label when it has one; a URI that is not an authority
 *     identity is kept as a link with rdfs:seeAlso.
 *   • Resource classes can be replaced (fabio:AuthorityFile → skos:Concept);
 *     a concept gets skos:prefLabel, skos:altLabel from its alternative
 *     titles and skos:inScheme its item sets, which are typed
 *     skos:ConceptScheme, and an item with no class at all gets a fallback
 *     (schema:CreativeWork).
 *   • Agents and projects are also foaf:name; a person's link to an
 *     organisation is also org:memberOf (configured as derived links).
 *   • Items on a configured template get its classes (research items:
 *     dre:ResearchItem), and a finer class from a linked value where one is
 *     mapped (their Type of Resource → a DCMI Type).
 *   • List properties (bibo:authorList, bibo:editorList) become real rdf:Lists
 *     on hash IRIs, in Omeka's value order, plus a flat dcterms:creator /
 *     dcterms:contributor for each linked member.
 *   • A role property (the MARC relators) linking a person or organisation is
 *     also stated as dcterms:creator (the RDA creator roles) or
 *     dcterms:contributor (every other role), never twice.
 *   • Coordinates are xsd:decimal.
 *   • Item-set membership is schema:isPartOf, kept apart from dcterms:isPartOf,
 *     which the sync already uses for "parent project".
 *   • Items point at their media with schema:associatedMedia; a media states
 *     the work it encodes, its file URL and its media type.
 *
 * Visibility is enforced by {@see OmekaSource}; this class only ever sees
 * public resources and public values. Value annotations are not projected.
 */
final class ResourceProjector
{
    /**
     * Ingesters whose `source` is a public web address. An upload's source is
     * the original file name and a sideload's a server path; neither is published.
     */
    private const URL_SOURCE_INGESTERS = ['url', 'youtube', 'iiif', 'iiif_presentation', 'oembed'];

    /** @var array<string,true> */
    private readonly array $excludedTerms;

    /** @var array<string,string[]> kind => class IRIs */
    private readonly array $kindClasses;

    /** @var string[] */
    private readonly array $itemFallbackClasses;

    /** @var array<string,string> class IRI => published class IRI */
    private readonly array $classReplacements;

    /** @var array<string,string> list property term => flat predicate IRI */
    private readonly array $listProperties;

    /** @var array<string,true> */
    private readonly array $decimalProperties;

    /** @var array<string,true> terms whose range is a literal */
    private readonly array $literalProperties;

    /** @var string[] class IRIs published as skos:Concept */
    private readonly array $conceptClasses;

    /** @var array<int,string[]> template id => class IRIs */
    private readonly array $templateClasses;

    /** @var array{property:string,templates:array<int,true>,classes:array<int,string>} */
    private readonly array $typeClasses;

    /** @var string[] namespaces whose properties are agent roles */
    private readonly array $roleNamespaces;

    /** @var array<string,true> class IRIs of agents */
    private readonly array $agentClasses;

    /** @var array<string,true> role property IRIs that make a creator */
    private readonly array $creatorRoles;

    private readonly ?Iri $creatorPredicate;

    private readonly ?Iri $contributorPredicate;

    /** @var array<string,true> class IRIs whose resources get foaf:name */
    private readonly array $nameClasses;

    /** @var array<string,true> terms whose literals are a concept's skos:altLabel */
    private readonly array $conceptAltLabels;

    /** @var array<string,list<array{subject:array<string,true>,target:array<string,true>,predicate:Iri}>> by term */
    private readonly array $derivedLinks;

    /** @var array{properties:array<string,true>,classes:array<string,true>,start:?Iri,end:?Iri} */
    private readonly array $intervalBounds;

    /**
     * @param array<string,mixed> $config the 'projection' config block
     */
    public function __construct(
        private readonly OmekaSource $source,
        private readonly UriScheme $uris,
        private readonly IdentityLinks $identityLinks,
        array $config,
    ) {
        $this->excludedTerms = array_fill_keys((array) ($config['excluded_terms'] ?? []), true);
        $this->kindClasses = [
            ResourceDescription::ITEM_SET => array_values((array) ($config['item_set_classes'] ?? [])),
            ResourceDescription::MEDIA => array_values((array) ($config['media_classes'] ?? [])),
        ];
        $this->itemFallbackClasses = array_values((array) ($config['item_fallback_classes'] ?? []));
        $this->classReplacements = (array) ($config['class_replacements'] ?? []);
        $this->listProperties = (array) ($config['list_properties'] ?? []);
        $this->decimalProperties = array_fill_keys((array) ($config['decimal_properties'] ?? []), true);
        $this->literalProperties = array_fill_keys((array) ($config['literal_properties'] ?? []), true);
        $this->templateClasses = array_map(
            static fn ($classes): array => array_values(array_map('strval', (array) $classes)),
            (array) ($config['template_classes'] ?? [])
        );
        $typeClasses = (array) ($config['type_classes'] ?? []);
        $this->typeClasses = [
            'property' => (string) ($typeClasses['property'] ?? ''),
            'templates' => array_fill_keys(array_map('intval', (array) ($typeClasses['templates'] ?? [])), true),
            'classes' => array_map('strval', (array) ($typeClasses['classes'] ?? [])),
        ];
        $roles = (array) ($config['agent_roles'] ?? []);
        $this->roleNamespaces = array_values(array_filter(array_map('strval', (array) ($roles['property_namespaces'] ?? []))));
        $this->agentClasses = array_fill_keys(array_map('strval', (array) ($roles['agent_classes'] ?? [])), true);
        $this->creatorRoles = array_fill_keys(array_map('strval', (array) ($roles['creator_roles'] ?? [])), true);
        $creator = (string) ($roles['creator_predicate'] ?? '');
        $contributor = (string) ($roles['contributor_predicate'] ?? '');
        $this->creatorPredicate = Iri::isAbsolute($creator) ? new Iri($creator) : null;
        $this->contributorPredicate = Iri::isAbsolute($contributor) ? new Iri($contributor) : null;
        $this->nameClasses = array_fill_keys(array_map('strval', (array) ($config['name_classes'] ?? [])), true);
        $this->conceptAltLabels = array_fill_keys(array_map('strval', (array) ($config['concept_alt_labels'] ?? [])), true);
        $derived = [];
        foreach ((array) ($config['derived_links'] ?? []) as $rule) {
            $predicate = (string) ($rule['predicate'] ?? '');
            if (!is_array($rule) || !Iri::isAbsolute($predicate) || !isset($rule['property'])) {
                continue;
            }
            $derived[(string) $rule['property']][] = [
                'subject' => array_fill_keys(array_map('strval', (array) ($rule['subject_classes'] ?? [])), true),
                'target' => array_fill_keys(array_map('strval', (array) ($rule['target_classes'] ?? [])), true),
                'predicate' => new Iri($predicate),
            ];
        }
        $this->derivedLinks = $derived;
        $bounds = (array) ($config['interval_bounds'] ?? []);
        $start = (string) ($bounds['start'] ?? '');
        $end = (string) ($bounds['end'] ?? '');
        $this->intervalBounds = [
            'properties' => array_fill_keys(array_map('strval', (array) ($bounds['properties'] ?? [])), true),
            'classes' => array_fill_keys(array_map('strval', (array) ($bounds['classes'] ?? [])), true),
            'start' => Iri::isAbsolute($start) ? new Iri($start) : null,
            'end' => Iri::isAbsolute($end) ? new Iri($end) : null,
        ];
        $concept = Vocab::SKOS . 'Concept';
        $this->conceptClasses = array_values(array_unique(array_merge(
            [$concept],
            array_keys(array_filter($this->classReplacements, static fn ($to): bool => $to === $concept))
        )));
    }

    public function describeOne(int $id): ?ResourceDescription
    {
        return $this->describe([$id])[$id] ?? null;
    }

    /**
     * @param int[] $ids
     * @return array<int,ResourceDescription> visible resources only, keyed and ordered by id
     */
    public function describe(array $ids): array
    {
        $rows = $this->source->resources($ids);
        if (!$rows) {
            return [];
        }

        $itemIds = [];
        $itemSetIds = [];
        $mediaIds = [];
        foreach ($rows as $row) {
            if ($row['resource_type'] === OmekaSource::ITEM) {
                $itemIds[] = (int) $row['id'];
            } elseif ($row['resource_type'] === OmekaSource::ITEM_SET) {
                $itemSetIds[] = (int) $row['id'];
            } elseif ($row['resource_type'] === OmekaSource::MEDIA) {
                $mediaIds[] = (int) $row['id'];
            }
        }
        // Item sets that hold concepts are their concept schemes.
        $conceptSchemes = array_fill_keys(
            $this->source->itemSetsWithMembersOfClass($itemSetIds, $this->conceptClasses),
            true
        );

        $values = [];
        $propertyIds = [];
        foreach ($this->source->values(array_map(static fn (array $row): int => (int) $row['id'], $rows)) as $value) {
            $values[(int) $value['resource_id']][] = $value;
            $propertyIds[(int) $value['property_id']] = true;
        }
        $classIds = [];
        foreach ($rows as $row) {
            if ($row['resource_class_id'] !== null) {
                $classIds[(int) $row['resource_class_id']] = true;
            }
        }
        // The classes of visible linked resources too: they decide whether a
        // role link points at an agent.
        foreach ($values as $resourceValues) {
            foreach ($resourceValues as $value) {
                if (($value['target_class_id'] ?? null) !== null && (int) $value['target_visible'] === 1) {
                    $classIds[(int) $value['target_class_id']] = true;
                }
            }
        }
        // Only the vocabulary terms this batch uses, not the whole tables.
        $properties = $this->source->properties(array_keys($propertyIds));
        $classes = $this->source->classes(array_keys($classIds));
        $itemSets = [];
        foreach ($this->source->itemSetMemberships($itemIds) as $membership) {
            $itemSets[(int) $membership['item_id']][] = (int) $membership['item_set_id'];
        }
        $itemMedia = [];
        foreach ($this->source->itemMedia($itemIds) as $media) {
            $itemMedia[(int) $media['item_id']][] = (int) $media['id'];
        }
        $media = [];
        foreach ($this->source->media($mediaIds) as $row) {
            $media[(int) $row['id']] = $row;
        }

        $descriptions = [];
        foreach ($rows as $row) {
            $kind = match ($row['resource_type']) {
                OmekaSource::ITEM => ResourceDescription::ITEM,
                OmekaSource::ITEM_SET => ResourceDescription::ITEM_SET,
                OmekaSource::MEDIA => ResourceDescription::MEDIA,
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $id = (int) $row['id'];
            $descriptions[$id] = $this->project(
                $row,
                $kind,
                $values[$id] ?? [],
                $itemSets[$id] ?? [],
                $itemMedia[$id] ?? [],
                $media[$id] ?? null,
                $properties,
                $classes,
                isset($conceptSchemes[$id])
            );
        }
        return $descriptions;
    }

    /**
     * The resource's triples plus statements about the RDF document that
     * carries them: what it describes, when that last changed, under what
     * licence, and which dataset it belongs to.
     *
     * @return Triple[]
     */
    public function document(ResourceDescription $description, Format $format, ?string $licence = null): array
    {
        $document = new Iri($this->uris->resourceDocument($description->id, $format));
        $triples = $description->triples;
        $triples[] = new Triple($document, Vocab::iri(Vocab::FOAF, 'primaryTopic'), $this->uris->resource($description->id));
        $triples[] = new Triple($document, Vocab::iri(Vocab::VOID, 'inDataset'), $this->uris->dataset());
        $modified = Literal::dateTime($description->modified);
        if ($modified !== null) {
            $triples[] = new Triple($document, Vocab::iri(Vocab::DCTERMS, 'modified'), $modified);
        }
        if ($licence !== null && Iri::isAbsolute($licence)) {
            $triples[] = new Triple($document, Vocab::iri(Vocab::DCTERMS, 'license'), new Iri($licence));
        }
        return $triples;
    }

    /**
     * One resource's description, built in the order the statements read:
     * types and labels, property values, lists, structure (item sets, media,
     * files), then the record page.
     *
     * @param array<string,mixed> $row
     * @param array<int,array<string,mixed>> $values
     * @param int[] $itemSetIds
     * @param int[] $mediaIds
     * @param array<string,mixed>|null $media
     * @param array<int,array{iri:string,term:string}> $properties the batch's properties, by id
     * @param array<int,string> $classes the batch's resource classes, by id
     * @param bool $isConceptScheme an item set that concepts are in
     */
    private function project(
        array $row,
        string $kind,
        array $values,
        array $itemSetIds,
        array $mediaIds,
        ?array $media,
        array $properties,
        array $classes,
        bool $isConceptScheme = false
    ): ResourceDescription {
        $id = (int) $row['id'];
        $subject = $this->uris->resource($id);
        $templateId = $row['resource_template_id'] !== null ? (int) $row['resource_template_id'] : null;
        $triples = new TripleSet();

        $classIris = $this->classIris($row, $kind, $classes, $isConceptScheme, $values, $properties);
        $type = new Iri(Vocab::RDF_TYPE);
        foreach ($classIris as $class) {
            $triples->add($subject, $type, new Iri($class));
        }
        $isConcept = in_array(Vocab::SKOS . 'Concept', $classIris, true);
        $hasPeriod = array_intersect_key($this->intervalBounds['classes'], array_flip($classIris)) !== [];
        $this->addLabels(
            $triples,
            $subject,
            $this->title($row, $values, $properties),
            $isConcept ? $itemSetIds : null,
            array_intersect_key($this->nameClasses, array_flip($classIris)) !== []
        );

        $links = [];
        $lists = [];
        $roles = [];
        foreach ($values as $value) {
            $property = $properties[(int) $value['property_id']] ?? null;
            if ($property === null || isset($this->excludedTerms[$property['term']])) {
                continue;
            }
            $term = $property['term'];
            if (isset($this->listProperties[$term])) {
                $member = $this->listMember($value);
                if ($member !== null) {
                    $lists[$term] ??= ['predicate' => new Iri($property['iri']), 'members' => []];
                    $lists[$term]['members'][] = $member;
                }
                continue;
            }
            $link = $this->addValue($triples, $subject, $term, new Iri($property['iri']), $value, $templateId);
            if ($link !== null) {
                $links[] = $link;
            }
            $roles[] = [$property['iri'], $value];
            if ($isConcept && isset($this->conceptAltLabels[$term])) {
                $this->addAltLabel($triples, $subject, $value);
            }
            if (isset($this->derivedLinks[$term])) {
                $this->addDerivedLinks($triples, $subject, $this->derivedLinks[$term], $classIris, $value, $classes);
            }
            if ($hasPeriod && isset($this->intervalBounds['properties'][$term]) && (string) $value['type'] === 'numeric:interval') {
                $this->addIntervalBounds($triples, $subject, (string) ($value['value'] ?? ''));
            }
        }
        $this->addLists($triples, $subject, $lists);
        // After the lists, so a person both in bibo:authorList and marcrel:aut
        // keeps the list's dcterms:creator and gains no second statement.
        foreach ($roles as [$propertyIri, $value]) {
            $this->addAgentRole($triples, $subject, $propertyIri, $value, $classes);
        }
        $this->addStructure($triples, $subject, $kind, $itemSetIds, $mediaIds, $media);

        $modifiedAt = $row['modified'] ?? $row['created'] ?? null;
        $this->addRecordPage($triples, $subject, $id, $kind, $modifiedAt);

        return new ResourceDescription($id, $kind, $modifiedAt, $triples->all(), $links, $templateId, $itemSetIds);
    }

    /**
     * The published classes: the resource class (or its replacement), the
     * kind's own classes, skos:ConceptScheme for an item set holding
     * concepts, the fallback for an item with none of these, then the
     * template's own classes and the class its typing value maps to.
     *
     * @param array<string,mixed> $row
     * @param array<int,string> $classes
     * @param array<int,array<string,mixed>> $values the public values
     * @param array<int,array{iri:string,term:string}> $properties
     * @return string[]
     */
    private function classIris(array $row, string $kind, array $classes, bool $isConceptScheme, array $values = [], array $properties = []): array
    {
        $classIris = [];
        if ($row['resource_class_id'] !== null && isset($classes[(int) $row['resource_class_id']])) {
            $class = $classes[(int) $row['resource_class_id']];
            $classIris[] = $this->classReplacements[$class] ?? $class;
        }
        array_push($classIris, ...($this->kindClasses[$kind] ?? []));
        if ($isConceptScheme && $kind === ResourceDescription::ITEM_SET) {
            $classIris[] = Vocab::SKOS . 'ConceptScheme';
        }
        if (!$classIris && $kind === ResourceDescription::ITEM) {
            $classIris = $this->itemFallbackClasses;
        }
        if ($kind !== ResourceDescription::ITEM || $row['resource_template_id'] === null) {
            return $classIris;
        }
        $templateId = (int) $row['resource_template_id'];
        array_push($classIris, ...($this->templateClasses[$templateId] ?? []));
        if (isset($this->typeClasses['templates'][$templateId])) {
            foreach ($values as $value) {
                $term = $properties[(int) $value['property_id']]['term'] ?? null;
                $target = $value['value_resource_id'] !== null && (int) $value['target_visible'] === 1
                    ? (int) $value['value_resource_id']
                    : null;
                if ($term === $this->typeClasses['property'] && $target !== null && isset($this->typeClasses['classes'][$target])) {
                    $classIris[] = $this->typeClasses['classes'][$target];
                }
            }
        }
        return array_values(array_unique($classIris));
    }

    /**
     * The generic statement for a role link: dcterms:creator for a creator
     * role, dcterms:contributor for any other, when the property is a role
     * and the linked resource is a visible agent. The TripleSet keeps it
     * single when one agent holds several roles or is already listed.
     *
     * @param array<string,mixed> $value
     * @param array<int,string> $classes the batch's resource classes, by id
     */
    private function addAgentRole(TripleSet $triples, Iri $subject, string $propertyIri, array $value, array $classes): void
    {
        if ($value['value_resource_id'] === null || (int) $value['target_visible'] !== 1 || !$this->isRole($propertyIri)) {
            return;
        }
        $targetClassId = $value['target_class_id'] ?? null;
        $targetClass = $targetClassId !== null ? ($classes[(int) $targetClassId] ?? null) : null;
        if ($targetClass === null || !isset($this->agentClasses[$targetClass])) {
            return;
        }
        $predicate = isset($this->creatorRoles[$propertyIri]) ? $this->creatorPredicate : $this->contributorPredicate;
        if ($predicate !== null) {
            $triples->add($subject, $predicate, $this->uris->resource((int) $value['value_resource_id']));
        }
    }

    private function isRole(string $propertyIri): bool
    {
        foreach ($this->roleNamespaces as $namespace) {
            if (str_starts_with($propertyIri, $namespace)) {
                return true;
            }
        }
        return false;
    }

    /**
     * rdfs:label, foaf:name for an agent or a project, and for a concept
     * skos:prefLabel and skos:inScheme its item sets.
     *
     * @param int[]|null $schemeIds the concept's item sets; null when it is not a concept
     */
    private function addLabels(TripleSet $triples, Iri $subject, string $title, ?array $schemeIds, bool $named = false): void
    {
        if ($title !== '') {
            $triples->add($subject, Vocab::iri(Vocab::RDFS, 'label'), new Literal($title));
            if ($named) {
                $triples->add($subject, Vocab::iri(Vocab::FOAF, 'name'), new Literal($title));
            }
        }
        if ($schemeIds === null) {
            return;
        }
        if ($title !== '') {
            $triples->add($subject, Vocab::iri(Vocab::SKOS, 'prefLabel'), new Literal($title));
        }
        foreach ($schemeIds as $schemeId) {
            $triples->add($subject, Vocab::iri(Vocab::SKOS, 'inScheme'), $this->uris->resource($schemeId));
        }
    }

    /**
     * A concept's alternative title as its skos:altLabel: a literal only, with
     * its language tag; a link or a URI is not a label.
     *
     * @param array<string,mixed> $value
     */
    private function addAltLabel(TripleSet $triples, Iri $subject, array $value): void
    {
        if ($value['value_resource_id'] !== null || trim((string) ($value['uri'] ?? '')) !== '' || (string) $value['type'] !== 'literal') {
            return;
        }
        $label = self::literal('literal', (string) ($value['value'] ?? ''), $value['lang'] ?? null);
        if ($label !== null) {
            $triples->add($subject, Vocab::iri(Vocab::SKOS, 'altLabel'), $label);
        }
    }

    /**
     * The start and end of an interval, each typed at its own precision. An
     * open or unparsable side is left out; the interval itself is stated by
     * {@see addValue()}.
     */
    private function addIntervalBounds(TripleSet $triples, Iri $subject, string $interval): void
    {
        $sides = explode('/', trim($interval));
        if (count($sides) !== 2) {
            return;
        }
        foreach ([$this->intervalBounds['start'], $this->intervalBounds['end']] as $index => $predicate) {
            $bound = $predicate !== null ? self::timestamp(trim($sides[$index])) : null;
            if ($bound !== null && $bound->datatype !== null) {
                $triples->add($subject, $predicate, $bound);
            }
        }
    }

    /**
     * A link to a visible resource, restated under each derived predicate
     * whose subject and target classes it matches.
     *
     * @param list<array{subject:array<string,true>,target:array<string,true>,predicate:Iri}> $rules
     * @param string[] $classIris the subject's published classes
     * @param array<string,mixed> $value
     * @param array<int,string> $classes the batch's resource classes, by id
     */
    private function addDerivedLinks(TripleSet $triples, Iri $subject, array $rules, array $classIris, array $value, array $classes): void
    {
        if ($value['value_resource_id'] === null || (int) $value['target_visible'] !== 1) {
            return;
        }
        $targetClassId = $value['target_class_id'] ?? null;
        $targetClass = $targetClassId !== null ? ($classes[(int) $targetClassId] ?? null) : null;
        if ($targetClass === null) {
            return;
        }
        $subjectClasses = array_flip($classIris);
        foreach ($rules as $rule) {
            if (isset($rule['target'][$targetClass]) && array_intersect_key($rule['subject'], $subjectClasses) !== []) {
                $triples->add($subject, $rule['predicate'], $this->uris->resource((int) $value['value_resource_id']));
            }
        }
    }

    /**
     * One public value that is not a list member: a link to a visible
     * resource, a DOI, a URI or a literal.
     *
     * @param array<string,mixed> $value
     * @return array{authority:string,predicate:string}|null the identity link it stated, if any
     */
    private function addValue(TripleSet $triples, Iri $subject, string $term, Iri $predicate, array $value, ?int $templateId): ?array
    {
        if ($value['value_resource_id'] !== null) {
            // A link to a resource that is not visible is dropped entirely.
            if ((int) $value['target_visible'] === 1) {
                $triples->add($subject, $predicate, $this->uris->resource((int) $value['value_resource_id']));
            }
            return null;
        }

        if ($this->identityLinks->holdsDoi($term)) {
            $doi = $this->identityLinks->doi(trim((string) ($value['uri'] ?? '')) ?: (string) ($value['value'] ?? ''));
            if ($doi !== null) {
                $triples->add($subject, $predicate, new Literal($doi['doi']));
                return $triples->add($subject, new Iri($doi['predicate']), new Iri($doi['iri']))
                    ? ['authority' => $doi['authority'], 'predicate' => $doi['predicate']]
                    : null;
            }
        }

        $uri = trim((string) ($value['uri'] ?? ''));
        if ($uri !== '') {
            return $this->addUri($triples, $subject, $term, $predicate, $uri, trim((string) ($value['value'] ?? '')), $templateId);
        }

        $text = (string) ($value['value'] ?? '');
        $literal = isset($this->decimalProperties[$term]) ? self::decimal((string) $value['type'], $text) : null;
        $literal ??= self::literal((string) $value['type'], $text, $value['lang'] ?? null);
        if ($literal !== null) {
            $triples->add($subject, $predicate, $literal);
        }
        return null;
    }

    /**
     * A URI value. On a property whose range is a literal (dcterms:identifier)
     * it is stated as a string, its label beside it, and the link itself
     * through the identity predicate or rdfs:seeAlso; elsewhere as an IRI. A
     * matching authority URI also yields its identity link.
     *
     * @return array{authority:string,predicate:string}|null the identity link it stated, if any
     */
    private function addUri(TripleSet $triples, Iri $subject, string $term, Iri $predicate, string $uri, string $label, ?int $templateId): ?array
    {
        if (!Iri::isAbsolute($uri)) {
            $triples->add($subject, $predicate, new Literal($uri));
            return null;
        }
        $link = $this->identityLinks->appliesTo($term) ? $this->identityLinks->match($uri, $templateId) : null;
        if (isset($this->literalProperties[$term])) {
            $triples->add($subject, $predicate, new Literal($uri));
            if ($label !== '' && $label !== $uri) {
                $triples->add($subject, $predicate, new Literal($label));
            }
            if ($link === null) {
                $triples->add($subject, Vocab::iri(Vocab::RDFS, 'seeAlso'), new Iri($uri));
            }
        } else {
            $triples->add($subject, $predicate, new Iri($uri));
        }
        return $link !== null && $triples->add($subject, new Iri($link['predicate']), new Iri($link['iri']))
            ? ['authority' => $link['authority'], 'predicate' => $link['predicate']]
            : null;
    }

    /**
     * Each list hangs off hash IRIs of the resource ({id}#authorList-1, -2, …),
     * so the document that describes the resource also describes its lists.
     * Each linked member is also stated under the list's flat predicate.
     *
     * @param array<string,array{predicate:Iri,members:array<int,Iri|Literal>}> $lists by term, in value order
     */
    private function addLists(TripleSet $triples, Iri $subject, array $lists): void
    {
        $first = new Iri(Vocab::RDF . 'first');
        $rest = new Iri(Vocab::RDF . 'rest');
        $nil = new Iri(Vocab::RDF . 'nil');
        foreach ($lists as $term => $list) {
            $local = (string) preg_replace('~^.*[:/#]~', '', $term);
            $node = static fn (int $position): Iri => new Iri($subject->value . '#' . $local . '-' . $position);
            $triples->add($subject, $list['predicate'], $node(1));
            $count = count($list['members']);
            foreach ($list['members'] as $index => $member) {
                $triples->add($node($index + 1), $first, $member);
                $triples->add($node($index + 1), $rest, $index + 1 < $count ? $node($index + 2) : $nil);
                if ($member instanceof Iri) {
                    $triples->add($subject, new Iri($this->listProperties[$term]), $member);
                }
            }
        }
    }

    /**
     * Where the resource sits: an item's item sets and media; a media's item,
     * file, media type and (for web ingesters) source address.
     *
     * @param int[] $itemSetIds
     * @param int[] $mediaIds
     * @param array<string,mixed>|null $media
     */
    private function addStructure(TripleSet $triples, Iri $subject, string $kind, array $itemSetIds, array $mediaIds, ?array $media): void
    {
        if ($kind === ResourceDescription::ITEM) {
            foreach ($itemSetIds as $itemSetId) {
                $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'isPartOf'), $this->uris->resource($itemSetId));
            }
            foreach ($mediaIds as $mediaId) {
                $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'associatedMedia'), $this->uris->resource($mediaId));
            }
            return;
        }
        if ($kind !== ResourceDescription::MEDIA || $media === null) {
            return;
        }
        $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'encodesCreativeWork'), $this->uris->resource((int) $media['item_id']));
        $storageId = trim((string) ($media['storage_id'] ?? ''));
        if ((int) $media['has_original'] === 1 && $storageId !== '') {
            $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'contentUrl'), $this->uris->originalFile($storageId, $media['extension'] ?? null));
        }
        // Omeka derives thumbnails from images, PDFs and web media alike, and
        // the API lists them for any public media: so does the RDF.
        if ((int) ($media['has_thumbnails'] ?? 0) === 1 && $storageId !== '') {
            $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'thumbnailUrl'), $this->uris->thumbnailFile($storageId));
        }
        $mediaType = trim((string) ($media['media_type'] ?? ''));
        if ($mediaType !== '') {
            $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'encodingFormat'), new Literal($mediaType));
        }
        $source = trim((string) ($media['source'] ?? ''));
        if (in_array($media['ingester'] ?? '', self::URL_SOURCE_INGESTERS, true) && preg_match('~^https?://\S+$~i', $source)) {
            $triples->add($subject, Vocab::iri(Vocab::SCHEMA, 'url'), new Iri($source));
        }
    }

    /**
     * The record page: what the resource is the primary topic of, and when
     * that record last changed. Per resource, so a harvester of the dump can
     * tell what moved since its last load.
     */
    private function addRecordPage(TripleSet $triples, Iri $subject, int $id, string $kind, ?string $modifiedAt): void
    {
        $page = $this->uris->page($id, $kind);
        if ($page === null) {
            return;
        }
        $pageIri = new Iri($page);
        $triples->add($subject, Vocab::iri(Vocab::FOAF, 'isPrimaryTopicOf'), $pageIri);
        $modified = Literal::dateTime($modifiedAt);
        if ($modified !== null) {
            $triples->add($pageIri, Vocab::iri(Vocab::DCTERMS, 'modified'), $modified);
        }
    }

    /**
     * The label, as Omeka would compute the title from public values only:
     * the first non-empty public value of the template's title property, or
     * of dcterms:title when the resource has no template title property.
     * Empty when no public value qualifies; then no label is stated at all.
     *
     * @param array<string,mixed> $row
     * @param array<int,array<string,mixed>> $values the public values, in order
     * @param array<int,array{iri:string,term:string}> $properties
     */
    private function title(array $row, array $values, array $properties): string
    {
        $titlePropertyId = isset($row['title_property_id']) ? (int) $row['title_property_id'] : null;
        foreach ($values as $value) {
            $propertyId = (int) $value['property_id'];
            $term = $properties[$propertyId]['term'] ?? null;
            if ($term === null || isset($this->excludedTerms[$term])) {
                continue;
            }
            $isTitle = $titlePropertyId !== null ? $propertyId === $titlePropertyId : $term === 'dcterms:title';
            $text = trim((string) ($value['value'] ?? ''));
            if ($isTitle && $text !== '') {
                return $text;
            }
        }
        return '';
    }

    /**
     * One member of a list property: the linked resource when it is visible,
     * the URI or the literal otherwise; null for a hidden link or a blank value.
     *
     * @param array<string,mixed> $value
     */
    private function listMember(array $value): Iri|Literal|null
    {
        if ($value['value_resource_id'] !== null) {
            return (int) $value['target_visible'] === 1 ? $this->uris->resource((int) $value['value_resource_id']) : null;
        }
        $uri = trim((string) ($value['uri'] ?? ''));
        if ($uri !== '' && Iri::isAbsolute($uri)) {
            return new Iri($uri);
        }
        return self::literal((string) $value['type'], $uri !== '' ? $uri : (string) ($value['value'] ?? ''), $value['lang'] ?? null);
    }

    /** A plain decimal (`49.92885`, `-19`, `48.0`) as xsd:decimal; null for anything else. */
    public static function decimal(string $type, string $text): ?Literal
    {
        $trimmed = trim($text);
        if ($type !== 'literal' || !preg_match('~^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$~', $trimmed)) {
            return null;
        }
        return new Literal($trimmed, null, Vocab::XSD . 'decimal');
    }

    /**
     * A literal for an Omeka value of the given data type: typed for the
     * Numeric Data Types the sync writes, language-tagged otherwise.
     */
    public static function literal(string $type, string $text, mixed $language = null): ?Literal
    {
        if (trim($text) === '') {
            return null;
        }
        $trimmed = trim($text);
        switch ($type) {
            case 'numeric:timestamp':
                return self::timestamp($trimmed) ?? new Literal($trimmed);
            case 'numeric:integer':
                return preg_match('~^[+-]?\d+$~', $trimmed)
                    ? new Literal($trimmed, null, Vocab::XSD . 'integer')
                    : new Literal($trimmed);
            case 'numeric:duration':
                return preg_match('~^-?P(?!$)(\d+Y)?(\d+M)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?$~', $trimmed)
                    ? new Literal($trimmed, null, Vocab::XSD . 'duration')
                    : new Literal($trimmed);
            case 'numeric:interval':
                // `start/end` (ISO 8601). XSD has no interval type, and two
                // typed dates would need a node of their own. An interval of
                // calendar dates is EDTF level 0, which library tooling reads;
                // anything else (times, open ends) stays a plain literal. The
                // lexical form is the stored one either way.
                return self::isEdtfInterval($trimmed)
                    ? new Literal($trimmed, null, Vocab::EDTF)
                    : new Literal($trimmed);
        }
        $tag = is_string($language) ? trim($language) : '';
        return new Literal($text, preg_match('~^[A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*$~', $tag) ? $tag : null);
    }

    /**
     * An EDTF level 0 interval: two real calendar dates (`YYYY`, `YYYY-MM`
     * or `YYYY-MM-DD`, years 0000 to 9999), at any precision each.
     */
    private static function isEdtfInterval(string $text): bool
    {
        $sides = explode('/', $text);
        if (count($sides) !== 2) {
            return false;
        }
        foreach ($sides as $side) {
            if (!preg_match('~^\d{4}(?:-\d{2}(?:-\d{2})?)?$~', $side) || self::timestamp($side) === null) {
                return false;
            }
        }
        return true;
    }

    /** Proleptic Gregorian, with XSD's year numbering (year 0 = 1 BCE, a leap year). */
    private static function daysInMonth(int $year, int $month): int
    {
        if ($month === 2) {
            return ($year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0)) ? 29 : 28;
        }
        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
    }

    /**
     * Numeric Data Types timestamps keep their precision in the lexical form:
     * `2021`, `2021-05`, `2021-05-03`, `2021-05-03T10`, `…T10:30`, `…T10:30:15`.
     * Each maps to the XSD type of that precision; an hour-or-minute time is
     * padded to the full xsd:dateTime. Anything else stays a plain literal.
     */
    private static function timestamp(string $text): ?Literal
    {
        if (!preg_match('~^(-?\d{4,})(?:-(\d{2})(?:-(\d{2})(?:T(\d{2})(?::(\d{2})(?::(\d{2}))?)?)?)?)?$~', $text, $m)) {
            return null;
        }
        $month = (int) ($m[2] ?? 1);
        $day = (int) ($m[3] ?? 1);
        if (
            $month < 1 || $month > 12 || $day < 1 || $day > self::daysInMonth((int) $m[1], $month)
            || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59
        ) {
            return null;
        }
        return match (count($m)) {
            2 => new Literal($text, null, Vocab::XSD . 'gYear'),
            3 => new Literal($text, null, Vocab::XSD . 'gYearMonth'),
            4 => new Literal($text, null, Vocab::XSD . 'date'),
            default => new Literal(
                sprintf('%s-%s-%sT%s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5] ?? '00', $m[6] ?? '00'),
                null,
                Vocab::XSD . 'dateTime'
            ),
        };
    }
}
