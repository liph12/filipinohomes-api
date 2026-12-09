<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\Agent\ReactivationDecider;
use App\Support\LeftCompany;
use Illuminate\Support\Facades\DB;

/**
 * What a prepared decision on a reactivation request is read from: the request and the agent as they are now, whether it can
 * still be decided that way (the one list of reasons it cannot, told on the confirm page and by the tool alike, in the
 * words the Reactivation Requests page's own buttons use), and what follows from it by the website's own rules.
 *
 * Reads only, through the query builder with named columns: no contact detail is selected, and no listing or property model
 * is loaded (their loading writes), only counted, the way the Agents page counts them.
 */
final class ReactivationReader
{
    public const APPROVE = 'approve';

    public const DECLINE = 'decline';

    /** @var list<string> */
    public const DECISIONS = [self::APPROVE, self::DECLINE];

    public const NOT_FOUND = 'That reactivation request could not be found.';

    /** The request and its agent, or null when there is no such request (an agent that is gone shows as no status). */
    public function facts(int $requestId): ?ReactivationFacts
    {
        $row = DB::table('reactivation_requests as rr')
            ->leftJoin('agents as a', 'a.id', '=', 'rr.agent_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('rr.id', $requestId)
            ->first(['rr.id', 'rr.agent_id', 'rr.status', 'rr.reason', 'a.id as found_agent_id', 'a.first_name', 'a.last_name', 'a.status as agent_status', 'a.deleted_at as agent_deleted_at', 'a.user_id as agent_user_id', 'u.name as user_name']);

        if ($row === null) {
            return null;
        }

        // The name the Reactivation Requests page shows (first and last), or the account's when the agent has none.
        $name = collect([$row->first_name, $row->last_name])->filter()->join(' ') ?: ((string) $row->user_name ?: 'Agent #'.$row->agent_id);

        return new ReactivationFacts(
            (int) $row->id,
            (string) $row->status,
            trim((string) $row->reason),
            (int) $row->agent_id,
            $name,
            $row->found_agent_id === null ? null : (string) $row->agent_status,
            $row->agent_deleted_at !== null,
            $row->agent_user_id === null ? null : (int) $row->agent_user_id,
        );
    }

    /**
     * Why it cannot be decided that way now, in words fit to tell the admin, or null when it can: there is no such request,
     * it was already handled, or (for an approval only) the agent is gone or no longer deactivated. A decline does not look at
     * the agent: it is how a request that can no longer be approved is cleared. The request of someone who has since left
     * Filipino Homes (LeftCompany) is answered like one that is not there, either way: it is cleared on the website.
     */
    public function refusal(?ReactivationFacts $facts, string $decision): ?string
    {
        if ($facts === null || LeftCompany::isLeftAgentId($facts->agentId)) {
            return self::NOT_FOUND;
        }

        if (! in_array($decision, self::DECISIONS, true)) {
            return "{$decision} is not a decision on a request.";
        }

        if (! $facts->isWaiting()) {
            return ReactivationDecider::ALREADY_HANDLED;
        }

        if ($decision === self::APPROVE && ($facts->agentStatus !== 'deactivated' || $facts->removed)) {
            return ReactivationDecider::NOT_DEACTIVATED;
        }

        return null;
    }

    /** The agent's public listings: the ones that go live again on an approval, counted as the Agents page counts them. */
    public function publicListings(ReactivationFacts $facts): int
    {
        return DB::table('listings')->where('agent_id', $facts->agentId)->whereNull('deleted_at')->where('visibility', 'public')->count();
    }

    /** Whether the agent's account has an email address for the approval to go to (never the address itself). */
    public function hasEmail(ReactivationFacts $facts): bool
    {
        return $facts->userId !== null
            && DB::table('users')->where('id', $facts->userId)->whereNotNull('email')->where('email', '!=', '')->exists();
    }

    /** A short line for lists and the tool's answer ("Approve Maria Santos's reactivation request"). */
    public static function title(string $decision, string $name): string
    {
        return ($decision === self::APPROVE ? 'Approve ' : 'Decline ').$name."'s reactivation request";
    }

    /** The one button's label. */
    public static function confirmLabel(string $decision): string
    {
        return $decision === self::APPROVE ? 'Approve reactivation' : 'Decline request';
    }

    /**
     * Each thing that changes, before and after: an approval switches the agent on and closes the request; a decline only
     * closes the request, with the note the agent will see.
     *
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    public function changes(ReactivationFacts $facts, string $decision, ?string $note): array
    {
        $request = ['label' => 'Request', 'before' => $facts->isWaiting() ? 'Waiting' : ucfirst($facts->requestStatus), 'after' => $decision === self::APPROVE ? 'Approved' : 'Declined'];

        if ($decision === self::APPROVE) {
            return [['label' => 'Status', 'before' => AgentStatusReader::label((string) $facts->agentStatus), 'after' => 'Active'], $request];
        }

        $changes = [$request];

        if ($note !== null && $note !== '') {
            $changes[] = ['label' => 'Note the agent sees', 'before' => null, 'after' => $note];
        }

        return $changes;
    }

    /**
     * What follows from it, from the website's own rules (EnsureAgentActive: only an active agent works on the site;
     * Listing::publiclyListed: only an active agent's listings are public; the agents directory lists active agents;
     * User::recordLoginActivity: the dormancy clock restarts; ReactivationApprovedMailer: the approval email).
     *
     * @return list<string>
     */
    public function consequences(ReactivationFacts $facts, string $decision, ?int $publicListings = null): array
    {
        $name = $facts->agentName;

        if ($decision === self::DECLINE) {
            return [
                $facts->agentStatus === 'deactivated' && ! $facts->removed
                    ? "{$name} stays deactivated, with no dashboard and no public listings."
                    : "{$name} is ".($facts->agentStatus === null ? 'not an agent any more' : AgentStatusReader::label($facts->agentStatus)).', and the agent is not changed: only the request is closed.',
                'No email is sent to them.',
                'They can send a new request later.',
            ];
        }

        $listings = $publicListings ?? $this->publicListings($facts);
        $lines = [
            "{$name} can sign in and use the dashboard again.",
            'The '.User::DORMANT_DAYS.'-day inactivity clock restarts now, so the dormancy rule does not deactivate them again before then.',
            $listings === 0
                ? 'They have no public listings yet; any they add will be public.'
                : $listings.' public '.($listings === 1 ? 'listing goes' : 'listings go').' live again on the public website and search engines.',
            'Their public profile returns to the agents directory.',
        ];

        $lines[] = $this->hasEmail($facts)
            ? 'An email tells them their account is active again.'
            : 'They have no email address on file, so no email is sent.';

        return $lines;
    }

    /** The agent's page on the admin's website. */
    public function agentLink(ReactivationFacts $facts): string
    {
        return McpLinks::agentPage(McpRole::Admin, $facts->agentId);
    }
}
