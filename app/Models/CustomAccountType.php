<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\AccountType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id',
    'name',
    'base_type',
    'sort_order',
])]
class CustomAccountType extends Model
{
    use BelongsToCompany;

    /**
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    protected function casts(): array
    {
        return [
            'base_type' => AccountType::class,
            'sort_order' => 'integer',
        ];
    }
}
