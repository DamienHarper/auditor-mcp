<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Fixtures;

use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Model\Entry;

/**
 * Schema v2 entries for the tests.
 *
 * @internal
 */
final class Entries
{
    public const string POST = 'App\Entity\Post';

    public const string TAG = 'App\Entity\Tag';

    public const string USER = 'App\Entity\User';

    private static int $id = 0;

    /**
     * @param array<string, mixed>      $diffs
     * @param null|array<string, mixed> $blame
     * @param null|array<string, mixed> $extraData
     */
    public static function entry(string $type, string $class, string $objectId, array $diffs, string $transactionId, string $createdAt, ?array $blame = null, ?array $extraData = null): Entry
    {
        $envelope = isset($diffs['target']) ? $diffs : ['changes' => $diffs];
        $envelope['source'] ??= ['id' => $objectId, 'class' => $class, 'label' => $class.'#'.$objectId, 'table' => 'table'];

        return Entry::fromArray([
            'id' => ++self::$id,
            'schema_version' => 2,
            'type' => $type,
            'object_id' => $objectId,
            'transaction_id' => $transactionId,
            'diffs' => json_encode($envelope, JSON_THROW_ON_ERROR),
            'extra_data' => null === $extraData ? null : json_encode($extraData, JSON_THROW_ON_ERROR),
            'blame_id' => null === $blame ? null : ($blame['id'] ?? null),
            'blame' => null === $blame ? null : json_encode(array_diff_key($blame, ['id' => true]), JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')),
            'entity' => $class,
        ]);
    }

    /**
     * A small history: alice creates post 1 and tags it, bob edits it twice, alice deletes tag 3, and a user record.
     *
     * @return list<Entry>
     */
    public static function blog(): array
    {
        $alice = ['id' => '1', 'username' => 'alice', 'user_fqdn' => 'App\Entity\User', 'user_firewall' => 'main', 'ip' => '10.0.0.1'];
        $bob = ['id' => '2', 'username' => 'bob', 'user_fqdn' => 'App\Entity\User', 'user_firewall' => 'main', 'ip' => '10.0.0.2', 'impersonator' => ['id' => '9', 'username' => 'admin', 'fqdn' => 'App\Entity\User']];

        return [
            self::entry('insert', self::POST, '1', ['title' => ['old' => null, 'new' => 'Hello'], 'body' => ['old' => null, 'new' => 'First body']], 'T1', '2026-12-01 10:00:00', $alice, ['route' => 'post_new']),
            self::entry('insert', self::TAG, '3', ['name' => ['old' => null, 'new' => 'php']], 'T1', '2026-12-01 10:00:00', $alice),
            self::entry('associate', self::POST, '1', [
                'source' => ['id' => '1', 'class' => self::POST, 'label' => 'Hello', 'table' => 'post', 'field' => 'tags'],
                'target' => ['id' => '3', 'class' => self::TAG, 'label' => 'php', 'table' => 'tag'],
                'is_owning_side' => true,
            ], 'T1', '2026-12-01 10:00:00', $alice),
            self::entry('update', self::POST, '1', ['title' => ['old' => 'Hello', 'new' => 'Hello world']], 'T2', '2026-12-02 09:00:00', $bob),
            self::entry('update', self::POST, '1', ['title' => ['old' => 'Hello world', 'new' => 'Hello, world'], 'body' => ['old' => 'First body', 'new' => str_repeat('x', 40)]], 'T3', '2026-12-03 09:00:00', $bob),
            self::entry('remove', self::TAG, '3', ['name' => ['old' => 'php', 'new' => null]], 'T4', '2026-12-04 12:00:00', $alice),
            self::entry('update', self::USER, '1', ['email' => ['old' => 'alice@example.com', 'new' => 'alice@example.org']], 'T5', '2026-12-05 08:00:00', $alice),
        ];
    }

    /**
     * Integrity statuses: posts verified intact and sealed, users verified with a violation, tags not chained.
     *
     * @return array<string, IntegrityStatus>
     */
    public static function integrity(): array
    {
        $hash = str_repeat('a', 64);
        $seal = new Checkpoint('post_audit', CheckpointKind::Seal, 5, $hash, null, new \DateTimeImmutable('2026-12-05 00:00:00', new \DateTimeZone('UTC')), id: 1);
        $verified = new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC')), true, 0, 5, 5, $hash, firstEntryId: 1, keyId: 'k', signature: 's', algorithm: 'ed25519');
        $failed = new VerificationRecord('user_audit', new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC')), false, 1, 1, 7, $hash, ['modified_entry' => 1], ['unchained_entries' => 2], firstEntryId: 7);

        return [
            // the date of the latest run, read apart, as the providers do
            self::POST => new IntegrityStatus(self::POST, 'post_audit', $verified, SignatureStatus::Valid, $seal, 2, lastRunAt: new \DateTimeImmutable('2026-12-06 03:00:00', new \DateTimeZone('UTC'))),
            // a verification from the last seal ran since the failure, which it does not clear
            self::USER => new IntegrityStatus(self::USER, 'user_audit', $failed, SignatureStatus::Unsigned, null, 1, lastRunAt: new \DateTimeImmutable('2026-12-07 03:00:00', new \DateTimeZone('UTC'))),
        ];
    }
}
