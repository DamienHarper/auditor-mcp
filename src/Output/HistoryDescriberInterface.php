<?php

declare(strict_types=1);

namespace DH\Auditor\Mcp\Output;

use DH\Auditor\History\HistoryItem;

/**
 * Tells an action (the entries of one transaction) in one line of plain text, for the text content of the tool
 * results. The entries it receives are already redacted.
 *
 * The default, PlainHistoryDescriber, writes English; auditor-bundle provides one built on its HistoryPhraser
 * (translated phrases, field labels).
 */
interface HistoryDescriberInterface
{
    public function describe(HistoryItem $item): string;
}
