# Security Policy

## Reporting a Vulnerability

Use **Report a vulnerability** on the Security tab of the repository on GitHub. The report is private.

Please include:
- A clear description of the issue
- Steps to reproduce (or proof-of-concept)
- Version affected (the file `VERSION`)
- Your contact for follow-up

I aim to acknowledge within **7 days**. Statio is maintained part-time; please don't expect enterprise-grade response times. For critical issues affecting live deployments I will prioritize.

**Please do not open a public issue for security vulnerabilities.**

## Supported Versions

Only the latest tagged release on `main` is supported. Back-porting security fixes to older tags is best-effort.

## Threat Model (what Statio does / does not protect)

### In scope

- **Privacy of tracked visitors.** No fingerprinting. IPs truncated to /24 (IPv4) or /48 (IPv6) before they reach the database. No cookies on visitor browsers. No cross-site identifiers.
- **Data isolation between tenants.** Every analytics query filters by the authenticated user's ACL-allowed site list (`SiteRepository::idsForUser`). A bug that leaks one tenant's data to another is a security issue, not a feature request.
- **Bot injection resistance.** Client-reported bot signals are hints only. Final verdict is computed server-side in `BotScorer`. The collection endpoints are public by nature: somebody who imitates a browser and a person can still add visits and orders. Limits per network and per site keep that small, they do not rule it out. Orders you must be sure of go through the signed `/api/ingest/server`.
- **SMTP credential handling.** Credentials live in `.env`, never in source, never in logs.
- **Auth.** Magic-link tokens are 32-byte URL-safe random, single-use, 15-minute TTL. Session cookies are HTTP-only, SameSite=Lax. Sign-in is limited per network and per address.

### Out of scope (by design)

- **Anti-scraping of the dashboard.** If you give someone your sign-in link, they can see your data. A second factor (TOTP) can be switched on for each account.
- **Backup encryption.** That's the operator's responsibility: run `pg_dump` through your own encryption.
- **Denial-of-service protection.** The open endpoints have limits per network, but broader DoS mitigation is upstream.
- **Supply-chain attacks via composer dependencies.** Standard composer lockfile + CI verification; nothing Statio-specific.

## Privacy Guarantees (load-bearing)

If any of the following turn out to be false, it is a shipping-blocker bug:

1. Statio never stores canvas/WebGL/audio/font fingerprint hashes.
2. Statio never sets a cookie on a tracked visitor's browser (only on logged-in dashboard users of the host instance).
3. IP addresses in the database and in the access log have the host portion zeroed (IPv4 last octet, IPv6 last 80 bits).
4. A per-site visitor UUID in the tracked domain's `localStorage` is the only client-side identifier. It does not propagate to other domains.

See `README.md` "Privacy claim" table for the full data dictionary.

## APP_KEY: Key of the Kingdom

`APP_KEY` is load-bearing for at-rest secret storage, not only for hash peppers. It is the input keying material for:

- **TOTP seed envelopes** (`user_totp.secret_encrypted`): AES-256-GCM under HKDF-derived key
- **Per-site `api_secret` envelopes** (`sites.api_secret_encrypted`): same, used for inbound HMAC verification
- **Per-site `api_secret` lookup hashes** (`sites.api_secret_lookup_hash`): HMAC-SHA256 used as a deterministic search index, since AES-GCM ciphertext is non-deterministic
- **Personal-access-token hashing pepper** (`personal_access_tokens.token_hash`)
- **Short-lived signed cookies** (2FA enrollment hand-off)

**Operational consequences:**

1. **Losing APP_KEY = losing every TOTP seed and every api_secret.** Envelopes become unrecoverable (different key → AEAD authentication failure). Lookup hashes stop matching (different HMAC). Recovery means restoring from backup or having all users re-enroll 2FA + regenerating all api_secrets.
2. **Rotating APP_KEY is not a no-op.** There is no built-in re-encryption tool. To rotate safely you would need to: (a) decrypt every envelope with the old key, (b) install the new key, (c) re-encrypt every envelope with the new key, (d) recompute every lookup hash, all in a single transaction or with downtime. Treat it like a one-way door.
3. **APP_KEY belongs in your secrets manager**, not in the docker-compose file.
4. **APP_KEY entropy floor is 32 bytes.** `Config::appKey()` enforces this. Generate with `openssl rand -hex 32`. Anything shorter throws at boot.

If APP_KEY ever leaks: rotate immediately following the procedure above, and treat all 2FA enrollments and api_secrets as compromised (force re-enrollment + regenerate api_secrets via the dashboard's rotate flow, which uses the new APP_KEY for both the new envelope and the 24h grace previous-secret).

## Hardening Recommendations for Operators

- Keep `STATIO_CLOSED_SIGNUP=true`, as it comes, unless you run Statio as a service for strangers.
- Set `STATIO_ADMIN_EMAIL` to exactly one email.
- Put Statio behind a TLS-terminating reverse proxy (see [docs/operations.md](docs/operations.md)).
- Restrict direct Postgres access to the compose network; do not expose port 5432 publicly.
- Rotate `SMTP_PASS` if the mailbox is shared.
- Back up the database regularly, see [docs/operations.md](docs/operations.md).
- **Back up APP_KEY separately and securely.** A DB backup without the matching APP_KEY is useless for restoring TOTP / api_secret state: you would have a dump of unrecoverable envelopes. Store the key in your password manager + a sealed offline copy.
- Set `APP_URL` to your deployment's public origin. Required: it goes into every link that is mailed.

## Credits

Responsible disclosures are credited in `CHANGELOG.md` under the release that patches the issue, unless the reporter prefers otherwise.
