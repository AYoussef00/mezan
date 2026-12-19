<?php

namespace App\Livewire\Concerns;

use App\Actions\Companies\CreateAssistedCompany;
use App\Models\Company;
use App\Models\User;
use App\Support\Assistant\CertificateReader;
use App\Support\Assistant\OrganizationSetup;
use App\Support\Assistant\SetupCertificates;
use App\Support\Assistant\SetupConversation;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

trait GuidesOrganizationSetup
{
    use WithFileUploads;

    #[Locked]
    public int $assistantUser = 0;

    #[Locked]
    public int $generation = 0;

    #[Locked]
    public ?array $setup = null;

    #[Locked]
    public bool $guiding = false;

    #[Locked]
    public array $setupTurns = [];

    #[Locked]
    public bool $showAttachment = false;

    #[Locked]
    public ?string $manualValue = null;

    #[Locked]
    public ?string $registeredSlug = null;

    public $certificate = null;

    protected function loadSetup(): void
    {
        $user = auth()->user();
        abort_unless($user?->assistant_enabled, 403);
        $this->assistantUser = $user->id;
        $this->generation = (int) $user->assistant_generation;
        $this->setup = $user->assistant_setup;
        if ($this->setup === null || $this->setup['first']) {
            // A membership accepted in a different tab supersedes first-company onboarding.
            if (app()->bound('current_company') || $user->companies()->exists()) {
                $this->setup = null;
            } else {
                $this->setup ??= OrganizationSetup::start(true);
            }
        }

        if ($this->setup !== null) {
            $this->guiding = ! session($this->sessionKey().'.paused');
            $this->open = $this->guiding && ! session($this->sessionKey().'.seen');
            $encrypted = session($this->threadKey().'.setup');
            $conversation = $encrypted ? Crypt::decrypt($encrypted) : null;
            if (($conversation['revision'] ?? null) === $this->setup['revision']) {
                $this->setupTurns = $conversation['turns'];
                $this->showAttachment = $conversation['attach'];
            }
            session([$this->sessionKey().'.seen' => true]);
        }
    }

    public function hydrate(): void
    {
        $user = auth()->user();
        abort_unless($user?->assistant_enabled, 403);
        // A page opened before these properties existed has no snapshot values yet.
        if ($this->assistantUser === 0 || $this->accessKey === '') {
            $this->workspaceId = app()->bound('current_company')
                ? app('current_company')->id
                : $user->current_company_id;
            $this->accessKey = $this->workspaceAccess();
            $this->loadSetup();

            return;
        }
        abort_unless($user->id === $this->assistantUser, 403);
        abort_unless((int) $user->assistant_generation === $this->generation, 419);
        abort_unless($this->accessKey === $this->workspaceAccess(), 403);
    }

    #[Computed]
    public function guide(): ?OrganizationSetup
    {
        return $this->setup !== null ? new OrganizationSetup($this->setup) : null;
    }

    public function switchGuide(): void
    {
        abort_unless($this->setup !== null, 403);
        $this->guiding = ! $this->guiding;
        $this->draft = '';
        $this->awaitingReply = false;
        $this->resetValidation();
        session([$this->sessionKey().'.paused' => ! $this->guiding]);
    }

    public function reviewSetup(): void
    {
        $this->changeSetup(fn (OrganizationSetup $guide) => $guide->review());
        $this->rememberTurn(null, $this->guide->prompt());
    }

    public function continueSetup(): void
    {
        $this->changeSetup(fn (OrganizationSetup $guide) => $guide->advance());
        $this->rememberTurn(null, $this->guide->prompt());
    }

    public function editSetup(string $field): void
    {
        $this->changeSetup(fn (OrganizationSetup $guide) => $guide->edit($field));
        $this->draft = $this->setup['values'][$this->setup['step']] ?? '';
        $this->rememberTurn(null, $this->guide->prompt());
    }

    protected function discussSetup(string $message): void
    {
        $conversation = app(SetupConversation::class);
        $step = $this->setup['step'];
        $turn = $conversation->interpret($this->guide, $message, $this->setupTurns, auth()->user(), $this->workspace(), $this->screen);
        $display = $message;
        if ($turn['intent'] === 'direct') {
            $display = $this->guide->display($step, $message);
        } elseif ($message === 'skip') {
            $display = trans('assistant.skip');
        }
        $this->changeSetup(function (OrganizationSetup $guide) use ($conversation, $message, $turn, &$reply) {
            $reply = $conversation->respond($guide, $message, $turn);
        });
        $this->rememberTurn($display, $reply, $turn['intent'] === 'certificate'
            && $this->guide->certificateValue($turn['field'] ?? $step) === null);
        if ($turn['intent'] === 'unavailable' && isset($this->guide->fields()[$step])) {
            $this->manualValue = $message;
        }
    }

    public function useManualValue(): void
    {
        abort_unless($this->manualValue !== null, 422);
        $this->changeSetup(fn (OrganizationSetup $guide) => $guide->answer($this->manualValue));
        $this->rememberTurn(null, $this->guide->prompt());
    }

