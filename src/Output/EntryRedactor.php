<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Output;

use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Tests\Output\EntryRedactorTest;
use DH\Auditor\Model\Entry;

/**
 * Applies the privacy options to an entry before anything reads it (normalizer, phrases): the values of the redacted
 * fields, the IP address, user names and extra data are removed, long strings are truncated.
 *
 * The result is a new Entry: whatever describes it afterwards cannot leak what was removed.
 *
 * @see EntryRedactorTest
 */
final readonly class EntryRedactor
{
    public function __construct(private Options $options) {}

    public function redact(Entry $entry): Entry
    {
        $extraData = $this->options->exposeExtraData ? $entry->extraData : null;

        return Entry::fromArray([
            'id' => $entry->id,
            'schema_version' => $entry->schemaVersion,
            'type' => $entry->type,
            'object_id' => $entry->objectId,
            'discriminator' => $entry->discriminator,
            'transaction_id' => $entry->transactionId,
            'diffs' => json_encode($this->diffs($entry), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'extra_data' => null === $extraData ? null : json_encode($this->truncate($extraData), JSON_THROW_ON_ERROR),
            'blame_id' => $entry->userId,
            'blame' => $this->blame($entry),
            'created_at' => $entry->createdAt,
            'entity' => $entry->entity,
            'root_path' => $entry->rootPath,
        ]);
    }

    /**
     * Truncates the strings of a value longer than the max length, recursively.
     *
     * @return ($value is array ? array<array-key, mixed> : mixed)
     */
    public function truncate(mixed $value): mixed
    {
        if (\is_string($value)) {
            $max = $this->options->maxValueLength;

            return 0 < $max && mb_strlen($value) > $max ? mb_substr($value, 0, $max).'… (truncated)' : $value;
        }

        if (\is_array($value)) {
            return \array_map($this->truncate(...), $value);
        }

        return $value;
    }

    /**
     * The diffs envelope of the entry, redacted.
     *
     * @return array<array-key, mixed>
     */
    private function diffs(Entry $entry): array
    {
        $diffs = $entry->getDiffs();
        if ($entry->schemaVersion < 2) {
            return $this->changes($entry, $diffs);
        }

        // associations: the whole diff (source, target, is_owning_side, join_table), no field values
        if (null !== $entry->getDiffTarget()) {
            return $this->truncate($diffs);
        }

        $envelope = ['source' => $this->truncate($entry->getDiffSource()), 'changes' => $this->changes($entry, $diffs)];
        $deep = array_values(array_filter(\array_map(\strval(...), array_keys($diffs)), $entry->isDeepDiff(...)));
        if ([] !== $deep) {
            $envelope['deep_diffs'] = $deep;
        }

        if ($entry->isSnapshot()) {
            $envelope['snapshot'] = true;
        }

        if ($entry->isDirect()) {
            $envelope['direct'] = true;
        }

        return $envelope;
    }

    /**
     * @param array<array-key, mixed> $changes
     *
     * @return array<array-key, mixed>
     */
    private function changes(Entry $entry, array $changes): array
    {
        foreach ($changes as $field => $change) {
            if (!$this->options->isRedacted($entry->entity, (string) $field)) {
                $changes[$field] = $this->truncate($change);

                continue;
            }

            $changes[$field] = \is_array($change) && !$entry->isDeepDiff((string) $field)
                ? \array_map(static fn (mixed $value): ?string => null === $value ? null : Options::REDACTED, $change)
                : Options::REDACTED;
        }

        return $changes;
    }

    private function blame(Entry $entry): ?string
    {
        $blame = $entry->blame;
        if (null === $blame) {
            return null;
        }

        if (!$this->options->exposeIp) {
            unset($blame['ip']);
        }

        if (!$this->options->exposeUsername) {
            unset($blame['username']);
            if (\is_array($blame['impersonator'] ?? null)) {
                unset($blame['impersonator']['username']);
            }
        }

        return json_encode($this->truncate($blame), JSON_THROW_ON_ERROR);
    }
}
