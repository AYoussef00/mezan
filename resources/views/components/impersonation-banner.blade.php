@php($actor = \App\Support\Auth\Impersonation::actor())
@if (\App\Support\Auth\Impersonation::isActive() && $actor)
    <flux:callout variant="warning" icon="eye" class="mb-6" data-test="impersonation-banner">
        <flux:callout.heading>{{ __('Signed in as :name', ['name' => auth()->user()?->name]) }}</flux:callout.heading>
        <flux:callout.text>
            {{ __('You are viewing the app as this user. Site admin: :admin.', ['admin' => $actor->email]) }}
            <form method="POST" action="{{ route('impersonation.stop') }}" class="inline">
                @csrf
                <button type="submit" class="underline font-medium" data-test="stop-impersonation">
                    {{ __('Return to your account') }}
                </button>
            </form>
        </flux:callout.text>
    </flux:callout>
@endif
