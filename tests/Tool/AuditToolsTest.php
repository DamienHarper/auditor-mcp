<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Tool;

use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Mcp\Tests\Fixtures\InMemoryReader;
use DH\Auditor\Mcp\Tool\AuditTools;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class AuditToolsTest extends TestCase
{
    public function testListAuditedEntities(): void
    {
        $result = $this->tools(denied: [Entries::USER])->listAuditedEntities();

        $this->assertSame(['entities' => [
            ['name' => Entries::POST, 'short_name' => 'Post'],
            ['name' => Entries::TAG, 'short_name' => 'Tag'],
        ]], $result->structuredContent);
        $this->assertSame("2 audited entities can be read:\n- App\\Entity\\Post\n- App\\Entity\\Tag", $this->text($result));
        $this->assertSame('No audited entity can be read.', $this->text(new AuditTools(new InMemoryReader([]))->listAuditedEntities()));
    }

    public function testEntityHistory(): void
    {
        $result = $this->tools()->getEntityHistory('Post', '1');
        $data = $this->data($result);

        $this->assertFalse($data['has_more']);
        $this->assertNull($data['next_cursor']);
        $this->assertSame(['update', 'update', 'associate', 'insert'], array_column($data['entries'], 'type'));
        $this->assertSame(['T3', 'T2', 'T1', 'T1'], array_column($data['entries'], 'transaction_id'));
        $this->assertStringStartsWith('4 entries (3 actions), most recent first:', $this->text($result));
        $this->assertArrayNotHasKey('ip', $data['entries'][0]['user'], 'The IP address is not exposed by default.');

        $titles = $this->data($this->tools()->getEntityHistory(Entries::POST, '1', types: ['update'], fields: ['body']));
        $this->assertSame(['T3'], array_column($titles['entries'], 'transaction_id'));

        $period = $this->data($this->tools()->getEntityHistory('post', '1', since: '2026-12-02', until: '2026-12-03T00:00:00Z'));
        $this->assertSame(['T2'], array_column($period['entries'], 'transaction_id'));
    }

    public function testPagination(): void
    {
        $tools = $this->tools();
        $first = $tools->getEntityHistory('Post', '1', limit: 1);
        $data = $this->data($first);

        $this->assertTrue($data['has_more']);
        $this->assertIsString($data['next_cursor']);
        $this->assertCount(1, $data['entries']);
        $this->assertStringContainsString('call again with cursor "'.$data['next_cursor'].'"', $this->text($first));

        $last = $this->data($tools->getEntityHistory('Post', '1', limit: 3, cursor: $data['next_cursor']));
        $this->assertSame(['T2', 'T1', 'T1'], array_column($last['entries'], 'transaction_id'), 'The last action is not split.');
        $this->assertFalse($last['has_more']);
    }

    public function testLimitsAreBounded(): void
    {
        $reader = new InMemoryReader(Entries::blog());
        $tools = new AuditTools($reader, new Options(defaultLimit: 2, maxLimit: 3));

        $this->assertCount(2, $this->data($tools->searchEntries(types: ['update']))['entries']);
        $this->assertCount(3, $this->data($tools->searchEntries(types: ['update'], limit: 1_000))['entries']);
    }

    public function testRootHistory(): void
    {
        $reader = new InMemoryReader(Entries::blog());
        $tools = new AuditTools($reader);
        $tools->getRootHistory('Post', '1', entities: ['Tag'], paths: ['post'], types: ['insert'], since: '2026-12-01');

        $criteria = $reader->calls[0];
        $this->assertSame(Entries::POST, $criteria->rootClass);
        $this->assertSame('1', $criteria->rootId);
        $this->assertSame([Entries::TAG], $criteria->entities);
        $this->assertSame(['post'], $criteria->rootPaths);
        $this->assertSame(['insert'], $criteria->types);
        $this->assertSame('2026-12-01', $criteria->since?->format('Y-m-d'));
    }

    public function testTransaction(): void
    {
        $result = $this->tools()->getTransaction('T1');

        $this->assertSame([Entries::TAG, Entries::POST, Entries::POST], array_column($this->data($result)['entries'], 'entity'));
        $this->assertStringStartsWith('3 entries (1 actions)', $this->text($result));
    }

    public function testSearchByUser(): void
    {
        $data = $this->data($this->tools()->searchEntries(userIds: ['2']));

        $this->assertSame(['T3', 'T2'], array_column($data['entries'], 'transaction_id'));
        $this->assertSame([], $this->data($this->tools()->searchEntries(entities: ['Tag'], userIds: ['2']))['entries']);
        $this->assertSame('No entry found.', $this->text($this->tools()->searchEntries(userIds: ['42'])));
    }

    public function testDiffBetween(): void
    {
        $result = $this->tools()->diffBetween('Post', '1');
        $data = $this->data($result);

        $this->assertSame(4, $data['entries_read']);
        $this->assertTrue($data['created']);
        $this->assertFalse($data['removed']);
        $this->assertSame(1, $data['association_changes']);
        $this->assertSame([
            'body' => ['old' => null, 'new' => str_repeat('x', 40), 'changes' => 2],
            'title' => ['old' => null, 'new' => 'Hello, world', 'changes' => 3],
        ], $data['fields']);
        $this->assertStringContainsString('- title: null → "Hello, world" (3 changes)', $this->text($result));

        $period = $this->data($this->tools()->diffBetween('Post', '1', since: '2026-12-02'));
        $this->assertFalse($period['created']);
        $this->assertSame(['old' => 'Hello', 'new' => 'Hello, world', 'changes' => 2], $period['fields']['title']);

        $removed = $this->data($this->tools()->diffBetween('Tag', '3'));
        $this->assertTrue($removed['removed']);
        $this->assertSame(['old' => null, 'new' => 'php', 'changes' => 1], $removed['fields']['name']);

        $this->assertSame('No entry for this object over the period.', $this->text($this->tools()->diffBetween('Post', '99')));
    }

    public function testDiffBetweenIsBounded(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog()), new Options(defaultLimit: 1, maxLimit: 1, maxDiffEntries: 2));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('More than 2 entries changed this object');

        $tools->diffBetween('Post', '1');
    }

    public function testRedactionReachesTextAndData(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog()), new Options(exposeUsername: false, redactedFields: ['email']));
        $result = $tools->getEntityHistory('User', '1');

        $this->assertStringNotContainsString('alice', $this->text($result));
        $this->assertStringNotContainsString('example', $this->text($result));
        $this->assertSame(['old' => Options::REDACTED, 'new' => Options::REDACTED], $this->data($result)['entries'][0]['changes']['email']);
        $this->assertSame(['id' => '1', 'class' => 'App\Entity\User', 'firewall' => 'main'], $this->data($result)['entries'][0]['user']);

        $diff = $this->data($tools->diffBetween('User', '1'));
        $this->assertSame(['old' => Options::REDACTED, 'new' => Options::REDACTED, 'changes' => 1], $diff['fields']['email']);
    }

    public function testEntityResolution(): void
    {
        $tools = new AuditTools(new InMemoryReader([...Entries::blog(), Entries::entry('insert', 'Other\Post', '1', [], 'T9', '2026-12-01 10:00:00')]));

        $this->assertSame(Entries::TAG, $tools->resolveEntity('\App\Entity\Tag'));
        $this->assertSame(Entries::TAG, $tools->resolveEntity(' tag '));
        $this->assertSame(Entries::POST, $tools->resolveEntity(Entries::POST));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"Post" is ambiguous: use one of App\Entity\Post, Other\Post.');

        $tools->resolveEntity('Post');
    }

    public function testUnknownEntity(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"Comment" is not an audited entity you can read: call list_audited_entities.');

        $this->tools()->getEntityHistory('Comment', '1');
    }

    public function testDeniedEntityLooksUnknown(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is not an audited entity you can read');

        $this->tools(denied: [Entries::USER])->getEntityHistory(Entries::USER, '1');
    }

    public function testInvalidDate(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"yesterday-ish" is not a valid date for "since"');

        $this->tools()->searchEntries(since: 'yesterday-ish');
    }

    public function testInvalidCriteriaAndCursorBecomeToolErrors(): void
    {
        try {
            $this->tools()->searchEntries(since: '2026-12-02', until: '2026-12-01');
            $this->fail('An exception was expected.');
        } catch (ToolCallException $toolCallException) {
            $this->assertStringContainsString('"since" date must be before', $toolCallException->getMessage());
        }

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Invalid history cursor');

        $this->tools()->searchEntries(cursor: 'nope');
    }

    /**
     * @param list<string> $denied
     */
    private function tools(array $denied = []): AuditTools
    {
        return new AuditTools(new InMemoryReader(Entries::blog(), $denied));
    }

    private function text(CallToolResult $result): string
    {
        $this->assertCount(1, $result->content);
        $this->assertInstanceOf(TextContent::class, $result->content[0]);

        return $result->content[0]->text;
    }

    /**
     * @return array<string, mixed>
     */
    private function data(CallToolResult $result): array
    {
        $this->assertFalse($result->isError);
        $this->assertIsArray($result->structuredContent);

        return $result->structuredContent;
    }
}
