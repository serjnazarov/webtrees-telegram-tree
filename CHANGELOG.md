# Changelog

All notable changes to this module are documented in this file.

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
