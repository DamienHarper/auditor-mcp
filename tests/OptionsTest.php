<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tests;

use DH\Auditor\Mcp\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class OptionsTest extends TestCase
{
    public function testDefaultsArePrivate(): void
    {
        $options = new Options();

        $this->assertFalse($options->exposeIp);
        $this->assertTrue($options->exposeUsername);
        $this->assertFalse($options->exposeExtraData);
        $this->assertSame(20, $options->defaultLimit);
        $this->assertSame(100, $options->maxLimit);
    }

    public function testLimitIsBounded(): void
    {
        $options = new Options(defaultLimit: 10, maxLimit: 50);

        $this->assertSame(10, $options->limit(null));
        $this->assertSame(50, $options->limit(500));
        $this->assertSame(1, $options->limit(0));
        $this->assertSame(30, $options->limit(30));
    }

    public function testRedactedFields(): void
    {
        $options = new Options(redactedFields: ['email', 'App\Entity\User::phone']);

        $this->assertTrue($options->isRedacted('App\Entity\Post', 'email'));
        $this->assertTrue($options->isRedacted(null, 'email'));
        $this->assertTrue($options->isRedacted('App\Entity\User', 'phone'));
        $this->assertFalse($options->isRedacted('App\Entity\Post', 'phone'));
        $this->assertFalse($options->isRedacted(null, 'phone'));
    }

    public function testFromArray(): void
    {
        $options = Options::fromArray(['default_limit' => 5, 'max_limit' => 10, 'max_diff_entries' => 50, 'max_value_length' => 0, 'expose_ip' => true, 'expose_username' => false, 'expose_extra_data' => true, 'redacted_fields' => ['email'], 'value_search' => false, 'integrity_status' => false]);

        $this->assertSame(get_object_vars(new Options(5, 10, 50, 0, true, false, true, ['email'], false, false)), get_object_vars($options));
        $this->assertSame(get_object_vars(new Options()), get_object_vars(Options::fromArray([])));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideInvalidOptionsCases')]
    public function testInvalidOptions(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Options::fromArray($options);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function provideInvalidOptionsCases(): iterable
    {
        yield 'unknown key' => [['expose_email' => true], 'Unknown options: expose_email'];

        yield 'default above max' => [['default_limit' => 200], 'at most the max limit'];

        yield 'zero default' => [['default_limit' => 0], 'at least 1'];

        yield 'not an int' => [['max_limit' => '10'], '"max_limit" option must be an integer'];

        yield 'not a bool' => [['expose_ip' => 1], '"expose_ip" option must be a boolean'];

        yield 'value search not a bool' => [['value_search' => 'no'], '"value_search" option must be a boolean'];

        yield 'fields not a list' => [['redacted_fields' => 'email'], 'list of strings'];

        yield 'negative length' => [['max_value_length' => -1], 'cannot be negative'];

        yield 'zero diff entries' => [['max_diff_entries' => 0], 'at least 1'];
    }
}
