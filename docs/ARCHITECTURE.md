# Архитектура telegram-tree

Статус: соответствует коду 0.7.2 + невыпущенные изменения из CHANGELOG (`Unreleased`, 0.8.0).

## 1. Что делает модуль

Кастомный модуль webtrees 2.2 (`_telegram-tree_`, каталог `modules_v4/telegram-tree/`).
Читает дерево через API webtrees, ничего не пишет в GEDCOM, и отвечает в Telegram:
картинка дерева (предки / потомки / песочные часы / хронология жизни; у схем дерева — опция «с супругами»), `/today`, дайджест, `/related`,
`/me`, `/stats`.

Внешних зависимостей (Composer) нет. Картинки рисуются напрямую через GD + FreeType
(без SVG и Imagick).

## 2. Точки входа

| Файл / маршрут | Назначение |
|---|---|
| `module/module.php` | регистрация модуля в webtrees |
| `module/webhook.php` | HTTP-вебхук Telegram (отдельный файл, без CSRF-маршрута webtrees) |
| `module/poll.php` | CLI-поллер (фоновый процесс или one-shot из Cron) |
| `GET /index.php?route=/module/_telegram-tree_/Cron&key=...` | машинный cron-тик: дайджест + транспорт; `&restart=1` / `&stop=1` / `&ps=1` для поллера |
| `/index.php?route=/module/_telegram-tree_/Admin` | настройки модуля (только админ webtrees) |

`webhook.php` сам поднимает webtrees (`Webtrees::new()->bootstrap()`, `DB::connect()`,
`I18N::init()`), потому что `CheckCsrf` не пропускает POST от Telegram через
`index.php`. `poll.php` делает то же самое для CLI/Cron.

## 3. Классы

- `TelegramTree` — модуль: настройки, маршрут `Cron`, страница `Admin`, диагностика,
  статусы, вебхук/поллер, проверка обновлений (`customModuleLatestVersionUrl()`).
- `Http\WebhookHandler` — весь диалог бота: команды, callback-кнопки, состояние,
  выбор языка, поиск, рендер, отправка. Работает только в личных чатах
  (`chat.type === 'private'`); группы, супергруппы и каналы игнорируются.
- `Services\Settings` — чтение/запись настроек в `wt_module_setting` (`module_name =
  '_telegram-tree_'`), `save()` с валидацией и побочными эффектами (смена токена
  сбрасывает `last_update_id` и флаг вебхука; любая смена настроек сбрасывает кэш
  статистики).
- `Services\PersonSearch` — поиск по `wt_individuals` (лимит `MAX_SCAN`), нормализация,
  скоринг, бонус по полной фамилии, фильтр `Visibility`.
- `Services\ChartData::build($tree, $xref, $type, $depth, $withSpouses = false)` —
  сбор предков/потомков/песочных часов; лимит `MAX_PEOPLE = 400`,
  `MAX_ALL_DEPTH = 12`; скрытые персоны — «Скрыто»/«Hidden». При `withSpouses=true`
  для схем «потомки» и «песочные часы» добавляет `spouses` (xref человека → xref
  супруга) только к корню и потомкам (строки 0 и ниже; у предков супруг — второй
  родитель и уже нарисован парой): один супруг на персону, выбор — семья с
  наибольшим числом видимых детей → неразведённый брак → ранняя дата брака →
  порядок GEDCOM; скрытые супруги/семьи пропускаются, супруг, уже входящий в схему,
  второй раз не рисуется; `MAX_PEOPLE` считает и супругов.
- `Services\TimelineData` — события хронологии персоны и её семей (рождение,
  крещение, смерть, похороны; брак, развод, рождения детей) по конкретным тегам
  (`BIRT`, `CHR/BAPM`, `DEAT`, `BURI/CREM`, `MARR`, `DIVORCE_EVENTS`), а не через
  `getBirthDate()`/`getDeathDate()`, которые включают крещение и похороны; до 24
  событий (`MAX_EVENTS`), приоритет отбора — собственные события и браки, затем
  дети; частичные даты и квалификаторы (`ABT` → `~`, `BEF` → `<`, `AFT` → `>`)
  сохраняются.
- `Services\Kinship` — общий предок, расстояния, термины родства (RU/EN), свойство;
  `Services\Marriage` — даты брака/развода.
- `Services\FamilyInfo` — родители, дети, братья/сёстры, супруги и бывшие супруги.
- `Services\Events` — события на отрезке дат (дни рождения, свадьбы, дни памяти),
  форматирование `/today` и дайджеста на русском/английском.
- `Services\Stats` — агрегаты дерева; `Services\Visibility` — проверка приватности
  (`canShow()`), режимы `respect` (по умолчанию) и `all` (явная опция).
