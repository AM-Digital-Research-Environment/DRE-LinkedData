<?php
declare(strict_types=1);

namespace DRELinkedData\Service;

use DRELinkedData\Controller\DatasetController;
use DRELinkedData\Controller\ResourceController;
use DRELinkedData\Dataset\DatasetDescription;
use DRELinkedData\Dataset\DatasetSummary;
use DRELinkedData\Dataset\LandingPage;
use DRELinkedData\Dump\ChangeTracker;
use DRELinkedData\Dump\DumpGenerator;
use DRELinkedData\Dump\DumpStore;
use DRELinkedData\Dump\GraphMap;
use DRELinkedData\Projection\IdentityLinks;
use DRELinkedData\Projection\OmekaSource;
use DRELinkedData\Projection\ResourceProjector;
use DRELinkedData\Projection\SameAs;
use DRELinkedData\Projection\UriScheme;
use DRELinkedData\Rdf\PrefixMap;
use DRELinkedData\Rdf\RdfWriter;
use DRELinkedData\Settings\DatasetSettings;
use DRELinkedData\Site\BlockLayout\LinkedDataBlock;
use DRELinkedData\View\Helper\LinkedData;
use Laminas\ServiceManager\Exception\ServiceNotCreatedException;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

/**
 * One factory for every class the module registers — services, controllers,
 * the block layout and the view helper. Laminas hands plugin-manager factories
 * the application container, so a single match on the requested name covers
 * them all and keeps the wiring readable in one place.
 */
