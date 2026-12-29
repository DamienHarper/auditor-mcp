---
description: "Reference of the read-only tools of auditor-mcp: what each one returns, their shared filters, the results and their pagination."
---

# Tools and filters

> **What an MCP client can ask, and what it gets back**

Every tool is read-only (`readOnlyHint`, `idempotentHint`, no destructive or open-world hint). The access rules of
the reader apply to each of them: an entity the user cannot read is reported as unknown (see
[Access control and privacy](../guides/security.md)).

## 📋 Tools

| Tool | Parameters | Returns |
|---|---|---|
| `list_audited_entities` | none | The audited entities the current user can read |
| `get_entity_history` | `entity`, `id`, shared filters | The history of one object, and on its first page whether it is deleted now (its last action removed it) |
| `get_root_history` | `rootEntity`, `rootId`, `entities`, `paths`, shared filters | The history of an aggregate: the root and the objects attached to it with [`#[AuditRoot]`](https://damienharper.github.io/auditor-docs/auditor/history) |
| `get_transaction` | `transactionId`, `limit`, `cursor` | Every entry written by one action (one database transaction), across entities |
| `search_entries` | `entities`, shared filters | Entries across entities |
| `diff_between` | `entity`, `id`, `since` / `until` or `fromTransaction` / `toTransaction` | The net change of each field of an object over the period: its value at the start and at the end |
| `count_entries` | `entities`, `id`, shared filters, `byDay` | The number of entries and actions, in total and per entity, and with `byDay` the actions of each day |
| `get_integrity_status` | `entity` (optional) | The [integrity](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity) of each chained audit table, as its last recorded verification left it (see [Integrity status](#-integrity-status)) |

- Entities are named by their fully qualified class name or, when it is unique, by their short name (`Order`).
- `count_entries` is only listed when the reader implements `AuditStatisticsInterface` (both providers do). Its `id`
  needs exactly one entity.
- `get_integrity_status` is only listed when the reader implements `IntegrityStatusReaderInterface` (auditor 5.3:
  Doctrine provider 2.3, Eloquent provider 1.3) and the `integrityStatus` option is on (see
  [Security](../guides/security.md#-integrity-status)).
- `diff_between` compares from the state an action left (`fromTransaction`, its changes excluded) up to the state
  another one left (`toTransaction`, its changes included), or between two dates. It reads at most `maxDiffEntries`
  entries, and asks for a shorter period beyond.

## 🔎 Shared filters

The history, search and count tools share their filters. All the filters given must match.

| Filter | Keeps the changes… |
|---|---|
| `types` | of these operations: `insert`, `update`, `remove`, `associate`, `dissociate` |
| `fields` | that changed one of these fields |
| `userIds` | made by these users (the `user.id` of the entries) |
| `since`, `until` | made in the period (ISO 8601, `since` included, `until` excluded) |
| `origins` | made from `http` (a web request), `console` (a command), `messenger` (a worker), `agent` (an AI agent of the application) or `system` |
| `anonymous` | made without user |
| `impersonated`, `impersonatorId` | made while a user impersonated another one (switch user), or while this one did |
| `values` | that changed fields from or to values: `[{"field": "status", "value": "cancelled"}, {"field": "total", "value": 0, "side": "old"}]` |
| `extraData` | whose extra data holds these values, by key (nested keys separated by dots): `{"route": "app_order_cancel"}` |

- A value is compared as JSON writes it: `42` matches the number and the string, `true` the boolean and `1`. The raw
  value of a `#[DiffLabel]` field and the id of a related object match too.
- `values` is refused on a redacted field, when the value search is off, and past `maxValueLength`; `extraData`
  needs `exposeExtraData` (see [Searching by value](../guides/security.md#-searching-by-value)).

> [!NOTE]
> The filters on the changed fields, the impersonator, the values and the extra data need a database with JSON search
> (MySQL 5.7+, MariaDB 10.2.3+, PostgreSQL 9.4+, SQLite 3.38+).

## 📄 Results

Each result holds a **text content**, one line per action:

```
2026-12-03 09:00:00 UTC · bob (impersonated by admin) · Post#1: title "Hello world" → "Hello, world"
```

and a **structured content**:

| Key | Holds |
|---|---|
| `entries` | The entries: `id`, `entity`, `object_id`, `label`, `type`, `created_at`, `transaction_id`, `user`, `origin`, and `changes` or `association`; `root_path` and `extra_data` when set; `snapshot` and `direct` when true |
| `has_more`, `next_cursor` | Whether older entries remain, and the cursor to pass as `cursor` to read them |
| `deleted` | On the first page of `get_entity_history`: whether the object is deleted now |

- Pages are read most recent first, by cursor. `limit` defaults to `defaultLimit` and cannot exceed `maxLimit`; an
  action is never split between two pages, so a page may hold a few more entries.
- The text comes from a `HistoryDescriberInterface`: plain English by default, the translated phrases of the viewer
  with auditor-bundle and auditor-laravel. It receives the entries already redacted.
- A change made by an AI agent of the application (see
  [AI agents](https://damienharper.github.io/auditor-docs/auditor/configuration/blame-context#-ai-agents)) is told as
  `bob via the agent support`: `user` is the person the agent acted for, `user.via` holds the agent (`label`), and the
  tool, the call and the run (`data`). `origins: ["agent"]` finds the changes of all the agents: there is no filter by
  name of agent.
- An entry written by an `UPDATE`, `DELETE` or `INSERT` statement run outside of the ORM (a DQL, DBAL or SQL
  statement audited by the
  [`direct_queries`](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/direct-queries)
  option of the provider) has `"direct": true`, and the text of its action ends with
  `(SQL statement run outside of the ORM)` (in plain English; the translated note with auditor-bundle). There is no
  filter on it, and `diff_between`, which sums up fields, does not tell which changes were direct.
- A [revert](https://damienharper.github.io/auditor-docs/auditor/concepts/revert) is told as
  `bob reverting the transaction 01J…`, after the agent that asked for it when there is one; `user.via.data` holds every
  transaction reverted. The server has no tool to revert an action: it only reads.
- The user is shown by name unless `exposeUsername` is off (`user #42`); the IP and the extra data only with
  `exposeIp` and `exposeExtraData`.

## 🔐 Integrity status

`get_integrity_status` tells, for each entity whose audit table is chained (or the one given), what the application
last recorded about it: it verifies nothing itself, so that a call costs a few queries per table (four, more when it reads older records back), not a read of the
whole chain. The verifications are those of `audit:verify` and of the scheduled verification, recorded in the
`audit_verification` table (see
[Verification records](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-verification-records)).
A table whose status cannot be read (a failed query) is left out of the list; a call with its entity tells why.

```
- App\Entity\Order (order_audit): intact at the last verification, 2026-12-06T03:00:00+00:00 (1204 entries); last sealed 2026-12-06T00:00:00+00:00 (with a timestamp token, not checked here); 12 entries written since.
```

Its structured content holds `statuses`, one object per entity:

| Key | Holds |
|---|---|
| `entity`, `table` | The entity and its audit table (entities sharing a table share its status) |
| `state` | `verified` (intact at the last verification), `failed` (violations found; it stays until a verification of the whole table passes, as one from the last seal does not read the entries it covers), `not_verified` (no record), `untrusted` (the signature of the last record does not verify: treat it as not verified, and check the verification records, which may have been written or changed outside the application) |
| `last_verification` | `verified_at`, `valid`, `violation_count`, `violations` and `notices` (counts by kind), `entries`, `from_last_seal`, `anchored`, `signature` (`valid`, `unsigned`, `invalid`, `unknown_key`, `unsupported_algorithm`, or `null` when no key was given to check it); `verified_at` and `signature` only for an `untrusted` record, whose claims are left out |
| `last_run_at` | When the latest recorded verification started, `null` without record: later than `last_verification` when that run does not tell the state (a verification from the last seal after a failure, or a record that cannot be read) |
| `last_seal` | `sealed_at`, `entry_id`, `timestamped` (it carries a timestamp token, which `audit:verify` checks, not this tool): the last seal; `null` when the table was never sealed, or when its last seal cannot be read or does not verify (with verify keys given to the provider): an older seal is not used, `audit:verify` reports the last one |
| `unsealed_entries`, `more_unsealed_entries` | The entries written since that seal (all of them, never sealed), counted up to 10,000 |
| `adoption_in_progress` | Whether older entries are being chained |

No hash, key nor signature is returned. An old `verified_at` means the state may have changed since: the model is told
when the table was verified, not that it is intact now.

