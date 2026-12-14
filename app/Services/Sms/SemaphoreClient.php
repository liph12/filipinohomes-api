<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The HTTP seam to Semaphore, the SMS gateway (the NATCON API has its own, for its own sends).
 *
 * Its reply says "Pending" or "Queued", never "Delivered": what is recorded from it is that Semaphore accepted the
 * text. Whether the phone has it is beyond anything seen here, and nothing may call it delivered.
 */
class SemaphoreClient
{
    private const BASE = 'https://api.semaphore.co/api/v4';

    /** Whether a key is set at all: asked before anything is written or sent. */
    public function configured(): bool
    {
        return trim((string) config('sms.semaphore.key')) !== '';
    }

    /**
     * One text to these numbers (each "639XXXXXXXXX"), as one call. The answer is keyed by the number Semaphore says
     * it took, each with its message id, its status word and the network.
     *
     * @param  list<string>  $numbers
     * @return array<string, array{message_id: ?string, status: ?string, network: ?string}>
     *
     * @throws RuntimeException worded to be read by a person: which answer came back, and that nothing was sent
     */
    public function send(array $numbers, string $message): array
    {
        if ($numbers === []) {
            return [];
        }
        if (! $this->configured()) {
            throw new RuntimeException('SEMAPHORE_API_KEY is not set on the server, so a text cannot be sent.');
        }

        $response = Http::timeout((int) config('sms.semaphore.timeout', 10))
            ->connectTimeout(5)
            ->asForm()
            ->acceptJson()
            ->post(self::BASE.'/messages', array_filter([
                'apikey' => trim((string) config('sms.semaphore.key')),
                'number' => implode(',', $numbers),
                'message' => $message,
                'sendername' => config('sms.semaphore.sender_name'),
            ], fn ($v) => $v !== null && $v !== ''));

        if ($response->status() === 429) {
            throw new RuntimeException('Semaphore is rate limiting us (120 calls a minute): nothing was sent.');
        }
        if (! $response->successful()) {
            throw new RuntimeException("Semaphore returned HTTP {$response->status()}: ".$this->explain($response->json(), $response->body()));
        }

        $rows = $response->json();
        // A text that was taken comes back as a list, one entry for each number. Semaphore answers some refusals with
        // HTTP 200 too, the reason keyed by its field ({"sendername": ["The selected sendername is invalid."]}): that
        // is a refusal, and what it said is the whole of the answer (a sender name not registered on the account).
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Semaphore refused the text: '.$this->explain($rows, $response->body()));
        }

        $byNumber = [];
        foreach ($rows as $row) {
            $recipient = is_array($row) ? (string) ($row['recipient'] ?? '') : '';
            if ($recipient === '') {
                continue;
            }
            $byNumber[$recipient] = [
                'message_id' => isset($row['message_id']) ? (string) $row['message_id'] : null,
                'status' => isset($row['status']) ? (string) $row['status'] : null,
                'network' => isset($row['network']) ? (string) $row['network'] : null,
            ];
        }

        // A list that names no message (a bare sentence, an empty list) is not a text that was taken.
        if ($byNumber === []) {
            throw new RuntimeException('Semaphore named no message in its answer: '.$this->explain($rows, $response->body()));
        }

        return $byNumber;
    }

    /** Semaphore's errors are keyed by field ({"sendername": ["…"]}), and the field is half the answer. */
    private function explain(mixed $body, string $raw): string
    {
        $parts = [];
        foreach (is_array($body) ? $body : [] as $field => $messages) {
            $text = is_array($messages) ? implode(' ', array_map('strval', $messages)) : (string) $messages;
            $parts[] = is_string($field) ? "{$field}: {$text}" : $text;
        }

        return mb_substr($parts !== [] ? implode(' · ', $parts) : (trim($raw) ?: 'no details given.'), 0, 300);
    }
}
