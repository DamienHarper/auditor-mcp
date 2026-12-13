<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Mcp\Tests\Fixtures\InMemoryReader;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The server over Streamable HTTP without sessions: each request is served by a new server, as with PHP-FPM.
 *
 * @internal
 */
#[Small]
final class HttpTransportTest extends TestCase
{
    public function testEachRequestIsServedOnItsOwn(): void
    {
        $initialize = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']]]);
        $this->assertSame(200, $initialize->getStatusCode());
        $this->assertFalse($initialize->hasHeader('Mcp-Session-Id'), 'No session: nothing to share between workers.');
        $this->assertSame('auditor', $this->decode($initialize)['result']['serverInfo']['name']);

        $call = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'search_entries', 'arguments' => ['userIds' => ['2']]]]);
        $this->assertSame(200, $call->getStatusCode());
        $this->assertSame(['T3', 'T2'], array_column($this->decode($call)['result']['structuredContent']['entries'], 'transaction_id'));
    }

    /**
     * @param array<string, mixed> $message
     */
    private function post(array $message): ResponseInterface
    {
        $factory = new Psr17Factory();
        $request = new ServerRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-11-25',
        ], json_encode($message, JSON_THROW_ON_ERROR));

        $response = AuditorMcpServer::create(new AuditTools(new InMemoryReader(Entries::blog())))->run(new StreamableHttpTransport($request, $factory, $factory));
        $this->assertInstanceOf(ResponseInterface::class, $response);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        if (str_starts_with($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $body, $matches);
            $body = $matches[1] ?? '';
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        \assert(\is_array($decoded));

        return $decoded;
    }
}
