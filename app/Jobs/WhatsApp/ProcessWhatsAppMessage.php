<?php

namespace App\Jobs\WhatsApp;

use App\Models\WhatsAppChannel;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppEvent;
use App\Services\WhatsApp\WhatsAppAgentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $channelId,
        public int $conversationId,
        public string $text,
        public ?string $providerMessageId,
    ) {}

    public function handle(WhatsAppAgentService $service): void
    {
        $channel = WhatsAppChannel::query()->find($this->channelId);
        $conversation = WhatsAppConversation::query()->find($this->conversationId);

        if (! $channel || ! $conversation || ! $channel->enabled) {
            return;
        }

        $service->reply($channel, $conversation, $this->text);

        WhatsAppEvent::query()->where('provider_message_id', $this->providerMessageId)->update([
            'accepted' => true,
        ]);
    }
}
