# Telegram Tree — webtrees Telegram bot module

A webtrees 2.x custom module that turns a Telegram bot into a family-tree assistant:

- find a person and receive a compact PNG chart of their ancestors, descendants, hourglass tree or life timeline; tree charts can optionally include spouses;
- birthdays, wedding anniversaries and memorial dates (`/today`), plus a scheduled digest;
- how two people are related (`/related`) with a relationship chart;
- “me in the tree” card (`/me`), including current and former spouses;
- tree statistics (`/stats`) as text and a PNG infographic;
- works on ordinary shared hosting: one Cron URL handles incoming updates and the digest, no SSH or `exec()` required.

> Status: **0.7.2 — public beta**. The module is being prepared for a 1.0.0 release; see `CHANGELOG.md`.

## Requirements

- webtrees 2.2 (tested with 2.2.6; 2.1 support is planned to be verified before 1.0);
- PHP 8.1+ with `mbstring`, `xml` and GD with FreeType support (for PNG charts and `/stats`);
- a Telegram bot token from [@BotFather](https://t.me/BotFather);
- no Composer dependencies — the module folder is self-contained.

DejaVu Sans is bundled in `module/fonts/` with its license, so Cyrillic names render even when the host has no system DejaVu font.

## Installation

1. Copy the `module/` folder into your webtrees installation as `modules_v4/telegram-tree/` (the folder name and module key `_telegram-tree_` must stay the same).
2. In webtrees: **Administration → Modules → Telegram Tree** → enable the module and open its settings.
3. Enter the bot token, allowed `chat_id` list, select the tree, privacy mode and bot language, and save.
4. Send any message to the bot in a private chat: if your chat is not allowed yet, it replies with your `chat_id` and a **Copy ID** button. Paste it into “Allowed chat_ids” and save. The bot works only in private chats; groups, supergroups and channels are ignored.
5. Choose how the bot receives messages:
   - **Auto** — webhook if installed, otherwise background poller when `exec()` is available, otherwise Cron polling;
   - **Cron polling** — recommended for shared hosting: copy the Cron URL/command from the admin page and add **one** task every minute in the hosting panel;
   - **Webhook** — for hosts reachable by Telegram (HTTPS);
   - **Background process** — requires `exec()`.
6. Press **Check Cron now** in the admin page; the status badges should turn green.

The admin page contains a “What does this mean?” summary with plain-language checks for the bot connection, message transport, Cron, digest, image environment and access list.

## Bot commands

| Command | Purpose |
| --- | --- |
| `/find` | Find a person and build a tree chart |
| `/today` | Birthdays, weddings and memorial dates (today / 7 / 30 days) |
| `/related` | How two people are related (text + chart) |
| `/me` | Your card in the tree (link yourself with “This is me”) |
| `/stats` | Tree statistics (text + PNG) |
| `/digest` | Send the digest now (or explain how to enable it) |
| `/menu` | Main menu |
| `/cancel` | Cancel the current step |
| `/help` | What the bot can do |

## Language

- `auto` (default) — replies in Russian or English based on the Telegram `language_code` of the user;
- `ru` or `en` — force one language for the bot.
- The Telegram command menu is registered in English (default) and Russian (`language_code=ru`), and refreshed on settings save. The admin page uses the webtrees language.
- All bot commands, buttons, captions, digest messages, statistics, relationship terms and charts are localized.

## Privacy and access

- The bot only answers Telegram `chat_id`s from the allowed list (fail-closed).
- Private chats only: messages and callback buttons from groups, supergroups and channels are ignored.
- **Privacy mode**:
  - `respect` is the default and is recommended for public sites: hidden living people are filtered out (shown as “Hidden” / «Скрыто» where a chart needs them);
  - `all` is an explicit opt-in: the bot reads the tree with administrator rights — use only on closed family sites where every allowed chat is trusted.
- The module never writes to genealogy data; it only reads.

## Updates

- The module exposes `customModuleLatestVersionUrl()` pointing to the `VERSION` file in this repository; webtrees checks it once a day (cached for 24 hours) and shows an update notice in the control panel when a newer version exists.
- The admin page also shows a notice with a link to [GitHub Releases](https://github.com/serjnazarov/webtrees-telegram-tree/releases) when a newer version is available.
- There is no auto-installer: replace the `modules_v4/telegram-tree/` folder with the new `module/` contents. Settings (including the token, allow-list and dialog state) live in the webtrees database and are kept; restart the background poller from the admin page if you use one.

## Delivery notes

- One Telegram bot can have only one webhook or one `getUpdates` consumer. If another module already reads incoming updates for the same bot, only one of them will receive messages.
- Telegram webhooks may not reach some Russian shared hosts; Cron polling is the universal fallback.
- Keep the Cron key secret: it is part of the URL shown in the admin page.
- Before uninstalling the module, delete the webhook in the admin page (or call Telegram `deleteWebhook`), otherwise Telegram keeps trying to deliver updates to a missing endpoint.

## Development and support

- Architecture notes: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md)
- Contributing and release process: [`CONTRIBUTING.md`](CONTRIBUTING.md)
- User guide (Russian): [`docs/USER-GUIDE.md`](docs/USER-GUIDE.md), [`README.ru.md`](README.ru.md)
- Issues and questions: [GitHub Issues](https://github.com/serjnazarov/webtrees-telegram-tree/issues)

## License

GPL-3.0-or-later — see [`LICENSE`](LICENSE). The bundled DejaVu Sans font is distributed under its own license (see `module/fonts/LICENSE-DejaVu.txt`).
