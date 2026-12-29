<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Tool;

use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Mcp\Tests\Fixtures\InMemoryReader;
use DH\Auditor\Mcp\Tests\Fixtures\Model\Animal;
use DH\Auditor\Mcp\Tests\Fixtures\Model\Dog;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use DH\Auditor\Reader\ValueSide;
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

    public function testADirectEntryIsToldApart(): void
    {
        $direct = Entry::fromArray([
            'id' => 100,
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => '1',
            'transaction_id' => 'T9',
            'diffs' => json_encode(['source' => ['id' => '1', 'class' => Entries::POST, 'label' => 'P', 'table' => 'post'], 'changes' => ['title' => ['old' => 'A', 'new' => 'B']], 'direct' => true], JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('UTC')),
            'entity' => Entries::POST,
        ]);
        $result = new AuditTools(new InMemoryReader([...Entries::blog(), $direct]))->getEntityHistory('Post', '1', limit: 1);

        $this->assertSame([true], array_column($this->data($result)['entries'], 'direct'), 'The flag survives the redaction.');
        $this->assertStringContainsString('title "A" → "B" (SQL statement run outside of the ORM)', $this->text($result));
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

    public function testCriteriaReachTheReader(): void
    {
        $reader = new InMemoryReader(Entries::blog());
        $tools = new AuditTools($reader, new Options(exposeExtraData: true));
        $tools->searchEntries(origins: ['console'], impersonated: true, impersonatorId: ' 9 ', values: [['field' => 'title', 'value' => 42, 'side' => 'old']], extraData: ['route' => 'post_new']);

        $criteria = $reader->calls[0];
        $this->assertSame(['console'], $criteria->origins);
        $this->assertFalse($criteria->anonymous);
        $this->assertTrue($criteria->impersonated);
        $this->assertSame('9', $criteria->impersonatorId);
        $this->assertCount(1, $criteria->fieldValues);
        $this->assertSame('title', $criteria->fieldValues[0]->field);
        $this->assertSame(42, $criteria->fieldValues[0]->value);
        $this->assertSame(ValueSide::Old, $criteria->fieldValues[0]->side);
        $this->assertSame(['route' => 'post_new'], $criteria->extraData);

        $tools->getEntityHistory('Post', '1', userIds: ['2'], origins: ['http']);
        $this->assertSame(['2'], $reader->calls[1]->blameIds, 'The second call tells whether the object is deleted.');
        $this->assertSame(['http'], $reader->calls[1]->origins);

        $tools->getRootHistory('Post', '1', fields: ['title'], userIds: ['1'], impersonated: true);
        $this->assertSame(['title'], $reader->calls[3]->changedFields);
        $this->assertSame(['1'], $reader->calls[3]->blameIds);
        $this->assertTrue($reader->calls[3]->impersonated);

        $tools->searchEntries(anonymous: true);
        $this->assertTrue($reader->calls[4]->anonymous);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The entries made without user have no impersonator.');

        $tools->searchEntries(anonymous: true, impersonated: true);
    }

    public function testBlameCriteria(): void
    {
        $tools = new AuditTools(new InMemoryReader([
            ...Entries::blog(),
            Entries::entry('insert', Entries::POST, '2', ['title' => ['old' => null, 'new' => 'Imported']], 'T6', '2026-12-06 10:00:00', ['via' => ['type' => 'console', 'name' => 'app:import']]),
        ]));

        $this->assertSame(['T6'], array_column($this->data($tools->searchEntries(origins: ['console']))['entries'], 'transaction_id'));
        $this->assertSame(['T6'], array_column($this->data($tools->searchEntries(anonymous: true))['entries'], 'transaction_id'));
        $this->assertSame('console', $this->data($tools->searchEntries(anonymous: true))['entries'][0]['origin']);
        $this->assertSame(['T3', 'T2'], array_column($this->data($tools->searchEntries(impersonated: true))['entries'], 'transaction_id'));
        $this->assertSame(['T3', 'T2'], array_column($this->data($tools->searchEntries(impersonatorId: '9'))['entries'], 'transaction_id'));
        $this->assertSame([], $this->data($tools->searchEntries(impersonatorId: '2'))['entries']);
    }

    public function testValues(): void
    {
        $this->assertSame(['T2'], array_column($this->data($this->tools()->searchEntries(values: [['field' => 'title', 'value' => 'Hello world']]))['entries'], 'transaction_id'));
        $this->assertSame(['T3'], array_column($this->data($this->tools()->getEntityHistory('Post', '1', values: [['field' => 'title', 'value' => 'Hello world', 'side' => 'old']]))['entries'], 'transaction_id'));
        $this->assertSame([], $this->data($this->tools()->searchEntries(values: [['field' => 'title', 'value' => 'Hello world'], ['field' => 'title', 'value' => 'Hello', 'side' => 'new']]))['entries'], 'All the values must match.');
    }

    public function testInvalidValues(): void
    {
        foreach ([
            [['value' => 'x']],
            [['field' => 'title', 'value' => ['x']]],
            ['title'],
        ] as $values) {
            try {
                $this->tools()->searchEntries(values: $values);
                $this->fail('An exception was expected.');
            } catch (ToolCallException $toolCallException) {
                $this->assertStringContainsString('Each item of "values" must hold', $toolCallException->getMessage());
            }
        }

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The "side" of a value must be "old" or "new".');

        $this->tools()->searchEntries(values: [['field' => 'title', 'value' => 'x', 'side' => 'before']]);
    }

    public function testRedactedFieldsCannotBeSearched(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog()), new Options(redactedFields: [Entries::USER.'::email', 'body']));

        foreach ([
            static fn (): CallToolResult => $tools->searchEntries(values: [['field' => 'email', 'value' => 'alice@example.org']]),
            static fn (): CallToolResult => $tools->searchEntries(entities: ['User'], values: [['field' => 'email', 'value' => 'alice@example.org']]),
            static fn (): CallToolResult => $tools->getEntityHistory('Post', '1', values: [['field' => 'body', 'value' => 'First body']]),
            static fn (): CallToolResult => $tools->countEntries(values: [['field' => 'body', 'value' => 'First body']]),
        ] as $call) {
            try {
                $call();
                $this->fail('An exception was expected.');
            } catch (ToolCallException $toolCallException) {
                $this->assertStringContainsString('are redacted: they cannot be searched', $toolCallException->getMessage());
            }
        }

        $this->assertSame([], $this->data($tools->searchEntries(entities: ['Post'], values: [['field' => 'email', 'value' => 'alice@example.org']]))['entries'], 'Another entity can be searched by the field.');
    }

    public function testValueSearchCanBeDisabled(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog()), new Options(valueSearch: false));
        $this->assertCount(7, $this->data($tools->searchEntries(values: []))['entries'], 'No value criterion.');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Searching by value is disabled on this server.');

        $tools->searchEntries(values: [['field' => 'title', 'value' => 'Hello']]);
    }

    public function testExtraDataSearchNeedsTheExtraData(): void
    {
        $exposed = new AuditTools(new InMemoryReader(Entries::blog()), new Options(exposeExtraData: true));
        $this->assertSame(['T1'], array_column($this->data($exposed->searchEntries(extraData: ['route' => 'post_new']))['entries'], 'transaction_id'));
        $this->assertSame([], $this->data($exposed->searchEntries(extraData: ['route' => 'post_edit']))['entries']);

        try {
            $exposed->searchEntries(extraData: ['route' => ['post_new']]);
            $this->fail('An exception was expected.');
        } catch (ToolCallException $toolCallException) {
            $this->assertStringContainsString('must be strings, numbers or booleans', $toolCallException->getMessage());
        }

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The extra data is not exposed on this server: it cannot be searched.');

        $this->tools()->searchEntries(extraData: ['route' => 'post_new']);
    }

    public function testDeletedObject(): void
    {
        $tag = $this->tools()->getEntityHistory('Tag', '3', types: ['insert']);
        $this->assertTrue($this->data($tag)['deleted'], 'Whatever the entries read.');
        $this->assertStringStartsWith("The object is deleted: its last action removed it.\n1 entries (1 actions)", $this->text($tag));

        $post = $this->tools()->getEntityHistory('Post', '1');
        $this->assertFalse($this->data($post)['deleted']);
        $this->assertStringNotContainsString('deleted', $this->text($post));

        $this->assertFalse($this->data($this->tools()->getEntityHistory('Post', '99'))['deleted']);

        $reader = new InMemoryReader(Entries::blog());
        $tools = new AuditTools($reader);
        $next = $this->data($tools->getEntityHistory('Tag', '3', limit: 1))['next_cursor'];
        $this->assertIsString($next);
        $calls = \count($reader->calls);
        $this->assertArrayNotHasKey('deleted', $this->data($tools->getEntityHistory('Tag', '3', limit: 1, cursor: $next)), 'Told on the first page only.');
        $this->assertCount($calls + 1, $reader->calls, 'One read for a next page.');

        try {
            $tools->getEntityHistory('Tag', '3', since: 'soon');
            $this->fail('An exception was expected.');
        } catch (ToolCallException) {
            $this->assertCount($calls + 1, $reader->calls, 'Nothing is read for an invalid call.');
        }
    }

    public function testSearchedValuesAreNoLongerThanTheValuesShown(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog()), new Options(maxValueLength: 10, exposeExtraData: true));
        $this->assertSame([], $this->data($tools->searchEntries(values: [['field' => 'body', 'value' => str_repeat('y', 10)]]))['entries']);

        foreach ([
            static fn (): CallToolResult => $tools->searchEntries(values: [['field' => 'body', 'value' => str_repeat('x', 40)]]),
            static fn (): CallToolResult => $tools->searchEntries(extraData: ['route' => str_repeat('x', 11)]),
        ] as $call) {
            try {
                $call();
                $this->fail('An exception was expected.');
            } catch (ToolCallException $toolCallException) {
                $this->assertStringContainsString('cannot be longer than 10 characters', $toolCallException->getMessage());
            }
        }

        $unbounded = new AuditTools(new InMemoryReader(Entries::blog()), new Options(maxValueLength: 0));
        $this->assertSame(['T3'], array_column($this->data($unbounded->searchEntries(values: [['field' => 'body', 'value' => str_repeat('x', 40)]]))['entries'], 'transaction_id'));
    }

    public function testAFieldRedactedInASubclassCannotBeSearchedThroughItsParent(): void
    {
        $tools = new AuditTools(new InMemoryReader([
            Entries::entry('insert', Animal::class, '1', ['name' => ['old' => null, 'new' => 'Generic']], 'A1', '2026-12-01 10:00:00'),
            Entries::entry('insert', Dog::class, '2', ['name' => ['old' => null, 'new' => 'Rex']], 'A2', '2026-12-02 10:00:00'),
        ]), new Options(redactedFields: [Dog::class.'::name']));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The values of "name" are redacted');

        $tools->searchEntries(entities: ['Animal'], values: [['field' => 'name', 'value' => 'Rex']]);
    }

    public function testDiffBetweenActionsOfALongHistory(): void
    {
        $entries = [];
        for ($day = 1; $day <= 9; ++$day) {
            $entries[] = Entries::entry('update', Entries::POST, '5', ['views' => ['old' => $day - 1, 'new' => $day]], 'V'.$day, \sprintf('2026-11-0%d 10:00:00', $day));
        }

        $tools = new AuditTools(new InMemoryReader($entries), new Options(defaultLimit: 2, maxLimit: 2, maxDiffEntries: 3));

        $data = $this->data($tools->diffBetween('Post', '5', fromTransaction: 'V4', toTransaction: 'V6'));
        $this->assertSame(2, $data['entries_read']);
        $this->assertSame(['old' => 4, 'new' => 6, 'changes' => 2], $data['fields']['views']);

        $this->assertSame(['old' => 7, 'new' => 9, 'changes' => 2], $this->data($tools->diffBetween('Post', '5', fromTransaction: 'V7'))['fields']['views']);
        $this->assertSame(['old' => 0, 'new' => 2, 'changes' => 2], $this->data($tools->diffBetween('Post', '5', toTransaction: 'V2'))['fields']['views']);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('narrow it with "since" and "until", or "fromTransaction" and "toTransaction"');

        $tools->diffBetween('Post', '5');
    }

    public function testDiffBetweenActions(): void
    {
        $tools = $this->tools();

        $first = $this->data($tools->diffBetween('Post', '1', fromTransaction: 'T1', toTransaction: 'T2'));
        $this->assertSame(1, $first['entries_read']);
        $this->assertSame('T1', $first['from_transaction']);
        $this->assertSame(['title' => ['old' => 'Hello', 'new' => 'Hello world', 'changes' => 1]], $first['fields']);
        $this->assertFalse($first['created'], 'The changes of the first action are left out.');

        $this->assertSame(['T3'], array_keys(array_flip(array_column($this->data($tools->getTransaction('T3'))['entries'], 'transaction_id'))));
        $last = $this->data($tools->diffBetween('Post', '1', fromTransaction: 'T2'));
        $this->assertSame(1, $last['entries_read']);
        $this->assertSame(['old' => 'Hello world', 'new' => 'Hello, world', 'changes' => 1], $last['fields']['title']);

        $upTo = $this->data($tools->diffBetween('Post', '1', toTransaction: 'T2'));
        $this->assertSame(3, $upTo['entries_read']);
        $this->assertTrue($upTo['created']);
        $this->assertSame(['old' => null, 'new' => 'Hello world', 'changes' => 2], $upTo['fields']['title']);

        foreach ([
            ['T2', 'T2', 'must be two different actions'],
            ['T3', 'T2', 'must be an action older than'],
            ['T9', null, '"T9" is not an action of this object'],
            [null, 'T4', '"T4" is not an action of this object'],
        ] as [$from, $to, $message]) {
            try {
                $tools->diffBetween('Post', '1', fromTransaction: $from, toTransaction: $to);
                $this->fail('An exception was expected.');
            } catch (ToolCallException $toolCallException) {
                $this->assertStringContainsString($message, $toolCallException->getMessage());
            }
        }
    }

    public function testDiffBetweenTellsADeletedObject(): void
    {
        $removed = $this->tools()->diffBetween('Tag', '3');
        $data = $this->data($removed);
        $this->assertTrue($data['deleted']);
        $this->assertStringContainsString('The object was deleted during the period.', $this->text($removed));
        $this->assertStringNotContainsString('The object is deleted.', $this->text($removed), 'Said once.');
        $this->assertFalse($this->data($this->tools()->diffBetween('Post', '1'))['deleted']);

        $period = $this->tools()->diffBetween('Tag', '3', until: '2026-12-02');
        $this->assertFalse($this->data($period)['removed']);
        $this->assertTrue($this->data($period)['deleted']);
        $this->assertStringContainsString('The object is deleted.', $this->text($period));
        $this->assertStringContainsString('The object is deleted.', $this->text($this->tools()->diffBetween('Tag', '3', since: '2026-12-10')));
    }

    public function testCount(): void
    {
        $result = $this->tools()->countEntries();
        $data = $this->data($result);

        $this->assertSame(7, $data['entries']);
        $this->assertSame(5, $data['actions']);
        $this->assertSame([
            Entries::POST => ['entries' => 4, 'actions' => 3],
            Entries::TAG => ['entries' => 2, 'actions' => 2],
            Entries::USER => ['entries' => 1, 'actions' => 1],
        ], (array) $data['entities'], 'An object: a JSON object even when empty.');
        $this->assertArrayNotHasKey('by_day', $data);
        $this->assertStringStartsWith("7 entries (5 actions).\n- App\\Entity\\Post: 4 entries (3 actions)", $this->text($result));

        $byDay = $this->tools()->countEntries(entities: ['Post'], id: '1', userIds: ['2'], byDay: true);
        $this->assertSame(['2026-12-02' => 1, '2026-12-03' => 1], (array) $this->data($byDay)['by_day']);
        $this->assertStringEndsWith("Actions by day:\n- 2026-12-02: 1\n- 2026-12-03: 1", $this->text($byDay));

        $none = $this->tools()->countEntries(userIds: ['42'], byDay: true);
        $this->assertInstanceOf(\stdClass::class, $this->data($none)['entities']);
        $this->assertSame([], (array) $this->data($none)['entities']);
        $this->assertStringEndsWith('No action by day.', $this->text($none));
    }

    public function testCountOfAnObjectNeedsOneEntity(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"id" needs exactly one entity in "entities".');

        $this->tools()->countEntries(id: '1');
    }

    public function testCountNeedsStatistics(): void
    {
        $inner = new InMemoryReader(Entries::blog());
        $tools = new AuditTools(new readonly class($inner) implements AuditReaderInterface {
            public function __construct(private InMemoryReader $reader) {}

            public function getReadableEntities(): array
            {
                return $this->reader->getReadableEntities();
            }

            public function find(EntryCriteria $criteria, int $limit = self::PAGE_SIZE, ?string $after = null): EntryPage
            {
                return $this->reader->find($criteria, $limit, $after);
            }
        });

        $this->assertArrayNotHasKey('count_entries', $tools->available());
        $this->assertArrayHasKey('count_entries', $this->tools()->available());

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('This audit log cannot count its entries.');

        $tools->countEntries();
    }

    public function testIntegrityStatusOfTheChainedEntities(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity()));

        $result = $tools->getIntegrityStatus();

        $this->assertSame(
            "- App\\Entity\\Post (post_audit): intact at the last verification, 2026-12-06T03:00:00+00:00 (5 entries); last sealed 2026-12-05T00:00:00+00:00; 2 entries written since.\n"
            .'- App\Entity\User (user_audit): 1 violation at the last verification, 2026-12-06T03:00:00+00:00 (modified_entry 1); record unsigned; notices: unchained_entries 2; latest run 2026-12-07T03:00:00+00:00; no seal (never sealed, or the last seal cannot be read or does not verify); 1 entry in all.',
            $this->text($result),
        );
        $statuses = $result->structuredContent['statuses'] ?? null;
        $this->assertIsArray($statuses);
        $this->assertSame([Entries::POST, Entries::USER], array_column($statuses, 'entity'));
        $this->assertSame(['verified', 'failed'], array_column($statuses, 'state'));
        $this->assertSame(['2026-12-06T03:00:00+00:00', '2026-12-07T03:00:00+00:00'], array_column($statuses, 'last_run_at'));
        $this->assertInstanceOf(\stdClass::class, $statuses[0]['last_verification']['violations'], 'an object, also when empty');
        $this->assertSame([], get_object_vars($statuses[0]['last_verification']['violations']));
        $this->assertSame(['sealed_at' => '2026-12-05T00:00:00+00:00', 'entry_id' => 5, 'timestamped' => false], $statuses[0]['last_seal']);
        $this->assertSame('valid', $statuses[0]['last_verification']['signature']);

        $json = json_encode($result->structuredContent, JSON_THROW_ON_ERROR);
        foreach ([str_repeat('a', 64), '"key_id"', '"signature":"s"', 'ed25519'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, 'no hash, key or signature');
        }
    }

    public function testIntegrityStatusOfOneEntity(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity()));

        $this->assertSame([Entries::POST], array_column($tools->getIntegrityStatus('post')->structuredContent['statuses'] ?? [], 'entity'));

        $result = $tools->getIntegrityStatus('Tag');
        $this->assertSame('The audit table of App\Entity\Tag is not chained: integrity is not enabled for it.', $this->text($result));
        $this->assertSame(['statuses' => []], $result->structuredContent);
    }

    public function testIntegrityStatusStates(): void
    {
        $verified = Entries::integrity()[Entries::POST];
        $statuses = [
            Entries::POST => new IntegrityStatus(Entries::POST, 'post_audit', $verified->lastVerification, SignatureStatus::Invalid, $verified->lastSeal, IntegrityStatus::UNSEALED_COUNT_LIMIT + 1, true),
            // a run whose record cannot be read
            Entries::USER => new IntegrityStatus(Entries::USER, 'user_audit', lastRunAt: new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC'))),
        ];
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: $statuses));

        $this->assertSame(
            "- App\\Entity\\Post (post_audit): last verification record not trusted (signature invalid: the record was changed after it was signed, or written outside the application): treat the table as not verified, and check its verification records; last sealed 2026-12-05T00:00:00+00:00; more than 10000 entries written since; an adoption of older entries is in progress.\n"
            .'- App\Entity\User (user_audit): never verified; latest run 2026-12-06T03:00:00+00:00; no seal (never sealed, or the last seal cannot be read or does not verify); 0 entries in all.',
            $this->text($tools->getIntegrityStatus()),
        );
        $this->assertSame(['verified_at' => '2026-12-06T03:00:00+00:00', 'signature' => 'invalid'], $tools->getIntegrityStatus()->structuredContent['statuses'][0]['last_verification'] ?? null, 'what an untrusted record claims is left out');
    }

    public function testARecordSignedWithAnUnsupportedAlgorithmIsNotTrusted(): void
    {
        $verified = Entries::integrity()[Entries::POST];
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: [Entries::POST => new IntegrityStatus(Entries::POST, 'post_audit', $verified->lastVerification, SignatureStatus::UnsupportedAlgorithm)]));

        $this->assertStringContainsString('last verification record not trusted (signature unsupported_algorithm: written by a newer version, or outside the application): treat the table as not verified', $this->text($tools->getIntegrityStatus()));
    }

    public function testIntegrityStatusTellsARecordNotCheckedAndAFailureWithoutCounts(): void
    {
        $at = new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC'));
        $statuses = [
            Entries::POST => new IntegrityStatus(Entries::POST, 'post_audit', new VerificationRecord('post_audit', $at, true, 0, 1, 1, str_repeat('a', 64), keyId: 'k', signature: 's', algorithm: 'ed25519')),
            Entries::USER => new IntegrityStatus(Entries::USER, 'user_audit', new VerificationRecord('user_audit', $at, false, 3, 1, 1, str_repeat('a', 64))),
        ];
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: $statuses));

        $this->assertSame(
            "- App\\Entity\\Post (post_audit): intact at the last verification, 2026-12-06T03:00:00+00:00 (1 entry); record signature not checked (no key); no seal (never sealed, or the last seal cannot be read or does not verify); 0 entries in all.\n"
            .'- App\Entity\User (user_audit): 3 violations at the last verification, 2026-12-06T03:00:00+00:00; record unsigned; no seal (never sealed, or the last seal cannot be read or does not verify); 0 entries in all.',
            $this->text($tools->getIntegrityStatus()),
        );
    }

    public function testIntegrityStatusThatCannotBeRead(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity(), unreadable: [Entries::POST]));

        $this->assertSame([Entries::USER], array_column($tools->getIntegrityStatus()->structuredContent['statuses'] ?? [], 'entity'));

        try {
            $tools->getIntegrityStatus('Post');
            $this->fail('An error is expected.');
        } catch (ToolCallException $exception) {
            $this->assertSame('The integrity status of "App\Entity\Post" cannot be read.', $exception->getMessage(), 'the message of the reader');
        }

        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity(), unreadable: [Entries::POST, Entries::USER]));
        $this->assertSame('No audit table you can read has an integrity status: integrity is not enabled, or the status of a table cannot be read (get_integrity_status with its entity tells).', $this->text($tools->getIntegrityStatus()));
    }

    public function testIntegrityStatusCanBeLeftOut(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: Entries::integrity()), new Options(integrityStatus: false));

        $this->assertArrayNotHasKey('get_integrity_status', $tools->available());
        $this->assertArrayHasKey('count_entries', $tools->available());

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('This audit log does not tell its integrity.');

        $tools->getIntegrityStatus();
    }

    public function testIntegrityStatusFromTheLastSealOfATimestampedSeal(): void
    {
        $hash = str_repeat('a', 64);
        $at = new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC'));
        $record = new VerificationRecord('post_audit', $at, true, 0, 2, 5, $hash, notices: ['late_timestamps' => 1], fromLastSeal: true, firstEntryId: 1);
        $seal = new Checkpoint('post_audit', CheckpointKind::Seal, 5, $hash, null, $at, timestamps: [new Timestamp(Timestamp::RFC3161, 'https://tsa.example', 'dG9rZW4=')]);
        $statuses = [
            Entries::POST => new IntegrityStatus(Entries::POST, 'post_audit', $record, SignatureStatus::Unsigned, $seal),
            Entries::USER => new IntegrityStatus(Entries::USER, 'user_audit', new VerificationRecord('user_audit', $at, true, 0, 2, 5, $hash), SignatureStatus::UnknownKey),
        ];
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), statuses: $statuses));

        $result = $tools->getIntegrityStatus();

        $this->assertSame(
            "- App\\Entity\\Post (post_audit): intact at the last verification, 2026-12-06T03:00:00+00:00 (2 entries, from the last seal); record unsigned; notices: late_timestamps 1; last sealed 2026-12-06T03:00:00+00:00 (with a timestamp token, not checked here); 0 entries written since.\n"
            .'- App\Entity\User (user_audit): last verification record not trusted (signature unknown_key: signed with a key that is not among the verify keys, or written outside the application): treat the table as not verified, and check its verification records; no seal (never sealed, or the last seal cannot be read or does not verify); 0 entries in all.',
            $this->text($result),
        );
        $notices = $result->structuredContent['statuses'][0]['last_verification']['notices'] ?? null;
        $this->assertInstanceOf(\stdClass::class, $notices);
        $this->assertSame(['late_timestamps' => 1], get_object_vars($notices));
        $this->assertTrue($result->structuredContent['statuses'][0]['last_seal']['timestamped'] ?? null);
    }

    public function testIntegrityStatusFollowsTheAccessRules(): void
    {
        $tools = new AuditTools(new InMemoryReader(Entries::blog(), [Entries::USER], Entries::integrity()));

        $this->assertSame([Entries::POST], array_column($tools->getIntegrityStatus()->structuredContent['statuses'] ?? [], 'entity'));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"User" is not an audited entity you can read: call list_audited_entities.');

        $tools->getIntegrityStatus('User');
    }

    public function testNoChainedTable(): void
    {
        $result = $this->tools()->getIntegrityStatus();

        $this->assertSame('No audit table you can read has an integrity status: integrity is not enabled, or the status of a table cannot be read (get_integrity_status with its entity tells).', $this->text($result));
        $this->assertSame(['statuses' => []], $result->structuredContent);
    }

    public function testIntegrityStatusNeedsAnIntegrityReader(): void
    {
        $inner = new InMemoryReader(Entries::blog());
        $tools = new AuditTools(new readonly class($inner) implements AuditReaderInterface {
            public function __construct(private InMemoryReader $reader) {}

            public function getReadableEntities(): array
            {
                return $this->reader->getReadableEntities();
            }

            public function find(EntryCriteria $criteria, int $limit = self::PAGE_SIZE, ?string $after = null): EntryPage
            {
                return $this->reader->find($criteria, $limit, $after);
            }
        });

        $this->assertArrayNotHasKey('get_integrity_status', $tools->available());
        $this->assertArrayHasKey('get_integrity_status', $this->tools()->available());

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('This audit log does not tell its integrity.');

        $tools->getIntegrityStatus();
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
