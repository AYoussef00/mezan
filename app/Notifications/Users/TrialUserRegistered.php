<?php

namespace App\Notifications\Users;

use App\Models\User;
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
        $ends = $user->subscription_ends_at?->timezone(config('app.timezone'))->isoFormat('LL') ?? '—';

        return (new MailMessage)
            ->subject(__('New trial signup: :name', ['name' => $user->name]))
            ->greeting(__('A new trial account was created'))
            ->line(__('Name').': '.$user->name)
            ->line(__('Email').': '.$user->email)
            ->line(__('Phone').': '.($user->phone ?: '—'))
            ->line(__('Trial ends').': '.$ends)
            ->action(__('Open users'), url('/admin/users'));
    }
}
