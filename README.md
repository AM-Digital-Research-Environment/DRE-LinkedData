# DRE Linked Data

[![CI](https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/actions/workflows/ci.yml/badge.svg)](https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/AM-Digital-Research-Environment/DRE-LinkedData?sort=semver&label=release)](https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/releases/latest)
[![Omeka S ^4.2.1](https://img.shields.io/badge/Omeka%20S-%5E4.2.1-3b5f7d)](https://omeka.org/s/)
[![PHP >= 8.2](https://img.shields.io/badge/PHP-%E2%89%A5%208.2-777bb4)](https://www.php.net/)
[![Licence: GPL-3.0-or-later](https://img.shields.io/badge/licence-GPL--3.0--or--later-009260)](LICENSE)

Linked Open Data for the **Africa Multiple DRE** Omeka S instance
([data.africamultiple.uni-bayreuth.de](https://data.africamultiple.uni-bayreuth.de)).

Omeka already returns RDF from its API (`/api/items/44460?format=turtle`), but that is the
platform's internal model rather than publishable Linked Data:

- subjects are API URLs;
- record pages do not answer RDF clients;
- `o:owner` and `o:resource_template` sit beside the metadata;
- the Wikidata, GND and Library of Congress identifiers the sync stores are plain
  `dcterms:identifier` values, which no generic client follows.

This module publishes the same records properly:

- **A permanent URI for every public resource** — `/resource/{id}` — that sends browsers to
  the record page and RDF clients to Turtle, N-Triples, JSON-LD or RDF/XML.
- **A clean RDF projection** of each record, with identity links to the authorities.
- **A full dump** as gzipped N-Triples, ready to load into a triplestore such as Apache Jena
  Fuseki or Oxigraph, and the same statements as N-Quads with one named graph per kind of
  record (research items, publications, persons, places, …).
- **A VoID/DCAT description** of the dataset for Linked Data tools and data catalogues,
  advertising a SPARQL endpoint loaded from the dump when one is configured.
- **A "Linked open data" page block** that explains all of it to visitors, in the DRE theme,
  and runs SPARQL queries in place.

It sits in the DRE module family alongside `DRESearch`, `DRESeo` and `DreVisualizations`. It
has no third-party Composer dependencies, creates no database tables, needs no theme edits
and runs no triplestore of its own.

---

## Resource URIs

```
https://data.africamultiple.uni-bayreuth.de/resource/44460          the item itself
https://data.africamultiple.uni-bayreuth.de/resource/44460.ttl      Turtle
https://data.africamultiple.uni-bayreuth.de/resource/44460.nt       N-Triples
https://data.africamultiple.uni-bayreuth.de/resource/44460.jsonld   JSON-LD
https://data.africamultiple.uni-bayreuth.de/resource/44460.rdf      RDF/XML
```

`/resource/{id}` follows the W3C [Cool URIs](https://www.w3.org/TR/cooluris/) 303 pattern.
It content-negotiates on `Accept`:

- a browser is redirected to the record page, `https://…/s/amira/item/44460` (item sets go to
  `/s/amira/item-set/{id}`, media to `/s/amira/media/{id}`);
- an RDF client is redirected to the document in the format it named. When a client accepts
  several formats equally, Turtle wins and RDF/XML comes last. A client that names only
  `application/json` gets JSON-LD, and `text/n3` or `application/x-turtle` get Turtle; these
  aliases never win a tie against a registered RDF type;
- a client that accepts none of these (only `application/xml`, say) gets
  `406 Not Acceptable` with the list of available types, not a page it cannot read.

`/resource/{id}/` (with a trailing slash) is a `301` to `/resource/{id}`.

The same works from the record pages themselves: item and media pages, and item-set pages
(which Omeka routes as a filtered item browse, `site/item-set`). An RDF `Accept` header gets
a `303` to the resource's document, and every one of these pages advertises the four
documents with `<link rel="alternate">`:

```bash
curl -L -H "Accept: text/turtle" https://data.africamultiple.uni-bayreuth.de/resource/44460
curl -L -H "Accept: application/ld+json" https://data.africamultiple.uni-bayreuth.de/s/amira/item/44460
curl -L -H "Accept: text/turtle" https://data.africamultiple.uni-bayreuth.de/s/amira/item-set/18
```

### HTTP behaviour

- **Absolute redirects.** Every `Location` is absolute and built on the configured base URI.
- **CORS.** Every response of the module (documents, `303`, `301`, `404`, `406`, the dump),
  and the record pages' RDF `303`, carry `Access-Control-Allow-Origin: *` and
  `Access-Control-Expose-Headers: ETag, Link, Content-Location`.
- **Link headers.** A document links the same description in the other three formats
  (`rel="alternate"` with `type`) and the resource it describes (`rel="describes"`, RFC 6892).
  `/linked-data/void` does the same for the dataset.
- **Content types.** `text/turtle; charset=utf-8`, `application/n-triples`,
  `application/ld+json` and `application/rdf+xml`. N-Triples and JSON-LD are UTF-8 by
  definition and take no `charset` parameter.
- **Caching.** `ETag`, `Last-Modified` and `Cache-Control: public, max-age=300`, with `304`
  for a matching `If-None-Match`. `If-Modified-Since` alone never earns a `304`: a document
  also changes when a linked resource turns private, a media is added or the licence
  changes, none of which moves the resource's own modification date.
- **No session.** Omeka starts the PHP session during bootstrap, before any route is known,
  so it cannot be skipped. For the module's responses (and the record pages' RDF `303`) it is
  closed without being written, and the `Set-Cookie`, `Expires: Thu, 19 Nov 1981…`,
  `Pragma: no-cache` and session `Cache-Control` headers are removed before the response is
  sent. RDF clients get no cookie, and caches see only the module's own `Cache-Control`.

The id is Omeka's own. The sync never deletes or renumbers items, so ids are stable. The site
slug is deliberately kept out of the identifier: renaming the site must not rename every
resource. A resource that is missing or not public is a 404 on every route.

## What the RDF contains

Each document describes one resource, plus a few statements about the document itself
(`foaf:primaryTopic`, `dcterms:modified`, `void:inDataset` and the licence, if one is set).
The resource is `foaf:isPrimaryTopicOf` its record page on the dataset's site
(`https://…/s/amira/item/44460`), and that page is `dcterms:modified` when the record last
changed. Both statements are also in the dump, so each resource there carries its own
modification date.

| | Omeka's `?format=turtle` | This module |
|---|---|---|
| Subject and link IRIs | `/api/items/{id}` | `/resource/{id}` |
| Omeka bookkeeping (`o:owner`, `o:resource_template`, `o:is_public`, …) | included | dropped |
| Title | `o:title` | `rdfs:label` (plus the original property), from public values only; also `foaf:name` for persons, organisations, groups, research sections and projects |
| Wikidata / GND / LCSH identifiers | `dcterms:identifier` holding the URI | `dcterms:identifier` as a string (its range is `rdfs:Literal`), plus `owl:sameAs` / `skos:exactMatch` |
| Other URIs in `dcterms:identifier` (YouTube playlists, GEPRIS) | `dcterms:identifier` holding the URI | `dcterms:identifier` as a string, plus `rdfs:seeAlso` the URI |
| Item-set membership | `o:item_set` | `schema:isPartOf` |
| Media | `o:media` | `schema:associatedMedia`; the media states `schema:contentUrl`, `schema:thumbnailUrl`, `schema:encodingFormat` and the work it encodes |
| Authority Resources | `fabio:AuthorityFile` | `skos:Concept`, with `skos:prefLabel`, `skos:altLabel` (each literal `dcterms:alternative`) and `skos:inScheme` (its item sets, which are typed `skos:ConceptScheme`) |
| A person's institution (`dcterms:isPartOf` an organisation) | `dcterms:isPartOf` | `dcterms:isPartOf`, plus `org:memberOf` |
| Items with no class | no `rdf:type` | `schema:CreativeWork` |
| Research items (template 10) | no `rdf:type` | `schema:CreativeWork`, `dre:ResearchItem` and the DCMI Type of their Type of Resource (`dctype:Text`, `dctype:Sound`, …) |
| Role links (`marcrel:aut`, `marcrel:rtm`, `marcrel:spn`, … to a person or organisation) | one value per role | the role, plus `dcterms:creator` (creator roles) or `dcterms:contributor` (every other role) |
| `bibo:authorList`, `bibo:editorList` | one value per person | an `rdf:List` in Omeka's order, on hash IRIs (`/resource/{id}#authorList-1`, …), plus `dcterms:creator` / `dcterms:contributor` for each linked person |
| DOIs | `bibo:doi` holding a `https://doi.org/` URL | the bare DOI in `bibo:doi`, plus `schema:sameAs` its `https://doi.org/` IRI |
| Full text and transcripts (`bibo:content`) | included | dropped |

**Titles.** `rdfs:label` (and a concept's `skos:prefLabel`) is the first public value of
the resource template's title property, or of `dcterms:title` when the template sets none,
which is the rule Omeka applies to fill its `resource.title` column. That column itself is
never used: before 4.3.0 Omeka filled it from the first title value even when the value was
private, and titles stored then stay until the record is saved again. A resource with no
public title gets no label. Persons, organisations, groups, research
sections and projects state the same title as `foaf:name` too, the name FOAF-aware clients
ask for (`projection.name_classes`). A concept's literal alternative titles are its
`skos:altLabel`s, with their language tags: a licence's long title, a language's ISO 639-3
code (`projection.concept_alt_labels`).

**Affiliations.** A person's `dcterms:isPartOf` an organisation is their institution, past or
present: the data carries no dates. It is also stated as `org:memberOf` (W3C Organization
Ontology), which makes no claim that the membership is current, where `schema:affiliation`
would. Configured as `projection.derived_links`: a property, the subject and target classes,
and the predicate to add.

**Identifiers.** `dcterms:identifier` has a literal range, so a URI stored there is published
as a string, and its label beside it when it has one (`"GND 124120881"`, `"sh85149367"`).
The link itself is not lost: an allowlisted authority URI becomes an identity link (below),
and any other URI `rdfs:seeAlso`.

**Values.** Language tags are kept when they are well-formed. Numeric Data Types values
are typed at their stored precision: `xsd:gYear`, `gYearMonth`, `date`, `dateTime`,
`integer` or `duration`, and only when they are real calendar values (`2021-02-31` stays a
plain literal). Intervals (`numeric:interval`, `1975-03/1980`) have no XSD type: an
interval of two calendar dates is EDTF level 0 and is typed
`<http://id.loc.gov/datatypes/edtf/EDTF>`, with its stored lexical form, and anything else
(a time, an open end) stays a plain literal. An EDTF literal is not comparable in SPARQL, so
the period of a project or a research section (`dcterms:temporal`) also gives
`schema:startDate` and `schema:endDate`, each typed at its own precision
(`projection.interval_bounds`). A record's `dcterms:created` range keeps the literal alone:
its bounds would need a node of their own. `geo:lat` and `geo:long` are `xsd:decimal` when they are
numbers.

**Visibility.** A resource is published when it is public, and a media only when its item
is public too. Values must be public themselves. A link to a resource that is not visible is
dropped entirely rather than turned into a literal, so not even a private item's id leaks.

**Full texts.** `bibo:content` (publication full texts, podcast and video transcripts) is
not projected. The licence on the documents and the dump covers the metadata, which is not
true of the works themselves, and one thesis would otherwise make an 880 KB document.

**Belt and braces.** `dre:mongoId`, `dre:security` and `dre:bitstream` are never published,
even when a value is marked public by mistake. An uploaded file's original name and a
sideloaded file's server path are never published either.

**Identity links.** URI values of `dcterms:identifier` are checked against an allowlist of
authorities (`config/identity-authorities.php`). The canonical entity IRI is added beside the
original value:

| Authority | Stored as, for example | Linked as |
|---|---|---|
| Wikidata | `http://www.wikidata.org/entity/Q408`, `https://www.wikidata.org/wiki/Q707283` | `http://www.wikidata.org/entity/Q…` |
| Library of Congress | `http://id.loc.gov/authorities/subjects/sh85149367` | the same, without `.html` |
| GND | `https://d-nb.info/gnd/124120881` | the same |
| VIAF, ORCID, ISNI, ROR, GeoNames | their usual URL forms | their entity IRIs |
| OpenAlex | `https://openalex.org/W2741809807`, `…/works/W…`, `…/authors/A…` | `https://openalex.org/W…` (works, authors and its other entities) |

The patterns are tolerant of how a URI was typed and strict about what it names: http or
https, the host in any case, the `www.`, `m.` or `sws.` host the authority itself uses and a
trailing slash are all accepted, while the id is case-sensitive and a query or fragment is
no match. The link is always the authority's canonical IRI. A literal is never a link, even
one that spells an authority URL or a bare Wikidata id.

DRE SEO carries a byte-identical copy of `config/identity-authorities.php` for the JSON-LD
`sameAs` it builds when this module is absent, so a record's `sameAs` does not change the day
this module is switched on. Both repositories run the same cases
(`tests/fixtures/identity-links.json`) through their own code and pin the sha256 of both
files: change them here, copy them to DRE SEO, and update the pins on both sides.

The predicate is `owl:sameAs` for entities: persons, places, organisations and journals.
Items on the Authority Resource template (template 6: subjects, languages, genres) are
concepts, so they get `skos:exactMatch`. Other identifiers stored on authority items, such
as YouTube playlist and GEPRIS URLs, stay plain identifiers: they are related, not the same
thing.

DOIs are handled apart from these identity links: `bibo:doi` takes a bare DOI, so a stored
`https://doi.org/…`, `http://dx.doi.org/…` or `doi:…` value is published as the DOI itself,
with `schema:sameAs` to its resolver IRI. Those links form a VoID linkset of their own. The
DOI literal is percent-decoded; in the IRI, `#`, `?` and `%` stay encoded, so a DOI containing
them never turns into a fragment or a query.

Value annotations (such as a contributor's affiliation for one item) are not projected yet.

### Kinds of record and how they link

Every record has the same kind of URI, `/resource/{id}`, whatever it is: kind is said by
class, and in the N-Quads dump by named graph, never by the identifier. (Authority records
get merged, so their Omeka ids are not the stable identifiers a typed URI such as
`/person/{id}` would promise; those are left to the cluster's future central registry.)

| Records | Classes | Named graph |
|---|---|---|
| Research items | `schema:CreativeWork`, `dre:ResearchItem`, a DCMI Type | `research-items` |
| Publications | `fabio:JournalArticle`, `fabio:Book`, `fabio:BookChapter`, … | `publications` |
| Persons | `foaf:Person` | `persons` |
| Organisations | `foaf:Organization` | `organisations` |
| Research sections | `frapo:ResearchGroup` | `research-sections` |
| Projects | `foaf:Project` | `projects` |
| Subjects, languages, genres and other concepts | `skos:Concept` | `concepts` |
| Places | `dcterms:Location` | `places` |
| Journals and series | `bibo:Journal`, `bibo:Series` | `venues` |
| Podcasts, videos, Cluster Chronicles | `fabio:AudioDocument`, `bibo:AudioVisualDocument`, `fabio:Essay`, … | `podcasts`, `videos`, `chronicles` |
| Item sets | `dctype:Collection` | `item-sets` |
| Media | `schema:MediaObject` | `media` |

The links between records, all to other `/resource/{id}` IRIs:

| Predicate | From → to |
|---|---|
| `dcterms:creator`, `dcterms:contributor` | record → person or organisation, whatever the role |
| `marcrel:*` (54 roles on research items: `aut`, `rtm`, `ivr`, `spn`, …) | record → person or organisation, the precise role |
| `bibo:authorList`, `bibo:editorList` | publication → ordered list of persons |
| `dcterms:isPartOf` | research item → project; project → research section; publication → journal, book or series; place → country; person → institution |
| `org:memberOf` | person → institution, the affiliation (also `dcterms:isPartOf`) |
| `dcterms:subject` | record → concept, or the person, organisation or place it is about |
| `dcterms:spatial`, `dcterms:provenance` | record → place of origin; research item → where it is held |
| `frapo:isFundedBy` | record or project → funder |
| `dcterms:type`, `dcterms:language`, `dcterms:format`, `dcterms:audience` | record → concept |
| `foaf:member`, `dcterms:creator` on a project | project or section → members, principal investigators |
| `owl:sameAs`, `skos:exactMatch` | entity or concept → Wikidata, GND, LoC, ORCID, … |

The page block shows the same tables, with example queries that follow these links.

**Generic agent links.** A role property links a person through the role it was catalogued
under, so "everything linked to this person" would need every role code. Any property of a
role vocabulary (`agent_roles.property_namespaces`: the MARC relators) that links a visible
resource of an agent class (`foaf:Person`, `foaf:Organization`, `foaf:Group`, `foaf:Agent`)
is also stated as `dcterms:creator` when the role is one of the 23 the Library of Congress
lists in its RDA Creator collection (`aut`, `cre`, `art`, `cmp`, `pht`, `ive`, `ivr`, …;
checked on id.loc.gov on 25 November 2026), and as `dcterms:contributor` otherwise, since LoC
declares every relator a subproperty of `dc:contributor`. A link to anything else (a place of
publication, `marcrel:pup`) or a literal name gets no generic statement. A person who is
listed in `bibo:authorList` and holds `marcrel:aut` gets one `dcterms:creator`, not two.

**Research-item classes.** Research items carry no resource class in Omeka. Items on the
templates of `template_classes` (template 10) get `dre:ResearchItem`, declared in the
[`dre:` ontology](https://data.africamultiple.uni-bayreuth.de/ontology/dre) (maintained in
omeka-s-docker, `deploy/amira/vocabularies/build_dre_vocabulary.py`), and their Type of
Resource maps to a DCMI Type (`type_classes`): Text, Manuscript and Bibliography to
`dctype:Text`, Image to `dctype:StillImage`, Moving image to `dctype:MovingImage`, Audio to
`dctype:Sound`, Cartographic and Notated music to `dctype:Image`, Artefact to
`dctype:PhysicalObject`, Dataset and Collection to their namesakes. Digital, Multimedia,
Mixed material, Tactile and Unspecified have no single DCMI Type and add none.
`schema:CreativeWork` stays.

## The dump

**Modules → DRE Linked Data → Configure → "Generate the dump now"** starts a background job
that writes every public resource to `files/dre-linked-data/dump.nt.gz`, served at
`/linked-data/dump.nt.gz`, and the same statements to `files/dre-linked-data/dump.nq.gz`,
served at `/linked-data/dump.nq.gz`. The same run is available from the command line (below).

**Named graphs.** The N-Quads dump puts each resource, with every triple it is the subject
of, in the graph of its kind (the table under [Kinds of record](#kinds-of-record-and-how-they-link)).
Media and item sets go by their type; an item goes to the first graph that names its
template, else the first that names one of its item sets (publications: item set 29918,
since their templates grow with each EPrints type), else `other`. The mapping is
`dump.graphs` in `config/module.config.php`. A graph is named
`/linked-data/void#graph-{name}`, which is also the VoID subset describing it. Each triple
is in exactly one graph, so the union of the graphs is the N-Triples dump, and a store that
reads its default graph as that union (Oxigraph's `--union-default-graph`, Fuseki's
`tdb2:unionDefaultGraph true`) answers every query written for the N-Triples dump unchanged.

- **Batching.** Resources are read in id-ordered batches of 250, so memory stays flat.
- **Atomic swap.** The file is written beside the old one and swapped in only when complete,
  so downloads never see half a dump. "Complete" is checked: the finished file is read back
  and must hold every statement written to it, so a run that a full disk cuts short fails
  and leaves the previous dump in place.
- **No overlap.** A lock stops two runs overlapping.
- **Stopping.** "Attempt stop" in Admin → Jobs abandons a run and leaves the previous dump
  in place.

Resource documents are always live. The dump and the figures in the VoID description are
not: like DRE Search's index and DRE Visualizations' precompute, **regenerate after a sync.**

**Knowing when it is stale.** Every create, update or delete of an item, item set or media
(through the admin, the API or the sync) is counted. The count goes into one setting
(`dre_ld_changes`), written once per request or job however many resources it touched. The
admin status panel and the page block then say *"Dump is out of date (N changes since …)"*
until the next dump. A save counts when the record is in the dataset after it or was before
it, so a record that is withdrawn (made private, moved to another site, deleted) counts, and
a private record or another site's does not. Changes are compared with the time the dump
*started*, so one made while a dump runs still counts. The count is approximate when several
writers save at once; the date and the verdict are not.

Some writes reach the database without an event: Omeka's job that assigns a site's items, a
new default site, a changed `scope`. For those, `state.json` keeps a fingerprint of the ids
in the dump (`membership`), and the admin status panel and `--if-stale` compare it with the
ids published now. The page block does not, since it would cost every visitor a pass over the
ids.

**From the command line or cron.** `scripts/generate-dump.php` bootstraps Omeka and runs the
generator synchronously:

```bash
# in the Docker image, as the web server's user
su -s /bin/sh www-data -c 'php /var/www/html/modules/DRELinkedData/scripts/generate-dump.php'

# only when something changed since the last dump, or other records are
# published than it holds (for a nightly cron)
php modules/DRELinkedData/scripts/generate-dump.php --if-stale --quiet

# elsewhere
php generate-dump.php --omeka-path=/path/to/omeka-s
```

Run it after the MongoDB2OmekaS sync, or from cron with `--if-stale`. It needs the base URI
to be configured. Exit codes: `0` written (or up to date), `1` failed, `2` bad invocation
(not an Omeka root, module inactive, no base URI), `3` another run holds the lock. Run it as
the user the web server runs as, so the files it writes stay replaceable by the admin job.

**Swapping in.** The new state (`state.json`) is written first, then the N-Quads dump, the
N-Triples dump and the state are renamed into place one right after the other.
`state.json` keeps `sha256` (the N-Triples dump) and adds `nquads_sha256` and `nquads_bytes`,
flat keys a shell loader can read as it reads `sha256`. The renames hold an exclusive lock
on `.publish.lock`, and the download route reads the state and opens the file under its
shared side, so the download's `ETag`, the dump's SHA-256, always belongs to the file it
streams, even when two dumps have the same size. The route releases the lock before it
streams, and the run lock is a separate file, so downloads go on while a dump is generated.

To load the dump into Apache Jena Fuseki (Jena reads `.gz` directly):

```bash
tdb2.tdbloader --loc /fuseki/databases/amira amira-linked-data.nt.gz
# or, keeping the graphs apart (set tdb2:unionDefaultGraph true on the dataset)
tdb2.tdbloader --loc /fuseki/databases/amira amira-linked-data.nq.gz
```

### Serving it over SPARQL

The module does not run a triplestore. To offer a SPARQL endpoint, run one beside Omeka,
load it from the dump, and reload it when `state.json` changes. Its `sha256` identifies the
dump, so compare that rather than the file's timestamp. Then put the endpoint's public
address in the **SPARQL endpoint** setting. The
[omeka-s-docker](https://github.com/AM-Digital-Research-Environment/omeka-s-docker) template
ships one as an opt-in service: Oxigraph, read-only, with no network of its own, reloaded
automatically (`deploy/amira/README.md`, "SPARQL endpoint"). It loads the N-Triples dump; to
serve the named graphs it must load `dump.nq.gz` when `state.json` names `nquads_sha256`,
and start Oxigraph with `--union-default-graph` so queries without `GRAPH` still see
everything. Having no network, it cannot
run federated queries: a `SERVICE` clause fails. Wikidata's query service can still reach
it the other way, from its side, once the endpoint is on its federation allowlist.

## Dataset description (VoID / DCAT)

`/linked-data/void` serves Turtle by default, or the format asked for. `.ttl`, `.nt`,
`.jsonld` and `.rdf` force one, and `/.well-known/void` redirects there. A browser (an
`Accept` that prefers `text/html`) is sent with a `303` to the public site page carrying the
"Linked open data" block, if there is one; without such a page it gets Turtle like everyone
else. The negotiated response names its format-specific URL in `Content-Location`. The
description covers:

- **The description itself.** The document served (`/linked-data/void`, `void.ttl`, …) is a
  `void:DatasetDescription` whose
  `foaf:primaryTopic` is the dataset, with `dcterms:modified` (the last dump) and a licence of
  its own, CC0 by default (`dataset.description_licence`): catalogues copy it, whatever
  licence the data carries.
- **Dataset node.** One node typed both `void:Dataset` and `dcat:Dataset`, with title and
  description (tagged `@en`), a few `dcat:keyword`s (`@en`, from the `dataset.keywords`
  config), publisher, licence, landing page, `dcterms:issued` (the first dump ever
  published, carried from run to run in the dump state) and `dcterms:modified` (the latest).
- **DCAT-AP profile.** `dcterms:language`, `dcat:theme`, `dcterms:accrualPeriodicity` and
  `dcterms:spatial` from the `dataset.languages`, `themes`, `accrual_periodicity` and
  `spatial` config keys, each a list of IRIs (the EU vocabularies for the first three, a
  place for the last). They are editorial choices, so the shipped configuration sets none, and
  nothing is stated while they are empty.
- **Contact point.** With a contact email configured, `dcat:contactPoint` a `vcard:Kind`
  with `vcard:hasEmail <mailto:…>`. Nothing is stated without one.
- **SPARQL endpoint.** With an endpoint configured, `void:sparqlEndpoint` on the dataset,
  and a `dcat:DataService` (`#sparql`) with its `dcat:endpointURL`, `dcat:servesDataset` the
  dataset and `dcterms:conformsTo` the SPARQL 1.1 Protocol. Nothing is stated without one.
- **Resolution.** The URI space (`void:uriSpace`), the supported formats, and an example
  resource (the most richly described item).
- **Figures from the last dump.** `void:triples`, `void:entities`, the vocabularies used,
  and a `void:classPartition` per class (`#class-Person`, …) with its `void:class` and the
  number of resources typed with it, counted by the dump run.
- **Distribution.** A `dcat:Distribution` for the dump, with media type, compression,
  byte size and its SHA-256 as an `spdx:Checksum` (`spdx:checksumValue` typed
  `xsd:hexBinary`), as DCAT 3 recommends, and a second one (`#dump-nquads`) for the N-Quads
  dump. `void:dataDump` names the N-Triples dump only: VoID reads several dumps as parts of
  one dataset, and these two are copies.
- **Named graphs.** Each graph of the N-Quads dump is a `void:subset` of the dataset whose
  node is the graph's name (`#graph-research-items`, …), with its title, `void:triples` and
  `void:entities`.
- **Linksets.** One `void:Linkset` per authority and predicate, with its link count. Its
  `void:objectsTarget` is a `void:Dataset` node for the authority (`#dataset-wikidata`, …)
  with a title, a homepage and the authority's `void:uriSpace`.

## The page block

Add **Linked open data** to a site page (a "Data access" page, say). It shows:

- the dataset's figures;
- the download, with its checksum, and the N-Quads download beside it;
- the VoID links;
- how resource URIs work, with a worked example and a `curl` line;
- with a SPARQL endpoint configured, a query form: the endpoint, seventeen example queries
  that follow the links (everything linked to a person whatever the role, the records of a
  project and who worked on them, projects running in a given year, projects by research section, records about a subject,
  subjects that occur together, places of origin with coordinates, where research items are
  held, research items by type, publications with their authors, Wikidata matches by class,
  people with an ORCID iD and their institutions, the named graphs, …), a query editor, and the results as a
  table, with CSV and JSON downloads;
- how the data is modelled: the kinds of record with their classes and named graphs, and
  the predicates that link them (in a narrow column, each row is stacked so a long CURIE
  keeps the full width);
- the linksets and the vocabulary list.

Before the first dump it says so, and still explains the per-resource route, which already
works. Editors can set a heading, pick the example resource and write an introduction, which
that page then shows instead of the configured dataset description: a page in another language
needs its own, since the configured text is one for every site and is what the RDF states.

The query form works without JavaScript: it sends the query to the endpoint with GET and the
browser shows the raw results. `asset/js/dre-linked-data.js` runs it in place instead. It
POSTs the query, draws the first 500 rows (the downloads carry them all), turns `http(s)`
IRIs into links, and follows the DRE asynchronous-state contract (DRE-theme
`docs/DESIGN-INTEGRATION.md`): one persistent `role="status"` node, `aria-busy` only while a
query runs, *Loading…*, an error with *Try again*, and a quiet message with no retry when the
endpoint is unavailable. Technical detail goes to the console, except the endpoint's own
message about a query it rejected, which is how a visitor finds the mistake. A CSV or JSON
download leaves the results as they are; whether it started or failed is announced by the
status node and shown in a note beside the buttons.

The block is built entirely on the DRE theme's design tokens. It uses colour, type,
spacing, radius and motion tokens and reuses the theme's own `.button`, `.btn--secondary`,
field, `pre` and table styles. Every `var()` fallback is the theme's own value, so it reads
correctly in light and dark mode. It lays out by container query from 320px up.
`composer lint:tokens` holds it to the shared rule set vendored from DRE-theme.

When the data has changed since the dump was taken, the block says so ("Dump is out of
date (N changes since …)"), and that every resource URI already serves the current data.
An editor-chosen example resource that is not public is ignored in favour of the dump's.

## View helper contract (for the theme and DRE SEO)

`dreLinkedData` is a shared contract with DRE-theme and DRE SEO. Both guard on the helper
(`$this->getHelperPluginManager()->has('dreLinkedData')`, in a `try`) and behave as before
when the module is absent or older.

```php
$this->dreLinkedData($resource);
// [] when the resource is not public (a media of a private item is not public either)
// or is not an item, item set or media. Otherwise:
[
  'uri'       => 'https://data.africamultiple.uni-bayreuth.de/resource/41980',
  'page'      => 'https://data.africamultiple.uni-bayreuth.de/s/amira/item/41980', // null without a site
  'sameAs'    => ['http://www.wikidata.org/entity/Q1', 'https://d-nb.info/gnd/…', 'https://doi.org/10.…'],
  'downloads' => [
     ['label' => 'Turtle',    'type' => 'text/turtle',           'url' => '…/resource/41980.ttl'],
     ['label' => 'N-Triples', 'type' => 'application/n-triples', 'url' => '…/resource/41980.nt'],
     ['label' => 'JSON-LD',   'type' => 'application/ld+json',   'url' => '…/resource/41980.jsonld'],
     ['label' => 'RDF/XML',   'type' => 'application/rdf+xml',   'url' => '…/resource/41980.rdf'],
  ],
]
```

- **`uri`** is the persistent identifier: what citations, `cite-as` and the displayed
  "Permanent link" use.
- **`page`** is the HTML record page on the dataset's site (`/s/{slug}/item|item-set|media/{id}`),
  absolute, on the configured base URI. The RDF states it as `foaf:isPrimaryTopicOf`.
  `null` when there is no such site, or while it is private.
- **`sameAs`** lists exactly the identity links the RDF states for the resource: the canonical
  `owl:sameAs` and `skos:exactMatch` targets of its allowlisted authority identifiers, and the
  `https://doi.org/…` IRI of each DOI, in value order, without duplicates. `[]` if none. It is
  one query per resource, remembered for the request.
- **`downloads`** keeps its first three entries as they always were; RDF/XML is appended as
  the fourth. Consumers that show three formats can slice.
- **`distributions`** (in `dataset()`) starts with the N-Triples dump as it always has; from
  0.8.0 the N-Quads dump follows it as a second entry, of type `application/n-quads`, once a
  dump has been written with it.

```php
$this->dreLinkedData();            // no argument: the helper itself
$this->dreLinkedData()->dataset(); // the dataset as a whole, built once per request
// [] only if the module cannot describe it (no base URI can be determined). Otherwise:
[
  'uri'         => 'https://…/linked-data/void#dataset',
  'void'        => 'https://…/linked-data/void',
  'landingPage' => 'https://…/s/amira/page/linked-open-data', // the page with the block, or null (0.3.1+)
  'title'       => 'Africa Multiple Interactive Research Atlas (AMIRA)',
  'description' => '…',                    // the dataset description setting
  'licence'     => 'https://creativecommons.org/publicdomain/zero/1.0/', // or null
  'publisher'   => ['name' => '…', 'uri' => 'http://www.wikidata.org/entity/Q141717295' /* or null */],
  'modified'    => '2026-10-14T14:17:01Z', // the dump's generation time, or null
  'triples'     => 186131,                 // or null
  'entities'    => 12617,                  // or null
  'distributions' => [                     // [] until a dump exists
     ['label' => 'N-Triples dump (gzip)', 'url' => 'https://…/linked-data/dump.nt.gz',
      'type' => 'application/n-triples', 'encoding' => 'application/gzip', 'bytes' => 1911482],
  ],
  'sparqlEndpoint' => 'https://…/sparql',  // the configured endpoint, or null (0.4.0+)
]
```

## Installation

Download `DRELinkedData.zip` from the
[latest release](https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/releases/latest)
and unpack it into Omeka's `modules/` directory. The folder must be named `DRELinkedData`
to match the namespace. Then **Admin → Modules → DRE Linked Data → Install**, and configure.

For the Docker deployment, add the release URL to `deploy/amira/modules.txt` in
`omeka-s-docker`. The dump lives under `files/`, which is already a persistent, writable
volume, so no new volume is needed. One web-server change is required for `/.well-known/void`
only. The stock `nginx.conf` denies every dot-path (`location ~ /\.`), so it needs an
exact-match `location = /.well-known/void` handing the request to `/index.php`, which wins
over that regex and opens nothing else. omeka-s-docker's AMIRA overlay ships it
(`deploy/amira/nginx-well-known-void-location.conf`). Every other route reaches Omeka through
the existing `try_files … /index.php`.

**Requirements:** Omeka S `^4.2.1`, PHP `>= 8.2` with `zlib`. CI covers PHP 8.2 and the
production runtime, 8.5, and runs the integration tests on Omeka S 4.2.1 and 4.3.0.

## Configuration

| Setting | Purpose |
|---|---|
| Base URI | The `{base}` of every identifier and record page link. **Set this once to the public `https` address and never change it.** Empty means "the address Omeka is reached at" (since Omeka S 4.3.0, the Server URL in Omeka's own settings when one is set), which is fine for testing but not for publication. The status panel above the form warns while it is empty or `http`. |
| Dataset title / description | For the VoID description and the page block. The title defaults to the site title. |
| Publisher name / URI | `dcterms:publisher`. With only a name, an agent IRI is minted under `/linked-data/void#publisher`. |
| Contact email | Optional. Published as the dataset's `dcat:contactPoint` (a vCard). Nothing is published while this is empty. |
| SPARQL endpoint | Optional. The public address of a read-only SPARQL endpoint loaded from the dump (see [Serving it over SPARQL](#serving-it-over-sparql)). Advertised as `void:sparqlEndpoint` and a `dcat:DataService`, and offered on the page block as a query form with example queries. Nothing is advertised while this is empty. |
| Metadata licence | A licence URI (e.g. `https://creativecommons.org/publicdomain/zero/1.0/`), stated on every document and the dump. **Nothing is claimed while this is empty.** |
| Generate the dump now | Starts the dump job on save. |

Structural choices — excluded terms, authority patterns (kept in
`config/identity-authorities.php`, shared with DRE SEO) and DOI properties, which template
is "concepts", class replacements and the fallback class, the classes added by template and by
Type of Resource, the role vocabularies and creator roles of the generic agent links, list,
decimal and literal-range properties, the classes added to item sets and media, the batch
size, the named graphs of the N-Quads dump, the dataset keywords and DCAT-AP profile, the
names, alternative labels, derived links and interval bounds of the projection —
are in the `dre_linked_data` block of
`config/module.config.php`, overridable key by key from Omeka's `config/local.config.php`.

`scope.site_id` says whose records form the dataset. Left at `null`, it is Omeka's default site
(Admin → Settings), so a new sub-site stays out until it is asked for; a site id names another
site, and `0` publishes every site. Record pages, their content negotiation and the landing page
follow the same site. The record pages of its translations, the sites the Internationalisation
module groups with it, negotiate as well, and lead to the same documents. Making that site private does not move the dataset elsewhere: its public
records stay published, without links to pages nobody can open. When there is no such site,
nothing is published.

`scope.exclude_item_set_ids` withholds whole item sets that belong to
another site of the instance: the sets, their items and those items' media are never
described, dumped or counted, `/resource/{id}` answers 404 for them, and links to them are
dropped like links to private records. The shipped list holds AMIRA's ICDL bibliography
sets (51693 *ICDL Bibliographic Database*, 51694 *GDO Roundtables and Symposia*), so the
separate ICDL site never enters the AMIRA dataset. Lists are appended when Omeka merges
`local.config.php`, so another instance replaces it:

```php
use Laminas\Stdlib\ArrayUtils\MergeReplaceKey;

'dre_linked_data' => ['scope' => ['exclude_item_set_ids' => new MergeReplaceKey([/* ids */])]],
```

## Project layout

```
Module.php                      ACL, record-page conneg listener, alternate links, session
                                release, change counting, config form
config/module.config.php        routes, wiring, and the dre_linked_data instance config
src/Rdf/                        IRI/literal/triple model, prefix map, content negotiation,
                                N-Triples / Turtle / JSON-LD / RDF/XML serialisers
src/Projection/                 OmekaSource (visibility in SQL), ResourceProjector,
                                IdentityLinks, SameAs, UriScheme
src/Dump/                       DumpGenerator (streaming job core), GzipLines (checked output),
                                DumpStore (files, lock, state), GraphMap (named graph of each record),
                                ChangeTracker (is the dump out of date?)
src/Dataset/                    DatasetDescription (VoID/DCAT), DatasetSummary (view model)
src/Controller/                 /resource/*, /linked-data/*, /.well-known/void
src/Job/GenerateDump.php        the background job
src/Site/BlockLayout/           the "Linked open data" page block
src/View/Figures.php            counts and file sizes in the reader's locale
src/View/Helper/LinkedData.php  dreLinkedData($resource) / dreLinkedData()->dataset()
view/                           block template and admin status panel
asset/css/dre-linked-data.css   the block's styles, on the theme's tokens
asset/js/dre-linked-data.js     runs the block's SPARQL form in place
scripts/generate-dump.php       the dump from the command line or cron
scripts/                        design-token lint (rules + table vendored from DRE-theme),
                                version bump, string extraction, catalogue compiler
language/                       translation template, and French (fr.po, compiled to fr.mo) (composer i18n)
tests/                          unit harness, fixtures, Omeka S integration smoke test
tests/js/                       the script's unit tests (node --test, on a small fake DOM)
```

## Development and testing

```bash
composer check                                     # PHP and JS lint, design-token lint, PHP and JS unit tests
OMEKA_PATH=/path/to/omeka-s composer integration   # against a real Omeka S 4.2.1 or 4.3.0
OMEKA_PATH=/path/to/omeka-s composer analyse       # PHPStan level 6, phpstan on the PATH
composer lint:style                                # PSR-12, phpcs on the PATH
```

The integration test builds a small Omeka database in SQLite to prove the visibility SQL
(private items, private values, media of private items, links to any of them). It then
dispatches the controllers through the real routes, checks their status codes and headers,
and parses Turtle, N-Triples, JSON-LD and RDF/XML with EasyRdf and ml/json-ld from Omeka's
vendor tree. The four must yield the identical graph. Record-page negotiation runs on URLs
matched by Omeka's own route table, item-set pages included.

PHPStan analyses `Module.php`, `src/` and the CLI script at level 6 against the same unpacked
Omeka S, through Omeka's own autoloader, so nothing is installed with Composer. CI runs it
in the integration job; there is no baseline.

## Roadmap

- **Value annotations**, as RDF 1.2 triple terms once the triplestores (Fuseki, Oxigraph)
  and the serialisers agree.
- **Typed identifiers** (`/person/…`, `/subject/…`) only once a central registry mints stable
  ones: Omeka's ids for authority records change when records are merged.
- **Wider authority coverage** in the source data (Type of Resource → DCMI Type, languages →
  ISO 639-3), which the identity links will pick up without code changes.
- **Catalogue registration** of the dataset and its SPARQL endpoint: a Wikidata item for
  AMIRA, the Wikidata Query Service federation allowlist, re3data and the LOD Cloud
  ([#6](https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/issues/6)).

## Uninstalling

Uninstall removes the `dre_ld_*` settings (the eight on the form and the change record) and
the `files/dre-linked-data/` directory.
Remove any "Linked open data" page blocks first: Omeka keeps blocks whose layout no longer
exists.

## Citing this module

See [`CITATION.cff`](CITATION.cff); GitHub renders it under "Cite this repository".

## Contributing

See [`CONTRIBUTING.md`](CONTRIBUTING.md) and, for anything that could expose private data,
[`SECURITY.md`](SECURITY.md).

## Licence

[GPL-3.0-or-later](LICENSE).
