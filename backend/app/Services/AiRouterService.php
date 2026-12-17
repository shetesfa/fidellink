<?php

namespace App\Services;

use App\Models\AiProvider;
use App\Models\AiUsage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

class AiRouterService
{
    /** Total tokens the last provider call reported, when the provider says so. */
    private ?int $lastTokens = null;

    private array $handlers = [
        'gemini' => 'callGemini',
        'groq' => 'callGroq',
        'cohere' => 'callCohere',
        'mistral' => 'callMistral',
        'huggingface' => 'callHuggingFace',
    ];

    /**
     * Try each configured, active, under-quota provider in priority order
     * until one succeeds. Returns a uniform shape regardless of which
     * provider actually answered.
     */
    public function ask(string $prompt, array $options = []): array
    {
        $systemPrompt = $options['system'] ?? $this->getDefaultSystemPrompt();
        $context = $options['context'] ?? [];
        $language = $options['language'] ?? 'en';
        $userId = $options['user_id'] ?? null;
        $deepThink = (bool) ($options['deep_think'] ?? false);
        // Optional page images [['mime' => 'image/jpeg', 'data' => base64], ...]. Only vision-capable
        // providers (Gemini) use them; text-only providers just ignore them.
        $images = $options['images'] ?? [];

        if ($language === 'am' || preg_match('/[\x{1200}-\x{137F}]/u', $prompt)) {
            $systemPrompt = "You must respond ONLY in Amharic (አማርኛ). " . $systemPrompt;
        }

        $messages = array_merge($context, [['role' => 'user', 'content' => $prompt]]);

        $skipOllama = $options['skip_ollama'] ?? !config('services.ollama.enabled', false);

        // 1. Try local Ollama AI only if explicitly enabled
        if (!$skipOllama) {
        try {
            $ollamaUrl   = config('services.ollama.url', 'http://127.0.0.1:11434');
            $ollamaModel = config('services.ollama.model', 'qwen2.5:0.5b');
            
            // Fast 2-second ping check to see if Ollama is running
            $ping = Http::timeout(2)->get($ollamaUrl . '/api/tags');
            if ($ping->successful()) {
                $ollamaRes = Http::timeout(120)->post($ollamaUrl . '/api/generate', [
                    'model'  => $ollamaModel,
                    'prompt' => $systemPrompt . "\n\nUser: " . $prompt,
                    'stream' => false,
                    'options' => [
                        'num_predict' => 4096,
                    ],
                ]);
                if ($ollamaRes->successful() && !empty($ollamaRes->json('response'))) {
                    return [
                        'success'  => true,
                        'response' => trim($ollamaRes->json('response')),
                        'provider' => 'EduLink AI (Ollama ' . $ollamaModel . ')',
                    ];
                }
            }
        } catch (\Exception $e) {
            Log::info("AiRouterService: Local Ollama unavailable ({$e->getMessage()}), checking cloud providers...");
        }
        }

        $providers = AiProvider::where('is_active', true)->orderBy('priority')->get();

        foreach ($providers as $provider) {
            $key = $provider->name;

            if (!isset($this->handlers[$key]) || !$this->isConfigured($key)) {
                continue;
            }

            if ($this->isLimitReached($key, (int) $provider->daily_limit)) {
                continue;
            }

            // A provider that just answered 429 rests for a short while (Gemini does this per model).
            if ($key !== 'gemini' && Cache::has("provider_quota:{$key}")) {
                continue;
            }

            $this->lastTokens = null;
            try {
                $handler = $this->handlers[$key];
                $response = $this->$handler($messages, $systemPrompt, $provider->model_name, $images, $options['first_timeout'] ?? null, $deepThink);

                if ($response) {
                    $this->trackUsage($key, $userId, $this->lastTokens);

                    return [
                        'success' => true,
                        'response' => \App\Support\MathText::clean(\App\Support\AmharicClean::strip($response)),
                        'provider' => $provider->display_name,
                    ];
                }
            } catch (\Exception $e) {
                Log::warning("AiRouterService fallback: {$key} failed: " . $e->getMessage());
            }
        }

        // No ready-made answers (Tesfa's rule): if every AI provider
        // failed, report failure honestly so callers can say so.
        return [
            'success' => false,
            'response' => '',
            'provider' => 'none',
        ];
    }

