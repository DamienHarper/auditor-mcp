<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Output;

use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Output\EntryRedactor;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Model\Entry;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryRedactorTest extends TestCase
{
    public function testDefaultsRemoveTheIpAndTheExtraData(): void
    {
        $entry = Entries::blog()[0];
        $redacted = new EntryRedactor(new Options())->redact($entry);

        $this->assertSame('10.0.0.1', $entry->ip);
        $this->assertNull($redacted->ip);
        $this->assertSame('alice', $redacted->username);
        $this->assertSame('main', $redacted->userFirewall);
        $this->assertNotNull($entry->extraData);
        $this->assertNull($redacted->extraData);

        $this->assertSame($entry->id, $redacted->id);
        $this->assertSame($entry->type, $redacted->type);
        $this->assertSame($entry->objectId, $redacted->objectId);
        $this->assertSame($entry->transactionId, $redacted->transactionId);
        $this->assertSame($entry->userId, $redacted->userId);
        $this->assertSame($entry->entity, $redacted->entity);
        $this->assertSame($entry->createdAt, $redacted->createdAt);
        $this->assertSame($entry->getDiffs(), $redacted->getDiffs());
        $this->assertSame($entry->getDiffSource(), $redacted->getDiffSource());
    }

    public function testEverythingCanBeExposed(): void
    {
        $entry = Entries::blog()[0];
        $redacted = new EntryRedactor(new Options(exposeIp: true, exposeExtraData: true))->redact($entry);

        $this->assertSame('10.0.0.1', $redacted->ip);
        $this->assertSame(['route' => 'post_new'], $redacted->extraData);
    }

    public function testUserNamesCanBeHidden(): void
    {
        $entry = Entries::blog()[3];
        $redacted = new EntryRedactor(new Options(exposeUsername: false))->redact($entry);

        $this->assertNull($redacted->username);
        $this->assertSame('2', $redacted->userId);
        $this->assertSame(['id' => '9', 'fqdn' => 'App\Entity\User'], $redacted->impersonator);
    }

    public function testRedactedFields(): void
    {
        [$post, , , , , , $user] = Entries::blog();
        $redactor = new EntryRedactor(new Options(redactedFields: ['App\Entity\User::email', 'body']));

        $this->assertSame(['email' => ['old' => Options::REDACTED, 'new' => Options::REDACTED]], $redactor->redact($user)->getDiffs());
        $this->assertSame(['old' => null, 'new' => Options::REDACTED], $redactor->redact($post)->getDiffs()['body'], 'A null value stays null: the change is still told.');
        $this->assertSame(['old' => null, 'new' => 'Hello'], $redactor->redact($post)->getDiffs()['title']);
    }

    public function testLongValuesAreTruncated(): void
    {
        $entry = Entries::blog()[4];
        $redacted = new EntryRedactor(new Options(maxValueLength: 10))->redact($entry);

        $this->assertSame('xxxxxxxxxx… (truncated)', $redacted->getDiffs()['body']['new']);
        $this->assertSame('First body', $redacted->getDiffs()['body']['old']);
        $this->assertSame(str_repeat('x', 40), new EntryRedactor(new Options(maxValueLength: 0))->redact($entry)->getDiffs()['body']['new']);
    }

    public function testAssociationsSnapshotsAndDeepDiffsAreKept(): void
    {
        $redactor = new EntryRedactor(new Options());
        $association = Entries::blog()[2];
        $target = $association->getDiffTarget();
        $this->assertIsArray($target);
        ksort($target);
        $this->assertSame($target, $redactor->redact($association)->getDiffTarget());
        $this->assertSame($association->getDiffs(), $redactor->redact($association)->getDiffs());

        $snapshot = Entry::fromArray([
            'id' => 1,
            'schema_version' => 2,
            'type' => 'insert',
            'object_id' => '5',
            'diffs' => json_encode([
                'source' => ['id' => '5', 'class' => Entries::POST, 'label' => 'P', 'table' => 'post'],
                'changes' => ['settings' => ['theme' => ['old' => 'light', 'new' => 'dark']]],
                'deep_diffs' => ['settings'],
                'snapshot' => true,
                'direct' => true,
            ], JSON_THROW_ON_ERROR),
            'entity' => Entries::POST,
        ]);

        $redacted = $redactor->redact($snapshot);
        $this->assertTrue($redacted->isSnapshot());
        $this->assertTrue($redacted->isDirect());
        $this->assertFalse($redactor->redact(Entries::blog()[3])->isDirect());
        $this->assertTrue($redacted->isDeepDiff('settings'));
        $this->assertSame($snapshot->getDiffs(), $redacted->getDiffs());

        $hidden = new EntryRedactor(new Options(redactedFields: ['settings']))->redact($snapshot);
        $this->assertSame(['settings' => Options::REDACTED], $hidden->getDiffs(), 'A redacted deep diff is replaced as a whole.');
    }

    public function testLegacyEntry(): void
    {
        $legacy = Entry::fromArray([
            'id' => 1,
            'type' => 'update',
            'object_id' => '1',
            'diffs' => json_encode(['email' => ['old' => 'a@example.com', 'new' => 'b@example.com']], JSON_THROW_ON_ERROR),
            'blame_user' => 'alice',
            'ip' => '10.0.0.1',
            'entity' => Entries::USER,
        ]);

        $redacted = new EntryRedactor(new Options(redactedFields: ['email']))->redact($legacy);

        $this->assertSame(1, $redacted->schemaVersion);
        $this->assertSame(['email' => ['old' => Options::REDACTED, 'new' => Options::REDACTED]], $redacted->getDiffs());
        $this->assertSame('alice', $redacted->username);
        $this->assertNull($redacted->ip);
    }
}
