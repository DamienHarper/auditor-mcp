<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tool;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Output\EntryNormalizer;
use DH\Auditor\Mcp\Output\EntryRedactor;
use DH\Auditor\Mcp\Output\HistoryDescriberInterface;
use DH\Auditor\Mcp\Output\PlainHistoryDescriber;
use DH\Auditor\Mcp\Tests\Tool\AuditToolsTest;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/**
 * The read-only tools of the server, on top of the core read contract.
 *
 * Every tool returns a text content (one line per action, see HistoryDescriberInterface) and a structured content
 * (the entries, redacted). Access rules are those of the reader: the "view" role of each entity and the read scope
 * apply to the identity the server runs as.
 *
 * The methods carry the #[McpTool] attributes: AuditorMcpServer registers them, and so does any MCP server that
 * discovers attributed services (symfony/mcp-bundle).
 *
 * @see AuditToolsTest
 */
final readonly class AuditTools
{
    public const array TOOLS = [
        'list_audited_entities' => 'listAuditedEntities',
        'get_entity_history' => 'getEntityHistory',
        'get_root_history' => 'getRootHistory',
        'get_transaction' => 'getTransaction',
        'search_entries' => 'searchEntries',
        'diff_between' => 'diffBetween',
    ];

    private EntryRedactor $redactor;

    private EntryNormalizer $normalizer;

    public function __construct(
        private AuditReaderInterface $reader,
        private Options $options = new Options(),
        private HistoryDescriberInterface $describer = new PlainHistoryDescriber(),
    ) {
        $this->redactor = new EntryRedactor($options);
        $this->normalizer = new EntryNormalizer();
    }

    /**
     * Lists the audited entities (classes) whose audit log the current user can read. Call it first: the other
     * tools take these entity names (the fully qualified class name, or its short name when it is unique).
     */
    #[McpTool(name: 'list_audited_entities', title: 'List audited entities', annotations: new ToolAnnotations(title: 'List audited entities', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function listAuditedEntities(): CallToolResult
    {
        $entities = array_map(static fn (string $entity): array => ['name' => $entity, 'short_name' => self::shortName($entity)], $this->reader->getReadableEntities());
        $text = [] === $entities
            ? 'No audited entity can be read.'
            : \count($entities)." audited entities can be read:\n".implode("\n", array_map(static fn (array $entity): string => '- '.$entity['name'], $entities));

        return $this->result($text, ['entities' => $entities]);
    }

    /**
     * History of one object (an entity instance): who changed what, and when, most recent first.
     *
     * @param string            $entity entity class (fully qualified, or its short name when unique)
     * @param string            $id     identifier of the object
     * @param null|list<string> $types  operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string> $fields keep the entries that changed one of these fields
     * @param null|string       $since  ISO 8601 date: entries created at or after it
     * @param null|string       $until  ISO 8601 date: entries created before it
     * @param null|int          $limit  entries per page (actions are never split, so a page may hold a few more)
     * @param null|string       $cursor next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'get_entity_history', title: 'Get the history of an object', annotations: new ToolAnnotations(title: 'Get the history of an object', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getEntityHistory(
        string $entity,
        string $id,
        #[Schema(items: ['type' => 'string', 'enum' => ['insert', 'update', 'remove', 'associate', 'dissociate']])]
        ?array $types = null,
        ?array $fields = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(fn (): EntryCriteria => new EntryCriteria(
            entities: [$this->resolveEntity($entity)],
            objectId: $id,
            types: self::strings($types),
            changedFields: self::strings($fields),
            since: self::date($since, 'since'),
            until: self::date($until, 'until'),
        ), $limit, $cursor);
    }

    /**
     * History of an audit root: the entries of the root object and of the objects attached to it (for example an
     * order and its lines, a customer and its addresses), most recent first.
     *
     * @param string            $rootEntity entity class of the root (fully qualified, or its short name when unique)
     * @param string            $rootId     identifier of the root object
     * @param null|list<string> $entities   entities to read (the root entity included), all by default
     * @param null|list<string> $paths      root paths to keep (as declared by #[AuditRoot]); leaves the root's own entries out
     * @param null|list<string> $types      operations to keep: insert, update, remove, associate, dissociate
     * @param null|string       $since      ISO 8601 date: entries created at or after it
     * @param null|string       $until      ISO 8601 date: entries created before it
     * @param null|int          $limit      entries per page (actions are never split, so a page may hold a few more)
     * @param null|string       $cursor     next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'get_root_history', title: 'Get the history of an aggregate', annotations: new ToolAnnotations(title: 'Get the history of an aggregate', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getRootHistory(
        string $rootEntity,
        string $rootId,
        ?array $entities = null,
        ?array $paths = null,
        #[Schema(items: ['type' => 'string', 'enum' => ['insert', 'update', 'remove', 'associate', 'dissociate']])]
        ?array $types = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(fn (): EntryCriteria => new EntryCriteria(
            entities: null === $entities || [] === $entities ? null : array_map($this->resolveEntity(...), self::strings($entities)),
            rootClass: $this->resolveEntity($rootEntity),
            rootId: $rootId,
            rootPaths: self::strings($paths),
            types: self::strings($types),
            since: self::date($since, 'since'),
            until: self::date($until, 'until'),
        ), $limit, $cursor);
    }

    /**
     * Every entry written by one transaction (one action of a user: a form submission, an import…), across entities.
     *
     * @param string      $transactionId transaction id of an entry (a ULID)
     * @param null|int    $limit         entries per page
     * @param null|string $cursor        next_cursor of the previous page
     */
    #[McpTool(name: 'get_transaction', title: 'Get a transaction', annotations: new ToolAnnotations(title: 'Get a transaction', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getTransaction(
        string $transactionId,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(static fn (): EntryCriteria => new EntryCriteria(transactionId: $transactionId), $limit, $cursor);
    }

    /**
     * Searches the audit log across entities, most recent first: what a user did, what happened during a period, the
     * deletions of a class… Without criteria, returns the most recent activity.
     *
     * @param null|list<string> $entities entity classes to read (fully qualified, or short names when unique), all by default
     * @param null|list<string> $userIds  ids of the users who made the changes (the "user.id" of the entries)
     * @param null|list<string> $types    operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string> $fields   keep the entries that changed one of these fields
     * @param null|string       $since    ISO 8601 date: entries created at or after it
     * @param null|string       $until    ISO 8601 date: entries created before it
     * @param null|int          $limit    entries per page (actions are never split, so a page may hold a few more)
     * @param null|string       $cursor   next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'search_entries', title: 'Search the audit log', annotations: new ToolAnnotations(title: 'Search the audit log', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function searchEntries(
        ?array $entities = null,
        ?array $userIds = null,
        #[Schema(items: ['type' => 'string', 'enum' => ['insert', 'update', 'remove', 'associate', 'dissociate']])]
        ?array $types = null,
        ?array $fields = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(fn (): EntryCriteria => new EntryCriteria(
            entities: null === $entities || [] === $entities ? null : array_map($this->resolveEntity(...), self::strings($entities)),
            types: self::strings($types),
            blameIds: self::strings($userIds),
            changedFields: self::strings($fields),
            since: self::date($since, 'since'),
            until: self::date($until, 'until'),
        ), $limit, $cursor);
    }

    /**
     * Net changes of one object over a period: for each changed field, its value at the start and at the end of the
     * period, and how many times it changed. Without dates, compares the first and the last known values.
     *
     * @param string      $entity entity class (fully qualified, or its short name when unique)
     * @param string      $id     identifier of the object
     * @param null|string $since  ISO 8601 date: start of the period (inclusive)
     * @param null|string $until  ISO 8601 date: end of the period (exclusive)
     */
    #[McpTool(name: 'diff_between', title: 'Compare an object between two dates', annotations: new ToolAnnotations(title: 'Compare an object between two dates', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function diffBetween(
        string $entity,
        string $id,
        ?string $since = null,
        ?string $until = null,
    ): CallToolResult {
        $entries = $this->guard(function () use ($entity, $id, $since, $until): array {
            $criteria = new EntryCriteria(
                entities: [$this->resolveEntity($entity)],
                objectId: $id,
                since: self::date($since, 'since'),
                until: self::date($until, 'until'),
            );

            $entries = [];
            $after = null;
            do {
                $page = $this->reader->find($criteria, $this->options->maxLimit, $after);
                array_push($entries, ...$page->entries);
                if (\count($entries) > $this->options->maxDiffEntries) {
                    throw new ToolCallException(\sprintf('More than %d entries changed this object over the period: narrow it with "since" and "until".', $this->options->maxDiffEntries));
                }

                $after = $page->nextCursor;
            } while (null !== $after);

            return $entries;
        });

        $fields = [];
        $created = false;
        $removed = false;
        $associations = 0;
        // oldest first
        foreach (array_reverse($entries) as $entry) {
            $entry = $this->redactor->redact($entry);
            match ($entry->type) {
                TransactionType::Insert->value => $created = $created || !$entry->isSnapshot(),
                TransactionType::Remove->value => $removed = true,
                TransactionType::Associate->value, TransactionType::Dissociate->value => ++$associations,
                default => null,
            };

            if (null !== $entry->getDiffTarget() || TransactionType::Remove->value === $entry->type) {
                continue;
            }

            $changes = $this->normalizer->normalize($entry)['changes'] ?? [];
            \assert(\is_array($changes));
            foreach ($changes as $field => $change) {
                \assert(\is_array($change));
                $new = \array_key_exists('deep_diff', $change) ? ['deep_diff' => $change['deep_diff']] : ($change['new'] ?? null);
                $fields[$field] ??= ['old' => \array_key_exists('deep_diff', $change) ? null : ($change['old'] ?? null), 'new' => null, 'changes' => 0];
                $fields[$field]['new'] = $new;
                ++$fields[$field]['changes'];
            }
        }

        $first = [] === $entries ? null : $entries[\count($entries) - 1];
        $last = [] === $entries ? null : $entries[0];
        $data = [
            'entity' => $first->entity ?? $entity,
            'id' => $id,
            'since' => $since,
            'until' => $until,
            'entries_read' => \count($entries),
            'first_entry_at' => $first?->createdAt?->format(\DateTimeInterface::ATOM),
            'last_entry_at' => $last?->createdAt?->format(\DateTimeInterface::ATOM),
            'created' => $created,
            'removed' => $removed,
            'association_changes' => $associations,
            'fields' => $fields,
        ];

        if ([] === $entries) {
            return $this->result('No entry for this object over the period.', $data);
        }

        $lines = [\sprintf('%d entries between %s and %s.', \count($entries), $data['first_entry_at'], $data['last_entry_at'])];
        if ($created) {
            $lines[] = 'The object was created during the period.';
        }

        if ($removed) {
            $lines[] = 'The object was deleted during the period.';
        }

        foreach ($fields as $field => $change) {
            $lines[] = \sprintf('- %s: %s → %s (%d change%s)', $field, self::json($change['old']), self::json($change['new']), $change['changes'], 1 === $change['changes'] ? '' : 's');
        }

        if (0 < $associations) {
            $lines[] = \sprintf('%d association changes (see get_entity_history with types associate and dissociate).', $associations);
        }

        return $this->result(implode("\n", $lines), $data);
    }

    /**
     * Resolves an entity name given by the model: a readable FQCN, or the short name of exactly one readable entity.
     */
    public function resolveEntity(string $entity): string
    {
        $entity = mb_ltrim(mb_trim($entity), '\\');
        $readable = $this->reader->getReadableEntities();
        if (\in_array($entity, $readable, true)) {
            return $entity;
        }

        $matches = array_values(array_filter($readable, static fn (string $candidate): bool => 0 === strcasecmp(self::shortName($candidate), $entity)));

        return match (\count($matches)) {
            1 => $matches[0],
            0 => throw new ToolCallException(\sprintf('"%s" is not an audited entity you can read: call list_audited_entities.', $entity)),
            default => throw new ToolCallException(\sprintf('"%s" is ambiguous: use one of %s.', $entity, implode(', ', $matches))),
        };
    }

    /**
     * @param callable(): EntryCriteria $criteria
     */
    private function page(callable $criteria, ?int $limit, ?string $cursor): CallToolResult
    {
        $limit = $this->options->limit($limit);
        $page = $this->guard(fn (): EntryPage => $this->reader->find($criteria(), $limit, null === $cursor || '' === $cursor ? null : $cursor));

        $entries = array_map($this->redactor->redact(...), $page->entries);
        $items = new HistoryGrouper()->group($entries);

        $lines = [match (true) {
            [] === $entries => 'No entry found.',
            default => \sprintf('%d entries (%d actions), most recent first:', \count($entries), \count($items)),
        }];
        foreach ($items as $item) {
            $lines[] = '- '.$this->describer->describe($item);
        }

        if (null !== $page->nextCursor) {
            $lines[] = \sprintf('More entries: call again with cursor "%s".', $page->nextCursor);
        }

        return $this->result(implode("\n", $lines), [
            'entries' => $this->normalizer->normalizeAll($entries),
            'has_more' => null !== $page->nextCursor,
            'next_cursor' => $page->nextCursor,
        ]);
    }

    /**
     * Runs a read, turning the errors the model can act on into tool errors.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function guard(callable $read): mixed
    {
        try {
            return $read();
        } catch (AccessDeniedException $exception) {
            throw new ToolCallException('Access denied: '.$exception->getMessage(), 0, $exception);
        } catch (InvalidArgumentException $exception) {
            throw new ToolCallException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param array<string, mixed> $structured
     */
    private function result(string $text, array $structured): CallToolResult
    {
        return new CallToolResult([new TextContent($text)], structuredContent: $structured);
    }

    private static function date(?string $date, string $name): ?\DateTimeImmutable
    {
        if (null === $date || '' === mb_trim($date)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($date);
        } catch (\Exception) {
            throw new ToolCallException(\sprintf('"%s" is not a valid date for "%s": use ISO 8601 (2026-12-01T10:00:00Z).', $date, $name));
        }
    }

    /**
     * @param null|array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private static function strings(?array $values): array
    {
        $strings = [];
        foreach ($values ?? [] as $value) {
            if (!\is_scalar($value)) {
                throw new ToolCallException('Lists must hold strings.');
            }

            $strings[] = (string) $value;
        }

        return $strings;
    }

    private static function shortName(string $class): string
    {
        $position = mb_strrpos($class, '\\');

        return false === $position ? $class : mb_substr($class, $position + 1);
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
