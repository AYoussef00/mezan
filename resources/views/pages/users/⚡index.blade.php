<?php

use App\Actions\Users\ProvisionUser;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Users')] class extends Component {
    use WithPagination;

    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(Company $company): void
    {
        // Same gate as the sidebar item — company Admin/Owner alone is not enough.
        abort_unless(Auth::user()?->can('access-site-admin'), 404);

        $this->company = $company;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function createUser(ProvisionUser $provisioner, SecurityLogRecorder $recorder): void
    {
        abort_unless(Auth::user()?->can('access-site-admin'), 404);

        $user = $provisioner->handle([
            'name' => $this->name,
            'email' => $this->email,
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
        ]);

        $recorder->record(SecurityEvent::UserUpdatedByAdmin, $user, metadata: [
            'action' => 'provisioned',
            'actor' => Auth::user()?->email,
        ]);

        $this->reset('name', 'email', 'password', 'password_confirmation');
        $this->resetPage();

        Flux::toast(
            variant: 'success',
            text: __(':name can sign in now and will land on company setup.', ['name' => $user->name]),
        );
    }

    #[Computed]
    public function users()
    {
        return User::query()
            ->withCount('companies')
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term);
                });
            })
            ->orderByDesc('id')
            ->paginate(25);
    }
}; ?>

<section class="w-full" data-test="users-page">
    <div class="mb-6">
        <flux:heading size="xl" level="1" data-test="page-title">{{ __('Users') }}</flux:heading>
        <flux:subheading>
            {{ __('Create logins for new company owners. When they sign in, they go straight to company setup.') }}
        </flux:subheading>
    </div>

    <form wire:submit="createUser" class="mb-8 space-y-4 rounded-lg border border-border bg-card p-5" data-test="provision-user-form">
        <flux:heading size="lg">{{ __('New user') }}</flux:heading>

        <div class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" :label="__('Name')" required autocomplete="name" data-test="provision-name" />
            <flux:input
                wire:model="email"
                type="email"
                :label="__('Username (email)')"
                required
                autocomplete="username"
                data-test="provision-email"
            />
            <flux:input
                wire:model="password"
                type="password"
                :label="__('Password')"
                required
                autocomplete="new-password"
                viewable
                data-test="provision-password"
            />
            <flux:input
                wire:model="password_confirmation"
                type="password"
                :label="__('Confirm password')"
                required
                autocomplete="new-password"
                viewable
                data-test="provision-password-confirmation"
            />
        </div>

        <div class="flex justify-end">
            <flux:button variant="primary" type="submit" data-test="provision-submit">
                {{ __('Create user') }}
            </flux:button>
        </div>
    </form>

    <div class="mb-4">
        <flux:input
            wire:model.live.debounce.300ms="search"
            :label="__('Search')"
            placeholder="{{ __('Name or email') }}"
            class="w-64"
            data-test="users-search"
        />
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Username (email)') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Joined') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->users as $user)
                    <tr data-test="user-row" class="hover:bg-muted/50">
                        <td class="px-4 py-2 font-medium">
                            {{ $user->name }}
                            @if ($user->site_admin)
                                <flux:badge size="sm" color="purple" class="ms-1">{{ __('Site admin') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-2">{{ $user->email }}</td>
                        <td class="px-4 py-2">
                            @if ($user->companies_count === 0)
                                <flux:badge size="sm" color="amber" data-test="status-pending-setup">{{ __('Pending setup') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="green" data-test="status-active">{{ __('Has company') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $user->created_at?->timezone(config('app.timezone'))->format('Y-m-d') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-4 py-6 text-center text-muted-foreground">{{ __('No users yet.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $this->users->links() }}
    </div>
</section>
