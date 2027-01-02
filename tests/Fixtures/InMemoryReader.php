<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Fixtures;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\AuditStatisticsInterface;
use DH\Auditor\Reader\EntryCount;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\IntegrityStatusReaderInterface;

/**
 * Reader of a list of entries, for the tests: same paging rules as a provider (most recent first, transactions
 * kept whole), cursors are positions in the list; same counting rules (an action counted once); integrity statuses
 * given by entity.
 *
 * @internal
 */
final class InMemoryReader implements AuditReaderInterface, AuditStatisticsInterface, IntegrityStatusReaderInterface
{
    /**
     * @var list<EntryCriteria>
     */
    public array $calls = [];

    /**
     * @param list<Entry>                    $entries
     * @param list<string>                   $denied     entities the current user cannot read
     * @param array<string, IntegrityStatus> $statuses   integrity statuses of the chained entities
     * @param list<string>                   $unreadable entities whose status cannot be read (left out, or an error), as a failed query
     */
    public function __construct(private array $entries, private readonly array $denied = [], private readonly array $statuses = [], private readonly array $unreadable = [])
    {
        usort($this->entries, static fn (Entry $a, Entry $b): int => strcmp($b->getSortKey(), $a->getSortKey()));
    }

    public function getReadableEntities(): array
    {
        $entities = array_values(array_unique(array_filter(\array_map(static fn (Entry $entry): ?string => $entry->entity, $this->entries))));
        $entities = array_values(array_diff($entities, $this->denied));
        sort($entities);

        return $entities;
    }

    public function getIntegrityStatuses(): array
    {
        // the readable entities only, as the providers
        $statuses = array_diff_key(array_intersect_key($this->statuses, array_flip($this->getReadableEntities())), array_flip($this->unreadable));
        ksort($statuses);

        return $statuses;
    }

    public function getIntegrityStatus(string $entity): ?IntegrityStatus
    {
        if (\in_array($entity, $this->denied, true)) {
            throw new AccessDeniedException(\sprintf('You are not allowed to access audits of "%s" entity.', $entity));
        }

        if (!\in_array($entity, $this->getReadableEntities(), true)) {
            throw new InvalidArgumentException(\sprintf('Entity %s is not auditable.', $entity));
        }

        if (\in_array($entity, $this->unreadable, true)) {
            // as the providers: the error of the database in the previous exception only
            throw new InvalidArgumentException(\sprintf('The integrity status of "%s" cannot be read.', $entity));
        }

        return $this->statuses[$entity] ?? null;
    }

    public function find(EntryCriteria $criteria, int $limit = 50, ?string $after = null): EntryPage
    {
        $matching = $this->matching($criteria);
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

    public function count(EntryCriteria $criteria): EntryCount
    {
        $matching = $this->matching($criteria);
        $entities = [];
        foreach ($matching as $entry) {
            $entities[(string) $entry->entity][] = $entry;
        }

        ksort($entities);

        return new EntryCount(\count($matching), $this->actions($matching), \array_map(fn (array $entries): array => ['entries' => \count($entries), 'actions' => $this->actions($entries)], $entities));
    }

    public function countActionsByDay(EntryCriteria $criteria): array
    {
        $days = [];
        foreach ($this->matching($criteria) as $entry) {
            $days[$entry->createdAt?->format('Y-m-d') ?? ''][(string) $entry->transactionId] = true;
        }

        ksort($days);

        return \array_map(\count(...), $days);
    }

    /**
     * @return list<Entry>
     */
    private function matching(EntryCriteria $criteria): array
    {
        $this->calls[] = $criteria;
        foreach ($criteria->entities ?? [] as $entity) {
            if (\in_array($entity, $this->denied, true)) {
                throw new AccessDeniedException(\sprintf('You are not allowed to access audits of "%s" entity.', $entity));
            }
        }

        return array_values(array_filter($this->entries, fn (Entry $entry): bool => $this->matches($entry, $criteria)));
    }

    /**
     * @param list<Entry> $entries
     */
    private function actions(array $entries): int
    {
        return \count(array_unique(\array_map(static fn (Entry $entry): string => (string) $entry->transactionId, $entries)));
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
            && ([] === $criteria->blameIds || \in_array((string) $entry->userId, \array_map(\strval(...), $criteria->blameIds), true))
            && ([] === $criteria->changedFields || [] !== array_intersect(array_keys($diffs), $criteria->changedFields))
            && (null === $criteria->transactionId || $entry->transactionId === $criteria->transactionId)
            && (!$criteria->since instanceof \DateTimeImmutable || $entry->createdAt >= $criteria->since)
            && (!$criteria->until instanceof \DateTimeImmutable || $entry->createdAt < $criteria->until)
            && ([] === $criteria->origins || \in_array(BlameOrigin::fromEntry($entry)->value, $criteria->origins, true))
            && (!$criteria->anonymous || null === $entry->userId)
            && (!$criteria->isImpersonation() || (null !== $entry->impersonator && (null === $criteria->impersonatorId || (string) ($entry->impersonator['id'] ?? '') === $criteria->impersonatorId)))
            && array_all($criteria->fieldValues, static fn (FieldValue $value): bool => self::hasValue($diffs, $value))
            && array_all($criteria->extraData, static fn (bool|float|int|string $value, string $path): bool => self::text(self::at($entry->extraData ?? [], $path)) === self::text($value));
    }

    /**
     * @param array<string, mixed> $diffs
     */
    private static function hasValue(array $diffs, FieldValue $value): bool
    {
        $change = $diffs[$value->field] ?? null;
        $recorded = \is_array($change) ? ($change[$value->side->value] ?? null) : null;

        return array_any([$recorded, \is_array($recorded) ? ($recorded['value'] ?? null) : null, \is_array($recorded) ? ($recorded['id'] ?? null) : null], static fn ($candidate): bool => null !== $candidate && !\is_array($candidate) && self::text($candidate) === self::text($value->value));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function at(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
