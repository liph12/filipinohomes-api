<?php

namespace App\Services\AI;

use Anthropic\Client;
use Anthropic\Messages\Message;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\TextDelta;
use Generator;
use GuzzleHttp\Client as Http;
use RuntimeException;

/**
 * Every call FH makes to Claude goes through here: the model and the key in one place (config/services.php →
 * `anthropic`), and the conversation shapes the features were written in (a system prompt plus an
 * OpenAI-style thread of {role, content}) turned into what the Messages API takes.
 *
 * - text()     a plain answer (a classification, a summary).
 * - json()     an answer that follows a JSON schema (structured outputs): what the features used to get from a
 *              forced "function call". function() takes the old {name, description, parameters} definition as is.
 * - stream()   the answer piece by piece, for the ASA GPT chat.
 * - create()   one raw Messages call, for a tool loop (the analytics assistant).
 *
 * Claude Haiku 5.5 (the default) takes no temperature and no prefill; it thinks before answering when the task
 * calls for it, and `effort` sets how much (low: chat and extraction; medium and up: the reports).
 */
class Claude
{
    /** Effort for quick, high-volume calls: chat replies, routing, extraction. */
    public const QUICK = 'low';

    /** Effort for the write-ups a person reads closely (executive analysis, daily report). */
    public const CAREFUL = 'medium';

    /**
     * Seconds a call may take unless the caller says otherwise. The HTTP client enforces it (the SDK does not):
     * without one a hung upstream would hold a php-fpm worker until Cloudflare's 524.
     */
    private const TIMEOUT = 120.0;

    public function __construct(private ?Client $client = null) {}

    /** Whether a key is set, so a feature can say it is unavailable instead of failing a call. */
    public function configured(): bool
    {
        return $this->client !== null || trim((string) config('services.anthropic.key')) !== '';
    }

    public function model(): string
    {
        return (string) config('services.anthropic.model', 'claude-haiku-5-5');
    }

    /**
     * A plain answer.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     */
    public function text(
        string $system,
        array $messages,
        int $maxTokens = 4096,
        string $effort = self::QUICK,
        ?float $timeout = null,
    ): ClaudeReply {
        [$system, $messages] = self::conversation($system, $messages);

        return $this->reply($this->send([
            'system' => $system,
            'messages' => $messages,
            'maxTokens' => $maxTokens,
            'outputConfig' => ['effort' => $effort],
        ], $timeout), structured: false);
    }

    /**
     * An answer that follows `$schema` (a JSON schema for an object). `data` on the reply holds it decoded, or null
     * when Claude declined or ran out of room.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<string, mixed>  $schema
     */
    public function json(
        string $system,
        array $messages,
        array $schema,
        int $maxTokens = 8192,
        string $effort = self::QUICK,
        ?float $timeout = null,
    ): ClaudeReply {
        [$system, $messages] = self::conversation($system, $messages);

        return $this->reply($this->send([
            'system' => $system,
            'messages' => $messages,
            'maxTokens' => $maxTokens,
            'outputConfig' => [
                'effort' => $effort,
                'format' => ['type' => 'json_schema', 'schema' => self::schema($schema)],
            ],
        ], $timeout), structured: true);
    }

    /**
     * json() for a definition written as a function — {name, description, parameters} — the shape every FH feature
     * describes its answer in. The description goes into the instructions, the parameters become the schema.
     *
     * @param  array{name: string, description?: string, parameters: array<string, mixed>}  $function
     * @param  array<int, array{role: string, content: mixed}>  $messages
     */
    public function function(
        string $system,
        array $messages,
        array $function,
        int $maxTokens = 8192,
        string $effort = self::QUICK,
        ?float $timeout = null,
    ): ClaudeReply {
        $what = trim((string) ($function['description'] ?? ''));
        $system = rtrim($system)."\n\nAnswer with the JSON object `{$function['name']}`"
            .($what !== '' ? ": {$what}" : '.');

        return $this->json($system, $messages, $function['parameters'], $maxTokens, $effort, $timeout);
    }

