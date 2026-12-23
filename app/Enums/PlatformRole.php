<?php

namespace App\Enums;

enum PlatformRole: string
{
    case PlatformOwner = 'platform_owner';
    case SiteAdmin = 'site_admin';
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::PlatformOwner => __('Platform owner'),
            self::SiteAdmin => __('Site admin'),
            self::User => __('User'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PlatformOwner => 'amber',
            self::SiteAdmin => 'purple',
            self::User => 'zinc',
        };
    }

    public function level(): int
    {
        return match ($this) {
            self::PlatformOwner => 3,
            self::SiteAdmin => 2,
            self::User => 1,
        };
    }

    public function isAtLeast(self $role): bool
    {
        return $this->level() >= $role->level();
    }
}
