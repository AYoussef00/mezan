<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['company_id', 'name', 'kind', 'account_id', 'is_cheque', 'is_card', 'is_active'])]
class PaymentMethod extends Model
{
    use BelongsToCompany;

    public const KINDS = ['cash', 'card', 'transfer', 'other'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    /**
     * The register type a seeded method starts with. Card methods still need a
     * settlement account before the register offers them.
     */
    public static function defaultKind(string $name, bool $isCard): string
    {
        return match (true) {
            strcasecmp($name, 'Cash') === 0 => 'cash',
            $isCard => 'card',
            default => 'other',
        };
    }

    /** Cash opens the drawer and settles into the register's own cash account. */
    public function isCash(): bool
    {
        return $this->kind === 'cash';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_cheque' => 'boolean',
            'is_card' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The stored name for display. Seeded names are stored in English so
     * lookups stay stable; the UI translates them (a renamed one passes through).
     */
    public function displayName(): string
    {
        return Locales::name($this->name);
    }
}
