<?php

namespace App\Http\Controllers\WhatsApp;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppChannel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyController extends Controller
{
    public function __invoke(Request $request): Response
    {
        if (! (bool) config('whatsapp.enabled', false)) {
            abort(404);
        }

        if ($request->query('hub.mode') !== 'subscribe') {
            abort(403);
        }

        $token = (string) $request->query('hub.verify_token', '');
        if ($token === '') {
            abort(403);
        }

        $channel = WhatsAppChannel::query()
            ->where('enabled', true)
            ->get()
            ->first(fn (WhatsAppChannel $candidate): bool =>
                hash_equals((string) $candidate->verify_token, $token)
            );

        if (! $channel instanceof WhatsAppChannel) {
            abort(403);
        }

        return response((string) $request->query('hub.challenge', ''), 200)
            ->header('Content-Type', 'text/plain');
    }
}
