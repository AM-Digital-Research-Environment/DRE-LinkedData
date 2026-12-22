<?php
declare(strict_types=1);

namespace DRELinkedData\Projection;

use Doctrine\DBAL\Connection;

/**
 * Read-only access to Omeka's tables, with visibility decided in SQL.
 *
 * Everything public-facing goes through {@see visible()}: a resource is
 * published when it is public, and a media only when its item is public too —
 * the same rule Omeka applies to anonymous API reads. Values must be public
 * themselves, and a link to a resource that is not visible is dropped rather
 * than downgraded to a literal, so not even a private item's id leaks.
 *
 * Item sets listed in $excludedItemSetIds are withheld altogether, with
 * their items and those items' media: they belong to another site of the
 * instance (the ICDL bibliography on AMIRA) and are not part of this
 * dataset. The same predicate covers the dump, the VoID counts and
 * `/resource/{id}`, so an excluded record is simply not found.
 *
 * Plain DBAL rather than the API: describing a batch of 250 resources is a
 * handful of queries instead of 250 hydrated representations. Ids are always
 * inlined as cast integers — PDO's emulated prepares cannot bind lists, and
 * the casts make inlining safe. Entity class names are always bound, because
 * MySQL and SQLite disagree about backslashes inside string literals.
 */
class OmekaSource
{
    public const ITEM = 'Omeka\Entity\Item';
    public const ITEM_SET = 'Omeka\Entity\ItemSet';
    public const MEDIA = 'Omeka\Entity\Media';

    private const TYPE_PARAMS = ['item' => self::ITEM, 'itemSet' => self::ITEM_SET, 'media' => self::MEDIA];

    /** @var array<int,array{iri:string,term:string}> property id => IRI and prefixed term */
    private array $properties = [];

    /** @var array<int,string> resource class id => IRI */
    private array $classes = [];

    /** @var array<int,true> property ids already looked up, found or not */
    private array $propertiesSeen = [];

    /** @var array<int,true> class ids already looked up, found or not */
    private array $classesSeen = [];

    /** @var array<string,int[]> class IRI list => class ids */
    private array $classIdsByIris = [];

    /** @var int[] item sets withheld with their items and media */
    private readonly array $excludedItemSetIds;

    /** Site id allowlist (null = all sites on the installation). */
    private readonly ?int $siteId;

