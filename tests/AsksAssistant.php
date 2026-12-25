<?php

namespace Tests;

use App\Models\AssistantKey;
use App\Support\Assistant\Mcp;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** What a program with artificial intelligence does: it comes with the key of a person and asks. */
trait AsksAssistant
{
    /** @var array<string, string> by person */
    private array $keys = [];

    /** The director lets these people use the assistant. */
    protected function allow(string ...$people): void
    {
        foreach ($people as $who) {
            $this->people[$who]->forceFill(['can_use_assistant' => true])->save();
        }
    }

    /** @return string a key that this person has made on the page */
    protected function assistantKey(string $who = 'director', array $more = []): string
    {
        $page = $this->switchTo($who)->post(route('assistant.store'), [...['name' => 'İş kompüteri', 'months' => 3, 'form_key' => $this->key()], ...$more])->assertOk();
        preg_match('/ceng_[0-9a-f]{40}/', $page->getContent(), $found);

        return $found[0];
    }

    /** @param array|string $message a message as it is, or its text */
    protected function send(array|string $message, ?string $key, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', ...$key === null ? [] : ['Authorization' => "Bearer {$key}"]];

        return $this->call('POST', '/mcp', server: $this->transformHeadersToServerVars($headers), content: is_string($message) ? $message : json_encode($message));
    }

    /** A message of the present version with all that has to go with it. */
    protected function question(string $method, array $params = [], ?string $key = null, array $headers = []): TestResponse
    {
        $about = [Mcp::PREFIX.'protocolVersion' => Mcp::VERSION, Mcp::PREFIX.'clientInfo' => ['name' => 'test', 'version' => '1'], Mcp::PREFIX.'clientCapabilities' => (object) []];

        return $this->send(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => [...$params, '_meta' => $about]], $key,
            [...['MCP-Protocol-Version' => Mcp::VERSION, 'Mcp-Method' => $method, ...isset($params['name']) ? ['Mcp-Name' => $params['name']] : []], ...$headers]);
    }

    /** @return array{content: array, isError: bool} */
    protected function told(string $who, string $name, array $said = []): array
    {
        $key = $this->keys[$who] ??= $this->newKey($who);

        return $this->question('tools/call', ['name' => $name, 'arguments' => (object) $said], $key)->assertOk()->json('result') ?? [];
    }

    /** @return string the answer, with ordinary spaces */
    protected function asks(string $who, string $name, array $said = []): string
    {
        $answer = $this->told($who, $name, $said);
        $this->assertSame([false, 'text'], [$answer['isError'] ?? null, $answer['content'][0]['type'] ?? null], $answer['content'][0]['text'] ?? "{$who} may not ask {$name}");

        return str_replace("\u{00A0}", ' ', $answer['content'][0]['text']);
    }

    /** @return string why the question has to be put in another way */
    protected function unclear(string $who, string $name, array $said = []): string
    {
        $answer = $this->told($who, $name, $said);
        $this->assertTrue($answer['isError'], $answer['content'][0]['text']);

        return str_replace("\u{00A0}", ' ', $answer['content'][0]['text']);
    }

    /** @return list<string> the questions that this person may ask */
    protected function mayAsk(string $who): array
    {
        return array_column($this->question('tools/list', key: $this->keys[$who] ??= $this->newKey($who))->assertOk()->json('result.tools'), 'name');
    }

    /** Without the page: there are tests of their own for it. */
    private function newKey(string $who): string
    {
        $text = AssistantKey::text($this->people[$who], ['form_key' => (string) Str::uuid(), 'name' => 'Test', 'months' => 1]);
        $this->people[$who]->assistantKeys()->create(['name' => 'Test', 'hash' => AssistantKey::hashOf($text), 'tail' => substr($text, -4), 'expires_at' => now()->addMonth()]);

        return $text;
    }
}
