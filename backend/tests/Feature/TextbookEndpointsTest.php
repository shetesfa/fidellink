<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TextbookAiController;
use Tests\TestCase;

class TextbookEndpointsTest extends TestCase
{
    public function test_search_rejects_bad_input_instead_of_crashing(): void
    {
        $this->getJson('/api/ai/textbook/search')->assertStatus(422);
        $this->getJson('/api/ai/textbook/search?q=' . str_repeat('a', 301))->assertStatus(422);
        $this->getJson('/api/ai/textbook/search?q=cell&grades[]=9')->assertStatus(422); // an array used to cause a 500
        $this->getJson('/api/ai/textbook/search?q=cell&grades=9;DROP')->assertStatus(422);
    }

    public function test_query_validates_and_bounds_the_history(): void
    {
        $this->postJson('/api/ai/textbook/query', [
            'question' => 'x', 'grades' => [9],
            'history' => array_fill(0, 31, ['role' => 'user', 'content' => 'a']),
        ])->assertStatus(422)->assertJsonValidationErrors('history');

        $this->postJson('/api/ai/textbook/query', ['question' => str_repeat('a', 1001), 'grades' => [9]])
            ->assertStatus(422);
    }

    public function test_the_open_query_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/ai/textbook/query', [])->assertStatus(422); // reaches validation, no AI call
        }
        $this->postJson('/api/ai/textbook/query', [])->assertStatus(429);
    }

    public function test_status_says_when_the_database_is_a_git_lfs_pointer(): void
    {
        $controller = app(TextbookAiController::class);
        $path = tempnam(sys_get_temp_dir(), 'lfs');
        file_put_contents($path, "version https://git-lfs.github.com/spec/v1\noid sha256:abc\nsize 123\n");

        $property = new \ReflectionProperty($controller, 'dbPath');
        $property->setValue($controller, $path);
        $body = $controller->status()->getData(true);
        unlink($path);

        $this->assertFalse($body['db_ready']);
        $this->assertTrue($body['db_is_lfs_pointer']);
        $this->assertStringContainsString('git lfs pull', $body['message']);
    }
}
