<?php

namespace App\Services\Events;

use App\Models\Agent;
use App\Models\CompanyEvent;
use App\Models\PageBuilder;
use App\Models\Setting;
use App\Models\User;
use App\Natcon\Services\LandingCachePurger;
use App\Support\AvatarUrl;

/**
 * Where an agent's events appear: the one place that decides it, for the dashboards, the public pages and Claude.
 *
 * Three things decide it:
 *
 *  1. The site-wide setting (`events.agent_placement`, System Settings > "Agents' events"): `own_page` (the default: every
 *     agent event is on its agent's own page and only there) or `choose` (each event appears where its agent chose).
 *  2. The agent's own choice, stored on the event (`placement`): their own page, the Filipino Homes events page, or both.
 *  3. Whether the host is live: an agent who is not active (or was deleted) has their events shown nowhere; an active agent
 *     without a page has none on a page that is not there.
 *
 * It is worked out when a page is READ, never when an event is saved, so flipping the setting, deleting a page or
 * reactivating an agent changes what is shown at once, and the stored choices are never rewritten: they come back when
 * the setting, the page or the agent does. A company event (no agent) is always on the events page.
 *
 * The setting is read once per request (the request's attributes, as CapabilitySwitch does; never a static, which a
 * long-lived worker would keep).
 */
final class AgentEventPlacement
{
    public const KEY = 'events.agent_placement';

    public const OWN_PAGE = 'own_page';

    public const CHOOSE = 'choose';

    public const MODES = [self::OWN_PAGE, self::CHOOSE];

    /** Why an agent cannot add an event, in the words the person is told (the website's editor shows `message` only), and the `code` that goes with each. */
    public const NO_PAGE = 'no_page';

    public const AGENT_INACTIVE = 'agent_inactive';

    public const NO_PAGE_MESSAGE = 'Events are added to your own page, and you do not have one yet. Create your page first, then add your event.';

    public const AGENT_INACTIVE_MESSAGE = 'Your account is not active, so events cannot be added right now.';

    /** Why where an agent's event appears cannot be changed now (the setting is `own_page`), for the dashboard and for Claude alike. */
    public const LOCKED_MESSAGE = 'For now, agents\' events appear on the agent\'s own page only, so where this event appears cannot be changed.';

    public function __construct(private readonly LandingCachePurger $purger) {}

    /** The rule now: `own_page` unless an admin has set `choose`. */
    public function mode(): string
    {
        $attributes = request()->attributes;
        $remembered = $attributes->get('events.agent_placement');

        if (is_string($remembered)) {
            return $remembered;
        }

        $mode = (string) Setting::get(self::KEY, self::OWN_PAGE);
        $mode = in_array($mode, self::MODES, true) ? $mode : self::OWN_PAGE;
        $attributes->set('events.agent_placement', $mode);

        return $mode;
    }

    /** Whether an agent may pick where an event appears (an admin may too, for an agent's event). */
    public function mayChoose(): bool
    {
        return $this->mode() === self::CHOOSE;
    }

    /**
     * Sets the rule: audited, and the public lists that depend on it are told at once. Anything that is not a mode is not set.
     *
     * @return bool whether it changed
     */
    public function set(string $mode, ?User $by = null): bool
    {
        if (! in_array($mode, self::MODES, true)) {
            return false;
        }

        $from = $this->mode();

        Setting::set(self::KEY, $mode);
        request()->attributes->remove('events.agent_placement');

        if ($from === $mode) {
            return false;
        }

        EventSettingsAudit::record($by, $from, $mode);
        $this->purger->purgeAgentEvents();

        return true;
    }

    /**
     * The agent who may make an event as this person: an active agent with a page of their own that is not deleted, or null.
     * The gate for creating (editing an event they already have needs none).
     */
    public function hostFor(User $user): ?Agent
    {
        return $this->standing($user)['host'];
    }

    /**
     * Where a person stands to make an event, in one call, so the dashboard and Claude cannot drift: the agent who may (an active
     * agent with a page of their own that is not deleted), their page whatever their status (the list names it even for an agent who
     * cannot add an event now), and, when they may not, why: `agent_inactive` (they have a page, but their account is not
     * active) or `no_page` (everything else: no profile, no page, a deleted page).
     *
     * @return array{host: ?Agent, page: ?PageBuilder, refusal: ?string}
     */
    public function standing(User $user): array
    {
        $agents = Agent::query()->where('user_id', $user->id)->with('pageBuilder')->get();
        $host = $agents->first(fn (Agent $agent): bool => $agent->status === 'active' && $agent->pageBuilder !== null);

        if ($host !== null) {
            return ['host' => $host, 'page' => $host->pageBuilder, 'refusal' => null];
        }

        $withPage = $agents->first(fn (Agent $agent): bool => $agent->pageBuilder !== null);

        return ['host' => null, 'page' => $withPage?->pageBuilder, 'refusal' => $withPage !== null ? self::AGENT_INACTIVE : self::NO_PAGE];
    }