- `Services\CronRunner` — один cron-тик: дайджест по расписанию + транспорт
  (`cron` = one-shot `getUpdates`, `daemon`/`auto` = сторож поллера, `webhook` = ничего).
- `Services\SitePaths` — lock/log/stop-файлы в `/tmp` с хэшем пути сайта (тест и прод
  не пересекаются).
- `Services\TelegramApi` — обёртка Bot API (токен вырезается из ошибок/логов):
  `sendMessage`, `editMessageText`, `deleteMessage`, `sendDocument`,
  `sendChatAction`, `answerCallbackQuery`, `getUpdates`, `setWebhook`,
  `deleteWebhook`, `getWebhookInfo`, `getMe`, `setMyCommands($commands, $languageCode)`.
- `Services\Lang` — каталоги `resources/langs/en.php` и `ru.php`; русские строки —
  ключи, `en.php` содержит английские переводы, `ru.php` — русские (плюс переводы
  ключей webtrees I18N). Выбор языка бота: настройка `language` (`auto|ru|en`);
  в `auto` — по `from.language_code` Telegram, запоминается в `lang_<chat_id>` для
  дайджеста.
- `Render\TreeRenderer`, `Render\RelationRenderer`, `Render\StatsRenderer`,
  `Render\TimelineRenderer`, `Render\GdCanvas` — рисование фигур и текста напрямую
  через GD + FreeType;
  `Services\FontLocator` ищет `DejaVuSans.ttf` в системных путях, затем в
  `module/fonts/DejaVuSans.ttf`.
- `Services\Events`, `StatsRenderer`, `Kinship`, `PersonInfo`, `FamilyInfo`, `ChartData`
  принимают язык (RU/EN).

## 4. Состояние и настройки

Всё в `wt_module_setting`, отдельной таблицы нет:

- подключение и доступ: `bot_token`, `allowed_chat_ids`, `proxy`, `tree_id`,
  `max_pixels`, `default_depth`, `privacy_mode`, `language`, `watermark_text`
  (подпись-водяной знак на картинках, до 80 символов, пусто = выключено);
- доставка: `delivery_mode` (`auto|cron|daemon|webhook`), `webhook_secret`,
  `webhook_installed`, `last_update_id`, `cron_key`, `cron_last_at`,
  `cron_last_result`;
- дайджест: `digest_frequency` (`off|daily|weekly`), `digest_time`,
  `digest_weekday`, `digest_days`, `digest_include_death`, `digest_last_key`;
- диалог: `state_<chat_id>` (`state`, `message_id`, `flow`, `related_a`,
  `candidates`, `total`, `person`, `label`, `type`, `depth`, `updated_at`);
  привязка `/me` — `user_<tg_user_id>`; язык чата — `lang_<chat_id>`;
- кэш статистики — `stats_cache` (час).

## 5. Два способа получать сообщения

- **Вебхук** — Telegram POST на `modules_v4/telegram-tree/webhook.php`;
  `setWebhook` с `secret_token`, заголовок `X-Telegram-Bot-Api-Secret-Token`.
  На части хостингов входящие вебхуки не доходят — тогда Cron-опрос.
- **Поллинг** — исходящие `getUpdates`:
  - `delivery_mode=cron`: Cron-URL раз в минуту делает one-shot опрос (длинный
    поллинг до 25 с, но не дольше `max_execution_time - 8`);
  - `delivery_mode=daemon`: `poll.php` в фоне через `exec()`/`nohup`,
    один экземпляр на сайт (`flock`), кнопки перезапуска/остановки в админке;
  - `delivery_mode=auto`: вебхук → фоновый поллер при `exec()` → Cron-опрос.
  Один бот может иметь только один источник `getUpdates`/вебхук.

## 6. Диалог бота

- Команды: `/find` (`/tree`), `/today`, `/related`, `/me`, `/stats`, `/digest`,
  `/menu`, `/cancel`, `/help`.
- Диалог живёт в одном сообщении (`editMessageText`); после текстового поиска
  результаты приходят новым сообщением внизу. Готовый документ уходит с кнопками
  прямо на файле.
- Callback-кнопки: `find`, `pick:<i>`, `type:ancestors|descendants|hourglass|timeline`,
  `depth:3|5|all` (для `timeline` глубина не запрашивается, рендер сразу),
  `toggle:spouses` (переключатель «С супругами» на экране глубины для потомков и
  песочных часов; состояние `with_spouses` в чате), `help` и `help:<section>`
  (справка по разделам), `back:pick`, `back:type`, `today`, `today:1|7|30`, `digest`,
  `related`, `relself`, `me`, `me_tree`, `related_me`, `link_me`, `unlink`,
  `menu`, `cancel`.
