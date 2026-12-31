<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Fisharebest\Webtrees\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Nazarov\Webtrees\Module\TelegramTree\Http\WebhookHandler;
use Nazarov\Webtrees\Module\TelegramTree\Services\CronRunner;
use Nazarov\Webtrees\Module\TelegramTree\Services\FontLocator;
use Nazarov\Webtrees\Module\TelegramTree\Services\Lang;
use Nazarov\Webtrees\Module\TelegramTree\Services\Settings;
use Nazarov\Webtrees\Module\TelegramTree\Services\SitePaths;
use Nazarov\Webtrees\Module\TelegramTree\Services\TelegramApi;

use function redirect;
use function response;

/**
 * Telegram Tree.
 *
 * Turns the existing family Telegram bot into a two-way bot: search a person,
 * build a compact chart of their direct ancestors / descendants / both, render
 * it to PNG and send the file back to the chat.
 *
 * Public routes (no login): Webhook. Everything else requires a webtrees admin.
 * The module never writes to the genealogy data; it only reads.
 */
class TelegramTree extends AbstractModule implements ModuleConfigInterface, ModuleCustomInterface
{
    use ModuleConfigTrait;
    use ModuleCustomTrait;
    use ViewResponseTrait;

    public const CUSTOM_AUTHOR    = 'Sergey Nazarov';
    public const CUSTOM_VERSION   = '0.7.2';
    public const CUSTOM_WEBSITE   = 'https://github.com/serjnazarov/webtrees-telegram-tree';

    /**
     * Services are created lazily: $this->name() is empty until webtrees has
     * loaded the module (setName() runs after the constructor), so anything
     * that stores settings must not be built in __construct().
     */
    private ?Settings $settings = null;

    private ?TelegramApi $api = null;

    public function title(): string
    {
        return I18N::translate('Telegram Tree');
    }

    public function description(): string
    {
        return I18N::translate('Finds a person in the tree, draws a compact ancestors, descendants or hourglass chart and sends it to Telegram as a PNG file.');
    }

    public function customModuleAuthorName(): string
    {
        return self::CUSTOM_AUTHOR;
    }

    public function customModuleVersion(): string
    {
        return self::CUSTOM_VERSION;
    }

    public function customModuleSupportUrl(): string
    {
        return self::CUSTOM_WEBSITE . '/issues';
    }

    /**
     * webtrees fetches this URL once a day and compares the first line with
     * customModuleVersion(); update the VERSION file in the repository on release.
     */
    public function customModuleLatestVersionUrl(): string
    {
        return 'https://raw.githubusercontent.com/serjnazarov/webtrees-telegram-tree/main/VERSION';
    }

    public function resourcesFolder(): string
    {
        return dirname(__DIR__) . '/resources/';
    }

    public function boot(): void
    {
        View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');
    }

