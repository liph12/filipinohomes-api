<?php

namespace App\Mcp\Support;

use App\Mcp\Servers\FilipinoHomesServer;
use Generator;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * "tools/call", with one addition: a call to a tool that this person is not shown (it is switched off, it belongs to
 * another role, or there is no such tool) is put on record as "denied" before the client is told it was not found.
 * Such a call never reaches a tool, so without this it left no trace, and the activity list could not say what an AI
 * had been asking for that it was not allowed.
 *
 * What is kept is only what is safe to keep of a call nobody checked. The tool's name is kept when it is one of this
 * server's (the list has to be able to say "it asked for fh_today while that was off"), and as a fixed label when it
 * is not, because a name is whatever the caller typed and the list must not become a place anyone can write in. And
 * what was asked is kept by NAME only, never the values: a tool that was not offered never looked at its arguments,
 * and what a flyer or a client said in them is not ours to keep for ninety days.
 */
final class RecordedCallTool extends CallTool
{
    /** What a call to a name that is not a tool of this server is kept under. */
    public const UNKNOWN = '(unknown tool)';

    /** How many argument names are kept, and how long each may be. */
    private const NAMES_MAX = 20;

    private const NAME_LENGTH = 40;

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->params['name'] ?? null;

        if (is_string($name) && $name !== '' && ! $context->tools()->contains(fn ($tool): bool => $tool->name() === $name)) {
            $this->record($name, $request->params['arguments'] ?? []);
        }

        return parent::handle($request, $context);
    }

    private function record(string $tool, mixed $arguments): void
    {
        $actor = McpActor::current();

        if ($actor === null) {
            return;
        }

        $names = is_array($arguments)
            ? array_map(fn ($key): string => Str::limit((string) $key, self::NAME_LENGTH, ''), array_slice(array_keys($arguments), 0, self::NAMES_MAX))
            : [];

        McpAudit::record(
            $actor,
            in_array($tool, FilipinoHomesServer::toolNames(), true) ? $tool : self::UNKNOWN,
            $names === [] ? [] : ['fields' => implode(',', $names)],
            'denied',
            'not available to this account',
            0,
            0,
        );
    }
}
