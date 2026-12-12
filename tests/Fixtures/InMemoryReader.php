<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Fixtures;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;

/**
 * Reader of a list of entries, for the tests: same paging rules as a provider (most recent first, transactions
 * kept whole), cursors are positions in the list.
 *
 * @internal
 */
final class InMemoryReader implements AuditReaderInterface
{
    /**
     * @var list<EntryCriteria>
     */
    public array $calls = [];

    /**
     * @param list<Entry>  $entries
     * @param list<string> $denied  entities the current user cannot read
     */
    public function __construct(private array $entries, private readonly array $denied = [])
    {
        usort($this->entries, static fn (Entry $a, Entry $b): int => strcmp($b->getSortKey(), $a->getSortKey()));
    }

    public function getReadableEntities(): array
    {
        $entities = array_values(array_unique(array_filter(array_map(static fn (Entry $entry): ?string => $entry->entity, $this->entries))));
        $entities = array_values(array_diff($entities, $this->denied));
        sort($entities);

        return $entities;
    }

    public function find(EntryCriteria $criteria, int $limit = 50, ?string $after = null): EntryPage
    {
        $this->calls[] = $criteria;
        foreach ($criteria->entities ?? [] as $entity) {
            if (\in_array($entity, $this->denied, true)) {
                throw new AccessDeniedException(\sprintf('You are not allowed to access audits of "%s" entity.', $entity));
            }
        }

        $matching = array_values(array_filter($this->entries, fn (Entry $entry): bool => $this->matches($entry, $criteria)));
        $start = null === $after ? 0 : (int) $after;
        if (null !== $after && (!ctype_digit($after) || $start > \count($matching))) {
            throw new InvalidArgumentException(\sprintf('Invalid history cursor "%s".', $after));
        }

        $page = [];
        for ($index = $start, $count = \count($matching); $index < $count; ++$index) {
            if (\count($page) >= $limit && $matching[$index]->transactionId !== $page[\count($page) - 1]->transactionId) {
                break;
            }

            $page[] = $matching[$index];
        }

        $next = $start + \count($page);

        return new EntryPage($page, $next < \count($matching) ? (string) $next : null);
    }

    private function matches(Entry $entry, EntryCriteria $criteria): bool
    {
        if (\in_array($entry->entity, $this->denied, true)) {
            return false;
        }

        $diffs = $entry->getDiffs();

        return (null === $criteria->entities || \in_array($entry->entity, $criteria->entities, true))
            && (null === $criteria->objectId || $entry->objectId === $criteria->objectId)
            && ([] === $criteria->types || \in_array($entry->type, $criteria->types, true))
            && ([] === $criteria->blameIds || \in_array((string) $entry->userId, array_map(strval(...), $criteria->blameIds), true))
            && ([] === $criteria->changedFields || [] !== array_intersect(array_keys($diffs), $criteria->changedFields))
            && (null === $criteria->transactionId || $entry->transactionId === $criteria->transactionId)
            && (!$criteria->since instanceof \DateTimeImmutable || $entry->createdAt >= $criteria->since)
            && (!$criteria->until instanceof \DateTimeImmutable || $entry->createdAt < $criteria->until);
    }
}
