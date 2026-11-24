<?php

namespace App\Http\Requests\API\Admin;

use App\Services\Delivery\ZoneWeatherService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateZoneWeatherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'weather_mode' => ['required', 'string', Rule::in(ZoneWeatherService::MODES)],
            'weather_eta_buffer_minutes' => ['sometimes', 'integer', 'min:0', 'max:'.ZoneWeatherService::MAX_ETA_BUFFER_MINUTES],
            'weather_message' => ['sometimes', 'nullable', 'string', 'max:255'],
            'food_surcharge' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'grocery_surcharge' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'weather_mode.in' => 'Choose Normal, Rain, Heavy rain or Extreme heat.',
            'weather_eta_buffer_minutes.max' => 'The extra delivery time can be at most '.ZoneWeatherService::MAX_ETA_BUFFER_MINUTES.' minutes.',
        ];
    }
}
