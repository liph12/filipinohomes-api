<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\AssumeDetail;
use App\Models\Listing;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\ListingChangeReader;
use App\Services\AiActions\Preview;
use App\Services\Listing\ListingPriceChanger;
use App\Services\Listing\ListingStatusChanger;
use App\Services\Listing\ListingVisibilityChanger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One change to one of an agent's own listings that Claude prepared and the agent confirms on the website (docs/mcp.md,
 * "Changes"): marking it sold, rented, leased or active again, making it public or private, or changing its price. Each is
 * one of the website's own buttons, and what is done is that button's own service (ListingStatusChanger,
 * ListingVisibilityChanger, ListingPriceChanger): the same audit, the same effects, the same rules. One change at a time, so
 * a confirm is exactly one button.
 *
 * The payload says which: `['change' => 'status', 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => ?]`,
 * `['change' => 'visibility', 'visibility' => 'private']` or `['change' => 'price', 'price' => 4800000]`. The record is the
 * listing (record_type listing_status, listing_visibility or listing_price), so a newer change of the same kind for the same
 * listing replaces the older one, and different kinds wait side by side.
 *
 * Who may confirm it: an agent or team leader, for a listing that is theirs (ListingPolicy::update).
 */
final class ListingChangeAction implements ActionKind
{
    public const KEY = 'listing_change';

    /** What the remark's row is called; the tool's answer never repeats what it says. */
    public const REMARK = 'Remark';

    public function __construct(
        private readonly ListingChangeReader $reader,
        private readonly ListingStatusChanger $status,
        private readonly ListingVisibilityChanger $visibility,
        private readonly ListingPriceChanger $price,
    ) {}

    public static function key(): string
    {
        return self::KEY;
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        $name = DB::table('listings')->where('id', $action->record_id)->value('name');

        return $this->summary((array) $action->payload, $name === null ? 'a listing' : '"'.$name.'"');
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        $payload = (array) $action->payload;
        $role = McpRole::of($person) ?? McpRole::Agent;
        $facts = $this->reader->facts((int) $action->record_id);
        $blocked = $this->reader->refusal($facts, $payload, $person);
        $confirm = $this->confirmLabel($payload);

        if ($facts === null) {
            return new Preview('Change a listing', ['type' => 'listing', 'label' => 'A listing that no longer exists', 'link' => null], [], [], $confirm, $blocked);
        }

        if (! $this->reader->owns($facts, $person)) {
            return new Preview('Change a listing', ['type' => 'listing', 'label' => 'A listing that is not yours', 'link' => null], [], [], $confirm, $blocked);
        }

        return new Preview(
            $this->summary($payload, '"'.$facts->name.'"'),
            ['type' => 'listing', 'label' => (string) $facts->name, 'link' => $this->reader->listed($facts) ? McpLinks::listing((string) $facts->slug) : McpLinks::listingEdit($role, (int) $facts->id)],
            $this->changes($facts, $payload),
            $blocked === null ? $this->consequences($facts, $payload) : [],
            $confirm,
            $blocked,
        );
    }

    /**
     * What decides the outcome, for the kind of change it is: the values the page shows before and after (the status, the day
     * and the remark; the visibility; the price, and the review state and category that the price change and its rule depend
     * on), and who owns it and whether they are active. Not the listing's `updated_at`: the hourly rotation stamps it on public
     * listings, and a page that says "changed" for nothing is a page nobody reads.
     */
    public function fingerprint(McpPendingAction $action): string
    {
        $payload = (array) $action->payload;
        $facts = $this->reader->facts((int) $action->record_id);

        if ($facts === null) {
            return hash('sha256', 'listing_change|gone|'.$action->record_id);
        }

        $atStake = match ($payload['change'] ?? null) {
            ListingChangeReader::STATUS => [$facts->status, ListingChangeReader::day($facts->status_change_date) ?? '-', isset($payload['status_remark']) ? md5((string) $facts->status_remark) : '-'],
            ListingChangeReader::VISIBILITY => [$facts->visibility],
            ListingChangeReader::PRICE => [number_format((float) $facts->price, 2, '.', ''), (string) $facts->verification_status, (string) $facts->category_id],
            default => [],
        };

        return hash('sha256', implode('|', ['listing_change', $payload['change'] ?? '-', $facts->id, $facts->agent_id, $facts->agent_status, $facts->agent_deleted_at === null ? 'agent' : 'agent-removed', ...$atStake]));
    }

