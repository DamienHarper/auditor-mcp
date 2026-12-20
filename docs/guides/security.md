---
description: "Decide who the auditor-mcp server reads as, and what it leaves out: entity roles, read scope, redacted fields, limits and the search by value."
---

# Access control and privacy

> **Audit entries hold personal data, and what a tool returns is sent to a model**

Decide where the server runs, who can reach it, and with which identity. Then decide what it may return.

## 👤 Identity and access

The tools read through the reader of the provider, whose rules apply to the identity the server runs as:

- the `view` role of each entity, checked by the role checker of the auditor configuration (`#[Security]`, or the
  `roles` option of the integrations);
- the read scope of the provider (`read_scope`), which narrows every query but the integrity status (see below);
- [`#[Mask]`](https://damienharper.github.io/auditor-docs/auditor/concepts/masking): masked fields are already masked in the audit tables.

An entity the user cannot read is reported as unknown, as an entity that is not audited. Over stdio, the identity is
the one the process sets up (`--user` of the `audit:mcp` commands); over HTTP, the one your authentication sets for
the request.

> [!WARNING]
> Whoever can start the stdio server can choose its identity: keep it for people who already have shell access to the
> application. Serve the HTTP endpoint over HTTPS, behind your authentication, on the hosts you trust.

## 🔒 Options

`Options` decides what the server returns. auditor-bundle and auditor-laravel read the same options in snake_case
(`dh_auditor.mcp`, `auditor.mcp`), as `Options::fromArray()` does.

| Option | Default | Meaning |
|---|---|---|
| `defaultLimit` | `20` | Entries per page when the client asks for none |
| `maxLimit` | `100` | Most entries per page |
| `maxDiffEntries` | `500` | Most entries `diff_between` reads for one comparison |
| `maxValueLength` | `500` | Longer strings are truncated (`0`: never) |
| `exposeIp` | `false` | Whether the IP address of the blame is returned |
| `exposeUsername` | `true` | Whether user names are returned, or only `user #<id>` |
| `exposeExtraData` | `false` | Whether the extra data of the entries is returned |
| `redactedFields` | `[]` | Fields whose values are replaced with `"[redacted]"`, the change itself kept: `email` for every entity, `App\Entity\User::phone` for one |
| `valueSearch` | `true` | Whether the `values` filter can be used |
| `integrityStatus` | `true` | Whether `get_integrity_status` is listed by `AuditorMcpServer` and answers (see [Integrity status](#-integrity-status)) |

```php
use DH\Auditor\Mcp\Options;

$options = new Options(
    maxLimit: 50,
    exposeUsername: false,
    redactedFields: ['email', 'App\Entity\User::phone'],
);
```

A limit below 1, `maxLimit` below `defaultLimit` or a negative `maxValueLength` throws. Redaction happens before
anything reads the entries (`EntryRedactor`), so the phrases never leak a redacted value.

## 🔎 Searching by value

A search by value tells a value even when it is not returned ("which users had this email?"). So:

- the `values` filter is refused on a redacted field, of any entity searched, its subclasses included;
- `extraData` is refused unless `exposeExtraData` is on;
- both are refused for a string longer than `maxValueLength`, which would tell a value shown truncated;
- `valueSearch: false` refuses every `values` filter.

## 🔐 Integrity status

`get_integrity_status` returns, for the entities the user can read, whether their audit table was verified intact,
when, and the counts of the findings by kind: never a hash, a key, a signature nor an entry. It tells which tables
are chained, and when the last verification and seal ran: leave out the entities whose existence is sensitive with
their `view` role, as for the other tools. A status is the one of the whole table: the read scope does not narrow it,
so its counts of entries (verified, written since the last seal) include the rows that the scope hides. Where they
would tell a tenant how active the others are, set `integrityStatus` to false: the tool is then not listed by
`AuditorMcpServer` (a server that discovers the `#[McpTool]` attributes itself still lists it, and refuses each call).
