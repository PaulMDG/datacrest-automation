<?php

namespace Datacrest\Automation\Foundation\Notify;

use Closure;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;

/**
 * Admin e-mail notifications with storm protection: at most ONE e-mail per notice type per hour. Further notices of
 * the same type in that hour are counted and mentioned in the next e-mail. Recipients come from settings only.
 */
class Notifier
{
    /**
     * @param Closure(string $to, string $subject, string $html): bool $mailer
     */
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Clock $clock,
        private readonly string $brandName,
        private readonly Closure $mailer,
    ) {
    }

    /** @return string sent | suppressed | no_recipients | failed */
    public function notify(string $type, string $subject, string $text): string
    {
        $recipients = array_values(array_filter((array) $this->settings->get('notify.recipients', []),
            static fn ($e) => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL)));
        if ($recipients === []) {
            return 'no_recipients';
        }

        $hour  = $this->clock->now()->format('Y-m-d H');
        $key   = 'notify.' . preg_replace('/[^a-z0-9_]/', '_', strtolower($type));
        $state = (array) $this->settings->getSystem($key, []);
        if (($state['hour'] ?? '') === $hour) {
            $state['suppressed'] = (int) ($state['suppressed'] ?? 0) + 1;
            $this->settings->setSystem($key, $state);

            return 'suppressed';
        }

        $extra = (int) ($state['suppressed'] ?? 0);
        $html  = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES)) . '</p>';
        if ($extra > 0) {
            $html .= '<p><em>' . $extra . ' similar notice(s) were held back in the previous hour.</em></p>';
        }
        $html .= '<p style="color:#777;font-size:12px">' . htmlspecialchars($this->brandName, ENT_QUOTES)
            . ' automation · ' . $this->clock->now()->format('Y-m-d H:i') . ' UTC</p>';

        $ok = true;
        foreach ($recipients as $to) {
            $ok = ($this->mailer)($to, '[' . $this->brandName . ' automation] ' . $subject, $html) && $ok;
        }
        $this->settings->setSystem($key, ['hour' => $hour, 'suppressed' => 0, 'last_ok' => $ok]);

        return $ok ? 'sent' : 'failed';
    }
}
