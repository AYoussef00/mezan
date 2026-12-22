<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Support\Arr;

class UpdateStockAdjustmentRequest extends StoreStockAdjustmentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), ['adjustment_no', 'post']);
    }
}
