<?php

namespace Datacrest\Automation\Modules\AutoCourse;

use Closure;
use Datacrest\Automation\Foundation\Ai\Http\CurlTransport;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Google\DriveGateway;
use Datacrest\Automation\Foundation\Google\GoogleDrive;
use Datacrest\Automation\Foundation\Google\GoogleHttp;
use Datacrest\Automation\Foundation\Google\GoogleSheets;
use Datacrest\Automation\Foundation\Google\OAuthOwnerAuth;
use Datacrest\Automation\Foundation\Google\ServiceAccountAuth;
use Datacrest\Automation\Foundation\Google\SheetGateway;
use Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip;
use Datacrest\Automation\Modules\AutoCourse\Publish\ImporterBridge;
use Datacrest\Automation\Modules\AutoCourse\Publish\LiveEditService;
use Datacrest\Automation\Modules\AutoCourse\Publish\PublishService;
use Datacrest\Automation\Modules\AutoCourse\Report\DigestService;
use Datacrest\Automation\Modules\AutoCourse\Report\InsightsService;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueAnalysis;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueIndex;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\TitleEmbeddings;
use Datacrest\Automation\Modules\AutoCourse\Generate\ContentValidator;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Generate\TitleList;
use Datacrest\Automation\Modules\AutoCourse\Recommend\DuplicateDetector;
use Datacrest\Automation\Modules\AutoCourse\Recommend\OpportunityScorer;
use Datacrest\Automation\Modules\AutoCourse\Recommend\RecommendationService;
use Datacrest\Automation\Modules\AutoCourse\Recommend\StatusMachine;

/** Builds the AUTO_COURSE services on top of the foundation container (one instance per container). */
final class AutoCourseServices
{
    private static \WeakMap $instances;

    private array $made = [];

    private function __construct(private readonly Container $c)
    {
    }

    public static function for(Container $c): self
    {
        self::$instances ??= new \WeakMap();

        return self::$instances[$c] ??= new self($c);
    }

    public function index(): CatalogueIndex
    {
        return $this->made[__FUNCTION__] ??= new CatalogueIndex($this->c->db, $this->c->clock, $this->c->settings(), $this->c->brandCode(),
            $this->c->config->crossBrandCode, $this->c->config->crossBrandDatabase);
    }

    public function analysis(): CatalogueAnalysis
    {
        return $this->made[__FUNCTION__] ??= new CatalogueAnalysis($this->c->db, $this->c->brandCode());
    }

    public function duplicates(): DuplicateDetector
    {
        return $this->made[__FUNCTION__] ??= new DuplicateDetector($this->c->db, $this->c->settings(), $this->c->brandCode(), $this->c->config->crossBrandCode,
            $this->embeddings());
    }

    /** "Same meaning" title vectors (off unless auto_course.embeddings is on and the embedding model has a price). */
    public function embeddings(): TitleEmbeddings
    {
        return $this->made[__FUNCTION__] ??= new TitleEmbeddings($this->c->db, $this->c->settings(), $this->c->ai(), $this->c->clock, $this->c->brandCode());
    }

    public function scorer(): OpportunityScorer
    {
        return $this->made[__FUNCTION__] ??= new OpportunityScorer($this->c->settings());
    }

    public function machine(): StatusMachine
    {
        return $this->made[__FUNCTION__] ??= new StatusMachine($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->audit(), $this->c->outbox());
    }

    public function recommendations(): RecommendationService
    {
        return $this->made[__FUNCTION__] ??= new RecommendationService(
            $this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->config->brandName ?: $this->c->brandCode(), $this->c->config->timezone,
            $this->c->settings(), $this->c->gate(), $this->c->queue(), $this->c->ai(), $this->c->prices(),
            $this->index(), $this->analysis(), $this->duplicates(), $this->scorer(), $this->machine(),
            $this->c->audit(), $this->c->outbox(), $this->c->config->jobHandlers,
            fn (array $row, $actor): int => $this->generations()->createFromRecommendation($row, $actor),
        );
    }

