<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp;

use DH\Auditor\Mcp\Tests\OptionsTest;

/**
 * Limits and privacy settings of the server.
 *
 * Audit data is often personal data, and what a tool returns reaches the model: by default, the IP address and the
 * extra data of the entries are left out, values are truncated, and pages are bounded.
 *
 * @see OptionsTest
 */
final readonly class Options
{
    public const string REDACTED = '[redacted]';

    /**
     * @param int          $defaultLimit    entries per page when the client asks for none
     * @param int          $maxLimit        most entries per page a client can ask for
     * @param int          $maxDiffEntries  most entries diff_between reads for one comparison
     * @param int          $maxValueLength  longer string values are truncated (0: no truncation)
     * @param bool         $exposeIp        whether the IP address of the blame is returned
     * @param bool         $exposeUsername  whether user names (and the name of an impersonator) are returned, or only ids
     * @param bool         $exposeExtraData whether the extra data of the entries is returned
     * @param list<string> $redactedFields  fields whose values are replaced with "[redacted]": a field name for every
     *                                      entity ("email"), or "FQCN::field" for one entity; they cannot be searched by value
     * @param bool         $valueSearch     whether the tools can search the entries by the values of their fields
     * @param bool         $integrityStatus whether get_integrity_status answers, and is listed by AuditorMcpServer (when
     *                                      the reader tells the integrity)
     */
    public function __construct(
        public int $defaultLimit = 20,
        public int $maxLimit = 100,
        public int $maxDiffEntries = 500,
        public int $maxValueLength = 500,
        public bool $exposeIp = false,
        public bool $exposeUsername = true,
        public bool $exposeExtraData = false,
        public array $redactedFields = [],
        public bool $valueSearch = true,
        public bool $integrityStatus = true,
    ) {
        if ($defaultLimit < 1 || $maxLimit < $defaultLimit) {
            throw new \InvalidArgumentException('The default limit must be at least 1 and at most the max limit.');
        }

        if ($maxDiffEntries < 1) {
            throw new \InvalidArgumentException('The max number of entries of a diff must be at least 1.');
        }

        if ($maxValueLength < 0) {
            throw new \InvalidArgumentException('The max length of a value cannot be negative.');
        }
    }

    /**
     * Builds the options from an array with snake_case keys (default_limit, max_limit, max_diff_entries,
     * max_value_length, expose_ip, expose_username, expose_extra_data, redacted_fields, value_search, integrity_status), as a
     * configuration file holds.
     *
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $known = ['default_limit', 'max_limit', 'max_diff_entries', 'max_value_length', 'expose_ip', 'expose_username', 'expose_extra_data', 'redacted_fields', 'value_search', 'integrity_status'];
        $unknown = array_diff(array_keys($options), $known);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Unknown options: %s.', implode(', ', $unknown)));
        }

        $defaults = new self();
        $redacted = $options['redacted_fields'] ?? [];
        if (!\is_array($redacted) || !array_is_list($redacted) || array_any($redacted, static fn (mixed $field): bool => !\is_string($field))) {
            throw new \InvalidArgumentException('The "redacted_fields" option must be a list of strings.');
        }

        /** @var list<string> $redacted */
        return new self(
            defaultLimit: self::int($options, 'default_limit', $defaults->defaultLimit),
            maxLimit: self::int($options, 'max_limit', $defaults->maxLimit),
            maxDiffEntries: self::int($options, 'max_diff_entries', $defaults->maxDiffEntries),
            maxValueLength: self::int($options, 'max_value_length', $defaults->maxValueLength),
            exposeIp: self::bool($options, 'expose_ip', $defaults->exposeIp),
            exposeUsername: self::bool($options, 'expose_username', $defaults->exposeUsername),
            exposeExtraData: self::bool($options, 'expose_extra_data', $defaults->exposeExtraData),
            redactedFields: $redacted,
            valueSearch: self::bool($options, 'value_search', $defaults->valueSearch),
            integrityStatus: self::bool($options, 'integrity_status', $defaults->integrityStatus),
        );
    }

    public function isRedacted(?string $entity, string $field): bool
    {
        return \in_array($field, $this->redactedFields, true)
            || (null !== $entity && \in_array($entity.'::'.$field, $this->redactedFields, true));
    }

    /**
     * Number of entries of a page: the default when $limit is null, at most the max limit.
     */
    public function limit(?int $limit): int
    {
        return null === $limit ? $this->defaultLimit : max(1, min($limit, $this->maxLimit));
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function int(array $options, string $key, int $default): int
    {
        $value = $options[$key] ?? $default;
        if (!\is_int($value)) {
            throw new \InvalidArgumentException(\sprintf('The "%s" option must be an integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function bool(array $options, string $key, bool $default): bool
    {
        $value = $options[$key] ?? $default;
        if (!\is_bool($value)) {
            throw new \InvalidArgumentException(\sprintf('The "%s" option must be a boolean.', $key));
        }

        return $value;
    }
}
