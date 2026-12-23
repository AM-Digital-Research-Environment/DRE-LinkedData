# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.7.1] - 2026-12-23

### Fixed

- **Record pages of a translated site answer RDF clients too.** `Accept: text/turtle` on `/s/amira-fr/item/{id}` returned the HTML page, without `Vary: Accept`, although the page links to its RDF versions. A site that the Internationalisation module groups with the dataset's site now negotiates as that site does, with a 303 to the same document. The RDF itself does not change.

## [1.7.0] - 2026-12-22

### Changed

- **Omeka S 4.3.0 is tested, not only admitted.** `omeka_version_constraint` (`^4.2.1`) already let the module install on 4.3.0, but the smoke test refused to run on anything except 4.2.1. CI now runs the smoke test and PHPStan on both releases, and a unit test keeps the CI matrix, the smoke test's list and `module.ini` in step.
- **The configuration page gives the dump's size as the page block does** ("4.2 MB" rather than a count of bytes), and says that the job writes both dumps.

### Fixed

- **A dump cut short by a full disk is no longer published.** The generator only noticed a write that failed outright, and zlib reports a full disk as a short write, or not at all for the data it flushes on closing. The truncated file then replaced the good one, with a `state.json` that claimed every triple. Each write is now checked against its length, and both files are read back and compared with what was written before they are swapped in; a run that falls short fails and leaves the previous dump in place.
- **Part files of a killed run are removed.** A run stopped by a container restart left its `.dump-*.part` files in `files/dre-linked-data/` for good. The next run clears them.
- **A withdrawn record no longer stays in the dump under `--if-stale`.** An item moved to another site was judged by where it had gone, so the move was not counted, the dump passed as current and kept the item. A save now counts when the record was in the dataset before it or is after it, and the visibility query decides both. An edit to a private record no longer counts.
- **Making the default site private no longer publishes another site's records.** The default site was read through Omeka's API, which hides a private site from visitors and from cron, and the module then fell back to the first site it could see: on AMIRA, the ICDL site's records would have replaced AMIRA's. The site now comes from the settings and the database, so it is the same for everyone. While it is private its public records stay published, without links to their pages, and the configuration page says so. An installation with no site publishes nothing; it used to publish everything.
- **`scope.site_id` decides the record pages too.** With a site named in the configuration, record links, the landing page's site home and content negotiation still followed the default site. With `site_id` at `0`, record pages of every site now negotiate.
- **Changes that fire no event are noticed.** Omeka's job that assigns items to a site writes to the database directly, and a new default site or `scope` saves no record. `state.json` (version 5) now keeps a fingerprint of the ids in the dump (`membership`); `generate-dump.php --if-stale` and the admin status panel compare it with the ids published now. A dump taken by an earlier version has none, so the first `--if-stale` run after the upgrade writes a new one.
- **The SPARQL form downloads graphs.** The endpoint has no CSV or JSON form of a `CONSTRUCT` or `DESCRIBE` result and answered 406, so both download buttons always failed. They now accept Turtle as well, save such a result as `query-results.ttl` and say so.
- **"Try again" keeps the keyboard focus.** The button was replaced by the next state and focus fell back to the top of the page; it now moves to the results.
- **Smaller faults in the results table.** The heading of a numeric column is aligned with its figures, a variable no longer breaks after its `?` on a phone, one row is "1 result", and the scrolling box has the role its name needs.

## [1.6.0] - 2026-12-22

### Added

- **An introduction per page block.** The "Linked open data" block showed the dataset description from the module configuration, one text for every site, so a French page opened with an English paragraph. The block has an "Introduction" field that replaces it on that page. Left empty, nothing changes; the VoID/DCAT description, the RDF and the dumps keep the configured text either way.

## [1.5.0] - 2026-12-22

### Added

- **French.** The page block, its script's messages and the configuration form are translated (`language/fr.po`, compiled to `fr.mo`), using the terms of DRE-theme's glossary. The module now registers its catalogues with Omeka, which it never did. `composer i18n` compiles them, and `composer i18n:check` fails on a missing string, a lost placeholder, wrong French spacing or a stale `.mo`. The RDF, the dumps and the resource URIs are unchanged.

## [1.4.0] - 2026-12-21

### Fixed

