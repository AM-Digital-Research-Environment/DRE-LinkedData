<?php
declare(strict_types=1);

namespace DRELinkedData\Projection;

use DRELinkedData\Rdf\Format;
use DRELinkedData\Rdf\Iri;

/**
 * Every IRI the module mints, in one place.
 *
 *   {base}/resource/{id}           the thing (item, item set or media) — 303s
 *   {base}/resource/{id}.{ext}     the RDF document describing it
 *   {site}                         the dataset's site (its foaf:homepage)
 *   {site}/item/{id}               its record page on that site (also
 *                                  item-set/{id}, media/{id}): foaf:isPrimaryTopicOf
 *   {base}/linked-data/void        the VoID/DCAT description (+ .ttl/.nt/.jsonld/.rdf)
 *   {base}/linked-data/void#dataset   the dataset itself
 *   {base}/linked-data/void#sparql    the SPARQL endpoint, as a DCAT data service
 *   {base}/linked-data/dump.nt.gz  the full N-Triples dump
 *   {base}/linked-data/dump.nq.gz  the same, as N-Quads in one named graph per kind
 *   {base}/linked-data/void#graph-{key}   one of those graphs, a subset of the dataset
 *   {base}/linked-data/void#class-{name}  the resources of one class (void:classPartition)
 *
 * Resource ids are Omeka's: the sync never deletes or renumbers items, so they
 * are stable, and the site slug is kept out of the identifier on purpose — a
 * renamed site must not change what every resource is called. Record pages do
 * carry the slug; they are pages, not identifiers. {site} is `{base}/s/{slug}`,
 * which assumes Omeka is served at the root of the base URI (as AMIRA is),
 * unless DRE Site URLs gives the site another address (its own host, or no
 * `/s/`): then it is that address, so a page link names the page and not a
 * redirect to it. The identifiers stay on the base either way.
 */
final class UriScheme
{
    private readonly string $base;

    private ?string $slug = null;
    private bool $slugResolved = false;

    /**
     * @param (\Closure():?string)|null $siteSlug the dataset's site's slug,
     *        resolved on first use (a 404 never pays for the lookup); null
     *        when record pages are unknown
     * @param (\Closure(string):?string)|null $siteUrl a site's base URL as DRE
     *        Site URLs gives it, or null where pages stay at `{base}/s/{slug}`
     *        (the module is absent, or its rules are off)
     */
    public function __construct(
        string $base,
        private readonly ?\Closure $siteSlug = null,
        private readonly ?\Closure $siteUrl = null,
    ) {
        $this->base = rtrim(trim($base), '/');
    }

    public function base(): string
    {
        return $this->base;
    }

    public function resource(int $id): Iri
    {
        return new Iri($this->base . '/resource/' . $id);
    }

    public function resourceDocument(int $id, Format $format): string
    {
        return $this->base . '/resource/' . $id . '.' . $format->value;
    }

    public function resourceSpace(): string
    {
        return $this->base . '/resource/';
    }

    /**
     * The record page of a resource of the given kind on the dataset's site,
     * or null when there is no site or visitors cannot open it.
     *
     * @param string $kind one of the ResourceDescription kinds
     */
    public function page(int $id, string $kind): ?string
    {
        $slug = $this->siteSlug();
        if ($slug === null || $slug === '') {
            return null;
        }
        return rtrim($this->siteHome($slug), '/') . '/' . ResourceDescription::siteControllerFor($kind) . '/' . $id;
    }

    /**
     * A site's homepage (`{base}/s/{site}`, or the address DRE Site URLs gives
     * it, which ends in `/` for a site at the root of a host). Built on the
     * base, like every other IRI of the VoID description, never on the
     * request's host and scheme.
     */
    public function siteHome(string $siteSlug): string
    {
        $url = $this->siteUrl !== null ? ($this->siteUrl)($siteSlug) : null;
        return $url !== null && $url !== '' ? $url : $this->base . '/s/' . rawurlencode($siteSlug);
    }

    /** A site page (`{site}/page/{page}`). */
    public function sitePage(string $siteSlug, string $pageSlug): string
    {
        return rtrim($this->siteHome($siteSlug), '/') . '/page/' . rawurlencode($pageSlug);
    }

    public function siteSlug(): ?string
    {
        if (!$this->slugResolved) {
            $this->slugResolved = true;
            $this->slug = $this->siteSlug !== null ? ($this->siteSlug)() : null;
        }
        return $this->slug;
    }

    public function voidDocument(?Format $format = null): string
    {
        return $this->base . '/linked-data/void' . ($format ? '.' . $format->value : '');
    }

    public function dataset(): Iri
    {
        return new Iri($this->voidDocument() . '#dataset');
    }

    public function distribution(): Iri
    {
        return new Iri($this->voidDocument() . '#dump');
    }

    /** The dump's SHA-256 checksum node (spdx:Checksum). */
    public function distributionChecksum(): Iri
    {
        return new Iri($this->voidDocument() . '#dump-sha256');
    }

    /** The SPARQL endpoint as a dcat:DataService (the endpoint URL itself is configured). */
    public function sparqlService(): Iri
    {
        return new Iri($this->voidDocument() . '#sparql');
    }

    /** The dataset's contact point (vcard:Kind). */
    public function contactPoint(): Iri
    {
        return new Iri($this->voidDocument() . '#contact');
    }

    public function linkset(string $authority, string $predicate): Iri
    {
        $local = preg_replace('~^.*[/#]~', '', $predicate) ?: 'link';
        return new Iri($this->voidDocument() . '#links-' . rawurlencode($authority) . '-' . rawurlencode($local));
    }

    /** The node standing for another dataset our linksets point into. */
    public function linkTarget(string $authority): Iri
    {
        return new Iri($this->voidDocument() . '#dataset-' . rawurlencode($authority));
    }

    public function dump(): string
    {
        return $this->base . '/linked-data/dump.nt.gz';
    }

    public function dumpNquads(): string
    {
        return $this->base . '/linked-data/dump.nq.gz';
    }

    /** The N-Quads dump as a dcat:Distribution. */
    public function nquadsDistribution(): Iri
    {
        return new Iri($this->voidDocument() . '#dump-nquads');
    }

    public function nquadsChecksum(): Iri
    {
        return new Iri($this->voidDocument() . '#dump-nquads-sha256');
    }

    /**
     * A named graph of the N-Quads dump, which is also the VoID subset that
     * describes it: its name dereferences to its description.
     */
    public function graph(string $key): Iri
    {
        return new Iri($this->voidDocument() . '#graph-' . rawurlencode($key));
    }

    /** The partition of the dataset holding the resources of one class. */
    public function classPartition(string $name): Iri
    {
        return new Iri($this->voidDocument() . '#class-' . rawurlencode($name));
    }

    /**
     * The thumbnail Omeka derived from a media: always JPEG, at files/{size}/.
     * Medium (Omeka's 400px default) is the one a card or a list shows.
     */
    public function thumbnailFile(string $storageId, string $size = 'medium'): Iri
    {
        return new Iri($this->base . '/files/' . rawurlencode($size) . '/' . rawurlencode($storageId) . '.jpg');
    }

    public function originalFile(string $storageId, ?string $extension): Iri
    {
        $extension = trim((string) $extension);
        return new Iri($this->base . '/files/original/' . rawurlencode($storageId)
            . ($extension !== '' ? '.' . rawurlencode($extension) : ''));
    }
}
