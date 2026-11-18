<?php

namespace App\Http\Requests\API;

use App\Rules\SafeWebhookUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWebhookSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('super_admin');
    }

    public function rules(): array
    {
        $allowed = array_keys(config('webhooks.events', []));

        return [
            'target_url' => ['bail', 'sometimes', 'string', 'url', 'max:2048', 'starts_with:https://', new SafeWebhookUrl],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(['*', ...$allowed])],
            'status' => ['sometimes', 'boolean'],
        ];
    }
}
