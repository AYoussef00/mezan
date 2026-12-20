<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Locale;

/**
 * A public marketing page view. Platform-level, not company-scoped.
 * Raw IP addresses are never stored; visitors are identified by a keyed hash.
 *
 * @property int $id
 * @property Carbon $visited_at
 * @property string $path
 * @property string $page_slug
 * @property string|null $locale
 * @property string|null $country_code
 * @property bool $is_local
 * @property string $visitor_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SiteVisit extends Model
{
    protected $fillable = [
        'visited_at',
        'path',
        'page_slug',
        'locale',
        'country_code',
        'is_local',
        'visitor_hash',
    ];

    protected function casts(): array
    {
        return [
            'visited_at' => 'datetime',
            'is_local' => 'boolean',
        ];
    }

    public function countryLabel(): string
    {
        if ($this->is_local) {
            return __('Local network');
        }

        if ($this->country_code === null || $this->country_code === '') {
            return __('Unknown');
        }

        $label = Locale::getDisplayRegion('-'.$this->country_code, app()->getLocale());

        return is_string($label) && $label !== '' ? $label : $this->country_code;
    }
}
