<?php

declare(strict_types=1);

namespace Modules\Tournaments\Http\Requests\Concerns;

use Modules\Tournaments\Infrastructure\Legal\PrivacyPolicyLink;

/**
 * An unticked consent box is told with the words of the box, which names the privacy policy only while
 * it can be read.
 */
trait AsksForDataConsent
{
    /**
     * @return array<string, string>
     */
    private function consentMessages(): array
    {
        $message = (string) (app(PrivacyPolicyLink::class)->url() !== null
            ? __('tournaments::messages.validation.gdpr_consent_required')
            : __('tournaments::messages.validation.data_consent_required'));

        return ['gdpr_consent.required' => $message, 'gdpr_consent.accepted' => $message];
    }
}
