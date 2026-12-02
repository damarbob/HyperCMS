<?php

namespace PagingSystem\Libraries;

use CodeIgniter\Settings\Settings;

/**
 * What holds for the whole site rather than for one page, which the settings of the page module keep as one value: the
 * page of `/`, the page of an address that no page has, and what goes in the head of every page.
 *
 * An empty value changes nothing, so a site that was never told anything is served as it is.
 */
final class SiteSettings
{
    /**
     * Where the title of a page goes in the title pattern.
     */
    public const PLACE = '{title}';

    public const LIMITS = ['language' => 35, 'titlePattern' => 200, 'description' => 500, 'metaContent' => 1000, 'headCode' => 100_000, 'metaTags' => 50, 'assets' => 50, 'assetUrl' => 500];

    private const KEY       = 'HyperModules.PagingSystem_siteSettings';
    private const LANGUAGE  = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';
    private const META_NAME = '/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/D';

    /**
     * What the address of a script or a style sheet may be: a path on the site, a link starting `//`, or an `http` or `https` link.
     */
    private const ASSET_URL = '#^(/[^\s"\'<>]*|https?://[^\s"\'<>]+)$#iD';

    public const ASSET_TYPES      = ['script', 'style'];
    public const ASSET_PLACEMENTS = ['head', 'body'];

    /**
     * @param int|null                                    $homePage     The entry of the page that `/` shows.
     * @param int|null                                    $notFoundPage The entry of the page of an unknown address.
     * @param string                                      $language     A language tag such as `id` or `en-GB`.
     * @param string                                      $titlePattern The title of every page, with `{title}` in it.
     * @param string                                      $description  The description of a page that has none.
     * @param list<array{name: string, content: string}>  $meta         Meta tags that every page carries.
     * @param string                                      $headCode     HTML that goes in the head of every page.
     * @param int|null                                    $defaultHeader The part above a page that chooses none.
     * @param int|null                                    $defaultFooter The part below a page that chooses none.
     * @param list<array{type: string, url: string, placement: string}> $assets The scripts and style sheets that every page loads.
     */
    public function __construct(
        public readonly ?int $homePage = null,
        public readonly ?int $notFoundPage = null,
        public readonly string $language = '',
        public readonly string $titlePattern = '',
        public readonly string $description = '',
        public readonly array $meta = [],
        public readonly string $headCode = '',
        public readonly ?int $defaultHeader = null,
        public readonly ?int $defaultFooter = null,
        public readonly array $assets = [],
    ) {
    }

    public static function read(Settings $settings): self
    {
        return self::from($settings->get(self::KEY));
    }

    public function save(Settings $settings): void
    {
        $settings->set(self::KEY, get_object_vars($this));
    }

    /**
     * The settings that a stored value or a posted form holds. A value of the wrong shape counts as empty.
     */
    public static function from(mixed $values): self
    {
        $values = is_array($values) ? $values : [];
        $text   = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $id     = static fn (mixed $value): ?int => (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;

        $meta = [];
        foreach (is_array($values['meta'] ?? null) ? $values['meta'] : [] as $tag) {
            $one = ['name' => $text($tag['name'] ?? null), 'content' => $text($tag['content'] ?? null)];
            // A row of the form that was left blank is not a tag.
            if ($one['name'] !== '' || $one['content'] !== '') {
                $meta[] = $one;
            }
        }

        $assets = [];
        foreach (is_array($values['assets'] ?? null) ? $values['assets'] : [] as $row) {
            $row  = is_array($row) ? $row : [];
            $type = $text($row['type'] ?? null);
            $one  = ['type' => in_array($type, self::ASSET_TYPES, true) ? $type : 'style', 'url' => $text($row['url'] ?? null), 'placement' => in_array($text($row['placement'] ?? null), self::ASSET_PLACEMENTS, true) ? $text($row['placement']) : 'head'];
            // A row of the form that was left blank is not an asset.
            if ($one['url'] !== '') {
                $assets[] = $one;
            }
        }

        return new self(
            $id($values['homePage'] ?? null),
            $id($values['notFoundPage'] ?? null),
            $text($values['language'] ?? null),
            $text($values['titlePattern'] ?? null),
            $text($values['description'] ?? null),
            $meta,
            $text($values['headCode'] ?? null),
            $id($values['defaultHeader'] ?? null),
            $id($values['defaultFooter'] ?? null),
            $assets,
        );
    }

    /**
     * What stands in the way of saving these settings, as the keys of the messages in the language file of the module.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $found = [];

        if ($this->language !== '' && (strlen($this->language) > self::LIMITS['language'] || preg_match(self::LANGUAGE, $this->language) !== 1)) {
            $found[] = 'siteBadLanguage';
        }
        if ($this->titlePattern !== '' && ! str_contains($this->titlePattern, self::PLACE)) {
            $found[] = 'siteBadPattern';
        }
        foreach ($this->meta as $tag) {
            if (preg_match(self::META_NAME, $tag['name']) !== 1) {
                $found[] = 'siteBadMetaName';

                break;
            }
        }

        foreach ($this->assets as $asset) {
            if (preg_match(self::ASSET_URL, $asset['url']) !== 1) {
                $found[] = 'siteBadAsset';

                break;
            }
        }

        $long = mb_strlen($this->titlePattern) > self::LIMITS['titlePattern']
            || mb_strlen($this->description) > self::LIMITS['description']
            || mb_strlen($this->headCode) > self::LIMITS['headCode']
            || count($this->meta) > self::LIMITS['metaTags']
            || count($this->assets) > self::LIMITS['assets']
            || array_filter($this->assets, static fn (array $asset): bool => mb_strlen($asset['url']) > self::LIMITS['assetUrl']) !== []
            || array_filter($this->meta, static fn (array $tag): bool => mb_strlen($tag['content']) > self::LIMITS['metaContent']) !== [];
        if ($long) {
            $found[] = 'siteTooLong';
        }

        return $found;
    }

    /**
     * The settings as the content API gives them. Every value is already public on each page, so a site that builds its own pages
     * can use the same defaults. The models are named by the handles a request reads them by.
     *
     * @return array<string, mixed>
     */
    public function forApi(?string $pageModel, ?string $partModel): array
    {
        return [
            'language'       => $this->language !== '' ? $this->language : null,
            'title_pattern'  => $this->titlePattern !== '' ? $this->titlePattern : null,
            'description'    => $this->description !== '' ? $this->description : null,
            'meta'           => $this->meta,
            'assets'         => $this->assets,
            'head_code'      => $this->headCode !== '' ? $this->headCode : null,
            'home_page'      => $this->homePage,
            'not_found_page' => $this->notFoundPage,
            'default_header' => $this->defaultHeader,
            'default_footer' => $this->defaultFooter,
            'models'         => ['page' => $pageModel, 'part' => $partModel],
        ];
    }

    /**
     * The title of a page whose own title is this one.
     */
    public function title(string $page): string
    {
        return $this->titlePattern === '' ? $page : str_replace(self::PLACE, $page, $this->titlePattern);
    }
}