- **Record pages name a moved site's real address.** `UriScheme` built every page link as `{base}/s/{slug}/…`: each resource's `foaf:isPrimaryTopicOf`, the 303 from `/resource/{id}` to its HTML page, the `page` key of the `dreLinkedData` view helper, the dataset's `foaf:homepage` and its `dcat:landingPage`. When the optional DRE Site URLs module gives a site another address (a host of its own, or no `/s/`), those links now take it from `DRESiteUrls\SiteUrls::siteUrl()`, so they name the page instead of a redirect to it. Resource IRIs stay on the configured base URI. Without the module, or with its rules off, nothing changes.

## [1.3.0] - 2026-12-11

### Added

- **Site allowlist scoping (`dre_linked_data.scope.site_id`).** `OmekaSource` now scopes visible items, media and item sets to the dataset's site via `item_site` and `site_item_set` (plus item sets containing at least one public item of the site, so vocabulary schemes stay visible). `site_id` defaults to `null` (resolving Omeka's default site, AMIRA) so any future sub-site stays out of AMIRA's Linked Data graph automatically without editing an item-set denylist. Set `site_id` to `0` to publish across all sites; `exclude_item_set_ids` remains as a secondary guard.
- **Active scope shown in the admin status panel.** Modules → DRE Linked Data → Configure now displays the scoped site and excluded item set IDs.

### Fixed

- **Single source of truth between SQL visibility and the `dreLinkedData` view helper.** `LinkedData` now delegates final visibility to `OmekaSource::isVisible()`, closing the ORM divergence where a private excluded item set was hidden from `$item->itemSets()` and could still advertise a `/resource/{id}` URI that 404ed.
- **No `Vary: Accept` header on non-dataset sites or invisible records.** `Module::negotiateRecordPage()` now checks the route's `site-slug` and `OmekaSource::isVisible()` before adding `Vary: Accept`.
- **Off-site saves no longer mark AMIRA's dump stale.** `Module::recordChange()` skips items, media and item sets belonging only to other sites or excluded item sets.
- **`itemSetsWithMembersOfClass()` honours site scope and item-set exclusions**, preventing off-site or excluded authority items from turning a shared or foreign item set into a `skos:ConceptScheme`.
- **`LandingPage` restricts block discovery to the dataset's site** so a sub-site's Linked Data block can never hijack AMIRA's `dcat:landingPage`.
- **`DatasetSummary::build()` re-checks `$state->exampleResource` visibility** so a stale dump example that became private or out of scope is never shown in the block or status panel.

## [1.2.1] - 2026-12-11

### Changed

- **The ICDL item sets are excluded out of the box.** `scope.exclude_item_set_ids` now ships with AMIRA's two ICDL sets, 51693 (*ICDL Bibliographic Database*) and 51694 (*GDO Roundtables and Symposia*), created on the instance for the separate `icdl` site, so no `local.config.php` entry is needed before the ICDL records are imported.

## [1.2.0] - 2026-12-11

### Added

- **Item sets can be kept out of the dataset.** `dre_linked_data.scope.exclude_item_set_ids` (empty by default) lists item sets that belong to another site of the instance. The visibility predicate in `OmekaSource` now leaves out those sets, every item in one of them and those items' media, and memberships of them are dropped, so the dumps, the VoID counts and `/resource/{id}` (404) all skip them, and a link from a published record to one vanishes as a link to a private record does. The `dreLinkedData($resource)` helper answers `[]` for them, so DRE SEO and DRE-theme advertise no `/resource/{id}` URI or RDF download that would 404, and a record page asked for in RDF is answered with its HTML instead of a 303 to a missing document (the same now holds for a private record). AMIRA uses it for the separate ICDL bibliography site (MongoDB2OmekaS issue 50), which would otherwise have been published with everything else public on the instance.

## [1.1.2] - 2026-12-02

### Fixed

- **A change saved while a dump was generated no longer disappears from the "out of date" notice.** After publishing, the dump job cleared the change record when it predated the run. Omeka caches settings for the life of a process, so the job judged the record it had loaded when it started and deleted whatever was stored by then, every save made during the run included: the admin panel and the page block then called the new dump current. The job no longer touches the record; changes older than the dump were already ignored, and the next save starts a fresh count.
- **A dump download's `ETag` always belongs to the file it streams.** The route read `state.json` and then opened the dump; a dump published in between, with the same compressed size, passed the size check, so a client could be sent the old checksum and answered `304` to keep the old graph. Publication now renames the files under an exclusive lock (`.publish.lock`, apart from the run lock), and the N-Triples and N-Quads routes read the state and open the file under its shared side, releasing it before they stream.

