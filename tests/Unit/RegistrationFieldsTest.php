<?php

namespace Tests\Unit;

use App\Services\Events\RegistrationFields;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The sign-up form's own questions: how a list sent by the editor or by Claude becomes the form's list (keys the server
 * makes and never reuses, a removed question that has answers retired), and what a valid answer to each kind is.
 */
class RegistrationFieldsTest extends TestCase
{
    /** @return array<string, list<string>> the errors of a call that is refused */
    private function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('it was not refused');
    }

    // ── The list ────────────────────────────────────────────────────────────

    public function test_a_new_question_gets_a_key_made_from_its_name_and_the_client_does_not_choose_it(): void
    {
        $made = RegistrationFields::clean([
            ['label' => 'Company', 'type' => 'text', 'required' => true],
            ['label' => 'T-shirt size', 'type' => 'select', 'options' => ['S', 'M', 'L'], 'key' => 'my_own_key'],
            ['label' => 'Bringing a guest?', 'type' => 'checkbox'],
        ], [], [], []);

        $this->assertSame([
            ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true],
            ['key' => 't_shirt_size', 'label' => 'T-shirt size', 'type' => 'select', 'required' => false, 'options' => ['S', 'M', 'L']],
            ['key' => 'bringing_a_guest', 'label' => 'Bringing a guest?', 'type' => 'checkbox', 'required' => false],
        ], $made['fields']);
        $this->assertSame([], $made['retired']);
    }

    public function test_keys_are_unique_and_never_one_of_the_sign_ups_own_fields(): void
    {
        $made = RegistrationFields::clean([
            ['label' => 'Email', 'type' => 'email'],
            ['label' => 'Phone', 'type' => 'tel'],
            ['label' => 'Days', 'type' => 'text'],
            ['label' => 'Invited by', 'type' => 'text'],
            ['label' => 'Address', 'type' => 'text'],
            ['label' => 'Notes', 'type' => 'text'],
            ['label' => 'Name', 'type' => 'text'],
            ['label' => 'Company!', 'type' => 'text'],
            ['label' => 'Company?', 'type' => 'text'],
            ['label' => '!!!', 'type' => 'text'],
        ], [], [], []);

        $this->assertSame(['email_2', 'phone_2', 'days_2', 'invited_by_2', 'address_2', 'notes_2', 'name_2', 'company', 'company_2', 'question'], array_column($made['fields'], 'key'));
    }

    public function test_a_question_keeps_its_key_when_it_is_renamed_and_its_type_may_change(): void
    {
        $first = RegistrationFields::clean([['label' => 'Company', 'type' => 'text']], [], [], []);
        $again = RegistrationFields::clean([['key' => 'company', 'label' => 'Employer', 'type' => 'textarea', 'required' => true]], $first['fields'], [], []);

        $this->assertSame([['key' => 'company', 'label' => 'Employer', 'type' => 'textarea', 'required' => true]], $again['fields']);
        $this->assertSame([], $again['retired']);
    }

    public function test_a_question_sent_again_by_its_name_is_the_same_question_and_keeps_its_answers(): void
    {
        $now = RegistrationFields::clean([['label' => 'Company', 'type' => 'text'], ['label' => 'Shirt', 'type' => 'select', 'options' => ['S']]], [], [], [])['fields'];

        // A list written from memory: no keys, one name in other capitals, a new one in the middle, the second one dropped.
        $next = RegistrationFields::clean([['label' => 'COMPANY', 'type' => 'text'], ['label' => 'Diet', 'type' => 'text']], $now, [], ['company' => 4, 'shirt' => 2]);

        $this->assertSame(['company', 'diet'], array_column($next['fields'], 'key'));
        $this->assertSame('COMPANY', $next['fields'][0]['label']);
        $this->assertSame(['shirt'], array_column($next['retired'], 'key'), 'its answers are not lost');
    }

    public function test_a_removed_question_with_answers_is_retired_and_one_nobody_answered_is_gone(): void
    {
        $now = RegistrationFields::clean([
            ['label' => 'Company', 'type' => 'text'],
            ['label' => 'Shirt', 'type' => 'select', 'options' => ['S', 'M']],
            ['label' => 'Diet', 'type' => 'text'],
        ], [], [], [])['fields'];

        $next = RegistrationFields::clean([['key' => 'company', 'label' => 'Company', 'type' => 'text']], $now, [], ['shirt' => 3]);

        $this->assertSame(['company'], array_column($next['fields'], 'key'));
        $this->assertSame([['key' => 'shirt', 'label' => 'Shirt', 'type' => 'select', 'required' => false, 'options' => ['S', 'M']]], $next['retired'], 'kept with its definition so its answers have a name');

        // None at all removes all of them (null or an empty list), and the ones already retired stay.
        $none = RegistrationFields::clean(null, $next['fields'], $next['retired'], ['company' => 1]);
        $this->assertSame([], $none['fields']);
        $this->assertSame(['shirt', 'company'], array_column($none['retired'], 'key'));
    }

    public function test_a_key_is_never_given_to_another_question_not_even_a_removed_one(): void
    {
        $now = RegistrationFields::clean([['label' => 'Company', 'type' => 'text']], [], [], [])['fields'];
        $retired = RegistrationFields::clean([], $now, [], ['company' => 2]);

        // A new question with the same name later: it is a new question, so it has a new key.
        $back = RegistrationFields::clean([['label' => 'Company', 'type' => 'text']], $retired['fields'], $retired['retired'], []);
        $this->assertSame(['company_2'], array_column($back['fields'], 'key'));
        $this->assertSame(['company'], array_column($back['retired'], 'key'));

        // And naming the retired key does not bring it back.
        $named = RegistrationFields::clean([['key' => 'company', 'label' => 'Company', 'type' => 'text']], $retired['fields'], $retired['retired'], []);
        $this->assertSame(['company_2'], array_column($named['fields'], 'key'));

        // Nor does a removed one, in the same save that adds a question of that name.
        $same = RegistrationFields::clean([['label' => 'Company', 'type' => 'text']], $now, [], []);
        $this->assertSame(['company'], array_column($same['fields'], 'key'), 'the same question, by its name');
    }

    public function test_running_it_again_on_its_own_result_changes_nothing(): void
    {
        $input = [
            ['label' => 'Company', 'type' => 'text', 'required' => true],
            ['label' => 'Shirt', 'type' => 'select', 'options' => ['S', 's', 'M']],
            ['label' => 'Email', 'type' => 'email'],
        ];
        $first = RegistrationFields::clean($input, [], [], []);
        $second = RegistrationFields::clean($first['fields'], $first['fields'], $first['retired'], ['company' => 1]);

        $this->assertSame($first, $second);
        $this->assertSame(['S', 'M'], $first['fields'][1]['options'], 'a choice repeated in other capitals is one choice');
    }

    public function test_every_problem_is_told_at_once_by_the_row_it_is_on(): void
    {
        $errors = $this->refused(fn () => RegistrationFields::clean([
            ['label' => '', 'type' => 'text'],
            ['label' => 'Shirt', 'type' => 'select'],
            ['label' => 'Size', 'type' => 'select', 'options' => ['', '  ']],
            ['label' => 'Age', 'type' => 'slider'],
            ['label' => str_repeat('x', 81), 'type' => 'text'],
            ['label' => 'Wide', 'type' => 'select', 'options' => [str_repeat('c', 81)]],
            'not a question',
            ['label' => 'shirt', 'type' => 'text'],
        ], [], [], []));

        $this->assertSame([
            'registration_fields.0.label', 'registration_fields.1.options', 'registration_fields.2.options', 'registration_fields.3.type',
            'registration_fields.4.label', 'registration_fields.5.options', 'registration_fields.6.label', 'registration_fields.7.label',
        ], array_keys($errors));
        $this->assertSame('Question 1 needs a name.', $errors['registration_fields.0.label'][0]);
        $this->assertStringContainsString('needs its choices', $errors['registration_fields.1.options'][0]);
        $this->assertStringContainsString('at least one choice', $errors['registration_fields.2.options'][0]);
        $this->assertStringContainsString('same name as question 2', $errors['registration_fields.7.label'][0]);
    }

    public function test_the_limits_are_twenty_questions_and_thirty_choices(): void
    {
        $twentyOne = array_map(fn (int $n): array => ['label' => "Q{$n}", 'type' => 'text'], range(1, 21));
        $this->assertArrayHasKey('registration_fields', $this->refused(fn () => RegistrationFields::clean($twentyOne, [], [], [])));
        $this->assertCount(20, RegistrationFields::clean(array_slice($twentyOne, 0, 20), [], [], [])['fields']);

        $many = array_map(fn (int $n): string => "Choice {$n}", range(1, 31));
        $this->assertStringContainsString('more than 30 choices', $this->refused(fn () => RegistrationFields::clean([['label' => 'Pick', 'type' => 'select', 'options' => $many]], [], [], []))['registration_fields.0.options'][0]);
        $this->assertCount(30, RegistrationFields::clean([['label' => 'Pick', 'type' => 'select', 'options' => array_slice($many, 0, 30)]], [], [], [])['fields'][0]['options']);
    }

    public function test_a_key_sent_for_two_questions_is_refused_and_a_list_that_is_not_a_list_is_too(): void
    {
        $now = RegistrationFields::clean([['label' => 'Company', 'type' => 'text']], [], [], [])['fields'];

        $errors = $this->refused(fn () => RegistrationFields::clean([
            ['key' => 'company', 'label' => 'Company', 'type' => 'text'],
            ['key' => 'company', 'label' => 'Other', 'type' => 'text'],
        ], $now, [], []));
        $this->assertSame(['registration_fields.1.key'], array_keys($errors));

        $this->assertArrayHasKey('registration_fields', $this->refused(fn () => RegistrationFields::clean(['a' => ['label' => 'X', 'type' => 'text']], [], [], [])));
        $this->assertArrayHasKey('registration_fields', $this->refused(fn () => RegistrationFields::clean('company', [], [], [])));
    }

    public function test_markup_is_stripped_from_names_and_choices_but_a_less_than_sign_stays(): void
    {
        $made = RegistrationFields::clean([
            ['label' => "  <b>Kids</b> <5 yrs?\u{200B} ", 'type' => 'select', 'options' => ['<i>Yes</i>', '<script>alert(1)</script>No', 'Under <3']],
        ], [], [], [])['fields'][0];

        $this->assertSame('Kids <5 yrs?', $made['label']);
        $this->assertSame(['Yes', 'alert(1)No', 'Under <3'], $made['options']);
        $this->assertSame('kids_5_yrs', $made['key']);
    }

    public function test_stored_questions_are_read_safely_and_described_in_words(): void
    {
        $this->assertSame([], RegistrationFields::stored(null));
        $this->assertSame([], RegistrationFields::stored(['junk', ['label' => 'No key'], ['key' => 7, 'label' => 'x']]));

        $fields = RegistrationFields::stored([
            ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true],
            ['key' => 'shirt', 'label' => 'T-shirt size', 'type' => 'select', 'options' => ['S', 'M', 'L']],
            ['key' => 'odd', 'label' => 'Odd', 'type' => 'unknown'],
        ]);

        $this->assertSame('Company (short text, required)', RegistrationFields::describe($fields[0]));
        $this->assertSame('T-shirt size (dropdown: S, M, L)', RegistrationFields::describe($fields[1]));
        $this->assertSame('text', $fields[2]['type'], 'a type this code does not know is read as short text');
    }

    // ── Answers ─────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function form(): array
    {
        return RegistrationFields::clean([
            ['label' => 'Company', 'type' => 'text', 'required' => true],
            ['label' => 'Story', 'type' => 'textarea'],
            ['label' => 'Work email', 'type' => 'email'],
            ['label' => 'Landline', 'type' => 'tel'],
            ['label' => 'Guests', 'type' => 'number'],
            ['label' => 'Birthday', 'type' => 'date'],
            ['label' => 'Shirt', 'type' => 'select', 'options' => ['S', 'M']],
            ['label' => 'Agree', 'type' => 'checkbox', 'required' => true],
        ], [], [], [])['fields'];
    }

    public function test_valid_answers_are_stored_by_key_in_their_own_form_and_unknown_keys_are_dropped(): void
    {
        $answers = RegistrationFields::validateAnswers($this->form(), [
            'company' => '  Filipino   Homes ',
            'story' => "Line one\r\n\r\n\r\n\r\nLine two",
            'work_email' => 'ana@example.com',
            'landline' => '(032) 123 4567',
            'guests' => '3',
            'birthday' => '1990-02-28',
            'shirt' => 'M',
            'agree' => true,
            'injected' => 'x',
            'name' => 'Not allowed',
        ]);

        $this->assertSame([
            'company' => 'Filipino Homes',
            'story' => "Line one\n\nLine two",
            'work_email' => 'ana@example.com',
            'landline' => '(032) 123 4567',
            'guests' => 3,
            'birthday' => '1990-02-28',
            'shirt' => 'M',
            'agree' => true,
        ], $answers);
    }

    public function test_a_question_nobody_answered_is_left_out_and_a_box_not_ticked_is_not_stored(): void
    {
        $fields = RegistrationFields::clean([
            ['label' => 'Company', 'type' => 'text'],
            ['label' => 'Agree', 'type' => 'checkbox'],
        ], [], [], [])['fields'];

        $this->assertSame([], RegistrationFields::validateAnswers($fields, null));
        $this->assertSame([], RegistrationFields::validateAnswers($fields, ['company' => '  ', 'agree' => false]));
        $this->assertSame([], RegistrationFields::validateAnswers($fields, ['company' => null, 'agree' => 'no']));
        $this->assertSame(['agree' => true], RegistrationFields::validateAnswers($fields, ['agree' => 'true']));
        $this->assertSame([], RegistrationFields::validateAnswers([], ['anything' => 'x']));
    }

    public function test_a_required_question_must_be_answered_and_the_error_is_under_its_key(): void
    {
        $errors = $this->refused(fn () => RegistrationFields::validateAnswers($this->form(), ['company' => ' ', 'agree' => false]));

        $this->assertSame(['answers.company', 'answers.agree'], array_keys($errors));
        $this->assertSame('Please answer “Company”.', $errors['answers.company'][0]);
        $this->assertSame('Please tick “Agree”.', $errors['answers.agree'][0]);
    }

    public function test_each_kind_refuses_what_is_not_a_valid_answer(): void
    {
        $errors = $this->refused(fn () => RegistrationFields::validateAnswers($this->form(), [
            'company' => 'Acme', 'agree' => true,
            'work_email' => 'not an email',
            'landline' => '12',
            'guests' => 'many',
            'birthday' => '1990-02-30',
            'shirt' => 'XL',
        ]));

        $this->assertSame(['answers.work_email', 'answers.landline', 'answers.guests', 'answers.birthday', 'answers.shirt'], array_keys($errors));
        $this->assertSame('Choose one of the options for “Shirt”.', $errors['answers.shirt'][0]);

        foreach (['1e999', 'NaN', 'INF', '0x1A', '1,000', '99999999999999999999', true] as $bad) {
            $this->assertArrayHasKey('answers.guests', $this->refused(fn () => RegistrationFields::validateAnswers($this->form(), ['company' => 'A', 'agree' => true, 'guests' => $bad])), (string) $bad);
        }

        foreach (['2026-13-01', '12/25/2026', '2026-1-5', 'tomorrow'] as $bad) {
            $this->assertArrayHasKey('answers.birthday', $this->refused(fn () => RegistrationFields::validateAnswers($this->form(), ['company' => 'A', 'agree' => true, 'birthday' => $bad])), $bad);
        }

        // An answer that is a list or a box of values is not an answer.
        $this->assertArrayHasKey('answers.company', $this->refused(fn () => RegistrationFields::validateAnswers($this->form(), ['company' => ['a'], 'agree' => true])));
    }

    public function test_numbers_are_finite_and_whole_ones_are_whole(): void
    {
        $fields = RegistrationFields::clean([['label' => 'Guests', 'type' => 'number']], [], [], [])['fields'];

        $this->assertSame(['guests' => 3], RegistrationFields::validateAnswers($fields, ['guests' => '3']));
        $this->assertSame(['guests' => 3], RegistrationFields::validateAnswers($fields, ['guests' => 3.0]));
        $this->assertSame(['guests' => 2.5], RegistrationFields::validateAnswers($fields, ['guests' => ' 2.5 ']));
        $this->assertSame(['guests' => -4], RegistrationFields::validateAnswers($fields, ['guests' => '-4']));
        $this->assertSame(['guests' => 0], RegistrationFields::validateAnswers($fields, ['guests' => 0]));
    }

    public function test_answers_are_cut_to_five_hundred_characters_and_two_thousand_for_a_long_text(): void
    {
        $fields = RegistrationFields::clean([['label' => 'Short', 'type' => 'text'], ['label' => 'Long', 'type' => 'textarea']], [], [], [])['fields'];
        $answers = RegistrationFields::validateAnswers($fields, ['short' => str_repeat('é', 600), 'long' => str_repeat('a', 2500)]);

        $this->assertSame(500, mb_strlen($answers['short']));
        $this->assertSame(2000, mb_strlen($answers['long']));
    }

    public function test_markup_in_an_answer_is_stripped_but_its_words_stay(): void
    {
        $fields = RegistrationFields::clean([['label' => 'Note', 'type' => 'text']], [], [], [])['fields'];

        $this->assertSame(['note' => 'Hi budget <5M'], RegistrationFields::validateAnswers($fields, ['note' => '<b>Hi</b> budget <5M']));
    }

    public function test_a_retired_question_is_not_asked_and_its_answer_is_dropped_from_new_sign_ups(): void
    {
        $now = RegistrationFields::clean([['label' => 'Company', 'type' => 'text'], ['label' => 'Shirt', 'type' => 'text']], [], [], [])['fields'];
        $next = RegistrationFields::clean([['key' => 'company', 'label' => 'Company', 'type' => 'text']], $now, [], ['shirt' => 1]);

        $this->assertSame(['company' => 'Acme'], RegistrationFields::validateAnswers($next['fields'], ['company' => 'Acme', 'shirt' => 'M']));
    }

    public function test_a_tag_that_only_appears_once_another_is_taken_out_is_taken_out_too(): void
    {
        $made = RegistrationFields::clean([
            ['label' => '<scr<b>ipt>Kids</scr</b>ipt>', 'type' => 'select', 'options' => ['<<b>b>Yes', '<im<i>g src=x onerror=1>No', '<!<!-- c -->-- y -->Maybe', 'Under <5 yrs']],
            ['label' => 'Kids <5 yrs', 'type' => 'text'],
            ['label' => str_repeat('<b', 20).str_repeat('>', 20).'Deep', 'type' => 'text'],
        ], [], [], []);

        $this->assertSame('Kids', $made['fields'][0]['label']);
        $this->assertSame(['Yes', 'No', 'Maybe', 'Under <5 yrs'], $made['fields'][0]['options']);
        $this->assertSame('Kids <5 yrs', $made['fields'][1]['label'], 'a less-than sign that starts no tag stays');

        foreach ([$made['fields'][0]['label'], ...$made['fields'][0]['options'], $made['fields'][2]['label']] as $text) {
            $this->assertDoesNotMatchRegularExpression('/<\/?[a-z!]/i', $text, $text);
        }

        $fields = RegistrationFields::clean([['label' => 'Note', 'type' => 'text'], ['label' => 'Story', 'type' => 'textarea']], [], [], [])['fields'];
        $answers = RegistrationFields::validateAnswers($fields, ['note' => '<scr<b>ipt>alert(1)</scr</b>ipt> budget <5M', 'story' => "<scr<i>ipt>x</scr</i>ipt>\nline <3"]);
        $this->assertSame('alert(1) budget <5M', $answers['note']);
        $this->assertSame("x\nline <3", $answers['story']);
    }

    public function test_a_key_made_of_digits_is_not_given_to_another_question_in_either_order(): void
    {
        $now = RegistrationFields::clean([['label' => '2025', 'type' => 'text']], [], [], [])['fields'];
        $this->assertSame('2025', $now[0]['key']);

        // An existing question whose key is only digits (PHP turns such a key into an int), and a new one whose name makes the same key.
        $existingFirst = RegistrationFields::clean([['key' => '2025', 'label' => '2025', 'type' => 'text'], ['label' => '2025!', 'type' => 'text']], $now, [], []);
        $this->assertSame(['2025', '2025_2'], array_column($existingFirst['fields'], 'key'));

        $newFirst = RegistrationFields::clean([['label' => '2025!', 'type' => 'text'], ['key' => '2025', 'label' => '2025', 'type' => 'text']], $now, [], []);
        $this->assertSame(['2025_2', '2025'], array_column($newFirst['fields'], 'key'));

        // Retired keys that are digits too, and answers stored under one (a JSON object's digit key reads back as an int).
        $retired = RegistrationFields::clean([], $now, [], ['2025' => 3]);
        $this->assertSame(['2025'], array_column($retired['retired'], 'key'));
        $back = RegistrationFields::clean([['label' => '2025!', 'type' => 'text']], $retired['fields'], $retired['retired'], []);
        $this->assertSame(['2025_2'], array_column($back['fields'], 'key'));
        $this->assertSame(['2025' => 'x'], RegistrationFields::validateAnswers($now, [2025 => 'x']));
    }
}
