<?php

namespace App\Services\AI;

/**
 * One answer from Claude, as the features read it: the text, the JSON it was asked for (when it was), and what the
 * call cost — kept in the shape the usage logs and the executive-report rows already record.
 */
final class ClaudeReply
{
    /**
     * @param  array<string, mixed>|null  $data  The decoded JSON of a structured answer; null for a plain one, or when
     *                                           the answer was refused, cut off, or not valid JSON.
     */
    public function __construct(
        public readonly string $text,
        public readonly ?array $data,
        public readonly string $model,
        public readonly ?string $stopReason,
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
    ) {}

    public function totalTokens(): ?int
    {
        return $this->inputTokens === null && $this->outputTokens === null
            ? null
            : (int) $this->inputTokens + (int) $this->outputTokens;
    }

    /** Claude declined (a safety classifier): there is no answer to use. */
    public function refused(): bool
    {
        return $this->stopReason === 'refusal';
    }

    /** The usage fields every AI log line carries. */
    public function usage(): array
    {
        return [
            'model' => $this->model,
            'prompt_tokens' => $this->inputTokens,
            'completion_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens(),
            'stop_reason' => $this->stopReason,
        ];
    }
}