    /**
     * The answer as it is written, piece by piece.
     *
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @return Generator<int, string>
     */
    public function stream(string $system, array $messages, int $maxTokens = 4096, string $effort = self::QUICK): Generator
    {
        [$system, $messages] = self::conversation($system, $messages);

        $stream = $this->client()->messages->createStream(
            model: $this->model(),
            maxTokens: $maxTokens,
            system: $system,
            messages: $messages,
            outputConfig: ['effort' => $effort],
        );

        foreach ($stream as $event) {
            if ($event instanceof RawContentBlockDeltaEvent && $event->delta instanceof TextDelta && $event->delta->text !== '') {
                yield $event->delta->text;
            }
        }
    }

    /**
     * One Messages call with the parameters as the SDK names them (camelCase), the model filled in. For a tool
     * loop, where the caller keeps the conversation itself.
     *
     * @param  array<string, mixed>  $params
     */
    public function create(array $params, ?float $timeout = null): Message
    {
        return $this->send($params, $timeout);
    }

    /** The text of a raw Message (its text blocks, in order; thinking blocks are skipped). */
    public static function textOf(Message $message): string
    {
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return $text;
    }

    /**
     * A system prompt and an OpenAI-style thread, as the Messages API takes them:
     * - `system` turns at the head of the thread are the instructions (joined to `$system`); later `system` turns
     *   (notes the features add mid-conversation) are listed after them as notes;
     * - extra keys the threads carry (id, metaData) and turns with no text are dropped;
     * - image parts ({type: image_url, image_url: {url}}) become image blocks — a URL, or a data: URL as base64;
     * - turns by the same speaker in a row are joined, the thread starts with the user, and it ends with the user
     *   (Claude answers the last user turn; it does not continue an assistant one).
     *
     * @param  array<int, array<string, mixed>>  $thread
     * @return array{0: string, 1: array<int, array{role: string, content: mixed}>}
     */
    public static function conversation(string $system, array $thread): array
    {
        $head = trim($system) === '' ? [] : [trim($system)];
        $notes = [];
        $turns = [];

        foreach ($thread as $turn) {
            $role = (string) ($turn['role'] ?? '');
            $content = $turn['content'] ?? null;

            if ($role === 'system') {
                $note = is_string($content) ? trim($content) : '';
                if ($note !== '') {
                    if ($turns === []) {
                        $head[] = $note;
                    } else {
                        $notes[] = $note;
                    }
                }

                continue;
            }
            if ($role !== 'user' && $role !== 'assistant') {
                continue;
            }

            $blocks = self::blocks($content);
            if ($blocks === []) {
                continue;
            }

            $last = array_key_last($turns);
            if ($last !== null && $turns[$last]['role'] === $role) {
                $turns[$last]['content'] = [...$turns[$last]['content'], ...$blocks];
            } else {
                $turns[] = ['role' => $role, 'content' => $blocks];
            }
        }

        if ($turns === [] || $turns[0]['role'] !== 'user') {
            array_unshift($turns, ['role' => 'user', 'content' => [['type' => 'text', 'text' => '(The conversation so far follows.)']]]);
        }
        if ($turns[array_key_last($turns)]['role'] !== 'user') {
            $turns[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => '(Please reply to the conversation above.)']]];
        }

        $system = implode("\n\n", $head);
        if ($notes !== []) {
            $system .= "\n\nNOTES ON THIS CONVERSATION:\n- ".implode("\n- ", $notes);
        }

        return [$system, $turns];
    }

    /**
     * A JSON schema as structured outputs accept it: every object closed (`additionalProperties: false`), a type
     * list (["integer", "null"]) as anyOf, a text enum open to "", and the constraints the API does not take
     * (minimum, maxLength, minItems...) left out — the features check those themselves.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function schema(array $schema): array
    {
        foreach (['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems', 'default', 'examples'] as $unsupported) {
            unset($schema[$unsupported]);
        }

        if (isset($schema['type']) && is_array($schema['type'])) {
            $types = $schema['type'];
            unset($schema['type']);
            $variants = array_map(function (string $type) use ($schema) {
                $variant = ['type' => $type];
                if ($type === 'array' && isset($schema['items'])) {
                    $variant['items'] = $schema['items'];
                }
                if ($type === 'object' && isset($schema['properties'])) {
                    $variant['properties'] = $schema['properties'];
                    $variant['required'] = $schema['required'] ?? [];
                }
                if ($type !== 'null' && isset($schema['enum'])) {
                    $variant['enum'] = array_values(array_filter($schema['enum'], fn ($v) => $v !== null));
                }

                return self::schema($variant);
            }, $types);
            $kept = array_intersect_key($schema, array_flip(['description', 'title']));

            return $kept + ['anyOf' => $variants];
        }

        // A text enum also takes "": the prompts say "return an empty string if not mentioned", which the function
        // calls these schemas were written for allowed (they did not enforce the enum); structured outputs do.
        if (($schema['type'] ?? null) === 'string' && isset($schema['enum']) && is_array($schema['enum']) && ! in_array('', $schema['enum'], true)) {
            $schema['enum'][] = '';
        }

        if (($schema['type'] ?? null) === 'object' || isset($schema['properties'])) {
            $schema['type'] = 'object';
            $schema['properties'] = array_map(
                fn ($property) => is_array($property) ? self::schema($property) : $property,
                (array) ($schema['properties'] ?? []),
            );
            if ($schema['properties'] === []) {
                $schema['properties'] = new \stdClass;
            }
            $schema['additionalProperties'] = false;
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::schema($schema['items']);
        }
        foreach (['anyOf', 'allOf', 'oneOf'] as $combinator) {
            if (isset($schema[$combinator]) && is_array($schema[$combinator])) {
                $schema[$combinator] = array_map(fn ($s) => is_array($s) ? self::schema($s) : $s, $schema[$combinator]);
            }
        }
        if (isset($schema['oneOf'])) {
            $schema['anyOf'] = $schema['oneOf'];
            unset($schema['oneOf']);
        }

        return $schema;
    }

    /** @return array<int, array<string, mixed>> */
    private static function blocks(mixed $content): array
    {
        if (is_string($content)) {
            return trim($content) === '' ? [] : [['type' => 'text', 'text' => $content]];
        }
        if (! is_array($content)) {
            return [];
        }

        $blocks = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $part = ['type' => 'text', 'text' => $part];
            }
            $type = $part['type'] ?? null;

            if ($type === 'text' && trim((string) ($part['text'] ?? '')) !== '') {
                $blocks[] = ['type' => 'text', 'text' => (string) $part['text']];
            } elseif ($type === 'image_url' || $type === 'image') {
                $url = (string) ($part['image_url']['url'] ?? $part['url'] ?? '');
                if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $url, $m)) {
                    $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => strtolower($m[1]), 'data' => $m[2]]];
                } elseif ($url !== '') {
                    $blocks[] = ['type' => 'image', 'source' => ['type' => 'url', 'url' => $url]];
                }
            }
        }

        return $blocks;
    }

    /** @param  array<string, mixed>  $params */
    private function send(array $params, ?float $timeout): Message
    {
        $params['model'] ??= $this->model();
        if ($timeout !== null) {
            $params['requestOptions'] = ['transporter' => self::http($timeout)];
        }

        return $this->client()->messages->create(...$params);
    }

    private function reply(Message $message, bool $structured): ClaudeReply
    {
        $text = self::textOf($message);
        $data = null;

        if ($structured && $message->stopReason !== 'refusal' && $message->stopReason !== 'max_tokens') {
            $decoded = json_decode(trim($text), true);
            $data = is_array($decoded) ? $decoded : null;
        }

        return new ClaudeReply(
            text: $text,
            data: $data,
            model: (string) $message->model,
            stopReason: $message->stopReason,
            inputTokens: $message->usage->inputTokens ?? null,
            outputTokens: $message->usage->outputTokens ?? null,
        );
    }

    private function client(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $key = trim((string) config('services.anthropic.key'));
        if ($key === '') {
            throw new RuntimeException('ANTHROPIC_API_KEY is not set.');
        }

        return $this->client = new Client(apiKey: $key, requestOptions: [
            'maxRetries' => 2,
            'transporter' => self::http(self::TIMEOUT),
        ]);
    }

    private static function http(float $timeout): Http
    {
        return new Http(['timeout' => $timeout, 'connect_timeout' => 5]);
    }
}
