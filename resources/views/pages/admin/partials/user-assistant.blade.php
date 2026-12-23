@if ($user->site_admin)
<div class="flex flex-col items-start gap-1.5" wire:key="assistant-toggle-{{ $user->id }}-{{ (int) $user->assistant_enabled }}-{{ $user->assistant_generation }}">
    <div class="inline-flex items-center gap-2">
        <flux:switch
            :checked="$user->assistant_enabled"
            wire:click="toggleAssistant({{ $user->id }})"
            data-test="assistant-enabled-toggle"
            aria-label="{{ $user->assistant_enabled ? __('Chat is on') : __('Chat is off') }}"
        />
        <span @class([
            'text-xs font-medium',
            'text-emerald-700 dark:text-emerald-400' => $user->assistant_enabled,
            'text-zinc-500' => ! $user->assistant_enabled,
        ])>{{ $user->assistant_enabled ? __('On') : __('Off') }}</span>
    </div>
    <flux:button size="xs" variant="ghost" icon="arrow-path"
        wire:click="resetAssistant({{ $user->id }})"
        wire:confirm="{{ trans('assistant.reset_confirm', ['name' => $user->name]) }}"
        data-test="assistant-factory-reset">{{ trans('assistant.reset') }}</flux:button>
</div>
@else
    <span class="text-xs text-muted-foreground">—</span>
@endif
