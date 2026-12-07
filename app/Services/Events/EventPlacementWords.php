<?php

namespace App\Services\Events;

use App\Models\CompanyEvent;

/**
 * Where an event appears, in the words a person is told it in: on the confirm page, in what Claude says, and in the
 * dashboards' notes. No field names and no ids; "your page" for the agent's own, "the agent's page" when somebody else is
 * the one reading (an admin about an agent's event).
 *
 * Two readings, never mixed: the placement as it is STORED (what a person chose: the words of a change's before and
 * after) and the placement as it is IN EFFECT (what the public really sees now, which also depends on the site-wide
 * setting and on whether the agent is active and has a page: the words of "where is it shown").
 */
final class EventPlacementWords
{
    public const EVENTS_PAGE = 'The Filipino Homes events page';

    /** What a person chose, as a phrase. A company event (no choice) is on the events page. */
    public static function chosen(?string $value, bool $own = true): string
    {
        $page = $own ? 'your page' : 'the agent\'s page';

        return match ($value) {
            CompanyEvent::PLACEMENT_OWN_PAGE => ucfirst($page).' only',
            CompanyEvent::PLACEMENT_EVENTS_PAGE => self::EVENTS_PAGE.' only',
            CompanyEvent::PLACEMENT_BOTH => self::EVENTS_PAGE.' and '.$page,
            default => self::EVENTS_PAGE,
        };
    }

    /**
     * Where the public can find an event now.
     *
     * @param  array{on_main: bool, on_agent_page: bool, hidden_reason: ?string}  $effective  AgentEventPlacement::effective()
     */
    public static function inEffect(array $effective, bool $own = true): string
    {
        $page = $own ? 'your page' : 'the agent\'s page';

        if ($effective['on_main'] && $effective['on_agent_page']) {
            return self::EVENTS_PAGE.' and '.$page;
        }

        if ($effective['on_main']) {
            return self::EVENTS_PAGE;
        }

        if ($effective['on_agent_page']) {
            return ucfirst($page).' only';
        }

        return match ($effective['hidden_reason'] ?? null) {
            'agent_inactive' => $own ? 'Not shown anywhere while your account is not active' : 'Not shown anywhere while the agent is not active',
            default => $own ? 'Not shown anywhere yet: events appear on your own page, and you do not have one' : 'Not shown anywhere: the agent has no page of their own',
        };
    }

    /** What the site-wide setting means to an agent, in one sentence (the setting itself is the admin's). */
    public static function ruleForAgents(bool $mayChoose): string
    {
        return $mayChoose
            ? 'Each event can appear on the Filipino Homes events page, on your own page, or on both: you choose.'
            : 'Your events appear on your own page.';
    }
}
