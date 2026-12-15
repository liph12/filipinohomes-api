<?php

namespace App\Mcp\Support;

/**
 * What the AI may do beyond reading the numbers, each with a switch of its own in System Settings > AI access
 * (Off, Admins only, Everyone; see McpCapabilities\CapabilitySwitch). A capability says WHAT the AI can do. WHO may
 * connect an AI at all is the sign-in switch's, which stays in front of every connection.
 *
 * Preparing listings has a switch from before (ListingDrafts\DraftSwitch) and is not one of these.
 *
 * A capability is only listed on the admin page once a tool is built on it (shipped()): a switch that opens
 * nothing would be a lie on the page.
 */
enum Capability: string
{
    /** Answers that are not numbers: how the website works, finding a record by name, the morning check. */
    case More = 'more';

    /** The records themselves: leads, agents' status, inquiries, listings. Contact details stay hidden. */
    case Records = 'records';

    /** Preparing a change that a person confirms on the website. */
    case Actions = 'actions';

    /** Answering an inquiry from a box in the Claude chat: Claude writes the reply, the agent reads it and presses Send there. */
    case Replies = 'replies';

    /**
     * Whether what it opens is Claude's alone: a person who signed in through another AI is not offered it, however
     * the switch is set. The records (client names, messages, leads) and the changes are Claude's until another AI has a
     * decision of its own; the answers about how the website works are not personal data and are for any AI.
     */
    public function claudeOnly(): bool
    {
        return $this !== self::More;
    }

    /** The Setting the switch is kept in. */
    public function key(): string
    {
        return 'fhmcp.cap.'.$this->value;
    }

    public function title(): string
    {
        return match ($this) {
            self::More => 'More answers',
            self::Records => 'Leads and inquiries',
            self::Actions => 'Changes',
            self::Replies => 'Replies sent from the chat',
        };
    }

    /** What the switch opens, in the words an admin reads. */
    public function summary(): string
    {
        return match ($this) {
            self::More => 'How the website works, finding an agent, listing, team or event by name, a one-call morning check, and how the website is doing (maintenance, outgoing messages, the queue, the AI switches). Every answer links to the page on the website.',
            self::Records => 'Buyer and seller leads, agents\' status, inquiries and listings, each with a link to the record, who did what on the website (the activity log, without emails or IP addresses), one day\'s inquiries by office region, an agent\'s own inbox, leads and listings, and listing quality and SEO checks (photos, description, pin, price, Authority to Sell, title; which listings fall short, and what to fix). Contact details stay hidden. Claude only: another AI is not offered it.',
            self::Actions => 'Preparing a change that the person confirms on the website: an agent\'s status, an event, inquiries to accept or reject, an agent\'s reactivation request, a listing\'s status, visibility or price; and a reply to an inquiry that the agent sends themselves. Nothing changes until they do. The ones that work from a list also need Leads and inquiries. Claude only.',
            self::Replies => 'An agent (or a team leader, for their own inquiries) answers an inquiry without leaving Claude: Claude reads the conversation and writes the reply, and a box in the chat shows it with the client\'s last messages. The agent reads it, edits it if they want and presses Send there; nothing is sent before that, and Claude cannot send by itself. Needs Leads and inquiries and Changes. The website link stays as the fallback when the box cannot be shown. Claude only.',
        };
    }

    /**
     * The tools it opens (by name).
     *
     * @return list<string>
     */
    public function tools(): array
    {
        return match ($this) {
            self::More => ['fh_site_guide', 'fh_find', 'fh_today', 'fh_system_status'],
            self::Records => [
                'fh_leads', 'fh_agents', 'fh_inquiries', 'fh_listings', 'fh_activity', 'fh_inquiry_summary', 'fh_ai_adoption',
                // An agent's own, and a team leader's team (Everyone opens them to agents and team leaders).
                'my_today', 'my_inbox', 'my_messages', 'my_leads', 'my_listings', 'my_find_listings', 'my_market_prices',
                'team_today', 'team_inbox', 'team_listings',
                // Listing quality and SEO checks, read-only: the company's, and an agent's own and a team leader's team's.
                'fh_listing_quality', 'my_listing_quality', 'team_listing_quality',
            ],
            // What is prepared for a person to confirm on the website (an agent's status, an event), and a reply the agent sends
            // from the inquiry's own message box.
            self::Actions => ['fh_agent_status_prepare', 'fh_inquiry_moderation_prepare', 'fh_reactivation_prepare', 'fh_event_prepare', 'fh_actions', 'my_event_prepare', 'event_cover_upload_link', 'event_cover_photo', 'event_cover_from_app', 'my_save_reply_draft', 'my_listing_change_prepare', 'my_actions'],
            // The reply box: Claude prepares the reply (the box appears), and only the box's Send, which the AI is not offered, sends it.
            self::Replies => ['my_reply_prepare', 'my_reply_confirm', 'inquiry_reply_from_app'],
            default => [],
        };
    }

    /** Whether a tool is built on it yet, which is when the admin page starts to list it. */
    public function shipped(): bool
    {
        return $this->tools() !== [];
    }

    /** @return list<self> the capabilities with a switch on the admin page */
    public static function shippedOnes(): array
    {
        return array_values(array_filter(self::cases(), fn (self $capability): bool => $capability->shipped()));
    }
}
