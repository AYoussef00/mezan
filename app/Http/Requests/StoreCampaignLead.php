<?php

namespace App\Http\Requests;

use App\Support\Marketing\CampaignCatalog;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCampaignLead extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $campaign = (string) $this->route('campaign');

        return [
            'business_status' => ['required', 'string', Rule::in(CampaignCatalog::BUSINESS_STATUSES)],
            'first_name' => ['required', 'string', 'min:2', 'max:60'],
            'last_name' => ['required', 'string', 'min:2', 'max:60'],
            'phone_country' => ['required', 'string', Rule::in(array_keys(CampaignCatalog::PHONE_COUNTRIES))],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email:filter', 'max:255'],
            'company' => ['required', 'string', 'min:2', 'max:160'],
            'activity' => ['required', 'string', Rule::in(CampaignCatalog::activities($campaign))],
            'size' => ['required', 'string', Rule::in(CampaignCatalog::sizes($campaign))],
            'consent' => ['accepted'],
            'attribution' => ['nullable', 'array'],
            'attribution.*' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $country = CampaignCatalog::PHONE_COUNTRIES[$this->input('phone_country')] ?? null;
            if ($country === null || $validator->errors()->has('phone')) {
                return;
            }

            if (! preg_match($country['pattern'], CampaignCatalog::nationalNumber((string) $this->input('phone')))) {
                $validator->errors()->add('phone', __('campaigns.form.errors.phone'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'business_status.*' => __('campaigns.form.errors.choose'),
            'first_name.*' => __('campaigns.form.errors.first_name'),
            'last_name.*' => __('campaigns.form.errors.last_name'),
            'phone_country.*' => __('campaigns.form.errors.phone'),
            'phone.*' => __('campaigns.form.errors.phone'),
            'email.*' => __('campaigns.form.errors.email'),
            'company.*' => __('campaigns.form.errors.company'),
            'activity.*' => __('campaigns.form.errors.choose'),
            'size.*' => __('campaigns.form.errors.choose'),
            'consent.*' => __('campaigns.form.errors.consent'),
        ];
    }

    /**
     * Known attribution keys only, trimmed and without blanks.
     *
     * @return array<string, string>
     */
    public function attribution(): array
    {
        $raw = $this->input('attribution');
        if (! is_array($raw)) {
            return [];
        }

        return collect(CampaignCatalog::ATTRIBUTION_KEYS)
            ->mapWithKeys(fn (string $key) => [$key => is_string($raw[$key] ?? null) ? mb_substr(trim($raw[$key]), 0, 500) : ''])
            ->filter(fn (string $value) => $value !== '')
            ->all();
    }
}
