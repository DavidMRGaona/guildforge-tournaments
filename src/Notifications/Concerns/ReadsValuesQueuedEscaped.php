<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\Concerns;

/**
 * Until tournaments#214 the match listeners escaped names, result and reason for Markdown before
 * queueing a mail (with plain copies of some for the bell). Now they pass every value as written and
 * the mail escapes it (LiteralMailLine). A notification queued before the change comes back from the
 * queue without the mark its constructor now sets: its values are read back as written, so they are
 * never escaped twice. Its plain copies are not needed (and no longer declared, so the queue drops
 * them): undoing EscapesMarkdown is exact, since it escapes the backslash too.
 * Temporary: remove once no such notification can be waiting.
 */
trait ReadsValuesQueuedEscaped
{
    /** Set by the constructor to true; missing in a notification queued with escaped values */
    private readonly bool $valuesAsWritten;

    private function asWritten(string $value): string
    {
        return isset($this->valuesAsWritten) ? $value : (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|~])/', '$1', $value);
    }
}
