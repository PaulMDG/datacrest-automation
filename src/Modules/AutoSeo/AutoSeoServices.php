<?php

namespace Datacrest\Automation\Modules\AutoSeo;

use Closure;
use Datacrest\Automation\Foundation\Ai\Http\CurlTransport;
use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Modules\AutoSeo\Catalogue\DuplicateDecisions;
use Datacrest\Automation\Modules\AutoSeo\Catalogue\DuplicateFinder;
use Datacrest\Automation\Modules\AutoSeo\Crawl\CrawlService;
use Datacrest\Automation\Modules\AutoSeo\Crawl\CurlPageClient;
use Datacrest\Automation\Modules\AutoSeo\Crawl\IssueStore;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageClient;
use Datacrest\Automation\Modules\AutoSeo\Inventory\SitemapReader;
use Datacrest\Automation\Modules\AutoSeo\Inventory\UrlInventory;
use Datacrest\Automation\Modules\AutoSeo\Logs\AccessLogAggregator;

/** Builds the AUTO_SEO_GEO services on top of the foundation container (one instance per container). */
final class AutoSeoServices
{
    public const MODULE = 'AUTO_SEO_GEO';

    private static \WeakMap $instances;

    private array $made = [];

    private function __construct(private readonly Container $c, private readonly ?HttpTransport $http = null, private readonly ?PageClient $pages = null)
    {
    }

    /** $http / $pages replace the network in tests (only used on the first call for a container). */
    public static function for(Container $c, ?HttpTransport $http = null, ?PageClient $pages = null): self
    {
        self::$instances ??= new \WeakMap();

        return self::$instances[$c] ??= new self($c, $http, $pages);
    }

    /** Origin pages are fetched from: the brand's base URL (staging copies use their own local address). */
    public function origin(): string
    {
        $u = parse_url($this->c->config->baseURL ?: ('https://' . $this->c->config->domain . '/'));

        return ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? $this->c->config->domain) . (isset($u['port']) ? ':' . $u['port'] : '');
    }

    public function domain(): string
    {
        return strtolower($this->c->config->domain);
    }

    /** Hosts accepted in sitemap <loc>: the brand domain and the origin host. www is NOT accepted (it redirects). */
    public function hosts(): array
    {
        return array_values(array_unique(array_filter([$this->domain(), strtolower((string) parse_url($this->origin(), PHP_URL_HOST))])));
    }

    private function sleeper(): ?Closure
    {
        return ($this->http || $this->pages) ? null : static fn (int $ms) => usleep($ms * 1000);
    }

    public function inventory(): UrlInventory
    {
        return $this->made[__FUNCTION__] ??= new UrlInventory($this->c->db, $this->c->clock, $this->c->brandCode(),
            new SitemapReader($this->http ?? new CurlTransport(), $this->sleeper()), $this->origin(), $this->hosts());
    }

    public function issues(): IssueStore
    {
        return $this->made[__FUNCTION__] ??= new IssueStore($this->c->db, $this->c->clock, $this->c->brandCode());
    }

    public function crawler(): CrawlService
    {
        return $this->made[__FUNCTION__] ??= new CrawlService($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->settings(),
            $this->inventory(), $this->issues(), $this->pages ?? new CurlPageClient(), $this->c->notifier(), $this->origin(), $this->domain(),
            $this->sleeper() ?? static fn (int $ms) => null, $this->c->config->brandName);
    }

    public function logs(): AccessLogAggregator
    {
        return $this->made[__FUNCTION__] ??= new AccessLogAggregator($this->c->db, $this->c->brandCode(), $this->issues());
    }

    public function duplicates(): DuplicateFinder
    {
        return $this->made[__FUNCTION__] ??= new DuplicateFinder($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->settings(),
            (string) $this->c->settings()->get('auto_course.embeddings.model', 'text-embedding-3-small'));
    }

    public function changes(): \Datacrest\Automation\Modules\AutoSeo\Changes\ChangeService
    {
        $brand = $this->c->brandCode();

        return $this->made[__FUNCTION__] ??= new \Datacrest\Automation\Modules\AutoSeo\Changes\ChangeService($this->c->db, $this->c->clock, $brand,
            $this->c->settings(), $this->c->audit(), $this->afterChange ?? static function () use ($brand): void {
                // Same as the site's own course delete: the whole site cache (lists, counts, sitemap), which includes the rule map.
                try {
                    cache()->clean();
                } catch (\Throwable) {
                    cache()->delete(\Datacrest\Automation\Modules\AutoSeo\Changes\SiteRules::cacheKey($brand));
                }
            });
    }

    /** Tests replace the cache clearing after a change. */
    public ?\Closure $afterChange = null;

    /** The page client used for crawls and change checks. */
    public function pageClient(): PageClient
    {
        return $this->pages ?? new CurlPageClient();
    }

    public function decisions(): DuplicateDecisions
    {
        return $this->made[__FUNCTION__] ??= new DuplicateDecisions($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->audit());
    }

    public function bulk(): \Datacrest\Automation\Modules\AutoSeo\Catalogue\BulkDecisions
    {
        return $this->made[__FUNCTION__] ??= new \Datacrest\Automation\Modules\AutoSeo\Catalogue\BulkDecisions($this->c->db, $this->c->brandCode(),
            $this->decisions(), $this->changes(), $this->c->audit());
    }

    public function accessLog(): string
    {
        return $this->c->config->seoAccessLog;
    }
}
