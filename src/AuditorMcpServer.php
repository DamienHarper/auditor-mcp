<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp;

use DH\Auditor\Mcp\Tests\AuditorMcpServerTest;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Server;

/**
 * Builds the read-only MCP server of the audit log.
 *
 * ```php
 * $server = AuditorMcpServer::create(new AuditTools($reader));
 * $server->run(new StdioTransport());
 * ```
 *
 * The server reads as the identity of the process (stdio) or of the request (HTTP): the host application sets it
 * up so that the role checker and the read scope of the reader see it.
 *
 * @see AuditorMcpServerTest
 */
final class AuditorMcpServer
{
    public const string NAME = 'auditor';

    public const string VERSION = '1.1.0';

    public const string INSTRUCTIONS = <<<'TEXT'
        Read-only access to the audit log of the application: who created, changed or deleted what, and when.
        Start with list_audited_entities. Use get_entity_history for one object, get_root_history for an object and the
        objects attached to it, get_transaction for everything a single action did, search_entries for what a user did
        or what happened during a period (by user, origin, impersonation, field value…), diff_between for the net changes
        of an object over a period or between two of its actions, count_entries for volumes and activity by day, and
        get_integrity_status to tell whether the audit tables were verified intact (tamper evidence), when listed.
        Results are paginated: pass next_cursor as "cursor" to read older entries. Dates are ISO 8601.
        Some values may be "[redacted]" or truncated on purpose.
        TEXT;

    private function __construct() {}

    /**
     * Returns a server builder with the server info, the instructions and the tools registered: add a logger, a
     * session store or other capabilities before build().
     */
    public static function builder(AuditTools $tools, string $name = self::NAME, string $version = self::VERSION): Builder
    {
        return self::register(Server::builder()->setServerInfo($name, $version)->setInstructions(self::INSTRUCTIONS), $tools);
    }

    public static function create(AuditTools $tools, string $name = self::NAME, string $version = self::VERSION): Server
    {
        return self::builder($tools, $name, $version)->build();
    }

    /**
     * Registers the tools on a builder, to add them to an existing server.
     */
    public static function register(Builder $builder, AuditTools $tools): Builder
    {
        foreach ($tools->available() as $method) {
            $attributes = new \ReflectionMethod($tools, $method)->getAttributes(McpTool::class);
            \assert([] !== $attributes);
            $tool = $attributes[0]->newInstance();

            $builder->addTool([$tools, $method], name: $tool->name, title: $tool->title, description: $tool->description, annotations: $tool->annotations);
        }

        return $builder;
    }
}
