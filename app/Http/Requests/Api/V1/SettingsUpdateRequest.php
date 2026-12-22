<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Settings\SettingsValidation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Update settings JSON payload with explicit allowlisted keys and rules.
 */
class SettingsUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return SettingsValidation::apiRules();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var array<string, mixed> $payload */
            $payload = $this->all();

            foreach ($payload as $section => $value) {
                if (! in_array($section, SettingsValidation::ALLOWED_SECTIONS, true)) {
                    $validator->errors()->add($section, __('validation.prohibited', ['attribute' => $section]));

                    continue;
                }

                if (! is_array($value)) {
                    continue;
                }

                $allowedKeys = SettingsValidation::ALLOWED_KEYS[$section] ?? [];

                foreach ($value as $key => $nestedValue) {
                    $keyString = (string) $key;

                    if (! in_array($keyString, $allowedKeys, true)) {
                        $attribute = "{$section}.{$keyString}";
                        $validator->errors()->add($attribute, __('validation.prohibited', ['attribute' => $attribute]));

                        continue;
                    }

                    if ($section === 'notifications' && $keyString === 'email' && is_array($nestedValue)) {
                        foreach (array_keys($nestedValue) as $emailKey) {
                            $emailKeyString = (string) $emailKey;
                            if (! in_array($emailKeyString, SettingsValidation::ALLOWED_NOTIFICATION_EMAIL_KEYS, true)) {
                                $attribute = "notifications.email.{$emailKeyString}";
                                $validator->errors()->add($attribute, __('validation.prohibited', ['attribute' => $attribute]));
                            }
                        }
                    }
                }
            }
        });
    }
}