    /** Names that must never appear in generated course text (both brands and the platform). */
    public const BRAND_NAMES = ['Skills for Africa', 'SkillsforAfrica', 'Data-Afrique', 'Data Afrique', 'Dataafrique', 'Datacrest'];

    public function validator(): ContentValidator
    {
        return $this->made[__FUNCTION__] ??= new ContentValidator($this->c->db, $this->c->settings(), $this->duplicates(), $this->c->brandCode(),
            array_values(array_unique(array_filter([...self::BRAND_NAMES, $this->c->config->brandName]))), new \Datacrest\Automation\Modules\AutoCourse\Document\ParserRoundTrip());
    }

    public function generations(): GenerationService
    {
        if (! isset($this->made[__FUNCTION__])) {
            $g = $this->made[__FUNCTION__] = new GenerationService(
                $this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->config->brandName ?: $this->c->brandCode(), $this->c->config->timezone,
                $this->c->settings(), $this->c->gate(), $this->c->queue(), $this->c->ai(), $this->analysis(), $this->duplicates(), $this->validator(),
                $this->machine(), $this->c->audit(), $this->c->outbox(), $this->recommendations()->estimateGenerationCost(),
            );
            $g->onApproved(fn (int $id, bool $automatic) => $this->publisher()->afterApproval($id, $automatic));
        }

        return $this->made[__FUNCTION__];
    }

    public function titleList(): TitleList
    {
        return $this->made[__FUNCTION__] ??= new TitleList($this->c->db, $this->c->clock, $this->c->brandCode(), $this->generations(),
            $this->c->audit(), $this->c->gate(), (bool) $this->c->settings()->get('auto_course.title_list.enabled', true));
    }

    // ------------------------------------------------------------------ publishing (Milestone 4)

    private ?DriveGateway $driveOverride   = null;
    private ?SheetGateway $sheetsOverride  = null;
    private ?ImporterBridge $importerOverride = null;
    private ?Closure $httpGetOverride      = null;
    private ?Closure $schedulerOverride    = null;
    private bool $googleOverridden         = false;

    /** Tests and staging rehearsals: replace Google, the importer bridge, the page fetch and the scheduler. */
    public function useFakes(?DriveGateway $drive, ?SheetGateway $sheets, ?ImporterBridge $importer = null, ?Closure $httpGet = null, ?Closure $scheduler = null): void
    {
        [$this->driveOverride, $this->sheetsOverride, $this->importerOverride, $this->httpGetOverride, $this->schedulerOverride, $this->googleOverridden]
            = [$drive, $sheets, $importer, $httpGet, $scheduler, true];
        unset($this->made['publisher']);
    }

    public function importer(): ImporterBridge
    {
        return $this->importerOverride ?? ($this->made[__FUNCTION__] ??= ImporterBridge::fromSite($this->c->db));
    }

    /** Robot key: automation.googleKeyFile, else the key the site's course import already uses. */
    public function robotKeyFile(): string
    {
        $k = $this->c->config->googleKeyFile;
        if ($k === '' && class_exists(\Config\CourseImport::class)) {
            $k = (string) (config('CourseImport')->keyFile ?? '');
        }

        return $k;
    }

    public function drive(): ?DriveGateway
    {
        if ($this->googleOverridden) {
            return $this->driveOverride;
        }

        return $this->made[__FUNCTION__] ??= (function (): ?DriveGateway {
            $mode = $this->c->config->googleUploadMode;
            $http = new CurlTransport();
            $auth = match ($mode) {
                'service_account' => is_readable($this->robotKeyFile()) ? new ServiceAccountAuth($this->robotKeyFile(), ['https://www.googleapis.com/auth/drive'], $http, $this->c->clock) : null,
                'oauth_owner'     => is_readable(rtrim($this->c->config->googleSecretsDir, '/') . '/google-oauth-token.json') ? new OAuthOwnerAuth($this->c->config->googleSecretsDir, $http, $this->c->clock) : null,
                default           => null,
            };

            return $auth ? new GoogleDrive(new GoogleHttp($auth, $http)) : null;
        })();
    }

