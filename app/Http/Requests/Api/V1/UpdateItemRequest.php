<?php

namespace App\Http\Requests\Api\V1;

class UpdateItemRequest extends StoreItemRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        if ($this->isMethod('patch')) {
            foreach (['name', 'income_account_id'] as $field) {
                array_unshift($rules[$field], 'sometimes');
            }
        }

        return $rules;
    }
}
