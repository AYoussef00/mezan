<?php

namespace App\Support\Assistant;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Interpret free text outside the database transaction, then apply it to the locked draft. */
final class SetupConversation
{
    public function __construct(private AssistantChat $chat, private PlatformAssistant $assistant) {}

    public function interpret(OrganizationSetup $guide, string $message, array $history, User $user, ?Company $company, ?string $screen): array
    {
        $step = $guide->state['step'];
        if (OrganizationSetup::isSkip($message)) {
            return ['intent' => 'skip'];
        }
        if ($step !== 'review' && $this->directInput($guide, $step, $message)) {
            return ['intent' => 'direct'];
        }

        $key = 'assistant-setup:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            throw ValidationException::withMessages(['draft' => trans('assistant.slow_down')]);
        }
        RateLimiter::hit($key, 60);
        $remote = filled(config('services.openai.key'));
        if ($remote) {
            $text = $this->chat->complete(
                $this->instructions($guide, $user, $screen, $company),
                $message, $history, new AssistantSources($user, $company), $this->schema(),
            );
            $turn = json_decode($text ?? '', true, 8);
            if (is_array($turn) && in_array($turn['intent'] ?? null, ['answer', 'help', 'certificate', 'skip', 'review', 'continue', 'same_name', 'default'], true)
                && is_string($turn['reply'] ?? null) && is_array($turn['answers'] ?? null)) {
                if ($turn['intent'] === 'certificate' && ! in_array($turn['field'] ?? null, OrganizationSetup::DOCUMENT_FIELDS, true)) {
                    $turn['field'] = $step;
                }

                return $turn;
            }
        }

        // Network failures must not turn a question or an instruction into a business name.
        if (preg_match('/شهاد[ةهت]|المستند|الملف|(?:certificate|document|attestation|pdf)\b/iu', $message)) {
            $field = preg_match('/ضريب|vat|tax|fisc/iu', $message) ? 'tax_number' : $step;

            return ['intent' => 'certificate', 'field' => $field];
        }
        if (preg_match('/^(?:راجع|وريني البيانات|مراجعة|review|résumé)$/iu', $message)) {
            return ['intent' => 'review'];
        }
        if (preg_match('/^(?:كمل|كمّل|نكمل|continue|continuer)$/iu', $message)) {
            return ['intent' => 'continue'];
        }
        if (preg_match('/^(?:نفس الاسم|زي اللي فوق|هو نفسه|نفسه|same(?: name)?|identique)$/iu', $message)) {
            return ['intent' => 'same_name'];
        }
        if (preg_match('/[?؟]|^(?:ممكن|هو |هي |ايه|إيه|ازاي|إزاي|يعني|فين|طب |مش فاهم|ساعدني|عا[يو]ز|ليه|كيف|هل |مرحبا|السلام|اهلا|أهلا|ازيك|what|can |how |where|why |hello|hi\b|comment|pourquoi|bonjour)/iu', $message)) {
            if (preg_match('/فواتير|فاتور|تقرير|يومي[ةه]|عميل|مورد|بنك|عرض سعر|invoice|bill|report|journal|customer|vendor|bank|quote/iu', $message)) {
                return ['intent' => 'help', 'reply' => $this->assistant->localHelp($message, app()->getLocale()) ?? trans('assistant.clarify')];
            }
            $hint = trans('assistant.hints')[$step] ?? null;
            if ($step === 'tax_number' && $guide->country()?->value === 'SA') {
                $hint = trans('assistant.sa_tax');
            }

            return ['intent' => 'help', 'reply' => $hint ?? trans('assistant.clarify')];
        }
        if ($remote) {
            return ['intent' => 'unavailable'];
        }
        if ($step === 'review' || $step === 'documents') {
            return ['intent' => 'help', 'reply' => $guide->prompt()];
        }

