<?php

namespace App\Mcp\Support;

use App\Models\McpCall;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The record of what the MCP server was asked: one row for every tool a key
 * ran, with the person, the tool, what it was asked (without anything that
 * looks like a secret) and how it went.
 *
 * This is the only place the MCP code writes to the database, apart from a
 * key's "last used" stamp (AuthenticateMcpKey). A failure to write the record
 * is reported and never takes the answer down with it: the tools only read.
 */
final class McpAudit
{
    /** The longest a call's arguments are kept, as JSON: a whole prepared listing (every field of a flyer) fits. */
    private const ARGUMENTS_MAX = 16000;

    /** The longest one argument is kept: a listing's description, a reply. */
    private const ARGUMENT_MAX = 2000;

    /** How long "is the answers' migration there" is remembered, so a tool call does not ask the database every time. */
    private const ANSWERS_READY_SECONDS = 600;

    private const ANSWERS_READY_KEY = 'mcp_audit.answers_ready.v1';

    /** The longest answer text kept: all of one (McpOutput::json refuses anything bigger than this). */
    private const ANSWER_MAX = 70000;

    /**
     * @param  array<string, mixed>  $arguments  what the tool was asked
     * @param  array<string, mixed>|null  $answer  what it answered, for the summary (McpAnswerSummary::of); null when it did not answer
     * @param  string|null  $answerText  the answer as the AI read it, kept for every tool, for the admins' Recent activity
     */
    public static function record(McpActor $actor, string $tool, array $arguments, string $outcome, ?string $error, int $milliseconds, int $bytes, ?array $answer = null, ?string $answerText = null): void
    {
        try {
            // What was told back is kept only once the host has the column and the table for it.
            $told = $answer !== null && self::answersReady();

            $call = McpCall::query()->create([
                'mcp_key_id' => $actor->key?->id,
                'user_id' => $actor->user->id,
                'role' => $actor->role->value,
                'tool' => Str::limit($tool, 80, ''),
                'arguments' => self::compact($arguments),
                'outcome' => $outcome,
                // Scrubbed like the arguments, and before it is cut, so a number cut in half is not missed.
                'error' => $error === null ? null : Str::limit((string) McpOutput::clean($error), 300, ''),
                'duration_ms' => $milliseconds,
                'bytes' => $bytes,
                'ip' => request()->ip(),
            ]
                // Only when there is one, so the audit does not need the connections' migration until a connection exists.
                + ($actor->connection === null ? [] : ['mcp_connection_id' => $actor->connection->id])
                + ($told ? ['summary' => McpAnswerSummary::of($answer)] : []));

            if ($told && $answerText !== null && $answerText !== '') {
                DB::table('mcp_call_answers')->insert(['mcp_call_id' => $call->id, 'text' => Str::limit($answerText, self::ANSWER_MAX, '…')]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the host has what is needed to keep what was told back: mcp_calls.summary and mcp_call_answers (the
     * migration 2026_12_13_000007_add_answers_to_mcp_calls). Remembered for ten minutes.
     */
    public static function answersReady(): bool
    {
        try {
            return (bool) Cache::remember(self::ANSWERS_READY_KEY, self::ANSWERS_READY_SECONDS, fn (): bool => Schema::hasTable('mcp_call_answers') && Schema::hasColumn('mcp_calls', 'summary'));
        } catch (Throwable) {
            return false;
        }
    }

    /** Forgets what answersReady() remembered (after the migration is run by hand, and in tests). */
    public static function forgetAnswersReady(): void
    {
        Cache::forget(self::ANSWERS_READY_KEY);
    }

    /**
     * What was asked, as it is kept: long values cut, an email
     * or a mobile number typed into a search blanked (McpOutput), and an
     * enormous ask reduced to which arguments were given, so the record can't
     * be used to stash anything.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function compact(array $arguments): array
    {
        $kept = [];

        foreach ($arguments as $name => $value) {
            $kept[$name] = match (true) {
                is_string($value) => Str::limit($value, self::ARGUMENT_MAX, '…'),
                is_scalar($value) || $value === null => $value,
                // A list (photos, numbers asked for) is kept as it was sent while it is short.
                is_array($value) && strlen((string) json_encode($value)) <= self::ARGUMENT_MAX => $value,
                default => '(too long to keep)',
            };
        }

        $kept = McpOutput::clean($kept);

        if (strlen((string) json_encode($kept)) <= self::ARGUMENTS_MAX) {
            return $kept;
        }

        return ['fields' => implode(',', array_keys($kept)), 'note' => 'arguments too long to keep whole'];
    }
}
