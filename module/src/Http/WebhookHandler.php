<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Http;

use DateTimeImmutable;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Nazarov\Webtrees\Module\TelegramTree\Render\RelationRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\StatsRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\TimelineRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\TreeRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Services\ChartData;
use Nazarov\Webtrees\Module\TelegramTree\Services\Events;
use Nazarov\Webtrees\Module\TelegramTree\Services\FamilyInfo;
use Nazarov\Webtrees\Module\TelegramTree\Services\Kinship;
use Nazarov\Webtrees\Module\TelegramTree\Services\Lang;
use Nazarov\Webtrees\Module\TelegramTree\Services\PersonInfo;
use Nazarov\Webtrees\Module\TelegramTree\Services\PersonSearch;
use Nazarov\Webtrees\Module\TelegramTree\Services\Settings;
use Nazarov\Webtrees\Module\TelegramTree\Services\Stats;
use Nazarov\Webtrees\Module\TelegramTree\Services\TelegramApi;
use Nazarov\Webtrees\Module\TelegramTree\Services\TimelineData;
use Nazarov\Webtrees\Module\TelegramTree\Services\Visibility;
use Nazarov\Webtrees\Module\TelegramTree\TelegramTree;
use Throwable;

/**
 * Handles one Telegram update.
 *
 * Only two shapes of update are accepted (see setWebhook's allowed_updates):
 * a text message, or an inline-keyboard callback.
 *
 * Rules:
 *  - a wrong or missing secret header is ignored silently;
 *  - an already processed update_id is ignored (Telegram retries);
 *  - a chat that is not in the allow-list gets one refusal and nothing else;
 *  - the entry point always answers 200, errors go to the webtrees log.
 *
 * Диалог ведётся в одном сообщении бота: каждый шаг редактирует предыдущее
 * сообщение (editMessageText), а не присылает новое. Кнопки «Назад»/«Отмена»
 * и команда /cancel возвращают в меню.
 */
final class WebhookHandler
{
    private const MAX_CANDIDATES = 5;

    private string $lang = Lang::EN;

    public function __construct(
        private TelegramTree $module,
        private Settings $settings,
        private TelegramApi $api
    ) {
    }

    /**
     * Translate a bot string for the current user language; {name} placeholders
     * are replaced from $replace.
     *
     * @param array<string,string|int> $replace
     */
    private function t(string $text, array $replace = []): string
    {
        return Lang::translate($this->lang, $text, $replace);
    }

    /**
     * Pick the response language: forced in admin settings or Telegram
     * language_code in auto mode. Remember it per chat for scheduled digests.
     */
    private function setLanguage(int $chatId, string|null $languageCode): void
    {
        $forced = $this->settings->language();
        $this->lang = $forced === 'auto' ? Lang::normalize($languageCode) : Lang::normalize($forced);

        if ($chatId > 0) {
            $this->settings->setChatLanguage($chatId, $this->lang);
        }
    }

    /**
     * @param array<string,mixed> $update
     */
    public function handleUpdate(array $update, string $secretHeader): void
    {
        $secret = $this->settings->secret();

        if ($secret === '' || !hash_equals($secret, $secretHeader)) {
            // Pretend nothing happened; the real Telegram always sends it.
            return;
        }

        $updateId = (int) ($update['update_id'] ?? 0);

        if ($updateId > 0 && $updateId <= $this->settings->lastUpdateId()) {
            return;
        }

        if ($updateId > 0) {
            $this->settings->setLastUpdateId($updateId);
        }

        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handleCallback($update['callback_query']);

            return;
        }

