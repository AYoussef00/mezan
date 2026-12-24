<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A cost center (مركز تكلفة) journal lines are charged to. Cost centers form
 * their own tree: a group center only rolls up its children, so lines may only
 * carry a non-group center.
 */
#[Fillable(['company_id', 'parent_id', 'code', 'name', 'is_group', 'is_active', 'description'])]
class CostCenter extends Model
{
    use BelongsToCompany, SoftDeletes;

    /**
     * @return BelongsTo<CostCenter, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<CostCenter, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<JournalLine, $this>
     */
    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /**
     * Active, non-group centers: the ones a line or an account default may name.
     *
     * @param  Builder<CostCenter>  $query
     * @return Builder<CostCenter>
     */
    public function scopePostable(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_group', false);
    }

    public function label(): string
    {
        return "{$this->code} — {$this->name}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_group' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
