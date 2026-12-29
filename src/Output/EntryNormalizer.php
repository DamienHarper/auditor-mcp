<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Output;

use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Mcp\Tests\Output\EntryNormalizerTest;
use DH\Auditor\Model\Entry;

/**
 * Turns a (redacted) entry into the structured content of a tool result: a JSON object a model can read.
 *
 * @see EntryNormalizerTest
 */
final readonly class EntryNormalizer
{
    /**
     * @return array<string, mixed>
     */
    public function normalize(Entry $entry): array
    {
        $source = $entry->getDiffSource();
        $data = [
            'id' => $entry->id,
            'entity' => $entry->entity,
            'object_id' => $entry->objectId,
            'label' => \is_string($source['label'] ?? null) ? $source['label'] : null,
            'type' => $entry->type,
            'created_at' => $entry->createdAt?->format(\DateTimeInterface::ATOM),
            'transaction_id' => $entry->transactionId,
            'user' => $this->user($entry),
            // http (web request), console (command), messenger (worker), agent (AI agent) or system
            'origin' => BlameOrigin::fromEntry($entry)->value,
        ];

        if ($entry->isSnapshot()) {
            $data['snapshot'] = true;
        }

        // written by an UPDATE, DELETE or INSERT statement run outside of the ORM (direct_queries of the provider)
        if ($entry->isDirect()) {
            $data['direct'] = true;
        }

        if (null !== $entry->rootPath) {
            $data['root_path'] = $entry->rootPath;
        }

        $target = $entry->getDiffTarget();
        if (null !== $target) {
            $data['association'] = array_filter([
                'field' => $source['field'] ?? null,
                'target' => $target,
                'is_owning_side' => $entry->getDiffs()['is_owning_side'] ?? null,
            ], static fn (mixed $value): bool => null !== $value);
        } else {
            $data['changes'] = $this->changes($entry);
        }

        if (null !== $entry->extraData) {
            $data['extra_data'] = $entry->extraData;
        }

        return $data;
    }

    /**
     * @param iterable<Entry> $entries
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeAll(iterable $entries): array
    {
        $normalized = [];
        foreach ($entries as $entry) {
            $normalized[] = $this->normalize($entry);
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(Entry $entry): array
    {
        $changes = [];
        foreach ($entry->getDiffs() as $field => $change) {
            $field = (string) $field;
            if ($entry->isDeepDiff($field)) {
                $changes[$field] = ['deep_diff' => $change];

                continue;
            }

            $changes[$field] = \is_array($change) && (\array_key_exists('old', $change) || \array_key_exists('new', $change))
                ? ['old' => $change['old'] ?? null, 'new' => $change['new'] ?? null]
                : ['new' => $change];
        }

        return $changes;
    }

    /**
     * @return null|array<string, mixed>
     */
    private function user(Entry $entry): ?array
    {
        $blame = $entry->blame ?? [];
        $user = array_filter([
            'id' => $entry->userId,
            'username' => $blame['username'] ?? null,
            'class' => $blame['user_fqdn'] ?? null,
            'firewall' => $blame['user_firewall'] ?? null,
            'ip' => $blame['ip'] ?? null,
            'impersonator' => $blame['impersonator'] ?? null,
            'via' => $blame['via'] ?? null,
        ], static fn (mixed $value): bool => null !== $value && [] !== $value);

        return [] === $user ? null : $user;
    }
}
