<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Mcp\Tests\Fixtures\InMemoryReader;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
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
    /**
     * @var array<int, string> the responses as written, by id
     */
    private array $lines = [];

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

        $search = $tools[4];
        $this->assertSame('search_entries', $search['name']);
        $this->assertSame(['http', 'console', 'messenger', 'agent', 'system'], $search['inputSchema']['properties']['origins']['items']['enum']);
        $this->assertSame(['field', 'value'], $search['inputSchema']['properties']['values']['items']['required']);
        $this->assertSame(['object', 'null'], $search['inputSchema']['properties']['extraData']['type']);
    }

    public function testCountNeedsStatistics(): void
    {
        $reader = new InMemoryReader(Entries::blog());
        $plain = new readonly class($reader) implements AuditReaderInterface {
            public function __construct(private InMemoryReader $reader) {}

            public function getReadableEntities(): array
            {
                return $this->reader->getReadableEntities();
            }

            public function find(EntryCriteria $criteria, int $limit = self::PAGE_SIZE, ?string $after = null): EntryPage
            {
                return $this->reader->find($criteria, $limit, $after);
            }
        };

        $responses = $this->exchange([['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']], new AuditTools($plain));

        $this->assertNotContains('count_entries', array_column($responses[2]['result']['tools'], 'name'));
        $this->assertNotContains('get_integrity_status', array_column($responses[2]['result']['tools'], 'name'));
        $this->assertCount(\count(AuditTools::TOOLS) - 2, $responses[2]['result']['tools']);
    }

    public function testCallWithValuesAndExtraData(): void
    {
        $responses = $this->exchange([
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'search_entries', 'arguments' => ['values' => [['field' => 'title', 'value' => 'Hello world', 'side' => 'old']]]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'search_entries', 'arguments' => ['extraData' => ['route' => 'post_new']]]],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'count_entries', 'arguments' => ['entities' => ['Post'], 'byDay' => true]]],
            ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'get_integrity_status', 'arguments' => ['entity' => 'Post']]],
        ], new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity()), new Options(exposeExtraData: true)));

        $this->assertSame(['T3'], array_column($responses[2]['result']['structuredContent']['entries'], 'transaction_id'));
        $this->assertSame(['T1'], array_column($responses[3]['result']['structuredContent']['entries'], 'transaction_id'));
        $count = $responses[4]['result']['structuredContent'];
        $this->assertSame(4, $count['entries']);
        $this->assertSame(['2026-12-01' => 1, '2026-12-02' => 1, '2026-12-03' => 1], $count['by_day']);
        $integrity = $responses[5]['result']['structuredContent']['statuses'][0];
        $this->assertSame('verified', $integrity['state']);
        $this->assertStringContainsString('"violations":{}', $this->lines[5] ?? '', 'an empty object');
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
    private function exchange(array $messages, ?AuditTools $tools = null): array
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

        AuditorMcpServer::create($tools ?? new AuditTools(new InMemoryReader(Entries::blog())))->run(new StdioTransport($input, $output));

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
                $this->lines[$response['id']] = $line;
            }
        }

        return $responses;
    }
}
