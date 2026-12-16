<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\AiUsage;
use App\Services\AiRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The router with fake provider replies: no real API is called. */
class AiRouterServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.groq.api_key' => 'groq-test', 'services.cohere.api_key' => 'cohere-test',
            'services.mistral.api_key' => 'mistral-test', 'services.gemini.api_key' => null,
            'services.huggingface.api_key' => null,
        ]);
    }

    private function provider(string $name, int $priority, int $limit = 1000): void
    {
        AiProvider::create([
            'name' => $name, 'display_name' => ucfirst($name), 'model_name' => null,
            'daily_limit' => $limit, 'priority' => $priority, 'is_active' => true,
        ]);
    }

    private function ask(array $options = []): array
    {
        return app(AiRouterService::class)->ask('Hello', $options + ['skip_ollama' => true]);
    }

    public function test_a_failing_provider_falls_through_to_the_next_one(): void
    {
        $this->provider('groq', 1);
        $this->provider('mistral', 2);
        Http::fake([
            'api.groq.com/*' => Http::response(['error' => ['message' => 'server down']], 500),
            'api.mistral.ai/*' => Http::response([
                'choices' => [['message' => ['content' => ' Hi there ']]], 'usage' => ['total_tokens' => 42],
            ]),
        ]);

        $result = $this->ask(['user_id' => null]);

        $this->assertTrue($result['success']);
        $this->assertSame('Hi there', $result['response']);
        $this->assertSame('Mistral', $result['provider']);
        $this->assertSame(42, (int) AiUsage::where('provider', 'mistral')->value('tokens_used'));
        $this->assertSame(0, AiUsage::where('provider', 'groq')->count(), 'a failed call is not counted as usage');
    }

    public function test_error_bodies_and_empty_or_invalid_replies_are_not_treated_as_answers(): void
    {
        $this->provider('groq', 1);
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '   ']]]])
            ->push('not json at all', 200)
            ->push(['error' => 'bad key'], 401)]);

        foreach (range(1, 3) as $i) {
            Cache::flush(); // ignore the quota rest between attempts
            $this->assertFalse($this->ask()['success'], "attempt {$i}");
        }
    }

    public function test_a_provider_that_hits_its_rate_limit_rests_for_a_while(): void
    {
        $this->provider('groq', 1);
        $this->provider('mistral', 2);
        Http::fake([
            'api.groq.com/*' => Http::response(['error' => 'rate limit'], 429),
            'api.mistral.ai/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
        ]);

        $this->assertSame('Mistral', $this->ask()['provider']);
        $this->assertSame('Mistral', $this->ask()['provider']);
        Http::assertSentCount(3); // groq once, then skipped; mistral twice
    }

    public function test_the_daily_limit_and_a_missing_key_skip_a_provider(): void
    {
        $this->provider('groq', 1, 1);
        $this->provider('huggingface', 2); // no key
        $this->provider('mistral', 3);
        AiUsage::create(['provider' => 'groq', 'request_count' => 1, 'tokens_used' => 0, 'date' => now()->toDateString()]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

        $this->assertSame('Mistral', $this->ask()['provider']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'groq') || str_contains($r->url(), 'huggingface'));
    }

    public function test_the_daily_limit_counts_every_answer_and_stops_the_provider(): void
    {
        $this->provider('groq', 1, 2);
        $this->provider('mistral', 2);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

        $this->assertSame('Groq', $this->ask()['provider']);
        $this->assertSame('Groq', $this->ask()['provider']);
        $this->assertSame('Mistral', $this->ask()['provider']); // groq reached 2 of 2
        $this->assertSame(1, AiUsage::where('provider', 'groq')->count(), 'one usage row per provider per day');
        $this->assertSame(2, (int) AiUsage::where('provider', 'groq')->value('request_count'));
    }

    public function test_cohere_receives_both_sides_of_the_conversation(): void
    {
        $this->provider('cohere', 1);
        Http::fake(['api.cohere.com/*' => Http::response(['text' => 'answer', 'meta' => ['tokens' => ['input_tokens' => 5, 'output_tokens' => 7]]])]);

        $result = $this->ask(['context' => [
            ['role' => 'user', 'content' => 'first question'],
            ['role' => 'assistant', 'content' => 'first answer'],
        ]]);

        $this->assertSame('answer', $result['response']);
        Http::assertSent(function (Request $r) {
            $body = $r->data();

            return $body['message'] === 'Hello'
                && $body['chat_history'] === [
                    ['role' => 'USER', 'message' => 'first question'],
                    ['role' => 'CHATBOT', 'message' => 'first answer'],
                ];
        });
        $this->assertSame(12, (int) AiUsage::where('provider', 'cohere')->value('tokens_used'));
    }

    public function test_gemini_hides_thought_parts_counts_tokens_and_rests_a_model_after_429(): void
    {
        config(['services.gemini.api_key' => 'gemini-test']);
        $this->provider('gemini', 1);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => 'quota'], 429)
            ->push([
                'candidates' => [['content' => ['parts' => [['text' => 'secret reasoning', 'thought' => true], ['text' => 'Final answer']]]]],
                'usageMetadata' => ['totalTokenCount' => 99],
            ])]);

        $result = $this->ask();

        $this->assertSame('Final answer', $result['response']);
        $this->assertTrue(Cache::has('gemini_quota:gemini-2.5-flash'));
        $this->assertSame(99, (int) AiUsage::where('provider', 'gemini')->value('tokens_used'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-goog-api-key', 'gemini-test') && !str_contains($r->url(), 'gemini-test'));
    }

    public function test_every_provider_failing_gives_an_honest_failure(): void
    {
        $this->provider('groq', 1);
        Http::fake(['*' => Http::response('', 503)]);

        $this->assertSame(['success' => false, 'response' => '', 'provider' => 'none'], $this->ask());
    }

    private function trackUsage(string $provider, ?int $tokens): void
    {
        $router = app(AiRouterService::class);
        $m = new \ReflectionMethod($router, 'trackUsage');
        $m->invoke($router, $provider, null, $tokens);
    }

    public function test_many_requests_in_one_day_make_one_row_with_exact_totals(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->trackUsage('groq', $i * 10); // 10+20+...+70 = 280
        }
        $this->trackUsage('groq', null); // no token info: still one request

        $this->assertSame(1, DB::table('ai_usage')->where('provider', 'groq')->count());
        $row = DB::table('ai_usage')->where('provider', 'groq')->first();
        $this->assertSame(8, (int) $row->request_count);
        $this->assertSame(280, (int) $row->tokens_used);
    }

    public function test_a_request_that_loses_the_insert_race_is_still_counted(): void
    {
        // Another request creates today's row right after this one saw "no row yet".
        $raced = false;
        DB::listen(function ($query) use (&$raced) {
            if (!$raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'ai_usage')) {
                $raced = true;
                DB::table('ai_usage')->insert([
                    'provider' => 'cohere', 'tokens_used' => 5, 'request_count' => 1,
                    'date' => Carbon::today()->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->trackUsage('cohere', 20);

        $this->assertSame(1, DB::table('ai_usage')->where('provider', 'cohere')->count(), 'no duplicate day row');
        $row = DB::table('ai_usage')->where('provider', 'cohere')->first();
        $this->assertSame(2, (int) $row->request_count, 'the racing request and this one are both counted');
        $this->assertSame(25, (int) $row->tokens_used);
    }

    public function test_an_older_plain_date_row_is_reused_not_duplicated(): void
    {
        DB::table('ai_usage')->insert([
            'provider' => 'mistral', 'tokens_used' => 100, 'request_count' => 3,
            'date' => Carbon::today()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->trackUsage('mistral', 11);

        $this->assertSame(1, DB::table('ai_usage')->where('provider', 'mistral')->count());
        $row = DB::table('ai_usage')->where('provider', 'mistral')->first();
        $this->assertSame(4, (int) $row->request_count);
        $this->assertSame(111, (int) $row->tokens_used);
    }

    public function test_a_new_day_starts_a_new_row(): void
    {
        $this->trackUsage('groq', 1);
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->trackUsage('groq', 1);
        Carbon::setTestNow();

        $this->assertSame(2, DB::table('ai_usage')->where('provider', 'groq')->count());
    }
}
