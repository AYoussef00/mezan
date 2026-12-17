<?php

namespace App\Http\Controllers\WhatsApp;

use App\Http\Controllers\Controller;
use App\Jobs\WhatsApp\ProcessWhatsAppMessage;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class WebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! (bool) config('whatsapp.enabled', false)) {
            abort(404);
        }

        $payload = $request->getContent();

        foreach ($request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');

                if ($phoneNumberId === '') {
                    continue;
                }

                $channel = WhatsAppChannel::query()
                    ->where('phone_number_id', $phoneNumberId)
                    ->where('enabled', true)
                    ->first();

                if (! $channel instanceof WhatsAppChannel) {
                    continue;
                }

                $secret = (string) $channel->app_secret;
                if ($secret === '') {
                    continue;
                }

                $signature = (string) $request->header('X-Hub-Signature-256', '');
                $expected = 'sha256='.hash_hmac('sha256', $payload, $secret);
                if ($signature === '' || ! hash_equals($expected, $signature)) {
                    Log::warning('WhatsApp webhook rejected: invalid signature.', ['company_id' => $channel->company_id]);
                    abort(403, 'Invalid signature');
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->processMessage($channel, $message);
                }
            }
        }

        return response()->json(['received' => true]);
    }

    private function processMessage(WhatsAppChannel $channel, array $message): void
    {
        $providerMessageId = (string) ($message['id'] ?? '');
        $waId = $this->normalizePhone((string) ($message['from'] ?? ''));
        $text = trim((string) ($message['text']['body'] ?? ''));

        if ($providerMessageId === '' || $waId === '' || $text === '' || mb_strlen($text) > 1000) {
            return;
        }

        $event = WhatsAppEvent::query()->firstOrCreate(
            ['company_id' => $channel->company_id, 'provider_message_id' => $providerMessageId],
            ['wa_id' => $waId, 'event_type' => 'message', 'accepted' => false],
        );

        if ($event->exists && $event->wasRecentlyCreated === false) {
            return;
        }

        $company = $channel->company()->first();
        if (! $company instanceof Company) {
            $event->forceFill(['reason' => 'company_missing'])->save();
            return;
        }

        $user = $this->resolveMember($company, $waId);

        if (! $user instanceof User) {
            $event->forceFill([
                'reason' => 'phone_not_linked_to_member',
                'accepted' => false,
            ])->save();

            app(\App\Services\WhatsApp\WhatsAppAgentService::class)
                ->sendText($channel, $waId, 'This number is not linked to an authorized member of this organization.');
            return;
        }

        $key = 'whatsapp-agent:'.$channel->company_id.':'.$waId;
        if (RateLimiter::tooManyAttempts($key, $channel->daily_limit)) {
            $event->forceFill(['reason' => 'rate_limited'])->save();
            app(\App\Services\WhatsApp\WhatsAppAgentService::class)
                ->sendText($channel, $waId, 'The request limit has been reached. Try again later.');
            return;
        }

        RateLimiter::hit($key, 86400);

        $conversation = WhatsAppConversation::query()->firstOrCreate(
            ['company_id' => $company->id, 'wa_id' => $waId],
            ['user_id' => $user->id, 'history' => [], 'expires_at' => now()->addHours((int) config('whatsapp.conversation_ttl_hours', 24))],
        );

        if ($conversation->user_id !== $user->id) {
            $conversation->forceFill(['user_id' => $user->id])->save();
        }

        $conversation->forceFill([
            'last_provider_message_id' => $providerMessageId,
            'last_message_at' => now(),
        ])->save();

        $event->forceFill([
            'wa_id' => $waId,
            'reason' => null,
            'accepted' => true,
        ])->save();

        ProcessWhatsAppMessage::dispatch($channel->id, $conversation->id, $text, $providerMessageId);
    }

    private function resolveMember(Company $company, string $waId): ?User
    {
        return $company->members()
            ->get()
            ->first(function (User $user) use ($waId): bool {
                $phone = $this->normalizePhone((string) $user->phone);

                return $phone !== '' && hash_equals($phone, $waId);
            });
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';

        return ltrim($digits, '+');
    }
}
