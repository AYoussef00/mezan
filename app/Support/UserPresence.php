<?php

namespace App\Support;

use App\Enums\SecurityEvent;
use App\Models\LoginDevice;
use App\Models\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Last time a login opened the app, and whether a live session is still active.
 */
class UserPresence
{
    public const ONLINE_SECONDS = 300;

    /**
     * @param  Collection<int, int|string>|list<int|string>  $userIds
     * @return array<int, array{last_seen_at: ?Carbon, online: bool, days: ?int}>
     */
    public static function forUserIds(Collection|array $userIds): array
    {
        $ids = collect($userIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $sessions = DB::table(config('session.table', 'sessions'))
            ->select('user_id', DB::raw('max(last_activity) as last_activity'))
            ->whereIn('user_id', $ids)
            ->groupBy('user_id')
            ->pluck('last_activity', 'user_id');

        $devices = LoginDevice::query()
            ->select('user_id', DB::raw('max(last_seen_at) as last_seen_at'))
            ->whereIn('user_id', $ids)
            ->groupBy('user_id')
            ->pluck('last_seen_at', 'user_id');

        $logins = SecurityLog::query()
            ->select('user_id', DB::raw('max(recorded_at) as last_login'))
            ->whereIn('user_id', $ids)
            ->where('event', SecurityEvent::LoginSucceeded->value)
            ->groupBy('user_id')
            ->pluck('last_login', 'user_id');

        $now = now();
        $timezone = (string) config('app.timezone');
        $today = $now->copy()->timezone($timezone)->startOfDay();
        $onlineCutoff = $now->getTimestamp() - self::ONLINE_SECONDS;

        $presence = [];

        foreach ($ids as $id) {
            $sessionTs = isset($sessions[$id]) ? (int) $sessions[$id] : null;
            $candidates = [];

            if ($sessionTs) {
                $candidates[] = Carbon::createFromTimestamp($sessionTs);
            }

            if (! empty($devices[$id])) {
                $candidates[] = Carbon::parse($devices[$id]);
            }

            if (! empty($logins[$id])) {
                $candidates[] = Carbon::parse($logins[$id]);
            }

            $lastSeen = null;

            foreach ($candidates as $candidate) {
                if ($lastSeen === null || $candidate->gt($lastSeen)) {
                    $lastSeen = $candidate;
                }
            }

            $days = null;

            if ($lastSeen !== null) {
                $days = max(0, (int) $lastSeen->copy()->timezone($timezone)->startOfDay()->diffInDays($today));
            }

            $presence[$id] = [
                'last_seen_at' => $lastSeen,
                'online' => ($sessionTs !== null && $sessionTs >= $onlineCutoff)
                    || (int) auth()->id() === $id,
                'days' => $days,
            ];
        }

        return $presence;
    }

    public static function daysLabel(?int $days): string
    {
        if ($days === null) {
            return __('Never signed in');
        }

        if ($days === 0) {
            return __('Today');
        }

        if ($days === 1) {
            return __('1 day');
        }

        if ($days === 2) {
            return __('2 days');
        }

        if ($days >= 3 && $days <= 10) {
            return __(':count days', ['count' => $days]);
        }

        return __(':count day', ['count' => $days]);
    }
}
