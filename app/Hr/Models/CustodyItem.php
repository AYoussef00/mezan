<?php

namespace App\Hr\Models;

use App\Concerns\BelongsToCompany;
use App\Models\Asset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustodyItem extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_custody_items';

    protected $fillable = [
        'company_id',
        'name',
        'tag',
        'serial_number',
        'category',
        'asset_id',
        'is_active',
        'notes',
    ];

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return HasMany<CustodyAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(CustodyAssignment::class, 'custody_item_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
