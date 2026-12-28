# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`auditor-mcp` (namespace `DH\Auditor\Mcp`) is the read-only MCP server of the [`damienharper/auditor`](https://github.com/DamienHarper/auditor) audit-log library, built on the official MCP PHP SDK (`mcp/sdk`, 0.x, experimental). It reads through the core read contract `DH\Auditor\Reader\AuditReaderInterface` only: no provider code here. Default branch `main` (PHP ≥ 8.4, PHPUnit 13).

`docs/` (with `docs/sidebar.json`) is published to the documentation site (auditor-docs, section `auditor-mcp`), read from the highest `X.Y.Z` tag: `.github/workflows/docs-release.yml` asks auditor-docs to publish on each tag. Keep `docs/reference/tools.md` and `docs/guides/security.md` in step with `AuditTools` and `Options`; the integrations (auditor-bundle, auditor-laravel) document only their own configuration and link to these pages.

## auditor family

| Package | Repository | Default branch | Role |
|---|---|---|---|
| `damienharper/auditor` | `DamienHarper/auditor` | `master` | Core: contracts (`AuditReaderInterface`), models, events |
| `damienharper/auditor-doctrine-provider` | `DamienHarper/auditor-doctrine-provider` | `main` | Doctrine ORM provider: its `Reader` implements the read contract |
| `damienharper/auditor-bundle` | `DamienHarper/auditor-bundle` | `master` | Symfony bundle: `audit:mcp` command, HTTP endpoint, phrases |
| `damienharper/auditor-mcp` | `DamienHarper/auditor-mcp` | `main` | This package |

Dependency order: core → provider → mcp → bundle. This package requires the core `^5.4` (the read contract, the "agent" origin, its blame, value and extra data criteria, the optional `AuditStatisticsInterface` and `IntegrityStatusReaderInterface`).

## Commands

```bash
composer test            # PHPUnit (no database: tests use an in-memory reader)
composer agent-test      # silent variant
composer agent-qa        # rector + php-cs-fixer + phpstan (level max)
vendor/bin/phpunit --filter=AuditToolsTest
```

php-cs-fixer, phpstan and rector live in their own Composer projects under `tools/`: use the `composer` scripts, never `vendor/bin/` for them. php-cs-fixer turns `assertEquals()` into `assertSame()`: write expectations in the actual key order.

### GitHub Actions
In `.github/workflows/`, every action is pinned to a full commit SHA with its version in a comment (`@<sha> # v7.0.1`),
updated by Dependabot after a cooldown of 7 days (security fixes too: GitHub raises no alert for a SHA, update the pin by
hand when one is announced): never a tag nor a branch. The reusable workflow of auditor-docs is pinned the same way and
updated by hand.

## Architecture

| Class | Path | Purpose |
|---|---|---|
| `AuditorMcpServer` | `src/AuditorMcpServer.php` | `builder()` / `create()` / `register()`: server info, instructions, tools registered from the `#[McpTool]` attributes |
| `AuditTools` | `src/Tool/AuditTools.php` | The eight tools (`TOOLS` maps names to methods; `available()` leaves `count_entries` out when the reader does not implement `AuditStatisticsInterface`, `get_integrity_status` without `IntegrityStatusReaderInterface` or with `integrityStatus` off); entity names resolved from the readable entities (FQCN or unique short name); reader errors become `ToolCallException`; the `values` filter is refused on redacted fields and with `valueSearch` off, `extraData` without `exposeExtraData` |
| `Options` | `src/Options.php` | Limits and privacy (`exposeIp`, `exposeUsername`, `exposeExtraData`, `redactedFields`, `maxValueLength`, `valueSearch`, `integrityStatus`); `fromArray()` with snake_case keys |
| `EntryRedactor` | `src/Output/EntryRedactor.php` | Rebuilds each `Entry` with the privacy options applied, before anything reads it |
| `EntryNormalizer` | `src/Output/EntryNormalizer.php` | Entry → structured content |
| `HistoryDescriberInterface` / `PlainHistoryDescriber` | `src/Output/` | One line of text per action (`HistoryItem`); the bundle provides a translated one |

- Every tool returns a `CallToolResult` with one `TextContent` and a `structuredContent` object (never a bare list: older protocol revisions reject it).
- Tools are read-only (`ToolAnnotations` `readOnlyHint: true`). Never add a tool that writes.
- Over HTTP the server runs without session (`setSession()` not called): each request can be served by a new server.
- Access control is the reader's (role checker, read scope): the host sets the identity. A denied entity is reported as unknown.

## Testing conventions

- Every test class: `/** @internal */`, `#[Small]`, `final class …Test extends TestCase`.
- `tests/Fixtures/InMemoryReader` implements the read contract, `AuditStatisticsInterface` and `IntegrityStatusReaderInterface` (statuses given, `Entries::integrity()`) over a list of entries (same paging and counting rules as a provider, every criterion); `tests/Fixtures/Entries::blog()` is the shared history.
- `AuditorMcpServerTest` (stdio) and `HttpTransportTest` (Streamable HTTP) drive the server as a client does.
