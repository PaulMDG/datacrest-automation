<?php

namespace Datacrest\Automation\Modules\AutoCourse;

use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueAnalysis;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\CatalogueIndex;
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
        );
    }
}
