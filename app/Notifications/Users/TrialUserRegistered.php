<?php

namespace App\Notifications\Users;

use App\Models\User;
use App\Support\Http\CanonicalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TrialUserRegistered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public User $registrant) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $user = $this->registrant;

        if (! $user->isOnTrial()) {
            return (new MailMessage)
                ->subject(__('New signup awaiting activation: :name', ['name' => $user->name]))
                ->greeting(__('A new account is awaiting activation'))
                ->line(__('Name').': '.$user->name)
                ->line(__('Email').': '.$user->email)
                ->line(__('Phone').': '.($user->phone ?: '—'))
                ->line(__('Assign a plan and dates from Site Admin → Users to give this account access.'))
                ->action(__('Open users'), CanonicalUrl::to('/admin/users'));
        }

        $ends = $user->subscription_ends_at?->timezone(config('app.timezone'))->isoFormat('LL') ?? '—';

        return (new MailMessage)
            ->subject(__('New trial signup: :name', ['name' => $user->name]))
            ->greeting(__('A new trial account was created'))
            ->line(__('Name').': '.$user->name)
            ->line(__('Email').': '.$user->email)
            ->line(__('Phone').': '.($user->phone ?: '—'))
            ->line(__('Trial ends').': '.$ends)
            ->action(__('Open users'), CanonicalUrl::to('/admin/users'));
    }
}
