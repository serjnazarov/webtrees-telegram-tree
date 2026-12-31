<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Tree;
use Nazarov\Webtrees\Module\TelegramTree\TelegramTree;

/**
 * Typed access to this module's rows in wt_module_setting.
 *
 * Nothing is cached between requests: the webhook is stateless by design, so
 * every value is read from the database when it is needed.
 */
final class Settings
{
    public function __construct(private TelegramTree $module)
    {
    }

    // ------------------------------------------------------------------
    // Plain values
    // ------------------------------------------------------------------

    public function get(string $key, string $default = ''): string
    {
        $value = $this->module->getPreference($key);

        return $value === '' ? $default : $value;
    }

    public function set(string $key, string $value): void
    {
        $this->module->setPreference($key, $value);
    }

    public function botToken(): string
    {
        return trim($this->get('bot_token'));
    }

    /**
     * Optional HTTP(S) proxy for api.telegram.org, e.g.
     * http://user:pass@host:port. Empty string means a direct connection.
     */
    public function proxy(): string
    {
        return trim($this->get('proxy'));
    }

    public function defaultDepth(): int
    {
        $depth = (int) $this->get('default_depth', '3');

        return $depth >= 1 ? min($depth, 12) : 3;
    }

    /**
     * Подпись-водяной знак на картинках; пустая строка = выключено.
     */
    public function watermarkText(): string
    {
        $text = trim(preg_replace('/[\r\n\t]+/u', ' ', $this->get('watermark_text')) ?? '');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_substr($text, 0, 80);
    }

    /**
     * Longest side of the generated PNG, in pixels.
     */
    public function maxPixels(): int
    {
        $pixels = (int) $this->get('max_pixels', '4000');

        return $pixels >= 800 ? min($pixels, 8000) : 4000;
    }

    public function deliveryMode(): string
    {
        $mode = $this->get('delivery_mode', 'auto');

        return in_array($mode, ['auto', 'cron', 'daemon', 'webhook'], true) ? $mode : 'auto';
    }

    public function privacyMode(): string
    {
        // Public default: respect webtrees privacy. "all" is an explicit opt-in
        // for closed family sites (the bot then reads with admin rights).
        $mode = $this->get('privacy_mode', Visibility::MODE_RESPECT);

        return in_array($mode, [Visibility::MODE_ALL, Visibility::MODE_RESPECT], true)
            ? $mode
            : Visibility::MODE_RESPECT;
    }

    /**
     * Bot UI language: auto (Telegram language_code), en or ru.
     */
    public function language(): string
    {
        $lang = $this->get('language', 'auto');

        return in_array($lang, ['auto', Lang::EN, Lang::RU], true) ? $lang : 'auto';
    }

    /**
     * Last known language for a chat (used for scheduled digests).
     */
    public function chatLanguage(int $chatId): string
    {
        $lang = $this->get('lang_' . $chatId, '');

        return in_array($lang, [Lang::EN, Lang::RU], true) ? $lang : '';
    }

    public function setChatLanguage(int $chatId, string $lang): void
    {
        $lang = Lang::normalize($lang);

        if ($this->chatLanguage($chatId) !== $lang) {
            $this->set('lang_' . $chatId, $lang);
        }
    }

    public function digestFrequency(): string
    {
        $freq = $this->get('digest_frequency', 'off');

        return in_array($freq, ['off', 'daily', 'weekly'], true) ? $freq : 'off';
    }