## [1.1.1] - 2026-12-02

### Changed

- The vendored design-token rules and table follow DRE-theme's. The token lint's comment stripper no longer reads a `//` comment that names a glob (`// see asset/img/*.svg`) as the start of a block comment that never closes, which left the lint blind to the rest of such a file. The table gains `--sticky-top` and the five `--panel-*` tokens it was missing, and the masthead field border is darker in both themes. Nothing in this module needed to change.

## [1.1.0] - 2026-12-01

### Added

- **OpenAlex is an identity authority.** The publication and person syncs now write OpenAlex work (`W…`) and author (`A…`) ids, copied from Wikidata, into `dcterms:identifier`. They become `owl:sameAs` links to `https://openalex.org/…`, with a VoID linkset and a `#dataset-openalex` target, and so join the `dreLinkedData` helper's `sameAs`: the DRE theme lists them in its *Same as* row with OpenAlex's mark. A typed path (`/works/W…`) is accepted, the entity IRI is published; another host (`api.openalex.org`), a lower-case id or a query is no link. `config/identity-authorities.php` and the shared cases change in DRE SEO in the same step.

### Changed

- The vendored design-token rules follow DRE-theme's: a wrapped `var()` fallback is no longer linted as active lengths, `-1px` to `-3px` hairlines pass, and two-hyphen logical longhands are checked against the spacing scale. Nothing in this module needed to change.

## [1.0.0] - 2026-11-30

### Added

