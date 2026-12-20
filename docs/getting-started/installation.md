---
description: "Install auditor-mcp with Composer, check its requirements, and pick the integration that runs the server for your framework."
---

# Installation

## 📋 Requirements

| Requirement                | Version |
|:---------------------------|:--------|
| PHP                        | >= 8.4  |
| `damienharper/auditor`     | >= 5.3  |
| `mcp/sdk`                  | 0.10    |

The server needs a provider whose reader implements the read contract of auditor 5.2 or later:

| Provider                                 | Version |
|:-----------------------------------------|:--------|
| `damienharper/auditor-doctrine-provider` | >= 2.2  |
| `damienharper/auditor-eloquent-provider` | >= 1.2  |

Older readers would ignore the blame, value and extra data filters, so Composer refuses them (`conflict`). The
`count_entries` tool is offered when the reader also implements `AuditStatisticsInterface`, as both providers do, and
the `get_integrity_status` tool when it implements `IntegrityStatusReaderInterface` (Doctrine provider 2.3, Eloquent
provider 1.3).

## 📦 Install

```bash
composer require damienharper/auditor-mcp
```

For the HTTP transport, the server reads a PSR-7 request: with auditor-bundle or auditor-laravel, also install
`symfony/psr-http-message-bridge` and `nyholm/psr7`.

## 🔌 Next: run the server

- **Symfony**: enable `dh_auditor.mcp`, see the [MCP Server](https://damienharper.github.io/auditor-docs/auditor-bundle/mcp) page of auditor-bundle.
- **Laravel**: set `AUDITOR_MCP_ENABLED=true`, see the [MCP Server](https://damienharper.github.io/auditor-docs/auditor-laravel/mcp) page of auditor-laravel.
- **Anything else**: [Run the server yourself](../guides/standalone.md).
