<?php

declare(strict_types=1);

/**
 * Точка входа вебхука Telegram.
 *
 * Почему отдельный файл, а не маршрут модуля: webtrees ставит middleware
 * CheckCsrf на любой POST, идущий через index.php, и Telegram не может прислать
 * CSRF-токен сессии — запрос получал бы redirect и вебхук не работал бы.
 * Этот файл поднимает webtrees сам (bootstrap + БД + язык) и обрабатывает update
 * напрямую. Он не участвует в маршрутизации webtrees, поэтому CSRF не действует.
 *
 * Доступ: открыт по HTTPS, но каждое обновление проверяется секретным заголовком
 * X-Telegram-Bot-Api-Secret-Token, который знает только Telegram.
 */

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Webtrees;
use Nazarov\Webtrees\Module\TelegramTree\Http\WebhookHandler;
use Nazarov\Webtrees\Module\TelegramTree\Services\Settings;
use Nazarov\Webtrees\Module\TelegramTree\Services\TelegramApi;
use Nazarov\Webtrees\Module\TelegramTree\Services\Visibility;
use Nazarov\Webtrees\Module\TelegramTree\TelegramTree;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/autoload.php';

// Всегда отвечаем 200: любой другой код заставит Telegram ретраить update
// часами и слать в чат дубликаты.
http_response_code(200);

header('Content-Type: text/plain; charset=utf-8');

try {
    Webtrees::new()->bootstrap();

    $config = parse_ini_file(Webtrees::ROOT_DIR . 'data/config.ini.php');

    if (!is_array($config)) {
        exit;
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

    // В режиме «показывать всех» бот работает с правами администратора:
    // приватность живых в этом дереве снимается осознанно — доступ к боту
    // ограничен белым списком chat_id. В режиме «уважать приватность»
    // сессию не подменяем, и webtrees сам скрывает живых от гостя.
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

    $update = json_decode((string) file_get_contents('php://input'), true);

    if (is_array($update)) {
        (new WebhookHandler($module, $settings, $api))->handleUpdate(
            $update,
            (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')
        );
    }
} catch (Throwable $ex) {
    // Наружу — ничего: тело ответа читает только Telegram.
    error_log('telegram-tree webhook: ' . $ex::class . ': ' . $ex->getMessage());
}
