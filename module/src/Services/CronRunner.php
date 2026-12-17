<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use DateTimeImmutable;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Session;
use Nazarov\Webtrees\Module\TelegramTree\Http\WebhookHandler;
use Nazarov\Webtrees\Module\TelegramTree\TelegramTree;
use Throwable;

/**
 * Один cron-тик для всех режимов доставки: дайджест + опрос Telegram
 * (one-shot) или сторож фонового демона.
 *
 * Вызывается из GET /module/_telegram-tree_/Cron?key=..., поэтому на обычном
 * шаред-хостинге человеку достаточно одной cron-задачи в панели.
 */
final class CronRunner
{
    public function __construct(private TelegramTree $module, private Settings $settings)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function tick(): array
    {
        $this->ensureImpersonation();

        $summary = ['ok' => true, 'at' => time()];

        try {
            $summary['digest'] = $this->runDigestIfDue();
        } catch (Throwable $ex) {
            $this->module->logError('digest', $ex);
            $summary['digest'] = 'error';
        }

        try {
            $summary['transport'] = $this->handleTransport();
        } catch (Throwable $ex) {
            $this->module->logError('cron', $ex);
            $summary['transport'] = 'error';
        }

        $this->settings->setCronLast($summary);

        return $summary;
    }

    /**
     * Ручной запуск дайджеста из админки: вне расписания и без сдвига guard'а.
     *
     * @return array{ok:bool,events:int,sent:int}
     */
    public function sendDigestNow(): array
    {
        $this->ensureImpersonation();

        try {
            return $this->sendDigest();
        } catch (Throwable $ex) {
            $this->module->logError('digest', $ex);

            return ['ok' => false, 'events' => 0, 'sent' => 0];
        }
    }

    /**
     * Cron-URL вызывается гостем (без сессии админа). В режиме «показывать всех»
     * подменяем пользователя на администратора, как это делают poll.php и
     * webhook.php, иначе webtrees спрячет живых.
     */
    private function ensureImpersonation(): void
    {
        if ($this->settings->privacyMode() !== Visibility::MODE_ALL) {
            return;
        }

        try {
            if (Auth::id() !== null) {
                return;
            }

            $adminId = (int) (DB::table('user_setting')
                ->where('setting_name', '=', 'canadmin')
                ->where('setting_value', '=', '1')
                ->value('user_id') ?? 0);

            if ($adminId > 0) {
                Session::put('wt_user', $adminId);
            }
        } catch (Throwable $ex) {
            $this->module->logError('impersonate', $ex);
        }
    }

    private function runDigestIfDue(): string
    {
        if ($this->settings->digestFrequency() === 'off') {
            return 'off';
        }

        $freq = $this->settings->digestFrequency();
        $now  = time();

        if ($freq === 'weekly') {
            if ((int) date('N', $now) !== $this->settings->digestWeekday()) {
                return 'not_due';
            }
            $key = date('o-\WW', $now);
        } else {
            $key = date('Y-m-d', $now);
        }

        if (date('H:i', $now) < $this->settings->digestTime()) {
            return 'not_due';
        }

        if ($this->settings->digestLastKey() === $key) {
            return 'already';
        }

        $result = $this->sendDigest();
        $this->settings->setDigestLastKey($key);

        if (($result['events'] ?? 0) === 0) {
            return 'empty';
        }

        return ($result['ok'] ?? false) ? 'sent:' . (int) $result['sent'] : 'error';
    }

