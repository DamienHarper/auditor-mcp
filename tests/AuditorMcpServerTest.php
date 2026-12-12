<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Mcp\Tests\Fixtures\InMemoryReader;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Server\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The server over stdio, as an MCP client sees it.
 *
 * @internal
 */
#[Small]
final class AuditorMcpServerTest extends TestCase
{
    public function testToolsAreListedReadOnly(): void
    {
        $responses = $this->exchange([
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ]);

        $tools = $responses[2]['result']['tools'];
        $this->assertSame(array_keys(AuditTools::TOOLS), array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
            $this->assertFalse($tool['annotations']['destructiveHint'], $tool['name']);
            $this->assertNotEmpty($tool['description'], $tool['name']);
        }

        $history = $tools[1];
        $this->assertSame(['entity', 'id'], $history['inputSchema']['required']);
        $this->assertSame('identifier of the object', $history['inputSchema']['properties']['id']['description']);
        $this->assertSame(['insert', 'update', 'remove', 'associate', 'dissociate'], $history['inputSchema']['properties']['types']['items']['enum']);
    }

    public function testInstructions(): void
    {
        $responses = $this->exchange([]);

        $this->assertSame(AuditorMcpServer::NAME, $responses[1]['result']['serverInfo']['name']);
        $this->assertStringContainsString('list_audited_entities', (string) $responses[1]['result']['instructions']);
    }

    public function testCallATool(): void
    {
        $responses = $this->exchange([
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_entity_history', 'arguments' => ['entity' => 'Post', 'id' => '1', 'limit' => 1]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'get_entity_history', 'arguments' => ['entity' => 'Comment', 'id' => '1']]],
        ]);

        $result = $responses[2]['result'];
        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame('T3', $result['structuredContent']['entries'][0]['transaction_id']);
        $this->assertTrue($result['structuredContent']['has_more']);
        $this->assertStringContainsString('bob (impersonated by admin)', (string) $result['content'][0]['text']);

        $error = $responses[3]['result'];
        $this->assertTrue($error['isError']);
        $this->assertStringContainsString('"Comment" is not an audited entity you can read', (string) $error['content'][0]['text']);
    }

    /**
     * Initializes a session, sends the messages and returns the responses by id.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return array<int, array<string, mixed>>
     */
    private function exchange(array $messages): array
    {
        $input = fopen('php://memory', 'w+');
        $file = tempnam(sys_get_temp_dir(), 'auditor-mcp');
        \assert(false !== $file);
        $output = fopen($file, 'w');
        \assert(false !== $input && false !== $output);

        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ...$messages,
        ];
        foreach ($messages as $message) {
            fwrite($input, json_encode($message, JSON_THROW_ON_ERROR)."\n");
        }

        rewind($input);

        AuditorMcpServer::create(new AuditTools(new InMemoryReader(Entries::blog())))->run(new StdioTransport($input, $output));

        $written = (string) file_get_contents($file);
        unlink($file);
        $responses = [];
        foreach (explode("\n", $written) as $line) {
            if ('' === mb_trim($line)) {
                continue;
            }

            $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            \assert(\is_array($response));
            if (isset($response['id']) && \is_int($response['id'])) {
                $responses[$response['id']] = $response;
            }
        }

        return $responses;
    }
}
