<?php

declare(strict_types=1);

/**
 * Поллер обновлений Telegram (CLI).
 *
 * Зачем: Telegram не может доставить вебхук на российский хостинг
 * (Connection timed out), а исходящие запросы к api.telegram.org работают.
 * Этот процесс работает на самом сайте: забирает обновления длинным поллингом
 * и сразу отдаёт их обработчику — без промежуточных серверов и без HTTP-хопа.
 *
 * Запуск (вручную):
 *   cd /path/to/webtrees && nohup setsid php modules_v4/telegram-tree/poll.php >> ~/log/telegram-tree-poll.log 2>&1 &
 *
 * Автоподъём после падения/перезагрузки — cron-сторожей (tools/ensure-poll.sh).
 *
 * Требования: вебхук у бота должен быть снят, иначе getUpdates отвечает 409.
 * Одновременно должен работать ровно один экземпляр — защищено flock.
 */

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Webtrees;
use Nazarov\Webtrees\Module\TelegramTree\Http\WebhookHandler;
use Nazarov\Webtrees\Module\TelegramTree\Services\Settings;
use Nazarov\Webtrees\Module\TelegramTree\Services\SitePaths;
use Nazarov\Webtrees\Module\TelegramTree\Services\TelegramApi;
use Nazarov\Webtrees\Module\TelegramTree\Services\Visibility;
use Nazarov\Webtrees\Module\TelegramTree\TelegramTree;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/autoload.php';

// Один экземпляр на сайт: второй молча выходит.
$lock = fopen(SitePaths::tempFile(__DIR__, 'poll.lock'), 'c');

if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, 'поллер уже запущен' . PHP_EOL);
    exit(0);
}

function tt_log(string $message): void
{
    echo date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
}

try {
    Webtrees::new()->bootstrap();

    $config = parse_ini_file(Webtrees::ROOT_DIR . 'data/config.ini.php');

    if (!is_array($config)) {
        exit(1);
    }

    DB::connect(
        driver: (string) ($config['dbtype'] ?? 'mysql'),
        host: (string) $config['dbhost'],
        port: (string) ($config['dbport'] ?? ''),
        database: (string) $config['dbname'],
        username: (string) $config['dbuser'],
        password: (string) $config['dbpass'],
        prefix: (string) ($config['tblpfx'] ?? 'wt_'),
        key: (string) ($config['dbkey'] ?? ''),
        certificate: (string) ($config['dbcert'] ?? ''),
        ca: (string) ($config['dbca'] ?? ''),
        verify_certificate: false,
    );

    I18N::init('ru');

    $module = new TelegramTree();
    $module->setName('_telegram-tree_');

    $settings = new Settings($module);

    // Права администратора нужны, чтобы отключить приватность живых персон.
    // В режиме «уважать приватность» сессию не подменяем.
    if ($settings->privacyMode() === Visibility::MODE_ALL) {
        $adminId = (int) (DB::table('user_setting')
            ->where('setting_name', '=', 'canadmin')
            ->where('setting_value', '=', '1')
            ->value('user_id') ?? 0);

        if ($adminId > 0) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                @session_start();
            }
            $_SESSION['wt_user'] = $adminId;
            session_write_close();
        }
    }

    $api      = new TelegramApi($settings->botToken(), $settings->proxy());
    $handler  = new WebhookHandler($module, $settings, $api);

    if ($settings->botToken() === '') {
        tt_log('нет токена бота в настройках модуля — выходим');
        exit(1);
    }

    tt_log('поллер запущен, последний update_id = ' . $settings->lastUpdateId());

    $fails = 0;

    $stopFile = SitePaths::tempFile(__DIR__, 'poll.stop');

    while (true) {
        // Мягкая остановка: процесс может жить в контейнере, невидимом из SSH,
        // поэтому «убить» его можно только флагом.
        if (is_file($stopFile)) {
            @unlink($stopFile);
            tt_log('остановлен по флагу');
            exit(0);
        }

        try {
            $result = $api->getUpdates($settings->lastUpdateId() + 1, 30);
        } catch (Throwable $ex) {
            $fails++;
            tt_log('getUpdates: ' . $ex->getMessage());
            sleep(min(30, 2 ** min($fails, 5)));
            continue;
        }

        if (($result['ok'] ?? false) !== true) {
            $fails++;
            tt_log('getUpdates ok=false: ' . (string) ($result['description'] ?? ''));
            sleep(min(30, 2 ** min($fails, 5)));
            continue;
        }

        $fails = 0;

        foreach ((array) ($result['result'] ?? []) as $update) {
            if (!is_array($update)) {
                continue;
            }

            try {
                $handler->handleUpdate($update, $settings->secret());
                tt_log('update ' . (int) ($update['update_id'] ?? 0) . ' обработан');
            } catch (Throwable $ex) {
                $module->logError('poll', $ex);
                tt_log('update ' . (int) ($update['update_id'] ?? 0) . ' ошибка: ' . $ex->getMessage());
            }
        }
    }
} catch (Throwable $ex) {
    tt_log('фатально: ' . $ex::class . ': ' . $ex->getMessage());
    exit(1);
}
