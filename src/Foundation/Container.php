<?php

namespace Datacrest\Automation\Foundation;

use CodeIgniter\Database\BaseConnection;
use Closure;
use Datacrest\Automation\Config\Automation;
use Datacrest\Automation\Foundation\Ai\AiClient;
use Datacrest\Automation\Foundation\Ai\AiProvider;
use Datacrest\Automation\Foundation\Ai\BudgetGuard;
use Datacrest\Automation\Foundation\Ai\Http\CurlTransport;
use Datacrest\Automation\Foundation\Ai\OpenAiProvider;
use Datacrest\Automation\Foundation\Ai\PriceTable;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Auth\PermissionService;
use Datacrest\Automation\Foundation\Brand\BrandRepository;
use Datacrest\Automation\Foundation\Events\Outbox;
use Datacrest\Automation\Foundation\Health\HealthCheck;
use Datacrest\Automation\Foundation\Jobs\JobHandler;
use Datacrest\Automation\Foundation\Jobs\JobQueue;
use Datacrest\Automation\Foundation\Jobs\Worker;
use Datacrest\Automation\Foundation\Modules\EntitlementRepository;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Modules\ModuleRegistry;
use Datacrest\Automation\Foundation\Notify\Notifier;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Builds the foundation services for this site (one instance each per request/command).
 * Tests construct it with the test DB connection, a frozen clock, a fake AI provider and a fake mailer.
 */
class Container
{
    private static ?self $shared = null;

    private array $made = [];

    public function __construct(
        public readonly BaseConnection $db,
        public readonly Automation $config,
        public readonly Clock $clock = new Clock(),
        private readonly ?AiProvider $aiProvider = null,
        private readonly ?Closure $mailer = null,
        private readonly ?Closure $isStaff = null,
    ) {
    }

    /** The container for the running site (default DB group, site .env config). */
    public static function shared(): self
    {
        return self::$shared ??= new self(db_connect(), config(Automation::class));
    }

    public static function reset(): void
    {
        self::$shared = null;
    }

    public function brandCode(): string
    {
        return $this->config->brandCode;
    }

    public function audit(): AuditLogger
    {
        return $this->made[__FUNCTION__] ??= new AuditLogger($this->db, $this->clock, $this->brandCode());
    }

    public function settings(): SettingsRepository
    {
        return $this->made[__FUNCTION__] ??= new SettingsRepository($this->db, $this->clock, $this->brandCode(), $this->config->defaults, $this->audit());
    }

    public function brands(): BrandRepository
    {
        return $this->made[__FUNCTION__] ??= new BrandRepository($this->db, $this->config, $this->clock);
    }

    public function registry(): ModuleRegistry
    {
        return $this->made[__FUNCTION__] ??= new ModuleRegistry($this->db, $this->clock);
    }

    public function entitlements(): EntitlementRepository
    {
        return $this->made[__FUNCTION__] ??= new EntitlementRepository($this->db, $this->clock, $this->brandCode(), $this->audit());
    }

    public function permissions(): PermissionService
    {
        return $this->made[__FUNCTION__] ??= new PermissionService($this->db, $this->clock, $this->brandCode(),
            $this->isStaff ?? $this->siteStaffCheck(), $this->audit());
    }

    public function gate(): ModuleGate
    {
        return $this->made[__FUNCTION__] ??= new ModuleGate($this->registry(), $this->entitlements(), $this->settings(), $this->permissions());
    }

    public function outbox(): Outbox
    {
        return $this->made[__FUNCTION__] ??= new Outbox($this->db, $this->clock, $this->brandCode());
    }

    public function notifier(): Notifier
    {
        return $this->made[__FUNCTION__] ??= new Notifier($this->settings(), $this->clock,
            $this->config->brandName ?: $this->brandCode(), $this->mailer ?? $this->siteMailer());
    }

    public function prices(): PriceTable
    {
        return $this->made[__FUNCTION__] ??= new PriceTable($this->settings());
    }

    public function budget(): BudgetGuard
    {
        return $this->made[__FUNCTION__] ??= new BudgetGuard($this->db, $this->settings(), $this->prices(), $this->clock,
            $this->brandCode(), $this->config->timezone, $this->notifier());
    }

    public function aiProvider(): AiProvider
    {
        return $this->made[__FUNCTION__] ??= $this->aiProvider ?? new OpenAiProvider(
            $this->config->openaiApiKey, new CurlTransport(), $this->config->openaiBaseUrl,
            $this->config->openaiTimeout, $this->config->openaiMaxRetries
        );
    }

    public function ai(): AiClient
    {
        return $this->made[__FUNCTION__] ??= new AiClient($this->aiProvider(), $this->budget(), $this->prices());
    }

    public function queue(): JobQueue
    {
        return $this->made[__FUNCTION__] ??= new JobQueue($this->db, $this->clock, $this->brandCode(),
            (int) $this->settings()->get('jobs.default_max_attempts', 3));
    }

    public function worker(?Closure $log = null): Worker
    {
        $handlers = $this->config->jobHandlers;

        return new Worker($this->queue(), $this->gate(), $this->settings(), $this->clock,
            function (string $type) use ($handlers): ?JobHandler {
                $class = $handlers[$type] ?? null;
                if ($class === null || ! is_subclass_of($class, JobHandler::class)) {
                    return null;
                }

                return method_exists($class, 'fromContainer') ? $class::fromContainer($this) : new $class();
            }, $log);
    }

    public function health(): HealthCheck
    {
        return new HealthCheck($this->db, $this->clock, $this->brands(), $this->settings(), $this->gate(), $this->queue(),
            $this->budget(), $this->aiProvider(), $this->config->openaiApiKey !== '' || $this->aiProvider !== null);
    }

    /** Staff = userType 1 or 4 in the site's own users table (read-only lookup). */
    private function siteStaffCheck(): Closure
    {
        return function (int $userId): bool {
            $row = $this->db->query('SELECT userType FROM users WHERE userID = ? LIMIT 1', [$userId])->getRow();

            return $row !== null && in_array((int) $row->userType, [1, 4], true);
        };
    }

    /** Uses the site's existing EmailService (same SMTP settings as all other admin mail). */
    private function siteMailer(): Closure
    {
        return static function (string $to, string $subject, string $html): bool {
            if (class_exists(\App\Services\EmailService::class)) {
                return (new \App\Services\EmailService(service('email')))->send($to, '', $subject, $html);
            }
            $e = service('email');
            $e->setTo($to)->setSubject($subject)->setMessage($html)->setMailType('html');

            return $e->send(false);
        };
    }
}
