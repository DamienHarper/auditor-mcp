---
description: "Overview of auditor-mcp, the read-only MCP server of the auditor audit log: what AI assistants can ask, how it reads, and where it runs."
id: index
title: Introduction
slug: /
---

# auditor-mcp

> **Let an AI assistant read your audit log, without letting it write anything**

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-mcp/v/stable)](https://packagist.org/packages/damienharper/auditor-mcp)
[![auditor-mcp CI](https://github.com/DamienHarper/auditor-mcp/actions/workflows/ci.yml/badge.svg)](https://github.com/DamienHarper/auditor-mcp/actions/workflows/ci.yml)
[![License](https://poser.pugx.org/damienharper/auditor-mcp/license)](https://packagist.org/packages/damienharper/auditor-mcp)

`auditor-mcp` is a [Model Context Protocol](https://modelcontextprotocol.io) server for the audit log of
[auditor](https://damienharper.github.io/auditor-docs/auditor). An MCP client (Claude Desktop, Claude Code, an IDE, a support tool) can then answer questions
such as:

- *"Who changed the status of order 123, and when?"*
- *"What did user 42 do yesterday?"*
- *"What changed on this customer last month, and what was the address before?"*
- *"How many orders were cancelled by a command this week?"*

## 🔍 What it does

- **Read-only**: the [tools](reference/tools.md) only read the audit log. There is no write tool.
- **Any provider**: it reads through the core read contract (`DH\Auditor\Reader\AuditReaderInterface`), implemented
  by the readers of [auditor-doctrine-provider](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider) (>= 2.2) and
  [auditor-eloquent-provider](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider) (>= 1.2).
- **Private by default**: IP addresses and extra data are left out, fields can be redacted, long values are truncated,
  pages are bounded, and the access rules of the reader apply (see [Access control and privacy](guides/security.md)).
- **Readable answers**: every result holds one phrase per action and the structured entries, paged by cursor.
- **stdio and Streamable HTTP**: built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk)
  (`mcp/sdk`), sessionless over HTTP.

## 🧭 Where it runs

| Your application | How to run the server |
|---|---|
| Symfony | [auditor-bundle](https://damienharper.github.io/auditor-docs/auditor-bundle/mcp): `bin/console audit:mcp` and the `/audit/mcp` endpoint, options under `dh_auditor.mcp` |
| Laravel | [auditor-laravel](https://damienharper.github.io/auditor-docs/auditor-laravel/mcp): `php artisan audit:mcp` and the `/audit/mcp` endpoint, options under `auditor.mcp` |
| Anything else | [Run the server yourself](guides/standalone.md), on the reader of your provider |

The integrations translate the phrases with the viewer's translations and authenticate the client for you. The
[tools](reference/tools.md) and the [privacy rules](guides/security.md) are the same everywhere.

## 📋 Version Support

| Version | Status                | Requirements                                  |
|:--------|:----------------------|:----------------------------------------------|
| 1.x     | Active development 🚀 | PHP >= 8.4, auditor >= 5.3, `mcp/sdk` 0.10    |

> [!NOTE]
> The MCP PHP SDK is still experimental (0.x): this package follows its minor versions.

## 🚀 Next Steps

- 📦 [Installation](getting-started/installation.md) - Requirements and installation
- 📋 [Tools and filters](reference/tools.md) - What a client can ask, and what it gets back
- 🔒 [Access control and privacy](guides/security.md) - Who reads what, and what is left out
