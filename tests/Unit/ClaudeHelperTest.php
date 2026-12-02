<?php

namespace Tests\Unit;

use App\Services\AI\Claude;
use PHPUnit\Framework\TestCase;

/**
 * The two translations every AI feature goes through on its way to Claude: an OpenAI-style thread into the
 * Messages API's turns, and a function's parameters into a schema structured outputs accept.
 */
class ClaudeHelperTest extends TestCase
{
    public function test_a_thread_becomes_alternating_turns_with_the_instructions_in_system(): void
    {
        [$system, $turns] = Claude::conversation('', [
            ['role' => 'system', 'content' => 'You are ASA.'],
            ['role' => 'assistant', 'content' => 'Hi! How can I help?'],
            ['id' => 'x1', 'role' => 'user', 'content' => '2BR condo in Lahug'],
            ['role' => 'user', 'content' => 'under 5M'],
            ['role' => 'system', 'content' => 'The buyer has two kids.'],
            ['role' => 'assistant', 'content' => null, 'metaData' => ['listing' => []]],
            ['role' => 'assistant', 'content' => 'Here are three.'],
        ]);

        $this->assertStringStartsWith('You are ASA.', $system);
        $this->assertStringContainsString("NOTES ON THIS CONVERSATION:\n- The buyer has two kids.", $system);
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($turns, 'role'), 'starts and ends with the user, alternating');
        $this->assertSame(['2BR condo in Lahug', 'under 5M'], array_column($turns[2]['content'], 'text'), 'two user turns in a row are joined');
        $this->assertSame([['type' => 'text', 'text' => 'Here are three.']], $turns[3]['content'], 'a turn with no text is dropped');
    }

    public function test_image_parts_become_image_blocks(): void
    {
        [, $turns] = Claude::conversation('Classify.', [['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => 'Classify these.'],
            ['type' => 'image_url', 'image_url' => ['url' => 'https://cdn.example.com/a.jpg']],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,QUJD']],
        ]]]);

        $this->assertSame(['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://cdn.example.com/a.jpg']], $turns[0]['content'][1]);
        $this->assertSame(['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => 'QUJD']], $turns[0]['content'][2]);
    }

    public function test_a_function_schema_is_made_acceptable_to_structured_outputs(): void
    {
        $schema = Claude::schema([
            'type' => 'object',
            'properties' => [
                'suggested' => ['type' => ['integer', 'null'], 'description' => 'ID or null'],
                'others' => ['type' => ['array', 'null'], 'items' => ['type' => 'integer']],
                'captions' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 3, 'items' => ['type' => 'string', 'maxLength' => 400]],
                'property_type' => ['type' => 'string', 'enum' => ['Condominium', 'House']],
                'attributes' => ['type' => 'object', 'properties' => ['beds' => ['type' => 'integer', 'minimum' => 0]]],
            ],
            'required' => ['suggested', 'others'],
        ]);

        $this->assertFalse($schema['additionalProperties']);
        $this->assertFalse($schema['properties']['attributes']['additionalProperties'], 'nested objects are closed too');
        $this->assertSame(['description' => 'ID or null', 'anyOf' => [['type' => 'integer'], ['type' => 'null']]], $schema['properties']['suggested']);
        $this->assertSame([['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'null']], $schema['properties']['others']['anyOf']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $schema['properties']['captions'], 'unsupported constraints are left out');
        $this->assertSame(['Condominium', 'House', ''], $schema['properties']['property_type']['enum'], '"" stays allowed, as the prompts ask');
        $this->assertSame(['type' => 'integer'], $schema['properties']['attributes']['properties']['beds']);
        $this->assertSame(['suggested', 'others'], $schema['required']);
    }
}
