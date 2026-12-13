<?php

namespace App\Services\Reports\Executive\SoldClaims;

use App\Services\Listing\SoldClaimPrompts;
use App\Services\Reports\Executive\MetricEngine;
use App\Services\Reports\Executive\ReportQueries;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\RowHydrator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * "Said it's sold, still listed" — one row per listing an agent-side reply
 * called sold (tier strong) or reserved (medium) in the dates, and that is
 * still not marked sold / rented / leased.
 *
 * The rows are claims.sold_unmarked / claims.reserved_unmarked themselves
 * (MetricEngine::source()), so the list's total is the tile's number. Each row
 * shows the latest claim, the conversations it was said in (opened in a new
 * tab from the page) and the leads that still arrived after it. Read-only:
 * nothing here changes a listing.
 *
 * The agent can answer My Listings' "is it sold?" with "Still available"
 * (SoldClaimPrompts). An answered claim leaves the count and the rows above,
 * but not the page: `answered` lists those listings with who answered and
 * when, so an agent's own answer can never make a claim simply disappear.
 */
final class SoldClaimReport
{
    public const MAX_PER_PAGE = 200;

    private const CONVERSATIONS = 5;

    /** The most "Agent says still available" rows shown under the list. */
    private const ANSWERED = 25;

    public function __construct(
        private readonly MetricEngine $engine,
        private readonly ReportQueries $q,
        private readonly RowHydrator $rows,
    ) {}

    public function page(ReportRange $range, Carbon $now, string $tier, array $filters, int $page = 1, int $perPage = 25): array
    {
        $metric = $tier === 'medium' ? 'claims.reserved_unmarked' : 'claims.sold_unmarked';
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);

        [$base] = $this->engine->source($metric, $range, $now, $filters);
        $total = (int) (clone $base)->distinct()->count('listings.id');

        $ids = (clone $base)
            ->selectRaw('listings.id as id, MAX(sc.said_at) as last_said')
            ->groupBy('listings.id')
            ->orderByDesc('last_said')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $claims = $ids === [] ? collect() : (clone $base)
            ->whereIn('listings.id', $ids)
            ->leftJoin('users as sc_speaker', 'sc_speaker.id', '=', 'sc.speaker_user_id')
            ->leftJoin('users as sc_client', 'sc_client.id', '=', 'sc.client_user_id')
            ->orderByDesc('sc.said_at')
            ->orderByDesc('sc.id')
            ->get([
                'sc.id', 'sc.listing_id', 'sc.chat_id', 'sc.tier', 'sc.phrase', 'sc.snippet', 'sc.said_at',
                'sc.speaker_user_id', 'sc.speaker_role', 'sc_speaker.name as speaker_name', 'sc_client.name as client_name',
            ])
            ->groupBy('listing_id');

        $after = $this->engine->group('claims.inquiries_after', 'listing', $range, $now, $filters);
        $details = $this->q->listingDetails($ids);

        $rows = [];
        foreach ($ids as $id) {
            $d = $details->get($id);
            $own = $claims->get($id) ?? collect();
            $latest = $own->first();
            if ($d === null || $latest === null) {
                continue;
            }
            $rows[] = [
                'listing' => $this->rows->listingCell($d->id, $d->name, $d->slug, $d->code, $d->featured_photo),
                'place' => $this->rows->place($d->city, $d->province),
                'status' => $d->status,
                'price' => $d->price !== null ? (float) $d->price : null,
                'agent' => $this->rows->agentCell($d->agent_id, $d->agent_first_name, $d->agent_last_name, $d->agent_user_name, $d->agent_avatar, $d->agent_user_avatar),
                'claim' => [
                    'said_at' => Carbon::parse((string) $latest->said_at, 'UTC')->setTimezone(ReportRange::TZ)->toIso8601String(),
                    'tier' => $latest->tier,
                    'phrase' => $latest->phrase,
                    'snippet' => $latest->snippet,
                    'speaker' => ['id' => (int) $latest->speaker_user_id, 'name' => $latest->speaker_name, 'role' => $latest->speaker_role],
                ],
                'claims' => $own->count(),
                'conversations' => $own->unique('chat_id')->take(self::CONVERSATIONS)->map(fn ($c) => [
                    'chat_id' => (int) $c->chat_id,
                    'type' => 'listing',
                    'listing_name' => $d->name,
                    'client_name' => $c->client_name,
                ])->values()->all(),
                'inquiries_after' => $after[(string) $id] ?? 0,
                'filters' => ['listing_id' => $id],
            ];
        }