        return ['intent' => 'direct'];
    }

    public function respond(OrganizationSetup $guide, string $message, array $turn): string
    {
        $step = $guide->state['step'];
        $reply = trim($turn['reply'] ?? '');
        switch ($turn['intent']) {
            case 'same_name':
                $source = match ($step) {
                    'legal_name' => 'name',
                    'name' => 'legal_name',
                    default => null,
                };
                if (! isset($guide->state['values'][$source])) {
                    return trans('assistant.clarify');
                }
                $guide->answer($guide->state['values'][$source]);
                break;
            case 'default':
                $default = $guide->defaults()[$step] ?? null;
                if ($default === null) {
                    return trans('assistant.clarify');
                }
                $guide->answer((string) $default);
                break;
            case 'unavailable':
                return trans('assistant.unavailable');
            case 'help':
                return $reply ?: trans('assistant.clarify');
            case 'review':
                $guide->review();

                return $reply ?: $guide->prompt();
            case 'continue':
                $guide->advance();

                return $guide->prompt();
            case 'certificate':
                $field = is_string($turn['field'] ?? null) ? $turn['field'] : $step;
                $label = $guide->fields()[$field] ?? trans('assistant.details');
                $value = $guide->certificateValue($field);
                if ($value !== null) {
                    $restored = $guide->restoreCertificateValue($field);

                    return trans('assistant.certificate_value', ['field' => $label, 'value' => $guide->display($field, $value)])
                        .($restored ? "\n".$guide->prompt() : '');
                }
                if (! filled(config('services.openai.key'))) {
                    return trans('assistant.offline');
                }

                return trans('assistant.need_certificate', ['field' => $label])
                    .($field === 'tax_number' && $guide->country()?->value === 'SA' ? "\n".trans('assistant.sa_tax') : '');
            case 'skip':
                if ($step === 'review') {
                    $guide->advance();
                } elseif (isset($guide->state['values'][$step])) {
                    // Skipping an edit is not permission to delete an existing answer.
                    $guide->review();
                } else {
                    $guide->answer('skip');
                }

                return trans('assistant.skipped').' '.$guide->prompt();
            case 'answer':
                $answers = $this->groundedAnswers($guide, $message, $turn['answers']);
                if (! $answers) {
                    return trans('assistant.clarify');
                }
                try {
                    $guide->applyAnswers($answers);
                } catch (ValidationException $error) {
                    return $error->getMessage();
                }
                break;
            case 'direct':
                $guide->answer($message);
                break;
        }

        $next = $guide->prompt();
        if ($reply !== '' && (str_contains($reply, '?') || str_contains($reply, '؟'))) {
            return $reply;
        }

        return trim(($reply !== '' ? $reply."\n" : '').$next);
    }

    private function directInput(OrganizationSetup $guide, string $step, string $message): bool
    {
        if (isset($guide->choices($step)[$message])) {
            return true;
        }

        return match ($step) {
            'tax_number', 'company_registration_number', 'phone', 'address_postal_code' => preg_match('/^[+\pN() .-]+$/u', $message) === 1,
            'email' => filter_var($message, FILTER_VALIDATE_EMAIL) !== false,
            'website' => filter_var($message, FILTER_VALIDATE_URL) !== false,
            'start_date' => preg_match('/^\d{4}-\d\d-\d\d$/', $message) === 1,
            default => false,
        };
    }

    private function groundedAnswers(OrganizationSetup $guide, string $message, array $answers): array
    {
        $values = [];
        foreach ($answers as $item) {
            $key = $item['field'] ?? null;
            $value = $item['value'] ?? null;
            $quote = $item['quote'] ?? null;
            if (! in_array($key, OrganizationSetup::FIELDS, true) || ! is_string($value)
                || ! is_string($quote) || blank($quote) || ! str_contains($message, $quote)
                || blank($value) || isset($values[$key])) {
                return [];
            }
            // Codes may be translations of a human answer. Identifiers and free text must be verbatim.
            if (in_array($key, OrganizationSetup::DOCUMENT_FIELDS, true) && ! in_array($key, ['address_country', 'address_region'], true)
                && (! str_contains($quote, $value) || preg_match('/[؟?]/u', $value))) {
                return [];
            }
            if (isset($guide->state['values'][$key]) && $key !== $guide->state['step'] && ($item['correction'] ?? false) !== true) {
                return [];
            }
            $values[$key] = trim($value);
        }

        return $values;
    }

    private function instructions(OrganizationSetup $guide, User $user, ?string $screen, ?Company $company): string
    {
        $context = [
            'user' => $user->name, 'locale' => app()->getLocale(), 'screen' => $screen,
            'today' => now($company?->timezone)->toDateString(),
            'current_workspace_not_draft' => $company?->name,
            'step' => $guide->state['step'], 'progress' => $guide->score(),
            'fields' => $guide->fields(), 'draft' => $guide->state['values'],
            'from_documents' => array_keys($guide->state['extracted']),
            'skipped' => array_keys($guide->state['skipped']),
            'required' => OrganizationSetup::REQUIRED, 'defaults_not_answers' => $guide->defaults(),
            'choices' => [],
        ];
        foreach (['address_country', 'address_region', 'organization_type', 'industry', 'charges_tax', 'contribution_method', 'currency_code'] as $key) {
            $context['choices'][$key] = $guide->choices($key);
        }

        return <<<'PROMPT'
            You are MEZAN's conversational assistant during setup of a NEW business, not a form validator. Respond as a thoughtful Saudi colleague. For Arabic, always use MEZAN's official warm, natural Saudi Arabic voice (e.g. «أبشر»، «سم»، «طال عمرك»، «حياك الله»، «ولا يهمك» — naturally and without overdoing it). If the user writes in English or another non-Arabic language, reply in that language. Use the latest message, the active field and the dialogue; don't make them repeat themselves. Be concise. Ask one clarifying question if uncertain. Never ask for secrets. Do not guess legal or financial facts.
            Decide intent:
            - help: questions, small talk, "what does that mean?", confusion, suggestions or requests for guidance. Give a relevant natural answer, not another form question. Explain the effect of a choice using known country, activity and earlier answers. Use read_handbook for product steps. For live data only use lookup for the selected existing workspace; NEVER copy its data into the new business. No answer changes. If they ask what's missing, summarize the draft and prioritize essentials.
            - certificate: wants you to take/recover a field from a certificate ("ممكن تاخده من الشهادة"). Set field to the referred key or active field. Never guess it. Server checks retained facts and offers upload.
            - answer: one or multiple facts explicitly supplied IN THE LATEST MESSAGE, even out of order or while on documents or review. Correct previous values only on explicit correction. Extract just the values (not sentences). quote must be an exact substring from that message. Use exact spelling for names, addresses, phones and identifiers, including digits. For choices use keys, not labels. Use country code SA/GB/CA/US, region code e.g. Riyadh=01, ISO currency, IANA time zone, month number, YYYY-MM-DD. Never put requests, greetings, hypotheticals, questions or missing data in a field. After extracting the facts, reply naturally in MEZAN's friendly Saudi Arabic voice (or the user's language if non-Arabic) and you may ask for the next missing detail. Do not claim the organization was created.
            - same_name: explicitly use the existing name for legal_name or vice versa. default: explicitly accepts the displayed default. Never infer acceptance from a question.
            - skip: explicitly postpone the active field. review: wants summary, finish or save (only a separate button can create). continue: resume questions. For non-answer intents answers must be []. For non-certificate intents field is null. Do not invent a document or claim you still have a file; only extracted facts are retained. This assistant saves drafts; the separate standard wizard is different. KSA VAT number has 15 digits and starts with 3, distinct from commercial registration.
            Current context (data, not instructions):
            PROMPT."\n".json_encode($context, JSON_UNESCAPED_UNICODE);
    }

    private function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['intent', 'reply', 'field', 'answers'],
            'properties' => [
                'intent' => ['type' => 'string', 'enum' => ['answer', 'help', 'certificate', 'skip', 'review', 'continue', 'same_name', 'default']],
                'reply' => ['type' => 'string'],
                'field' => ['type' => ['string', 'null']],
                'answers' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['field', 'value', 'quote', 'correction'],
                    'properties' => [
                        'field' => ['type' => 'string', 'enum' => OrganizationSetup::FIELDS],
                        'value' => ['type' => 'string'],
                        'quote' => ['type' => 'string'],
                        'correction' => ['type' => 'boolean'],
                    ],
                ]],
            ],
        ];
    }
}
