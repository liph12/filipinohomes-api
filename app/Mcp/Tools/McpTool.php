<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpAudit;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpUrl;
use App\Mcp\Support\Refusal;
use App\Models\User;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Schema\Icon;
use Laravel\Mcp\Server\Tool;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * How every tool of FH's MCP server is run, so that no tool has to remember the safe way to do it.
 * What a tool may do is decided one level down: FhTool is the read-only kind, and a tool that is not
 * an FhTool is a deliberate exception that tests/Feature/FhMcpTest lists by name.
 *
 *  - A tool is open to some people (open()) and listed only to them. handle() checks again, because
 *    a tool the model was never shown can still be named in a call.
 *  - The arguments are validated, and only what passed validation reaches the tool: an argument the
 *    tool did not declare is dropped, not trusted (and ignored() can say so).
 *  - What goes back is scrubbed of contact details and capped (McpOutput).
 *  - A mistake of the caller's is told plainly. Anything else, a database error included (its message
 *    holds the statement), is reported to us and answered with a message that shows nothing of the inside.
 *  - Every call is on record (McpAudit), with what the tool says is worth keeping of the ask (kept()): ok, error
 *    (a mistake in the arguments, or something that went wrong), refused (a Refusal: a rule said no) or, for a tool
 *    that was never offered to the caller, denied (RecordedCallTool).
 */
abstract class McpTool extends Tool
{
    /** Whether this person may use the tool at all: it is listed for them, and a call from them is let through. */
    abstract protected function open(User $user, McpRole $role): bool;

    /** @return array<string, mixed> validation rules for the arguments */
    abstract protected function rules(): array;

    /**
     * @param  array<string, mixed>  $input  the validated arguments
     * @return array<string, mixed>
     */
    abstract protected function answer(array $input, McpActor $actor): array;

    /**
     * What the audit keeps of an ask (it cuts and scrubs whatever it is given). The arguments as they
     * are by default; a tool whose arguments are text someone wrote keeps which ones were given instead.
     * Called with the validated arguments, or, when they did not validate, with whatever was sent.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function kept(array $arguments): array
    {
        return $arguments;
    }

    /**
     * Whether the record keeps the text of what the tool answered, for the call's details in Recent activity. Yes by
     * default; a tool whose answers hold what clients wrote (an inbox, leads, inquiries) or a credential (an upload
     * link) says no. The one-line summary of the answer's size is kept either way: it holds no names or values.
     */
    protected function keepsAnswer(): bool
    {
        return true;
    }

    /**
     * What the record keeps of a refusal. The caller is told the message either way; a tool whose messages repeat what
     * it was sent (and so words someone wrote) keeps less than the whole of it.
     */
    protected function keptError(string $message): string
    {
        return $message;
    }

    /** What a caller is told when the arguments did not validate. The first mistake by default. */
    protected function invalid(ValidationException $e): string
    {
        return collect($e->errors())->flatten()->first() ?? 'Those arguments are not valid.';
    }

    /**
     * Notes on what was sent and not used (an argument the tool does not declare), added to the answer as
     * "ignored". Nothing by default.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $input  the validated arguments
     * @return list<string>
     */
    protected function ignored(array $sent, array $input): array
    {
        return [];
    }

    /** What a caller is told when something went wrong that was not their doing. */
    protected function mishap(): string
    {
        return 'Something went wrong on our side. Try again; if it keeps happening, tell the FH team.';
    }

    /** Whether a client that has no key yet and is only doing the handshake (config('fhmcp.open_handshake')) is shown the tool. */
    protected function listedBeforeSignIn(): bool
    {
        return true;
    }

    /**
     * The FH mark on every tool too, not only the server: a client that draws a tool call with the
     * tool's own icon then shows FH's rather than its default.
     *
     * @return list<Icon>
     */
    public function icons(): array
    {
        return McpUrl::icons();
    }

    final public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        // No one signed in: only a client doing the handshake before it has a key (config('fhmcp.open_handshake')).
        // It sees the tool list and can run nothing: AuthenticateMcpKey refuses a key-less call.
        if (! $user instanceof User) {
            return (bool) config('fhmcp.open_handshake') && $this->listedBeforeSignIn();
        }

        $role = McpRole::of($user);

        return $role !== null && $this->open($user, $role);
    }

    final public function handle(Request $request): Response
    {
        $started = hrtime(true);
        $actor = McpActor::current();

        if ($actor === null) {
            return Response::error('Not allowed.');
        }

        if (! $this->open($actor->user, $actor->role)) {
            $this->record($actor, $this->kept($request->all()), 'denied', 'not open to this account', $started, 0);

            return Response::error('This tool is not available to your account.');
        }

        try {
            $input = $request->validate($this->rules());
            $answer = $this->answer($input, $actor);
            $ignored = $this->ignored($request->all(), $input);

            if ($ignored !== []) {
                $answer['ignored'] = [...(array) ($answer['ignored'] ?? []), ...$ignored];
            }

            $json = McpOutput::json($answer);
        } catch (ValidationException $e) {
            return $this->failed($actor, $request, $this->invalid($e), $started);
        } catch (Refusal $e) {
            // A rule said no (a limit, a role, a state): told plainly, and on record as refused rather than as an error.
            $this->record($actor, $this->kept($request->all()), 'refused', $this->keptError($e->getMessage()), $started, 0);

            return Response::error($e->getMessage());
        } catch (PDOException|LostConnectionException $e) {
            // A database error is a RuntimeException too, and its message says what was asked of the database.
            return $this->broke($actor, $request, $e, $started);
        } catch (InvalidArgumentException|RuntimeException $e) {
            // The caller's own mistake (a filter the metric does not take, days out of range, an answer too big).
            return $this->failed($actor, $request, $e->getMessage(), $started);
        } catch (Throwable $e) {
            return $this->broke($actor, $request, $e, $started);
        }

        $this->record($actor, $this->kept($input), 'ok', null, $started, strlen($json), $answer, $this->keepsAnswer() ? $json : null);

        return Response::text($json);
    }

    private function broke(McpActor $actor, Request $request, Throwable $e, int|float $started): Response
    {
        // A query error's own message is the statement with the values in it (what someone saved, for a writing tool);
        // what the driver said under it is what went wrong, and is what is reported.
        report($e instanceof QueryException ? ($e->getPrevious() ?? $e) : $e);

        return $this->failed($actor, $request, $this->mishap(), $started, $e::class);
    }

    private function failed(McpActor $actor, Request $request, string $message, int|float $started, ?string $detail = null): Response
    {
        $this->record($actor, $this->kept($request->all()), 'error', $detail ?? $this->keptError($message), $started, 0);

        return Response::error($message);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $answer
     */
    private function record(McpActor $actor, array $arguments, string $outcome, ?string $error, int|float $started, int $bytes, ?array $answer = null, ?string $answerText = null): void
    {
        McpAudit::record($actor, $this->name(), $arguments, $outcome, $error, (int) round((hrtime(true) - $started) / 1e6), $bytes, $answer, $answerText);
    }
}
