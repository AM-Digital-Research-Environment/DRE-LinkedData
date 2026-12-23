<?php
declare(strict_types=1);

namespace DRELinkedData\Service;

use Doctrine\DBAL\Connection;
use Omeka\Settings\Settings;

/**
 * The site whose records form the dataset, and whose pages show them:
 * `scope.site_id` where the configuration names one, else Omeka's default
 * site, else the first site.
 *
 * It decides what is public, so it must be the same site whoever asks. The
 * API is no use for that: it hides a private site from visitors and from
 * cron, but not from an administrator, and a dataset that then fell back to
 * another site would publish that site's records instead. The id therefore
 * comes from the settings and the row from the database, private or not. Only
 * what would lead a visitor there, its slug and title, is withheld while the
 * site is private.
 *
 * Looked up once per request; the id alone usually needs no query.
 */
final class DatasetSite
{
    /** The scope that no record is in: there is no site to publish. */
    public const NONE = 0;

    /**
     * The Internationalisation module's global setting: site slug => the slugs
     * of its group, itself included.
     */
    private const GROUPS_SETTING = 'internationalisation_site_groups';

    private ?int $id = null;
    private bool $idResolved = false;

    /** @var array{slug:string,title:string,is_public:bool}|null */
    private ?array $row = null;
    private bool $rowResolved = false;

    /** @param int|null $configured `scope.site_id`: null for the default site, 0 for every site */
    public function __construct(
        private readonly Connection $connection,
        private readonly Settings $settings,
        private readonly ?int $configured = null,
    ) {
    }

    /**
     * The site id records are filtered by: null for every site on the
     * installation, {@see NONE} when the dataset's site does not exist, which
     * publishes nothing rather than everything.
     */
    public function scope(): ?int
    {
        return $this->coversEverySite() ? null : $this->id() ?? self::NONE;
    }

    /** The site record pages live on, private or not; null when there is no site. */
    public function id(): ?int
    {
        if (!$this->idResolved) {
            $this->idResolved = true;
            $id = $this->configured !== null && $this->configured > 0
                ? $this->configured
                : (int) $this->settings->get('default_site');
            if ($id <= 0) {
                $id = (int) $this->connection->fetchOne('SELECT MIN(id) FROM site');
            }
            $this->id = $id > 0 ? $id : null;
        }
        return $this->id;
    }

    /** The slug for links to the site's pages; null while no visitor can open them. */
    public function slug(): ?string
    {
        $row = $this->row();
        return $row !== null && $row['is_public'] ? $row['slug'] : null;
    }

    /** The site's title, empty while the site is private. */
    public function title(): string
    {
        $row = $this->row();
        return $row !== null && $row['is_public'] ? $row['title'] : '';
    }

    /** Whether the site exists but is private, so its records have no page to link to. */
    public function isPrivate(): bool
    {
        $row = $this->row();
        return $row !== null && !$row['is_public'];
    }

    /**
     * Whether the record pages of the site `$slug` show records of this
     * dataset: the dataset's own site, or a translation of it, a site the
     * Internationalisation module groups with it. DRE-theme, DRE Search, DRE
     * Visualizations and DRE SEO read the same setting the same way; no
     * translation's slug is named in any of them.
     */
    public function hasPagesAt(string $slug): bool
    {
        if ($this->coversEverySite()) {
            return true;
        }
        $own = $this->row()['slug'] ?? null;
        return $own !== null && ($slug === $own || in_array($slug, $this->translationsOf($own), true));
    }

    /**
     * The slugs grouped with a site. A group is stored as a list of slugs or as
     * an array keyed by them; anything else is no group.
     *
     * @return list<string>
     */
    private function translationsOf(string $slug): array
    {
        $groups = $this->settings->get(self::GROUPS_SETTING);
        $group = is_array($groups) ? ($groups[$slug] ?? null) : null;
        if (!is_array($group) || $group === []) {
            return [];
        }
        $slugs = is_array(reset($group)) ? array_keys($group) : array_filter($group, 'is_scalar');
        return array_values(array_map('strval', $slugs));
    }

    private function coversEverySite(): bool
    {
        return $this->configured !== null && $this->configured <= 0;
    }

    /** @return array{slug:string,title:string,is_public:bool}|null */
    private function row(): ?array
    {
        if (!$this->rowResolved) {
            $this->rowResolved = true;
            $id = $this->id();
            $row = $id !== null
                ? $this->connection->fetchAssociative('SELECT slug, title, is_public FROM site WHERE id = ' . $id)
                : false;
            $this->row = $row !== false
                ? ['slug' => (string) $row['slug'], 'title' => (string) $row['title'], 'is_public' => (bool) $row['is_public']]
                : null;
        }
        return $this->row;
    }
}
