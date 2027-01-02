<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Output;

use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Mcp\Output\PlainHistoryDescriber;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Model\Entry;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class PlainHistoryDescriberTest extends TestCase
{
    public function testLines(): void
    {
        $items = new HistoryGrouper()->group(array_reverse(Entries::blog()));
        $describer = new PlainHistoryDescriber();
        $lines = \array_map($describer->describe(...), $items);

        $this->assertSame([
            '2026-12-05 08:00:00 UTC · alice · User#1: email "alice@example.com" → "alice@example.org"',
            '2026-12-04 12:00:00 UTC · alice · deleted Tag#3',
            '2026-12-03 09:00:00 UTC · bob (impersonated by admin) · Post#1: body "First body" → "xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"; Post#1: title "Hello world" → "Hello, world"',
            '2026-12-02 09:00:00 UTC · bob (impersonated by admin) · Post#1: title "Hello" → "Hello world"',
        ], \array_slice($lines, 0, 4));
        $this->assertStringStartsWith('2026-12-01 10:00:00 UTC · alice · ', $lines[4]);
        $this->assertStringContainsString('created Post#1', $lines[4]);
        $this->assertStringContainsString('created Tag#3', $lines[4]);
        $this->assertStringContainsString('Post#1 «Hello»: added Tag#3 «php» to tags', $lines[4]);
    }

    public function testSystemAndContext(): void
    {
        $entry = Entries::entry('update', Entries::POST, '1', ['title' => ['old' => null, 'new' => 'A'], 'body' => ['old' => 'B', 'new' => null]], 'T9', '2026-12-01 10:00:00', ['via' => ['type' => 'import', 'label' => 'Import #42']]);
        $line = new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$entry])[0]);

        $this->assertSame('2026-12-01 10:00:00 UTC · system via Import #42 · Post#1: cleared body (was "B"); Post#1: set title to "A"', $line);

        $byAgent = Entries::entry('update', Entries::POST, '1', ['title' => ['old' => 'A', 'new' => 'B']], 'T9', '2026-12-01 10:00:00', ['username' => 'alice', 'via' => ['type' => 'agent', 'label' => 'support', 'data' => ['tool' => 'rename_post']]]);
        $this->assertSame('2026-12-01 10:00:00 UTC · alice via the agent support · Post#1: title "A" → "B"', new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$byAgent])[0]));

        foreach ([
            'alice reverting the transaction T1' => ['label' => 'T1', 'data' => ['transactions' => ['T1'], 'origin' => 'console']],
            'alice via the agent support reverting the transaction T1 and 2 more' => ['label' => 'T1', 'data' => ['transactions' => ['T1', 'T2', 'T3'], 'origin' => 'agent', 'agent' => 'support']],
        ] as $author => $via) {
            $revert = Entries::entry('remove', Entries::POST, '1', [], 'T9', '2026-12-01 10:00:00', ['username' => 'alice', 'via' => ['type' => 'revert'] + $via]);
            $this->assertSame('2026-12-01 10:00:00 UTC · '.$author.' · deleted Post#1', new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$revert])[0]));
        }

        $byId = Entries::entry('remove', Entries::POST, '2', [], 'T10', '2026-12-01 10:00:00', ['id' => '7']);
        $this->assertSame('2026-12-01 10:00:00 UTC · user #7 · deleted Post#2', new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$byId])[0]));
    }

    public function testADirectQuery(): void
    {
        $direct = Entry::fromArray([
            'id' => 1,
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => '1',
            'transaction_id' => 'T9',
            'diffs' => json_encode(['source' => ['id' => '1', 'class' => Entries::POST, 'label' => 'P', 'table' => 'post'], 'changes' => ['title' => ['old' => 'A', 'new' => 'B']], 'direct' => true], JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
            'entity' => Entries::POST,
        ]);
        $other = Entries::entry('update', Entries::POST, '2', ['title' => ['old' => 'C', 'new' => 'D']], 'T9', '2026-12-01 10:00:00');

        $this->assertSame(
            '2026-12-01 10:00:00 UTC · system · Post#2: title "C" → "D"; Post#1 «P»: title "A" → "B" (SQL statement run outside of the ORM)',
            new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$direct, $other])[0]),
            'The note follows the changes when one entry of the action is direct.',
        );
        $this->assertStringNotContainsString('outside of the ORM', new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$other])[0]));

        $unchanged = Entry::fromArray(['id' => 2, 'schema_version' => 2, 'type' => 'update', 'object_id' => '1', 'transaction_id' => 'T10', 'diffs' => json_encode(['source' => ['id' => '1', 'class' => Entries::POST, 'label' => 'P', 'table' => 'post'], 'changes' => [], 'direct' => true], JSON_THROW_ON_ERROR), 'created_at' => new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')), 'entity' => Entries::POST]);
        $this->assertSame('2026-12-01 10:00:00 UTC · system · no change', new PlainHistoryDescriber()->describe(new HistoryGrouper()->group([$unchanged])[0]), 'No note without a phrase, as in the bundle.');
    }
}
