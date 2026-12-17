<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Audit;
use App\Models\Setting;
use App\Services\Maps\MapBudget;
use App\Services\Maps\MapCost;
use App\Services\Maps\MapProviderAudit;
use App\Services\Maps\MapRisks;
use App\Services\Maps\MapServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * System Settings > Listing Map Provider: the usage record, prices, budget, history and the key check. Admin only.
 * Dollar figures are ESTIMATES from our own counts and the prices saved here (App\Services\Maps\MapCost).
 */
class MapAdminController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $today = now('Asia/Manila')->toDateString();
        $prices = MapCost::prices();

        $lines = MapCost::price(MapCost::monthly($from, $to), $prices);
        $byService = [];
        foreach ($lines as $line) {
            $s = $line['service'];
            $byService[$s] ??= ['service' => $s, 'label' => MapServices::SERVICES[$s] ?? $s, 'calls' => 0, 'free' => 0, 'billable' => 0, 'cost' => 0.0];
            foreach (['calls', 'free', 'billable', 'cost'] as $k) {
                $byService[$s][$k] += $line[$k];
            }
        }
        foreach ($byService as $s => $row) {
            $byService[$s]['cost'] = round($row['cost'], 2);
            $byService[$s]['price_per_1000'] = $prices[$s]['price_per_1000'] ?? 0;
        }

        $rows = Schema::hasTable('map_usage_days')
            ? DB::table('map_usage_days')->whereBetween('day', [$from, $to])
                ->selectRaw('day, service, feature, audience, side, outcome, SUM(calls) as calls')
                ->groupBy('day', 'service', 'feature', 'audience', 'side', 'outcome')->get()
            : collect();

        // A service's money is spread over its parts of the site and audiences in proportion to their calls.
        $perCall = fn (string $service) => ($byService[$service]['calls'] ?? 0) > 0 ? $byService[$service]['cost'] / $byService[$service]['calls'] : 0.0;
        $by = function (string $field, array $labels) use ($rows, $perCall) {
            $out = [];
            foreach ($rows as $r) {
                $k = $r->$field;
                $out[$k] ??= ['key' => $k, 'label' => $labels[$k] ?? $k, 'calls' => 0, 'cost' => 0.0, 'errors' => 0];
                $out[$k]['calls'] += (int) $r->calls;
                $out[$k]['cost'] += $perCall($r->service) * (int) $r->calls;
                if ($r->outcome === 'error') {
                    $out[$k]['errors'] += (int) $r->calls;
                }
            }
            foreach ($out as $k => $v) {
                $out[$k]['cost'] = round($v['cost'], 2);
            }
            usort($out, fn ($a, $b) => [$b['cost'], $b['calls']] <=> [$a['cost'], $a['calls']]);

            return $out;
        };

        $days = [];
        foreach ($rows as $r) {
            $days[$r->day] ??= ['day' => $r->day, 'calls' => 0, 'services' => []];
            $days[$r->day]['calls'] += (int) $r->calls;
            $days[$r->day]['services'][$r->service] = ($days[$r->day]['services'][$r->service] ?? 0) + (int) $r->calls;
        }
        ksort($days);

        $budget = MapBudget::state($today);
        $bills = DB::table('map_bills')->orderByDesc('paid_on')->orderByDesc('id')->first();

        return response()->json([
            'range' => ['from' => $from, 'to' => $to],
            'estimate_note' => 'Estimated from our own counts and the prices below. It is not Google\'s bill.',
            'totals' => [
                'calls' => (int) $rows->sum('calls'),
                'cost' => round(array_sum(array_column($byService, 'cost')), 2),
                'errors' => (int) $rows->where('outcome', 'error')->sum('calls'),
                'browser' => (int) $rows->where('side', 'browser')->sum('calls'),
                'server' => (int) $rows->where('side', 'server')->sum('calls'),
            ],
            'by_day' => array_values($days),
            'by_service' => array_values($byService),
            'by_feature' => $by('feature', MapServices::FEATURES),
            'by_audience' => $by('audience', MapServices::AUDIENCES),
            'month' => $budget,
            'spike' => MapBudget::spike($today),
            'latest_bill' => $bills === null ? null : $this->billLine($bills),
            'risks' => MapRisks::list(),
            'key_check' => MapRisks::keyCheck(),
            'settings' => [
                'prices' => $prices,
                'prices_reviewed_on' => MapCost::reviewedOn(),
                'budget' => MapBudget::config(),
                'services' => MapServices::SERVICES,
            ],
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        [$from, $to] = $this->range($request);

        return response()->streamDownload(function () use ($from, $to) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['day', 'service', 'feature', 'audience', 'side', 'outcome', 'calls']);
            if (Schema::hasTable('map_usage_days')) {
                DB::table('map_usage_days')->whereBetween('day', [$from, $to])->orderBy('day')->orderBy('service')->orderBy('feature')
                    ->each(fn ($r) => fputcsv($out, [$r->day, $r->service, $r->feature, $r->audience, $r->side, $r->outcome, $r->calls]));
            }
            fclose($out);
        }, "map-usage-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv']);
    }

    public function history(): JsonResponse
    {
        $rows = Audit::query()->where('source', MapProviderAudit::SOURCE)->orderByDesc('id')->limit(100)->get()
            ->map(fn (Audit $a) => [
                'id' => $a->id,
                'at' => $a->created_at?->toIso8601String(),
                'event' => $a->event,
                'description' => $a->description,
                'by' => $a->user_name,
                'role' => $a->user_role,
                'old' => $a->old_values,
                'new' => $a->new_values,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function prices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'services' => 'required|array',
            'services.*.price_per_1000' => 'required|numeric|min:0|max:1000',
            'services.*.free_per_month' => 'required|integer|min:0|max:100000000',
        ]);

        $old = MapCost::prices();
        $new = $old;
        foreach ($data['services'] as $service => $p) {
            if (isset($old[$service]) && ! in_array($service, MapServices::FREE, true)) {
                $new[$service] = ['price_per_1000' => round((float) $p['price_per_1000'], 4), 'free_per_month' => (int) $p['free_per_month']];
            }
        }

        if ($new !== $old) {
            Setting::set(MapCost::PRICES_KEY, json_encode(['services' => $new, 'reviewed_on' => now('Asia/Manila')->toDateString()]));
            MapProviderAudit::record($request->user(), 'prices_edited', 'Listing Map Provider: price table edited.', $old, $new);
        } elseif (MapCost::reviewedOn() === null) {
            // Saving the same figures still says "I checked them".
            Setting::set(MapCost::PRICES_KEY, json_encode(['services' => $new, 'reviewed_on' => now('Asia/Manila')->toDateString()]));
        }

        return response()->json(['prices' => MapCost::prices(), 'prices_reviewed_on' => MapCost::reviewedOn()]);
    }

    public function budget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'monthly_usd' => 'required|numeric|min:0|max:10000000',
            'levels' => 'required|array|min:1|max:6',
            'levels.*' => 'integer|min:1|max:300',
            'spike_factor' => 'required|numeric|min:1.5|max:50',
            'switch_at_limit' => 'required|boolean',
        ]);

        $old = MapBudget::config();
        MapBudget::save([
            'monthly_usd' => round((float) $data['monthly_usd'], 2),
            'levels' => array_values(array_unique(array_map('intval', $data['levels']))),
            'spike_factor' => (float) $data['spike_factor'],
            'switch_at_limit' => (bool) $data['switch_at_limit'],
        ]);
        $new = MapBudget::config();

        if ($new !== $old) {
            MapProviderAudit::record($request->user(), 'budget_edited', 'Listing Map Provider: monthly budget changed from US$'.number_format($old['monthly_usd'], 2).' to US$'.number_format($new['monthly_usd'], 2).'.', $old, $new);
        }

        return response()->json(['budget' => $new, 'month' => MapBudget::state()]);
    }

    /** Saves what the website's key check found (the website server runs the free probes and sends the result here). */
    public function keyCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'results' => 'required|array|min:1|max:20',
            'results.*.key' => 'required|in:browser,server',
            'results.*.service' => 'required|string|max:60',
            'results.*.accepted' => 'nullable|boolean',
        ]);

        $saved = ['checked_at' => now('Asia/Manila')->format('M j, Y g:i A'), 'results' => $data['results']];
        Setting::set(MapRisks::KEY_CHECK, json_encode($saved));

        $open = collect($data['results'])->where('accepted', true)->count();
        MapProviderAudit::record($request->user(), 'key_check_run', 'Listing Map Provider: key safety check run. '.($open === 0 ? 'Both keys refused every service we do not use.' : "$open service(s) are accepted that this site never uses."), [], $saved);

        return response()->json(['key_check' => MapRisks::keyCheck(), 'risks' => MapRisks::list()]);
    }

    private function billLine(object $bill): array
    {
        $estimate = $bill->period_month ? MapCost::monthEstimate($bill->period_month.'-01')['cost'] : null;

        return [
            'paid_on' => $bill->paid_on,
            'amount_usd' => (float) $bill->amount_usd,
            'period_month' => $bill->period_month,
            'our_estimate_usd' => $estimate,
            'unexplained_usd' => $estimate === null ? null : round((float) $bill->amount_usd - $estimate, 2),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $today = now('Asia/Manila')->toDateString();
        $to = min($request->input('to', $today), $today);
        $from = $request->input('from', substr($today, 0, 7).'-01');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (strtotime($to) - strtotime($from) > 366 * 86400) {
            $from = date('Y-m-d', strtotime($to.' -366 days'));
        }

        return [$from, $to];
    }
}