    /**
     * Время рассылки ЧЧ:ММ по часовому поясу сайта.
     */
    public function digestTime(): string
    {
        $time = $this->get('digest_time', '09:00');

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time) !== 1) {
            return '09:00';
        }

        return $time;
    }

    /**
     * День недели для еженедельной рассылки: 1=пн … 7=вс.
     */
    public function digestWeekday(): int
    {
        $day = (int) $this->get('digest_weekday', '1');

        return $day >= 1 && $day <= 7 ? $day : 1;
    }

    /**
     * На сколько дней вперёд показывать события. 0 = не задано: 1 для
     * ежедневной, 7 для еженедельной.
     */
    public function digestHorizon(): int
    {
        $raw = trim($this->get('digest_days', ''));

        if ($raw !== '' && ctype_digit($raw)) {
            return max(1, min((int) $raw, 365));
        }

        return $this->digestFrequency() === 'weekly' ? 7 : 1;
    }

    public function digestIncludeDeaths(): bool
    {
        return $this->get('digest_include_death') === '1';
    }

    public function digestLastKey(): string
    {
        return $this->get('digest_last_key');
    }

    public function setDigestLastKey(string $key): void
    {
        $this->set('digest_last_key', $key);
    }

    public function webhookInstalled(): bool
    {
        return $this->get('webhook_installed') === '1';
    }

    public function setWebhookInstalled(bool $installed): void
    {
        $this->set('webhook_installed', $installed ? '1' : '0');
    }

    /**
     * Дерево, с которым работает бот.
     *
     * TreeService::all() фильтрует по текущему пользователю, а в поллере/вебхуке
     * пользователя нет — поэтому строим Tree прямо из строки таблицы gedcom.
     */
    public function tree(): Tree|null
    {
        $row = DB::table('gedcom')->where('gedcom_id', '=', $this->treeId())->first();

        if ($row === null) {
            $row = DB::table('gedcom')->where('gedcom_id', '>', 0)->orderBy('gedcom_id')->first();
        }

        return $row === null ? null : Tree::fromDB($row);
    }

    public function treeId(): int
    {
        return max(1, (int) $this->get('tree_id', '1'));
    }

    /**
     * Shared secret so that only Telegram can post to our webhook route.
     */
    public function secret(): string
    {
        return $this->get('webhook_secret');
    }

    /**
     * Ключ для панельного крона: без него эндпоинт /Cron отвечает 403.
     */
    public function cronKey(): string
    {
        return $this->get('cron_key');
    }

    public function ensureCronKey(): string
    {
        $key = $this->cronKey();

        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            $this->set('cron_key', $key);
        }

        return $key;
    }

    public function ensureSecret(): string
    {
        $secret = $this->secret();

        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $this->set('webhook_secret', $secret);
        }

        return $secret;
    }

    // ------------------------------------------------------------------
    // Access control (fail closed)
    // ------------------------------------------------------------------

    /**
     * @return list<int>
     */
    public function allowedChatIds(): array
    {
        $raw = $this->get('allowed_chat_ids');
        $ids = [];

        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $part = trim($part);

            if ($part !== '' && preg_match('/^-?\d+$/', $part) === 1) {
                $ids[] = (int) $part;
            }
        }

        return array_values(array_unique($ids));
    }

    public function isAllowed(int $chatId): bool
    {
        return in_array($chatId, $this->allowedChatIds(), true);
    }

    // ------------------------------------------------------------------
    // Dialog state, one JSON row per chat
    // ------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    public function chatState(int $chatId): array
    {
        $raw = $this->get('state_' . $chatId);

        if ($raw === '') {
            return [];
        }

        $state = json_decode($raw, true);

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string,mixed> $state
     */
    public function setChatState(int $chatId, array $state): void
    {
        $state['updated_at'] = time();

        $this->set('state_' . $chatId, (string) json_encode($state, JSON_UNESCAPED_UNICODE));
    }

    public function clearChatState(int $chatId): void
    {
        $this->set('state_' . $chatId, '');
    }

    // ------------------------------------------------------------------
    // Webhook de-duplication
    // ------------------------------------------------------------------

    public function lastUpdateId(): int
    {
        return (int) $this->get('last_update_id', '0');
    }

    public function setLastUpdateId(int $updateId): void
    {
        $this->set('last_update_id', (string) $updateId);
    }

    // ------------------------------------------------------------------
    // Привязка Telegram-пользователь -> персона (/me)
    // ------------------------------------------------------------------

    /**
     * @return array{xref:string,tree_id:int}|null
     */
    public function linkedPerson(int $telegramUserId): array|null
    {
        $raw = $this->get('user_' . $telegramUserId);

        if ($raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || !isset($data['xref']) || (string) $data['xref'] === '') {
            return null;
        }

        if ((int) ($data['tree_id'] ?? 0) !== $this->treeId()) {
            return null;
        }

        return [
            'xref'    => (string) $data['xref'],
            'tree_id' => (int) $data['tree_id'],
        ];
    }

    public function setLinkedPerson(int $telegramUserId, string $xref): void
    {
        $this->set('user_' . $telegramUserId, (string) json_encode([
            'xref'      => $xref,
            'tree_id'   => $this->treeId(),
            'linked_at' => time(),
        ], JSON_UNESCAPED_UNICODE));
    }

    public function clearLinkedPerson(int $telegramUserId): void
    {
        $this->set('user_' . $telegramUserId, '');
    }

    // ------------------------------------------------------------------
    // Статус cron и кэш статистики
    // ------------------------------------------------------------------

    public function cronLastAt(): int
    {
        return (int) $this->get('cron_last_at', '0');
    }

    /**
     * @return array<string,mixed>
     */
    public function cronLastResult(): array
    {
        $data = json_decode($this->get('cron_last_result'), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string,mixed> $summary
     */
    public function setCronLast(array $summary): void
    {
        $this->set('cron_last_at', (string) time());
        $this->set('cron_last_result', (string) json_encode($summary, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string,mixed>|null
     */
    public function statsCache(): array|null
    {
        $data = json_decode($this->get('stats_cache'), true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function setStatsCache(array $data): void
    {
        $this->set('stats_cache', (string) json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------
    // Saving the admin form
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $values
     */
    public function save(array $values): void
    {
        $allowed = [
            'bot_token', 'allowed_chat_ids', 'default_depth', 'max_pixels', 'tree_id', 'proxy',
            'watermark_text',
            'delivery_mode', 'privacy_mode', 'language',
            'digest_frequency', 'digest_time', 'digest_weekday', 'digest_days', 'digest_include_death',
        ];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }

            $value = trim($values[$key]);

            // Пустое поле токена не должно стирать рабочий токен: админ может
            // просто не заполнять его повторно, а бот после этого замолчит.
            if ($key === 'bot_token') {
                if ($value === '') {
                    continue;
                }

                if ($value !== $this->botToken()) {
                    // Другой бот — другая нумерация update_id.
                    $this->set('bot_token', $value);
                    $this->setLastUpdateId(0);
                    $this->setWebhookInstalled(false);
                    continue;
                }
            }

            $this->set($key, $value);
        }

        // Любая смена настроек (приватность, дерево) обнуляет кэш статистики.
        $this->set('stats_cache', '');
    }

    // ------------------------------------------------------------------
    // Trees, for the admin dropdown
    // ------------------------------------------------------------------

    /**
     * @return array<int,string> tree id => tree title
     */
    public function availableTrees(): array
    {
        try {
            /** @var TreeService $treeService */
            $treeService = Registry::container()->get(TreeService::class);
            $trees       = [];

            foreach ($treeService->all() as $tree) {
                if ($tree instanceof Tree) {
                    $trees[$tree->id()] = $tree->title();
                }
            }

            return $trees;
        } catch (\Throwable) {
            return [];
        }
    }
}
