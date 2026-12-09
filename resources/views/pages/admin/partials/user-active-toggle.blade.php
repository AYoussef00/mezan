{{-- Green on = account can sign in. Off = locked out until re-enabled. --}}
@php
    $isSelf = $user->is(auth()->user());
    $isActive = ! $user->isDisabled();
    $confirm = $isActive
        ? __('Disable :name? They will be signed out everywhere and cannot log in until you turn this back on.', ['name' => $user->name])
        : __('Let :name sign in again?', ['name' => $user->name]);
@endphp

<div
    class="mezan-user-active-toggle inline-flex items-center gap-2"
    wire:key="user-active-toggle-{{ $user->id }}-{{ $isActive ? 'on' : 'off' }}"
    title="{{ $isSelf ? __('You cannot disable your own account.') : ($isActive ? __('Account is active') : __('Account is disabled')) }}"
>
    <flux:switch
        :checked="$isActive"
        :disabled="$isSelf"
        wire:click="toggleDisabled({{ $user->id }})"
        wire:confirm="{{ $confirm }}"
        class="data-checked:bg-emerald-500! dark:data-checked:bg-emerald-500!"
        data-test="user-active-toggle"
        aria-label="{{ $isActive ? __('Account is active') : __('Account is disabled') }}"
    />
    <span @class([
        'text-xs font-medium',
        'text-emerald-700 dark:text-emerald-400' => $isActive,
        'text-zinc-500' => ! $isActive,
    ])>
        {{ $isActive ? __('On') : __('Off') }}
    </span>
</div>
