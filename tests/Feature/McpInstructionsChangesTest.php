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
}
