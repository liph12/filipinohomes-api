<?php

namespace Tests\Fakes;

use App\Services\AI\Claude;
use App\Services\AI\ClaudeReply;
use Generator;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/**
 * Claude for tests: answers with the replies it was given, in order (a Throwable is thrown instead), and keeps
 * what each call asked so a test can check it. Nothing goes over the network.
 */
class FakeClaude extends Claude
{
    /** @var array<int, array{method: string, system: string, messages: array, function: ?string, schema: ?array, max_tokens: int, effort: string}> */
    public array $calls = [];

    /** @param  array<int, ClaudeReply|Throwable>  $replies */
    public function __construct(private array $replies = [])
    {
        parent::__construct();
    }

    /** A structured answer, as json() / function() return it. */
    public static function answer(array $data, string $model = 'claude-test'): ClaudeReply
    {
        return new ClaudeReply(json_encode($data), $data, $model, 'end_turn', 120, 80);
    }

    /** A plain answer, as text() / stream() return it. */
    public static function says(string $text, string $model = 'claude-test'): ClaudeReply
    {
        return new ClaudeReply($text, null, $model, 'end_turn', 40, 20);
    }

    public function configured(): bool
    {
        return true;
    }

    public function model(): string
    {
        return 'claude-test';
    }

    public function text(string $system, array $messages, int $maxTokens = 4096, string $effort = self::QUICK, ?float $timeout = null): ClaudeReply
    {
        return $this->record('text', $system, $messages, null, null, $maxTokens, $effort);
    }

    public function json(string $system, array $messages, array $schema, int $maxTokens = 8192, string $effort = self::QUICK, ?float $timeout = null): ClaudeReply
    {
        return $this->record('json', $system, $messages, null, $schema, $maxTokens, $effort);
    }

    public function function(string $system, array $messages, array $function, int $maxTokens = 8192, string $effort = self::QUICK, ?float $timeout = null): ClaudeReply
    {
        return $this->record('function', $system, $messages, $function['name'], $function['parameters'], $maxTokens, $effort);
    }

    public function stream(string $system, array $messages, int $maxTokens = 4096, string $effort = self::QUICK): Generator
    {
        yield $this->record('stream', $system, $messages, null, null, $maxTokens, $effort)->text;
    }

    /** Asserts how many calls were made, or that one matching `$check` was. */
    public function assertSent(int|callable $check): void
    {
        if (is_int($check)) {
            Assert::assertCount($check, $this->calls, 'Claude calls made');

            return;
        }

        Assert::assertNotEmpty(array_filter($this->calls, $check), 'No Claude call matched.');
    }

    public function assertNothingSent(): void
    {
        $this->assertSent(0);
    }

    private function record(string $method, string $system, array $messages, ?string $function, ?array $schema, int $maxTokens, string $effort): ClaudeReply
    {
        // What the API would be sent: the thread's own system turns joined to the instructions.
        [$system, $messages] = self::conversation($system, $messages);
        $this->calls[] = [
            'method' => $method,
            'system' => $system,
            'messages' => $messages,
            'function' => $function,
            'schema' => $schema,
            'max_tokens' => $maxTokens,
            'effort' => $effort,
        ];

        if ($this->replies === []) {
            throw new RuntimeException('FakeClaude: no reply queued for this call.');
        }

        $reply = array_shift($this->replies);
        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return $reply;
    }
}
