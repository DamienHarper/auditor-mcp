<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Tool;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\IntegrityState;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Mcp\Options;
use DH\Auditor\Mcp\Output\EntryNormalizer;
use DH\Auditor\Mcp\Output\EntryRedactor;
use DH\Auditor\Mcp\Output\HistoryDescriberInterface;
use DH\Auditor\Mcp\Output\PlainHistoryDescriber;
use DH\Auditor\Mcp\Tests\Tool\AuditToolsTest;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\AuditStatisticsInterface;
use DH\Auditor\Reader\EntryCount;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\IntegrityStatusReaderInterface;
use DH\Auditor\Reader\ValueSide;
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
        'count_entries' => 'countEntries',
        'get_integrity_status' => 'getIntegrityStatus',
    ];

    /**
     * Operations of the entries.
     */
    private const array TYPES = ['insert', 'update', 'remove', 'associate', 'dissociate'];

    /**
     * Where a change was made (DH\\Auditor\\History\\BlameOrigin).
     */
    private const array ORIGINS = ['http', 'console', 'messenger', 'agent', 'system'];

    /**
     * Schema of the "values" parameter: changes of a field from or to a value.
     */
    private const array VALUE_ITEMS = [
        'type' => 'object',
        'properties' => [
            'field' => ['type' => 'string', 'description' => 'field name, as in the "changes" of the entries'],
            'value' => ['type' => ['string', 'number', 'boolean'], 'description' => 'value, compared as text: 42 matches 42 and "42"'],
            'side' => ['type' => 'string', 'enum' => ['old', 'new'], 'description' => 'new (default): changed to the value; old: changed from it'],
        ],
        'required' => ['field', 'value'],
        'additionalProperties' => false,
    ];

    /**
     * Schema of the "extraData" parameter: values of the extra data, by key (nested keys separated by dots).
     */
    private const array EXTRA_DATA = [
        'type' => ['object', 'null'],
        'description' => 'values of the extra data of the entries, by key (nested keys separated by dots); needs the extra data to be exposed',
        'additionalProperties' => ['type' => ['string', 'number', 'boolean']],
        'default' => null,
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
     * The tools this reader supports, name => method: count_entries needs an AuditStatisticsInterface reader,
     * get_integrity_status an IntegrityStatusReaderInterface one, and the integrityStatus option.
     *
     * @return array<string, string>
     */
    public function available(): array
    {
        $tools = self::TOOLS;
        if (!$this->reader instanceof AuditStatisticsInterface) {
            unset($tools['count_entries']);
        }

        if (!$this->reader instanceof IntegrityStatusReaderInterface || !$this->options->integrityStatus) {
            unset($tools['get_integrity_status']);
        }

        return $tools;
    }

    /**
     * Lists the audited entities (classes) whose audit log the current user can read. Call it first: the other
     * tools take these entity names (the fully qualified class name, or its short name when it is unique).
     */
    #[McpTool(name: 'list_audited_entities', title: 'List audited entities', annotations: new ToolAnnotations(title: 'List audited entities', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function listAuditedEntities(): CallToolResult
    {
        $entities = \array_map(static fn (string $entity): array => ['name' => $entity, 'short_name' => self::shortName($entity)], $this->reader->getReadableEntities());
        $text = [] === $entities
            ? 'No audited entity can be read.'
            : \count($entities)." audited entities can be read:\n".implode("\n", \array_map(static fn (array $entity): string => '- '.$entity['name'], $entities));

        return $this->result($text, ['entities' => $entities]);
    }

    /**
     * History of one object (an entity instance): who changed what, and when, most recent first. The first page tells
     * whether the object is deleted (its last action removed it).
     *
     * @param string                                                        $entity         entity class (fully qualified, or its short name when unique)
     * @param string                                                        $id             identifier of the object
     * @param null|list<string>                                             $types          operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string>                                             $fields         keep the entries that changed one of these fields
     * @param null|list<string>                                             $userIds        ids of the users who made the changes (the "user.id" of the entries)
     * @param null|list<string>                                             $origins        where the changes were made: http (web request), console (command), messenger (worker), agent (AI agent of the application), system
     * @param null|bool                                                     $anonymous      true: only the changes made without user (false or null: no filter)
     * @param null|bool                                                     $impersonated   true: only the changes made while a user impersonated another one (false or null: no filter)
     * @param null|string                                                   $impersonatorId only the changes made while this user impersonated another one
     * @param null|list<array{field: string, value: scalar, side?: string}> $values         changes of fields from or to values, all must match
     * @param null|array<string, scalar>                                    $extraData      values of the extra data of the entries, by key (nested keys separated by dots)
     * @param null|string                                                   $since          ISO 8601 date: entries created at or after it
     * @param null|string                                                   $until          ISO 8601 date: entries created before it
     * @param null|int                                                      $limit          entries per page (actions are never split, so a page may hold a few more)
     * @param null|string                                                   $cursor         next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'get_entity_history', title: 'Get the history of an object', annotations: new ToolAnnotations(title: 'Get the history of an object', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getEntityHistory(
        string $entity,
        string $id,
        #[Schema(items: ['type' => 'string', 'enum' => self::TYPES])]
        ?array $types = null,
        ?array $fields = null,
        ?array $userIds = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::ORIGINS])]
        ?array $origins = null,
        ?bool $anonymous = null,
        ?bool $impersonated = null,
        ?string $impersonatorId = null,
        #[Schema(items: self::VALUE_ITEMS)]
        ?array $values = null,
        #[Schema(definition: self::EXTRA_DATA)]
        ?array $extraData = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        $entity = $this->resolveEntity($entity);

        return $this->page(fn (): EntryCriteria => new EntryCriteria(
            entities: [$entity],
            objectId: $id,
            types: $this->strings($types),
            blameIds: $this->strings($userIds),
            changedFields: $this->strings($fields),
            since: $this->date($since, 'since'),
            until: $this->date($until, 'until'),
            origins: $this->strings($origins),
            anonymous: true === $anonymous,
            impersonated: true === $impersonated,
            impersonatorId: $this->optional($impersonatorId),
            fieldValues: $this->fieldValues($values, [$entity]),
            extraData: $this->extraData($extraData),
        ), $limit, $cursor, function () use ($entity, $id): array {
            $deleted = $this->isDeleted($entity, $id);

            return [['deleted' => $deleted], $deleted ? ['The object is deleted: its last action removed it.'] : []];
        });
    }

    /**
     * History of an audit root: the entries of the root object and of the objects attached to it (for example an
     * order and its lines, a customer and its addresses), most recent first.
     *
     * @param string                                                        $rootEntity     entity class of the root (fully qualified, or its short name when unique)
     * @param string                                                        $rootId         identifier of the root object
     * @param null|list<string>                                             $entities       entities to read (the root entity included), all by default
     * @param null|list<string>                                             $paths          root paths to keep (as declared by #[AuditRoot]); leaves the root's own entries out
     * @param null|list<string>                                             $types          operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string>                                             $fields         keep the entries that changed one of these fields
     * @param null|list<string>                                             $userIds        ids of the users who made the changes (the "user.id" of the entries)
     * @param null|list<string>                                             $origins        where the changes were made: http (web request), console (command), messenger (worker), agent (AI agent of the application), system
     * @param null|bool                                                     $anonymous      true: only the changes made without user (false or null: no filter)
     * @param null|bool                                                     $impersonated   true: only the changes made while a user impersonated another one (false or null: no filter)
     * @param null|string                                                   $impersonatorId only the changes made while this user impersonated another one
     * @param null|list<array{field: string, value: scalar, side?: string}> $values         changes of fields from or to values, all must match
     * @param null|array<string, scalar>                                    $extraData      values of the extra data of the entries, by key (nested keys separated by dots)
     * @param null|string                                                   $since          ISO 8601 date: entries created at or after it
     * @param null|string                                                   $until          ISO 8601 date: entries created before it
     * @param null|int                                                      $limit          entries per page (actions are never split, so a page may hold a few more)
     * @param null|string                                                   $cursor         next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'get_root_history', title: 'Get the history of an aggregate', annotations: new ToolAnnotations(title: 'Get the history of an aggregate', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getRootHistory(
        string $rootEntity,
        string $rootId,
        ?array $entities = null,
        ?array $paths = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::TYPES])]
        ?array $types = null,
        ?array $fields = null,
        ?array $userIds = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::ORIGINS])]
        ?array $origins = null,
        ?bool $anonymous = null,
        ?bool $impersonated = null,
        ?string $impersonatorId = null,
        #[Schema(items: self::VALUE_ITEMS)]
        ?array $values = null,
        #[Schema(definition: self::EXTRA_DATA)]
        ?array $extraData = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(function () use ($rootEntity, $rootId, $entities, $paths, $types, $fields, $userIds, $origins, $anonymous, $impersonated, $impersonatorId, $values, $extraData, $since, $until): EntryCriteria {
            $entities = $this->entities($entities);

            return new EntryCriteria(
                entities: $entities,
                rootClass: $this->resolveEntity($rootEntity),
                rootId: $rootId,
                rootPaths: $this->strings($paths),
                types: $this->strings($types),
                blameIds: $this->strings($userIds),
                changedFields: $this->strings($fields),
                since: $this->date($since, 'since'),
                until: $this->date($until, 'until'),
                origins: $this->strings($origins),
                anonymous: true === $anonymous,
                impersonated: true === $impersonated,
                impersonatorId: $this->optional($impersonatorId),
                fieldValues: $this->fieldValues($values, $entities),
                extraData: $this->extraData($extraData),
            );
        }, $limit, $cursor);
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
     * deletions of a class, the changes made by commands, who set a field to a value… Without criteria, returns the
     * most recent activity.
     *
     * @param null|list<string>                                             $entities       entity classes to read (fully qualified, or short names when unique), all by default
     * @param null|list<string>                                             $userIds        ids of the users who made the changes (the "user.id" of the entries)
     * @param null|list<string>                                             $types          operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string>                                             $fields         keep the entries that changed one of these fields
     * @param null|list<string>                                             $origins        where the changes were made: http (web request), console (command), messenger (worker), agent (AI agent of the application), system
     * @param null|bool                                                     $anonymous      true: only the changes made without user (false or null: no filter)
     * @param null|bool                                                     $impersonated   true: only the changes made while a user impersonated another one (false or null: no filter)
     * @param null|string                                                   $impersonatorId only the changes made while this user impersonated another one
     * @param null|list<array{field: string, value: scalar, side?: string}> $values         changes of fields from or to values, all must match
     * @param null|array<string, scalar>                                    $extraData      values of the extra data of the entries, by key (nested keys separated by dots)
     * @param null|string                                                   $since          ISO 8601 date: entries created at or after it
     * @param null|string                                                   $until          ISO 8601 date: entries created before it
     * @param null|int                                                      $limit          entries per page (actions are never split, so a page may hold a few more)
     * @param null|string                                                   $cursor         next_cursor of the previous page, to read older entries
     */
    #[McpTool(name: 'search_entries', title: 'Search the audit log', annotations: new ToolAnnotations(title: 'Search the audit log', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function searchEntries(
        ?array $entities = null,
        ?array $userIds = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::TYPES])]
        ?array $types = null,
        ?array $fields = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::ORIGINS])]
        ?array $origins = null,
        ?bool $anonymous = null,
        ?bool $impersonated = null,
        ?string $impersonatorId = null,
        #[Schema(items: self::VALUE_ITEMS)]
        ?array $values = null,
        #[Schema(definition: self::EXTRA_DATA)]
        ?array $extraData = null,
        ?string $since = null,
        ?string $until = null,
        #[Schema(minimum: 1)]
        ?int $limit = null,
        ?string $cursor = null,
    ): CallToolResult {
        return $this->page(fn (): EntryCriteria => $this->criteria($entities, null, $userIds, $types, $fields, $origins, $anonymous, $impersonated, $impersonatorId, $values, $extraData, $since, $until), $limit, $cursor);
    }

    /**
     * Counts the entries and the actions (transactions) matching criteria, in total, per entity and optionally per
     * day: how active a user was, how many orders were cancelled last month, when the changes of an object happened….
     *
     * @param null|list<string>                                             $entities       entity classes to read (fully qualified, or short names when unique), all by default
     * @param null|string                                                   $id             identifier of one object (needs exactly one entity)
     * @param null|list<string>                                             $userIds        ids of the users who made the changes (the "user.id" of the entries)
     * @param null|list<string>                                             $types          operations to keep: insert, update, remove, associate, dissociate
     * @param null|list<string>                                             $fields         keep the entries that changed one of these fields
     * @param null|list<string>                                             $origins        where the changes were made: http (web request), console (command), messenger (worker), agent (AI agent of the application), system
     * @param null|bool                                                     $anonymous      true: only the changes made without user (false or null: no filter)
     * @param null|bool                                                     $impersonated   true: only the changes made while a user impersonated another one (false or null: no filter)
     * @param null|string                                                   $impersonatorId only the changes made while this user impersonated another one
     * @param null|list<array{field: string, value: scalar, side?: string}> $values         changes of fields from or to values, all must match
     * @param null|array<string, scalar>                                    $extraData      values of the extra data of the entries, by key (nested keys separated by dots)
     * @param null|string                                                   $since          ISO 8601 date: entries created at or after it
     * @param null|string                                                   $until          ISO 8601 date: entries created before it
     * @param null|bool                                                     $byDay          true: also count the actions of each day
     */
    #[McpTool(name: 'count_entries', title: 'Count the audit log', annotations: new ToolAnnotations(title: 'Count the audit log', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function countEntries(
        ?array $entities = null,
        ?string $id = null,
        ?array $userIds = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::TYPES])]
        ?array $types = null,
        ?array $fields = null,
        #[Schema(items: ['type' => 'string', 'enum' => self::ORIGINS])]
        ?array $origins = null,
        ?bool $anonymous = null,
        ?bool $impersonated = null,
        ?string $impersonatorId = null,
        #[Schema(items: self::VALUE_ITEMS)]
        ?array $values = null,
        #[Schema(definition: self::EXTRA_DATA)]
        ?array $extraData = null,
        ?string $since = null,
        ?string $until = null,
        ?bool $byDay = null,
    ): CallToolResult {
        $reader = $this->reader;
        if (!$reader instanceof AuditStatisticsInterface) {
            throw new ToolCallException('This audit log cannot count its entries.');
        }

        [$count, $days] = $this->guard(function () use ($reader, $entities, $id, $userIds, $types, $fields, $origins, $anonymous, $impersonated, $impersonatorId, $values, $extraData, $since, $until, $byDay): array {
            $criteria = $this->criteria($entities, $id, $userIds, $types, $fields, $origins, $anonymous, $impersonated, $impersonatorId, $values, $extraData, $since, $until);

            return [$reader->count($criteria), true === $byDay ? $reader->countActionsByDay($criteria) : null];
        });
        \assert($count instanceof EntryCount);

        $lines = [\sprintf('%d entries (%d actions).', $count->entries, $count->actions)];
        foreach ($count->entities as $entity => $counts) {
            $lines[] = \sprintf('- %s: %d entries (%d actions)', $entity, $counts['entries'], $counts['actions']);
        }

        $data = ['entries' => $count->entries, 'actions' => $count->actions, 'entities' => (object) $count->entities];
        if (\is_array($days)) {
            $lines[] = [] === $days ? 'No action by day.' : 'Actions by day:';
            foreach ($days as $day => $actions) {
                $lines[] = \sprintf('- %s: %d', $day, $actions);
            }

            $data['by_day'] = (object) $days;
        }

        return $this->result(implode("\n", $lines), $data);
    }

    /**
     * Integrity of the audit tables chained by hash (tamper evidence), as the last recorded verification left it:
     * whether it found the chain intact, when it ran, the last signed seal and the entries written since. Verifies
     * nothing itself (the application verifies on a schedule): an old verification means the state may have changed
     * since. Entities whose audit table is not chained are not listed, nor those whose status cannot be read (a call
     * with the entity tells why).
     *
     * @param null|string $entity entity class (fully qualified, or its short name when unique); all the readable chained entities when null
     */
    #[McpTool(name: 'get_integrity_status', title: 'Get the integrity status of the audit log', annotations: new ToolAnnotations(title: 'Get the integrity status of the audit log', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function getIntegrityStatus(?string $entity = null): CallToolResult
    {
        $reader = $this->reader;
        if (!$reader instanceof IntegrityStatusReaderInterface || !$this->options->integrityStatus) {
            throw new ToolCallException('This audit log does not tell its integrity.');
        }

        $entity = $this->optional($entity);
        $resolved = null === $entity ? null : $this->resolveEntity($entity);
        $statuses = $this->guard(static function () use ($reader, $resolved): array {
            if (null === $resolved) {
                return array_values($reader->getIntegrityStatuses());
            }

            $status = $reader->getIntegrityStatus($resolved);

            return $status instanceof IntegrityStatus ? [$status] : [];
        });

        /** @var list<IntegrityStatus> $statuses */
        if ([] === $statuses) {
            $text = null === $resolved
                ? 'No audit table you can read has an integrity status: integrity is not enabled, or the status of a table cannot be read (get_integrity_status with its entity tells).'
                : \sprintf('The audit table of %s is not chained: integrity is not enabled for it.', $resolved);

            return $this->result($text, ['statuses' => []]);
        }

        $lines = [];
        $data = [];
        foreach ($statuses as $status) {
            $lines[] = '- '.$this->describeIntegrity($status);
            $row = $status->toArray();
            if (\is_array($row['last_verification']) && IntegrityState::Untrusted === $status->state()) {
                // what a record that cannot be trusted claims is left out
                $row['last_verification'] = ['verified_at' => $row['last_verification']['verified_at'], 'signature' => $row['last_verification']['signature']];
            } elseif (\is_array($row['last_verification'])) {
                // objects, also when empty
                $row['last_verification']['violations'] = (object) $row['last_verification']['violations'];
                $row['last_verification']['notices'] = (object) $row['last_verification']['notices'];
            }

            $data[] = $row;
        }

        return $this->result(implode("\n", $lines), ['statuses' => $data]);
    }

    /**
     * Net changes of one object over a period, or between two of its actions: for each changed field, its value at the
     * start and at the end, and how many times it changed. Without bounds, compares the first and the last known
     * values. Tells whether the object is deleted now.
     *
     * @param string      $entity          entity class (fully qualified, or its short name when unique)
     * @param string      $id              identifier of the object
     * @param null|string $since           ISO 8601 date: start of the period (inclusive)
     * @param null|string $until           ISO 8601 date: end of the period (exclusive)
     * @param null|string $fromTransaction transaction id of an action of the object: compare from the state it left (its changes excluded)
     * @param null|string $toTransaction   transaction id of an action of the object: compare up to the state it left (its changes included)
     */
    #[McpTool(name: 'diff_between', title: 'Compare an object between two dates or actions', annotations: new ToolAnnotations(title: 'Compare an object between two dates or actions', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false))]
    public function diffBetween(
        string $entity,
        string $id,
        ?string $since = null,
        ?string $until = null,
        ?string $fromTransaction = null,
        ?string $toTransaction = null,
    ): CallToolResult {
        $entity = $this->resolveEntity($entity);
        $fromTransaction = $this->optional($fromTransaction);
        $toTransaction = $this->optional($toTransaction);
        [$entries, $deleted] = $this->guard(function () use ($entity, $id, $since, $until, $fromTransaction, $toTransaction): array {
            if (null !== $fromTransaction && $fromTransaction === $toTransaction) {
                throw new ToolCallException('"fromTransaction" and "toTransaction" must be two different actions.');
            }

            $since = $this->date($since, 'since');
            $until = $this->date($until, 'until');
            // the dates of the actions bound the read; between() then sorts out the entries of the same instants
            $from = null === $fromTransaction ? null : $this->span($entity, $id, $fromTransaction);
            $to = null === $toTransaction ? null : $this->span($entity, $id, $toTransaction);
            if (null !== $from && null !== $to && $from[0] > $to[1]) {
                throw new ToolCallException('"fromTransaction" must be an action older than "toTransaction".');
            }

            if (null !== $from && (!$since instanceof \DateTimeImmutable || $since < $from[0])) {
                $since = $from[0];
            }

            if (null !== $to) {
                $bound = $to[1]->modify('+1 second');
                $until = !$until instanceof \DateTimeImmutable || $bound < $until ? $bound : $until;
            }

            $criteria = new EntryCriteria(entities: [$entity], objectId: $id, since: $since, until: $until);
            $entries = [];
            $after = null;
            do {
                $page = $this->reader->find($criteria, $this->options->maxLimit, $after);
                array_push($entries, ...$page->entries);
                if (\count($entries) > $this->options->maxDiffEntries) {
                    throw new ToolCallException(\sprintf('More than %d entries changed this object over the period: narrow it with "since" and "until", or "fromTransaction" and "toTransaction".', $this->options->maxDiffEntries));
                }

                $after = $page->nextCursor;
            } while (null !== $after);

            return [$this->between($entries, $fromTransaction, $toTransaction), $this->isDeleted($entity, $id)];
        });
        \assert(\is_array($entries) && \is_bool($deleted));

        /** @var list<Entry> $entries */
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
            'from_transaction' => $fromTransaction,
            'to_transaction' => $toTransaction,
            'entries_read' => \count($entries),
            'first_entry_at' => $first?->createdAt?->format(\DateTimeInterface::ATOM),
            'last_entry_at' => $last?->createdAt?->format(\DateTimeInterface::ATOM),
            'created' => $created,
            'removed' => $removed,
            'association_changes' => $associations,
            'fields' => $fields,
            'deleted' => $deleted,
        ];

        if ([] === $entries) {
            return $this->result('No entry for this object over the period.'.($deleted ? ' The object is deleted.' : ''), $data);
        }

        $lines = [\sprintf('%d entries between %s and %s.', \count($entries), $data['first_entry_at'], $data['last_entry_at'])];
        if ($created) {
            $lines[] = 'The object was created during the period.';
        }

        if ($removed) {
            $lines[] = 'The object was deleted during the period.';
        }

        if ($deleted && !$removed) {
            $lines[] = 'The object is deleted.';
        }

        foreach ($fields as $field => $change) {
            $lines[] = \sprintf('- %s: %s → %s (%d change%s)', $field, $this->json($change['old']), $this->json($change['new']), $change['changes'], 1 === $change['changes'] ? '' : 's');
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
     * @param callable(): EntryCriteria                                        $criteria
     * @param null|callable(): array{0: array<string, mixed>, 1: list<string>} $firstPage on the first page only: data added to the structured content, and notes added to the text before its first line
     */
    private function page(callable $criteria, ?int $limit, ?string $cursor, ?callable $firstPage = null): CallToolResult
    {
        $limit = $this->options->limit($limit);
        $cursor = null === $cursor || '' === $cursor ? null : $cursor;
        [$page, [$data, $notes]] = $this->guard(function () use ($criteria, $limit, $cursor, $firstPage): array {
            $built = $criteria();

            return [$this->reader->find($built, $limit, $cursor), null === $cursor && null !== $firstPage ? $firstPage() : [[], []]];
        });
        \assert($page instanceof EntryPage);

        $entries = \array_map($this->redactor->redact(...), $page->entries);
        $items = new HistoryGrouper()->group($entries);

        $lines = [match (true) {
            [] === $entries => 'No entry found.',
            default => \sprintf('%d entries (%d actions), most recent first:', \count($entries), \count($items)),
        }];
        array_splice($lines, 0, 0, $notes);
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
        ] + $data);
    }

    /**
     * Criteria of the searches and counts.
     *
     * @param null|array<array-key, mixed> $entities
     * @param null|array<array-key, mixed> $userIds
     * @param null|array<array-key, mixed> $types
     * @param null|array<array-key, mixed> $fields
     * @param null|array<array-key, mixed> $origins
     * @param null|array<array-key, mixed> $values
     * @param null|array<array-key, mixed> $extraData
     */
    private function criteria(?array $entities, ?string $id, ?array $userIds, ?array $types, ?array $fields, ?array $origins, ?bool $anonymous, ?bool $impersonated, ?string $impersonatorId, ?array $values, ?array $extraData, ?string $since, ?string $until): EntryCriteria
    {
        $entities = $this->entities($entities);
        $id = $this->optional($id);
        if (null !== $id && 1 !== \count($entities ?? [])) {
            throw new ToolCallException('"id" needs exactly one entity in "entities".');
        }

        return new EntryCriteria(
            entities: $entities,
            objectId: $id,
            types: $this->strings($types),
            blameIds: $this->strings($userIds),
            changedFields: $this->strings($fields),
            since: $this->date($since, 'since'),
            until: $this->date($until, 'until'),
            origins: $this->strings($origins),
            anonymous: true === $anonymous,
            impersonated: true === $impersonated,
            impersonatorId: $this->optional($impersonatorId),
            fieldValues: $this->fieldValues($values, $entities),
            extraData: $this->extraData($extraData),
        );
    }

    /**
     * @param null|array<array-key, mixed> $entities
     *
     * @return null|list<string>
     */
    private function entities(?array $entities): ?array
    {
        return null === $entities || [] === $entities ? null : array_values(array_unique(\array_map($this->resolveEntity(...), $this->strings($entities))));
    }

    /**
     * The value criteria, refused on a redacted field (searching it would tell its values) and when value search is
     * off.
     *
     * @param null|array<array-key, mixed> $values
     * @param null|list<string>            $entities entities searched, all the readable ones when null
     *
     * @return list<FieldValue>
     */
    private function fieldValues(?array $values, ?array $entities): array
    {
        if (null === $values || [] === $values) {
            return [];
        }

        if (!$this->options->valueSearch) {
            throw new ToolCallException('Searching by value is disabled on this server.');
        }

        // the entities whose entries the search reads: the readable subclasses of the searched ones (inheritance) too
        $readable = $this->reader->getReadableEntities();
        $entities = null === $entities ? $readable : [...$entities, ...array_filter($readable, static fn (string $candidate): bool => array_any($entities, static fn (string $entity): bool => is_a($candidate, $entity, true)))];
        $criteria = [];
        foreach ($values as $value) {
            if (!\is_array($value) || !\is_string($value['field'] ?? null) || !\is_scalar($value['value'] ?? null)) {
                throw new ToolCallException('Each item of "values" must hold a "field" (string) and a "value" (string, number or boolean).');
            }

            $side = $value['side'] ?? ValueSide::New->value;
            $side = \is_string($side) ? ValueSide::tryFrom($side) : null;
            if (!$side instanceof ValueSide) {
                throw new ToolCallException('The "side" of a value must be "old" or "new".');
            }

            $field = $value['field'];
            if (array_any($entities, fn (string $entity): bool => $this->options->isRedacted($entity, $field))) {
                throw new ToolCallException(\sprintf('The values of "%s" are redacted: they cannot be searched.', $field));
            }

            $this->checkSearchedLength($value['value']);

            $criteria[] = new FieldValue($field, $value['value'], $side);
        }

        return $criteria;
    }

    /**
     * The extra data criteria, refused when the extra data is not exposed (searching it would tell its values).
     *
     * @param null|array<array-key, mixed> $extraData
     *
     * @return array<string, scalar>
     */
    private function extraData(?array $extraData): array
    {
        if (null === $extraData || [] === $extraData) {
            return [];
        }

        if (!$this->options->exposeExtraData) {
            throw new ToolCallException('The extra data is not exposed on this server: it cannot be searched.');
        }

        $criteria = [];
        foreach ($extraData as $key => $value) {
            if (!\is_scalar($value)) {
                throw new ToolCallException('The values of "extraData" must be strings, numbers or booleans.');
            }

            $this->checkSearchedLength($value);

            $criteria[(string) $key] = $value;
        }

        return $criteria;
    }

    /**
     * Refuses to search a string longer than the values the tools show: the search would tell a value that is only
     * shown truncated.
     */
    private function checkSearchedLength(bool|float|int|string $value): void
    {
        $max = $this->options->maxValueLength;
        if (\is_string($value) && 0 < $max && mb_strlen($value) > $max) {
            throw new ToolCallException(\sprintf('A searched value cannot be longer than %d characters, the length of the values shown.', $max));
        }
    }

    /**
     * Whether the last action of the object removed it.
     */
    private function isDeleted(string $entity, string $id): bool
    {
        $page = $this->reader->find(new EntryCriteria(entities: [$entity], objectId: $id), 1);

        // a page of one entry holds the whole last action
        return array_any($page->entries, static fn (Entry $entry): bool => TransactionType::Remove->value === $entry->type);
    }

    /**
     * The entries (most recent first) written after the action $from and up to the action $to included.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private function between(array $entries, ?string $from, ?string $to): array
    {
        $end = null === $to ? 0 : $this->position($entries, $to);
        if (null === $from) {
            return \array_slice($entries, $end);
        }

        $start = $this->position($entries, $from);
        if ($start < $end) {
            throw new ToolCallException('"fromTransaction" must be an action older than "toTransaction".');
        }

        return \array_slice($entries, $end, $start - $end);
    }

    /**
     * Dates of the first and the last entries of an action of the object.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function span(string $entity, string $id, string $transactionId): array
    {
        $dates = array_filter(\array_map(static fn (Entry $entry): ?\DateTimeImmutable => $entry->createdAt, $this->reader->find(new EntryCriteria(entities: [$entity], objectId: $id, transactionId: $transactionId), $this->options->maxLimit)->entries));
        if ([] === $dates) {
            throw new ToolCallException(\sprintf('"%s" is not an action of this object: use the transaction_id of one of its entries.', $transactionId));
        }

        return [min($dates), max($dates)];
    }

    /**
     * Position of the most recent entry of an action in $entries.
     *
     * @param list<Entry> $entries
     */
    private function position(array $entries, string $transactionId): int
    {
        foreach ($entries as $index => $entry) {
            if ($entry->transactionId === $transactionId) {
                return $index;
            }
        }

        throw new ToolCallException(\sprintf('"%s" is not an action of this object (over the period): use the transaction_id of one of its entries.', $transactionId));
    }

    /**
     * One line of text for the integrity status of a table.
     */
    private function describeIntegrity(IntegrityStatus $status): string
    {
        $record = $status->lastVerification;
        $parts = [match ($status->state()) {
            IntegrityState::NotVerified => 'never verified',
            IntegrityState::Untrusted => \sprintf('last verification record not trusted (signature %s: %s): treat the table as not verified, and check its verification records', $status->verificationSignature?->value, match ($status->verificationSignature) {
                SignatureStatus::UnknownKey => 'signed with a key that is not among the verify keys, or written outside the application',
                SignatureStatus::UnsupportedAlgorithm => 'written by a newer version, or outside the application',
                default => 'the record was changed after it was signed, or written outside the application',
            }),
            IntegrityState::Verified => \sprintf('intact at the last verification, %s (%s%s)', $record?->verifiedAt->format(\DateTimeInterface::ATOM), self::plural($record->entries ?? 0, 'entry', 'entries'), true === $record?->fromLastSeal ? ', from the last seal' : ''),
            IntegrityState::Failed => \sprintf('%s at the last verification, %s', self::plural($record->violationCount ?? 0, 'violation', 'violations'), $record?->verifiedAt->format(\DateTimeInterface::ATOM)).([] === ($record->violations ?? []) ? '' : ' ('.$this->counts($record->violations ?? []).')'),
        }];
        if ($record instanceof VerificationRecord && IntegrityState::Untrusted !== $status->state()) {
            if (SignatureStatus::Unsigned === $status->verificationSignature) {
                $parts[] = 'record unsigned';
            } elseif (!$status->verificationSignature instanceof SignatureStatus) {
                $parts[] = 'record signature not checked (no key)';
            }

            if ([] !== $record->notices) {
                $parts[] = 'notices: '.$this->counts($record->notices);
            }
        }

        // a later run that does not tell the state: a verification from the last seal after a failure, or a record
        // that cannot be read
        if ($status->lastRunAt instanceof \DateTimeImmutable && (!$record instanceof VerificationRecord || $status->lastRunAt > $record->verifiedAt)) {
            $parts[] = \sprintf('latest run %s', $status->lastRunAt->format(\DateTimeInterface::ATOM));
        }

        $seal = $status->lastSeal;
        $parts[] = $seal instanceof Checkpoint
            ? \sprintf('last sealed %s%s', $seal->createdAt->format(\DateTimeInterface::ATOM), [] === $seal->timestamps ? '' : ' (with a timestamp token, not checked here)')
            : 'no seal (never sealed, or the last seal cannot be read or does not verify)';
        $since = $seal instanceof Checkpoint ? 'written since' : 'in all';
        $parts[] = $status->hasMoreUnsealedEntries()
            ? \sprintf('more than %d entries %s', IntegrityStatus::UNSEALED_COUNT_LIMIT, $since)
            : \sprintf('%s %s', self::plural($status->unsealedEntries, 'entry', 'entries'), $since);
        if ($status->adoptionInProgress) {
            $parts[] = 'an adoption of older entries is in progress';
        }

        return \sprintf('%s (%s): %s.', $status->entity, $status->auditTable, implode('; ', $parts));
    }

    private static function plural(int $count, string $one, string $many): string
    {
        return \sprintf('%d %s', $count, 1 === $count ? $one : $many);
    }

    /**
     * @param array<string, int> $counts
     */
    private function counts(array $counts): string
    {
        return implode(', ', \array_map(static fn (string $kind, int $count): string => $kind.' '.$count, array_keys($counts), $counts));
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

    private function optional(?string $value): ?string
    {
        return null === $value || '' === mb_trim($value) ? null : mb_trim($value);
    }

    private function date(?string $date, string $name): ?\DateTimeImmutable
    {
        if (null === $date || '' === mb_trim($date)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($date);
        } catch (\Exception $e) {
            throw new ToolCallException(\sprintf('"%s" is not a valid date for "%s": use ISO 8601 (2026-12-01T10:00:00Z).', $date, $name), previous: $e);
        }
    }

    /**
     * @param null|array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private function strings(?array $values): array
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

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
