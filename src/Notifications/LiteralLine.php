<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications;

use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Notifications\Support\EscapesMarkdown;
use App\Notifications\Support\MailPart;
use Closure;

/**
 * A mail line carrying values a person wrote (a tournament's name, the organisation's notes, a
 * reason, a guest's name or address). The HTML part reads them escaped, so Markdown never turns
 * them into a link or emphasis; the plain text part, which is not Markdown, shows them as written
 * instead of with backslashes. A line whose values have nothing to escape is the same text as before.
 */
final class LiteralLine
{
    /**
     * $line writes the line, passing each value a person wrote through the closure it gets: the value
     * as written and, when the caller already escaped it for Markdown, that escaped copy.
     *
     * @param  Closure(Closure(string, ?string=): string): string  $line
     */
    public static function of(Closure $line): string|MailPart
    {
        $markdown = self::oneLine($line(static fn (string $value, ?string $escaped = null): string => $escaped ?? EscapesMarkdown::escape($value)));
        $text = self::oneLine($line(static fn (string $value, ?string $escaped = null): string => $value));

        // Escaped as Blade escapes a line given as text, so the HTML part is the same as before
        return $markdown === $text ? $markdown : MailPart::of(new MailContentBlock(e($markdown), $text));
    }

    /** As Laravel writes a line given as text: its lines joined by a space, trimmed */
    private static function oneLine(string $line): string
    {
        return trim(implode(' ', array_map(trim(...), preg_split('/\r\n|\r|\n/', $line) ?: [])));
    }
}
