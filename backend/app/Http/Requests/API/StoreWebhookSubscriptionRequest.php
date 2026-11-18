<?php

namespace App\Http\Requests\API;

use App\Rules\SafeWebhookUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWebhookSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('super_admin');
    }

    public function rules(): array
    {
        $allowed = array_keys(config('webhooks.events', []));

        return [
            'target_url' => ['bail', 'required', 'string', 'url', 'max:2048', 'starts_with:https://', new SafeWebhookUrl],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(['*', ...$allowed])],
        ];
    }

    public function messages(): array
    {
        return [
            'target_url.starts_with' => 'Webhook URLs must use HTTPS.',
            'events.*.in' => 'Event must be one of: '.implode(', ', array_keys(config('webhooks.events', []))).'.',
        ];
    }
}
