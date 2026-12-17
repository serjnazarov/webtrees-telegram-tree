<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Http;

use DateTimeImmutable;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Nazarov\Webtrees\Module\TelegramTree\Render\RelationRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\StatsRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Render\TreeRenderer;
use Nazarov\Webtrees\Module\TelegramTree\Services\ChartData;
use Nazarov\Webtrees\Module\TelegramTree\Services\Events;
use Nazarov\Webtrees\Module\TelegramTree\Services\FamilyInfo;
use Nazarov\Webtrees\Module\TelegramTree\Services\Kinship;
use Nazarov\Webtrees\Module\TelegramTree\Services\PersonInfo;
use Nazarov\Webtrees\Module\TelegramTree\Services\PersonSearch;
use Nazarov\Webtrees\Module\TelegramTree\Services\Settings;
use Nazarov\Webtrees\Module\TelegramTree\Services\Stats;
use Nazarov\Webtrees\Module\TelegramTree\Services\TelegramApi;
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

    public function __construct(
        private TelegramTree $module,
        private Settings $settings,
        private TelegramApi $api
    ) {
    }

    /**
     * @param array<string,mixed> $update
     */
    public function handleUpdate(array $update, string $secretHeader): void
    {
        $secret = $this->settings->secret();

        if ($secret !== '' && !hash_equals($secret, $secretHeader)) {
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
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $fromId = (int) ($message['from']['id'] ?? $chatId);

        if ($chatId === 0) {
            return;
        }

        if (!$this->settings->isAllowed($chatId)) {
            $moduleTitle = $this->module->title();
            $text        = "Доступ к этому боту закрыт.\n\n"
                . 'Ваш chat_id: ' . $chatId . "\n\n"
                . 'Скопируйте его кнопкой ниже и вставьте в админке webtrees: '
                . 'Администрирование → Модули → «' . $moduleTitle . '» (Telegram Tree) → поле «Разрешённые chat_id», '
                . 'затем сохраните настройки.';
            $keyboard    = [
                'inline_keyboard' => [[
                    ['text' => '📋 Скопировать ID', 'copy_text' => ['text' => (string) $chatId]],
                ]],
            ];

            $this->api->sendMessage($chatId, $text, $keyboard);

            return;
        }

        $text    = trim((string) ($message['text'] ?? ''));
        $command = $this->commandName($text);

        if (in_array($command, ['/start', '/help'], true)) {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId);

            return;
        }

        if ($command === '/cancel') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId, null, 'Действие отменено.');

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
                [['text' => '✖️ Отмена', 'callback_data' => 'cancel']],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function navKeyboard(bool $withBackToResults): array
    {
        $rows = [
            [['text' => '⬆️ Предки', 'callback_data' => 'type:ancestors']],
            [['text' => '⬇️ Потомки', 'callback_data' => 'type:descendants']],
            [['text' => '⏳ Предки и потомки', 'callback_data' => 'type:hourglass']],
            $withBackToResults
                ? [['text' => '↩️ К результатам поиска', 'callback_data' => 'back:pick']]
                : [['text' => '🔍 Другой поиск', 'callback_data' => 'find']],
            [['text' => '👤 Это я', 'callback_data' => 'link_me']],
            [['text' => '✖️ Отмена', 'callback_data' => 'cancel']],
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
                    ['text' => '🔍 Найти персону', 'callback_data' => 'find'],
                    ['text' => '🎂 Сегодня и даты', 'callback_data' => 'today'],
                ],
                [
                    ['text' => '🔗 Как мы связаны', 'callback_data' => 'related'],
                    ['text' => '👤 Я в дереве', 'callback_data' => 'me'],
                ],
                [
                    ['text' => '📨 Дайджест', 'callback_data' => 'digest'],
                    ['text' => '📊 Статистика дерева', 'callback_data' => 'stats'],
                ],
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function todayKeyboard(int $days): array
    {
        $periods = [1 => 'Сегодня', 7 => '7 дней', 30 => '30 дней'];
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
                    ['text' => '📨 Дайджест', 'callback_data' => 'digest'],
                    ['text' => '🏠 Меню', 'callback_data' => 'menu'],
                ],
                [['text' => '✖️ Закрыть', 'callback_data' => 'cancel']],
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
                    ['text' => '🔍 Поиск', 'callback_data' => 'find'],
                    ['text' => '🏠 Меню', 'callback_data' => 'menu'],
                ],
                [['text' => '✖️ Закрыть', 'callback_data' => 'cancel']],
            ],
        ];
    }

    private function sendMenu(int $chatId, ?int $messageId = null, string $prefix = ''): void
    {
        $tree      = $this->settings->tree();
        $treeTitle = $tree !== null ? trim($tree->title()) : '';
        $name      = $treeTitle !== '' ? 'Родовое дерево «' . $treeTitle . '».' : 'Семейное дерево.';

        $text = ($prefix !== '' ? $prefix . "\n\n" : '')
            . $name . "\n\n"
            . "Умею находить человека в базе и присылать картинку с его предками или потомками.\n"
            . "А ещё — дни рождения и годовщины, родство двоих, вашу личную карточку и статистику дерева.\n\n"
            . 'Вопросы и проблемы — Сергей Назаров: @serjnazarov';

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
            'related_a' => 'Первый человек: введите фамилию (можно часть) или фамилию и имя.',
            'related_b' => 'Второй человек: введите фамилию (можно часть) или фамилию и имя.',
            'link_me'   => 'Найдите себя в дереве: введите фамилию (можно часть) или фамилию и имя.',
            default     => 'Введите фамилию (можно часть) или фамилию и имя.',
        };

        if ($flow === 'related_b' && isset($extra['related_a']['label'])) {
            $text = 'Первый: ' . (string) $extra['related_a']['label']
                . "\nВторой человек: введите фамилию (можно часть).";
        }

        $rows = [];

        // В выборе персон для родства даём кнопку «Я», если пользователь уже
        // привязал себя через /me.
        if (in_array($flow, ['related_a', 'related_b'], true) && $fromId > 0) {
            $me = $this->linkedIndividual($fromId);

            if ($me instanceof Individual) {
                $rows[] = [[
                    'text'          => '👤 Я — ' . mb_substr(PersonInfo::label($me), 0, 38),
                    'callback_data' => 'relself',
                ]];
            }
        }

        $rows[]   = [['text' => '✖️ Отмена', 'callback_data' => 'cancel']];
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
                'Дерево не найдено. Проверьте настройку «Дерево» в админке модуля.',
                $this->cancelKeyboard()
            );

            $this->settings->setChatState($chatId, array_merge($state, [
                'state'      => 'await_person',
                'message_id' => $newId,
            ]));

            return;
        }

        $result = (new PersonSearch($this->settings))->search($tree, $query, self::MAX_CANDIDATES);
        $items  = $result['items'];
        $total  = $result['total'];

        if ($items === []) {
            $newId = $this->editOrSend(
                $chatId,
                0,
                'Никого не нашёл по запросу «' . $query . "».\n"
                . 'Попробуйте фамилию целиком или только часть: «Иван», «Петров Иван».',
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

        $rows[] = [['text' => '🔍 Другой поиск', 'callback_data' => 'find']];
        $rows[] = [['text' => '✖️ Отмена', 'callback_data' => 'cancel']];

        $shown = count($candidates);
        $text  = $total > $shown
            ? 'Нашёл ' . $total . '. Показываю первые ' . $shown . " — если нужного нет, уточните запрос.\nКто из них?"
            : 'Нашёл: ' . $total . ".\nКто из них?";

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
                $this->sendMenu($chatId, $messageId, 'Потерял первого человека — начнём заново.');

                return;
            }

            $tree = $this->settings->tree();

            if ($tree === null) {
                $this->editOrSend($chatId, $messageId, 'Дерево не найдено. Проверьте настройки модуля.', $this->resultKeyboard());

                return;
            }

            $result = (new Kinship(new Visibility($this->settings)))->relate(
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
            $this->showMeCard($chatId, $fromId, $messageId, 'Запомнил: ' . $label);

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
            $label . "\n\nЧто построить?",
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
            'ancestors'   => 'предков',
            'descendants' => 'потомков',
            'hourglass'   => 'предков и потомков',
        ];

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '3 колена', 'callback_data' => 'depth:3'],
                    ['text' => '5 колен', 'callback_data' => 'depth:5'],
                ],
                [['text' => 'Всё, что есть (до ' . ChartData::MAX_ALL_DEPTH . ' колен)', 'callback_data' => 'depth:all']],
                [
                    ['text' => '⬅️ Назад', 'callback_data' => 'back:type'],
                    ['text' => '✖️ Отмена', 'callback_data' => 'cancel'],
                ],
            ],
        ];

        $newId = $this->editOrSend(
            $chatId,
            $messageId,
            'Строим ' . ($titles[$type] ?? 'дерево') . ' для: ' . (string) ($state['label'] ?? '') . "\n\nНа сколько колен?",
            $keyboard
        );

        $this->settings->setChatState($chatId, [
            'state'      => 'await_depth',
            'person'     => (string) ($state['person'] ?? ''),
            'label'      => (string) ($state['label'] ?? ''),
            'type'       => $type,
            'candidates' => is_array($state['candidates'] ?? null) ? array_values($state['candidates']) : [],
            'total'      => (int) ($state['total'] ?? 0),
            'message_id' => $newId,
        ]);
    }

    private function depthTitle(string $depth): string
    {
        return match ($depth) {
            'all'   => 'все (до ' . ChartData::MAX_ALL_DEPTH . ' колен)',
            '3'     => '3 колена',
            '5'     => '5 колен',
            default => $depth . ' колен',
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

        $statusId = $this->editOrSend($chatId, $messageId, '⏳ Строю схему…', ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'upload_document');

        $tree = $this->settings->tree();

        if ($tree === null || $xref === '') {
            $this->editOrSend(
                $chatId,
                $statusId,
                'Не могу построить схему: потеряна выбранная персона. Начните поиск заново.',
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
                'Эта персона скрыта настройками приватности дерева.',
                $this->resultKeyboard()
            );
            $this->settings->clearChatState($chatId);

            return;
        }

        $generations = $depth === 'all' ? ChartData::MAX_ALL_DEPTH : (int) $depth;

        try {
            $chart = (new ChartData($this->settings))->build($tree, $xref, $type, $generations);
            $file  = (new TreeRenderer())->render($chart, $this->settings->maxPixels());
        } catch (Throwable $ex) {
            $this->module->logError('render', $ex);
            $this->editOrSend(
                $chatId,
                $statusId,
                'Не получилось нарисовать схему. Попробуйте другой тип или глубину.',
                $this->cancelKeyboard()
            );
            $this->settings->setChatState($chatId, [
                'state'      => 'await_person',
                'message_id' => $statusId,
            ]);

            return;
        }

        $typeTitles = [
            'ancestors'   => 'предки',
            'descendants' => 'потомки',
            'hourglass'   => 'предки и потомки',
        ];

        $caption = $label . "\n"
            . 'Тип: ' . ($typeTitles[$type] ?? $type) . ' · '
            . 'глубина: ' . $this->depthTitle($depth) . ' · '
            . 'персон: ' . $file['count'];

        if ($file['truncated']) {
            $caption .= "\n⚠️ Уперлись в лимит " . ChartData::MAX_PEOPLE . ' персон';
        }

        if ($file['scale'] < 0.95) {
            $caption .= "\n⚠️ Схема широкая — шрифт уменьшен, открывайте файл и увеличивайте.";
        }

        $fileName = 'tree-' . $type . '-' . $generations . '.png';

        $readyState = [
            'state'      => 'ready_to_draw',
            'person'     => $xref,
            'label'      => $label,
            'type'       => $type,
            'depth'      => $depth,
            'candidates' => is_array($state['candidates'] ?? null) ? array_values($state['candidates']) : [],
            'total'      => (int) ($state['total'] ?? 0),
            'message_id' => $statusId,
        ];

        $readyKeyboard = [
            'inline_keyboard' => [
                [['text' => '🔁 Другая схема', 'callback_data' => 'back:type']],
                [['text' => '🔍 Новый поиск', 'callback_data' => 'find']],
                [['text' => '✖️ Закрыть', 'callback_data' => 'cancel']],
            ],
        ];

        try {
            $result = $this->api->sendDocument($chatId, $file['path'], $fileName, $caption, $readyKeyboard);

            if (($result['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $statusId,
                    'Telegram не принял файл: ' . (string) ($result['description'] ?? ''),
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
                'Файл готов, но отправить его не удалось.',
                $readyKeyboard
            );
            $readyState['message_id'] = $statusId;
        } finally {
            @unlink($file['path']);
        }

        $this->settings->setChatState($chatId, $readyState);
    }

    /**
     * /today — события дня (с кнопками периода: сегодня / 7 / 30 дней).
     */
    private function showToday(int $chatId, int $fromId, int $messageId, int $days = 7): void
    {
        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $messageId, 'Дерево не найдено. Проверьте настройки модуля.', $this->resultKeyboard());

            return;
        }

        $today = new DateTimeImmutable('today');
        $to    = $today->modify('+' . max(0, $days - 1) . ' days');

        $collection = (new Events($this->settings, new Visibility($this->settings)))->collect(
            $tree,
            $today,
            $to,
            $this->settings->digestIncludeDeaths()
        );

        $title = match ($days) {
            1       => '🎂 События на сегодня',
            7       => '🎂 События на ближайшие 7 дней',
            30      => '🎂 События на ближайшие 30 дней',
            default => '🎂 События на ближайшие ' . $days . ' дн.',
        };

        $empty = match ($days) {
            1       => 'На сегодня дней рождения, свадеб и памятных дат нет.',
            default => 'На ближайшие ' . $days . ' дней дней рождения, свадеб и памятных дат нет.',
        };

        $text = $collection['total'] > 0
            ? $title . "\n\n" . Events::format($collection, $today)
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
                "📨 Дайджест сейчас выключен.\n"
                . 'Включить его можно в админке webtrees: Администрирование → Модули → Telegram Tree → раздел «3. Дайджест дней рождения и годовщин» — выбрать частоту (ежедневно или раз в неделю), время и сохранить настройки.',
                $this->resultKeyboard()
            );

            return;
        }

        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $messageId, 'Дерево не найдено. Проверьте настройки модуля.', $this->resultKeyboard());

            return;
        }

        $days  = $this->settings->digestHorizon();
        $today = new DateTimeImmutable('today');
        $to    = $today->modify('+' . max(0, $days - 1) . ' days');

        $collection = (new Events($this->settings, new Visibility($this->settings)))->collect(
            $tree,
            $today,
            $to,
            $this->settings->digestIncludeDeaths()
        );

        $text = Events::formatDigest($collection, $today, $days);

        if ($text === '') {
            $text = $days > 1
                ? 'На ближайшие ' . $days . ' дней событий для дайджеста нет.'
                : 'На сегодня событий для дайджеста нет.';
        }

        $this->editOrSend($chatId, $messageId, $text, $this->resultKeyboard());
    }

    /**
     * /stats — текст + PNG-инфографика.
     */
    private function showStats(int $chatId, int $fromId, int $messageId): void
    {
        $statusId = $this->editOrSend($chatId, $messageId, '⏳ Считаю статистику…', ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'typing');

        $tree = $this->settings->tree();

        if ($tree === null) {
            $this->editOrSend($chatId, $statusId, 'Дерево не найдено. Проверьте настройки модуля.', $this->resultKeyboard());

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
                $this->editOrSend($chatId, $statusId, 'Не получилось посчитать статистику.', $this->resultKeyboard());

                return;
            }
        }

        $text   = $this->statsText($stats);
        $textId = $this->editOrSend($chatId, $statusId, $text, $this->resultKeyboard());
        $this->api->sendChatAction($chatId, 'upload_document');

        try {
            $file    = (new StatsRenderer())->render($stats);
            $caption = 'Статистика дерева «' . (string) ($stats['tree_title'] ?? '') . '»';
            $result  = $this->api->sendDocument($chatId, $file['path'], 'stats.png', $caption, $this->resultKeyboard());
            @unlink($file['path']);

            if (($result['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $textId,
                    $text . "\n\n⚠️ Картинку отправить не удалось.",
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
        $lines[] = '📊 Дерево «' . (string) ($stats['tree_title'] ?? '') . '» в цифрах';
        $lines[] = '';
        $lines[] = '• Персон: ' . (int) $stats['persons']
            . ' (мужчин ' . (int) $stats['males'] . ', женщин ' . (int) $stats['females'] . ')';
        $lines[] = '• Семей: ' . (int) $stats['families']
            . ' (самая большая — ' . (int) $stats['largest_family'] . ' детей)';
        $lines[] = '• Живых: ' . (int) $stats['living'] . ', умерших: ' . (int) $stats['deceased'];

        if ($stats['birth_min'] !== null && $stats['birth_max'] !== null) {
            $lines[] = '• Годы рождения: ' . $stats['birth_min'] . '–' . $stats['birth_max'];
        }

        if ($stats['avg_lifespan'] !== null) {
            $lines[] = '• Средняя жизнь: ' . (int) $stats['avg_lifespan'] . ' лет (по '
                . (int) ($stats['lifespan_count'] ?? 0) . ' персонам)';
        }

        if (is_array($stats['longest_lifespan'] ?? null)) {
            $lines[] = '• Долгожитель: ' . (string) $stats['longest_lifespan']['name']
                . ' — ' . (int) $stats['longest_lifespan']['years'] . ' лет';
        }

        $surnames = is_array($stats['top_surnames'] ?? null) ? $stats['top_surnames'] : [];

        if ($surnames !== []) {
            $parts = [];

            foreach (array_slice($surnames, 0, 5) as $item) {
                $parts[] = $item['name'] . ' (' . (int) $item['count'] . ')';
            }

            $lines[] = '• Топ фамилий: ' . implode(', ', $parts);
        }

        $places = is_array($stats['top_places'] ?? null) ? $stats['top_places'] : [];

        if ($places !== []) {
            $parts = [];

            foreach (array_slice($places, 0, 5) as $item) {
                $parts[] = $item['name'] . ' (' . (int) $item['count'] . ')';
            }

            $lines[] = '• Места рождения: ' . implode(', ', $parts);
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
        $lifespan   = PersonInfo::lifespan($person);

        $lines   = [];
        $lines[] = ($prefix !== '' ? $prefix . "\n\n" : '') . '👤 Вы в дереве: ' . PersonInfo::label($person);
        $lines[] = 'Даты: ' . ($lifespan !== '' ? $lifespan : 'не указаны');

        $sections = [
            'Родители'        => $family->parents($person),
            'Дети'            => $family->children($person),
            'Братья и сёстры' => $family->siblings($person),
        ];

        foreach ($sections as $title => $people) {
            if ($people === []) {
                continue;
            }

            $lines[] = "\n" . $title . ":\n• " . $family->listLabels($people, 8);
        }

        // Супруги с учётом разводов: бывших показываем отдельно и с датой развода.
        $current = [];
        $former  = [];

        foreach ($family->spouseLinks($person) as $link) {
            $label = PersonInfo::label($link['person']);

            if ($link['divorced'] !== '') {
                if ($link['married'] !== '') {
                    $label .= ' — брак ' . $link['married'];
                }
                $label .= ', развод ' . $link['divorced'];
                $former[] = $label;
            } else {
                if ($link['married'] !== '') {
                    $label .= ' — брак ' . $link['married'];
                }
                $current[] = $label;
            }
        }

        if ($current !== []) {
            $lines[] = "\nСупруг(и):\n• " . implode("\n• ", array_slice($current, 0, 8));
            if (count($current) > 8) {
                $lines[] = '… и ещё ' . (count($current) - 8);
            }
        }

        if ($former !== []) {
            $lines[] = "\nБывшие супруги:\n• " . implode("\n• ", array_slice($former, 0, 8));
            if (count($former) > 8) {
                $lines[] = '… и ещё ' . (count($former) - 8);
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '📊 Моё дерево', 'callback_data' => 'me_tree'],
                    ['text' => '🔗 Как мы связаны', 'callback_data' => 'related_me'],
                ],
                [
                    ['text' => '🔁 Это не я', 'callback_data' => 'unlink'],
                    ['text' => '🏠 Меню', 'callback_data' => 'menu'],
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
        $text = (string) ($result['text'] ?? 'Не получилось определить родство.');
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔗 Другая связь', 'callback_data' => 'related'],
                    ['text' => '🔍 Поиск', 'callback_data' => 'find'],
                ],
                [['text' => '✖️ Закрыть', 'callback_data' => 'cancel']],
            ],
        ];

        if (($result['drawable'] ?? false) !== true) {
            $this->editOrSend($chatId, $messageId, $text, $keyboard);

            return;
        }

        $statusId = $this->editOrSend($chatId, $messageId, '⏳ Рисую схему родства…', ['inline_keyboard' => []]);
        $this->api->sendChatAction($chatId, 'upload_document');

        try {
            $file = (new RelationRenderer())->render($result);
        } catch (Throwable $ex) {
            $this->module->logError('kinship-render', $ex);
            $this->editOrSend($chatId, $statusId, $text, $keyboard);

            return;
        }

        $caption       = $text;
        $messageForDoc = $statusId;

        if (mb_strlen($caption) > 1000) {
            $this->editOrSend($chatId, $statusId, $text, $keyboard);
            $caption       = 'Схема родства';
            $messageForDoc = null;
        }

        try {
            $send = $this->api->sendDocument($chatId, $file['path'], 'relation.png', $caption, $keyboard);

            if (($send['ok'] ?? false) !== true) {
                $this->editOrSend(
                    $chatId,
                    $messageForDoc ?? $statusId,
                    $text . "\n\n⚠️ Картинку отправить не удалось.",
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

        if ($chatId === 0) {
            return;
        }

        if (!$this->settings->isAllowed($chatId)) {
            if ($callbackId !== '') {
                $this->api->answerCallbackQuery($callbackId, 'Доступ закрыт');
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

        if ($data === 'cancel') {
            $this->settings->clearChatState($chatId);
            $this->sendMenu($chatId, $messageId, 'Действие отменено.');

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
                $meData = ['xref' => $me->xref(), 'label' => PersonInfo::label($me)];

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
                $this->api->sendMessage($chatId, 'Сначала привяжите себя: /me, затем выберите себя в поиске.');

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
                'related_a' => ['xref' => $person->xref(), 'label' => PersonInfo::label($person)],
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
                'label'      => PersonInfo::label($person),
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
            $this->showMeCard($chatId, $fromId, $messageId, 'Запомнил: ' . (string) ($state['label'] ?? ''));

            return;
        }

        $state = $this->settings->chatState($chatId);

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
                    'Этот список устарел — поищите заново.',
                    ['inline_keyboard' => [[['text' => '🔍 Найти персону', 'callback_data' => 'find']]]]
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

            if (!in_array($type, ['ancestors', 'descendants', 'hourglass'], true)
                || ($state['state'] ?? '') !== 'await_type') {
                $this->settings->clearChatState($chatId);
                $this->sendMenu($chatId, $messageId);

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

        $this->api->sendMessage($chatId, 'Эта кнопка пока не подключена.');
    }
}
