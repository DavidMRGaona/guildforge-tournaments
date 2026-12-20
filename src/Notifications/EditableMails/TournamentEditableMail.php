<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;

/**
 * What the mails a participant receives have in common as editable mails (tournaments#212): the
 * association may change the subject, its general text and the sign-off, and add up to two buttons
 * where the mail has buttons. The greeting, the lines with the tournament's data and the main
 * button (the tournament, or a guest's signed cancellation link) stay the module's.
 */
abstract readonly class TournamentEditableMail implements EditableMailInterface
{
    private const string MODULE_PREFIX = 'tournaments.';

    public function label(): string
    {
        return __($this->editableTranslation('label'));
    }

    public function description(): string
    {
        return __($this->editableTranslation('description'));
    }

    public function placeholders(): array
    {
        return [
            $this->placeholder('name'),
            $this->placeholder('tournament'),
            // Empty when the tournament's event is gone; only the reminder always knows it
            $this->placeholder('date', mayBeEmpty: $this->dateMayBeEmpty()),
            // Always a value: the list of tournaments for a mail queued before the link existed
            $this->placeholder('tournament_url', isLink: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: false, extraButtons: $this->offersButtons());
    }

    public function defaultMainButton(): ?MailButton
    {
        return null;
    }

    public function variants(): array
    {
        return $this->guestMailDiffers()
            ? [
                'account' => __('tournaments::messages.emails.editable.variants.account'),
                'guest' => __('tournaments::messages.emails.editable.variants.guest'),
            ]
            : [];
    }

    /**
     * Whether the association may add its own buttons; «only text» otherwise.
     */
    protected function offersButtons(): bool
    {
        return true;
    }

    /**
     * Whether a guest's mail looks different (a signed cancellation link), so the preview offers both.
     */
    protected function guestMailDiffers(): bool
    {
        return false;
    }

    protected function dateMayBeEmpty(): bool
    {
        return true;
    }

    /**
     * A line of the mail's own translations, as editor HTML.
     */
    protected function paragraph(string $key): string
    {
        return '<p>'.e(__('tournaments::messages.emails.'.$key)).'</p>';
    }

    private function placeholder(string $name, bool $isLink = false, bool $mayBeEmpty = false): MailPlaceholderDTO
    {
        return new MailPlaceholderDTO(
            $name,
            __('tournaments::messages.emails.editable.placeholders.'.$name),
            isLink: $isLink,
            mayBeEmpty: $mayBeEmpty,
        );
    }

    /**
     * The panel's translations, `reminder` for `tournaments.reminder`.
     */
    private function editableTranslation(string $line): string
    {
        return 'tournaments::messages.emails.editable.'.substr($this->key(), strlen(self::MODULE_PREFIX)).'.'.$line;
    }
}
