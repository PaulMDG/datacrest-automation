<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Datacrest\Automation\Foundation\Auth\PermissionService;
use Datacrest\Automation\Foundation\Health\HealthCheck;
use Datacrest\Automation\Foundation\Settings\SettingsSchema;
use InvalidArgumentException;
use Throwable;

/**
 * Settings (permission auto_course.settings): the validated settings form, pause/resume, and who may do what.
 * Destinations, keys and the brand stay in .env and are only shown here (secrets masked as set / not set).
 */
class Settings extends AutomationController
{
    protected const BASE = 'admin/automation/settings';

    public function index(): string
    {
        $c       = $this->c;
        $health  = $c->health()->run(false);
        $pub     = $this->s->publisher();
        $ready   = $pub->readiness();
        $health[] = ['check' => 'publishing', 'status' => $ready ? 'warn' : 'ok', 'detail' => $ready ? implode(' ', $ready) : 'Ready.'];

        return $this->page('settings\index', [
            'all'      => $c->settings()->all(),
            'groups'   => SettingsSchema::groups(),
            'fields'   => SettingsSchema::FIELDS,
            'areas'    => $this->s->analysis()->areaNames(),
            'health'   => $health,
            'overall'  => HealthCheck::worst($health),
            'trusted'  => [
                'Brand'                       => ($c->config->brandName ?: '—') . ' (' . $c->brandCode() . ')',
                'Website address'             => $c->config->baseURL ?: '—',
                'OpenAI key'                  => $c->config->openaiApiKey !== '' ? 'set' : 'not set',
                'Upload method'               => $pub->uploadMode() ?: 'not set',
                '"AI generated courses" folder' => $pub->folderId() ?: 'not set',
                'Folders the importer scans'  => implode(', ', $this->s->importer()->scannedFolders) ?: 'not set',
                'Importer posts automatically' => $this->s->importer()->autoPost ? 'yes' : 'no (approval mode)',
                'Robot key file'              => $this->s->robotKeyFile() !== '' && is_readable($this->s->robotKeyFile()) ? 'present' : 'missing',
            ],
            'emergency' => $c->settings()->bool('automation.paused'),
            'modPaused' => $c->settings()->bool('auto_course.paused'),
            'seoPaused' => $c->settings()->bool('auto_seo_geo.paused'),
            'holders'   => $c->permissions()->holders(),
            'perms'     => PermissionService::PERMISSIONS,
            'staff'     => $this->staff(),
        ]);
    }

    /** Saves only the fields that changed; one invalid field stops the whole save. */
    public function save(): RedirectResponse
    {
        $areaIds = array_map('intval', array_keys($this->s->analysis()->areaNames()));
        $changes = [];
        try {
            foreach (array_keys(SettingsSchema::FIELDS) as $key) {
                $field = str_replace('.', '__', $key);
                $type  = SettingsSchema::FIELDS[$key][2];
                $raw   = $this->request->getPost($field);
                if ($this->request->getPost('present__' . $field) === null) {
                    continue; // not on the submitted form
                }
                $raw ??= in_array($type, ['bool'], true) ? '0' : ($type === 'areas' ? [] : '');
                $value = SettingsSchema::parse($key, $raw, $areaIds);
                if ($type === 'style') {
                    // Keep every house-style rule the form does not show, instead of dropping it back to the default.
                    $value = array_replace((array) $this->c->settings()->get($key), $value);
                }
                if (json_encode($value) !== json_encode($this->c->settings()->get($key))) {
                    $changes[$key] = $value;
                }
            }
        } catch (InvalidArgumentException $e) {
            return redirect()->to(site_url(self::BASE))->with('error', 'Nothing was saved. ' . $e->getMessage());
        }
        foreach ($changes as $key => $value) {
            $this->c->settings()->set($key, $value, $this->actor());
        }

        return redirect()->to(site_url(self::BASE))->with('success', $changes ? count($changes) . ' setting(s) saved: ' . implode(', ', array_map(
            static fn ($k) => SettingsSchema::FIELDS[$k][1], array_keys($changes))) . '.' : 'No changes.');
    }

    public function reset(): RedirectResponse
    {
        $key = (string) $this->request->getPost('key');
        if (! isset(SettingsSchema::FIELDS[$key])) {
            return redirect()->to(site_url(self::BASE))->with('error', 'Unknown setting.');
        }
        $this->c->settings()->unset($key, $this->actor());

        return redirect()->to(site_url(self::BASE))->with('success', SettingsSchema::FIELDS[$key][1] . ' reset to its default.');
    }

    /** Emergency stop (all automation), AUTO_COURSE pause and SEO pause; all audited. */
    public function pause(): RedirectResponse
    {
        $key = (string) $this->request->getPost('switch');
        $on  = $this->request->getPost('on') === '1';
        if (! in_array($key, SettingsSchema::PAUSE_KEYS, true)) {
            return redirect()->to(site_url(self::BASE))->with('error', 'Unknown switch.');
        }
        $this->c->settings()->set($key, $on, $this->actor());
        $what = ['automation.paused' => 'Emergency stop', 'auto_course.paused' => 'AUTO_COURSE pause', 'auto_seo_geo.paused' => 'SEO pause'][$key];

        return redirect()->to(site_url($this->request->getPost('back') === 'overview' ? 'admin/automation' : self::BASE))
            ->with($on ? 'warning' : 'success', $on ? "{$what} is ON: workers take no new jobs and no AI calls are made. Running jobs finish or are put back."
                : "{$what} is off: work continues.");
    }

    public function permissions(): RedirectResponse
    {
        $user = (int) $this->request->getPost('user_id');
        $perm = (string) $this->request->getPost('permission');
        try {
            if ($user === $this->userId() && $this->request->getPost('do') === 'revoke' && in_array($perm, ['auto_course.settings', 'auto_course.*'], true)) {
                throw new InvalidArgumentException('You cannot remove your own settings permission; ask another administrator.');
            }
            $ok = $this->request->getPost('do') === 'revoke'
                ? $this->c->permissions()->revoke($user, $perm, $this->actor())
                : $this->c->permissions()->grant($user, $perm, $this->actor());

            return redirect()->to(site_url(self::BASE) . '#permissions')->with($ok ? 'success' : 'warning', $ok ? 'Permissions updated.' : 'Nothing changed.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE) . '#permissions')->with('error', $this->safe($e));
        }
    }

    /** @return array<int, string> staff userID => name (read-only lookup in the site's users table) */
    private function staff(): array
    {
        $out = [];
        try {
            foreach ($this->c->db->table('users')->select("userID, TRIM(CONCAT(COALESCE(firstName, ''), ' ', COALESCE(surName, ''))) AS n", false)
                ->whereIn('userType', [1, 4])->orderBy('userID')->limit(200)->get()->getResultArray() as $u) {
                $out[(int) $u['userID']] = $u['n'] !== '' ? (string) $u['n'] : 'User ' . $u['userID'];
            }
        } catch (Throwable) {
        }

        return $out;
    }
}