- **Names and alternative labels the usual queries ask for** (#17):
  - `foaf:name` beside `rdfs:label` on persons, organisations, groups, research sections and
    projects (`projection.name_classes`). The published graph had none, for about 3,500
    agents and projects;
  - `skos:altLabel` on a concept for each literal `dcterms:alternative`, with its language
    tag: 267 concepts have one, among them the 29 languages' ISO 639-3 codes and the
    licences' long titles (`projection.concept_alt_labels`);
  - `org:memberOf` beside a person's `dcterms:isPartOf` an organisation, for the 1,542
    affiliations. The W3C Organization Ontology's term says "is or was a member" without
    implying the link is current, as `schema:affiliation` would; the data has no dates.
    Configurable as `projection.derived_links`. The `org:` prefix is now declared.
- **Date intervals are typed, and a project's period is queryable** (#18). An interval of two
  calendar dates (`1950-01-01/1962-01-01`, `2019/2025`) is typed as EDTF
  (`http://id.loc.gov/datatypes/edtf/EDTF`), which it is at level 0, instead of a plain
  string: about 720 values of `dcterms:created`, `dcterms:issued` and `dcterms:temporal`. The
  lexical form is unchanged; an interval with a time or an open end stays plain. Projects and
  research sections, whose `dcterms:temporal` is the funding period, also state
  `schema:startDate` and `schema:endDate` at the precision of each side, so a query can filter
  and sort by them (`projection.interval_bounds`). A new example query, "Projects running in
  a given year", uses them.
- **A fuller VoID / DCAT-AP description, for the research catalogues** (#20):
  - `/linked-data/void` describes itself as a `void:DatasetDescription`, with
    `foaf:primaryTopic`, `dcterms:modified` and a licence of its own, CC0 unless
    `dataset.description_licence` says otherwise;
  - `dcterms:language`, `dcat:theme`, `dcterms:accrualPeriodicity` and `dcterms:spatial` on
    the dataset from the new optional `dataset.languages`, `themes`, `accrual_periodicity`
    and `spatial` keys (IRIs; nothing is stated while they are empty, as shipped);
  - one `void:classPartition` per class, with `void:class` and `void:entities`. The dump run
    counts them and records them in `state.json` (now version 4), so they are as fresh as the
    dump; a state written before shows none until the next run.

### Changed

- **On a phone, the SPARQL form is no longer below two dozen table rows.** The block now
  puts "Query with SPARQL" before "How the data is modelled" (the ways in first, reference
  after), and in a block narrower than 37.5rem each row of the two model tables is stacked:
  its header, then each cell under its column's name, so a CURIE such as
  `dcterms:contributor` gets the full width instead of breaking across several lines. The
  tables keep explicit table roles, so stacking does not strip their semantics. The example
  picker moves from about 7,600px to about 2,500px down the page at 390px (#21).

### Fixed

- **The VoID's `foaf:homepage` follows the base URI.** It was the only IRI of the
  description built from the request's host and scheme, so behind a proxy without
  `X-Forwarded-Proto`, or on an internal call, it could state an `http://` or internal
  address beside canonical IRIs everywhere else. It is now `{base}/s/{site}`, from
  `UriScheme::siteHome()` (#14).
- **The descriptions name the N-Quads dump.** `AGENTS.md`, `composer.json` and `module.ini`
  named the N-Triples dump only, and `AGENTS.md` still said the module was not deployed
  (#22).
- **The "Publications and their authors" example runs on any instance.** It selected on
  AMIRA's host and publications item set (`<https://data.africamultiple.uni-bayreuth.de/resource/29918>`),
  so on a staging host or a mirror it returned nothing. It now reads the publications'
  named graph, `GRAPH <{base}/linked-data/void#graph-publications>`, whose name is filled in
  from the base URI when the page is built; an example naming a graph the instance does not
  configure is left out (#16).
- **Three departures from the theme's design contract** (#15):
  - the out-of-date notice loses its thick side stripe: the warning background and its full
    1px warning frame carry the state, as the theme's Complete-frame Rule asks;
  - the chevron of "Vocabularies used" stays visible in Windows High Contrast, with the
    theme's forced-colours rule for mask icons (`CanvasText`, or the summary's forced colour
    where `preserve-parent-color` is supported);
  - both dump links print, with their address: the theme's print sheet hid the N-Triples
    button but not the N-Quads one, which left the N-Triples checksum orphaned on paper.

## [0.8.1] - 2026-11-25

### Fixed

- **The page no longer scrolls sideways on a phone.** The SPARQL query picker and the
  vocabulary list were single-column grids with an implicit `auto` track, which grew to its
  widest child: the picker's longest option ("Projects by research section, with their
  investigators") made the whole page about 500px wide on a 390px or 320px screen. Both now
  pin their column to the block's width, as every other grid in the stylesheet does, and
  `tests/StylesheetTest.php` fails on any grid that does not name its columns.

## [0.8.0] - 2026-11-25

### Added

- **Generic agent links.** A MARC relator (`marcrel:aut`, `marcrel:rtm`, `marcrel:spn`, …:
  any property of the relators vocabulary) that links a public person or organisation is
  also stated as `dcterms:creator`, for the 23 roles the Library of Congress lists in its RDA
  Creator collection, or `dcterms:contributor`, for every other role. "Everything linked to
  this person" no longer needs the forty-odd role codes the data uses: about 8,700 links on
  today's data, most of them on research items, which had no generic statement at all. A
  link to a place (`marcrel:pup`) or a literal name gets none, and an agent already in
  `bibo:authorList` keeps one `dcterms:creator`. Configurable as `projection.agent_roles`.
- **Research items have a class of their own.** Items on the research-item template
  (template 10) are `dre:ResearchItem` beside `schema:CreativeWork`, and their Type of
  Resource adds its DCMI Type (`dctype:Text`, `dctype:StillImage`, `dctype:MovingImage`,
  `dctype:Sound`, `dctype:Image`, `dctype:PhysicalObject`, `dctype:Dataset`,
  `dctype:Collection`). Configurable as `projection.template_classes` and
  `projection.type_classes`. The class has to be added to the `dre:` ontology, which
  omeka-s-docker generates (`deploy/amira/vocabularies/build_dre_vocabulary.py`).
- **An N-Quads dump with one named graph per kind of record**, written by the same run as
  the N-Triples dump and served at `/linked-data/dump.nq.gz`: research items, publications,
  persons, organisations, research sections, projects, concepts, places, journals and
  series, podcasts, videos, Cluster Chronicles, item sets, media and other records, each
  graph named `/linked-data/void#graph-{name}`. Each triple sits in one graph, so a store
  reading its default graph as the union of the graphs answers existing queries unchanged.
  The mapping is `dump.graphs`. `state.json` gains `nquads_sha256`, `nquads_bytes` and
  `graphs`; its `sha256` still describes the N-Triples dump.
- **The VoID describes the N-Quads dump** as a second `dcat:Distribution` and each named
  graph as a `void:subset` with its title, triples and entities. `void:dataDump` still names
  only the N-Triples dump.
- **"How the data is modelled" on the page block**: the kinds of record with their classes
  and named graphs, the predicates that link them, and how to find everything that points at
  a record. The block also offers the N-Quads download.
- **Example queries that follow links**: everything linked to a person whatever the role,
  the records of a project and who worked on them, projects by research section with their
  investigators, records about a subject, subjects that occur together, places of origin
  with coordinates, where research items are held, research items by type, publications
  with their authors, Wikidata matches by class, and the named graphs. Sixteen in all,
  replacing five that only counted classes or listed one kind of record.
- **Media thumbnails.** A media with thumbnails states `schema:thumbnailUrl` (Omeka's medium
  JPEG). A comparison of the public API with the RDF, over two records of each template plus
  item sets and media, found no other public value missing apart from the known gaps (value
  annotations, full texts).

### Changed

- `dreLinkedData()->dataset()['distributions']` lists the N-Quads dump after the N-Triples
  one, once a dump has been written with it. The first entry is unchanged, and DRE SEO's
  schema.org `Dataset` gains a second `DataDownload`.

## [0.7.0] - 2026-11-11

### Added

- `language/template.pot`, the translation template: every string the module wraps in
  `translate()` or marks `// @translate` (92 today), so the interface can be translated.
  `composer i18n` regenerates it (`scripts/extract-strings.php`, DRE SEO's extractor), and
  `composer check` fails when it is stale.

### Changed

- **One identity-link allowlist with DRE SEO.** The authorities moved from
  `config/module.config.php` to `config/identity-authorities.php`, which the module config
  includes under the same key (`projection.identity_links.authorities`, same shape) and DRE
  SEO carries byte-identically for the `sameAs` it emits without this module. A shared table
  of cases (`tests/fixtures/identity-links.json`) runs through `IdentityLinks` here and DRE
  SEO's code there, and both repositories pin the two files by sha256. What the RDF, the
  VoID linksets and the helper's `sameAs` gain or lose:
  - **ISNI** is an authority: `https://isni.org/isni/…` identifiers become `owl:sameAs`
    (or `skos:exactMatch`) links, with a VoID linkset and `#dataset-isni` target when any
    occur;
  - the patterns accept what the old ones rejected: an upper-case scheme or host,
    `wikidata.org` and `m.wikidata.org` beside `www.`, `www.orcid.org`, `www.ror.org`, and a
    trailing slash on Wikidata, Library of Congress, GND, ORCID and ROR URIs. Each is linked
    as the authority's canonical IRI, as before;
  - a GND id must have the GND shape (digits, optionally `X` or a hyphen and one check
    character): `…/gnd/-` or `…/gnd/12-34` no longer link.

  Every identifier URI on AMIRA's items today (5,108, checked on 11 November 2026) links as
  before. The helper's keys and the configuration's shape are unchanged.
- **Requires Omeka S 4.2.1** (`omeka_version_constraint = "^4.2.1"`), the release CI and the
  smoke test run against and the constraint the other DRE modules declare. 4.2.0 was never
  tested; a unit test now ties the constraint to the version CI checks.

### Fixed

- **A CSV or JSON download no longer clears the query results.** The download drew the
  loading state over the results and ended by emptying the region; it now leaves the results
  and their state as they are. Its progress, success and failure (an unreachable endpoint, a
  non-OK response, a body that fails to read) are announced through the status node and
  shown in a note beside the buttons. A download and a query no longer cancel each other.
- **"Dump is out of date" looks like a warning.** The template emitted
  `dre-ld__notice--stale`, which the stylesheet never styled, so it read as the neutral
  notice. It now takes the theme's `--warning-bg` surface and a `--warning` edge, with the
  theme's own values as fallbacks. A unit test fails on any modifier class a template emits
  without a rule.

### Internal

- **The release is gated on the whole CI suite.** `release.yml` calls `ci.yml`
  (`workflow_call`) on the tagged tree, so a tag must pass both PHP versions, the script's
  tests, the Omeka S 4.2.1 smoke test, PHPStan and PSR-12; it used to run `composer check` on
  PHP 8.2 alone. It also refuses a tag that is not on `main`, checks the versions with
  `composer bump-version -- --check`, and takes the release notes from the version's
  changelog section instead of `--generate-notes`. Only the final publish job holds
  `contents: write`.
- `composer lint:tokens` verifies the vendored token rules and table against
  `scripts/lib/VENDORED.sha256`, as that manifest always said it did, so an in-place edit of
  a file DRE-theme owns fails the lint. The stylesheet header no longer cites a
  `tests/DesignTokenTest.php` that never existed.
- `.editorconfig` (DRE-theme's, plus the files here that use two spaces) and `AGENTS.md`
  (with a `CLAUDE.md` that imports it) for coding agents: the commands, what `composer check`
  leaves to CI, and the cross-repository contracts. All three stay out of the release zip.
- PHP is checked against PSR-12 (`phpcs.xml.dist`, `composer lint:style`), in a CI job of
  its own with PHP_CodeSniffer 4.0.4 as a setup-php tool. The sources were reformatted with
  `phpcbf` in a separate, layout-only commit. Excluded, with the reasons in the ruleset: line
  length, PSR-12's file-header order (the house order is DRE SEO's), and side effects and
  several classes per file in the test harness's stand-ins.
- Every GitHub Action is pinned to a full commit SHA, with its release in a comment, in
  both workflows. Branch pushes run CI; a tag push runs it through the release workflow.
- **`composer bump-version -- <patch|minor|major|x.y.z>`** (`scripts/bump-version.php`)
  writes every version declaration at once: `config/module.ini`, `CITATION.cff` (with
  `date-released`) and the changelog, whose Unreleased notes become the dated release
  section. `--check x.y.z` only verifies that they agree, for the release workflow. It
  replaces bumping two files by hand, is unit-tested and stays out of the release zip.
- Changelog release headings are `## [x.y.z] - YYYY-MM-DD`, with a hyphen, as in the other
  DRE repositories; a unit test holds every heading to it.
- `asset/js/dre-linked-data.js` has a syntax check (`composer lint:js`, `node --check`) and
  unit tests (`composer test:js`, `node --test` over a small fake DOM in `tests/js/`), both
  part of `composer check` and so of CI. No Node dependencies are installed.

## [0.6.0] - 2026-11-07

### Added

- Resource URIs, record pages and `/linked-data/void` answer three common aliases instead of
  a `406`: `application/json` gets JSON-LD, and `text/n3` and `application/x-turtle` get
  Turtle. They are offered after the registered RDF types, so they never win a tie, and the
  document is still served under its registered media type.
- Static analysis: PHPStan at level 6, with no baseline, against the Omeka S 4.2.1 release the
  CI smoke job already unpacks (`phpstan.neon.dist`, `composer analyse`). Nothing is
  installed with Composer.

### Changed

- **`If-Modified-Since` alone no longer gives a `304`.** A document also changes when a
  linked resource turns private, a media is added or the licence setting changes, none of
  which moves the `Last-Modified` date, so a client revalidating by date alone could keep a
  stale document. Only a matching `ETag` gives a `304` now; `Last-Modified` is still sent.
- The resource route's action is `resource`, not `index`: an `indexAction()` returning a
  `Response` contradicted Laminas's contract for that method.
- The admin status panel formats its figures in the admin's locale, as the page block does.
- `composer.json` requires `ext-mbstring`, which the serialisers use (Omeka requires it too).

### Internal

- The dump state is a typed `Dump\DumpState`, read leniently from `state.json` (whose shape is
  unchanged) instead of an array every reader re-checked.
- `ResourceProjector::project()` is split into its steps over a new `Rdf\TripleSet`; every
  fixture resource projects to the same N-Triples, byte for byte, before and after.
- The editorial settings are one shared `DatasetSettings` service, resolved lazily so a `404`
  or a `303` still never pays for the site lookup.
- `Format::documents()` builds the per-format document lists the view helper and the page
  block share; the record-page `303` and the dump use the controllers' CORS helper.

### Fixed

- The release archive now includes `scripts/generate-dump.php`. It was left out with the rest
  of `scripts/`, so the documented cron command failed with "Could not open input file" on
  every installed copy since 0.3.0. The design-token lint in `scripts/` stays out of the
  archive.

## [0.5.0] - 2026-10-22

### Added

- The *Linked open data* block's SPARQL panel is now a query form. Five example queries to
  start from (resources by class, the most frequent subjects and places, people with an
  ORCID iD, resources linked to Wikidata), each declaring its own prefixes; a query editor;
  and, with JavaScript, the results drawn in place as a table (the first 500 rows), with
  CSV and JSON downloads. Without JavaScript the form sends the query to the endpoint with
  GET, as the old link did.
- `asset/js/dre-linked-data.js`, which runs it. It follows the DRE asynchronous-state
  contract (one persistent status node, `aria-busy`, *Loading…*, *Try again*, a quiet
  message when the endpoint is unavailable) and the shared wording (*Download data (CSV)*).
- `DatasetSummary::EXAMPLE_QUERIES`, and the `examples` key of the block summary's
  `sparql` entry.

## [0.4.0] - 2026-10-22

### Added

- An optional **SPARQL endpoint** setting. When it holds the address of a read-only endpoint
  loaded from the dump, the VoID description states it as `void:sparqlEndpoint` and as a
  `dcat:DataService` serving the dataset, the *Linked open data* page block adds a "Query
  with SPARQL" panel with an example query to run, and `dreLinkedData()->dataset()` returns
  it as `sparqlEndpoint`. Empty, the default, changes nothing. The module still runs no
  triplestore: the endpoint is a separate service, such as the opt-in one in omeka-s-docker.

## [0.3.1] - 2026-10-15

### Changed

- The dataset's `dcat:landingPage` is now the public page that carries the *Linked open data* block (on AMIRA, `/s/amira/page/linked-open-data`), not the site's home. That page explains the figures, the dump and the URIs, so catalogues and dataset search engines should send people there. `foaf:homepage` stays the site. Without such a page, the home is still the landing page.
- `dreLinkedData()->dataset()` returns that page as `landingPage` (null without one), so DRE SEO can give the schema.org `Dataset` the same page.

## [0.3.0] - 2026-10-15

### Fixed

- A record whose only title is private no longer shows that title as its `rdfs:label` or
  `skos:prefLabel`. Labels now come from public values only (the template's title property,
  else `dcterms:title`); a record with no public title has no label. Omeka copies the first
  title value into its own title column whether or not it is public, and that column was
  used before. The dump is fixed the same way.
- Item-set pages (`/s/amira/item-set/{id}`) now answer an RDF `Accept` header with a `303` to
  the RDF document, and advertise their documents with `<link rel="alternate">`, like item
  and media pages. Omeka serves them as a filtered item browse, which the module missed.
- RDF documents, redirects and errors no longer carry a session cookie, nor the
  `Expires: Thu, 19 Nov 1981` and `Pragma: no-cache` headers that contradicted their
  `Cache-Control`. The session is closed unwritten for these responses.
- `dcterms:identifier` holds strings, as its range requires: a stored URI is published as a
  literal, with its label beside it (`"GND 124120881"`). The link stays in `owl:sameAs` /
  `skos:exactMatch`, and a URI that is not an authority identity (a YouTube playlist) is
  kept as `rdfs:seeAlso`.
- Impossible calendar dates (`2021-02-31`) are no longer typed `xsd:date`.
- A DOI containing an encoded `#` or `?` no longer turns into a fragment or query of its
  `https://doi.org/` IRI.
- JSON-LD no longer declares a prefix that would make a JSON-LD processor misread a full
  IRI with the same scheme (a `geo:` IRI beside the `geo` vocabulary, say).
- Invalid UTF-8 in a stored URI is percent-encoded instead of breaking the document.
- The dump's `ETag` can no longer describe a different file while a new dump is swapped in.
- The page block ignores an example resource that is not public.

### Added

- RDF/XML (`application/rdf+xml`, `/resource/{id}.rdf`, `/linked-data/void.rdf`), so
  RDF/XML-only clients are served instead of refused. Turtle still wins any tie.
- Every resource is `foaf:isPrimaryTopicOf` its record page, and the page is
  `dcterms:modified` when the record last changed, in the documents and in the dump.
- Item sets that hold concepts are typed `skos:ConceptScheme`.
- HTTP: `Link` headers on documents (the other formats as `alternate`, the resource as
  `describes`), `Access-Control-Expose-Headers`, CORS on `404`s and on the record pages'
  `303`, `304` for `If-Modified-Since`, and `Content-Location` on the negotiated
  `/linked-data/void`. Every redirect target is absolute. `/resource/{id}/` redirects to
  `/resource/{id}`.
- `/linked-data/void` sends browsers to the site page carrying the Linked open data block.
- DCAT: a contact point (new "Contact email" setting), `dcterms:issued`, keywords, English
  language tags, and the dump's SHA-256 as an `spdx:Checksum`.
- The view helper gains `page` and `sameAs` for each resource, an RDF/XML download, and
  `dreLinkedData()->dataset()` for the dataset as a whole. The contract shared with
  DRE-theme and DRE SEO is documented in the README.
- The admin status panel and the page block say when the dump is out of date ("N changes
  since …"): item, item-set and media saves are counted, once per request.
- `scripts/generate-dump.php` regenerates the dump from the command line, for cron or the
  end of a sync (`--if-stale` skips the run when nothing changed).
- The admin status panel warns when no base URI is set, or when it is not `https`.

### Changed

- `application/n-triples` and `application/ld+json` responses no longer carry a `charset`
  parameter; `text/turtle` keeps it.
- Numeric Data Types intervals are documented as plain literals.

## [0.2.0] - 2026-10-14

### Changed

- Full texts and transcripts (`bibo:content`) are no longer published. The dataset licence
  covers the metadata, not the works, and they made single documents close to a megabyte.
- Authority Resources are published as `skos:Concept` instead of `fabio:AuthorityFile`
  (a FaBiO document class), with `skos:prefLabel` and `skos:inScheme` for each item set.
  Class replacements are configurable (`class_replacements`).
- `bibo:authorList` and `bibo:editorList` are real `rdf:List`s in Omeka's value order, on
  hash IRIs of the resource, instead of pointing straight at people. Each linked member is
  also stated as `dcterms:creator` or `dcterms:contributor`.
- `bibo:doi` holds the bare DOI, as BIBO defines it, even when Omeka stores a resolver URL;
  the `https://doi.org/` IRI is linked with `schema:sameAs` and counted as a VoID linkset.
- VoID linksets point at a `void:Dataset` node per authority (title, homepage,
  `void:uriSpace`) instead of the authority's website.
- A resource URI answers `406 Not Acceptable` when the client accepts neither HTML nor a
  served RDF format (only `application/rdf+xml`, say), instead of redirecting to HTML.

### Added

- A fallback class, `schema:CreativeWork`, for items with no resource class: about 3,800
  research items were untyped.
- `geo:lat` and `geo:long` are typed `xsd:decimal` when numeric.


## [0.1.0] - 2026-10-12

### Added

- Dereferenceable resource URIs at `/resource/{id}` for every public item, item set and
  media, following the W3C 303 pattern: browsers go to the record page, RDF clients to
  `/resource/{id}.ttl`, `.nt` or `.jsonld`. The record pages themselves answer an RDF
  `Accept` header with the same redirect and advertise their documents with
  `<link rel="alternate">`.
- A clean RDF projection of each record. Omeka bookkeeping is dropped, private values and
  links to private resources never appear, and `dre:mongoId`, `dre:security` and
  `dre:bitstream` are excluded even when marked public. Numeric Data Types values become
  `xsd:gYear`, `gYearMonth`, `date`, `dateTime`, `integer` or `duration`. Item-set membership
  is `schema:isPartOf`, and media state their file URL and type. Uploaded filenames are
  never published.
- Identity links from authority identifiers: Wikidata, GND, VIAF, ORCID, ROR and GeoNames
  become `owl:sameAs`. Library of Congress headings, and anything on the Authority Resource
  template, become `skos:exactMatch`. Wikidata page URLs are normalised to entity IRIs.
- A background job, started from the module configuration, that writes the whole public
  graph to `files/dre-linked-data/dump.nt.gz` (served at `/linked-data/dump.nt.gz`). It
  streams in batches, swaps the file in atomically and takes a lock so runs never overlap.
- A VoID and DCAT description at `/linked-data/void` (and `/.well-known/void`) with the
  URI space, dump, distribution, vocabularies, example resource and one linkset per
  authority.
- A "Linked open data" page block in the DRE theme's design language, and a
  `dreLinkedData($resource)` view helper for the theme's record apparatus.
- Unit tests, an Omeka S 4.2.1 integration smoke test that parses every serialisation with
  EasyRdf and ml/json-ld, the DRE design-token lint, and CI and release workflows.

[Unreleased]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.7.1...HEAD
[1.7.1]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.1.2...v1.2.0
[1.1.2]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.8.1...v1.0.0
[0.8.1]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.8.0...v0.8.1
[0.8.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/AM-Digital-Research-Environment/DRE-LinkedData/releases/tag/v0.1.0