    /**
     * An agent or team leader, for a listing that is theirs: ListingPolicy::update is the owner's (or an admin's, and this is not
     * an admin's change). The policy is a join of two columns (the listing's agent, that agent's user), so it is read from those
     * two instead of loading the listing. A listing that is gone is the page's to say, not a right the person lacks.
     */
    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        $role = McpRole::of($person);

        if ($role !== McpRole::Agent && $role !== McpRole::TeamLeader) {
            return false;
        }

        $facts = $this->reader->facts((int) $action->record_id);

        return $facts === null || $this->reader->owns($facts, $person);
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        $payload = (array) $action->payload;

        // Read again under a lock: everything the page showed as blocked is checked once more, on the listing as it is now.
        $facts = $this->reader->facts((int) $action->record_id, lock: true);
        $refusal = $this->reader->refusal($facts, $payload, $person);

        if ($refusal !== null) {
            throw new ActionRefused($refusal);
        }

        // Loaded as the website's own endpoint loads it (route-model binding), and changed by that endpoint's own service.
        $listing = Listing::query()->find($facts->id) ?? throw new ActionRefused('This listing no longer exists, so it cannot be changed.');
        $reopensReview = ($payload['change'] ?? null) === ListingChangeReader::PRICE && in_array($facts->verification_status, ['verified', 'fully_verified'], true);

        switch ($payload['change']) {
            case ListingChangeReader::STATUS:
                $data = ['status' => $payload['status'], 'status_change_date' => $payload['status_change_date']];

                if (isset($payload['status_remark'])) {
                    $data['status_remark'] = $payload['status_remark'];
                }

                $this->status->change($listing, $data, $person);

                break;
            case ListingChangeReader::VISIBILITY:
                $this->visibility->change($listing, $payload['visibility'], $person);

                break;
            default:
                $this->price->change($listing, ['price' => $payload['price']], $person);
        }

        $after = $this->reader->facts((int) $facts->id) ?? $facts;
        $name = '"'.$after->name.'"';
        $message = match ($payload['change']) {
            ListingChangeReader::STATUS => $payload['status'] === 'active' ? $name.' is marked active again.' : $name.' is now marked '.$payload['status'].'.',
            ListingChangeReader::VISIBILITY => $name.' is now '.$payload['visibility'].'.',
            default => 'The price of '.$name.' is now '.ListingChangeReader::peso($payload['price']).'.'.($reopensReview && $after->verification_status === 'pending_review' ? ' It is back in review.' : ''),
        };

        // Where it can be seen: its page while the website lists it, else the agent's own list opened on it.
        if ($this->reader->listed($after)) {
            return ['message' => $message, 'link' => McpLinks::listing((string) $after->slug), 'link_label' => 'Open the listing'];
        }

        $code = trim((string) $after->code);