final class Factory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): object
    {
        $config = $container->get('Config')['dre_linked_data'] ?? [];

        return match ($requestedName) {
            OmekaSource::class => new OmekaSource(
                $container->get('Omeka\Connection'),
                array_map('intval', (array) ($config['scope']['exclude_item_set_ids'] ?? [])),
                self::scopedSiteId($container, (array) ($config['scope'] ?? []))
            ),
            UriScheme::class => new UriScheme(
                self::baseUri($container),
                static fn (): ?string => $container->get(DefaultSite::class)->slug(),
                self::siteUrls($container)
            ),
            IdentityLinks::class => new IdentityLinks((array) ($config['projection']['identity_links'] ?? [])),
            ResourceProjector::class => new ResourceProjector(
                $container->get(OmekaSource::class),
                $container->get(UriScheme::class),
                $container->get(IdentityLinks::class),
                (array) ($config['projection'] ?? [])
            ),
            RdfWriter::class => new RdfWriter(
                static fn (): PrefixMap => PrefixMap::withVocabularies($container->get(OmekaSource::class)->vocabularies())
            ),
            DumpStore::class => DumpStore::inFilesPath(self::filesPath($container)),
            DumpGenerator::class => new DumpGenerator(
                $container->get(ResourceProjector::class),
                $container->get(OmekaSource::class),
                $container->get(DumpStore::class),
                $container->get(RdfWriter::class)->prefixes(),
                $container->get('Omeka\Logger'),
                max(1, (int) ($config['dump']['batch_size'] ?? 250)),
                $container->get(GraphMap::class),
                $container->get(UriScheme::class)
            ),
            GraphMap::class => new GraphMap((array) ($config['dump']['graphs'] ?? [])),
            ChangeTracker::class => new ChangeTracker(
                $container->get('Omeka\Settings'),
                $container->get(DumpStore::class)
            ),
            SameAs::class => new SameAs(
                $container->get(OmekaSource::class),
                $container->get(IdentityLinks::class)
            ),
            DatasetDescription::class => new DatasetDescription(
                $container->get(UriScheme::class),
                $container->get(IdentityLinks::class),
                array_values(array_filter((array) ($config['dataset']['keywords'] ?? []), 'is_string')),
                $container->get(GraphMap::class),
                (array) ($config['dataset'] ?? [])
            ),
            DatasetSummary::class => new DatasetSummary(
                $container->get(DumpStore::class),
                $container->get(UriScheme::class),
                $container->get(IdentityLinks::class),
                static fn (): PrefixMap => $container->get(RdfWriter::class)->prefixes(),
                static fn (int $id): bool => $container->get(OmekaSource::class)->isVisible($id),
                $container->get(ChangeTracker::class),
                $container->get(GraphMap::class)
            ),
            // The editorial settings, named after the default site when no
            // dataset title is set. Shared: built once per request.
            DatasetSettings::class => DatasetSettings::fromSettings(
                $container->get('Omeka\Settings'),
                $container->get(DefaultSite::class)->title()
            ),
            DefaultSite::class => new DefaultSite($container->get('Omeka\ApiManager'), $container->get('Omeka\Settings')),
            ResourceController::class => new ResourceController(
                $container->get(ResourceProjector::class),
                $container->get(UriScheme::class),
                $container->get(RdfWriter::class),
                self::lazy($container, DatasetSettings::class)
            ),
            DatasetController::class => new DatasetController(
                $container->get(DatasetDescription::class),
                $container->get(DumpStore::class),
                $container->get(UriScheme::class),
                $container->get(RdfWriter::class),
                $container->get(DefaultSite::class),
                $container->get(LandingPage::class),
                self::lazy($container, DatasetSettings::class)
            ),
            LandingPage::class => new LandingPage(
                $container->get(OmekaSource::class),
                $container->get(DefaultSite::class),
                $container->get(UriScheme::class)
            ),
            // The block layout is registered under its layout name.
            'dreLinkedData', LinkedDataBlock::class => new LinkedDataBlock(
                $container->get(DatasetSummary::class),
                self::lazy($container, DatasetSettings::class)
            ),
            LinkedData::class => new LinkedData(
                $container->get(UriScheme::class),
                $container->get(SameAs::class),
                static fn (): array => $container->get(DatasetSummary::class)->dataset(
                    $container->get(DatasetSettings::class),
                    $container->get(LandingPage::class)->url()
                ),
                array_map('intval', (array) ($config['scope']['exclude_item_set_ids'] ?? [])),
                static fn (int $id): bool => $container->get(OmekaSource::class)->isVisible($id)
            ),
            default => throw new ServiceNotCreatedException(sprintf('%s cannot create %s.', self::class, $requestedName)),
        };
    }

    /**
     * Site id for the dataset allowlist: explicit `scope.site_id` when set
     * (0 disables site scoping), else Omeka's default site.
     *
     * @param array<string,mixed> $scope
     */
    public static function scopedSiteId(ContainerInterface $container, array $scope): ?int
    {
        if (array_key_exists('site_id', $scope) && $scope['site_id'] !== null) {
            $id = (int) $scope['site_id'];
            return $id > 0 ? $id : null;
        }
        $site = $container->get(DefaultSite::class)->get();
        return $site !== null ? (int) $site->id() : null;
    }

    /** A service fetched on first call, for consumers that may not need it. */
    private static function lazy(ContainerInterface $container, string $name): \Closure
    {
        return static fn (): mixed => $container->get($name);
    }

    /**
     * A site's base URL from DRE Site URLs, the optional module that can give
     * a site its own host or drop `/s/`, so record pages name the real address
     * rather than a redirect. Asked only while its rules move a site: switched
     * off, it answers on the request's host, and pages stay on the base URI
     * like every IRI. Null without the module.
     *
     * @return (\Closure(string):?string)|null
     */
    private static function siteUrls(ContainerInterface $container): ?\Closure
    {
        if (!$container->has('DRESiteUrls\SiteUrls')) {
            return null;
        }
        return static function (string $slug) use ($container): ?string {
            $siteUrls = $container->get('DRESiteUrls\SiteUrls');
            if (!is_object($siteUrls) || !method_exists($siteUrls, 'isActive') || !$siteUrls->isActive()) {
                return null;
            }
            return (string) $siteUrls->siteUrl($slug);
        };
    }

    /**
     * The configured base URI, else the address Omeka is being reached at.
     * The fallback works in web requests and in jobs (Omeka passes the
     * dispatching request's server URL to the job process), but identifiers
     * are meant to be permanent, so production should configure it.
     */
    public static function baseUri(ContainerInterface $container): string
    {
        $configured = trim((string) $container->get('Omeka\Settings')->get(DatasetSettings::BASE_URI, ''));
        if ($configured !== '') {
            return $configured;
        }
        try {
            $url = $container->get('ViewHelperManager')->get('url');
            return rtrim((string) $url('top', [], ['force_canonical' => true]), '/');
        } catch (\Throwable $exception) {
            throw new ServiceNotCreatedException(
                'DRELinkedData cannot determine its base URI here; set it under Modules → DRE Linked Data → Configure.',
                0,
                $exception
            );
        }
    }

    public static function filesPath(ContainerInterface $container): string
    {
        $config = $container->get('Config');
        return (string) ($config['file_store']['local']['base_path']
            ?? (defined('OMEKA_PATH') ? OMEKA_PATH . '/files' : sys_get_temp_dir()));
    }
}
