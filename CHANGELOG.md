# Changelog

All notable changes to this module are documented in this file.

## Unreleased

## 0.8.0 — 2026-12-31

### Added

- Optional watermark (`watermark_text` setting in the admin form): a semi-transparent caption in the bottom-right corner of all generated images (tree, relation, `/stats`, timeline); empty by default.
- Life timeline chart: a new “📅 Life timeline” button on the chart-type screen builds a horizontal year axis with events (birth, baptism, marriage/divorce, children births, death/burial) for the person and their immediate family; shows up to 24 events and explains when there are too few dates.
- “With spouses” toggle on the depth screen for the “Descendants” and “Ancestors and descendants” charts (`toggle:spouses`): adds one spouse next to the root and each descendant, chosen from the family with the most visible children (non-divorced and earliest marriage as tie-breakers); spouses hidden by privacy are skipped, a spouse already present in the chart is not drawn twice, and `MAX_PEOPLE` counts them. Ancestors need no toggle: their spouse is the second parent already on the chart.
- The timeline merges duplicate family records (same marriage/divorce/child event is shown once), keeps marriages recorded with only one spouse in the family, converts non-Gregorian dates to Gregorian for the axis, and handles GEDCOM date qualifiers/ranges (`ABT`, `BEF`, `AFT`, `FROM`, `TO`, `BET`…).
- Sectioned help: new “❓ Help” button in the main menu and `/help` with topics (search and charts, spouses, timeline, relationship, dates and digest, commands, privacy) switched in the same message.
- `tests/run.php`: standalone PHP + GD checks for `GdCanvas` (watermark) and all renderers.

### Fixed

- Rounded boxes are filled again: `imagefilledpolygon()` expected flat coordinates, so on PHP 8.3 every box in charts and `/stats` was drawn outlined but hollow.
- Generated charts now always fit into `max_pixels` and a fixed area budget (8 MP) instead of a 15000 px hard cap with a minimum scale of 0.35, which could allocate a huge GD canvas on shared hosting; duplicate family records no longer duplicate edges or shift nodes, and cyclic descendant edges are ignored during layout.
- `/stats` and `/related` honour the `max_pixels` setting, and `/stats` renders an empty statistics array without PHP warnings.
- Help and captions clarify that `/digest` sends the digest only when it is enabled, and that a wide chart should be downloaded and zoomed outside Telegram.
- Search result labels use the bot language (`род. 09.07.1983` instead of `b. 09.07.1983` in Russian), the depth prompt shows real line breaks instead of literal `\n\n`, and chart file names use readable hyphens (`tree-descendants-spouses-all.png`).

## 0.7.2 — 2026-12-18

### Fixed

- GD font sizes are converted from points to pixels (× 0.75), so text matches the 0.6.x sizes again; this removes the remaining long-name truncation in tree boxes and keeps `/stats` list entries fully visible without ellipsis.

## 0.7.1 — 2026-12-18

### Fixed

- Tree boxes are slightly taller (210×78) and allow up to three name lines plus dates, so long names with dates are no longer truncated with an ellipsis.
- Long entries in the `/stats` lists shrink to fit the tile instead of being cut off.

## 0.7.0 — 2026-12-18

### Changed

- Rendering is now done entirely with GD + FreeType (`GdCanvas`), without SVG or Imagick. Charts and `/stats` keep the same PNG dimensions, layout and DejaVu fonts, while `ImagickDraw` no longer runs in the long-lived poller — removing the native RSS leak (~25–45 MB per image render) and the dependency on ImageMagick's SVG `<text>` support.
- Requirements and admin diagnostics now check PHP GD with FreeType instead of Imagick/librsvg; bold labels use `DejaVuSans-Bold.ttf` when available.
- Chart boxes use slightly more top padding, long statistic values fit their tiles, and wrapped list entries end with an ellipsis.

## 0.6.2 — 2026-12-17

### Fixes

- Chart and relationship boxes now use the bot language for life-date prefixes: Russian shows `род.`/`ум.`, English shows `b.`/`d.` (`ChartData` and `Kinship` now pass the current language to `PersonInfo::lifespan()`).

