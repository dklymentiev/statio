# JSON Schemas

Machine-readable contracts for Statio's public HTTP request payloads.

JSON Schema draft 2020-12. Each schema is self-contained (no `$ref`
across files) so consumers can fetch a single URL.

## Index

| Schema | Endpoint | Auth | Detail doc |
|--------|----------|------|------------|
| [`collect-request.schema.json`](collect-request.schema.json) | `POST /api/collect` | none | [events.md](../docs/events.md) |
| [`event-request.schema.json`](event-request.schema.json) | `POST /api/event` | none | [events.md](../docs/events.md) |
| [`behavior-request.schema.json`](behavior-request.schema.json) | `POST /api/behavior` | none | [events.md](../docs/events.md) |
| [`server-ingest-request.schema.json`](server-ingest-request.schema.json) | `POST /api/ingest/server` | HMAC | [server-ingest.md](../docs/server-ingest.md) |
| [`lead-request.schema.json`](lead-request.schema.json) | `POST /api/leads` | HMAC | [leads-proxy.md](../docs/leads-proxy.md) |
| [`lead-inbox-request.schema.json`](lead-inbox-request.schema.json) | `POST /api/leads/inbox` | Bearer | [lead-inbox.md](../docs/lead-inbox.md) |

REST API v1 (`/api/v1/*`) and `/mcp` are response-shape APIs and are
documented inline in [`api-reference.md`](../docs/api-reference.md)
and [`mcp.md`](../docs/mcp.md). MCP tools advertise their own
JSON-Schema-compatible argument schemas through the protocol's
`tools/list` method.

## Using a schema

### From a JS / TS client

Validate a payload before posting using `ajv`:

```js
import Ajv from 'ajv';
import addFormats from 'ajv-formats';
import schema from './schemas/lead-inbox-request.schema.json' assert { type: 'json' };

const ajv = new Ajv({ allErrors: true });
addFormats(ajv);
const validate = ajv.compile(schema);

const payload = { source: 'support_chat', email: 'jane@example.com' };
if (!validate(payload)) console.error(validate.errors);
```

### From a Python client

```python
import json
from jsonschema import Draft202012Validator
schema = json.load(open('schemas/lead-inbox-request.schema.json'))
Draft202012Validator(schema).validate(payload)
```

### From the CLI

```bash
# ajv-cli
npx ajv-cli validate -s schemas/lead-request.schema.json -d lead.json --spec=draft2020

# check-jsonschema
pipx install check-jsonschema
check-jsonschema --schemafile schemas/lead-request.schema.json lead.json
```

## Conventions

- `additionalProperties: false` everywhere, to show typos early. The server is
  milder: it ignores a field it does not know. Free-form context goes into the
  `metadata` object.
- `metadata` is `additionalProperties: true` — free-form by design.
- IDs and labels are `^[a-z][a-z0-9_]*$` (lowercase snake_case) and
  capped at 64 chars.
- `email` uses JSON Schema's `format: email` — validators with
  `addFormats` will RFC-validate.
- Lead endpoints use `anyOf: [{required: [email]}, {required: [phone]}]`
  to express "at least one identifier required".

## Versioning

Schemas live alongside code. Breaking changes (e.g. removing a field,
tightening a regex, adding a required field) ship under a new path
(`schemas/v2/...`) so existing clients keep validating against the
old contract. Additive changes (new optional field, new enum value)
land in place.

## Maintenance

If you change an endpoint's contract:

1. Update the matching schema in this directory.
2. Update the detail doc (events.md / server-ingest.md / leads-proxy.md /
   lead-inbox.md).
3. `scripts/spec-crosscheck.sh` compares the routes in the code with
   `docs/api-reference.md`; CI runs it.
