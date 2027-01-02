<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Output;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\History\Change;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Mcp\Tests\Output\PlainHistoryDescriberTest;
use DH\Auditor\Model\Entry;

/**
 * Tells an action in one line of English: its date, its author, then its changes.
 *
 * "2026-12-01 10:00:00 UTC · alice · Post#12 «Hello»: title "Hello" → "Hello world"; added Tag#3 to tags"
 *
 * @see PlainHistoryDescriberTest
 */
final readonly class PlainHistoryDescriber implements HistoryDescriberInterface
{
    private const int MAX_CHANGES = 10;

    private const int MAX_VALUE_LENGTH = 80;

    public function describe(HistoryItem $item): string
    {
        $changes = $item->getChanges();
        $phrases = \array_map($this->phrase(...), \array_slice($changes, 0, self::MAX_CHANGES));
        if (\count($changes) > self::MAX_CHANGES) {
            $phrases[] = \sprintf('and %d more changes', \count($changes) - self::MAX_CHANGES);
        }

        // an action written by a statement run outside of the ORM (direct_queries of the provider)
        $isDirect = [] !== array_filter($item->entries, static fn (Entry $entry): bool => $entry->isDirect());

        return \sprintf(
            '%s · %s · %s%s',
            $item->createdAt->format('Y-m-d H:i:s T'),
            $this->author($item),
            [] === $phrases ? 'no change' : implode('; ', $phrases),
            $isDirect && [] !== $phrases ? ' (SQL statement run outside of the ORM)' : '',
        );
    }

    private function author(HistoryItem $item): string
    {
        $author = match (true) {
            null !== $item->username => $item->username,
            null !== $item->userId => 'user #'.$item->userId,
            default => 'system',
        };

        $impersonator = $item->impersonator;
        if (null !== $impersonator) {
            $by = $impersonator['username'] ?? (isset($impersonator['id']) && \is_scalar($impersonator['id']) ? 'user #'.$impersonator['id'] : null);
            $author .= \is_string($by) ? ' (impersonated by '.$by.')' : ' (impersonated)';
        }

        $via = $item->via;
        if (null !== $item->agent) {
            $author .= ' via the agent '.$item->agent;
        }

        $label = $via['label'] ?? $via['type'] ?? null;
        if (BlameContext::REVERT === ($via['type'] ?? null)) {
            $transactions = $via['data']['transactions'] ?? null;
            $others = \is_array($transactions) ? \count($transactions) - 1 : 0;
            $author .= \sprintf(' reverting the transaction %s%s', \is_string($label) ? $label : '?', 0 < $others ? \sprintf(' and %d more', $others) : '');
        } elseif (null === $item->agent && \is_string($label)) {
            $author .= ' via '.$label;
        }

        return $author;
    }

    private function phrase(Change $change): string
    {
        $object = $this->object($change);
        $field = (string) $change->field;

        return match ($change->kind) {
            ChangeKind::Created => 'created '.$object,
            ChangeKind::Snapshot => 'recorded the existing '.$object,
            ChangeKind::Deleted => 'deleted '.$object,
            ChangeKind::Set => \sprintf('%s: set %s to %s', $object, $field, $this->value($change->newLabel ?? $change->new)),
            ChangeKind::Changed => \sprintf('%s: %s %s → %s', $object, $field, $this->value($change->oldLabel ?? $change->old), $this->value($change->newLabel ?? $change->new)),
            ChangeKind::Cleared => \sprintf('%s: cleared %s (was %s)', $object, $field, $this->value($change->oldLabel ?? $change->old)),
            ChangeKind::Added => \sprintf('%s: added %s to %s', $object, $this->target($change, $change->newLabel), $field),
            ChangeKind::Removed => \sprintf('%s: removed %s from %s', $object, $this->target($change, $change->oldLabel), $field),
            ChangeKind::Json => \sprintf('%s: changed %s (JSON)', $object, $field),
        };
    }

    private function object(Change $change): string
    {
        $class = $change->entity;
        $short = false === ($position = mb_strrpos($class, '\\')) ? $class : mb_substr($class, $position + 1);
        $object = $short.'#'.$change->objectId;

        return null !== $change->objectLabel && '' !== $change->objectLabel && $change->objectLabel !== $class.'#'.$change->objectId
            ? $object.' «'.$this->shorten($change->objectLabel).'»'
            : $object;
    }

    private function target(Change $change, ?string $label): string
    {
        $class = $change->getTargetClass();
        $id = $change->getTargetId();
        $target = null === $class ? 'an object' : (false === ($position = mb_strrpos($class, '\\')) ? $class : mb_substr($class, $position + 1)).(null === $id ? '' : '#'.$id);

        return null !== $label && '' !== $label ? $target.' «'.$this->shorten($label).'»' : $target;
    }

    private function value(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) $value,
            \is_string($value) => '"'.$this->shorten($value).'"',
            default => $this->shorten((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        };
    }

    private function shorten(string $value): string
    {
        return mb_strlen($value) > self::MAX_VALUE_LENGTH ? mb_substr($value, 0, self::MAX_VALUE_LENGTH).'…' : $value;
    }
}
