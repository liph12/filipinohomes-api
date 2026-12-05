<?php

namespace App\Services\Events;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpOutput;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The questions an event's sign-up form asks after name, email and mobile number, and what a valid answer to each is.
 * One place for both, so the dashboard's editor, Claude's tools and the public form's server side agree.
 *
 * A question is `{key, label, type, required, options?}`. The KEY is the server's: a new question gets one made from its
 * label, never the client's, and it is what answers are stored under, so it never changes when a question is renamed and
 * is never given to another question, not even one that was removed (a retired question keeps its key, and its
 * answers stay readable under its own definition). Types: text, textarea, email, tel, number, date, select, checkbox.
 *
 * clean() takes the list the editor or Claude sends as the whole list the form should have afterwards, and says what
 * that means: the questions to keep (existing ones by key, or, when a client does not know the keys, by their name), the new
 * ones with their keys, and the removed ones that people already answered, moved to the retired list. Every problem is
 * collected and thrown at once, keyed `registration_fields.N.label` (and `.type`, `.options`), so the editor can mark each
 * row and Claude can fix everything in one go. Running it again on its own result changes nothing.
 */
final class RegistrationFields
{
    public const TYPES = ['text', 'textarea', 'email', 'tel', 'number', 'date', 'select', 'checkbox'];

    /** What each type is called to a person. */
    public const TYPE_NAMES = [
        'text' => 'short text',
        'textarea' => 'long text',
        'email' => 'email',
        'tel' => 'phone number',
        'number' => 'number',
        'date' => 'date',
        'select' => 'dropdown',
        'checkbox' => 'yes/no',
    ];

    public const MAX_FIELDS = 20;

    public const MAX_OPTIONS = 30;

    public const MAX_LABEL = 80;

    public const MAX_OPTION = 80;

    public const MAX_ANSWER = 500;

    public const MAX_LONG_ANSWER = 2000;

    private const MAX_KEY = 40;

    /** The sign-up's own fields: a question may not take one of these as its key. */
    private const RESERVED_KEYS = ['name', 'email', 'phone', 'days', 'invited_by', 'address', 'notes'];