- Отказ в доступе: `chat_id` + кнопка `copy_text` «Скопировать ID» / «Copy ID» +
  путь в админке.
- В группах/супергруппах/каналах сообщения и callback-кнопки игнорируются.

## 7. Рендер

- `ChartData` собирает граф; `TreeRenderer` рисует предков «парой над ребёнком»
  с укладкой по контурам, потомков лесенкой, песочные часы — две половины.
  Бокс 210×78 логических px. В режиме пар слот шире (человек + супруг через
  `PAIR_GAP`, супруг справа, черта брака на середине высоты). Масштаб —
  `min(2.0, (maxPixels-4)/max(w,h), sqrt(8_000_000/(w*h)))`; итоговый холст
  жёстко ограничен `maxPixels` по стороне и 8 МП площади (≈32 МБ GD), нижней
  границы масштаба нет.
- `TimelineRenderer` — ось лет с адаптивным шагом засечек (1/2/5/10/25/50/100…),
  подписи событий раскладываются жадным алгоритмом по дорожкам над/под осью
  (до 10 проб, затем новая дорожка), выноски рисуются под боксами, точки —
  поверх оси; ширина 1600 логических px, высота считается по числу дорожек.
- `RelationRenderer` — схема родства: общий предок сверху, две ветви до A и B
  (включая промежуточных предков), бокс 230×78, ФИО до 3 строк.
- `StatsRenderer` — инфографика 1400×900, 9 плиток.
- Шрифт DejaVu Sans; путь — только через `FontLocator`. Фигуры и текст рисуются
  через `GdCanvas` (`imagecreatetruecolor` + `imagettftext`), жирный кегль
  берёт `DejaVuSans-Bold.ttf`, если он есть, иначе обычный шрифт. PNG отдаётся
  документом (не `sendPhoto`), чтобы Telegram не сжимал.
- `imagefilledpolygon()` получает плоский список координат (PHP 8.3 иначе
  трактует вложенные пары как две точки и заливка пропадает).
- Водяной знак: `GdCanvas::watermark($text)` — правый нижний угол, размер и
  отступы в пикселях итогового холста (`fontPx` 9–20, ширина не больше 45%
  холста, затем уменьшение кегля/обрезка с многоточием), альфа через
  `imagecolorallocatealpha`; передаётся во все рендеры параметром `$watermark`.
- `tests/run.php` — автономные проверки рендеров (PHP + GD, без webtrees).

## 8. Админка

- Один `<form>` с `hidden settings_form=1`; любая кнопка-действие сначала сохраняет
  форму (`saveAdminSettings`) — несохранённые правки не теряются.
- Бейджи Cron/доставка/вебхук/дайджест/поллер, блок «Что это значит?»,
  диагностика окружения (PHP, GD, FreeType, шрифт, exec, память, лимит времени,
  временная папка), уведомление о новой версии.
- `digest_send` при `digest_frequency=off` не отправляет и подсказывает включить;
  кнопка отключается JS и дублируется серверной проверкой.
- Язык админки — язык webtrees (`Lang::current()`); строки шаблона и статусов
  переведены через каталоги `resources/langs/`.
- Пустые поля токена и прокси при сохранении не затирают секреты (очистка прокси —
  галочкой `proxy_clear`).
- `setMyCommands` регистрирует меню команд дважды: английское по умолчанию и
  русское с `language_code=ru`.

## 9. Обновления

`TelegramTree::customModuleLatestVersionUrl()` возвращает raw-ссылку на файл
`VERSION` в ветке `main`. webtrees раз в сутки сравнивает его с
`customModuleVersion()` и показывает в панели управления уведомление о новой
версии; админка модуля также выводит ссылку на GitHub Releases. Автоматической
установки нет: пользователь заменяет папку модуля, настройки остаются в БД,
фоновый поллер перезапускается из админки.

## 10. Известные ограничения

- `PersonSearch` читает до `MAX_SCAN` персон в память — на деревьях в десятки
  тысяч персон поиск будет медленным (нужен SQL-поиск/кэш).
- `ChartData::collectAncestors()` использует первую `childFamilies()`
  (приёмные семьи не обходятся); при схлопывании родословной возможно
  наложение линий.
- Обработка `429 retry_after` от Telegram пока не реализована отдельно;
  картинка ограничена 400 персонами, `max_pixels` по стороне и 8 МП площади.
- Опция «С супругами»: на персону выводится один супруг (остальные браки и их
  дети остаются в дереве, но на этой схеме не подписываются); «Хронология» не
  показывает события дальше ближайшей семьи (родители, внуки, братья/сёстры не
  входят).
- `default_depth` сохраняется, но диалог всегда предлагает 3 / 5 / всё.
- Состояние диалога не имеет TTL (хранится в настройках модуля до перезаписи).