    public function customTranslations(string $language): array
    {
        $file = $this->resourcesFolder() . 'langs/' . $language . '.php';

        if (!is_file($file)) {
            return [];
        }

        $translations = require $file;

        return is_array($translations) ? $translations : [];
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this);
    }

    /**
     * Cron-сторож: если поллер не запущен — поднять его.
     *
     * Вызывается панельным кроном по URL с ключом (как у соседних telegram-модулей).
     * Панельный cron не умеет держать демоны, поэтому процесс поднимается отсюда
     * через nohup+setsid, а этот эндпоинт лишь проверяет, что он жив.
     */
    public function getCronAction(ServerRequestInterface $request): ResponseInterface
    {
        $key = Validator::queryParams($request)->string('key', '');

        if ($key === '' || !hash_equals($this->settings()->cronKey(), $key)) {
            return response(['success' => false, 'message' => 'Forbidden'], 403);
        }

        if (Validator::queryParams($request)->string('ps', '') === '1') {
            $out = [];
            exec('ps -eo pid,etime,args 2>&1', $out);
            $lines = array_values(array_filter($out, static fn (string $l): bool => str_contains($l, 'poll.php')));

            return response(['success' => true, 'procs' => $lines, 'tmp' => sys_get_temp_dir()]);
        }

        if (Validator::queryParams($request)->string('stop', '') === '1') {
            $this->stopPoller();

            return response(['success' => true, 'state' => 'stopped']);
        }

        if (Validator::queryParams($request)->string('restart', '') === '1') {
            $this->stopPoller();
        } else {
            $summary = (new CronRunner($this, $this->settings()))->tick();

            return response(['success' => true] + $summary);
        }

        if ($this->pollerRunning()) {
            return response(['success' => true, 'state' => 'running']);
        }

        $log = $this->startPoller();

        return response(['success' => true, 'state' => 'started', 'log' => $log]);
    }

    private function moduleDir(): string
    {
        return dirname($this->resourcesFolder());
    }

    private function pollerLockFile(): string
    {
        return SitePaths::tempFile($this->moduleDir(), 'poll.lock');
    }

    private function pollerStopFile(): string
    {
        return SitePaths::tempFile($this->moduleDir(), 'poll.stop');
    }

    private function lockHeld(string $path, bool $mustExist): bool
    {
        if ($mustExist && !is_file($path)) {
            return false;
        }

        $lock = @fopen($path, 'c');

        if ($lock === false) {
            return false;
        }

        $running = true;

        if (flock($lock, LOCK_EX | LOCK_NB)) {
            $running = false;
            flock($lock, LOCK_UN);
        }

        fclose($lock);

        return $running;
    }

    public function pollerRunning(): bool
    {
        return $this->lockHeld($this->pollerLockFile(), false);
    }

    /**
     * Старое имя lock-файла без хэша: на него может держать замок поллер,
     * запущенный до обновления кода (на проде их надо просто перезапустить).
     */
    public function legacyPollerRunning(): bool
    {
        return $this->lockHeld(SitePaths::legacyTempFile('poll.lock'), true);
    }

    /**
     * Мягко остановить поллер: флаг + kill по ps (процесс живёт в контейнере
     * веб-сервера, из SSH его не видно). Ищем только процесс этого сайта.
     */
    public function stopPoller(): void
    {
        touch($this->pollerStopFile());
        touch(SitePaths::legacyTempFile('poll.stop'));

        $script = $this->moduleDir() . '/poll.php';
        $lines  = [];
        exec('ps -eo pid,args 2>&1', $lines);

        foreach ($lines as $line) {
            if (str_contains($line, $script)) {
                $pid = (int) trim((string) strtok(trim($line), ' '));

                if ($pid > 1) {
                    exec('kill ' . $pid . ' 2>/dev/null');
                }
            }
        }

        usleep(1500000);
        @unlink($this->pollerStopFile());
        @unlink(SitePaths::legacyTempFile('poll.stop'));
    }

    /**
     * Запустить поллер в фоне и вернуть путь к логу.
     */
    public function startPoller(): string
    {
        // Настоящий путь, без resources/.. — иначе pkill/ps по имени не находят процесс.
        $script = $this->moduleDir() . '/poll.php';
        $logDir = dirname(Webtrees::ROOT_DIR) . '/log';
        $log    = is_dir($logDir) && is_writable($logDir)
            ? $logDir . '/telegram-tree-poll.log'
            : SitePaths::tempFile($this->moduleDir(), 'poll.log');

        // В web-SAPI PHP_BINARY — это php-fpm, его нельзя запускать с аргументом-скриптом
        // (получаются HTTP-заголовки в логе вместо работы поллера). Нужен CLI-бинарник.
        $binary = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';

        if (!is_executable($binary)) {
            $binary = '/usr/bin/php';
        }

        $command = 'nohup setsid ' . escapeshellarg($binary) . ' ' . escapeshellarg($script)
            . ' >> ' . escapeshellarg($log) . ' 2>&1 &';

        exec($command);

        return $log;
    }

    public function api(): TelegramApi
    {
        return $this->api ??= new TelegramApi($this->settings()->botToken(), $this->settings()->proxy());
    }

    // ---------------------------------------------------------------------
    // Public route: Telegram webhook
    // ---------------------------------------------------------------------

    public function postWebhookAction(ServerRequestInterface $request): ResponseInterface
    {
        // Always answer 200 with an empty body: a non-2xx makes Telegram retry
        // the same update for hours, which floods the chat with duplicates.
        try {
            $handler = new WebhookHandler($this, $this->settings(), $this->api());
            $update  = json_decode((string) $request->getBody(), true);

            if (is_array($update)) {
                $handler->handleUpdate($update, $request->getHeaderLine('X-Telegram-Bot-Api-Secret-Token'));
            }
        } catch (\Throwable $ex) {
            $this->logError('webhook', $ex);
        }

        return response('', 200);
    }

    // ---------------------------------------------------------------------
    // Admin settings
    // ---------------------------------------------------------------------

    /** @param ServerRequestInterface $request */
    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin($request);
        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::admin', $this->adminParams($request));
    }

    private function lt(string $text, array $replace = []): string
    {
        return Lang::translate(Lang::current(), $text, $replace);
    }

    /**
     * Команды для меню Telegram (кнопка «Меню» и подсказка при вводе «/»).
     *
     * @return list<array{command:string,description:string}>
     */
    private function botCommands(string|null $lang = null): array
    {
        $lang = $lang === null ? Lang::current() : Lang::normalize($lang);

        $descriptions = [
            'find'    => 'Найти персону и построить дерево',
            'today'   => 'Дни рождения, свадьбы и даты',
            'related' => 'Как связаны два человека',
            'me'      => 'Я в дереве — моя карточка и родня',
            'stats'   => 'Статистика дерева',
            'digest'  => 'Прислать дайджест',
            'menu'    => 'Меню бота',
            'cancel'  => 'Отменить действие',
            'help'    => 'Что умеет бот',
        ];

        $commands = [];

        foreach ($descriptions as $command => $description) {
            $commands[] = [
                'command'     => $command,
                'description' => Lang::translate($lang, $description),
            ];
        }

        return $commands;
    }

    /**
     * Register the command menu in English (default) and Russian.
     */
    private function syncBotCommands(): void
    {
        if ($this->settings()->botToken() === '') {
            return;
        }

        try {
            $api = $this->api();
            $api->setMyCommands($this->botCommands(Lang::EN));
            $api->setMyCommands($this->botCommands(Lang::RU), Lang::RU);
        } catch (Throwable $ex) {
            $this->logError('commands', $ex);
        }
    }

    private function saveAdminSettings(ServerRequestInterface $request): void
    {
        $body  = Validator::parsedBody($request);
        $proxy = trim($body->string('proxy', ''));

        $values = [
            'bot_token'        => $body->string('bot_token', ''),
            'allowed_chat_ids' => $body->string('allowed_chat_ids', ''),
            'default_depth'    => $body->string('default_depth', '3'),
            'max_pixels'       => $body->string('max_pixels', '4000'),
            'tree_id'          => $body->string('tree_id', '1'),
            'delivery_mode'    => $body->string('delivery_mode', 'auto'),
            'privacy_mode'     => $body->string('privacy_mode', 'respect'),
            'language'         => $body->string('language', 'auto'),
            'watermark_text'   => mb_substr(trim(preg_replace('/[\r\n\t]+/u', ' ', $body->string('watermark_text', '')) ?? ''), 0, 80),
            'digest_frequency' => $body->string('digest_frequency', 'off'),
            'digest_time'      => $body->string('digest_time', '09:00'),
            'digest_weekday'   => $body->string('digest_weekday', '1'),
            'digest_days'      => $body->string('digest_days', ''),
            'digest_include_death' => $body->string('digest_include_death', '0') === '1' ? '1' : '0',
        ];

        // Пустое поле прокси = «не менять»; очистка — отдельной галочкой.
        if ($proxy !== '') {
            $values['proxy'] = $proxy;
        }

        $this->settings()->save($values);

        if ($body->string('proxy_clear', '') === '1') {
            $this->settings()->set('proxy', '');
        }
    }

    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireAdmin($request);

        $body   = Validator::parsedBody($request);
        $action = $body->string('action', 'save');
        $parsed = $request->getParsedBody();
        $hasFormFields = is_array($parsed) && array_key_exists('settings_form', $parsed);

        // Любая кнопка-действие из формы сначала сохраняет то, что в ней введено,
        // иначе несохранённые правки пропадали после «Проверить Cron» и т.п.
        if ($action === 'save' || $hasFormFields) {
            $this->saveAdminSettings($request);
        }

        if ($action === 'save') {
            FlashMessages::addMessage($this->lt('Настройки сохранены.'), 'success');
            $this->syncBotCommands();
        }

        if ($action === 'bot_commands') {
            try {
                $this->syncBotCommands();
                FlashMessages::addMessage($this->lt('Меню команд в Telegram обновлено.'), 'success');
            } catch (Throwable $ex) {
                $this->logError('commands', $ex);
                FlashMessages::addMessage($this->lt('Не удалось обновить меню команд в Telegram.'), 'danger');
            }
        }

        if ($action === 'cron_run') {
            $summary = (new CronRunner($this, $this->settings()))->tick();
            FlashMessages::addMessage('Cron: ' . (string) json_encode($summary, JSON_UNESCAPED_UNICODE), 'success');
        }

        if ($action === 'digest_send') {
            if ($this->settings()->digestFrequency() === 'off') {
                FlashMessages::addMessage(
                    $this->lt('Дайджест выключен — включите его в разделе «3. Дайджест дней рождения и годовщин» и сохраните настройки.'),
                    'warning'
                );
            } else {
                $result = (new CronRunner($this, $this->settings()))->sendDigestNow();
                $events = (int) ($result['events'] ?? 0);
                $sent   = (int) ($result['sent'] ?? 0);

                if ($events === 0) {
                    FlashMessages::addMessage($this->lt('Дайджест: на выбранный период событий нет — сообщение не отправлялось.'), 'warning');
                } elseif ($sent > 0) {
                    FlashMessages::addMessage($this->lt('Дайджест отправлен: сообщений {sent}, событий {events}.', ['sent' => $sent, 'events' => $events]), 'success');
                } else {
                    FlashMessages::addMessage(
                        $this->lt('Дайджест: события есть ({events}), но отправить не удалось — проверьте токен и разрешённые chat_id.', ['events' => $events]),
                        'warning'
                    );
                }
            }
        }

        if ($action === 'webhook_set') {
            $result = $this->api()->setWebhook($this->webhookUrl($request), $this->settings()->ensureSecret());
            // Новый транспорт — новая нумерация update_id: старую отметку сбрасываем,
            // иначе реальные обновления будут отброшены как «уже обработанные».
            $this->settings()->setLastUpdateId(0);

            if (($result['ok'] ?? false) === true) {
                $this->settings()->setWebhookInstalled(true);
            }

            $this->flashTelegramResult($result, $this->lt('Вебхук установлен.'));
        }

        if ($action === 'webhook_delete') {
            $result = $this->api()->deleteWebhook();
            $this->settings()->setLastUpdateId(0);

            if (($result['ok'] ?? false) === true) {
                $this->settings()->setWebhookInstalled(false);
            }

            $this->flashTelegramResult($result, $this->lt('Вебхук снят.'));
        }

        if ($action === 'poller_restart') {
            if ($this->settings()->botToken() === '') {
                FlashMessages::addMessage($this->lt('Сначала сохраните токен бота.'), 'danger');
            } else {
                $this->stopPoller();
                $this->startPoller();
                FlashMessages::addMessage($this->lt('Поллер перезапущен.'), 'success');
            }
        }

        if ($action === 'poller_stop') {
            $this->stopPoller();
            FlashMessages::addMessage($this->lt('Поллер остановлен.'), 'success');
        }

        return redirect(route('module', ['module' => $this->name(), 'action' => 'Admin']));
    }

    public function webhookUrl(ServerRequestInterface $request): string
    {
        // Отдельный файл, а не маршрут модуля: POST через index.php требует
        // CSRF-токен сессии, которого у Telegram нет. webtrees стоит в корне
        // домена; при переносе в подкаталог здесь появится префикс.
        return (string) $request->getUri()
            ->withPath('/modules_v4/telegram-tree/webhook.php')
            ->withQuery('');
    }

    /**
     * @return array<string,mixed>
     */
    private function adminParams(ServerRequestInterface $request): array
    {
        $this->settings()->ensureSecret();
        $cronKey = $this->settings()->ensureCronKey();

        $cronUrl = (string) $request->getUri()
            ->withPath('/index.php')
            ->withQuery('route=/module/_telegram-tree_/Cron&key=' . $cronKey);

        $logDir = dirname(Webtrees::ROOT_DIR) . '/log';
        $cronLog = is_dir($logDir) && is_writable($logDir)
            ? $logDir . '/telegram-tree-poll.log'
            : SitePaths::tempFile($this->moduleDir(), 'poll.log');

        $webhookInfo = $this->safeWebhookInfo();
        $botMe       = $this->safeBotMe();
        $diagnostics = $this->diagnostics();

        return [
            'title'          => $this->title(),
            'module'         => $this,
            'settings'       => $this->settings(),
            'webhook_url'    => $this->webhookUrl($request),
            'webhook_info'   => $webhookInfo,
            'bot_me'         => $botMe,
            'trees'          => $this->settings()->availableTrees(),
            'cron_url'       => $cronUrl,
            'cron_key'       => $cronKey,
            'cron_log'       => $cronLog,
            'cron_last_at'   => $this->settings()->cronLastAt(),
            'cron_last_result' => $this->settings()->cronLastResult(),
            'poller_running' => $this->pollerRunning(),
            'diagnostics'    => $diagnostics,
            'status_summary' => $this->statusSummary($webhookInfo, $botMe, $diagnostics),
            'latest_version' => $this->customModuleLatestVersion(),
        ];
    }

    /**
     * Проверка окружения для админки: что доступно на этом хостинге.
     *
     * @return list<array{label:string,value:string,ok:bool|null}>
     */
    private function diagnostics(): array
    {
        $fontPath  = FontLocator::path();
        $gd        = extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagettftext');
        $freeType  = false;

        if ($gd && function_exists('gd_info')) {
            $info     = gd_info();
            $freeType = (bool) ($info['FreeType Support'] ?? false);
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return [
            [
                'label' => I18N::translate('PHP version'),
                'value' => PHP_VERSION,
                'ok'    => version_compare(PHP_VERSION, '8.1.0', '>='),
            ],
            [
                'label' => 'GD',
                'value' => $gd ? I18N::translate('installed') : I18N::translate('missing'),
                'ok'    => $gd,
            ],
            [
                'label' => 'FreeType',
                'value' => $freeType ? I18N::translate('supported') : I18N::translate('not supported'),
                'ok'    => $freeType,
            ],
            [
                'label' => I18N::translate('Font DejaVu Sans'),
                'value' => $fontPath !== ''
                    ? $fontPath . (FontLocator::isBundled($fontPath) ? ' (' . I18N::translate('bundled') . ')' : '')
                    : I18N::translate('not found'),
                'ok'    => $fontPath !== '',
            ],
            [
                'label' => 'exec()',
                'value' => (function_exists('exec') && !in_array('exec', $disabled, true))
                    ? I18N::translate('available')
                    : I18N::translate('disabled'),
                'ok'    => function_exists('exec') && !in_array('exec', $disabled, true),
            ],
            [
                'label' => 'memory_limit',
                'value' => (string) ini_get('memory_limit'),
                'ok'    => null,
            ],
            [
                'label' => 'max_execution_time',
                'value' => (string) ini_get('max_execution_time'),
                'ok'    => null,
            ],
            [
                'label' => I18N::translate('Temp directory'),
                'value' => sys_get_temp_dir() . (is_writable(sys_get_temp_dir()) ? '' : ' (' . I18N::translate('not writable') . ')'),
                'ok'    => is_writable(sys_get_temp_dir()),
            ],
        ];
    }

    /**
     * @return array<string,mixed>|string
     */
    private function safeWebhookInfo(): array|string
    {
        if ($this->settings()->botToken() === '') {
            return '';
        }

        try {
            return $this->api()->getWebhookInfo();
        } catch (\Throwable $ex) {
            return $ex->getMessage();
        }
    }

    /**
     * @return array<string,mixed>|string
     */
    private function safeBotMe(): array|string
    {
        if ($this->settings()->botToken() === '') {
            return '';
        }

        try {
            return $this->api()->getMe();
        } catch (\Throwable $ex) {
            return $ex->getMessage();
        }
    }

    /**
     * Человеческое «что это значит» под бейджами админки.
     *
     * @param array<string,mixed>|string $webhookInfo
     * @param array<string,mixed>|string $botMe
     * @param list<array{label:string,value:string,ok:bool|null}> $diagnostics
     *
     * @return list<array{level:string,text:string}>
     */
    private function statusSummary(array|string $webhookInfo, array|string $botMe, array $diagnostics): array
    {
        $statuses = [];

        // 1. Telegram
        if ($this->settings()->botToken() === '') {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Бот: токен не указан — вставьте токен в разделе 1.')];
        } elseif (is_array($botMe) && ($botMe['ok'] ?? false) === true && is_array($botMe['result'] ?? null)
            && !empty($botMe['result']['username'])) {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Бот подключён к Telegram: @{username}.', ['username' => (string) $botMe['result']['username']])];
        } elseif (is_string($botMe) && $botMe !== '') {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Бот: Telegram не отвечает ({error}) — проверьте токен и доступ в интернет.', ['error' => $botMe])];
        } else {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Бот: не удалось проверить связь с Telegram.')];
        }

        // 2. Окружение для картинок (exec() — необязательная возможность, не считаем поломкой)
        $badDiagnostics = array_values(array_filter(
            $diagnostics,
            static fn (array $d): bool => $d['ok'] === false && $d['label'] !== 'exec()'
        ));

        if ($badDiagnostics === []) {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Картинки: всё готово (PHP {php}, GD, FreeType, шрифт DejaVu).', ['php' => PHP_VERSION])];
        } else {
            $labels = array_map(static fn (array $d): string => (string) $d['label'], $badDiagnostics);
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Картинки: не хватает — {labels}. Подробности в разделе 4.', ['labels' => implode(', ', $labels)])];
        }

        // 3. Приём сообщений
        $url        = is_array($webhookInfo) ? trim((string) ($webhookInfo['url'] ?? '')) : '';
        $mode       = $this->settings()->deliveryMode();
        $poller     = $this->pollerRunning();
        $lastCron   = $this->settings()->cronLastAt();
        $cronMinutes = $lastCron > 0 ? max(0, (int) floor((time() - $lastCron) / 60)) : null;
        $cronFresh  = $cronMinutes !== null && $cronMinutes <= 15;

        if ($mode === 'webhook' || $url !== '') {
            $statuses[] = $url !== ''
                ? ['level' => 'ok', 'text' => $this->lt('Приём сообщений: через вебхук.')]
                : ['level' => 'bad', 'text' => $this->lt('Приём сообщений: выбран вебхук, но он не установлен — нажмите «Установить» в разделе 2.')];
        } elseif ($poller) {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Приём сообщений: фоновый поллер запущен.')];
        } elseif ($mode !== 'daemon' && $cronFresh) {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Приём сообщений: работает через Cron-опрос (запуск {minutes} мин назад).', ['minutes' => $cronMinutes])];
        } elseif ($mode === 'daemon') {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Приём сообщений: выбран фоновый процесс, но поллер не запущен — нажмите «Перезапустить поллер» или включите Cron.')];
        } else {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Приём сообщений не работает: добавьте Cron-задачу в раздел 2 (или установите вебхук/запустите поллер).')];
        }

        // 4. Cron
        if ($lastCron === 0) {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Cron ещё не запускался: добавьте задачу раз в минуту в разделе 2 — иначе не будет дайджеста, а без вебхука/поллера и ответов.')];
        } elseif (!$cronFresh) {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Cron не запускался {minutes} мин — проверьте задачу в планировщике хостинга.', ['minutes' => $cronMinutes])];
        } else {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Cron работает: последний запуск {minutes} мин назад.', ['minutes' => $cronMinutes])];
        }

        // 5. Дайджест
        $freq = $this->settings()->digestFrequency();

        if ($freq === 'off') {
            $statuses[] = ['level' => 'warn', 'text' => $this->lt('Дайджест выключен (это необязательно). Включить можно в разделе 3.')];
        } else {
            $weekdays = [
                1 => $this->lt('понедельник'), 2 => $this->lt('вторник'), 3 => $this->lt('среда'),
                4 => $this->lt('четверг'), 5 => $this->lt('пятница'), 6 => $this->lt('суббота'),
                7 => $this->lt('воскресенье'),
            ];
            $when     = $freq === 'weekly'
                ? $this->lt('еженедельно, {weekday}, {time}', [
                    'weekday' => $weekdays[$this->settings()->digestWeekday()] ?? '',
                    'time'    => $this->settings()->digestTime(),
                ])
                : $this->lt('ежедневно в {time}', ['time' => $this->settings()->digestTime()]);

            $statuses[] = [
                'level' => 'ok',
                'text'  => $this->lt('Дайджест включён: {when}, горизонт {days} дн. Сейчас по времени расписания: {now}.', [
                    'when'  => $when,
                    'days'  => $this->settings()->digestHorizon(),
                    'now'   => date('d.m.Y H:i'),
                ]),
            ];
        }

        // 6. Доступ
        $allowed = $this->settings()->allowedChatIds();

        if ($allowed === []) {
            $statuses[] = ['level' => 'bad', 'text' => $this->lt('Белый список chat_id пуст — бот никого не пустит. Добавьте свой chat_id в разделе 1.')];
        } else {
            $statuses[] = ['level' => 'ok', 'text' => $this->lt('Доступ разрешён для chat_id: {n}.', ['n' => count($allowed)])];
        }

        return $statuses;
    }

    /**
     * @param array<string,mixed> $result
     */
    private function flashTelegramResult(array $result, string $success): void
    {
        if (($result['ok'] ?? false) === true) {
            FlashMessages::addMessage($success, 'success');

            return;
        }

        $description = (string) ($result['description'] ?? 'unknown error');
        FlashMessages::addMessage(
            $this->lt('Ошибка Telegram:') . ' ' . $description,
            'danger'
        );
    }

    private function requireAdmin(ServerRequestInterface $request): void
    {
        if (!Auth::isAdmin(Validator::attributes($request)->user())) {
            throw new HttpAccessDeniedException();
        }
    }

    /**
     * Write an error to the webtrees log with the bot token redacted.
     */
    public function logError(string $scope, \Throwable $ex): void
    {
        $message = $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine();
        $token   = $this->settings()->botToken();

        if ($token !== '') {
            $message = str_replace($token, 'bot<redacted>', $message);
        }

        $message = preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot<redacted>', $message) ?? $message;

        \Fisharebest\Webtrees\Log::addErrorLog('telegram-tree/' . $scope . ': ' . $message);
    }
}