    /** Read-only Sheets access as the robot (the import sheet is shared with it). */
    public function sheets(): ?SheetGateway
    {
        if ($this->googleOverridden) {
            return $this->sheetsOverride;
        }
        $key = $this->robotKeyFile();

        return $this->made[__FUNCTION__] ??= ($key !== '' && is_readable($key)
            ? new GoogleSheets(new GoogleHttp(new ServiceAccountAuth($key, ['https://www.googleapis.com/auth/spreadsheets.readonly'], new CurlTransport(), $this->c->clock), new CurlTransport()))
            : null);
    }

    public function publisher(): PublishService
    {
        return $this->made[__FUNCTION__] ??= new PublishService(
            $this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->config->timezone, $this->c->config->baseURL ?: (string) config('App')->baseURL,
            $this->c->config->googleUploadMode, $this->c->config->generatedFolderId, $this->c->settings(), $this->c->gate(), $this->c->queue(),
            $this->generations(), $this->importer(), new ParserRoundTrip(), $this->drive(), $this->sheets(), $this->c->audit(), $this->c->notifier(),
            $this->httpGetOverride ?? self::pageFetcher(), $this->schedulerOverride ?? $this->siteScheduler(),
        );
    }

    public function liveEdits(): LiveEditService
    {
        return $this->made[__FUNCTION__] ??= new LiveEditService($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->settings(), $this->c->gate(),
            $this->c->queue(), $this->generations(), new ParserRoundTrip(), $this->c->audit());
    }

    // ------------------------------------------------------------------ reporting (Milestone 5)

    public function insights(): InsightsService
    {
        return $this->made[__FUNCTION__] ??= new InsightsService($this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->config->timezone,
            $this->c->settings(), $this->c->gate(), $this->c->queue(), $this->c->budget());
    }

    public function digest(): DigestService
    {
        return $this->made[__FUNCTION__] ??= new DigestService($this->insights(), $this->c->settings(), $this->c->notifier(), $this->c->clock,
            $this->c->config->timezone, $this->c->config->brandName ?: $this->c->brandCode(), $this->c->config->baseURL ?: (string) config('App')->baseURL);
    }

    private static function pageFetcher(): Closure
    {
        return static function (string $url): array {
            $r = (new CurlTransport())->request('GET', $url, ['User-Agent: DatacrestPublishCheck/1.0'], null, 20);
            if ($r->status === 0) {
                throw new \RuntimeException((string) $r->transportError);
            }

            return ['status' => $r->status, 'body' => $r->body];
        };
    }

    /**
     * The same scheduler call the importer makes: SFA ScheduleKeeper (9 cities); DA CourseScheduler (Nairobi);
     * Macskills .com ComSchedules (5 centres, ScheduleRules); Macskills .org NairobiSchedules (Nairobi, every Monday).
     * Fees always come from the site's own rules, never from AI output.
     */
    private function siteScheduler(): Closure
    {
        return self::schedulerFor($this->c->config->scheduler);
    }

    /** @return Closure(int, string, int): int dates added for (courseId, slug, days) */
    public static function schedulerFor(string $scheduler): Closure
    {
        $which = strtolower($scheduler);

        return static function (int $courseId, string $slug, int $days) use ($which): int {
            return match ($which) {
                'schedulekeeper'  => (int) (\App\Libraries\ScheduleKeeper::scheduleNewCourse($courseId, $slug, $days, null, 0)['added'] ?? 0),
                'coursescheduler' => (int) \App\Libraries\CourseScheduler::scheduleCourse($courseId, $slug, $days, 0),
                'comcentres'      => (int) \App\Services\ComSchedules::create($courseId, $days, 0),
                'nairobiweekly'   => self::nairobiWeekly($courseId, $days),
                default           => throw new \RuntimeException('automation.scheduler is not set (schedulekeeper, coursescheduler, comcentres or nairobiweekly).'),
            };
        };
    }

    private static function nairobiWeekly(int $courseId, int $days): int
    {
        $r = \App\Services\NairobiSchedules::create($courseId, $days, (float) \App\Services\NairobiSchedules::feeFor($days), 0, 0);
        if (! empty($r['error'])) {
            throw new \RuntimeException('NairobiSchedules: ' . $r['error']);
        }

        return (int) ($r['created'] ?? 0);
    }
}
