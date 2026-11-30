<?php

namespace App\Concerns;

use App\Models\User;
use App\Support\Locales;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @param  bool  $withPhone  Livewire pages must opt in — validating `phone`
     *                           when the component has no `$phone` property throws
     *                           and surfaces as a 500 (e.g. settings/profile).
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null, bool $withPhone = false): array
    {
        $rules = [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId),
            'locale' => ['nullable', 'string', Rule::in(array_merge([''], Locales::codes()))],
        ];

        if ($withPhone) {
            $rules['phone'] = $this->phoneRules(required: false);
        }

        return $rules;
    }

    /**
     * Saudi-friendly mobile numbers (05XXXXXXXX / +9665XXXXXXXX). Digits-only
     * values are accepted after callers strip spaces/punctuation.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function phoneRules(bool $required = true): array
    {
        $rules = ['string', 'max:32', 'regex:/^(?:\+?966|0)?5\d{8}$/'];

        array_unshift($rules, $required ? 'required' : 'nullable');

        return $rules;
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