    /** @param int[] $excludedItemSetIds */
    public function __construct(
        private readonly Connection $connection,
        array $excludedItemSetIds = [],
        ?int $siteId = null,
    ) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $excludedItemSetIds), static fn (int $id): bool => $id > 0)));
        sort($ids);
        $this->excludedItemSetIds = $ids;
        $this->siteId = ($siteId !== null && $siteId > 0) ? $siteId : null;
    }

    public function siteId(): ?int
    {
        return $this->siteId;
    }

    /** @return int[] */
    public function excludedItemSetIds(): array
    {
        return $this->excludedItemSetIds;
    }

    /**
     * Visible resources among $ids, ordered by id.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>>
     */
    public function resources(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        // Not resource.title: before 4.3.0 Omeka filled that column from the
        // first title value whether or not the value was public, and a title
        // stored then stays until the resource is saved again. The label is
        // built from the public values instead, so the template's title
        // property is what is needed here.
        return $this->connection->fetchAllAssociative(
            'SELECT r.id, r.resource_type, r.resource_class_id, r.resource_template_id, rt.title_property_id,
                    r.created, r.modified
             FROM resource r
             LEFT JOIN resource_template rt ON rt.id = r.resource_template_id
             WHERE r.id IN (' . self::idList($ids) . ') AND ' . $this->visible('r') . '
             ORDER BY r.id',
            self::TYPE_PARAMS
        );
    }

    /** Whether a resource is visible to an anonymous reader. */
    public function isVisible(int $id): bool
    {
        return $id > 0 && $this->resources([$id]) !== [];
    }

    /**
     * The next page of visible resource ids after $afterId (keyset paging).
     *
     * @return int[]
     */
    public function idsAfter(int $afterId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id FROM resource r
             WHERE r.id > ' . max(0, $afterId) . ' AND ' . $this->visible('r') . '
             ORDER BY r.id LIMIT ' . max(1, $limit),
            self::TYPE_PARAMS
        );
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Public values of $ids, in Omeka's order, each flagged with whether its
     * linked resource (if any) is visible, with that resource's class. The
     * class is read only when target_visible is 1 (a role link is
     * generalised towards a visible agent only), and is never published.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>>
     */
    public function values(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        return $this->connection->fetchAllAssociative(
            'SELECT v.resource_id, v.property_id, v.type, v.lang, v.value, v.uri, v.value_resource_id,
                    CASE WHEN t.id IS NOT NULL AND ' . $this->visible('t') . ' THEN 1 ELSE 0 END AS target_visible,
                    t.resource_class_id AS target_class_id
             FROM value v
             LEFT JOIN resource t ON t.id = v.value_resource_id
             WHERE v.resource_id IN (' . self::idList($ids) . ') AND v.is_public = 1
             ORDER BY v.resource_id, v.id',
            self::TYPE_PARAMS
        );
    }

    /**
     * Public item sets each item belongs to.
     *
     * @param int[] $itemIds
     * @return array<int,array{item_id:int|string,item_set_id:int|string}>
     */
    public function itemSetMemberships(array $itemIds): array
    {
        if (!$itemIds) {
            return [];
        }
        return $this->connection->fetchAllAssociative(
            'SELECT iis.item_id, iis.item_set_id
             FROM item_item_set iis
             JOIN resource s ON s.id = iis.item_set_id
             WHERE iis.item_id IN (' . self::idList($itemIds) . ') AND s.is_public = 1'
                . $this->notExcluded('iis.item_set_id')
                . $this->itemSetInSite('iis.item_set_id', 'iis_ss', 'iis_si') . '
             ORDER BY iis.item_id, iis.item_set_id'
        );
    }

    /**
     * Public media of the given (already visible) items, in display order.
     *
     * @param int[] $itemIds
     * @return array<int,array{item_id:int|string,id:int|string}>
     */
    public function itemMedia(array $itemIds): array
    {
        if (!$itemIds) {
            return [];
        }
        return $this->connection->fetchAllAssociative(
            'SELECT m.item_id, m.id
             FROM media m
             JOIN resource r ON r.id = m.id
             WHERE m.item_id IN (' . self::idList($itemIds) . ') AND r.is_public = 1
             ORDER BY m.item_id, m.position, m.id'
        );
    }

    /**
     * File and ingest details of the given (already visible) media.
     *
     * @param int[] $mediaIds
     * @return array<int,array<string,mixed>>
     */
    public function media(array $mediaIds): array
    {
        if (!$mediaIds) {
            return [];
        }
        return $this->connection->fetchAllAssociative(
            'SELECT m.id, m.item_id, m.ingester, m.source, m.media_type, m.storage_id, m.extension, m.has_original, m.has_thumbnails
             FROM media m
             WHERE m.id IN (' . self::idList($mediaIds) . ')
             ORDER BY m.id'
        );
    }

    /**
     * The given properties, looked up on first use and remembered.
     *
     * Only the ids asked for are queried: a single resource document needs a
     * dozen of the 668 properties AMIRA's vocabularies define, and loading the
     * whole table was two-thirds of a request's cost. The dump job asks batch by
     * batch, so each property is still fetched once per run.
     *
     * @param int[] $ids
     * @return array<int,array{iri:string,term:string}> property id => IRI and
     *         prefixed term, for the ids that exist
     */
    public function properties(array $ids): array
    {
        $missing = self::unseen($ids, $this->propertiesSeen);
        if ($missing) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT p.id, p.local_name, v.namespace_uri, v.prefix
                 FROM property p JOIN vocabulary v ON v.id = p.vocabulary_id
                 WHERE p.id IN (' . self::idList($missing) . ')'
            );
            foreach ($rows as $row) {
                $this->properties[(int) $row['id']] = [
                    'iri' => $row['namespace_uri'] . $row['local_name'],
                    'term' => $row['prefix'] . ':' . $row['local_name'],
                ];
            }
        }
        return array_intersect_key($this->properties, array_flip(array_map('intval', $ids)));
    }

    /**
     * The given resource classes, looked up on first use and remembered.
     *
     * @param int[] $ids
     * @return array<int,string> resource class id => IRI, for the ids that exist
     */
    public function classes(array $ids): array
    {
        $missing = self::unseen($ids, $this->classesSeen);
        if ($missing) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT c.id, c.local_name, v.namespace_uri
                 FROM resource_class c JOIN vocabulary v ON v.id = c.vocabulary_id
                 WHERE c.id IN (' . self::idList($missing) . ')'
            );
            foreach ($rows as $row) {
                $this->classes[(int) $row['id']] = $row['namespace_uri'] . $row['local_name'];
            }
        }
        return array_intersect_key($this->classes, array_flip(array_map('intval', $ids)));
    }

    /**
     * The item sets among $itemSetIds that have a public member of one of the
     * given resource classes: the item sets that concepts point at with
     * skos:inScheme.
     *
     * @param int[] $itemSetIds
     * @param string[] $classIris
     * @return int[]
     */
    public function itemSetsWithMembersOfClass(array $itemSetIds, array $classIris): array
    {
        if (!$itemSetIds) {
            return [];
        }
        $classIds = $this->classIdsFor($classIris);
        if (!$classIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT iis.item_set_id
             FROM item_item_set iis
             JOIN resource i ON i.id = iis.item_id
             WHERE iis.item_set_id IN (' . self::idList($itemSetIds) . ')
               AND i.is_public = 1 AND i.resource_class_id IN (' . self::idList($classIds) . ')'
                . $this->notExcluded('iis.item_set_id')
                . $this->inSite('i.id', 'i_s')
                . $this->notInExcludedSet('i.id', 'i_x') . '
             ORDER BY iis.item_set_id'
        );
        return array_map(static fn (array $row): int => (int) $row['item_set_id'], $rows);
    }

    /**
     * Public literal and URI values of one resource for the given terms
     * (`dcterms:identifier`, `bibo:doi`), in Omeka's order: one query for the
     * identity links the view helper reports.
     *
     * @param string[] $terms prefixed terms
     * @return array<int,array{term:string,value:?string,uri:?string}>
     */
    public function termValues(int $id, array $terms): array
    {
        $conditions = [];
        foreach ($terms as $term) {
            [$prefix, $local] = array_pad(explode(':', (string) $term, 2), 2, '');
            if ($prefix !== '' && $local !== '') {
                $conditions[] = '(voc.prefix = ' . $this->connection->quote($prefix)
                    . ' AND p.local_name = ' . $this->connection->quote($local) . ')';
            }
        }
        if ($id <= 0 || !$conditions) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT voc.prefix, p.local_name, v.value, v.uri
             FROM value v
             JOIN property p ON p.id = v.property_id
             JOIN vocabulary voc ON voc.id = p.vocabulary_id
             WHERE v.resource_id = ' . $id . ' AND v.is_public = 1 AND v.value_resource_id IS NULL
               AND (' . implode(' OR ', $conditions) . ')
             ORDER BY v.id'
        );
        return array_map(static fn (array $row): array => [
            'term' => $row['prefix'] . ':' . $row['local_name'],
            'value' => $row['value'],
            'uri' => $row['uri'],
        ], $rows);
    }

    /**
     * Public site pages that contain a block of the given layout, the pages
     * of the preferred site first (or restricted to that site when
     * `$restrictToPreferred` is true).
     *
     * @return array<int,array{site_id:int,site_slug:string,page_slug:string}>
     */
    public function pagesWithBlock(string $layout, ?int $preferredSiteId = null, bool $restrictToPreferred = false): array
    {
        $siteClause = ($restrictToPreferred && $preferredSiteId !== null && $preferredSiteId > 0)
            ? ' AND s.id = ' . $preferredSiteId
            : '';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT s.id AS site_id, s.slug AS site_slug, p.slug AS page_slug, p.id AS page_id
             FROM site_page_block b
             JOIN site_page p ON p.id = b.page_id
             JOIN site s ON s.id = p.site_id
             WHERE b.layout = ' . $this->connection->quote($layout) . ' AND p.is_public = 1 AND s.is_public = 1' . $siteClause . '
             ORDER BY s.id, p.id'
        );
        $pages = array_map(static fn (array $row): array => [
            'site_id' => (int) $row['site_id'],
            'site_slug' => (string) $row['site_slug'],
            'page_slug' => (string) $row['page_slug'],
        ], $rows);
        if ($preferredSiteId !== null) {
            // usort is stable: within each group the SQL order stands.
            usort($pages, static fn (array $a, array $b): int => ($b['site_id'] === $preferredSiteId) <=> ($a['site_id'] === $preferredSiteId));
        }
        return $pages;
    }

    /** @return array<int,array{prefix:string,namespace_uri:string}> */
    public function vocabularies(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT prefix, namespace_uri FROM vocabulary ORDER BY id'
        );
    }

    /**
     * Ids of the resource classes with the given IRIs, looked up once.
     *
     * @param string[] $iris
     * @return int[]
     */
    private function classIdsFor(array $iris): array
    {
        $iris = array_values(array_unique(array_filter(array_map('strval', $iris))));
        if (!$iris) {
            return [];
        }
        $key = implode(' ', $iris);
        if (isset($this->classIdsByIris[$key])) {
            return $this->classIdsByIris[$key];
        }
        $locals = array_unique(array_map(
            fn (string $iri): string => $this->connection->quote((string) preg_replace('~^.*[/#]~', '', $iri)),
            $iris
        ));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.local_name, v.namespace_uri
             FROM resource_class c JOIN vocabulary v ON v.id = c.vocabulary_id
             WHERE c.local_name IN (' . implode(',', $locals) . ')'
        );
        $ids = [];
        foreach ($rows as $row) {
            if (in_array($row['namespace_uri'] . $row['local_name'], $iris, true)) {
                $ids[] = (int) $row['id'];
            }
        }
        sort($ids);
        return $this->classIdsByIris[$key] = $ids;
    }

    /**
     * SQL predicate: resource alias $alias is visible to an anonymous reader
     * within the dataset's site scope and exclusion list.
     * Expects the :item, :itemSet and :media parameters to be bound.
     */
    private function visible(string $alias): string
    {
        $item = $this->inSite("{$alias}.id", "{$alias}_s") . $this->notInExcludedSet("{$alias}.id", "{$alias}_x");
        $itemSet = $this->notExcluded("{$alias}.id") . $this->itemSetInSite("{$alias}.id", "{$alias}_ss", "{$alias}_si");
        $media = $this->inSite("{$alias}_i.id", "{$alias}_ms") . $this->notInExcludedSet("{$alias}_i.id", "{$alias}_mx");
        return "({$alias}.is_public = 1 AND (({$alias}.resource_type = :item{$item})
            OR ({$alias}.resource_type = :itemSet{$itemSet})
            OR ({$alias}.resource_type = :media AND EXISTS (
                SELECT 1 FROM media {$alias}_m JOIN resource {$alias}_i ON {$alias}_i.id = {$alias}_m.item_id
                WHERE {$alias}_m.id = {$alias}.id AND {$alias}_i.is_public = 1{$media}))))";
    }

    /** SQL fragment (empty, or starting with AND): item $column belongs to the scoped site. */
    private function inSite(string $column, string $alias): string
    {
        return $this->siteId !== null
            ? " AND EXISTS (SELECT 1 FROM item_site {$alias} WHERE {$alias}.item_id = {$column} AND {$alias}.site_id = {$this->siteId})"
            : '';
    }

    /**
     * SQL fragment (empty, or starting with AND): item set $column is assigned
     * to the scoped site OR contains at least one public item in the scoped site
     * (so authority/vocabulary item sets used by the site's items stay visible).
     */
    private function itemSetInSite(string $column, string $siteSetAlias, string $itemSetAlias): string
    {
        if ($this->siteId === null) {
            return '';
        }
        return " AND (EXISTS (SELECT 1 FROM site_item_set {$siteSetAlias} WHERE {$siteSetAlias}.item_set_id = {$column} AND {$siteSetAlias}.site_id = {$this->siteId})"
            . " OR EXISTS (SELECT 1 FROM item_item_set {$itemSetAlias}"
            . " JOIN item_site {$itemSetAlias}_s ON {$itemSetAlias}_s.item_id = {$itemSetAlias}.item_id"
            . " JOIN resource {$itemSetAlias}_r ON {$itemSetAlias}_r.id = {$itemSetAlias}.item_id"
            . " WHERE {$itemSetAlias}.item_set_id = {$column} AND {$itemSetAlias}_s.site_id = {$this->siteId} AND {$itemSetAlias}_r.is_public = 1))";
    }

    /** SQL fragment (empty, or starting with AND): $column is not an excluded item set. */
    private function notExcluded(string $column): string
    {
        return $this->excludedItemSetIds
            ? " AND {$column} NOT IN (" . self::idList($this->excludedItemSetIds) . ')'
            : '';
    }

    /** SQL fragment (empty, or starting with AND): item $column belongs to no excluded item set. */
    private function notInExcludedSet(string $column, string $alias): string
    {
        return $this->excludedItemSetIds
            ? " AND NOT EXISTS (SELECT 1 FROM item_item_set {$alias} WHERE {$alias}.item_id = {$column}
                AND {$alias}.item_set_id IN (" . self::idList($this->excludedItemSetIds) . '))'
            : '';
    }

    /**
     * The ids not looked up before, marking them as looked up — an id that
     * matches no row (a deleted property) is not queried again either.
     *
     * @param int[] $ids
     * @param array<int,true> $seen
     * @return int[]
     */
    private static function unseen(array $ids, array &$seen): array
    {
        $missing = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $missing[] = $id;
            }
        }
        return $missing;
    }

    /** @param int[] $ids */
    private static function idList(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }
}
