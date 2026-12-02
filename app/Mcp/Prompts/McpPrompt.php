<?php

namespace App\Mcp\Prompts;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\McpTool;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;

/**
 * A ready-made request a person picks in their AI's own menu ("Morning check", "Reply to my inquiries"): a prompt is
 * text the person sends, not something the AI does, so it carries no data and runs no query. It only asks the AI to use
 * the tools it already has, and says how.
 *
 * What a prompt may name is what the person is offered, and nothing else: a prompt lists the tools it needs (requires())
 * and is shown only to a person who is shown every one of them (so it follows the switches under System Settings > AI
 * access by itself, with nothing to keep in step), and a tool it only mentions when it can (offers()) is mentioned only
 * when the person has it. Before sign-in, and for a role with no tools, there are no prompts.
 *
 * What the person types into an argument is their own words, kept to a length and with invisible characters taken out
 * (text()); a number is bounded (days()). Nothing here writes. A prompt asks for what the person who picks it asks for:
 * for two of them that includes saving something only the person sees (a reply draft, a prepared listing), which the
 * person then finishes on the website; none names a tool that prepares a change for someone to confirm, and none
 * changes anything that other people see.
 */
abstract class McpPrompt extends Prompt
{
    /** The most characters of an argument's text that go into a prompt. */
    protected const TEXT_MAX = 600;

    /**
     * The tools the prompt names, all of which the person has to be offered.
     *
     * @return list<class-string<McpTool>>
     */
    abstract protected function requires(): array;

    /** The prompt, for a person who is offered what it needs. */
    abstract protected function compose(Request $request, User $user, McpRole $role): string;

    final public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        if (! $user instanceof User || McpRole::of($user) === null) {
            return false;
        }

        foreach ($this->requires() as $tool) {
            if (! app($tool)->shouldRegister($request)) {
                return false;
            }
        }

        return true;
    }

    final public function handle(Request $request): Response
    {
        $user = $request->user();
        $role = $user instanceof User ? McpRole::of($user) : null;

        // The list is already narrowed to what this person is offered; a name asked for directly is held to it as well.
        if (! $user instanceof User || $role === null || ! $this->shouldRegister($request)) {
            return Response::error('Not allowed.');
        }

        return Response::text($this->compose($request, $user, $role));
    }

    /** Whether the person is offered a tool the prompt can do without, and so may mention. @param  class-string<McpTool>  $tool */
    protected function offers(string $tool, Request $request): bool
    {
        return app($tool)->shouldRegister($request);
    }

    /** A number of days from an argument, within bounds, a default when it is not given or is not a number. */
    protected function days(Request $request, int $default, int $max): int
    {
        $given = $request->get('days');

        return is_numeric($given) ? max(1, min($max, (int) $given)) : $default;
    }

    /** What the person typed, as one clean line cut to a length; null when there is nothing in it. */
    protected function text(Request $request, string $argument): ?string
    {
        $given = $request->get($argument);

        return is_string($given) ? (ClientText::fence($given, self::TEXT_MAX, 'the person asking')['text'] ?? null) : null;
    }
}
