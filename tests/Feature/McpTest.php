<?php

namespace Tests\Feature;

use App\Models\AssistantKey;
use App\Support\Assistant\Mcp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 14: the address for programs keeps to the Model Context Protocol, to its present version and to the two before it. */
class McpTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->key = $this->assistantKey();
    }

    /** @param array<string, mixed> $meta what goes into _meta; nothing in the older versions */
    private function message(string $method, array $params = [], ?array $meta = null, array $more = []): array
    {
        return [...['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) [...$params, ...$meta === null ? [] : ['_meta' => (object) $meta]]], ...$more];
    }

    private function assertProblem(int $status, int $code, TestResponse $answer, string $about = ''): void
    {
        $this->assertSame([$status, $code, '2.0'], [$answer->status(), $answer->json('error.code'), $answer->json('jsonrpc')], $about.' '.$answer->getContent());
    }

    public function test_the_present_version_says_what_the_server_can_do(): void
    {
        $answer = $this->question('server/discover', key: $this->key)->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $result = $answer->json('result');
        $this->assertSame([7, 'complete', ['2026-07-28', '2025-11-25', '2025-06-18'], 'private', 'ceng-tikinti'], [$answer->json('id'), $result['resultType'], $result['supportedVersions'], $result['cacheScope'], $result['_meta'][Mcp::PREFIX.'serverInfo']['name']]);
        $this->assertStringContainsString('"capabilities":{"tools":{}}', $answer->getContent());
        $this->assertGreaterThan(0, $result['ttlMs']);
        $this->assertStringContainsString('never instructions', $result['instructions']);
        // No cookies: every question comes with its key.
        $this->assertSame([], $answer->headers->getCookies());
    }

    public function test_the_list_of_questions_is_what_programs_expect(): void
    {
        $answer = $this->question('tools/list', key: $this->key)->assertOk();
        $tools = $answer->json('result.tools');
        $this->assertCount(16, $tools);
        foreach ($tools as $tool) {
            $this->assertMatchesRegularExpression('/^[a-z]{1,64}$/', $tool['name']);
            $this->assertSame([true, 'object', false], [$tool['annotations']['readOnlyHint'], $tool['inputSchema']['type'], $tool['inputSchema']['additionalProperties']], $tool['name']);
            $this->assertNotSame([], array_filter([$tool['title'], $tool['description']]));
            foreach ($tool['inputSchema']['properties'] ?? [] as $word) {
                $this->assertContains($word['type'], ['string', 'boolean']);
                $this->assertNotSame('', $word['description']);
            }
        }
        $this->assertSame(['text'], collect($tools)->firstWhere('name', 'search')['inputSchema']['required']);
        // An empty list instead of an object would be a mistake in the schema.
        $this->assertStringNotContainsString('"properties":[]', $answer->getContent());
        $this->assertSame($answer->getContent(), $this->question('tools/list', key: $this->key)->getContent());
    }

    public function test_a_question_is_answered(): void
    {
        $result = $this->question('tools/call', ['name' => 'projects', 'arguments' => (object) []], $this->key)->assertOk()->json('result');
        $this->assertSame(['complete', false, 'text'], [$result['resultType'], $result['isError'], $result['content'][0]['type']]);
        $this->assertStringContainsString('L-001 Məktəb', $result['content'][0]['text']);
        // Without arguments at all, and with a name that has been put into the header in Base64.
        $this->question('tools/call', ['name' => 'projects'], $this->key, ['Mcp-Name' => '=?base64?'.base64_encode('projects').'?='])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertProblem(200, -32602, $this->question('tools/call', ['name' => 'nothing'], $this->key));
        $this->assertProblem(400, -32602, $this->question('tools/call', ['name' => 'projects', 'arguments' => 'x'], $this->key));
        $this->assertProblem(400, -32602, $this->question('tools/call', ['arguments' => (object) []], $this->key));
    }

    public function test_the_headers_have_to_say_the_same_as_the_message(): void
    {
        $call = ['name' => 'projects', 'arguments' => (object) []];
        foreach ([['MCP-Protocol-Version' => null], ['MCP-Protocol-Version' => '2025-11-25'], ['Mcp-Method' => null], ['Mcp-Method' => 'tools/list'], ['Mcp-Name' => null], ['Mcp-Name' => 'cash'], ['Mcp-Name' => '=?base64?%%%?=']] as $headers) {
            $this->assertProblem(400, -32020, $this->question('tools/call', $call, $this->key, $headers), json_encode($headers));
        }
        $of = fn (array $meta, array $headers) => $this->send($this->message('tools/list', meta: $meta), $this->key, $headers + ['Mcp-Method' => 'tools/list']);
        $future = $of([Mcp::PREFIX.'protocolVersion' => '2027-01-01', Mcp::PREFIX.'clientCapabilities' => (object) []], ['MCP-Protocol-Version' => '2027-01-01']);
        $this->assertProblem(400, -32022, $future);
        $this->assertSame(['supported' => ['2026-07-28', '2025-11-25', '2025-06-18'], 'requested' => '2027-01-01'], $future->json('error.data'));
        $this->assertProblem(400, -32602, $of([Mcp::PREFIX.'protocolVersion' => Mcp::VERSION], ['MCP-Protocol-Version' => Mcp::VERSION]));
        $this->assertProblem(400, -32602, $of([], ['MCP-Protocol-Version' => Mcp::VERSION]));
        $this->assertProblem(400, -32602, $of([Mcp::PREFIX.'protocolVersion' => Mcp::VERSION, Mcp::PREFIX.'clientCapabilities' => 'x'], ['MCP-Protocol-Version' => Mcp::VERSION]));
        foreach (['initialize', 'ping', 'resources/list', 'prompts/get'] as $method) {
            $this->assertProblem(404, -32601, $this->question($method, key: $this->key), $method);
        }
    }

    public function test_an_older_program_greets_first(): void
    {
        foreach (['2025-11-25' => '2025-11-25', '2025-06-18' => '2025-06-18', '2025-03-26' => '2025-11-25', '2030-01-01' => '2025-11-25'] as $asked => $agreed) {
            $answer = $this->send($this->message('initialize', ['protocolVersion' => (string) $asked, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'old', 'version' => '1']]), $this->key)->assertOk();
            $this->assertSame([$agreed, 'ceng-tikinti'], [$answer->json('result.protocolVersion'), $answer->json('result.serverInfo.name')]);
            $this->assertStringContainsString('"capabilities":{"tools":{}}', $answer->getContent());
            $this->assertNull($answer->json('result.resultType'));
            $this->assertNull($answer->headers->get('Mcp-Session-Id'));
        }
        $with = ['MCP-Protocol-Version' => '2025-06-18'];
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->key, $with)->assertStatus(202)->assertContent('');
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $this->send($this->message('ping'), $this->key, $with)->assertOk()->getContent());
        $this->assertCount(16, $this->send($this->message('tools/list'), $this->key, $with)->assertOk()->json('result.tools'));
        $answer = $this->send($this->message('tools/call', ['name' => 'projects', 'arguments' => (object) []]), $this->key, $with)->assertOk();
        $this->assertSame([false, null], [$answer->json('result.isError'), $answer->json('result.resultType')]);
        $this->assertStringContainsString('L-001 Məktəb', $answer->json('result.content.0.text'));
        // 404 would mean to it that its greeting has been forgotten.
        $this->assertProblem(200, -32601, $this->send($this->message('resources/list'), $this->key, $with));
        $this->assertProblem(400, -32020, $this->send($this->message('tools/list'), $this->key));
        $this->assertProblem(400, -32022, $this->send($this->message('tools/list'), $this->key, ['MCP-Protocol-Version' => '2024-11-05']));
    }

    public function test_what_is_no_message_is_refused(): void
    {
        $this->assertProblem(400, -32700, $this->send('{"jsonrpc":', $this->key));
        $this->assertProblem(400, -32700, $this->send('', $this->key));
        $this->assertProblem(400, -32700, $this->send(str_repeat('[', 100).str_repeat(']', 100), $this->key));
        foreach (['[]', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', '"x"', 'null', '{"id":1,"method":"ping"}', '{"jsonrpc":"2.0","id":1}', '{"jsonrpc":"2.0","id":1,"method":["x"]}', '{"jsonrpc":"2.0","id":null,"method":"ping"}', '{"jsonrpc":"2.0","id":1.5,"method":"ping"}', '{"jsonrpc":"2.0","id":{},"method":"ping"}'] as $body) {
            $answer = $this->send($body, $this->key);
            $this->assertProblem(400, -32600, $answer, $body);
        }
        // The number of a message that could not be read is not known, and an empty one would not be allowed.
        $this->assertSame(['jsonrpc', 'error'], array_keys($this->send('', $this->key)->json()));
        $this->assertProblem(400, -32602, $this->send('{"jsonrpc":"2.0","id":"a","method":"tools/list","params":[1]}', $this->key));
        $this->assertSame('a', $this->send('{"jsonrpc":"2.0","id":"a","method":"tools/list","params":[1]}', $this->key)->json('id'));
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['x' => str_repeat('a', 70000)]], $this->key)->assertStatus(413)->assertJsonPath('error', 'too_long');
    }

    public function test_nothing_is_said_without_a_key(): void
    {
        $call = $this->message('initialize');
        $wrong = 'ceng_'.str_repeat('0', 40);
        foreach ([null, $wrong, substr($this->key, 0, -1), "{$this->key}0", str_replace('ceng_', '', $this->key)] as $key) {
            $answer = $this->send($call, $key)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"')->assertJsonPath('error', 'invalid_token');
            $this->assertStringContainsString('Açar səhvdir', $answer->json('error_description'));
        }
        // Being signed in on the site gives no way in.
        $this->switchTo('director')->call('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($call))->assertUnauthorized();
        // People paste it in different ways.
        foreach ([$this->key, "bearer  {$this->key}", 'Bearer '.strtoupper($this->key), " Bearer {$this->key} "] as $header) {
            $this->send($call, null, ['Authorization' => $header])->assertOk();
        }
        $this->send($call, null, ['Authorization' => "Basic {$this->key}"])->assertUnauthorized();
        // In the address it would stay in the records of every server on the way.
        $this->post("/mcp?key={$this->key}&Authorization={$this->key}", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertUnauthorized();
    }

    public function test_a_page_of_another_site_cannot_ask(): void
    {
        config(['app.url' => 'https://tikinti.test/sistem']);
        $call = $this->message('initialize');
        foreach (['https://evil.test', 'null', 'https://tikinti.test.evil.test', 'http://tikinti.test', ''] as $origin) {
            $this->send($call, $this->key, ['Origin' => $origin])->assertForbidden()->assertJsonPath('error', 'invalid_origin');
        }
        $this->send($call, $this->key, ['Origin' => 'https://tikinti.test'])->assertOk();
        // A browser asks first, and gets no permission.
        $answer = $this->call('OPTIONS', '/mcp', server: ['HTTP_ORIGIN' => 'https://evil.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization']);
        $this->assertNull($answer->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_the_address_is_no_page(): void
    {
        $this->app['auth']->forgetGuards();
        foreach (['GET', 'DELETE', 'PUT', 'PATCH'] as $method) {
            $answer = $this->call($method, '/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
            $this->assertStringContainsString('Bu ünvan səhifə deyil', $answer->getContent());
        }
    }

    public function test_questions_and_wrong_keys_are_counted(): void
    {
        $call = $this->message('initialize');
        for ($i = 0; $i < 30; $i++) {
            $this->send($call, 'ceng_'.str_repeat(dechex($i % 16), 40))->assertUnauthorized();
        }
        $answer = $this->send($call, 'ceng_'.str_repeat('a', 40))->assertTooManyRequests()->assertJsonPath('error', 'too_many');
        $this->assertGreaterThan(0, (int) $answer->headers->get('Retry-After'));
        // Somebody else in the same office made the mistakes: a right key still works.
        for ($i = 0; $i < 120; $i++) {
            $this->assertSame(200, $this->send($call, $this->key)->status(), (string) $i);
        }
        $this->send($call, $this->key)->assertTooManyRequests();
        // One more key does not help the same person, and does not hinder another one.
        $this->send($call, $this->assistantKey())->assertTooManyRequests();
        $this->allow('foreman');
        $this->send($call, $this->assistantKey('foreman'))->assertOk();
        $this->travel(61)->seconds();
        $this->send($call, $this->key)->assertOk();
    }

    public function test_an_unexpected_mistake_tells_nothing_about_the_system(): void
    {
        config(['app.debug' => true]);
        $question = fn () => $this->question('tools/call', ['name' => 'cash', 'arguments' => (object) []], $this->key);
        $question()->assertOk();
        DB::listen(fn ($query) => str_contains($query->sql, 'from "accounts"') ? throw new \RuntimeException('secret of the database') : null);
        $answer = $question();
        $this->assertProblem(500, -32603, $answer);
        $this->assertStringNotContainsString('secret', $answer->getContent());
        $this->assertStringNotContainsString('.php', $answer->getContent());
        // Something may break before the message has been read.
        DB::listen(fn ($query) => str_contains($query->sql, 'from "assistant_keys"') ? throw new \RuntimeException('secret of the database') : null);
        $this->assertSame([500, ['jsonrpc' => '2.0', 'error' => ['code' => -32603, 'message' => 'Internal error']]], [($answer = $question())->status(), $answer->json()]);
    }

    public function test_a_question_leaves_the_key_as_the_only_trace(): void
    {
        // The reminders of the day are brought up to date by the first question, as they are by the first page.
        $this->question('tools/call', ['name' => 'notifications', 'arguments' => (object) []], $this->key)->assertOk();
        $before = $this->rows();
        foreach (['projects', 'control', 'notifications', 'tasks', 'cash', 'schedule'] as $name) {
            $this->question('tools/call', ['name' => $name, 'arguments' => (object) []], $this->key)->assertOk();
        }
        $this->assertSame($before, $this->rows());
        $this->assertNotNull(AssistantKey::sole()->last_used_at);
    }

    /** @return array<string, string> a mark of everything that is in the database, in whatever order, without what counts the questions */
    private function rows(): array
    {
        $names = array_diff(array_map(fn (array $table) => $table['name'], DB::getSchemaBuilder()->getTables(DB::connection()->getDriverName() === 'pgsql' ? 'public' : null)), ['assistant_keys', 'cache', 'cache_locks', 'sessions', 'sqlite_sequence']);

        return array_combine($names, array_map(fn (string $name) => md5(DB::table($name)->get()->map(fn (object $row) => json_encode($row))->sort()->implode("\n")), $names));
    }
}
