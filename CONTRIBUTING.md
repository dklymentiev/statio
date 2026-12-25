# Contributing to Statio

Thanks for your interest. A few honest notes up front:

- **No SLA on reviews.** This is a side project. PRs may sit for weeks.
- **Scope is deliberately narrow.** See [Non-goals](#non-goals) before proposing features.
- **Privacy is non-negotiable.** Any change that weakens the "no fingerprint storage, no cross-site tracking" promise will be declined.

## Dev setup

Start Statio as the [README](README.md) says, then:

```bash
tests/run.sh                      # unit and integration tests on a throwaway Postgres
tests/run.sh --testsuite unit     # any phpunit arguments
tests/e2e/run.sh                  # the pixel and a sale across domains, in a real browser
```

Only docker is needed for the first two, node as well for the third. The image holds a copy of the code:
`docker compose up -d --build` shows your change.

## Code layout

```
core/      pure business logic (Domain, Services, Storage, Support): no HTTP here
server/    HTTP layer (Router, Controllers, Middleware)
dashboard/ admin UI (PHP views + CSS + JS)
landing/   the look of the sign-in pages
widget/    client-side collector
migrations/ numbered SQL, each applied once
tests/     phpunit and Playwright
```

Rules that matter:

1. **No color literals outside `dashboard/app/kit/tokens.css`.** Components must use `var(--...)`.
2. **No fingerprinting on the collector.** No canvas, webgl, audio, font enumeration. Full stop.
3. **Bot scoring is server-side.** Client signals are hints, never the verdict.
4. **ACL is checked at the service layer**, not only the route.

## Tests

A fix comes with a test that failed before it. The browser tests are described in
[tests/e2e/README.md](tests/e2e/README.md); run them before any change to `widget/pixel.js`,
`/api/collect` or `/api/checkout`.

## PR checklist

- `tests/run.sh` and `make lint` pass
- New color in `tokens.css` only
- Privacy claim still holds
- README / CHANGELOG updated if user-visible

## Non-goals

Not happening, please don't propose:

- Plugin architecture
- Real-time streaming dashboard
- Multi-region / sharding
- GraphQL
- Mobile SDK
- A/B testing, feature flags
- Session replay / screen recording

## License

By submitting a PR, you agree your contribution is licensed like the project: AGPL-3.0, and MIT for `widget/pixel.js`.