## 0.6.1 — 2026-12-17

### Fixes

- SVG → PNG rendering no longer relies on ImageMagick's SVG `<text>` support: shapes are rasterized first, then every text label is drawn with `ImagickDraw`. This fixes blank `/stats` images and charts showing only lines/first box on hosts where ImageMagick only renders the first SVG text element (for example when `rsvg-convert` is unavailable).
- `TreeRenderer` now uses the shared `SvgCanvas::rasterize()` path.

## 0.6.0 — 2026-12-17

### Features

- Bilingual bot UI (English/Russian): all bot texts, buttons, captions, digest messages, statistics, relationship terms and charts are localized; `language` setting (`auto|ru|en`) chooses by Telegram `language_code` or forces one language.
- Admin page strings and status messages are translatable through `resources/langs/{en,ru}.php`; admin language follows the webtrees language.
- Telegram command menu is registered in English (default) and Russian (`language_code=ru`) and refreshed when settings are saved.
- Bot works only in private chats: messages and callback buttons from groups, supergroups and channels are ignored and conversations cannot mix.
- Privacy default changed to `respect`; “Show everyone” remains an explicit opt-in with a warning.
- Webhook handler now fails closed when the secret is empty or does not match `X-Telegram-Bot-Api-Secret-Token`.
- Update check via `customModuleLatestVersionUrl()` pointing to `VERSION` in this repository, plus an update notice with a GitHub Releases link on the admin page; manual folder replacement documented.
- Public namespace `Nazarov\Webtrees\Module\TelegramTree`, sanitized docs and examples, GPL-3.0-or-later license.

## 0.5.0 — 2026-12-17

Initial public pre-release (sanitized import of the 0.5.0 codebase).

### Features

- Find a person and send a PNG chart of ancestors, descendants or an hourglass tree.
- `/today` — birthdays, wedding anniversaries and memorial dates with “today / 7 days / 30 days” buttons and a digest button.
- `/related` — relationship between two people as text and a PNG chart, including branches up to the common ancestor and dictionary-based relationship terms.
- `/me` — personal card in the tree with current spouses and former spouses (with marriage/divorce dates); per-user Telegram binding.
- `/stats` — tree statistics as text and a 1400×900 PNG infographic with a one-hour cache.
- Scheduled birthday digest with configurable frequency, time, weekday, horizon and memorial-date option; manual send button in the admin page.
- One Cron URL for shared hosting: handles digest and one-shot `getUpdates` polling; optional background poller and webhook modes; delivery modes `auto|cron|daemon|webhook`.
- Registered Telegram command menu via `setMyCommands` (`/find`, `/today`, `/related`, `/me`, `/stats`, `/digest`, `/menu`, `/cancel`, `/help`).
- Admin page with status badges, plain-language “What does this mean?” summary, diagnostics, webhook info, poller status and Cron instructions.

### Fixes and improvements

- Double surnames: display and search both surnames from `NAME` (`Surname (Maiden)`); search ranks married and maiden surnames correctly.
- Divorces are read via webtrees `DIVORCE_EVENTS`; former spouses are not shown as current and divorced marriages are skipped in anniversary events.
- Relationship chains now draw all intermediate ancestors and search both parental lines with backtracking (DFS) instead of stopping at the first parent.
- Relationship terms for older/younger generations follow a dictionary (cousin grandparents, grand-nephews/nieces).
- Fonts: `FontLocator` searches standard system paths and falls back to the bundled `module/fonts/DejaVuSans.ttf`; all renderers and diagnostics use it.
- Admin action buttons save form fields first, so unsaved changes are not lost; empty token/proxy fields do not erase stored secrets.
- “Send digest now” is disabled and guarded when the digest is off, and reports actual event/message counts when on.
- Access-denied message shows the `chat_id`, a `copy_text` “Copy ID” button and where to paste it in the admin page.
- Cron block clearly shows one primary `wget` command with `curl` as a collapsed fallback.
- Timezone details (PHP timezone name, UTC offset and current server time) shown near the digest time setting.

## Earlier history

Previous development versions (0.1–0.4) were maintained in a private repository and are not part of this public history.