    /**
     * The list a form should have afterwards.
     *
     * @param  mixed  $incoming  what was sent: a list of questions (null or empty for none)
     * @param  array<int, mixed>  $current  the event's questions now
     * @param  array<int, mixed>  $retired  the questions removed earlier whose answers are kept
     * @param  array<string, int>  $answerCounts  for each key, how many sign-ups answered it
     * @return array{fields: list<array<string, mixed>>, retired: list<array<string, mixed>>}
     *
     * @throws ValidationException every problem at once
     */
    public static function clean(mixed $incoming, array $current, array $retired, array $answerCounts = []): array
    {
        $incoming ??= [];

        if (! is_array($incoming) || ! array_is_list($incoming)) {
            throw ValidationException::withMessages(['registration_fields' => 'Send the sign-up questions as a list.']);
        }

        if (count($incoming) > self::MAX_FIELDS) {
            throw ValidationException::withMessages(['registration_fields' => 'An event can have at most '.self::MAX_FIELDS.' extra sign-up questions.']);
        }

        $now = self::stored($current);
        $before = array_column($now, null, 'key');
        $retiredNow = self::stored($retired);

        $problems = [];
        $rows = [];

        foreach ($incoming as $index => $row) {
            $read = self::read($row, (int) $index);

            foreach ($read['problems'] as $field => $message) {
                $problems["registration_fields.{$index}.{$field}"][] = $message;
            }

            $rows[$index] = $read['field'] + ['claimed' => null];
            $given = is_array($row) && is_string($row['key'] ?? null) ? trim($row['key']) : '';

            if ($given !== '' && isset($before[$given])) {
                $rows[$index]['claimed'] = $given;
            }
        }

        // An existing question is named once: a key sent twice is a mistake, not two questions.
        $claimedBy = [];
        foreach ($rows as $index => $row) {
            if ($row['claimed'] === null) {
                continue;
            }

            if (isset($claimedBy[$row['claimed']])) {
                $problems["registration_fields.{$index}.key"][] = 'Question '.($index + 1).' repeats the question that is number '.($claimedBy[$row['claimed']] + 1).'.';
                $rows[$index]['claimed'] = null;

                continue;
            }

            $claimedBy[$row['claimed']] = $index;
        }

        // A client that does not know the keys (Claude is shown them, but a list may be written from memory) sends the
        // question again by its name: that is the same question, with its answers, not a new one.
        $byName = [];
        foreach ($now as $field) {
            if (! isset($claimedBy[$field['key']])) {
                $byName[self::fold($field['label'])] = $field['key'];
            }
        }

        foreach ($rows as $index => $row) {
            $name = self::fold($row['label']);

            if ($row['claimed'] === null && $name !== '' && isset($byName[$name])) {
                $rows[$index]['claimed'] = $byName[$name];
                unset($byName[$name]);
            }
        }

        // No two questions with the same name: the sign-ups table and the export would have two columns that look alike.
        $seen = [];
        foreach ($rows as $index => $row) {
            $name = self::fold($row['label']);

            if ($name === '') {
                continue;
            }

            if (isset($seen[$name])) {
                $problems["registration_fields.{$index}.label"][] = 'Question '.($index + 1).' has the same name as question '.($seen[$name] + 1).'. Give each question its own name.';

                continue;
            }

            $seen[$name] = $index;
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        // Keys for the new ones: from the label, and never one that any question, removed ones too, has had.
        // (PHP makes an int of an array key that is only digits, so the keys are cast back before they are compared as strings.)
        $taken = array_merge(self::RESERVED_KEYS, array_map('strval', array_keys($before)), array_column($retiredNow, 'key'));
        $fields = [];

        foreach ($rows as $row) {
            $key = $row['claimed'] ?? self::mint($row['label'], $taken);
            $taken[] = $key;
            unset($row['claimed']);
            $fields[] = ['key' => $key] + $row;
        }

        // A removed question that people answered is retired, so the answers keep a name; one nobody answered is simply gone.
        $kept = array_column($fields, 'key');
        $retiredOut = $retiredNow;

        foreach ($now as $field) {
            if (! in_array($field['key'], $kept, true) && (int) ($answerCounts[$field['key']] ?? 0) > 0) {
                $retiredOut[] = $field;
            }
        }

        return ['fields' => $fields, 'retired' => $retiredOut];
    }

    /**
     * What a sign-up's answers are, from what the form sent: for each of the event's questions the answer in the form
     * it is stored in (a text, a number, or true for a ticked box), a question nobody answered left out, and anything
     * that is not one of the event's questions dropped.
     *
     * @param  array<int, mixed>  $fields  the event's questions
     * @return array<string, string|int|float|true>
     *
     * @throws ValidationException every answer that is missing or not valid, keyed `answers.<key>`
     */
    public static function validateAnswers(array $fields, mixed $raw): array
    {
        $given = is_array($raw) && ! array_is_list($raw) ? $raw : [];
        $answers = [];
        $problems = [];

        foreach (self::stored($fields) as $field) {
            [$value, $problem] = self::answer($field, $given[$field['key']] ?? null);

            if ($problem !== null) {
                $problems['answers.'.$field['key']][] = $problem;
            } elseif ($value !== null) {
                $answers[$field['key']] = $value;
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return $answers;
    }

    /**
     * A question in words, as the confirm page and the answers to Claude say it: "Company (short text, required)",
     * "T-shirt size (dropdown: S, M, L)".
     *
     * @param  array<string, mixed>  $field
     */
    public static function describe(array $field): string
    {
        $type = self::TYPE_NAMES[$field['type'] ?? 'text'] ?? 'short text';
        $parts = [$type.(($field['options'] ?? []) !== [] ? ': '.implode(', ', $field['options']) : '')];

        if (! empty($field['required'])) {
            $parts[] = 'required';
        }

        return $field['label'].' ('.implode(', ', $parts).')';
    }

    /**
     * Stored questions read safely: whatever a column holds, a list of well-formed questions.
     *
     * @return list<array{key: string, label: string, type: string, required: bool, options?: list<string>}>
     */
    public static function stored(mixed $raw): array
    {
        $list = [];

        foreach (is_array($raw) ? $raw : [] as $row) {
            if (! is_array($row) || ! is_string($row['key'] ?? null) || ! is_string($row['label'] ?? null)) {
                continue;
            }

            $type = in_array($row['type'] ?? null, self::TYPES, true) ? $row['type'] : 'text';
            $field = ['key' => $row['key'], 'label' => $row['label'], 'type' => $type, 'required' => (bool) ($row['required'] ?? false)];

            if ($type === 'select') {
                $field['options'] = array_values(array_filter(array_map('strval', array_filter((array) ($row['options'] ?? []), 'is_scalar')), fn (string $option): bool => $option !== ''));
            }

            $list[] = $field;
        }

        return $list;
    }

    /**
     * One row of what was sent, as a question without its key, and what is wrong with it.
     *
     * @return array{field: array<string, mixed>, problems: array<string, string>}
     */
    private static function read(mixed $row, int $index): array
    {
        $number = $index + 1;
        $problems = [];

        if (! is_array($row)) {
            return ['field' => ['label' => '', 'type' => 'text', 'required' => false], 'problems' => ['label' => "Question {$number} needs a name and a type."]];
        }

        $label = self::line($row['label'] ?? null);

        if ($label === '') {
            $problems['label'] = "Question {$number} needs a name.";
        } elseif (mb_strlen($label) > self::MAX_LABEL) {
            $problems['label'] = "Question {$number}'s name is longer than ".self::MAX_LABEL.' characters.';
        }

        $type = is_string($row['type'] ?? null) ? strtolower(trim($row['type'])) : '';

        if (! in_array($type, self::TYPES, true)) {
            $problems['type'] = "Question {$number} needs a type: ".implode(', ', self::TYPES).'.';
            $type = 'text';
        }

        $field = ['label' => $label, 'type' => $type, 'required' => filter_var($row['required'] ?? false, FILTER_VALIDATE_BOOLEAN)];

        if ($type === 'select') {
            [$options, $problem] = self::options($row['options'] ?? null, $number);

            if ($problem !== null) {
                $problems['options'] = $problem;
            }

            $field['options'] = $options;
        }

        return ['field' => $field, 'problems' => $problems];
    }

    /** @return array{0: list<string>, 1: string|null} the choices of a dropdown and what is wrong with them */
    private static function options(mixed $raw, int $number): array
    {
        if (! is_array($raw)) {
            return [[], "Question {$number} is a dropdown and needs its choices, as a list."];
        }

        $options = [];
        $seen = [];

        foreach ($raw as $option) {
            $text = is_scalar($option) ? self::line($option) : '';

            if ($text === '' || isset($seen[self::fold($text)])) {
                continue;
            }

            if (mb_strlen($text) > self::MAX_OPTION) {
                return [[], "A choice of question {$number} is longer than ".self::MAX_OPTION.' characters.'];
            }

            $seen[self::fold($text)] = true;
            $options[] = $text;
        }

        if ($options === []) {
            return [[], "Question {$number} is a dropdown and needs at least one choice."];
        }

        if (count($options) > self::MAX_OPTIONS) {
            return [[], "Question {$number} has more than ".self::MAX_OPTIONS.' choices.'];
        }

        return [$options, null];
    }

    /**
     * A key made from a label that nothing in $taken has.
     *
     * @param  list<string>  $taken
     */
    private static function mint(string $label, array $taken): string
    {
        $base = substr(Str::slug($label, '_'), 0, self::MAX_KEY);
        $base = $base === '' ? 'question' : $base;
        $key = $base;
        $n = 2;

        while (in_array($key, $taken, true)) {
            $suffix = '_'.$n++;
            $key = substr($base, 0, self::MAX_KEY - strlen($suffix)).$suffix;
        }

        return $key;
    }

    /**
     * One answer: what is stored (null for none) and what is wrong with it.
     *
     * @param  array<string, mixed>  $field
     * @return array{0: string|int|float|true|null, 1: string|null}
     */
    private static function answer(array $field, mixed $value): array
    {
        $label = $field['label'];
        $type = $field['type'];

        if ($type === 'checkbox') {
            if (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true) {
                return [true, null];
            }

            return [null, $field['required'] ? "Please tick “{$label}”." : null];
        }

        // Nothing but a text or a number answers a question that is not a box: a list or a true is a mistake, a false is no answer.
        if ($value !== null && $value !== false && (! is_scalar($value) || is_bool($value))) {
            return [null, "Please check your answer to “{$label}”."];
        }

        $text = $type === 'textarea' ? self::block($value) : self::line($value);

        if ($text === '' || $value === false) {
            return [null, $field['required'] ? "Please answer “{$label}”." : null];
        }

        return match ($type) {
            'email' => preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', $text) === 1 && mb_strlen($text) <= 191 ? [$text, null] : [null, "Enter a valid email address for “{$label}”."],
            'tel' => preg_match_all('/\d/', $text) >= 5 && mb_strlen($text) <= 32 ? [$text, null] : [null, "Enter a valid phone number for “{$label}”."],
            'number' => self::number($text) !== null ? [self::number($text), null] : [null, "Enter a number for “{$label}”."],
            'date' => self::date($text) !== null ? [self::date($text), null] : [null, "Enter a valid date for “{$label}”."],
            'select' => in_array($text, $field['options'] ?? [], true) ? [$text, null] : [null, "Choose one of the options for “{$label}”."],
            'textarea' => [mb_substr($text, 0, self::MAX_LONG_ANSWER), null],
            default => [mb_substr($text, 0, self::MAX_ANSWER), null],
        };
    }

    /** A finite number from a text, as an int when it is a whole one. */
    private static function number(string $text): int|float|null
    {
        if (! is_numeric($text)) {
            return null;
        }

        $number = (float) $text;

        if (! is_finite($number) || abs($number) > 1e15) {
            return null;
        }

        return $number == floor($number) ? (int) $number : $number;
    }

    /** A real calendar date written YYYY-MM-DD, as that text. */
    private static function date(string $text): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text ? $text : null;
    }

    /** A text to compare names by: no case, one space. */
    private static function fold(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** One line of someone's text: nothing invisible, no markup, one space between words. */
    private static function line(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::withoutMarkup(self::visible($value))));
    }

    /** A longer text: the same, but its line breaks stay (at most one blank line in a row). */
    private static function block(mixed $value): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", self::withoutMarkup(self::visible($value)));
        $text = (string) preg_replace(['/[^\S\n]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text);

        return trim($text);
    }

    /** The text with the characters that show nothing taken out, and every kind of control character but the line break. */
    private static function visible(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/'.McpOutput::INVISIBLE.'+/u', '', $text);

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    }

    /**
     * Comments and real tags taken out and nothing else, so "Kids <5 yrs" stays as it is: the input filter of the
     * dashboard strips from any "<" on, and a call from Claude does not pass it at all. ClientText's rule, which also
     * takes out a tag that only becomes whole once another is gone (`<scr<b>ipt>`).
     */
    private static function withoutMarkup(string $text): string
    {
        return ClientText::withoutMarkup($text);
    }
}
