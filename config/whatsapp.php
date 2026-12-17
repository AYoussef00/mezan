<?php

return [
    'enabled' => (bool) env('WHATSAPP_AGENT_ENABLED', false),
    'graph_base_url' => rtrim((string) env('WHATSAPP_GRAPH_BASE_URL', 'https://graph.facebook.com/v22.0'), '/'),
    'conversation_ttl_hours' => (int) env('WHATSAPP_CONVERSATION_TTL_HOURS', 24),
    'queue' => (string) env('WHATSAPP_QUEUE', 'default'),
];
