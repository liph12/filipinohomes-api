<?php

namespace Tests\Concerns;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * What the tests of an agent's own tools (my_leads, my_today, team_today) all do: turn the "Leads and inquiries" switch,
 * hold a person's key, ask the server for its tools and call one.
 */
trait CallsOwnMcpTools
{
    private function switchTo(string $mode): void
    {
        Setting::set(Capability::Records->key(), $mode);
    }

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params = [], ?string $key = null): TestResponse
    {
        // Each call is its own request: no one stays signed in from the one before.
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson('/mcp/filipinohomes', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null}
     */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return [
            'rpc_error' => $response->json('error.message'),
            'is_error' => (bool) $response->json('result.isError'),
            'text' => $text,
            'data' => json_decode($text, true),
        ];
    }

    /** @param  array{rpc_error: string|null, is_error: bool}  $answer */
    private function refused(array $answer): bool
    {
        return $answer['is_error'] || $answer['rpc_error'] !== null;
    }

    /** @return list<string> */
    private function toolsFor(string $key): array
    {
        $names = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
        sort($names);

        return $names;
    }

    /** @return list<string> every key anywhere in the answer */
    private function keys(mixed $value): array
    {
        $keys = [];

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $keys[] = $key;
                }

                $keys = [...$keys, ...$this->keys($item)];
            }
        }

        return $keys;
    }

    /**
     * Every array in the answer that holds a text containing the needle, so that a test can say where it sits.
     *
     * @return list<array<string, mixed>>
     */
    private function holding(mixed $value, string $needle): array
    {
        $found = [];

        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item) && str_contains($item, $needle)) {
                    $found[] = $value;
                } else {
                    $found = [...$found, ...$this->holding($item, $needle)];
                }
            }
        }

        return $found;
    }
}