    private function callGemini(array $messages, string $system, ?string $model, array $images = [], ?int $firstTimeout = null, bool $deepThink = false): ?string
    {
        $key = config('services.gemini.api_key');
        $primary = $model ?: config('services.gemini.model', 'gemini-2.5-flash');
        $deepModel = config('services.gemini.deep_model', 'gemini-2.5-pro');
        // Deep Think prefers a reasoning model first, then falls back cleanly to Flash models.
        // Retired 1.5 models (from older seeders) are always skipped.
        $candidates = $deepThink
            ? [$deepModel, 'gemini-2.5-flash', 'gemini-flash-latest', 'gemini-flash-lite-latest']
            : ['gemini-2.5-flash', 'gemini-flash-latest', 'gemini-flash-lite-latest'];
        if ($primary && !str_starts_with($primary, 'gemini-1.5') && !in_array($primary, $candidates, true)) {
            $candidates[] = $primary;
        }
        $candidates = array_values(array_unique(array_filter($candidates)));

        $contents = [];
        foreach ($messages as $msg) {
            $contents[] = [
                'role' => $msg['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $msg['content']]],
            ];
        }

        // Attach the textbook page images to the last user message so the model can SEE
        // diagrams, tables and formulas instead of relying on OCR text only.
        $contentsWithImages = $contents;
        if (!empty($images) && !empty($contentsWithImages)) {
            $li = count($contentsWithImages) - 1;
            foreach ($images as $img) {
                if (empty($img['data'])) continue;
                $contentsWithImages[$li]['parts'][] = [
                    'inline_data' => [
                        'mime_type' => $img['mime'] ?? 'image/jpeg',
                        'data' => $img['data'],
                    ],
                ];
            }
        }

        foreach ($candidates as $index => $candidateModel) {
            // A model that just ran out of quota is skipped for a while (never the last one).
            if ($index < count($candidates) - 1 && Cache::has("gemini_quota:{$candidateModel}")) continue;

            $useImages = !empty($images) && !str_starts_with($candidateModel, 'gemma-');
            $genConfig = [
                'temperature' => $deepThink ? 0.2 : 0.4,
                'maxOutputTokens' => 8192,
            ];
            // Enable native Gemini thinking budget on 2.5 reasoning models when Deep Think is on.
            if ($deepThink && str_contains($candidateModel, '2.5') && !str_contains($candidateModel, 'lite')) {
                $genConfig['thinkingConfig'] = ['thinkingBudget' => 4096];
            }
            $payload = [
                'contents' => $useImages ? $contentsWithImages : $contents,
                'generationConfig' => $genConfig,
            ];
            if (!str_starts_with($candidateModel, 'gemma-')) {
                $payload['system_instruction'] = ['parts' => [['text' => $system]]];
            } else {
                $payload['contents'][0]['parts'][0]['text'] = $system . "\n\n" . $payload['contents'][0]['parts'][0]['text'];
            }

            $timeout = $index === 0 && $firstTimeout
                ? $firstTimeout
                : ($deepThink ? (!empty($images) ? 55 : 45) : (!empty($images) ? 40 : 28));

            try {
                // 12s was too short for long textbook prompts. A timeout on
                // one model no longer stops the next model from being tried.
                $response = Http::withHeaders([
                    'X-goog-api-key' => $key,
                    'Content-Type' => 'application/json',
                ])->timeout($timeout)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent",
                    $payload
                );

                // If a model rejects thinkingConfig with 400, retry once without thinkingConfig.
                if ($response->status() === 400 && isset($payload['generationConfig']['thinkingConfig'])) {
                    unset($payload['generationConfig']['thinkingConfig']);
                    $response = Http::withHeaders([
                        'X-goog-api-key' => $key,
                        'Content-Type' => 'application/json',
                    ])->timeout($timeout)->post(
                        "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent",
                        $payload
                    );
                }

                if ($response->successful()) {
                    $data = $response->json();
                    if (!is_array($data)) {
                        Log::warning("Gemini API ({$candidateModel}) returned invalid JSON");
                        continue;
                    }
                    if (!empty($data['promptFeedback']['blockReason'])) {
                        Log::warning("Gemini API ({$candidateModel}) blocked the prompt: " . $data['promptFeedback']['blockReason']);
                    }
                    $this->lastTokens = isset($data['usageMetadata']['totalTokenCount']) ? (int) $data['usageMetadata']['totalTokenCount'] : null;
                    $text = '';
                    foreach ((array) ($data['candidates'][0]['content']['parts'] ?? []) as $part) {
                        if (!empty($part['thought'])) continue; // never leak internal reasoning blocks
                        $text .= (string) ($part['text'] ?? '');
                    }
                    // The model stopped at the token cap mid-sentence: ask it to finish, once.
                    if ($text !== '' && ($data['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS') {
                        $more = $this->geminiContinue($key, $candidateModel, $payload, $text);
                        if ($more !== null && $more !== '') {
                            $text .= $more;
                        }
                    }
                    if (!empty($text)) {
                        return $text;
                    }
                } else {
                    if ($response->status() === 429) {
                        Cache::put("gemini_quota:{$candidateModel}", true, now()->addMinutes(15));
                    }
                    Log::warning("Gemini API ({$candidateModel}) error ({$response->status()}): " . mb_substr($response->body(), 0, 300));
                }
            } catch (\Exception $e) {
                Log::warning("Gemini API ({$candidateModel}) exception: " . $e->getMessage());
            }
        }

        return null;
    }


    /** One continuation call when Gemini stopped at the output-token cap. */
    private function geminiContinue(string $key, string $model, array $payload, string $soFar): ?string
    {
        $payload['contents'][] = ['role' => 'model', 'parts' => [['text' => $soFar]]];
        $payload['contents'][] = ['role' => 'user', 'parts' => [['text' => 'Continue exactly where you stopped. Do not repeat anything. Finish the answer completely.']]];
        try {
            $response = Http::withHeaders([
                'X-goog-api-key' => $key,
                'Content-Type' => 'application/json',
            ])->timeout(28)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                $payload
            );
            if ($response->successful()) {
                $text = '';
                foreach ((array) ($response->json()['candidates'][0]['content']['parts'] ?? []) as $part) {
                    if (!empty($part['thought'])) continue;
                    $text .= (string) ($part['text'] ?? '');
                }
                return $text !== '' ? $text : null;
            }
        } catch (\Exception $e) {
            Log::warning("Gemini continue ({$model}) exception: " . $e->getMessage());
        }
        return null;
    }

    /**
     * POST JSON to a provider. Returns the decoded body, or null after logging the status
     * (never the key). A 429 makes the router skip this provider for two minutes.
     */
    private function postProvider(string $name, string $url, array $payload, ?string $token, int $timeout): ?array
    {
        $response = Http::withToken((string) $token)->acceptJson()->timeout($timeout)->post($url, $payload);

        if (!$response->successful()) {
            if ($response->status() === 429) {
                Cache::put("provider_quota:{$name}", true, now()->addMinutes(2));
            }
            Log::warning("{$name} API error ({$response->status()}): " . mb_substr($response->body(), 0, 300));

            return null;
        }

        $data = $response->json();
        if (!is_array($data)) {
            Log::warning("{$name} API returned invalid JSON");

            return null;
        }

        return $data;
    }

    private function cleanText(mixed $text): ?string
    {
        $text = is_string($text) ? trim($text) : '';

        return $text === '' ? null : $text;
    }

    /** Groq and Mistral share the OpenAI chat format. */
    private function callOpenAiStyle(string $name, string $url, ?string $key, string $model, array $messages, string $system): ?string
    {
        $data = $this->postProvider($name, $url, [
            'model' => $model,
            'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages),
            'temperature' => 0.7,
            'max_tokens' => 2048,
        ], $key, 30);
        if ($data === null) return null;

        $this->lastTokens = isset($data['usage']['total_tokens']) ? (int) $data['usage']['total_tokens'] : null;

        return $this->cleanText($data['choices'][0]['message']['content'] ?? null);
    }

    private function callGroq(array $messages, string $system, ?string $model): ?string
    {
        return $this->callOpenAiStyle('groq', 'https://api.groq.com/openai/v1/chat/completions',
            config('services.groq.api_key'), $model ?: config('services.groq.model', 'llama-3.1-8b-instant'), $messages, $system);
    }

    private function callMistral(array $messages, string $system, ?string $model): ?string
    {
        return $this->callOpenAiStyle('mistral', 'https://api.mistral.ai/v1/chat/completions',
            config('services.mistral.api_key'), $model ?: config('services.mistral.model', 'mistral-small-latest'), $messages, $system);
    }

    private function callCohere(array $messages, string $system, ?string $model): ?string
    {
        // Cohere v1 wants the newest message separately and every earlier turn,
        // from both sides, in chat_history.
        $last = array_pop($messages);
        $chatHistory = [];
        foreach ($messages as $msg) {
            $chatHistory[] = [
                'role' => $msg['role'] === 'assistant' ? 'CHATBOT' : 'USER',
                'message' => (string) $msg['content'],
            ];
        }

        $data = $this->postProvider('cohere', 'https://api.cohere.com/v1/chat', [
            'model' => $model ?: config('services.cohere.model', 'command-r'),
            'preamble' => $system,
            'chat_history' => $chatHistory,
            'message' => (string) ($last['content'] ?? ''),
        ], config('services.cohere.api_key'), 30);
        if ($data === null) return null;

        $tokens = $data['meta']['tokens'] ?? null;
        $this->lastTokens = is_array($tokens) ? (int) (($tokens['input_tokens'] ?? 0) + ($tokens['output_tokens'] ?? 0)) : null;

        return $this->cleanText($data['text'] ?? null);
    }

    private function callHuggingFace(array $messages, string $system, ?string $model): ?string
    {
        $model = $model ?: config('services.huggingface.model', 'mistralai/Mistral-7B-Instruct-v0.2');

        $prompt = "<s>[INST] <<SYS>>\n{$system}\n<</SYS>>\n\n";
        foreach ($messages as $msg) {
            if ($msg['role'] === 'user') {
                $prompt .= $msg['content'] . " [/INST] ";
            } else {
                $prompt .= $msg['content'] . " </s><s>[INST] ";
            }
        }

        $data = $this->postProvider('huggingface', "https://api-inference.huggingface.co/models/{$model}", [
            'inputs' => $prompt,
            'parameters' => [
                'max_new_tokens' => 512,
                'temperature' => 0.7,
                'return_full_text' => false,
            ],
        ], config('services.huggingface.api_key'), 60);

        return $data === null ? null : $this->cleanText($data[0]['generated_text'] ?? null);
    }

    private function isLimitReached(string $provider, int $limit): bool
    {
        $today = Carbon::now()->toDateString();
        // whereDate: the "date" cast stores "2026-12-16 00:00:00", so a plain = '2026-12-16' never matches
        // on SQLite and the daily limit was never enforced.
        $usage = AiUsage::where('provider', $provider)->whereDate('date', $today)->first();

        return $usage ? $usage->request_count >= $limit : false;
    }

    private function trackUsage(string $provider, ?int $userId, ?int $tokens = null): void
    {
        try {
            $today = Carbon::now()->toDateString();

            // Find today's row. whereDate matches both "2026-12-16" and "2026-12-16 00:00:00".
            $id = DB::table('ai_usage')->where('provider', $provider)->whereDate('date', $today)->orderBy('id')->value('id');

            if (!$id) {
                // ai_usage has UNIQUE(provider, date). insertOrIgnore means that when two requests both see "no row",
                // one inserts and the other is silently ignored instead of throwing and losing its count.
                // The date is written in the same "Y-m-d 00:00:00" form the AiUsage model uses.
                $now = Carbon::now();
                DB::table('ai_usage')->insertOrIgnore([
                    'provider'      => $provider,
                    'user_id'       => $userId,
                    'tokens_used'   => 0,
                    'request_count' => 0,
                    'date'          => Carbon::parse($today)->startOfDay()->format('Y-m-d H:i:s'),
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                $id = DB::table('ai_usage')->where('provider', $provider)->whereDate('date', $today)->orderBy('id')->value('id');
            }

            if (!$id) {
                return;
            }

            // One atomic UPDATE (column = column + n): concurrent requests cannot overwrite each other's count.
            DB::table('ai_usage')->where('id', $id)->update([
                'request_count' => DB::raw('request_count + 1'),
                'tokens_used'   => DB::raw('tokens_used + ' . max(0, (int) $tokens)),
                'updated_at'    => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AI usage tracking skipped: ' . $e->getMessage());
        }
    }

    private function isConfigured(string $provider): bool
    {
        $keys = [
            'gemini' => 'services.gemini.api_key',
            'groq' => 'services.groq.api_key',
            'cohere' => 'services.cohere.api_key',
            'mistral' => 'services.mistral.api_key',
            'huggingface' => 'services.huggingface.api_key',
        ];

        $val = config($keys[$provider] ?? '');
        return !empty($val);
    }

    private function getDefaultSystemPrompt(): string
    {
        return "You are EduLink's AI Study Assistant - a helpful, encouraging, and knowledgeable tutor for Ethiopian school students. Keep answers clear and age-appropriate.";
    }
}
