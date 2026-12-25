# For coding agents

Statio is self-hosted web analytics: plain PHP 8.3, PostgreSQL 16, no framework, no build step.

Read [CONTRIBUTING.md](CONTRIBUTING.md) first: the layout, the rules and what will not be accepted.
[docs/architecture.md](docs/architecture.md) says how the parts fit together.

## Commands

```bash
docker compose build                      # the image the tests use
tests/run.sh --testsuite unit             # seconds, no browser
tests/run.sh --testsuite integration      # a real Postgres, removed at the end
tests/run.sh --filter testName
tests/e2e/run.sh                          # before any change to the pixel, /api/collect or /api/checkout
bash scripts/spec-crosscheck.sh           # after adding or removing a route
```

## Do not break

- `widget/pixel.js` runs on other people's sites and stays in browser caches: the names `statio-v`,
  `statio-s`, `window.statio('event', ...)` and the fields of `/api/checkout` never change.
- Nothing that identifies a device is collected, and the address is truncated before it is stored.
- Every query of a report is limited to the sites the person may see. Guests get totals only.
- A migration that has been released is never edited; add the next number.
- Colours live in `dashboard/app/kit/tokens.css` and nowhere else.
- A fix comes with a test that failed before it.