        return [
            'tier' => $tier,
            'metric' => $metric,
            'range' => $range->toArray(),
            'filters' => (object) $filters,
            'summary' => [
                'strong' => $this->engine->value('claims.sold_unmarked', $range, $now, $filters),
                'medium' => $this->engine->value('claims.reserved_unmarked', $range, $now, $filters),
                'inquiries_after' => $this->engine->value('claims.inquiries_after', $range, $now, $filters),
            ],
            'rows' => $rows,
            'answered' => $this->answered($range, $tier, $filters, $base),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Listings whose claim (said in the dates, this tier) the agent answered "Still available" about, and that have
     * no claim still standing: newest answer first.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    private function answered(ReportRange $range, string $tier, array $filters, Builder $open): array
    {
        // The answer's columns come with a migration run by hand after the code is live: until then, no answers.
        if (! SoldClaimPrompts::canDismiss()) {
            return ['total' => 0, 'rows' => []];
        }

        $claims = $this->q->applyFilters($this->q->claims($range, $tier, answered: true), $filters)
            ->leftJoin('users as sc_by', 'sc_by.id', '=', 'sc.dismissed_by')
            ->orderByDesc('sc.dismissed_at')
            ->orderByDesc('sc.id')
            ->limit(500)
            ->get(['sc.listing_id', 'sc.phrase', 'sc.snippet', 'sc.said_at', 'sc.dismissed_at', 'sc_by.name as answered_by'])
            ->unique('listing_id');

        if ($claims->isEmpty()) {
            return ['total' => 0, 'rows' => []];
        }

        $ids = $claims->pluck('listing_id')->map(fn ($id) => (int) $id)->all();
        // Said sold AGAIN after the answer: that listing is back in the rows above, not here.
        $stillOpen = (clone $open)->whereIn('listings.id', $ids)->distinct()->pluck('listings.id')->map(fn ($id) => (int) $id)->all();
        $claims = $claims->reject(fn ($c) => in_array((int) $c->listing_id, $stillOpen, true))->values();
        $shown = $claims->take(self::ANSWERED);
        $details = $this->q->listingDetails($shown->pluck('listing_id')->map(fn ($id) => (int) $id)->all());

        $rows = [];
        foreach ($shown as $c) {
            $d = $details->get((int) $c->listing_id);
            if ($d === null) {
                continue;
            }
            $rows[] = [
                'listing' => $this->rows->listingCell($d->id, $d->name, $d->slug, $d->code, $d->featured_photo),
                'agent' => $this->rows->agentCell($d->agent_id, $d->agent_first_name, $d->agent_last_name, $d->agent_user_name, $d->agent_avatar, $d->agent_user_avatar),
                'status' => $d->status,
                'claim' => [
                    'said_at' => Carbon::parse((string) $c->said_at, 'UTC')->setTimezone(ReportRange::TZ)->toIso8601String(),
                    'phrase' => $c->phrase,
                    'snippet' => $c->snippet,
                ],
                'answered_at' => Carbon::parse((string) $c->dismissed_at, 'UTC')->setTimezone(ReportRange::TZ)->toIso8601String(),
                'answered_by' => $c->answered_by,
            ];
        }

        return ['total' => $claims->count(), 'rows' => $rows];
    }
}
