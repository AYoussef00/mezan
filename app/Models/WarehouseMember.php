<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'company_id', 'warehouse_id', 'user_id', 'can_view', 'can_issue', 'can_receive',
    'can_approve', 'can_count', 'can_cost', 'can_manage',
])]
class WarehouseMember extends Model
{
    use BelongsToCompany;

    public const ABILITIES = ['view', 'issue', 'receive', 'approve', 'count', 'cost', 'manage'];

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return array_fill_keys(array_map(fn ($ability) => 'can_'.$ability, self::ABILITIES), 'boolean');
    }
}
