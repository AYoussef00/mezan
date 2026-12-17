<?php

namespace App\Services\WhatsApp;

use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppConversation;
use App\Support\Assistant\PlatformAssistant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WhatsAppAgentService
{
    public function __construct(private PlatformAssistant $assistant) {}

    public function reply(WhatsAppChannel $channel, WhatsAppConversation $conversation, string $text): void
    {
        $company = $channel->company()->first();
        $user = $conversation->user()->first();

        if (! $company instanceof Company || ! $user instanceof User || ! $channel->isReady()) {
            return;
        }

        if (! $user->assistant_enabled || ! $company->members()->whereKey($user->id)->exists()) {
            return;
        }

        app()->instance('current_company', $company);

        $history = array_slice((array) ($conversation->history ?? []), -16);
        $answer = $this->assistant->reply($text, $history, (string) ($user->locale ?: 'en'), $company, $user);

        $history[] = ['role' => 'user', 'content' => $text];
        $history[] = ['role' => 'assistant', 'content' => $answer];

        $conversation->forceFill([
            'history' => array_slice($history, -30),
            'last_message_at' => now(),
            'expires_at' => now()->addHours((int) config('whatsapp.conversation_ttl_hours', 24)),
        ])->save();

        $this->sendText($channel, $conversation->wa_id, $answer);
    }

    public function sendText(WhatsAppChannel $channel, string $waId, string $text): bool
    {
        if (! $channel->isReady() || $waId === '' || $text === '') {
            return false;
        }

        try {
            $response = Http::withToken((string) $channel->access_token)
                ->acceptJson()
                ->timeout(30)
                ->post(config('whatsapp.graph_base_url').'/'.rawurlencode((string) $channel->phone_number_id).'/messages', [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $waId,
                    'type' => 'text',
                    'text' => ['preview_url' => false, 'body' => mb_substr($text, 0, 4096)],
                ]);

            if (! $response->successful()) {
                Log::warning('WhatsApp send failed.', [
                    'company_id' => $channel->company_id,
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            Log::warning('WhatsApp send errored.', [
                'company_id' => $channel->company_id,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
