<?php

namespace App\Http\Requests;

use App\Support\InterestRequestOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInterestRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'company' => ['required', 'string', 'min:2', 'max:160'],
            'phone' => ['required', 'string', 'max:32', 'regex:/^(?:\+?966|0)?5\d{8}$/'],
            'email' => ['required', 'email:filter', 'max:255'],
            'activity' => ['required', 'string', Rule::in(InterestRequestOptions::ACTIVITIES)],
            'team_size' => ['required', 'string', Rule::in(InterestRequestOptions::TEAM_SIZES)],
            'needs' => ['required', 'array', 'min:1'],
            'needs.*' => ['required', 'string', Rule::in(InterestRequestOptions::NEEDS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'اكتب اسمك الكامل',
            'name.min' => 'اكتب اسمك الكامل',
            'company.required' => 'اكتب اسم المنشأة',
            'company.min' => 'اكتب اسم المنشأة',
            'phone.required' => 'رقم جوال سعودي غير صحيح، مثال: 05XXXXXXXX',
            'phone.regex' => 'رقم جوال سعودي غير صحيح، مثال: 05XXXXXXXX',
            'email.required' => 'البريد الإلكتروني غير صحيح',
            'email.email' => 'البريد الإلكتروني غير صحيح',
            'activity.required' => 'اختر نوع النشاط',
            'activity.in' => 'اختر نوع النشاط',
            'team_size.required' => 'اختر عدد الموظفين',
            'team_size.in' => 'اختر عدد الموظفين',
            'needs.required' => 'اختر شيء واحد على الأقل',
            'needs.min' => 'اختر شيء واحد على الأقل',
            'needs.*.in' => 'اختر شيء واحد على الأقل',
        ];
    }
}
