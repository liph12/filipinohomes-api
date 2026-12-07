<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpInstructions;
use App\Models\User;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * What the server tells Claude about Changes is only what the person is offered: a tool that works from a list (the inbox, the
 * agents, the listings) is named only where the Leads and inquiries switch gives the list, so an AI is never told to call
 * something it was not shown.
 */
class McpInstructionsChangesTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createExecutiveReportTables();
        $this->admin = User::query()->findOrFail($this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']));
        [, $userId] = $this->makeAgent();
        $this->agent = User::query()->findOrFail($userId);
        DraftSwitch::set(DraftSwitch::ON);
    }

    public function test_an_agent_is_told_of_the_tools_that_work_from_a_list_only_where_the_list_is_offered(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'on');
        CapabilitySwitch::set(Capability::Records, 'off');
        $without = McpInstructions::for($this->agent);

        // Events and the look-up of what became of a change need no list; the rest names ids from my_inbox and my_listings.
        $this->assertStringContainsString('my_event_prepare', $without);
        $this->assertStringContainsString('my_actions', $without);
        $this->assertStringNotContainsString('my_listing_change_prepare', $without);
        $this->assertStringNotContainsString('my_save_reply_draft', $without);
        $this->assertStringNotContainsString('lead_id', $without, 'leads are not readable, so starting from one is not offered');

        CapabilitySwitch::set(Capability::Records, 'on');
        $with = McpInstructions::for($this->agent);
        $this->assertStringContainsString('my_listing_change_prepare', $with);
        $this->assertStringContainsString('my_save_reply_draft', $with);
        $this->assertStringContainsString('lead_id', $with);
        $this->assertStringContainsString('my_actions', $with);
    }

    public function test_an_admin_is_told_of_inquiry_and_reactivation_decisions_only_where_the_lists_are_offered(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'on');
        CapabilitySwitch::set(Capability::Records, 'off');
        $without = McpInstructions::for($this->admin);

        $this->assertStringContainsString('fh_agent_status_prepare', $without);
        $this->assertStringContainsString('fh_actions', $without);
        $this->assertStringNotContainsString('fh_inquiry_moderation_prepare', $without);
        $this->assertStringNotContainsString('fh_reactivation_prepare', $without);

        CapabilitySwitch::set(Capability::Records, 'admins');
        $with = McpInstructions::for($this->admin);
        $this->assertStringContainsString('fh_inquiry_moderation_prepare', $with);
        $this->assertStringContainsString('fh_reactivation_prepare', $with);
        // The rules that hold for all of them are said once, after the tools.
        $this->assertSame(1, substr_count($with, 'Never ask for a confirmation in the chat'));
    }

    public function test_nothing_about_changes_is_said_while_the_switch_is_off(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'off');
        CapabilitySwitch::set(Capability::Records, 'on');

        foreach ([$this->admin, $this->agent] as $user) {
            $text = McpInstructions::for($user);
            $this->assertStringNotContainsString('Changes:', $text);
            $this->assertStringNotContainsString('_prepare', str_replace('save_listing_draft', '', $text));
        }
    }

    public function test_creating_an_event_is_an_interview_for_a_new_event_only_and_the_chat_confirmation_rule_is_still_said_once(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'on');
        CapabilitySwitch::set(Capability::Records, 'on');

        foreach ([$this->admin, $this->agent] as $user) {
            $text = McpInstructions::for($user);

            // Asked for before anything is saved, scoped to a new event: what is missing, never invented, then repeated and saved once.
            foreach ([
                'Creating an event: when someone asks you to create an event, do not save it yet.',
                'ask, in one or two short messages, for whatever is missing of',
                'the date (with the year)', 'how many days it runs', 'the number of seats', 'offer to write it from a few notes', 'a video link',
                'questions beyond name, email and mobile number',
                'its name, its kind', 'whether it is required', 'a dropdown\'s choices',
                'Never make up a date, a number of seats or a question.',
                'repeat the whole event back, wait for the person\'s OK, then save it with one call',
                // The links after the save: where to finish it, and the public address people can open once the event is public.
                // (Changed deliberately: these said "both links" and an address that "says not found until the event is published".)
                'give the person the links from the answer',
                'which people can open once the event is public',
                'This is for a new event only, which is saved at once: a change to an event that exists waits for the button on the website instead.',
            ] as $said) {
                $this->assertStringContainsString($said, $text);
            }

            // A change keeps what it had: confirmed by the button, never asked for in the chat, and said exactly once.
            $this->assertSame(1, substr_count($text, 'Never ask for a confirmation in the chat'));
            $this->assertStringContainsString('never say an event was changed until they have confirmed it', $text);
            $this->assertStringNotContainsString('Before you save or prepare anything, repeat the details back', $text, 'that rule asked for a confirmation in the chat for a change too');

            // The pieces the interview asks about are there to be used: days, seats, questions and the video, in plain words.
            foreach (['day_times', 'day_seats', 'registration_fields', 'YouTube, Facebook, Instagram, TikTok, Vimeo or Google Drive', 'pin the venue on the map'] as $said) {
                $this->assertStringContainsString($said, $text);
            }

            $this->assertStringNotContainsString('Claude will see', $text);
            $this->assertStringNotContainsString('cover_photo_url', $text);
        }
    }

    public function test_the_interview_is_not_told_while_changes_is_off(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'off');

        foreach ([$this->admin, $this->agent] as $user) {
            $text = McpInstructions::for($user);
            $this->assertStringNotContainsString('Creating an event', $text);
            $this->assertStringNotContainsString('registration_fields', $text);
        }
    }

    public function test_both_event_tool_descriptions_carry_the_same_interview_rule(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'on');

        foreach ([['fh_event_prepare', \App\Mcp\Tools\Actions\FhEventPrepare::class], ['my_event_prepare', \App\Mcp\Tools\Actions\MyEventPrepare::class]] as [$name, $class]) {
            $description = (new \ReflectionClass($class))->getAttributes(\Laravel\Mcp\Server\Attributes\Description::class)[0]->newInstance()->value;

            foreach ([
                'To create a new event, first ask the person, in one or two short messages, for whatever is missing of',
                'Never make up a date, a seat count or a question.',
                'Then repeat the event back, wait for their OK, and save it with ONE call.',
                'Then give the person the links from the answer: where to finish the event, and the public address, which people can open once the event is public.',
                'not visible to the public yet and not taking sign-ups yet',
                'so do not ask for a confirmation in the chat',
                'pin the venue on the map',
            ] as $said) {
                $this->assertStringContainsString($said, $description, $name);
            }
        }
    }
}
