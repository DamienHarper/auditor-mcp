# auditor-mcp [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=auditor-mcp,%20ask%20your%20AI%20assistant%20who%20changed%20what,%20and%20when.&url=https://github.com/DamienHarper/auditor-mcp&hashtags=auditor)

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-mcp/v/stable)](https://packagist.org/packages/damienharper/auditor-mcp)
[![Latest Unstable Version](https://poser.pugx.org/damienharper/auditor-mcp/v/unstable)](https://packagist.org/packages/damienharper/auditor-mcp)
[![auditor-mcp CI](https://github.com/DamienHarper/auditor-mcp/actions/workflows/ci.yml/badge.svg)](https://github.com/DamienHarper/auditor-mcp/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/DamienHarper/auditor-mcp/branch/main/graph/badge.svg)](https://app.codecov.io/gh/DamienHarper/auditor-mcp/branch/main)
[![License](https://poser.pugx.org/damienharper/auditor-mcp/license)](https://packagist.org/packages/damienharper/auditor-mcp)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-mcp/downloads)](https://packagist.org/packages/damienharper/auditor-mcp)
[![Monthly Downloads](https://poser.pugx.org/damienharper/auditor-mcp/d/monthly)](https://packagist.org/packages/damienharper/auditor-mcp)
[![Sponsor](https://img.shields.io/badge/sponsor-DamienHarper-ea4aaa?logo=githubsponsors&logoColor=white)](https://github.com/sponsors/DamienHarper)

`auditor-mcp` is a read-only [MCP](https://modelcontextprotocol.io) (Model Context Protocol) server for the audit log of
[`auditor`](https://github.com/DamienHarper/auditor). It lets an assistant (Claude, an IDE, a support tool)
answer questions such as *"who changed the status of order 123, and when?"*, *"what did user 42 do yesterday?"* or
*"what changed on this customer last month?"*.

- **Read-only**: the tools only read the audit log. There is no write tool, no command.
- **Framework agnostic**: built on the core read contract (`DH\Auditor\Reader\AuditReaderInterface`), implemented by
  the provider readers (Doctrine: `auditor-doctrine-provider` ≥ 2.2, Eloquent: `auditor-eloquent-provider` ≥ 1.2:
  older readers would ignore the blame, value and extra data filters, so Composer refuses them).
- **Private by default**: IP addresses and extra data are left out, values can be redacted per field, long values
  are truncated, pages are bounded. The access rules of the reader apply.
- Built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk) (`mcp/sdk`), stdio and
  Streamable HTTP transports.

> [!NOTE]
> The MCP PHP SDK is still experimental (0.x): this package follows its minor versions.

## Tools

| Tool | What it answers |
|---|---|
| `list_audited_entities` | Which entities have an audit log the current user can read |
| `get_entity_history` | History of one object: who changed what, and when, and whether it is deleted now |
| `get_root_history` | History of an aggregate: an object and the objects attached to it (`#[AuditRoot]`) |
| `get_transaction` | Everything one action (one database transaction) changed, across entities |
| `search_entries` | Search across entities: by user, operation, changed field, period, origin, impersonation, field value, extra data |
| `diff_between` | Net changes of an object over a period or between two of its actions: value at the start and at the end of each field |
| `count_entries` | Number of entries and actions matching the same filters, per entity and by day (readers that implement `AuditStatisticsInterface`) |
| `get_integrity_status` | Whether the chained audit tables were verified intact, when, and their last seal (readers that implement `IntegrityStatusReaderInterface`) |

The history and search tools share their filters:

| Filter | Keeps the changes… |
|---|---|
| `types`, `fields`, `userIds` | of these operations, that changed one of these fields, made by these users |
| `since`, `until` | made in the period (ISO 8601, `until` excluded) |
| `origins` | made from `http` (a web request), `console` (a command), `messenger` (a worker) or `system` |
| `anonymous` | made without user |
| `impersonated`, `impersonatorId` | made while a user impersonated another one (this one) |
| `values` | that changed fields from or to values: `[{"field": "status", "value": "cancelled"}, {"field": "total", "value": 0, "side": "old"}]`, all must match |
| `extraData` | whose extra data holds these values: `{"route": "app_order_cancel"}` (only when the extra data is exposed) |

Each result has a **text content**, one line per action:

```
2026-12-03 09:00:00 UTC · bob (impersonated by admin) · Post#1: title "Hello world" → "Hello, world"
```

and a **structured content** with the entries (`id`, `entity`, `object_id`, `type`, `created_at`, `transaction_id`,
`user`, `origin`, `changes` or `association`), `has_more` and `next_cursor` (and, on the first page of
`get_entity_history`, `deleted`). Pages are read by cursor, most recent first, and an action is never split between
two pages. Entity names can be given as the fully qualified class name or as its
short name when it is unique.

## Installation

```bash
composer require damienharper/auditor-mcp
```

- **Symfony application?** [`auditor-bundle`](https://github.com/DamienHarper/auditor-bundle) exposes the server for
  you: `audit:mcp` command and an HTTP endpoint, configured under `dh_auditor.mcp`
  ([documentation](https://damienharper.github.io/auditor-docs/auditor-bundle/mcp)).
- **Laravel application?** [`auditor-laravel`](https://github.com/DamienHarper/auditor-laravel) does the same:
  `php artisan audit:mcp` and an HTTP endpoint, configured under `auditor.mcp`.

The rest of this page is for other setups.

## Usage

### Over stdio

The MCP client starts the server as a process. A `bin/auditor-mcp` script of your application:

```php
<?php

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Server\Transport\StdioTransport;

require __DIR__.'/../vendor/autoload.php';

$reader = /* your provider's reader, e.g. new DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader($provider) */;

$tools = new AuditTools($reader, new Options(redactedFields: ['email', 'phone']));

exit(AuditorMcpServer::create($tools)->run(new StdioTransport()));
```

Client configuration (Claude Desktop, Claude Code, …):

```json
{
  "mcpServers": {
    "audit-log": { "command": "php", "args": ["/path/to/app/bin/auditor-mcp"] }
  }
}
```

### Over HTTP

The server needs no session: each request can be served by a new server (PHP-FPM).

```php
use Mcp\Server\Transport\StreamableHttpTransport;

$response = AuditorMcpServer::create($tools)->run(new StreamableHttpTransport($psrServerRequest));
```

Protect the endpoint with your authentication (bearer tokens, OAuth 2.1): see
[Authorization](https://php.sdk.modelcontextprotocol.io/run/authorization/) in the SDK documentation. The
`StreamableHttpTransport` default middleware only accepts `localhost` hosts: pass your own middleware list for a
public host.

### Adding the tools to an existing server

```php
AuditorMcpServer::register($yourBuilder, $tools);
```

The methods of `AuditTools` carry `#[McpTool]` attributes, so servers that discover attributed services (such as
`symfony/mcp-bundle`) can also register it as a service.

## Security and privacy

Audit data is often personal data, and what a tool returns is sent to the model. Decide where the server runs, who
can reach it, and with which identity.

- **Identity and access**: the tools read through the reader, whose rules apply to the identity the server runs as:
  the `view` role of each entity (role checker of the auditor configuration) and the read scope. An entity the user
  cannot read is reported as unknown. Over stdio, the identity is the one your script sets up; over HTTP, the one
  your authentication sets for the request.
- **`Options`**:

| Option | Default | Meaning |
|---|---|---|
| `defaultLimit` / `maxLimit` | 20 / 100 | Entries per page, and the most a client can ask for |
| `maxDiffEntries` | 500 | Most entries `diff_between` reads: it asks for a shorter period beyond |
| `maxValueLength` | 500 | Longer strings are truncated (0: never) |
| `exposeIp` | `false` | Whether the IP address of the blame is returned |
| `exposeUsername` | `true` | Whether user names are returned, or only user ids |
| `exposeExtraData` | `false` | Whether the `extra_data` of the entries is returned |
| `redactedFields` | `[]` | Fields replaced with `"[redacted]"`: `"email"` for every entity, `"App\Entity\User::phone"` for one; they cannot be searched by value |
| `valueSearch` | `true` | Whether the `values` filter can be used (searching by value tells the values even when they are not returned) |

  `Options::fromArray()` reads the same options with snake_case keys. The `extraData` filter is refused unless
  `exposeExtraData` is on, the `values` filter on a redacted field (of any entity searched, its subclasses included),
  and both on a string longer than `maxValueLength` (the search would tell a value shown truncated). Fields marked
  `#[Mask]` are already masked when the audit entries are written.
- **Text**: the text content is written by a `HistoryDescriberInterface` (`PlainHistoryDescriber`, English, by
  default). It receives entries already redacted.

## Official Documentation
`auditor-mcp` documentation can be found [here](https://damienharper.github.io/auditor-docs/auditor-mcp/): tools and
filters, access control and privacy, running the server yourself. The integrations have their own page:
[auditor-bundle](https://damienharper.github.io/auditor-docs/auditor-bundle/mcp) and
[auditor-laravel](https://damienharper.github.io/auditor-docs/auditor-laravel/mcp).


## Version Information
| Version | Status                      | Requirements                                     |
|:--------|:----------------------------|:-------------------------------------------------|
| 1.x     | Active development :rocket: | PHP >= 8.4, auditor >= 5.3, mcp/sdk 0.10         |

Changelog is available in the [releases](https://github.com/DamienHarper/auditor-mcp/releases).


## Sponsoring

auditor is free and MIT licensed. If you or your company rely on it, [sponsoring its development](https://github.com/sponsors/DamienHarper)
keeps it maintained and up to date with each Symfony, Laravel, Doctrine and PHP release. Organizations can sponsor
from their GitHub account and are billed by GitHub. See the [sponsors of auditor](https://damienharper.github.io/auditor-docs/sponsors).

## Contributing
`auditor-mcp` is an open source project. Contributions made by the community are welcome.
Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

Do not forget to provide unit tests when contributing to this project: `composer test` runs them (no database
needed), `composer qa` runs Rector, PHP-CS-Fixer and PHPStan.


## Credits
- Thanks to [all contributors](https://github.com/DamienHarper/auditor-mcp/graphs/contributors)
- Special thanks to [JetBrains](https://www.jetbrains.com/?from=auditor) for their *Licenses for Open Source Development*

## License
`auditor-mcp` is free to use and is licensed under the [MIT license](http://www.opensource.org/licenses/mit-license.php)