        if (isset($update['message']) && is_array($update['message'])) {
            $this->handleMessage($update['message']);
        }
    }

    /**
     * @param array<string,mixed> $message
     */
    private function handleMessage(array $message): void
    {
        $chatId   = (int) ($message['chat']['id'] ?? 0);
        $fromId   = (int) ($message['from']['id'] ?? $chatId);
        $chatType = (string) ($message['chat']['type'] ?? '');

        if ($chatId === 0) {
            return;
        }

        // The bot works only in private chats; groups, supergroups and channels
        // are ignored silently (no replies, no state changes).
        if ($chatType !== 'private') {
            return;
        }

        $this->setLanguage($chatId, (string) ($message['from']['language_code'] ?? ''));

        if (!$this->settings->isAllowed($chatId)) {
            $moduleTitle = $this->module->title();
            $text        = $this->t("Доступ к этому боту закрыт.\n\n")
                . $this->t('Ваш chat_id: ') . $chatId . "\n\n"
                . $this->t('Скопируйте его кнопкой ниже и вставьте в админке webtrees: ')
                . $this->t('Администрирование → Модули → «{module}» (Telegram Tree) → поле «Разрешённые chat_id», затем сохраните настройки.', [
                    'module' => $moduleTitle,
                ]);
            $keyboard    = [
                'inline_keyboard' => [[
                    ['text' => $this->t('📋 Скопировать ID'), 'copy_text' => ['text' => (string) $chatId]],
                ]],
            ];

            $this->api->sendMessage($chatId, $text, $keyboard);

            return;
        }

        $text    = trim((string) ($message['text'] ?? ''));
        $command = $this->commandName($text);

        if ($command === '/start') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId);

            return;
        }

        if ($command === '/help') {
            $this->settings->clearChatState($chatId);
            $this->showHelp($chatId);

            return;
        }

        if ($command === '/cancel') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId, null, $this->t('Действие отменено.'));

            return;
        }

        if ($command === '/menu') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId);

            return;
        }

        if (in_array($command, ['/find', '/tree'], true)) {
            $this->settings->clearChatState($chatId);
            $this->showPrompt($chatId, null);

            return;
        }

        if ($command === '/today') {
            $this->settings->clearChatState($chatId);
            $this->showToday($chatId, $fromId, 0, 7);

            return;
        }

        if ($command === '/digest') {
            $this->settings->clearChatState($chatId);
            $this->showDigest($chatId, 0);

            return;
        }

        if ($command === '/stats') {
            $this->settings->clearChatState($chatId);
            $this->showStats($chatId, $fromId, 0);

            return;
        }

        if ($command === '/me') {
            $this->settings->clearChatState($chatId);
            $this->showMeCard($chatId, $fromId, 0);

            return;
        }

        if ($command === '/related') {
            $this->settings->clearChatState($chatId);
            $this->showPrompt($chatId, null, 'related_a', [], $fromId);

            return;
        }

        $state = $this->settings->chatState($chatId);

        if (($state['state'] ?? '') === 'await_person') {
            $this->searchPerson($chatId, $fromId, $text, (int) ($state['message_id'] ?? 0), $state);

            return;
        }

        $this->sendMenu($chatId);
    }

    private function commandName(string $text): string
    {
        if (!str_starts_with($text, '/')) {
            return '';
        }

        $parts = preg_split('/\s+/u', $text, 2) ?: [$text];
        $name  = strtolower((string) $parts[0]);

        return explode('@', $name)[0];
    }

    /**
     * Отредактировать сообщение бота, а если редактировать нечего (или нельзя) —
     * прислать новое. Возвращает id сообщения, в котором теперь живёт диалог.
     *
     * @param array<string,mixed>|null $keyboard
     */
    private function editOrSend(int $chatId, int $messageId, string $text, ?array $keyboard = null): int
    {
        if ($messageId > 0) {
            $result = $this->api->editMessageText($chatId, $messageId, $text, $keyboard);
            $ok     = ($result['ok'] ?? false) === true;
            $desc   = (string) ($result['description'] ?? '');

            if ($ok || str_contains($desc, 'message is not modified')) {
                return $messageId;
            }
        }

        $result = $this->api->sendMessage($chatId, $text, $keyboard);

        return (int) ($result['result']['message_id'] ?? 0);
    }

    /**
     * Удалить сообщение бота, игнорируя ошибки (старое/уже удалено/нет прав).
     */
    private function deleteQuietly(int $chatId, int $messageId): void
    {
        if ($messageId <= 0) {
            return;
        }

        try {
            $this->api->deleteMessage($chatId, $messageId);
        } catch (Throwable) {
            // Некритично: просто оставим старое сообщение в истории.
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function cancelKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [['text' => $this->t('✖️ Отмена'), 'callback_data' => 'cancel']],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function navKeyboard(bool $withBackToResults): array
    {
        $rows = [
            [
                ['text' => $this->t('⬆️ Предки'), 'callback_data' => 'type:ancestors'],
                ['text' => $this->t('⬇️ Потомки'), 'callback_data' => 'type:descendants'],
            ],
            [
                ['text' => $this->t('⏳ Предки и потомки'), 'callback_data' => 'type:hourglass'],
                ['text' => $this->t('📅 Хронология'), 'callback_data' => 'type:timeline'],
            ],
            $withBackToResults
                ? [['text' => $this->t('↩️ К результатам поиска'), 'callback_data' => 'back:pick']]
                : [['text' => $this->t('🔍 Другой поиск'), 'callback_data' => 'find']],
            [['text' => $this->t('👤 Это я'), 'callback_data' => 'link_me']],
            [['text' => $this->t('✖️ Отмена'), 'callback_data' => 'cancel']],
        ];

        return ['inline_keyboard' => $rows];
    }

    /**
     * @return array<string,mixed>
     */
    private function menuKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $this->t('🔍 Найти персону'), 'callback_data' => 'find'],
                    ['text' => $this->t('🎂 Сегодня и даты'), 'callback_data' => 'today'],
                ],
                [
                    ['text' => $this->t('🔗 Как мы связаны'), 'callback_data' => 'related'],
                    ['text' => $this->t('👤 Я в дереве'), 'callback_data' => 'me'],
                ],
                [
                    ['text' => $this->t('📨 Дайджест'), 'callback_data' => 'digest'],
                    ['text' => $this->t('📊 Статистика дерева'), 'callback_data' => 'stats'],
                ],
                [
                    ['text' => $this->t('❓ Помощь'), 'callback_data' => 'help'],
                ],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function todayKeyboard(int $days): array
    {
        $periods = [1 => $this->t('Сегодня'), 7 => $this->t('7 дней'), 30 => $this->t('30 дней')];
        $row     = [];

        foreach ($periods as $value => $label) {
            $row[] = [
                'text'          => $value === $days ? '• ' . $label : $label,
                'callback_data' => 'today:' . $value,
            ];
        }

        return [
            'inline_keyboard' => [
                $row,
                [
                    ['text' => $this->t('📨 Дайджест'), 'callback_data' => 'digest'],
                    ['text' => $this->t('🏠 Меню'), 'callback_data' => 'menu'],
                ],
                [['text' => $this->t('✖️ Закрыть'), 'callback_data' => 'cancel']],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function resultKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $this->t('🔍 Поиск'), 'callback_data' => 'find'],
                    ['text' => $this->t('🏠 Меню'), 'callback_data' => 'menu'],
                ],
                [['text' => $this->t('✖️ Закрыть'), 'callback_data' => 'cancel']],
            ],
        ];
    }

    /**
     * @return array<string,array{title:string,text:string}>
     */
    private function helpSections(): array
    {
        return [
            'search' => [
                'title' => $this->t('🔍 Поиск и схемы'),
                'text'  => $this->t("🔍 Поиск и схемы\n\n1. Нажмите «Найти персону» или /find.\n2. Напишите фамилию (можно часть) или фамилию и имя — покажу до 5 совпадений.\n3. Выберите человека.\n4. Выберите тип схемы: предки, потомки, предки и потомки или хронология жизни.\n5. Для схем дерева выберите глубину: 3 колена, 5 колен или всё (до 12 колен).\n\nСхема приходит PNG-файлом: её можно открыть и увеличить. Если персон больше 400 или схема широкая — напишу об этом в подписи."),
            ],
            'spouses' => [
                'title' => $this->t('👪 Супруги на схемах'),
                'text'  => $this->t("👪 Супруги на схемах\n\nВ «Потомках» и «Предках и потомках» на экране выбора глубины есть переключатель «С супругами».\n\nОн добавляет на схему супруга (или супругу) рядом с потомками и с выбранным человеком: пары соединяются чертой брака, супруг выделен бежевым цветом. Нажимайте на переключатель, чтобы включить или выключить его перед выбором глубины.\n\nУ предков супруг — это второй родитель, он уже есть на схеме, поэтому для схемы предков переключателя нет."),
            ],
            'timeline' => [
                'title' => $this->t('📅 Хронология жизни'),
                'text'  => $this->t("📅 Хронология жизни\n\nКнопка «Хронология» после выбора персоны — глубина не спрашивается.\n\nНа схеме — ось лет и события: рождение, крещение, брак, развод, рождения детей, смерть, похороны. В хронологию попадают сама персона и её ближайшая семья.\n\nПоказываю до 24 событий; если их больше — напишу в подписи, сколько не вошло. Если дат меньше двух разных лет — пришлю текстовый список событий."),
            ],
            'related' => [
                'title' => $this->t('🔗 Как мы связаны'),
                'text'  => $this->t("🔗 Как мы связаны\n\nНажмите «Как мы связаны» или /related и введите двух человек по очереди. Если вы уже представились боту через /me, второго можно выбрать кнопкой «👤 Это я».\n\nБот напишет, кем вы друг другу приходитесь, и пришлёт PNG-схему цепочки до общего предка."),
            ],
            'dates' => [
                'title' => $this->t('🎂 Даты и дайджест'),
                'text'  => $this->t("🎂 Даты и дайджест\n\n/today или кнопка «Сегодня и даты» — дни рождения, свадьбы и дни памяти на сегодня, 7 или 30 дней.\n\nДайджест приходит сам по расписанию, если он включён в админке модуля. Команда /digest пришлёт его сейчас, если он включён; если выключен — подскажет, где включить."),
            ],
            'commands' => [
                'title' => $this->t('🧭 Команды и кнопки'),
                'text'  => $this->t("🧭 Команды и кнопки\n\n/find — найти персону и построить схему\n/related — как связаны два человека\n/today — дни рождения, годовщины и дни памяти\n/me — ваша карточка в дереве\n/stats — статистика дерева\n/digest — прислать дайджест сейчас\n/menu — главное меню\n/help — эта справка\n/cancel — отменить текущий шаг\n\nДиалог идёт в одном сообщении: кнопки меняют его на месте, «Назад» возвращает на шаг назад."),
            ],
            'privacy' => [
                'title' => $this->t('🔒 Приватность и доступ'),
                'text'  => $this->t("🔒 Приватность и доступ\n\nБот работает только в личных чатах и отвечает только тем, чей chat_id вписан в белый список в админке модуля.\n\nПо умолчанию бот уважает настройки приватности webtrees: скрытые для гостя персоны не попадают в поиск, дайджест, статистику и схемы (в схеме — «Скрыто»). Режим «Показывать всех» — отдельная настройка для закрытых семейных сайтов."),
            ],
        ];
    }

    private function showHelp(int $chatId, int $messageId = 0, string $section = ''): void
    {
        $sections = $this->helpSections();

        if ($section !== '' && isset($sections[$section])) {
            $text     = $sections[$section]['text'];
            $keyboard = [
                'inline_keyboard' => [
                    [['text' => $this->t('⬅️ К разделам помощи'), 'callback_data' => 'help']],
                    [['text' => $this->t('🏠 Меню'), 'callback_data' => 'menu']],
                ],
            ];
        } else {
            $text = $this->t("❓ Помощь\n\nСправка по боту: выберите раздел.\n\nЕсли что-то не получается — напишите Сергею Назарову: @serjnazarov");
            $rows = [];

            foreach ($sections as $key => $item) {
                $rows[] = [['text' => $item['title'], 'callback_data' => 'help:' . $key]];
            }

            $rows[]   = [['text' => $this->t('🏠 Меню'), 'callback_data' => 'menu']];
            $keyboard = ['inline_keyboard' => $rows];
        }

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function sendMenu(int $chatId, ?int $messageId = null, string $prefix = ''): void
    {
        $tree      = $this->settings->tree();
        $treeTitle = $tree !== null ? trim($tree->title()) : '';
        $name      = $treeTitle !== ''
            ? $this->t('Семейное дерево «{title}».', ['title' => $treeTitle])
            : $this->t('Семейное дерево.');

        $text = ($prefix !== '' ? $prefix . "\n\n" : '')
            . $name . "\n\n"
            . $this->t("Умею находить человека в базе и присылать картинку с его предками или потомками.\n")
            . $this->t("А ещё — дни рождения и годовщины, родство двоих, вашу личную карточку и статистику дерева.\n\n")
            . $this->t('Вопросы и проблемы — Сергей Назаров: @serjnazarov');

        $keyboard = $this->menuKeyboard();

        if ($messageId !== null && $messageId > 0) {
            $this->editOrSend($chatId, $messageId, $text, $keyboard);

            return;
        }

        $this->api->sendMessage($chatId, $text, $keyboard);
    }

    /**
     * Подсказка «введите фамилию». flow: chart | related_a | related_b | link_me.
     *
     * @param array<string,mixed> $extra
     */
    private function showPrompt(int $chatId, ?int $messageId, string $flow = 'chart', array $extra = [], int $fromId = 0): void
    {
        $text = match ($flow) {
            'related_a' => $this->t('Первый человек: введите фамилию (можно часть) или фамилию и имя.'),
            'related_b' => $this->t('Второй человек: введите фамилию (можно часть) или фамилию и имя.'),
            'link_me'   => $this->t('Найдите себя в дереве: введите фамилию (можно часть) или фамилию и имя.'),
            default     => $this->t('Введите фамилию (можно часть) или фамилию и имя.'),
        };

        if ($flow === 'related_b' && isset($extra['related_a']['label'])) {
            $text = $this->t('Первый: {label}', ['label' => (string) $extra['related_a']['label']])
                . "\n" . $this->t('Второй человек: введите фамилию (можно часть).');
        }

        $rows = [];

        // В выборе персон для родства даём кнопку «Я», если пользователь уже
        // привязал себя через /me.
        if (in_array($flow, ['related_a', 'related_b'], true) && $fromId > 0) {
            $me = $this->linkedIndividual($fromId);

            if ($me instanceof Individual) {
                $rows[] = [[
                    'text'          => $this->t('👤 Я — {name}', ['name' => mb_substr(PersonInfo::label($me, $this->lang), 0, 38)]),
                    'callback_data' => 'relself',
                ]];
            }
        }

        $rows[]   = [['text' => $this->t('✖️ Отмена'), 'callback_data' => 'cancel']];
        $keyboard = ['inline_keyboard' => $rows];

        if ($messageId !== null && $messageId > 0) {
            $newId = $this->editOrSend($chatId, $messageId, $text, $keyboard);
        } else {
            $result = $this->api->sendMessage($chatId, $text, $keyboard);
            $newId  = (int) ($result['result']['message_id'] ?? 0);
        }

        $this->settings->setChatState($chatId, array_merge([
            'state'      => 'await_person',
            'message_id' => $newId,
            'flow'       => $flow,
        ], $extra));
    }

    /**
     * Персона, привязанная к Telegram-пользователю через /me (с проверкой
     * дерева и приватности). Если привязка битая — возвращает null.
     */
    private function linkedIndividual(int $fromId): Individual|null
    {
        $linked = $this->settings->linkedPerson($fromId);

        if ($linked === null) {
            return null;
        }

        $tree   = $this->settings->tree();
        $person = $tree !== null ? Registry::individualFactory()->make($linked['xref'], $tree) : null;

        if (!$person instanceof Individual
            || !(new Visibility($this->settings))->canShowIndividual($person)) {
            return null;
        }

        return $person;
    }

    /**
     * Поиск и предложение кандидатов кнопками в том же сообщении.
     *
     * @param array<string,mixed> $state
     */
    private function searchPerson(int $chatId, int $fromId, string $query, int $messageId, array $state): void
    {
        $this->api->sendChatAction($chatId, 'typing');

        // Подсказка-панель осталась выше только что введённого запроса. Убираем
        // её и отвечаем новым сообщением внизу, под запросом пользователя.
        $this->deleteQuietly($chatId, $messageId);

        $tree = $this->settings->tree();

        if ($tree === null) {
            $newId = $this->editOrSend(
                $chatId,
                0,
                $this->t('Дерево не найдено. Проверьте настройку «Дерево» в админке модуля.'),
                $this->cancelKeyboard()
            );

            $this->settings->setChatState($chatId, array_merge($state, [
                'state'      => 'await_person',
                'message_id' => $newId,
            ]));

            return;
        }

        $result = (new PersonSearch($this->settings, $this->lang))->search($tree, $query, self::MAX_CANDIDATES);
        $items  = $result['items'];
        $total  = $result['total'];

        if ($items === []) {
            $newId = $this->editOrSend(
                $chatId,
                0,
                $this->t('Никого не нашёл по запросу «{query}».', ['query' => $query]) . "\n"
                . $this->t('Попробуйте фамилию целиком или только часть: «Иван», «Иванов Иван».'),
                $this->cancelKeyboard()
            );

            $this->settings->setChatState($chatId, array_merge($state, [
                'state'      => 'await_person',
                'message_id' => $newId,
            ]));

            return;
        }

        if ($total === 1 && count($items) === 1) {
            $this->dispatchPick($chatId, $fromId, (string) $items[0]['xref'], (string) $items[0]['label'], $state, 0, [], 1);

            return;
        }

        $this->showCandidates($chatId, [
            'candidates' => array_values($items),
            'total'      => $total,
            'flow'       => (string) ($state['flow'] ?? 'chart'),
            'related_a'  => is_array($state['related_a'] ?? null) ? $state['related_a'] : null,
        ], 0, $fromId);
    }

    /**
     * Показать список найденных персон кнопками (до MAX_CANDIDATES).
     *
     * @param array<string,mixed> $state
     */
    private function showCandidates(int $chatId, array $state, int $messageId, int $fromId = 0): void
    {
        $candidates = is_array($state['candidates'] ?? null) ? $state['candidates'] : [];
        $total      = (int) ($state['total'] ?? count($candidates));

        if ($candidates === []) {
            $this->showPrompt(
                $chatId,
                $messageId,
                (string) ($state['flow'] ?? 'chart'),
                is_array($state['related_a'] ?? null) ? ['related_a' => $state['related_a']] : [],
                $fromId
            );

            return;
        }

        $rows = [];

        foreach ($candidates as $index => $result) {
            $rows[] = [[
                'text'          => mb_substr((string) $result['label'], 0, 60),
                'callback_data' => 'pick:' . $index,
            ]];
        }

        $rows[] = [['text' => $this->t('🔍 Другой поиск'), 'callback_data' => 'find']];
        $rows[] = [['text' => $this->t('✖️ Отмена'), 'callback_data' => 'cancel']];

        $shown = count($candidates);
        $text  = $total > $shown
            ? $this->t('Нашёл {total}. Показываю первые {shown} — если нужного нет, уточните запрос.', ['total' => $total, 'shown' => $shown]) . "\n" . $this->t('Кто из них?')
            : $this->t('Нашёл: {total}.', ['total' => $total]) . "\n" . $this->t('Кто из них?');

        $newId = $this->editOrSend($chatId, $messageId, $text, ['inline_keyboard' => $rows]);

        $saved = [
            'state'      => 'await_pick',
            'candidates' => array_values($candidates),
            'total'      => $total,
            'message_id' => $newId,
        ];

        if (isset($state['flow'])) {
            $saved['flow'] = (string) $state['flow'];
        }

        if (is_array($state['related_a'] ?? null)) {
            $saved['related_a'] = $state['related_a'];
        }

        $this->settings->setChatState($chatId, $saved);
    }

    /**
     * Что делать после выбора персоны: зависит от flow (chart/related/link_me).
     *
     * @param array<string,mixed> $state
     * @param list<array<string,mixed>> $candidates
     */
    private function dispatchPick(
        int $chatId,
        int $fromId,
        string $xref,
        string $label,
        array $state,
        int $messageId,
        array $candidates,
        int $total
    ): void {
        $flow = (string) ($state['flow'] ?? 'chart');

        if ($flow === 'related_a') {
            $this->showPrompt($chatId, $messageId, 'related_b', [
                'related_a' => ['xref' => $xref, 'label' => $label],
            ], $fromId);

            return;
        }

        if ($flow === 'related_b') {
            $first = is_array($state['related_a'] ?? null) ? $state['related_a'] : null;

            if ($first === null || !isset($first['xref'])) {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId, $this->t('Потерял первого человека — начнём заново.'));

                return;
            }

            $tree = $this->settings->tree();

            if ($tree === null) {
                $this->editOrSend($chatId, $messageId, $this->t('Дерево не найдено. Проверьте настройки модуля.'), $this->resultKeyboard());

                return;
            }

            $result = (new Kinship(new Visibility($this->settings), $this->lang))->relate(
                $tree,
                (string) $first['xref'],
                $xref
            );

            $this->settings->clearChatState($chatId);
            $this->renderKinship($chatId, $result, $messageId, $label);

            return;
        }

        if ($flow === 'link_me') {
            $this->settings->setLinkedPerson($fromId, $xref);
            $this->showMeCard($chatId, $fromId, $messageId, $this->t('Запомнил: {name}', ['name' => $label]));

            return;
        }

        $this->askChartType($chatId, $xref, $label, [
            'candidates' => array_values($candidates),
            'total'      => $total,
        ], $messageId);
    }

    /**
     * @param array<string,mixed> $state
     */
    private function askChartType(int $chatId, string $xref, string $label, array $state, int $messageId): void
    {
        $candidates = is_array($state['candidates'] ?? null) ? $state['candidates'] : [];
        $total      = (int) ($state['total'] ?? count($candidates));

        $newId = $this->editOrSend(
            $chatId,
            $messageId,
            $label . "\n\n" . $this->t('Что построить?'),
            $this->navKeyboard(count($candidates) > 1)
        );

        $this->settings->setChatState($chatId, [
            'state'      => 'await_type',
            'person'     => $xref,
            'label'      => $label,
            'candidates' => array_values($candidates),
            'total'      => $total,
            'message_id' => $newId,
        ]);
    }

    /**
     * @param array<string,mixed> $state
     */
    private function askDepth(int $chatId, array $state, string $type, int $messageId): void
    {
        $titles = [
            'ancestors'   => $this->t('предков'),
            'descendants' => $this->t('потомков'),
            'hourglass'   => $this->t('предков и потомков'),
        ];

        $supportsSpouses = in_array($type, ['descendants', 'hourglass'], true);
        $withSpouses     = $supportsSpouses && !empty($state['with_spouses']);

        $rows = [
            [
                ['text' => $this->t('3 колена'), 'callback_data' => 'depth:3'],
                ['text' => $this->t('5 колен'), 'callback_data' => 'depth:5'],
            ],
            [['text' => $this->t('Всё, что есть (до {n} колен)', ['n' => ChartData::MAX_ALL_DEPTH]), 'callback_data' => 'depth:all']],
        ];

        if ($supportsSpouses) {
            $rows[] = [[
                'text'          => $withSpouses ? $this->t('✅ С супругами') : $this->t('➕ С супругами'),
                'callback_data' => 'toggle:spouses',
            ]];
        }

        $rows[] = [
            ['text' => $this->t('⬅️ Назад'), 'callback_data' => 'back:type'],
            ['text' => $this->t('✖️ Отмена'), 'callback_data' => 'cancel'],
        ];

        $keyboard = ['inline_keyboard' => $rows];

        $newId = $this->editOrSend(
            $chatId,
            $messageId,
            $this->t("Строим {type} для: {label}\n\nНа сколько колен?", [
                'type'  => $titles[$type] ?? $this->t('дерево'),
                'label' => (string) ($state['label'] ?? ''),
            ]),
            $keyboard
        );

        $this->settings->setChatState($chatId, [
            'state'       => 'await_depth',
            'person'      => (string) ($state['person'] ?? ''),
            'label'       => (string) ($state['label'] ?? ''),
            'type'        => $type,
            'with_spouses' => $withSpouses,
            'candidates'  => is_array($state['candidates'] ?? null) ? array_values($state['candidates']) : [],
            'total'       => (int) ($state['total'] ?? 0),
            'message_id'  => $newId,
        ]);
    }

    private function depthTitle(string $depth): string
    {
        return match ($depth) {
            'all'   => $this->t('все (до {n} колен)', ['n' => ChartData::MAX_ALL_DEPTH]),
            '3'     => $this->t('3 колена'),
            '5'     => $this->t('5 колен'),
            default => $this->t('{n} колен', ['n' => $depth]),
        };
    }

    /**
     * Собирает схему, рисует PNG и отправляет файлом.
     *
     * @param array<string,mixed> $state
     */
    private function drawChart(int $chatId, array $state, string $depth, int $messageId): void
    {
        $xref  = (string) ($state['person'] ?? '');
        $label = (string) ($state['label'] ?? '');
        $type  = (string) ($state['type'] ?? '');

        $statusId = $this->editOrSend($chatId, $messageId, $this->t('⏳ Строю схему…'), ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'upload_document');

        $tree = $this->settings->tree();

        if ($tree === null || $xref === '') {
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Не могу построить схему: потеряна выбранная персона. Начните поиск заново.'),
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $individual = Registry::individualFactory()->make($xref, $tree);

        if (!$individual instanceof Individual
            || !(new Visibility($this->settings))->canShowIndividual($individual)) {
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Эта персона скрыта настройками приватности дерева.'),
                $this->resultKeyboard()
            );
            $this->settings->clearChatState($chatId);

            return;
        }

        $generations = $depth === 'all' ? ChartData::MAX_ALL_DEPTH : (int) $depth;
        $withSpouses = !empty($state['with_spouses']) && in_array($type, ['descendants', 'hourglass'], true);

        try {
            $chart = (new ChartData($this->settings, $this->lang))->build($tree, $xref, $type, $generations, $withSpouses);
            $file  = (new TreeRenderer())->render($chart, $this->settings->maxPixels(), $this->settings->watermarkText());
        } catch (Throwable $ex) {
            $this->module->logError('render', $ex);
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Не получилось нарисовать схему. Попробуйте другой тип или глубину.'),
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $typeTitles = [
            'ancestors'   => $this->t('предки'),
            'descendants' => $this->t('потомки'),
            'hourglass'   => $this->t('предки и потомки'),
        ];
        $typeLabel = $typeTitles[$type] ?? $type;

        if ($withSpouses) {
            $typeLabel = $this->t('{type} с супругами', ['type' => $typeLabel]);
        }

        $caption = $label . "\n"
            . $this->t('Тип: {type} · глубина: {depth} · персон: {count}', [
                'type'  => $typeLabel,
                'depth' => $this->depthTitle($depth),
                'count' => $file['count'],
            ]);

        if ($file['truncated']) {
            $caption .= "\n" . $this->t('⚠️ Уперлись в лимит {n} персон', ['n' => ChartData::MAX_PEOPLE]);
        }

        if ($file['scale'] < 0.95) {
            $caption .= "\n" . $this->t('⚠️ Схема широкая — шрифт уменьшен, скачайте файл, откройте и приближайте.');
        }

        $fileNames = [
            'ancestors'   => 'tree-ancestors',
            'descendants' => $withSpouses ? 'tree-descendants-spouses' : 'tree-descendants',
            'hourglass'   => $withSpouses ? 'tree-ancestors-descendants-spouses' : 'tree-ancestors-descendants',
        ];
        $fileName = ($fileNames[$type] ?? 'tree-' . str_replace('_', '-', $type)) . '-' . $depth . '.png';

        $readyState = [
            'state'        => 'ready_to_draw',
            'person'       => $xref,
            'label'        => $label,
            'type'         => $type,
            'depth'        => $depth,
            'with_spouses' => $withSpouses,
            'candidates'   => is_array($state['candidates'] ?? null) ? array_values($state['candidates']) : [],
            'total'        => (int) ($state['total'] ?? 0),
            'message_id'   => $statusId,
        ];

        $readyKeyboard = [
            'inline_keyboard' => [
                [['text' => $this->t('🔁 Другая схема'), 'callback_data' => 'back:type']],
                [['text' => $this->t('🔍 Новый поиск'), 'callback_data' => 'find']],
                [['text' => $this->t('✖️ Закрыть'), 'callback_data' => 'cancel']],
            ],
        ];

        $this->sendChartDocument($chatId, $statusId, $file['path'], $fileName, $caption, $readyKeyboard, $readyState);
    }

    /**
     * Отправить готовый PNG документом, убрать панель «Строю…» и сохранить
     * состояние диалога (кнопки живут на самом документе).
     *
     * @param array<string,mixed> $readyKeyboard
     * @param array<string,mixed> $readyState
     */
    private function sendChartDocument(
        int $chatId,
        int $statusId,
        string $filePath,
        string $fileName,
        string $caption,
        array $readyKeyboard,
        array $readyState
    ): void {
        try {
            $result = $this->api->sendDocument($chatId, $filePath, $fileName, $caption, $readyKeyboard);

            if (($result['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $statusId,
                    $this->t('Telegram не принял файл: {error}', ['error' => (string) ($result['description'] ?? '')]),
                    $readyKeyboard
                );
                $readyState['message_id'] = $statusId;
            } else {
                // Кнопки живут на самом документе; промежуточную панель
                // «Строю схему…» убираем, чтобы в чате остались запрос и файл.
                $documentId = (int) ($result['result']['message_id'] ?? 0);
                $this->deleteQuietly($chatId, $statusId);
                $readyState['message_id'] = $documentId > 0 ? $documentId : $statusId;
            }
        } catch (Throwable $ex) {
            $this->module->logError('send', $ex);
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Файл готов, но отправить его не удалось.'),
                $readyKeyboard
            );
            $readyState['message_id'] = $statusId;
        } finally {
            @unlink($filePath);
        }

        $this->settings->setChatState($chatId, $readyState);
    }

    /**
     * Хронология жизни персоны: PNG-шкала событий, а если дат мало —
     * текстовый ответ со списком того, что есть.
     *
     * @param array<string,mixed> $state
     */
    private function drawTimeline(int $chatId, array $state, int $messageId): void
    {
        $xref  = (string) ($state['person'] ?? '');
        $label = (string) ($state['label'] ?? '');

        $statusId = $this->editOrSend($chatId, $messageId, $this->t('⏳ Строю хронологию…'), ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'upload_document');

        $tree = $this->settings->tree();

        if ($tree === null || $xref === '') {
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Не могу построить хронологию: потеряна выбранная персона. Начните поиск заново.'),
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $individual = Registry::individualFactory()->make($xref, $tree);

        if (!$individual instanceof Individual
            || !(new Visibility($this->settings))->canShowIndividual($individual)) {
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Эта персона скрыта настройками приватности дерева.'),
                $this->resultKeyboard()
            );
            $this->settings->clearChatState($chatId);

            return;
        }

        try {
            $timeline = (new TimelineData($this->settings, $this->lang))->collect($tree, $xref);
        } catch (Throwable $ex) {
            $this->module->logError('timeline-data', $ex);
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Не получилось нарисовать хронологию. Попробуйте ещё раз или выберите другой тип схемы.'),
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $label    = $label !== '' ? $label : PersonInfo::label($individual, $this->lang);

        $readyKeyboard = [
            'inline_keyboard' => [
                [['text' => $this->t('🔁 Другая схема'), 'callback_data' => 'back:type']],
                [['text' => $this->t('🔍 Новый поиск'), 'callback_data' => 'find']],
                [['text' => $this->t('✖️ Закрыть'), 'callback_data' => 'cancel']],
            ],
        ];

        $readyState = [
            'state'      => 'ready_to_draw',
            'person'     => $xref,
            'label'      => $label,
            'type'       => 'timeline',
            'depth'      => 'timeline',
            'candidates' => is_array($state['candidates'] ?? null) ? array_values($state['candidates']) : [],
            'total'      => (int) ($state['total'] ?? 0),
            'message_id' => $statusId,
        ];

        if (!$timeline['enough']) {
            if ($timeline['total'] === 0) {
                $text = $this->t('У этой персоны пока нет датированных событий для хронологии.');
            } else {
                $lines = [$this->t('Для хронологии мало дат (нужно минимум два разных года). Вот что есть:')];

                foreach ($timeline['events'] as $event) {
                    $lines[] = '• ' . $event['date'] . ' — ' . $event['text'];
                }

                if ($timeline['omitted'] > 0) {
                    $lines[] = $this->t('Показаны первые {a} из {b}.', [
                        'a' => $timeline['shown'],
                        'b' => $timeline['total'],
                    ]);
                }

                $text = implode("\n", $lines);
            }

            $newId = $this->editOrSend($chatId, $statusId, $label . "\n\n" . $text, $readyKeyboard);
            $readyState['message_id'] = $newId;
            $this->settings->setChatState($chatId, $readyState);

            return;
        }

        try {
            $file = (new TimelineRenderer())->render([
                'events'  => $timeline['events'],
                'omitted' => $timeline['omitted'],
                'total'   => $timeline['total'],
                'label'   => $label,
            ], $this->settings->maxPixels(), $this->lang, $this->settings->watermarkText());
        } catch (Throwable $ex) {
            $this->module->logError('timeline', $ex);
            $this->editOrSend(
                $chatId,
                $statusId,
                $this->t('Не получилось нарисовать хронологию. Попробуйте ещё раз или выберите другой тип схемы.'),
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $caption = $label . "\n" . $this->t('Тип: хронология жизни · событий: {count}', ['count' => $file['count']]);

        if ($file['omitted'] > 0) {
            $caption .= "\n" . $this->t('⚠️ Показаны не все события: ещё {n} не поместилось', ['n' => $file['omitted']]);
        }

        if ($file['scale'] < 0.95) {
            $caption .= "\n" . $this->t('⚠️ Хронология широкая — шрифт уменьшен, скачайте файл, откройте и приближайте.');
        }

        $this->sendChartDocument($chatId, $statusId, $file['path'], 'timeline.png', $caption, $readyKeyboard, $readyState);
    }

    /**
     * /today — события дня (с кнопками периода: сегодня / 7 / 30 дней).
     */
    private function showToday(int $chatId, int $fromId, int $messageId, int $days = 7): void
    {
        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $messageId, $this->t('Дерево не найдено. Проверьте настройки модуля.'), $this->resultKeyboard());

            return;
        }

        $today = new DateTimeImmutable('today');
        $to    = $today->modify('+' . max(0, $days - 1) . ' days');

        $collection = (new Events($this->settings, new Visibility($this->settings), $this->lang))->collect(
            $tree,
            $today,
            $to,
            $this->settings->digestIncludeDeaths()
        );

        $title = match ($days) {
            1       => $this->t('🎂 События на сегодня'),
            7       => $this->t('🎂 События на ближайшие 7 дней'),
            30      => $this->t('🎂 События на ближайшие 30 дней'),
            default => $this->t('🎂 События на ближайшие {n} дн.', ['n' => $days]),
        };

        $empty = match ($days) {
            1       => $this->t('На сегодня дней рождения, свадеб и памятных дат нет.'),
            default => $this->t('На ближайшие {n} дней дней рождения, свадеб и памятных дат нет.', ['n' => $days]),
        };

        $text = $collection['total'] > 0
            ? $title . "\n\n" . Events::format($collection, $today, $this->lang)
            : $empty;

        $this->editOrSend($chatId, $messageId, $text, $this->todayKeyboard($days));
    }

    /**
     * Кнопка/команда «Дайджест»: прислать сейчас, если он настроен, иначе
     * подсказать, где включить.
     */
    private function showDigest(int $chatId, int $messageId): void
    {
        if ($this->settings->digestFrequency() === 'off') {
            $this->editOrSend(
                $chatId,
                $messageId,
                $this->t("📨 Дайджест сейчас выключен.\n")
                . $this->t('Включить его можно в админке webtrees: Администрирование → Модули → Telegram Tree → раздел «3. Дайджест дней рождения и годовщин» — выбрать частоту (ежедневно или раз в неделю), время и сохранить настройки.'),
                $this->resultKeyboard()
            );

            return;
        }

        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $messageId, $this->t('Дерево не найдено. Проверьте настройки модуля.'), $this->resultKeyboard());

            return;
        }

        $days  = $this->settings->digestHorizon();
        $today = new DateTimeImmutable('today');
        $to    = $today->modify('+' . max(0, $days - 1) . ' days');

        $collection = (new Events($this->settings, new Visibility($this->settings), $this->lang))->collect(
            $tree,
            $today,
            $to,
            $this->settings->digestIncludeDeaths()
        );

        $text = Events::formatDigest($collection, $today, $days, $this->lang);

        if ($text === '') {
            $text = $days > 1
                ? $this->t('На ближайшие {n} дней событий для дайджеста нет.', ['n' => $days])
                : $this->t('На сегодня событий для дайджеста нет.');
        }

        $this->editOrSend($chatId, $messageId, $text, $this->resultKeyboard());
    }

    /**
     * /stats — текст + PNG-инфографика.
     */
    private function showStats(int $chatId, int $fromId, int $messageId): void
    {
        $statusId = $this->editOrSend($chatId, $messageId, $this->t('⏳ Считаю статистику…'), ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'typing');

        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $statusId, $this->t('Дерево не найдено. Проверьте настройки модуля.'), $this->resultKeyboard());

            return;
        }

        $cache = $this->settings->statsCache();
        $stats = null;

        if (is_array($cache)
            && (int) ($cache['tree_id'] ?? 0) === $this->settings->treeId()
            && (int) ($cache['saved_at'] ?? 0) > time() - 3600
            && is_array($cache['stats'] ?? null)) {
            $stats = $cache['stats'];
        }

        if ($stats === null) {
            try {
                $stats = (new Stats(new Visibility($this->settings)))->collect($tree);
                $this->settings->setStatsCache([
                    'tree_id'  => $this->settings->treeId(),
                    'saved_at' => time(),
                    'stats'    => $stats,
                ]);
            } catch (Throwable $ex) {
                $this->module->logError('stats', $ex);
                $this->editOrSend($chatId, $statusId, $this->t('Не получилось посчитать статистику.'), $this->resultKeyboard());

                return;
            }
        }

        $text   = $this->statsText($stats);
        $textId = $this->editOrSend($chatId, $statusId, $text, $this->resultKeyboard());
        $this->api->sendChatAction($chatId, 'upload_document');

        try {
            $file    = (new StatsRenderer())->render($stats, $this->settings->maxPixels(), $this->lang, $this->settings->watermarkText());
            $caption = $this->t('Статистика дерева «{title}»', ['title' => (string) ($stats['tree_title'] ?? '')]);
            $result  = $this->api->sendDocument($chatId, $file['path'], 'stats.png', $caption, $this->resultKeyboard());
            @unlink($file['path']);

            if (($result['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $textId,
                    $text . "\n\n" . $this->t('⚠️ Картинку отправить не удалось.'),
                    $this->resultKeyboard()
                );
            }
        } catch (Throwable $ex) {
            $this->module->logError('stats-render', $ex);
        }
    }

    /**
     * @param array<string,mixed> $stats
     */
    private function statsText(array $stats): string
    {
        $lines   = [];
        $lines[] = $this->t('📊 Дерево «{title}» в цифрах', ['title' => (string) ($stats['tree_title'] ?? '')]);
        $lines[] = '';
        $lines[] = $this->t('• Персон: {n} (мужчин {m}, женщин {f})', [
            'n' => (int) $stats['persons'],
            'm' => (int) $stats['males'],
            'f' => (int) $stats['females'],
        ]);
        $lines[] = $this->t('• Семей: {n} (самая большая — {k} детей)', [
            'n' => (int) $stats['families'],
            'k' => (int) $stats['largest_family'],
        ]);
        $lines[] = $this->t('• Живых: {a}, умерших: {b}', [
            'a' => (int) $stats['living'],
            'b' => (int) $stats['deceased'],
        ]);

        if ($stats['birth_min'] !== null && $stats['birth_max'] !== null) {
            $lines[] = $this->t('• Годы рождения: {a}–{b}', ['a' => $stats['birth_min'], 'b' => $stats['birth_max']]);
        }

        if ($stats['avg_lifespan'] !== null) {
            $lines[] = $this->t('• Средняя жизнь: {years} лет (по {count} персонам)', [
                'years' => (int) $stats['avg_lifespan'],
                'count' => (int) ($stats['lifespan_count'] ?? 0),
            ]);
        }

        if (is_array($stats['longest_lifespan'] ?? null)) {
            $lines[] = $this->t('• Долгожитель: {name} — {years} лет', [
                'name'  => (string) $stats['longest_lifespan']['name'],
                'years' => (int) $stats['longest_lifespan']['years'],
            ]);
        }

        $surnames = is_array($stats['top_surnames'] ?? null) ? $stats['top_surnames'] : [];

        if ($surnames !== []) {
            $parts = [];

            foreach (array_slice($surnames, 0, 5) as $item) {
                $parts[] = $item['name'] . ' (' . (int) $item['count'] . ')';
            }

            $lines[] = $this->t('• Топ фамилий: {list}', ['list' => implode(', ', $parts)]);
        }

        $places = is_array($stats['top_places'] ?? null) ? $stats['top_places'] : [];

        if ($places !== []) {
            $parts = [];

            foreach (array_slice($places, 0, 5) as $item) {
                $parts[] = $item['name'] . ' (' . (int) $item['count'] . ')';
            }

            $lines[] = $this->t('• Места рождения: {list}', ['list' => implode(', ', $parts)]);
        }

        return implode("\n", $lines);
    }

    /**
     * Кто я в дереве (/me): привязка и карточка.
     */
    private function showMeCard(int $chatId, int $fromId, int $messageId, string $prefix = ''): void
    {
        $linked = $this->settings->linkedPerson($fromId);

        if ($linked === null) {
            $this->showPrompt($chatId, $messageId > 0 ? $messageId : null, 'link_me', [], $fromId);

            if ($prefix !== '') {
                $this->api->sendMessage($chatId, $prefix);
            }

            return;
        }

        $tree   = $this->settings->tree();
        $person = $tree !== null ? Registry::individualFactory()->make($linked['xref'], $tree) : null;

        if (!$person instanceof Individual
            || !(new Visibility($this->settings))->canShowIndividual($person)) {
            $this->settings->clearLinkedPerson($fromId);
            $this->showPrompt($chatId, $messageId > 0 ? $messageId : null, 'link_me', [], $fromId);

            return;
        }

        $visibility = new Visibility($this->settings);
        $family     = new FamilyInfo($visibility);
        $lifespan   = PersonInfo::lifespan($person, $this->lang);

        $lines   = [];
        $lines[] = ($prefix !== '' ? $prefix . "\n\n" : '') . $this->t('👤 Вы в дереве: {name}', ['name' => PersonInfo::label($person, $this->lang)]);
        $lines[] = $this->t('Даты: {dates}', ['dates' => $lifespan !== '' ? $lifespan : $this->t('не указаны')]);

        $sections = [
            $this->t('Родители')        => $family->parents($person),
            $this->t('Дети')            => $family->children($person),
            $this->t('Братья и сёстры') => $family->siblings($person),
        ];

        foreach ($sections as $title => $people) {
            if ($people === []) {
                continue;
            }

            $lines[] = "\n" . $title . ":\n• " . $family->listLabels($people, 8, $this->lang);
        }

        // Супруги с учётом разводов: бывших показываем отдельно и с датой развода.
        $current = [];
        $former  = [];

        foreach ($family->spouseLinks($person) as $link) {
            $label = PersonInfo::label($link['person'], $this->lang);

            if ($link['divorced'] !== '') {
                if ($link['married'] !== '') {
                    $label .= $this->t(' — брак {date}', ['date' => $link['married']]);
                }
                $label .= $this->t(', развод {date}', ['date' => $link['divorced']]);
                $former[] = $label;
            } else {
                if ($link['married'] !== '') {
                    $label .= $this->t(' — брак {date}', ['date' => $link['married']]);
                }
                $current[] = $label;
            }
        }

        if ($current !== []) {
            $lines[] = "\n" . $this->t('Супруг(и):') . "\n• " . implode("\n• ", array_slice($current, 0, 8));
            if (count($current) > 8) {
                $lines[] = $this->t('… и ещё {n}', ['n' => count($current) - 8]);
            }
        }

        if ($former !== []) {
            $lines[] = "\n" . $this->t('Бывшие супруги:') . "\n• " . implode("\n• ", array_slice($former, 0, 8));
            if (count($former) > 8) {
                $lines[] = $this->t('… и ещё {n}', ['n' => count($former) - 8]);
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => $this->t('📊 Моё дерево'), 'callback_data' => 'me_tree'],
                    ['text' => $this->t('🔗 Как мы связаны'), 'callback_data' => 'related_me'],
                ],
                [
                    ['text' => $this->t('🔁 Это не я'), 'callback_data' => 'unlink'],
                    ['text' => $this->t('🏠 Меню'), 'callback_data' => 'menu'],
                ],
            ],
        ];

        $this->settings->clearChatState($chatId);
        $this->editOrSend($chatId, $messageId, implode("\n", $lines), $keyboard);
    }

    /**
     * @param array<string,mixed> $result
     */
    private function renderKinship(int $chatId, array $result, int $messageId, string $secondLabel = ''): void
    {
        $text = (string) ($result['text'] ?? $this->t('Не получилось определить родство.'));
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => $this->t('🔗 Другая связь'), 'callback_data' => 'related'],
                    ['text' => $this->t('🔍 Поиск'), 'callback_data' => 'find'],
                ],
                [['text' => $this->t('✖️ Закрыть'), 'callback_data' => 'cancel']],
            ],
        ];

        if (($result['drawable'] ?? false) !== true) {
            $this->editOrSend($chatId, $messageId, $text, $keyboard);

            return;
        }

        $statusId = $this->editOrSend($chatId, $messageId, $this->t('⏳ Рисую схему родства…'), ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'upload_document');

        try {
            $file = (new RelationRenderer())->render($result, $this->settings->maxPixels(), $this->settings->watermarkText());
        } catch (Throwable $ex) {
            $this->module->logError('kinship-render', $ex);
            $this->editOrSend($chatId, $statusId, $text, $keyboard);

            return;
        }

        $caption       = $text;
        $messageForDoc = $statusId;

        if (mb_strlen($caption) > 1000) {
            $this->editOrSend($chatId, $statusId, $text, $keyboard);
            $caption       = $this->t('Схема родства');
            $messageForDoc = null;
        }

        try {
            $send = $this->api->sendDocument($chatId, $file['path'], 'relation.png', $caption, $keyboard);

            if (($send['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $messageForDoc ?? $statusId,
                    $text . "\n\n" . $this->t('⚠️ Картинку отправить не удалось.'),
                    $keyboard
                );
            } elseif ($messageForDoc !== null) {
                $this->deleteQuietly($chatId, $messageForDoc);
            }
        } catch (Throwable $ex) {
            $this->module->logError('kinship-send', $ex);
            $this->editOrSend($chatId, $messageForDoc ?? $statusId, $text, $keyboard);
        } finally {
            @unlink($file['path']);
        }
    }

    /**
     * @param array<string,mixed> $callback
     */
    private function handleCallback(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $chatId     = (int) ($callback['message']['chat']['id'] ?? 0);
        $messageId  = (int) ($callback['message']['message_id'] ?? 0);
        $fromId     = (int) ($callback['from']['id'] ?? $chatId);
        $data       = (string) ($callback['data'] ?? '');
        $chatType   = (string) ($callback['message']['chat']['type'] ?? '');

        if ($chatId === 0) {
            return;
        }

        // Ignore callbacks from groups/supergroups/channels completely.
        if ($chatType !== 'private') {
            return;
        }

        $this->setLanguage($chatId, (string) ($callback['from']['language_code'] ?? ''));

        if (!$this->settings->isAllowed($chatId)) {
            if ($callbackId !== '') {
                $this->api->answerCallbackQuery($callbackId, $this->t('Доступ закрыт'));
            }

            return;
        }

        if ($callbackId !== '') {
            $this->api->answerCallbackQuery($callbackId);
        }

        if ($data === 'find') {
            $this->showPrompt($chatId, $messageId);

            return;
        }

        if ($data === 'menu') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId, $messageId);

            return;
        }

        if ($data === 'help' || str_starts_with($data, 'help:')) {
            $this->settings->clearChatState($chatId);
            $this->showHelp($chatId, $messageId, $data === 'help' ? '' : substr($data, 5));

            return;
        }

        if ($data === 'cancel') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId, $messageId, $this->t('Действие отменено.'));

            return;
        }

        if ($data === 'today' || str_starts_with($data, 'today:')) {
            $days = $data === 'today' ? 7 : (int) substr($data, 6);

            if (!in_array($days, [1, 7, 30], true)) {
                $days = 7;
            }

            $this->settings->clearChatState($chatId);
            $this->showToday($chatId, $fromId, $messageId, $days);

            return;
        }

        if ($data === 'digest') {
            $this->settings->clearChatState($chatId);
            $this->showDigest($chatId, $messageId);

            return;
        }

        if ($data === 'relself') {
            $state = $this->settings->chatState($chatId);
            $flow  = (string) ($state['flow'] ?? '');
            $me    = $this->linkedIndividual($fromId);

            if ($me instanceof Individual) {
                $meData = ['xref' => $me->xref(), 'label' => PersonInfo::label($me, $this->lang)];

                if ($flow === 'related_a') {
                    $this->showPrompt($chatId, $messageId, 'related_b', ['related_a' => $meData], $fromId);

                    return;
                }

                if ($flow === 'related_b' && is_array($state['related_a'] ?? null) && isset($state['related_a']['xref'])) {
                    $this->dispatchPick(
                        $chatId,
                        $fromId,
                        $meData['xref'],
                        $meData['label'],
                        $state,
                        $messageId,
                        [],
                        0
                    );

                    return;
                }
            }

            $this->showPrompt($chatId, $messageId, 'related_a', [], $fromId);

            return;
        }

        if ($data === 'stats') {
            $this->settings->clearChatState($chatId);
            $this->showStats($chatId, $fromId, $messageId);

            return;
        }

        if ($data === 'me') {
            $this->settings->clearChatState($chatId);
            $this->showMeCard($chatId, $fromId, $messageId);

            return;
        }

        if ($data === 'related') {
            $this->settings->clearChatState($chatId);
            $this->showPrompt($chatId, $messageId, 'related_a', [], $fromId);

            return;
        }

        if ($data === 'unlink') {
            $this->settings->clearLinkedPerson($fromId);
            $this->showPrompt($chatId, $messageId, 'link_me', [], $fromId);

            return;
        }

        if ($data === 'related_me') {
            $linked = $this->settings->linkedPerson($fromId);

            if ($linked === null) {
                $this->showMeCard($chatId, $fromId, $messageId);
                $this->api->sendMessage($chatId, $this->t('Сначала привяжите себя: /me, затем выберите себя в поиске.'));

                return;
            }

            $tree   = $this->settings->tree();
            $person = $tree !== null ? Registry::individualFactory()->make($linked['xref'], $tree) : null;

            if (!$person instanceof Individual
                || !(new Visibility($this->settings))->canShowIndividual($person)) {
                $this->settings->clearLinkedPerson($fromId);
                $this->showPrompt($chatId, $messageId, 'link_me');

                return;
            }

            $this->showPrompt($chatId, $messageId, 'related_b', [
                'related_a' => ['xref' => $person->xref(), 'label' => PersonInfo::label($person, $this->lang)],
            ], $fromId);

            return;
        }

        if ($data === 'me_tree') {
            $linked = $this->settings->linkedPerson($fromId);

            if ($linked === null) {
                $this->showMeCard($chatId, $fromId, $messageId);

                return;
            }

            $tree   = $this->settings->tree();
            $person = $tree !== null ? Registry::individualFactory()->make($linked['xref'], $tree) : null;

            if (!$person instanceof Individual
                || !(new Visibility($this->settings))->canShowIndividual($person)) {
                $this->settings->clearLinkedPerson($fromId);
                $this->showPrompt($chatId, $messageId, 'link_me');

                return;
            }

            $this->drawChart($chatId, [
                'person'     => $person->xref(),
                'label'      => PersonInfo::label($person, $this->lang),
                'type'       => 'hourglass',
                'candidates' => [],
                'total'      => 0,
            ], '3', $messageId);

            return;
        }

        if ($data === 'link_me') {
            $state  = $this->settings->chatState($chatId);
            $person = (string) ($state['person'] ?? '');

            if ($person === '') {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

                return;
            }

            $this->settings->setLinkedPerson($fromId, $person);
            $this->showMeCard($chatId, $fromId, $messageId, $this->t('Запомнил: {name}', ['name' => (string) ($state['label'] ?? '')]));

            return;
        }

        $state = $this->settings->chatState($chatId);

        if ($data === 'toggle:spouses') {
            $type = (string) ($state['type'] ?? '');

            if (($state['state'] ?? '') !== 'await_depth'
                || !in_array($type, ['descendants', 'hourglass'], true)) {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

                return;
            }

            $state['with_spouses'] = empty($state['with_spouses']);
            $this->askDepth($chatId, $state, $type, $messageId);

            return;
        }

        if ($data === 'back:type') {
            $person = (string) ($state['person'] ?? '');
            $label  = (string) ($state['label'] ?? '');

            if ($person === '') {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

                return;
            }

            $this->askChartType($chatId, $person, $label, $state, $messageId);

            return;
        }

        if ($data === 'back:pick') {
            $this->showCandidates($chatId, $state, $messageId, $fromId);

            return;
        }

        if (str_starts_with($data, 'pick:')) {
            $index      = (int) substr($data, 5);
            $candidates = is_array($state['candidates'] ?? null) ? $state['candidates'] : [];
            $total      = (int) ($state['total'] ?? count($candidates));

            if (!isset($candidates[$index])) {
                $newId = $this->editOrSend(
                    $chatId,
                    $messageId,
                    $this->t('Этот список устарел — поищите заново.'),
                    ['inline_keyboard' => [[['text' => $this->t('🔍 Найти персону'), 'callback_data' => 'find']]]]
                );
                $this->settings->setChatState($chatId, [
                    'state'      => 'await_person',
                    'message_id' => $newId,
                ]);

                return;
            }

            $this->dispatchPick(
                $chatId,
                $fromId,
                (string) $candidates[$index]['xref'],
                (string) $candidates[$index]['label'],
                $state,
                $messageId,
                array_values($candidates),
                $total
            );

            return;
        }

        if (str_starts_with($data, 'type:')) {
            $type = substr($data, 5);

            if (!in_array($type, ['ancestors', 'descendants', 'hourglass', 'timeline'], true)
                || ($state['state'] ?? '') !== 'await_type') {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

                return;
            }

            if ($type === 'timeline') {
                $this->drawTimeline($chatId, $state, $messageId);

                return;
            }

            $this->askDepth($chatId, $state, $type, $messageId);

            return;
        }

        if (str_starts_with($data, 'depth:')) {
            $depth = substr($data, 6);

            if (($state['state'] ?? '') !== 'await_depth' || !in_array($depth, ['3', '5', 'all'], true)) {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

                return;
            }

            $this->drawChart($chatId, $state, $depth, $messageId);

            return;
        }

        $this->api->sendMessage($chatId, $this->t('Эта кнопка пока не подключена.'));
    }
}
