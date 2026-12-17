# Security policy

## Reporting a vulnerability

Please do not open a public issue for security problems.

Use GitHub's private vulnerability reporting (Security → Advisories → New draft security advisory) or contact the maintainer, Sergey Nazarov, via Telegram [@serjnazarov](https://t.me/serjnazarov).

Please include:

- affected version and webtrees/PHP versions;
- steps to reproduce or a proof of concept;
- impact assessment (what data or actions are exposed);
- any suggested fix.

## Scope notes

- The module reads genealogy data only; it does not modify GEDCOM records.
- Bot access is restricted by the `chat_id` allow-list; the bot ignores groups, supergroups and channels.
- The Cron URL contains a secret key; treat it as a credential.
- Privacy mode `all` gives the bot administrator-level read access to the tree and is intended only for closed family sites; the default is `respect`.
- The webhook endpoint requires the `X-Telegram-Bot-Api-Secret-Token` header to match the stored webhook secret; requests with a missing or wrong secret are ignored (fail-closed).
- The webhook endpoint and the Cron endpoint are machine endpoints outside webtrees CSRF protection; keep the module updated and report suspected authentication bypasses privately.
