<?php

namespace App\Services\DraftLeads;

use App\Mcp\Support\Refusal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which seller lead a person may start a prepared listing from, and what of it the server may copy. Reads only: the
 * one that marks a lead as listed is LeadListed, and the only one that writes a prepared listing is DraftWriter.
 *
 * Whose a lead is is the website's own rule for the agent's page (BriefLinkController@myBriefs, and MyLeadReader after
 * it): it came through their link by account (user_id), or by their agent row for a lead from before links had owners
 * (agent_id). An admin may start from any seller lead (the admin's lead list shows them all). A lead that is anyone
 * else's answers exactly like one that does not exist, so a number cannot be used to find out which leads there are.
 *
 * The lead is read with DB::table, a column at a time: the contact details (name, phone, email, where it was sent from)
 * are never selected here, so there is nothing of them to leak. What leaves is the answers, the photo keys and the
 * listing it became, for BriefDraftBuilder, which puts them in a prepared listing and nowhere else.
 */
final class LeadAccess
{
    private static ?bool $available = null;

    private static ?bool $hasPhotos = null;

    /**
     * Whether a prepared listing can name a lead yet: both columns it needs (listing_drafts.client_brief_id, to say which, and
     * client_briefs.listing_id, to say it was listed) are there. Asked once for a process; until the migrations have run it is
     * no, and nothing else about prepared listings changes.
     */
    public static function available(): bool
    {
        return self::$available ??= Schema::hasColumn('listing_drafts', 'client_brief_id') && Schema::hasColumn('client_briefs', 'listing_id');
    }

    /** For tests, which build their own tables one after the other in one process. */
    public static function forget(): void
    {
        self::$available = null;
        self::$hasPhotos = null;
    }

    /**
     * The seller lead this person may start from: its answers and its photo keys.
     *
     * @return array{id: int, profile: array<string, mixed>, photos: list<string>}
     *
     * @throws Refusal when there is no such lead for this person, it is not a seller's, or it was already listed
     */
    public static function find(User $user, int $id, ?int $agentId): array
    {
        $columns = ['id', 'kind', 'user_id', 'agent_id', 'profile', 'listing_id'];

        if (self::hasPhotos()) {
            $columns[] = 'photos';
        }

        $row = DB::table('client_briefs')->where('id', $id)->first($columns);

        // Someone else's looks exactly like one that is not there.
        if ($row === null || ! self::mayUse($user, $row, $agentId)) {
            throw new Refusal('There is no lead with that id.');
        }

        if ($row->kind !== 'seller') {
            throw new Refusal('That lead is a buyer\'s. Only a seller\'s lead can start a prepared listing.');
        }

        if ($row->listing_id !== null && self::stillThere((int) $row->listing_id)) {
            throw new Refusal('That lead was already made into a listing.');
        }

        $profile = json_decode((string) $row->profile, true);
        $photos = self::hasPhotos() ? json_decode((string) ($row->photos ?? ''), true) : null;

        return [
            'id' => (int) $row->id,
            'profile' => is_array($profile) ? $profile : [],
            'photos' => is_array($photos) ? array_values(array_filter($photos, 'is_string')) : [],
        ];
    }

    /** The listing is there: not deleted, and not removed from the site. A lead whose listing is gone can be listed again. */
    public static function stillThere(int $listingId): bool
    {
        return DB::table('listings')->leftJoin('properties', 'properties.id', '=', 'listings.property_id')
            ->where('listings.id', $listingId)->whereNull('listings.deleted_at')
            ->where(fn ($alive) => $alive->whereNull('properties.status')->orWhere('properties.status', '!=', 'deleted'))
            ->exists();
    }

    private static function hasPhotos(): bool
    {
        return self::$hasPhotos ??= Schema::hasColumn('client_briefs', 'photos');
    }

    /** An admin: any lead. Anyone else: their own, by account or by agent row. */
    private static function mayUse(User $user, object $row, ?int $agentId): bool
    {
        if ($user->role?->name === 'admin') {
            return true;
        }

        return (int) $row->user_id === $user->id || ($agentId !== null && $row->agent_id !== null && (int) $row->agent_id === $agentId);
    }
}
