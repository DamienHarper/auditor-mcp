<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests\Output;

use DH\Auditor\Mcp\Output\EntryNormalizer;
use DH\Auditor\Mcp\Tests\Fixtures\Entries;
use DH\Auditor\Model\Entry;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryNormalizerTest extends TestCase
{
    public function testUpdate(): void
    {
        $data = new EntryNormalizer()->normalize(Entries::blog()[3]);

        $this->assertSame([
            'id' => $data['id'],
            'entity' => Entries::POST,
            'object_id' => '1',
            'label' => Entries::POST.'#1',
            'type' => 'update',
            'created_at' => '2026-12-02T09:00:00+00:00',
            'transaction_id' => 'T2',
            'user' => [
                'id' => '2',
                'username' => 'bob',
                'class' => 'App\Entity\User',
                'firewall' => 'main',
                'ip' => '10.0.0.2',
                'impersonator' => ['id' => '9', 'username' => 'admin', 'fqdn' => 'App\Entity\User'],
            ],
            'origin' => 'http',
            'changes' => ['title' => ['old' => 'Hello', 'new' => 'Hello world']],
        ], $data);
    }

    public function testAssociationAndExtraData(): void
    {
        $normalizer = new EntryNormalizer();
        [$insert, , $association] = Entries::blog();

        $data = $normalizer->normalize($association);
        $this->assertArrayNotHasKey('changes', $data);
        $this->assertSame('Hello', $data['label']);
        $this->assertSame(['field' => 'tags', 'target' => ['id' => '3', 'class' => Entries::TAG, 'label' => 'php', 'table' => 'tag'], 'is_owning_side' => true], $data['association']);

        $this->assertSame(['route' => 'post_new'], $normalizer->normalize($insert)['extra_data']);
        $this->assertCount(2, $normalizer->normalizeAll([$insert, $association]));
    }

    public function testDeepDiffSnapshotRootPathAndSystemEntry(): void
    {
        $entry = Entry::fromArray([
            'id' => 1,
            'schema_version' => 2,
            'type' => 'insert',
            'object_id' => '5',
            'diffs' => json_encode(['source' => ['id' => '5', 'class' => Entries::POST, 'label' => 'P', 'table' => 'post'], 'changes' => ['settings' => ['theme' => ['new' => 'dark']], 'title' => ['old' => null, 'new' => 'P']], 'deep_diffs' => ['settings'], 'snapshot' => true, 'direct' => true], JSON_THROW_ON_ERROR),
            'entity' => Entries::POST,
            'root_path' => 'post',
        ]);

        $data = new EntryNormalizer()->normalize($entry);

        $this->assertNull($data['user']);
        $this->assertSame('system', $data['origin']);
        $this->assertNull($data['created_at']);
        $this->assertTrue($data['snapshot']);
        $this->assertTrue($data['direct']);
        $this->assertSame('post', $data['root_path']);
        $this->assertSame(['settings' => ['deep_diff' => ['theme' => ['new' => 'dark']]], 'title' => ['old' => null, 'new' => 'P']], $data['changes']);
    }
}