        return ['message' => $message, 'link' => McpLinks::myListings($code !== '' && mb_strlen($code) <= 80 ? ['search' => $code] : []), 'link_label' => 'Open my listings'];
    }

    /** @param  array<string, mixed>  $payload */
    private function summary(array $payload, string $listing): string
    {
        return match ($payload['change'] ?? null) {
            ListingChangeReader::STATUS => ($payload['status'] ?? '') === 'active' ? 'Mark '.$listing.' as active again' : 'Mark '.$listing.' as '.($payload['status'] ?? ''),
            ListingChangeReader::VISIBILITY => 'Make '.$listing.' '.($payload['visibility'] ?? ''),
            ListingChangeReader::PRICE => 'Change the price of '.$listing.' to '.ListingChangeReader::peso($payload['price'] ?? 0),
            default => 'Change '.$listing,
        };
    }

    /** @param  array<string, mixed>  $payload */
    private function confirmLabel(array $payload): string
    {
        return match ($payload['change'] ?? null) {
            ListingChangeReader::STATUS => ($payload['status'] ?? '') === 'active' ? 'Mark as active' : 'Mark as '.($payload['status'] ?? 'closed'),
            ListingChangeReader::VISIBILITY => 'Make '.($payload['visibility'] ?? 'public'),
            default => 'Change price',
        };
    }

    /**
     * Before and after, in words.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{label: string, before: string|null, after: string|null}>
     */
    private function changes(object $facts, array $payload): array
    {
        switch ($payload['change'] ?? null) {
            case ListingChangeReader::STATUS:
                $rows = [['label' => 'Status', 'before' => ucfirst((string) $facts->status), 'after' => ucfirst((string) ($payload['status'] ?? ''))]];
                $before = ListingChangeReader::day($facts->status_change_date);
                $after = ListingChangeReader::day($payload['status_change_date'] ?? null);

                if ($before !== $after) {
                    $rows[] = ['label' => 'Date', 'before' => $before === null ? 'Not set' : self::say($before), 'after' => $after === null ? 'Not set' : self::say($after)];
                }

                // All of it: what the person presses the button on is what is saved, so nothing is cut from what they read.
                if (isset($payload['status_remark']) && (string) $facts->status_remark !== (string) $payload['status_remark']) {
                    $rows[] = ['label' => self::REMARK, 'before' => trim((string) $facts->status_remark) === '' ? 'No remark' : (string) $facts->status_remark, 'after' => (string) $payload['status_remark']];
                }

                return $rows;
            case ListingChangeReader::VISIBILITY:
                return [['label' => 'Visibility', 'before' => ucfirst((string) $facts->visibility), 'after' => ucfirst((string) ($payload['visibility'] ?? ''))]];
            default:
                return [['label' => 'Price', 'before' => ListingChangeReader::peso($facts->price), 'after' => ListingChangeReader::peso($payload['price'] ?? 0)]];
        }
    }

    /**
     * What follows from it by the website's own rules, from the listing as it is now.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function consequences(object $facts, array $payload): array
    {
        $listed = $this->reader->listed($facts);
        $lines = [];

        switch ($payload['change'] ?? null) {
            case ListingChangeReader::STATUS:
                $status = (string) ($payload['status'] ?? '');

                if ($status === 'active') {
                    $lines[] = $listed
                        ? 'The listing shows as available again on the public site, among the available listings.'
                        : $this->notListed($facts, 'so visitors do not see the change');

                    if ($this->reader->closed($facts)) {
                        $lines[] = 'It stops counting as a closed deal in the dashboards and reports.';
                    }

                    break;
                }

                $lines[] = $listed
                    ? 'The listing stays on the public site, shown as '.$status.', after the available listings in the search results.'
                    : $this->notListed($facts, 'so visitors do not see the change');

                $day = ListingChangeReader::day($payload['status_change_date'] ?? null);
                $lines[] = 'It counts as a closed deal on '.($day === null ? 'that day' : self::say($day)).' in the dashboards and reports.';

                if ($day !== null && $day > Carbon::now('Asia/Manila')->format('Y-m-d')) {
                    $lines[] = 'That day has not come yet.';
                }

                break;
            case ListingChangeReader::VISIBILITY:
                if (($payload['visibility'] ?? '') === 'private') {
                    // ListingController::show: a private listing's page is for its owner and the staff, and a 403 for everyone else.
                    $lines[] = $listed
                        ? 'The listing leaves the website\'s searches, lists and sitemap, and visitors can no longer open its page: only you and the company\'s staff can.'
                        : $this->notListed($facts, 'so this changes nothing for visitors');
                    $lines[] = 'You still see it in My Listings, and can make it public again.';

                    break;
                }

                if ($facts->agent_status !== 'active' || $facts->agent_deleted_at !== null) {
                    $lines[] = 'Your agent account is not active, so the website keeps it off its searches and lists until it is.';

                    break;
                }

                $lines[] = 'The listing is on the website\'s searches, lists and sitemap again.';

                if ($this->reader->closed($facts)) {
                    $lines[] = 'It is marked '.$facts->status.', so it shows as '.$facts->status.', after the available listings.';
                }

                break;
            default:
                $verified = ['verified' => 'Verified', 'fully_verified' => 'Fully Verified'][(string) $facts->verification_status] ?? null;

                // Listing::reopenReviewOnAgentPriceChange: the owning agent changing the price of a Verified listing.
                if ($verified !== null) {
                    $lines[] = 'This listing is '.$verified.'. Changing its price sends it back for review: it will show as Pending review and lose its '.$verified.' status until an auditor checks it again.';
                }

                $lines[] = $listed
                    ? 'The new price shows on the listing\'s page and in the website\'s searches.'
                    : $this->notListed($facts, 'so the new price is not shown there yet');

                if ($facts->category === AssumeDetail::CATEGORY_NAME) {
                    $lines[] = 'For an assume listing the price is only the cash-out the buyer pays up front.';
                }
        }

        return $lines;
    }

    /** Why the public site does not show it now, and what follows from that for the change. */
    private function notListed(object $facts, string $so): string
    {
        $why = $facts->visibility !== 'public' ? 'it is private' : 'its agent is not active';

        return 'The listing is not on the public site now ('.$why.'), '.$so.'.';
    }

    /** A day as the dashboards write it. */
    private static function say(string $day): string
    {
        return Carbon::createFromFormat('Y-m-d', $day, 'UTC')->format('M j, Y');
    }
}
