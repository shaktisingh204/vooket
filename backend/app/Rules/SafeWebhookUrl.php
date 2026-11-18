<?php

namespace App\Rules;

use App\Exceptions\UnsafeWebhookUrlException;
use App\Services\Integration\WebhookUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts only public HTTPS webhook targets (see WebhookUrlGuard).
 */
class SafeWebhookUrl implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a valid URL.');

            return;
        }

        try {
            app(WebhookUrlGuard::class)->inspect($value);
        } catch (UnsafeWebhookUrlException $e) {
            $fail($e->getMessage());
        }
    }
}
