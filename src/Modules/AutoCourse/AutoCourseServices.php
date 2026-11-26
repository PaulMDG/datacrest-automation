<?php

namespace Datacrest\Automation\Modules\AutoCourse;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueAnalysis;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueIndex;
use Datacrest\Automation\Modules\AutoCourse\Generate\ContentValidator;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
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
        return $this->made[__FUNCTION__] ??= new DuplicateDetector($this->c->db, $this->c->settings(), $this->c->brandCode(), $this->c->config->crossBrandCode);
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
        return $this->made[__FUNCTION__] ??= new GenerationService(
            $this->c->db, $this->c->clock, $this->c->brandCode(), $this->c->config->brandName ?: $this->c->brandCode(), $this->c->config->timezone,
            $this->c->settings(), $this->c->gate(), $this->c->queue(), $this->c->ai(), $this->analysis(), $this->duplicates(), $this->validator(),
            $this->machine(), $this->c->audit(), $this->c->outbox(), $this->recommendations()->estimateGenerationCost(),
        );
    }
}
