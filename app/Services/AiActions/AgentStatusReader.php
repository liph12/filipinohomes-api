<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\Agent;
use App\Models\User;
use App\Services\Agent\AgentStatusChanger;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Support\LeftCompany;
use Illuminate\Support\Facades\DB;

/**
 * What a prepared change to an agent's status is read from: the agent as they are now, whether this admin may change them
 * to that (the one list of reasons it cannot be done, told on the confirm page and by the tool alike), and what follows
 * from it by the website's own rules.
 *
 * Reads only, and only counts of the records around the agent: no listing or property model is loaded (their loading
 * writes), the way the Agents page counts them.
 */
final class AgentStatusReader
{
    public function __construct(
        private readonly AgentStatusChanger $changer,
        private readonly UnansweredInquiryService $unanswered,
    ) {}

    /** A status as the Agents page writes it ("Inactive"). */
    public static function label(string $status): string
    {
        return ucfirst($status);
    }

    /**
     * The agent (even one in the deleted view, like the Agents page's own dropdown), or null when there is none. With
     * `$lock` the row is held for the rest of the transaction, so two admins cannot set one agent at once.
     */
    public function facts(int $agentId, bool $lock = false): ?AgentStatusFacts
    {
        $query = Agent::withTrashed()->with('user.role');

        if ($lock) {
            $query->lockForUpdate();
        }

        $agent = $query->find($agentId);

        if ($agent === null) {
            return null;
        }

        return new AgentStatusFacts(
            $agent,
            self::nameOf($agent),
            (string) $agent->status,
            $agent->trashed(),
            $agent->user?->isAdmin() ?? false,
            $this->changer->deactivationBlock($agent),
        );
    }

    /**
     * Whether the agent has left Filipino Homes (resigned, terminated or removed: LeftCompany). Claude does not see such a
     * person, so fh_agent_status_prepare answers them like an agent that is not there; bringing one back is done on the
     * website (the Agents page, or a change Claude prepared before they left, confirmed there).
     */
    public function hasLeft(AgentStatusFacts $facts): bool
    {
        return LeftCompany::hasLeft($facts->agent->user, $facts->agent);
    }

    /** The name alone, for a list ("Set Maria Santos to Inactive"); null when there is no such agent. */
    public function name(int $agentId): ?string
    {
        $agent = Agent::withTrashed()->with('user')->find($agentId);

        return $agent === null ? null : self::nameOf($agent);
    }

    /** The name the Agents page shows (first, middle and last), or the account's when the agent has none. */
    private static function nameOf(Agent $agent): string
    {
        return collect([$agent->first_name, $agent->middle_name, $agent->last_name])->filter()->join(' ')
            ?: ($agent->user?->name ?: 'Agent #'.$agent->id);
    }

    /**
     * Why this person cannot have the agent set to this status now, in words fit to tell them, or null when they can:
     * there is no such agent, the agent is an admin (a status never switches an admin off) or the person's own profile,
     * the agent already has that status, or "deactivated" is not allowed for the agent yet (the dormancy rule).
     */
    public function refusal(?AgentStatusFacts $facts, string $status, User $person): ?string
    {
        if ($facts === null) {
            return 'That agent could not be found.';
        }

        if (! in_array($status, Agent::STATUSES, true)) {
            return "{$status} is not an agent status.";
        }

        if ($facts->userId() !== null && $facts->userId() === (int) $person->id) {
            return 'This is your own agent profile, so its status is not changed here.';
        }

        if ($facts->isAdmin) {
            return "{$facts->name} is an admin, and a status does not switch an admin off, so it is not changed here.";
        }

        if ($facts->status === $status) {
            return "{$facts->name} is already ".self::label($status).'.';
        }

        if ($status === 'deactivated' && $facts->deactivationBlock !== null) {
            return $facts->deactivationBlock;
        }

        return null;
    }

    /**
     * The two numbers the change is about, counted as the Agents page counts them: the agent's public listings (the
     * ones that leave the website when they are switched off) and the listing inquiries sent to them that nobody on
     * our side has answered yet (the Unanswered Inquiries queue).
     *
     * @return array{public_listings: int, unanswered_inquiries: int}
     */
    public function impact(AgentStatusFacts $facts): array
    {
        $userId = $facts->userId();

        return [
            'public_listings' => DB::table('listings')->where('agent_id', $facts->id())->whereNull('deleted_at')->where('visibility', 'public')->count(),
            'unanswered_inquiries' => $userId === null ? 0
                : (int) $this->unanswered->queue('all')->where('c.agent_user_id', $userId)->count(DB::raw('DISTINCT c.id')),
        ];
    }

    /**
     * What follows from setting the agent to this status, from the website's own rules (EnsureAgentActive: only an
     * active agent works on the site; Listing::publiclyListed: only an active agent's listings are public; the agents
     * directory lists active agents), in the words the Agents page's own confirmation uses where it has them.
     *
     * @param  array{public_listings: int, unanswered_inquiries: int}  $impact
     * @return list<string>
     */
    public function consequences(AgentStatusFacts $facts, string $status, array $impact): array
    {
        $lines = [];
        $listings = $impact['public_listings'];
        $waiting = $impact['unanswered_inquiries'];
        $switchesOff = Agent::isBlockedStatus($status);
        $isOff = Agent::isBlockedStatus($facts->status);

        if ($facts->removed) {
            $lines[] = "{$facts->name} is in the deleted view of the Agents page; the status is still saved.";
        }

        if ($switchesOff && ! $isOff) {
            $lines[] = 'They can still sign in, but only to see why the account is switched off: nothing else on the dashboard works.';
            $lines[] = $listings === 0
                ? "{$facts->name} has no public listings, so nothing is hidden."
                : $this->count($listings, 'public listing', 'public listings').' '.($listings === 1 ? 'leaves' : 'leave').' the public website and search engines. The listings themselves are not changed.';
            $lines[] = 'Their public profile leaves the agents directory.';

            if ($waiting > 0) {
                $lines[] = $this->count($waiting, 'listing inquiry', 'listing inquiries').' to them '.($waiting === 1 ? 'has' : 'have').' no reply yet, and they cannot answer while the account is switched off.';
            }
        } elseif ($switchesOff) {
            $lines[] = 'They stay switched off, with no dashboard and no public listings. Only the status changes.';
        } elseif ($isOff) {
            $lines[] = 'They can use the dashboard again.';
            $lines[] = $listings === 0
                ? 'They have no public listings yet; any they add will be public.'
                : $this->count($listings, 'public listing', 'public listings').' '.($listings === 1 ? 'goes' : 'go').' live again on the public website and search engines.';
            $lines[] = 'Their public profile returns to the agents directory.';
        }

        if ($switchesOff) {
            $lines[] = match ($status) {
                'deactivated' => 'They can ask to be reactivated; an admin accepts or declines it under Reactivation Requests.',
                'terminated' => 'Terminated is for an agent whose engagement has ended. For a temporary block, use Inactive.',
                default => 'Setting them back to Active reverses it.',
            };
        }

        return $lines;
    }

    /** The agent's page on the admin's website. */
    public function link(AgentStatusFacts $facts): string
    {
        return McpLinks::agentPage(McpRole::Admin, $facts->id());
    }

    private function count(int $n, string $one, string $many): string
    {
        return $n.' '.($n === 1 ? $one : $many);
    }
}
