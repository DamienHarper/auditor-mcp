---
description: "Run the auditor-mcp server without auditor-bundle or auditor-laravel: over stdio, over Streamable HTTP, or inside an MCP server you already have."
---

# Running the server yourself

> **For applications without auditor-bundle or auditor-laravel**

With Symfony or Laravel, the integrations run the server for you: see the MCP Server page of
[auditor-bundle](https://damienharper.github.io/auditor-docs/auditor-bundle/mcp) or [auditor-laravel](https://damienharper.github.io/auditor-docs/auditor-laravel/mcp). Elsewhere, build
`AuditTools` on the reader of your provider, then serve it with `AuditorMcpServer`.

## 🧩 The tools

```php
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;

// the reader of your provider, e.g. new DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader($provider)
$tools = new AuditTools($reader, new Options(redactedFields: ['email', 'phone']));
```

The third argument of `AuditTools` is the `HistoryDescriberInterface` that writes the text of the results
(`PlainHistoryDescriber`, in English, by default): implement `describe(HistoryItem $item): string` to write your own.

## 🖥️ Over stdio

The MCP client starts the server as a process. A `bin/auditor-mcp` script of your application:

```php
<?php

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Server\Transport\StdioTransport;

require __DIR__.'/../vendor/autoload.php';

$reader = /* the reader of your provider */;

$tools = new AuditTools($reader, new Options(redactedFields: ['email', 'phone']));

exit(AuditorMcpServer::create($tools)->run(new StdioTransport()));
```

The process speaks JSON-RPC on its standard output: write logs and errors to the standard error. Client
configuration (Claude Desktop, Claude Code, …):

```json
{
  "mcpServers": {
    "audit-log": { "command": "php", "args": ["/path/to/app/bin/auditor-mcp"] }
  }
}
```

## 🌐 Over HTTP

The server needs no session: each request can be served by a new server (PHP-FPM, any worker).

```php
use DH\Auditor\Mcp\AuditorMcpServer;
use Mcp\Server\Transport\StreamableHttpTransport;

$response = AuditorMcpServer::create($tools)->run(new StreamableHttpTransport($psrServerRequest));
```

Protect the endpoint with your authentication (bearer tokens, OAuth 2.1): see
[Authorization](https://php.sdk.modelcontextprotocol.io/run/authorization/) in the SDK documentation. The default
middleware of `StreamableHttpTransport` only accepts `localhost` hosts: pass your own middleware list for a public
host.

## 🔌 Inside an existing server

```php
AuditorMcpServer::register($yourBuilder, $tools);
```

`AuditorMcpServer::builder()` returns a builder with the tools already registered. The methods of `AuditTools`
carry `#[McpTool]` attributes, so servers that discover attributed services (such as `symfony/mcp-bundle`) can also
register it as a service.