    /**
     * @return array{ok:bool,events:int,sent:int}
     */
    private function sendDigest(): array
    {
        $tree = $this->settings->tree();

        if ($tree === null) {
            return ['ok' => false, 'events' => 0, 'sent' => 0];
        }

        $visibility = new Visibility($this->settings);
        $days       = $this->settings->digestHorizon();
        $from       = new DateTimeImmutable('today');
        $to         = $from->modify('+' . max(0, $days - 1) . ' days');

        // Group allowed chats by response language so each chat gets the
        // digest in its own language (forced setting, remembered chat language
        // or the webtrees locale as fallback).
        $forced  = $this->settings->language();
        $byLang  = [];

        foreach ($this->settings->allowedChatIds() as $chatId) {
            $chatLang = $forced === 'auto'
                ? ($this->settings->chatLanguage($chatId) ?: Lang::current())
                : $forced;
            $byLang[Lang::normalize($chatLang)][] = $chatId;
        }

        $api    = $this->module->api();
        $sent   = 0;
        $events = 0;

        foreach ($byLang as $lang => $chatIds) {
            $collection = (new Events($this->settings, $visibility, $lang))->collect(
                $tree,
                $from,
                $to,
                $this->settings->digestIncludeDeaths()
            );

            $events = max($events, (int) $collection['total']);

            if ($collection['total'] === 0) {
                continue;
            }

            $text = Events::formatDigest($collection, $from, $days, $lang);

            foreach ($chatIds as $chatId) {
                try {
                    $result = $api->sendMessage($chatId, $text);

                    if (($result['ok'] ?? false) === true) {
                        $sent++;
                    }
                } catch (Throwable $ex) {
                    $this->module->logError('digest', $ex);
                }
            }
        }

        if ($events === 0) {
            return ['ok' => true, 'events' => 0, 'sent' => 0];
        }

        return ['ok' => $sent > 0, 'events' => $events, 'sent' => $sent];
    }

    private function handleTransport(): string
    {
        if ($this->settings->botToken() === '') {
            return 'no_token';
        }

        $mode = $this->settings->deliveryMode();

        if ($mode === 'webhook') {
            return 'webhook';
        }

        if ($mode === 'daemon') {
            return ($this->module->pollerRunning() || $this->module->legacyPollerRunning())
                ? 'daemon_running'
                : $this->ensureDaemon();
        }

        if ($mode === 'cron') {
            return $this->pollOnce();
        }

        // auto: вебхук (если ставили) -> демон (если крутится или есть exec)
        // -> one-shot.
        if ($this->settings->webhookInstalled()) {
            return 'webhook';
        }

        if ($this->module->pollerRunning() || $this->module->legacyPollerRunning()) {
            return 'daemon_running';
        }

        if ($this->canExec()) {
            return $this->ensureDaemon();
        }

        return $this->pollOnce();
    }

    private function ensureDaemon(): string
    {
        if (!$this->canExec()) {
            return 'no_exec';
        }

        $this->module->startPoller();

        return 'daemon_started';
    }

    private function canExec(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('exec', $disabled, true);
    }

    private function pollOnce(): string
    {
        $moduleDir = dirname($this->module->resourcesFolder());
        $lockPath  = SitePaths::tempFile($moduleDir, 'poll.lock');
        $lock      = @fopen($lockPath, 'c');

        if ($lock === false) {
            return 'lock_error';
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return 'busy';
        }

        try {
            $timeout = $this->pollTimeout();

            if ($timeout > 0) {
                @ignore_user_abort(true);

                if (function_exists('set_time_limit')) {
                    @set_time_limit($timeout + 15);
                }
            }

            $api    = $this->module->api();
            $secret = $this->settings->ensureSecret();
            $last   = $this->settings->lastUpdateId();

            $result = $api->getUpdates($last + 1, $timeout);

            if (($result['ok'] ?? false) !== true) {
                $description = substr((string) ($result['description'] ?? 'unknown'), 0, 120);

                return 'error:' . $description;
            }

            $updates   = is_array($result['result'] ?? null) ? $result['result'] : [];
            $handler   = new WebhookHandler($this->module, $this->settings, $api);
            $processed = 0;

            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }

                try {
                    $handler->handleUpdate($update, $secret);
                    $processed++;
                } catch (Throwable $ex) {
                    $this->module->logError('cron', $ex);
                }
            }

            return 'polled:' . count($updates) . '/' . $processed;
        } catch (Throwable $ex) {
            $this->module->logError('cron', $ex);

            return 'error';
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Длинный поллинг не дольше, чем позволяет max_execution_time хостинга.
     */
    private function pollTimeout(): int
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit <= 0) {
            return 25;
        }

        if ($limit <= 10) {
            return 0;
        }

        return max(1, min(25, $limit - 8));
    }
}