    /** The sentence for a refusal from standing(). */
    public static function refusalMessage(?string $refusal): string
    {
        return $refusal === self::AGENT_INACTIVE ? self::AGENT_INACTIVE_MESSAGE : self::NO_PAGE_MESSAGE;
    }

    /**
     * Where one event really appears now.
     *
     * `value` is what is STORED (kept and returned so a later flip of the setting restores it; null for a company event).
     * `on_main` and `on_agent_page` are the EFFECTIVE flags. `page_slug` is the agent's page whenever they have one that is
     * not deleted, whatever this event's placement (the site's agent address needs it to be that page's). `hidden_reason`
     * says why nothing shows it, and only then: `agent_inactive` or `no_page`.
     *
     * @param  string|null  $as  read it as if its stored placement were this (what a change would make of it, for the words about it)
     * @return array{value: ?string, on_main: bool, on_agent_page: bool, page_slug: ?string, hidden_reason: ?string}
     */
    public function effective(CompanyEvent $event, ?string $mode = null, ?string $as = null): array
    {
        if (! $event->isAgentEvent()) {
            return ['value' => null, 'on_main' => true, 'on_agent_page' => false, 'page_slug' => null, 'hidden_reason' => null];
        }

        $agent = $event->agent;
        $active = $agent !== null && ! $agent->trashed() && $agent->status === 'active';
        $page = $agent === null || $agent->trashed() ? null : $agent->pageBuilder;
        $live = false;

        if ($page !== null && $agent !== null) {
            // The page's own rule, with the agent already in hand (a list is read with its hosts).
            $page->setRelation('agent', $agent);
            $live = $page->publiclyVisible();
        }

        $chosen = $as ?? $event->placement;
        $stored = in_array($chosen, CompanyEvent::PLACEMENTS, true) ? (string) $chosen : null;
        $value = ($mode ?? $this->mode()) === self::CHOOSE ? ($stored ?? CompanyEvent::PLACEMENT_OWN_PAGE) : CompanyEvent::PLACEMENT_OWN_PAGE;

        $onMain = $active && in_array($value, [CompanyEvent::PLACEMENT_EVENTS_PAGE, CompanyEvent::PLACEMENT_BOTH], true);
        $onPage = $live && in_array($value, [CompanyEvent::PLACEMENT_OWN_PAGE, CompanyEvent::PLACEMENT_BOTH], true);

        return [
            'value' => $stored,
            'on_main' => $onMain,
            'on_agent_page' => $onPage,
            'page_slug' => $page?->slug,
            'hidden_reason' => $onMain || $onPage ? null : ($active ? 'no_page' : 'agent_inactive'),
        ];
    }

    /**
     * Whether any page shows the event. When none does, its public page and its sign-up answer "not found".
     *
     * @param  array{on_main: bool, on_agent_page: bool}  $effective
     */
    public function reachable(array $effective): bool
    {
        return $effective['on_main'] || $effective['on_agent_page'];
    }

    /**
     * The site paths of an event: `public_path` is the canonical one (the events page's when it is there, else its address
     * under the agent's page, and null only when no page shows it; an event that is not public yet has one too), and
     * `agent_page_path` is its address under the agent's page when it is shown there. The website builds the full address.
     *
     * @param  array{on_main: bool, on_agent_page: bool, page_slug: ?string}  $effective
     * @return array{public_path: ?string, agent_page_path: ?string}
     */
    public function paths(CompanyEvent $event, array $effective): array
    {
        $slug = (string) $event->slug;
        $onPage = $effective['on_agent_page'] && $effective['page_slug'] !== null && $slug !== '';
        $agentPath = $onPage ? '/website/'.$effective['page_slug'].'/events/'.$slug : null;

        return [
            'public_path' => $effective['on_main'] && $slug !== '' ? '/events/'.$slug : $agentPath,
            'agent_page_path' => $agentPath,
        ];
    }

    /** The slug of the page an agent event is listed on (for the one purge of a write), or null for a company event or an agent without a page. */
    public function pageSlugOf(CompanyEvent $event): ?string
    {
        if (! $event->isAgentEvent()) {
            return null;
        }

        $agent = $event->agent;

        return $agent === null || $agent->trashed() ? null : $agent->pageBuilder?->slug;
    }

    /** An agent as a person reads the name: first, middle and last name, else the account's. */
    public static function nameOf(?Agent $agent): string
    {
        if ($agent === null) {
            return 'Agent';
        }

        $name = trim(implode(' ', array_filter([$agent->first_name, $agent->middle_name, $agent->last_name], fn ($part): bool => is_string($part) && trim($part) !== '')));

        return $name !== '' ? $name : (trim((string) $agent->user?->name) ?: 'Agent');
    }

    /** The agent's photo as one address: theirs, else the account's; null when there is none. */
    public static function avatarOf(?Agent $agent): ?string
    {
        if ($agent === null) {
            return null;
        }

        foreach ([$agent->avatar, $agent->user?->avatar] as $candidate) {
            foreach ((array) $candidate as $url) {
                if (is_string($url) && trim($url) !== '') {
                    $clean = AvatarUrl::clean($url);

                    return is_string($clean) ? $clean : null;
                }
            }
        }

        return null;
    }
}
