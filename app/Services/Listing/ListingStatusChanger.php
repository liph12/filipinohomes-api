<?php

namespace App\Services\Listing;

use App\Models\Listing;
use App\Models\User;
use App\Services\ExpoPushService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Marking a listing active, sold, rented or leased: the one place the change lives, so the website's own endpoint
 * (ListingController::updateStatus) and a change Claude prepared and the agent confirmed
 * (AiActions\Kinds\ListingChangeAction) do exactly the same thing.
 *
 * The change is on the listing's PROPERTY (the status, the day it happened and a remark), audited there as a status
 * change by whoever made it. When a deal is closed (sold, rented, leased) by somebody other than the owning agent, the
 * agent is told by push; the push leaves the database, so it waits for the transaction the change may be inside of to
 * commit (outside one it goes at once, as it always did), and a push that fails never fails the change.
 */
class ListingStatusChanger
{
    public const STATUSES = ['active', 'rented', 'sold', 'leased'];

    /** The statuses that close a deal. */
    public const CLOSED = ['sold', 'rented', 'leased'];

    /** The audit's source of a status change. */
    public const SOURCE = 'status_change';

    /**
     * @param  array{status: string, status_change_date: string, status_remark?: string|null}  $data  as the website validates it
     */
    public function change(Listing $listing, array $data, ?User $actor): void
    {
        $actorName = $actor?->name ?? 'Someone';
        $listing->property->auditSource = self::SOURCE;
        $listing->property->auditDescription = sprintf(
            '%s changed %s status to %s',
            $actorName,
            $listing->name,
            $data['status'],
        );
        $listing->property->update($data);

        // Push the owning agent when their listing is marked as a transaction
        // (sold / rented / leased). Skip 'active' (reactivation) and skip when
        // the agent made the change themselves — they already know. Non-fatal;
        // gated by the agent's "Status changes" toggle inside ExpoPushService.
        if (in_array($data['status'], self::CLOSED, true)) {
            DB::afterCommit(fn () => $this->tellTheOwner($listing, $data['status'], $actor));
        }
    }

    private function tellTheOwner(Listing $listing, string $status, ?User $actor): void
    {
        try {
            $agentUser = optional($listing->agent)->user
                ?? optional($listing->load('agent.user')->agent)->user;
            if ($agentUser && $agentUser->id !== $actor?->id) {
                $verb = ['sold' => 'sold', 'rented' => 'rented', 'leased' => 'leased'][$status];
                app(ExpoPushService::class)->notify(
                    $agentUser,
                    'listing_status',
                    'Listing '.$verb.' 🎉',
                    "“{$listing->name}” was marked {$verb}. Congratulations on closing the deal!",
                    ['type' => 'listing_status', 'id' => $listing->id, 'status' => $status],
                );
            }
        } catch (Throwable $e) {
            Log::warning('Push notify (listing status) failed', [
                'listing_id' => $listing->id,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
