<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Legal;

use App\Application\Services\LegalPageServiceInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Where the site's privacy policy is read. Null while nobody has published it, or when that cannot be
 * checked: the link would be a 404, and whoever shows it says something that reads well without it.
 */
final readonly class PrivacyPolicyLink
{
    private const string SLUG = 'politica-de-privacidad';

    public function __construct(
        private LegalPageServiceInterface $legalPages,
    ) {}

    public function url(): ?string
    {
        try {
            $isPublished = isset($this->legalPages->getPublishedTitles()[self::SLUG]);
        } catch (Throwable $exception) {
            $this->report($exception);

            return null;
        }

        return $isPublished ? route('legal.show', ['slug' => self::SLUG]) : null;
    }

    /**
     * Once an hour: every visitor of a tournament asks
     */
    private function report(Throwable $exception): void
    {
        try {
            $isFirst = Cache::add('tournaments:legal-check-failed', true, now()->addHour());
        } catch (Throwable) {
            $isFirst = true;
        }

        if ($isFirst) {
            Log::warning('[Tournaments] Privacy policy not linked: whether it is published could not be checked', [
                'exception' => $exception::class,
            ]);
        }
    }
}
