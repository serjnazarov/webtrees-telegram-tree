<?php

declare(strict_types=1);

return [
    'Telegram Tree' => 'Telegram Tree',
    'Finds a person in the tree, draws a compact ancestors, descendants or hourglass chart and sends it to Telegram as a PNG file.' => 'Finds a person in the tree, draws a compact ancestors, descendants or hourglass chart and sends it to Telegram as a PNG file.',
    'Settings saved.' => 'Settings saved.',
    'Webhook installed.' => 'Webhook installed.',
    'Webhook removed.' => 'Webhook removed.',
    'Telegram error:' => 'Telegram error:',
    'Configuration ID not provided' => 'Configuration ID not provided',
    'Save the bot token first.' => 'Save the bot token first.',
    'Poller restarted.' => 'Poller restarted.',
    'Poller stopped.' => 'Poller stopped.',
    'PHP version' => 'PHP version',
    'installed' => 'installed',
    'missing' => 'missing',
    'supported' => 'supported',
    'not supported' => 'not supported',
    'Font DejaVu Sans' => 'Font DejaVu Sans',
    'not found' => 'not found',
    'bundled' => 'bundled',
    'available' => 'available',
    'disabled' => 'disabled',
    'Temp directory' => 'Temp directory',
    'not writable' => 'not writable',
    ' · без пола {n}' => ' · unknown sex: {n}',
    ' и ' => ' and ',
    ' — брак {date}' => ' — married {date}',
    ', развод {date}' => ', divorced {date}',
    '1. Подключение и дерево' => '1. Connection and tree',
    '2. Доставка сообщений и Cron' => '2. Message delivery and Cron',
    '3 колена' => '3 generations',
    '3. Дайджест дней рождения и годовщин' => '3. Birthday and anniversary digest',
    '30 дней' => '30 days',
    '4. Проверка окружения' => '4. Environment check',
    '5 колен' => '5 generations',
    '7 дней' => '7 days',
    'Cron Jobs → Add New Cron Job → «Every Minute», в Command вставьте wget-команду.' => 'Cron Jobs → Add New Cron Job → Common Settings “Every Minute”, paste the wget command into Command.',
    'Cron ещё не запускался.' => 'Cron has not run yet.',
    'Cron ещё не запускался: добавьте задачу раз в минуту в разделе 2 — иначе не будет дайджеста, а без вебхука/поллера и ответов.' => 'Cron has not run yet: add a once-a-minute task in section 2 — otherwise there will be no digest, and without a webhook/poller no replies either.',
    'Cron не запускался {minutes} мин — проверьте задачу в планировщике хостинга.' => 'Cron has not run for {minutes} min — check the task in your hosting scheduler.',
    'Cron работает: последний запуск {minutes} мин назад.' => 'Cron works: last run {minutes} min ago.',
    'Cron-опрос (для шаред-хостинга)' => 'Cron polling (for shared hosting)',
    'Cron: последний запуск {time} ({minutes} мин назад) · транспорт: {transport} · дайджест: {digest}.' => 'Cron: last run {time} ({minutes} min ago) · transport: {transport} · digest: {digest}.',
    'Telegram не принял файл: {error}' => 'Telegram rejected the file: {error}',
    'cron-опрос {data}' => 'cron polling {data}',
    '{a} для {b} — {term}.' => '{a} is {term} of {b}.',
    '{a} и {b} — бывшие супруги (развод {date}).' => '{a} and {b} are former spouses (divorced {date}).',
    '{a} и {b} — супруги.' => '{a} and {b} are spouses.',
    '{a} из {b} персон с датой рождения' => '{a} of {b} people have a birth date',
    '{b} для {a} — {term}.' => '{b} is {term} of {a}.',
    '{minutes} мин назад' => '{minutes} min ago',
    '{n} колен' => '{n} generations',
    '{years} {word} со дня рождения' => '{years} {word} since birth',
    '«Инструменты» → «Планировщик задач» → «Создать» → периодичность «каждую минуту».' => 'Tools → Task scheduler → Create → period “every minute”.',
    'А ещё — дни рождения и годовщины, родство двоих, вашу личную карточку и статистику дерева.

' => 'Also birthdays and anniversaries, relationship between two people, your personal card and tree statistics.

',
    'Авто (по языку Telegram)' => 'Auto (Telegram language)',
    'Авто (рекомендуется)' => 'Auto (recommended)',
    'Авто: вебхук, если установлен; иначе фоновый процесс при разрешённом exec(); иначе Cron-опрос. Cron-опрос — универсальный вариант для шаред-хостинга. Вебхук — если Telegram достукивается до сайта.' => 'Auto: webhook if installed; otherwise background process when exec() is allowed; otherwise Cron polling. Cron polling is the universal option for shared hosting. Webhook works when Telegram can reach your site.',
    'Администрирование → Модули → «{module}» (Telegram Tree) → поле «Разрешённые chat_id», затем сохраните настройки.' => 'Administration → Modules → “{module}” (Telegram Tree) → “Allowed chat_ids” field, then save the settings.',
    'Адрес для Telegram:' => 'Telegram webhook URL:',
    'Адрес один на всё: забирает новые сообщения из Telegram (если не используется вебхук/демон) и раз в день запускает дайджест. Ключ в адресе секретный, никому его не показывайте.' => 'One URL does everything: it fetches new Telegram updates (unless webhook/daemon is used) and runs the daily digest. The key in the URL is secret — do not share it.',
    'Белый список chat_id пуст — бот никого не пустит. Добавьте свой chat_id в разделе 1.' => 'The chat_id allow-list is empty — nobody can use the bot. Add your chat_id in section 1.',
    'Бот подключён к Telegram: @{username}.' => 'Bot connected to Telegram: @{username}.',
    'Бот: Telegram не отвечает ({error}) — проверьте токен и доступ в интернет.' => 'Bot: Telegram is not responding ({error}) — check the token and internet access.',
    'Бот: не удалось проверить связь с Telegram.' => 'Bot: could not check the connection to Telegram.',
    'Бот: токен не указан — вставьте токен в разделе 1.' => 'Bot: token is not set — enter the token in section 1.',
    'Братья и сёстры' => 'Siblings',
    'Бывшие супруги:' => 'Former spouses:',
    'В Telegram откройте @BotFather, отправьте /newbot (или /token) и скопируйте токен.' => 'In Telegram open @BotFather, send /newbot (or /token) and copy the token.',
    'В режиме «Авто» язык берётся из language_code пользователя Telegram; текст админки берётся из языка webtrees.' => 'In Auto mode the language comes from the Telegram user language_code; admin text uses the webtrees language.',
    'Ваш chat_id: ' => 'Your chat_id: ',
    'Введите фамилию (можно часть) или фамилию и имя.' => 'Enter a surname (part is fine) or surname and given name.',
    'Вебхук' => 'Webhook',
    'Вебхук (продвинутый вариант)' => 'Webhook (advanced)',
    'Вебхук снят.' => 'Webhook removed.',
    'Вебхук установлен.' => 'Webhook installed.',
    'Вебхук: нет' => 'Webhook: no',
    'Вебхук: установлен' => 'Webhook: installed',
    'Версия PHP' => 'PHP version',
    'Включить его можно в админке webtrees: Администрирование → Модули → Telegram Tree → раздел «3. Дайджест дней рождения и годовщин» — выбрать частоту (ежедневно или раз в неделю), время и сохранить настройки.' => 'Enable it in webtrees admin: Administration → Modules → Telegram Tree → section “3. Birthday and anniversary digest” — choose frequency (daily or weekly), time and save.',
    'Вопросы и проблемы' => 'Questions and issues',
    'Вопросы и проблемы — Сергей Назаров: @serjnazarov' => 'Questions and issues — Sergey Nazarov: @serjnazarov',
    'Воскресенье' => 'Sunday',
    'Временная папка' => 'Temp directory',
    'Время (по часовому поясу сайта)' => 'Time (site timezone)',
    'Вставьте токен в раздел 1 и сохраните.' => 'Paste the token into section 1 and save.',
    'Всё, что есть (до {n} колен)' => 'Everything (up to {n} generations)',
    'Вторник' => 'Tuesday',
    'Второй человек: введите фамилию (можно часть) или фамилию и имя.' => 'Second person: enter a surname (part is fine) or surname and given name.',
    'Второй человек: введите фамилию (можно часть).' => 'Second person: enter a surname (part is fine).',
    'Выберите дерево, режим приватности и язык и сохраните настройки.' => 'Choose the tree, privacy mode and language and save.',
    'Выключена' => 'Off',
    'ГОДЫ РОЖДЕНИЯ' => 'BIRTH YEARS',
    'Где это в панели хостинга' => 'Where to find it in hosting panels',
    'Глубина по умолчанию' => 'Default depth',
    'ДОЛГОЖИТЕЛЬ' => 'LONGEST LIVED',
    'Дайджест включён: {when}, горизонт {days} дн. Сейчас по времени расписания: {now}.' => 'Digest is enabled: {when}, horizon {days} days. Current schedule time: {now}.',
    'Дайджест выключен (это необязательно). Включить можно в разделе 3.' => 'Digest is off (optional). Enable it in section 3.',
    'Дайджест выключен — включите его в разделе «3. Дайджест дней рождения и годовщин» и сохраните настройки.' => 'Digest is off — enable it in section “3. Birthday and anniversary digest” and save.',
    'Дайджест выключен — выберите «Ежедневно» или «Раз в неделю» и сохраните настройки.' => 'Digest is off — choose “Daily” or “Weekly” and save the settings.',
    'Дайджест отправлен: сообщений {sent}, событий {events}.' => 'Digest sent: messages {sent}, events {events}.',
    'Дайджест уходит в разрешённые chat_id по Cron-задаче из раздела 2: ежедневно — в выбранное время, еженедельно — в выбранный день и время, за указанное число дней. Если событий нет — сообщение не отправляется. Ответ бота /today показывает то же самое по запросу.' => 'The digest goes to allowed chat_ids via the Cron task from section 2: daily at the chosen time, weekly on the chosen weekday and time, for the configured number of days. If there are no events, no message is sent. The /today command shows the same on demand.',
    'Дайджест: {when}' => 'Digest: {when}',
    'Дайджест: выключен' => 'Digest: off',
    'Дайджест: на выбранный период событий нет — сообщение не отправлялось.' => 'Digest: no events in the selected period — nothing was sent.',
    'Дайджест: события есть ({events}), но отправить не удалось — проверьте токен и разрешённые chat_id.' => 'Digest: there are events ({events}), but sending failed — check the token and allowed chat_ids.',
    'Даты: {dates}' => 'Dates: {dates}',
    'Действие отменено.' => 'Action cancelled.',
    'День недели (для еженедельной)' => 'Weekday (for weekly)',
    'Дерево' => 'Tree',
    'Дерево «{title}» в цифрах' => 'Tree “{title}” in numbers',
    'Дерево в Telegram' => 'Telegram Tree',
    'Дерево не найдено. Проверьте настройки модуля.' => 'Tree not found. Check the module settings.',
    'Дерево не найдено. Проверьте настройку «Дерево» в админке модуля.' => 'Tree not found. Check the “Tree” setting in the module admin page.',
    'Дети' => 'Children',
    'Дни рождения, свадьбы и даты' => 'Birthdays, weddings and dates',
    'Добавьте в планировщик хостинга (Cron) одну задачу раз в минуту. Нужна одна из двух команд (обе вставлять не надо):' => 'Add one once-a-minute task in your hosting scheduler (Cron). Use one of the two commands (do not add both):',
    'Доставка: {mode}' => 'Delivery: {mode}',
    'Доступ закрыт' => 'Access denied',
    'Доступ к этому боту закрыт.

' => 'Access to this bot is denied.

',
    'Доступ разрешён для chat_id: {n}.' => 'Access allowed for {n} chat_id(s).',
    'Доступна новая версия модуля: {latest} (у вас {current}).' => 'A new module version is available: {latest} (you have {current}).',
    'Другая панель: ищите «Cron», «Планировщик задач» или «Scheduled Tasks» и добавьте запуск раз в минуту.' => 'Other panel: look for “Cron”, “Scheduler” or “Scheduled Tasks” and add a once-a-minute run.',
    'Ежедневно' => 'Daily',
    'Если после установки бот молчит, а тут «Connection timed out» — Telegram не может достучаться до сайта (частая история на российских хостингах). Снимите вебхук и используйте Cron-опрос.' => 'If the bot is silent after setup and you see “Connection timed out” here, Telegram cannot reach your site (common with some Russian hosts). Remove the webhook and use Cron polling.',
    'Если хостинг запрещает exec() — используйте Cron-опрос (см. выше).' => 'If the host disables exec(), use Cron polling (see above).',
    'ЖИВЫХ / УМЕРШИХ' => 'LIVING / DECEASED',
    'За сколько дней показывать' => 'Days to show ahead',
    'Завтра, {date}' => 'Tomorrow, {date}',
    'Запасной вариант — curl (если на хостинге нет wget)' => 'Fallback — curl (if wget is unavailable)',
    'Запомнил: {name}' => 'Saved: {name}',
    'Из какого дерева искать персон и строить схему. Обычно оно одно.' => 'Which tree to search and draw charts from. Usually there is only one.',
    'Как бот получает сообщения' => 'How the bot receives messages',
    'Как связаны два человека' => 'How two people are related',
    'Как узнать свой chat_id:' => 'How to find your chat_id:',
    'Картинки: всё готово (PHP {php}, GD, FreeType, шрифт DejaVu).' => 'Images: everything is ready (PHP {php}, GD, FreeType, DejaVu font).',
    'Картинки: не хватает — {labels}. Подробности в разделе 4.' => 'Images: missing — {labels}. Details in section 4.',
    'Кнопка присылает дайджест вне расписания и не сдвигает ежедневный/еженедельный guard. Несохранённые настройки формы перед отправкой сохраняются.' => 'This button sends the digest outside the schedule and does not move the daily/weekly guard. Unsaved form settings are saved before sending.',
    'Кровного родства нет. {name_a} — супруг(а) {spouse}, который приходится вам ({name_b}) как {term}.' => 'No blood relation. {name_a} is the spouse of {spouse}, who is your relation to {name_b}: {term}.',
    'Кровного родства нет. {name_b} — супруг(а) {spouse}, который приходится вам как {term}.' => 'No blood relation. {name_b} is the spouse of {spouse}, who is your {term}.',
    'Кто из них?' => 'Who is it?',
    'МЕСТА РОЖДЕНИЯ' => 'BIRTHPLACES',
    'Максимум пикселей по стороне' => 'Max pixels per side',
    'Меню бота' => 'Bot menu',
    'Меню команд в Telegram обновлено.' => 'Telegram command menu updated.',
    'Меню команд в Telegram обновляется автоматически при сохранении настроек; команды регистрируются на английском и русском.' => 'The Telegram command menu is updated automatically on save; commands are registered in English and Russian.',
    'На ближайшие {n} дней дней рождения, свадеб и памятных дат нет.' => 'No birthdays, weddings or memorial dates in the next {n} days.',
    'На ближайшие {n} дней событий для дайджеста нет.' => 'No digest events in the next {n} days.',
    'На сегодня дней рождения, свадеб и памятных дат нет.' => 'No birthdays, weddings or memorial dates today.',
    'На сегодня событий для дайджеста нет.' => 'No digest events today.',
    'Найдите себя в дереве: введите фамилию (можно часть) или фамилию и имя.' => 'Find yourself in the tree: enter a surname (part is fine) or surname and given name.',
    'Найти персону и построить дерево' => 'Find a person and build a tree',
    'Напишите боту /start. Должно прийти меню.' => 'Send /start to the bot. The menu should appear.',
    'Напишите боту любое сообщение в личном чате: он ответит «Доступ закрыт» и пришлёт кнопку «Скопировать ID». Вставьте id в «Разрешённые chat_id», сохраните.' => 'Send any message to the bot in a private chat: it replies “Access denied” with a “Copy ID” button. Paste the id into “Allowed chat_ids” and save.',
    'Настройка с нуля' => 'Setup from scratch',
    'Настройки сохранены.' => 'Settings saved.',
    'Находит персону в дереве, рисует компактную схему предков, потомков или песочные часы и присылает её в Telegram файлом PNG.' => 'Finds a person in the tree, draws a compact ancestors, descendants or hourglass chart and sends it to Telegram as a PNG file.',
    'Нашёл {total}. Показываю первые {shown} — если нужного нет, уточните запрос.' => 'Found {total}. Showing the first {shown} — refine the query if the right person is not listed.',
    'Нашёл: {total}.' => 'Found: {total}.',
    'Не могу построить схему: потеряна выбранная персона. Начните поиск заново.' => 'Cannot build the chart: the selected person is lost. Start a new search.',
    'Не нашёл одну из выбранных персон в дереве.' => 'Could not find one of the selected people in the tree.',
    'Не передан идентификатор настройки' => 'Configuration ID not provided',
    'Не получилось нарисовать схему. Попробуйте другой тип или глубину.' => 'Could not draw the chart. Try another chart type or depth.',
    'Не получилось определить родство.' => 'Could not determine the relationship.',
    'Не получилось посчитать статистику.' => 'Could not calculate statistics.',
    'Не удалось обновить меню команд в Telegram.' => 'Could not update the Telegram command menu.',
    'Не удалось получить состояние: {error}' => 'Could not fetch status: {error}',
    'Не удалось сохранить PNG.' => 'Could not save PNG.',
    'Нет данных для схемы родства.' => 'No data for the relationship chart.',
    'Нет данных для схемы.' => 'No data for the chart.',
    'Никого не нашёл по запросу «{query}».' => 'Nobody found for query “{query}”.',
    'Нужен, только если хостинг не пускает исходящие запросы к api.telegram.org.' => 'Only needed if your host blocks outgoing requests to api.telegram.org.',
    'Обновить меню команд в Telegram' => 'Update Telegram command menu',
    'Общего предка в данных не нашлось — возможно, один из них приёмный или ветви не соединены в дереве.' => 'No common ancestor found in the data — one of them may be adopted or the branches are not connected.',
    'Общего предка не нашёл: родство дальше 12 колен или дерево очень большое.' => 'Common ancestor not found: relationship is more than 12 generations away or the tree is very large.',
    'Общий предок: {label}.' => 'Common ancestor: {label}.',
    'Обязательно: добавьте Cron-задачу из раздела 2 (раз в минуту). Нажмите «Проверить Cron сейчас» — должно стать зелёным.' => 'Required: add the Cron task from section 2 (every minute). Press “Check Cron now” — it should turn green.',
    'Одна из персон скрыта настройками приватности.' => 'One of the people is hidden by privacy settings.',
    'Основная команда — wget:' => 'Primary command — wget:',
    'Остановить поллер' => 'Stop poller',
    'Отдельный процесс на сайте, опрашивает Telegram через getUpdates. Вебхук у бота должен быть снят, иначе 409 Conflict. Лог:' => 'A separate process on the site polls Telegram via getUpdates. The bot webhook must be removed, otherwise 409 Conflict. Log:',
    'Отменить действие' => 'Cancel action',
    'Отправить дайджест сейчас' => 'Send digest now',
    'Ошибка Telegram:' => 'Telegram error:',
    'ПЕРСОН' => 'PEOPLE',
    'ПОЛНОТА ДАННЫХ' => 'DATA COMPLETENESS',
    'Первый человек: введите фамилию (можно часть) или фамилию и имя.' => 'First person: enter a surname (part is fine) or surname and given name.',
    'Первый: {label}' => 'First: {label}',
    'Перезапустить поллер' => 'Restart poller',
    'По желанию включите дайджест в разделе 3.' => 'Optionally enable the digest in section 3.',
    'По умолчанию (день: 1, неделя: 7)' => 'Default (daily: 1, weekly: 7)',
    'Пока диалог всегда предлагает выбор: 3 / 5 / всё.' => 'The dialog currently always offers 3 / 5 / all.',
    'Пока не добавлена задача в планировщике хостинга, бот не сможет получать сообщения (если не установлен вебхук или не включён фоновый процесс) и не будет присылать дайджест.' => 'Until the hosting scheduler task is added, the bot cannot receive messages (unless a webhook is installed or the background process is enabled) and cannot send the digest.',
    'Показывать всех' => 'Show everyone',
    'Показывать всех (как администратор)' => 'Show everyone (as administrator)',
    'Показывать дни памяти (годовщины смерти)' => 'Show memorial dates (death anniversaries)',
    'Поллер остановлен.' => 'Poller stopped.',
    'Поллер перезапущен.' => 'Poller restarted.',
    'Поллер: запущен' => 'Poller: running',
    'Поллер: нет' => 'Poller: no',
    'Понедельник' => 'Monday',
    'Попробуйте фамилию целиком или только часть: «Иван», «Иванов Иван».' => 'Try a full surname or just part of it: “Ivan”, “Ivanov Ivan”.',
    'Потерял первого человека — начнём заново.' => 'Lost the first person — starting over.',
    'Приватность' => 'Privacy',
    'Прислать дайджест' => 'Send digest',
    'Приём сообщений не работает: добавьте Cron-задачу в раздел 2 (или установите вебхук/запустите поллер).' => 'Message receiving does not work: add a Cron task in section 2 (or install a webhook / start the poller).',
    'Приём сообщений: выбран вебхук, но он не установлен — нажмите «Установить» в разделе 2.' => 'Message receiving: webhook is selected but not installed — press “Install” in section 2.',
    'Приём сообщений: выбран фоновый процесс, но поллер не запущен — нажмите «Перезапустить поллер» или включите Cron.' => 'Message receiving: background process is selected but the poller is not running — press “Restart poller” or enable Cron.',
    'Приём сообщений: работает через Cron-опрос (запуск {minutes} мин назад).' => 'Message receiving: working via Cron polling (last run {minutes} min ago).',
    'Приём сообщений: фоновый поллер запущен.' => 'Message receiving: background poller is running.',
    'Приём сообщений: через вебхук.' => 'Message receiving: webhook.',
    'Проверить Cron сейчас' => 'Check Cron now',
    'Прокси для запросов к Telegram (необязательно)' => 'Proxy for Telegram requests (optional)',
    'Прокси сохранён; чтобы удалить его, поставьте галочку ниже.' => 'Proxy is saved; tick the box below to remove it.',
    'Пятница' => 'Friday',
    'Раз в неделю' => 'Weekly',
    'Размер картинки. 4000 хватает для телефона и печати на A4.' => 'Image size. 4000 is enough for phone viewing and A4 printing.',
    'Разница поколений: {n}.' => 'Generation difference: {n}.',
    'Разрешённые chat_id' => 'Allowed chat_ids',
    'Рассылка' => 'Digest',
    'Родители' => 'Parents',
    'Русский' => 'Russian',
    'СЕМЕЙ' => 'FAMILIES',
    'СРЕДНЯЯ ЖИЗНЬ' => 'AVERAGE LIFESPAN',
    'Сегодня' => 'Today',
    'Сегодня, {date}' => 'Today, {date}',
    'Сейчас: {n} дн.' => 'Current: {n} days.',
    'Семейное дерево «{title}».' => 'Family tree “{title}”.',
    'Семейное дерево.' => 'Family tree.',
    'Сергей Назаров, Telegram:' => 'Sergey Nazarov, Telegram:',
    'Скачать обновление' => 'Download update',
    'Скопируйте его кнопкой ниже и вставьте в админке webtrees: ' => 'Copy it with the button below and paste it into webtrees admin: ',
    'Скрыто' => 'Hidden',
    'Сначала привяжите себя: /me, затем выберите себя в поиске.' => 'Link yourself first: /me, then pick yourself in the search results.',
    'Сначала сохраните токен бота.' => 'Save the bot token first.',
    'Снять' => 'Remove',
    'Создайте бота у @BotFather (/newbot или /token) и скопируйте токен вида 123456789:AA...' => 'Create a bot at @BotFather (/newbot or /token) and copy a token like 123456789:AA...',
    'Состояние поллера:' => 'Poller status:',
    'Состояние:' => 'Status:',
    'Сохранить настройки' => 'Save settings',
    'Среда' => 'Wednesday',
    'Статистика webtrees · срез на {date}' => 'webtrees statistics · snapshot {date}',
    'Статистика дерева' => 'Tree statistics',
    'Статистика дерева «{title}»' => 'Tree statistics “{title}”',
    'Строим {type} для: {label}

На сколько колен?' => 'Building {type} for: {label}

How many generations?',
    'Суббота' => 'Saturday',
    'Супруг(и):' => 'Spouse(s):',
    'Схема родства' => 'Relationship chart',
    'ТОП ФАМИЛИЙ' => 'TOP SURNAMES',
    'Тип: {type} · глубина: {depth} · персон: {count}' => 'Type: {type} · depth: {depth} · people: {count}',
    'Токен бота' => 'Bot token',
    'Токен сохранён ({n} симв.). Оставьте поле пустым — сохранённый токен не изменится.' => 'Token saved ({n} chars). Leave the field empty to keep the saved token.',
    'Токен хранится только в базе webtrees.' => 'The token is stored only in the webtrees database.',
    'Убрать сохранённый прокси' => 'Remove saved proxy',
    'Уважать приватность' => 'Respect privacy',
    'Уважать приватность webtrees (рекомендуется)' => 'Respect webtrees privacy (recommended)',
    'Умею находить человека в базе и присылать картинку с его предками или потомками.
' => 'I can find a person in the database and send a chart of their ancestors or descendants.
',
    'Установить / переустановить' => 'Install / reinstall',
    'Файл готов, но отправить его не удалось.' => 'The file is ready, but sending it failed.',
    'Фоновый поллер (если разрешён exec)' => 'Background poller (if exec is allowed)',
    'Фоновый процесс' => 'Background process',
    'Часовой пояс:' => 'Timezone:',
    'Через запятую. Пустой список = бот не отвечает никому. Бот работает только в личных чатах; группы, супергруппы и каналы игнорируются.' => 'Comma-separated. Empty list means nobody can use the bot. The bot works only in private chats; groups, supergroups and channels are ignored.',
    'Четверг' => 'Thursday',
    'Что построить?' => 'What to build?',
    'Что умеет бот' => 'What the bot can do',
    'Что это значит?' => 'What does this mean?',
    'Шрифт DejaVu Sans' => 'Font DejaVu Sans',
    'Эта кнопка пока не подключена.' => 'This button is not wired yet.',
    'Эта персона скрыта настройками приватности дерева.' => 'This person is hidden by the tree privacy settings.',
    'Это один и тот же человек: {name}.' => 'This is the same person: {name}.',
    'Этот список устарел — поищите заново.' => 'This list is outdated — search again.',
    'Я в дереве — моя карточка и родня' => 'Me in the tree — my card and relatives',
    'Язык бота' => 'Bot language',
    'бот читает дерево с правами администратора webtrees. Используйте только на закрытом семейном сайте, где доверяете всем разрешённым чатам.' => 'the bot reads the tree with webtrees administrator rights. Use only on a closed family site where you trust every allowed chat.',
    'ваша карточка в дереве (кнопка «Это я»)' => 'your card in the tree (“This is me” button)',
    'вебхук' => 'webhook',
    'воскресенье' => 'Sunday',
    'все (до {n} колен)' => 'all (up to {n} generations)',
    'встроенный' => 'bundled',
    'вторник' => 'Tuesday',
    'выключен' => 'off',
    'годовщина свадьбы' => 'wedding anniversary',
    'демон запущен' => 'daemon started',
    'демон работает' => 'daemon is running',
    'день памяти' => 'memorial date',
    'день рождения' => 'birthday',
    'дерево' => 'tree',
    'дн.' => 'days',
    'дни рождения, свадьбы и даты (сегодня / 7 / 30 дней)' => 'birthdays, weddings and dates (today / 7 / 30 days)',
    'доля известных дат смерти: {pct}%' => 'known death dates: {pct}%',
    'доступен' => 'available',
    'ежедневно ' => 'daily ',
    'ежедневно в {time}' => 'daily at {time}',
    'еженедельно {weekday} ' => 'weekly {weekday} ',
    'еженедельно, {weekday}, {time}' => 'weekly, {weekday}, {time}',
    'ещё не время' => 'not due yet',
    'ждут доставки:' => 'pending delivery:',
    'занято (уже идёт опрос)' => 'busy (polling already running)',
    'запрещён' => 'disabled',
    'запущен' => 'running',
    'исполняется {years} {word}' => 'turns {years} {word} old',
    'как связаны два человека (текст + схема)' => 'how two people are related (text + chart)',
    'мать' => 'mother',
    'меню' => 'menu',
    'меню бота' => 'bot menu',
    'мужчин {m} · женщин {f}' => 'men {m} · women {f}',
    'напишите этому боту любое сообщение в личном чате — если вас нет в списке, он ответит «Доступ закрыт» и пришлёт кнопку «Скопировать ID». Вставьте id сюда и сохраните.' => 'send any message to the bot in a private chat — if you are not in the list it replies “Access denied” with a “Copy ID” button. Paste the id here and save.',
    'не запускался' => 'not run yet',
    'не запущен' => 'not running',
    'не найден' => 'not found',
    'не поддерживается' => 'not supported',
    'не указаны' => 'not specified',
    'не установлен' => 'not installed',
    'нет' => 'no',
    'нет данных о детях' => 'no children data',
    'нет записи' => 'not writable',
    'нет полных дат' => 'no complete dates',
    'нет токена' => 'no token',
    'нужен Cron' => 'Cron needed',
    'оставьте пустым, чтобы не менять' => 'leave empty to keep current',
    'пн' => 'Mo',
    'вт' => 'Tu',
    'ср' => 'We',
    'чт' => 'Th',
    'пт' => 'Fr',
    'сб' => 'Sa',
    'вс' => 'Su',
    'по {n} персонам с обеими датами' => 'across {n} people with both dates',
    'поддерживается' => 'supported',
    'поиск персоны и схема дерева' => 'person search and tree chart',
    'понедельник' => 'Monday',
    'последняя ошибка: {error} ({time})' => 'last error: {error} ({time})',
    'потомки' => 'descendants',
    'потомков' => 'descendants',
    'предки' => 'ancestors',
    'предки и потомки' => 'ancestors and descendants',
    'предков' => 'ancestors',
    'предков и потомков' => 'ancestors and descendants',
    'предупреждение' => 'warning',
    'прислать дайджест (если он включён)' => 'send the digest (if enabled)',
    'пятница' => 'Friday',
    'раздел «Планировщик» / «Cron» / «Задания» → добавить задание, период 1 минута, команда wget.' => 'Scheduler / Cron / Jobs section → add a task, period 1 minute, command wget.',
    'род. ' => 'b. ',
    'ум. ' => 'd. ',
    'с датой рождения: {n}' => 'with birth date: {n}',
    'самая большая — {n} детей' => 'largest — {n} children',
    'сейчас по нему:' => 'current time:',
    'скрытые для гостя живые персоны не попадают в поиск, дайджест, статистику и схемы (в схеме — «Скрыто»).' => 'living people hidden from guests are excluded from search, digest, statistics and charts (shown as “Hidden” in charts).',
    'со дня свадьбы' => 'since wedding',
    'со дня смерти' => 'since death',
    'событий нет' => 'no events',
    'среда' => 'Wednesday',
    'статистика дерева (текст + картинка)' => 'tree statistics (text + image)',
    'суббота' => 'Saturday',
    'тётя' => 'aunt',
    'отменить шаг' => 'cancel step',
    'отправлен ({data})' => 'sent ({data})',
    'ошибка' => 'error',
    'уже отправляли' => 'already sent',
    'установлен' => 'installed',
    'четверг' => 'Thursday',
    '• Годы рождения: {a}–{b}' => '• Birth years: {a}–{b}',
    '• Долгожитель: {name} — {years} лет' => '• Longest lived: {name} — {years} years',
    '• Живых: {a}, умерших: {b}' => '• Living: {a}, deceased: {b}',
    '• Места рождения: {list}' => '• Birthplaces: {list}',
    '• Персон: {n} (мужчин {m}, женщин {f})' => '• People: {n} (men {m}, women {f})',
    '• Семей: {n} (самая большая — {k} детей)' => '• Families: {n} (largest — {k} children)',
    '• Средняя жизнь: {years} лет (по {count} персонам)' => '• Average lifespan: {years} years (across {count} people)',
    '• Топ фамилий: {list}' => '• Top surnames: {list}',
    '… и ещё {n}' => '… and {n} more',
    '↩️ К результатам поиска' => '↩️ Back to results',
    '⏳ Предки и потомки' => '⏳ Ancestors and descendants',
    '⏳ Рисую схему родства…' => '⏳ Drawing the relationship chart…',
    '⏳ Строю схему…' => '⏳ Building the chart…',
    '⏳ Считаю статистику…' => '⏳ Calculating statistics…',
    '⚠️ Картинку отправить не удалось.' => '⚠️ Could not send the image.',
    '⚠️ Схема широкая — шрифт уменьшен, скачайте файл, откройте и приближайте.' => '⚠️ The chart is wide — the font is reduced; download the file, open it and zoom in.',
    '⚠️ Уперлись в лимит {n} персон' => '⚠️ Hit the limit of {n} people',
    '✖️ Закрыть' => '✖️ Close',
    '✖️ Отмена' => '✖️ Cancel',
    '⬅️ Назад' => '⬅️ Back',
    '⬆️ Предки' => '⬆️ Ancestors',
    '⬇️ Потомки' => '⬇️ Descendants',
    '🎂 Сегодня и даты' => '🎂 Today and dates',
    '🎂 События на ближайшие 30 дней' => '🎂 Events in the next 30 days',
    '🎂 События на ближайшие 7 дней' => '🎂 Events in the next 7 days',
    '🎂 События на ближайшие {n} дн.' => '🎂 Events in the next {n} days',
    '🎂 События на сегодня' => '🎂 Events today',
    '🏠 Меню' => '🏠 Menu',
    '👤 Вы в дереве: {name}' => '👤 You in the tree: {name}',
    '👤 Это я' => '👤 This is me',
    '👤 Я в дереве' => '👤 Me in the tree',
    '👤 Я — {name}' => '👤 Me — {name}',
    '📅 События на ближайшие {days} дн.

' => '📅 Events in the next {days} days

',
    '📅 События на сегодня

' => '📅 Events today

',
    '📊 Дерево «{title}» в цифрах' => '📊 Tree “{title}” in numbers',
    '📊 Моё дерево' => '📊 My tree',
    '📊 Статистика дерева' => '📊 Tree statistics',
    '📋 Скопировать ID' => '📋 Copy ID',
    '📨 Дайджест' => '📨 Digest',
    '📨 Дайджест сейчас выключен.
' => '📨 Digest is currently off.
',
    '🔁 Другая схема' => '🔁 Another chart',
    '🔁 Это не я' => '🔁 Not me',
    '🔍 Другой поиск' => '🔍 New search',
    '🔍 Найти персону' => '🔍 Find a person',
    '🔍 Новый поиск' => '🔍 New search',
    '🔍 Поиск' => '🔍 Search',
    '🔗 Другая связь' => '🔗 Another relation',
    '🔗 Как мы связаны' => '🔗 How are we related',
    'Подпись на картинках (водяной знак)' => 'Caption on images (watermark)',
    'например, nazarovfamily.ru' => 'e.g. nazarovfamily.ru',
    'Полупрозрачный текст в правом нижнем углу всех схем и статистики. Пусто — без подписи.' => 'Semi-transparent text in the bottom-right corner of all charts and statistics. Empty — no caption.',
    '👪 Потомки с супругами' => '👪 Descendants with spouses',
    '📅 Хронология жизни' => '📅 Life timeline',
    'потомков с супругами' => 'descendants with spouses',
    'потомки с супругами' => 'descendants with spouses',
    '⏳ Строю хронологию…' => '⏳ Building the timeline…',
    'Не могу построить хронологию: потеряна выбранная персона. Начните поиск заново.' => 'Cannot build the timeline: the selected person is lost. Start the search again.',
    'У этой персоны пока нет датированных событий для хронологии.' => 'This person has no dated events for a timeline yet.',
    'Для хронологии мало дат (нужно минимум два разных года). Вот что есть:' => 'Not enough dates for a timeline (at least two different years are needed). Here is what we have:',
    'Не получилось нарисовать хронологию. Попробуйте ещё раз или выберите другой тип схемы.' => 'Could not draw the timeline. Try again or choose another chart type.',
    'Тип: хронология жизни · событий: {count}' => 'Type: life timeline · events: {count}',
    '⚠️ Показаны не все события: ещё {n} не поместилось' => '⚠️ Not all events are shown: {n} more did not fit',
    '⚠️ Хронология широкая — шрифт уменьшен, скачайте файл, откройте и приближайте.' => '⚠️ The timeline is wide — the font is reduced; download the file, open it and zoom in.',
    'Хронология жизни · событий: {n}' => 'Life timeline · events: {n}',
    'показаны {a} из {b}' => 'showing {a} of {b}',
    'Рождение' => 'Birth',
    'Крещение' => 'Baptism',
    'Смерть' => 'Death',
    'Похороны' => 'Burial',
    'Брак: {name}' => 'Marriage: {name}',
    'Развод: {name}' => 'Divorce: {name}',
    'Рождение ребёнка: {name}' => 'Child born: {name}',
    'Брак' => 'Marriage',
    'Развод' => 'Divorce',
    'Показаны первые {a} из {b}.' => 'Showing the first {a} of {b}.',
    '📅 Хронология' => '📅 Timeline',
    '✅ С супругами' => '✅ With spouses',
    '➕ С супругами' => '➕ With spouses',
    '{type} с супругами' => '{type} with spouses',
    '❓ Помощь' => '❓ Help',
    '⬅️ К разделам помощи' => '⬅️ Back to help topics',
    '🔍 Поиск и схемы' => '🔍 Search and charts',
    '👪 Супруги на схемах' => '👪 Spouses on charts',
    '🎂 Даты и дайджест' => '🎂 Dates and digest',
    '🧭 Команды и кнопки' => '🧭 Commands and buttons',
    '🔒 Приватность и доступ' => '🔒 Privacy and access',
    '❓ Помощь

Справка по боту: выберите раздел.

Если что-то не получается — напишите Сергею Назарову: @serjnazarov' => '❓ Help

Bot guide: choose a section.

If something does not work, message Sergey Nazarov: @serjnazarov',
    '🔍 Поиск и схемы

1. Нажмите «Найти персону» или /find.
2. Напишите фамилию (можно часть) или фамилию и имя — покажу до 5 совпадений.
3. Выберите человека.
4. Выберите тип схемы: предки, потомки, предки и потомки или хронология жизни.
5. Для схем дерева выберите глубину: 3 колена, 5 колен или всё (до 12 колен).

Схема приходит PNG-файлом: её можно открыть и увеличить. Если персон больше 400 или схема широкая — напишу об этом в подписи.' => '🔍 Search and charts

1. Tap “Find a person” or send /find.
2. Type a surname (or part of it) or surname and given name — I will show up to 5 matches.
3. Choose a person.
4. Choose the chart type: ancestors, descendants, ancestors and descendants, or life timeline.
5. For tree charts choose the depth: 3 generations, 5 generations, or everything (up to 12 generations).

The chart arrives as a PNG file, so you can open and zoom it. If there are more than 400 people or the chart is wide, I will mention it in the caption.',
    '👪 Супруги на схемах

В «Потомках» и «Предках и потомках» на экране выбора глубины есть переключатель «С супругами».

Он добавляет на схему супруга (или супругу) рядом с потомками и с выбранным человеком: пары соединяются чертой брака, супруг выделен бежевым цветом. Нажимайте на переключатель, чтобы включить или выключить его перед выбором глубины.

У предков супруг — это второй родитель, он уже есть на схеме, поэтому для схемы предков переключателя нет.' => '👪 Spouses on charts

In “Descendants” and “Ancestors and descendants”, the depth screen has a “With spouses” toggle.

It adds a spouse next to descendants and next to the selected person: couples are joined by a marriage line and the spouse is highlighted in beige. Tap the toggle to switch it on or off before choosing the depth.

For ancestors the spouse is the other parent and is already shown on the chart, so the ancestors chart has no toggle.',
    '📅 Хронология жизни

Кнопка «Хронология» после выбора персоны — глубина не спрашивается.

На схеме — ось лет и события: рождение, крещение, брак, развод, рождения детей, смерть, похороны. В хронологию попадают сама персона и её ближайшая семья.

Показываю до 24 событий; если их больше — напишу в подписи, сколько не вошло. Если дат меньше двух разных лет — пришлю текстовый список событий.' => '📅 Life timeline

The “Timeline” button after choosing a person — no depth step.

The chart shows a year axis and events: birth, baptism, marriage, divorce, children births, death, burial. The timeline covers the person and their immediate family.

It shows up to 24 events; if there are more, the caption says how many did not fit. If there are fewer than two different years, I will send a text list of events.',
    '🔗 Как мы связаны

Нажмите «Как мы связаны» или /related и введите двух человек по очереди. Если вы уже представились боту через /me, второго можно выбрать кнопкой «👤 Это я».

Бот напишет, кем вы друг другу приходитесь, и пришлёт PNG-схему цепочки до общего предка.' => '🔗 How are we related

Tap “How are we related” or send /related and enter two people one by one. If you have already introduced yourself with /me, you can pick yourself with the “👤 This is me” button.

The bot will write how you are related and send a PNG chart of the chain up to the common ancestor.',
    '🎂 Даты и дайджест

/today или кнопка «Сегодня и даты» — дни рождения, свадьбы и дни памяти на сегодня, 7 или 30 дней.

Дайджест приходит сам по расписанию, если он включён в админке модуля. Команда /digest пришлёт его сейчас, если он включён; если выключен — подскажет, где включить.' => '🎂 Dates and digest

/today or the “Today and dates” button — birthdays, weddings and memorial dates for today, 7 or 30 days.

The digest arrives on schedule if it is enabled in the module settings. The /digest command sends it right now if enabled; otherwise it tells you where to turn it on.',
    '🧭 Команды и кнопки

/find — найти персону и построить схему
/related — как связаны два человека
/today — дни рождения, годовщины и дни памяти
/me — ваша карточка в дереве
/stats — статистика дерева
/digest — прислать дайджест сейчас
/menu — главное меню
/help — эта справка
/cancel — отменить текущий шаг

Диалог идёт в одном сообщении: кнопки меняют его на месте, «Назад» возвращает на шаг назад.' => '🧭 Commands and buttons

/find — find a person and build a chart
/related — how two people are related
/today — birthdays, anniversaries and memorial dates
/me — your card in the tree
/stats — tree statistics
/digest — send the digest now
/menu — main menu
/help — this help
/cancel — cancel the current step

The dialog lives in one message: buttons edit it in place, “Back” returns one step.',
    '🔒 Приватность и доступ

Бот работает только в личных чатах и отвечает только тем, чей chat_id вписан в белый список в админке модуля.

По умолчанию бот уважает настройки приватности webtrees: скрытые для гостя персоны не попадают в поиск, дайджест, статистику и схемы (в схеме — «Скрыто»). Режим «Показывать всех» — отдельная настройка для закрытых семейных сайтов.' => '🔒 Privacy and access

The bot works only in private chats and answers only to chat_ids listed in the module settings.

By default the bot respects webtrees privacy: people hidden from guests do not appear in search, digest, statistics or charts (a chart shows “Hidden”). “Show everyone” is a separate option for private family sites.',

];
