<x-layouts::auth.cloud :title="__('Log in')">
    <div class="mizan-auth-cloud__form flex flex-col gap-5">
        <x-auth-session-status class="text-center text-primary" :status="session('status')" />

        <x-passkey-verify />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-4">
            @csrf

            <flux:input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                icon="user"
                :placeholder="__('Login ID')"
                class="mizan-auth-cloud__field"
            />

            <div class="relative">
                <flux:input
                    name="password"
                    :label="__('Password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    icon="lock-closed"
                    :placeholder="__('Password')"
                    viewable
                    class="mizan-auth-cloud__field"
                />

                @if (Route::has('password.request'))
                    <div class="mt-2 text-end">
                        <a href="{{ route('password.request') }}" class="mizan-auth-cloud__link" wire:navigate>
                            {{ __('Can\'t access your account?') }}
                        </a>
                    </div>
                @endif
            </div>

            <flux:checkbox
                name="remember"
                :label="__('Remember me')"
                :checked="old('remember')"
                class="mizan-auth-cloud__remember"
            />

            <x-turnstile action="login" />

            <button type="submit" class="mizan-auth-cloud__submit" data-test="login-button">
                {{ __('Log in') }}
            </button>
        </form>
    </div>
</x-layouts::auth.cloud>