    private function rememberTurn(?string $message, string $reply, bool $attach = false): void
    {
        $this->manualValue = null;
        if ($message !== null) {
            $this->setupTurns[] = $this->entry('user', $message);
        }
        $this->setupTurns[] = $this->entry('assistant', $reply);
        $this->setupTurns = array_slice($this->setupTurns, -20);
        $this->showAttachment = $attach;
        session([$this->threadKey().'.setup' => Crypt::encrypt([
            'revision' => $this->setup['revision'], 'turns' => $this->setupTurns, 'attach' => $attach,
        ])]);
    }

    public function updatedCertificate(CertificateReader $reader, SetupCertificates $certificates): void
    {
        abort_unless($this->guiding && $this->setup && $this->certificate instanceof TemporaryUploadedFile, 403);
        $file = $this->certificate;
        $staged = null;
        $kept = false;
        try {
            $this->validate(['certificate' => ['required', 'file', 'max:5120', 'mimetypes:application/pdf,image/jpeg,image/png']],
                ['certificate.*' => trans('assistant.invalid_file')]);
            $key = 'assistant-certificate:'.$this->assistantUser;
            if (RateLimiter::tooManyAttempts($key, 6)) {
                throw ValidationException::withMessages(['certificate' => trans('assistant.slow_down')]);
            }
            RateLimiter::hit($key, 60);
            if (count($this->setup['files'] ?? []) >= SetupCertificates::MAX_FILES) {
                throw ValidationException::withMessages(['certificate' => trans('assistant.too_many_files')]);
            }
            $staged = $certificates->stage(auth()->user(), $file);
            $this->changeSetup(function (OrganizationSetup $guide) use ($staged) {
                $guide->rememberFile($staged);
            });
            $kept = true;
            // Never hold a row lock during the external request. Recheck the revision afterwards.
            $suggestions = $reader->read($file);
            $step = $this->setup['step'];
            $before = $this->setup['values'];
            $this->changeSetup(function (OrganizationSetup $guide) use ($suggestions, $step) {
                if (! $guide->extract($suggestions)) {
                    throw ValidationException::withMessages(['certificate' => trans('assistant.unreadable')]);
                }
                if (in_array($step, ['review', 'documents'], true)) {
                    $guide->review();
                } elseif (isset($guide->state['values'][$step]) || ! isset($guide->fields()[$step])) {
                    $guide->advance();
                }
            });
            $new = array_diff_key($this->setup['values'], $before);
            $summary = trans('assistant.read_fields', ['fields' => implode('، ', array_intersect_key($this->guide->fields(), $new))]);
            if (isset($new[$step])) {
                $summary .= "\n".trans('assistant.certificate_value', ['field' => $this->guide->fields()[$step], 'value' => $this->guide->display($step, $new[$step])]);
            } elseif ($step !== 'documents' && $step !== 'review' && $this->setup['step'] === $step) {
                $summary .= "\n".trans('assistant.not_found', ['field' => $this->guide->fields()[$step]]);
            }
            $this->rememberTurn(trans('assistant.upload'), $summary."\n".$this->guide->prompt());
        } catch (\Throwable $e) {
            if ($staged !== null && ! $kept) {
                $certificates->discardStaged($staged);
            }
            throw $e;
        } finally {
            $file->delete();
            $this->certificate = null;
        }
    }

    public function confirmSetup(CreateAssistedCompany $create): void
    {
        $company = $this->changeSetup(function (OrganizationSetup $guide, User $user) use ($create) {
            abort_unless($user->hasVerifiedEmail() && $user->can('create', Company::class), 403);

            return $create->handle($user, $guide);
        });
        $score = $this->guide->score();
        session()->forget($this->threadKey().'.setup');
        session()->flash($this->sessionKey().'.success', trans('assistant.success', ['score' => $score]));
        session()->flash($this->sessionKey().'.registered', $company->slug);
        $this->redirectRoute('dashboard', ['company' => $company->slug], navigate: false);
    }

    /** Serialize drafts across tabs. Never trust a Livewire snapshot for final persistence. */
    private function changeSetup(Closure $change): ?Company
    {
        abort_unless($this->guiding && $this->setup !== null, 403);
        $this->resetValidation();
        $company = DB::transaction(function () use ($change) {
            $user = User::query()->lockForUpdate()->findOrFail(auth()->id());
            abort_unless($user->assistant_enabled && $user->id === $this->assistantUser, 403);
            $state = $user->assistant_setup;
            if ($state === null && $user->companies()->doesntExist()) {
                $state = OrganizationSetup::start(true);
            }
            if ($state === null || $user->assistant_generation !== $this->generation
                || $state['revision'] !== $this->setup['revision']
                || ($state['first'] && $user->companies()->exists())) {
                throw ValidationException::withMessages(['draft' => trans('assistant.stale')]);
            }
            $guide = new OrganizationSetup($state);
            $result = $change($guide, $user);
            $guide->state['revision']++;
            $user->assistant_setup = $result instanceof Company ? null : $guide->state;
            $user->save();
            $this->setup = $guide->state;

            return $result;
        });
        unset($this->guide);
        $this->draft = '';

        return $company;
    }
}
