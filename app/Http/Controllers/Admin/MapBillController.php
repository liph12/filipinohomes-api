<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Maps\MapCost;
use App\Services\Maps\MapProviderAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * System Settings > Listing Map Provider > Bills: the Google Cloud payments an admin types in (for example the
 * "Payment received" email), each set beside what our own code is estimated to have used that month. Admin only.
 */
class MapBillController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->rows()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $id = DB::table('map_bills')->insertGetId($data + ['created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        MapProviderAudit::record($request->user(), 'bill_added', 'Listing Map Provider: payment of US$'.number_format((float) $data['amount_usd'], 2).' on '.$data['paid_on'].' added.', [], $data);

        return response()->json(['data' => $this->rows(), 'id' => $id], 201);
    }

    public function update(Request $request, int $bill): JsonResponse
    {
        $row = DB::table('map_bills')->where('id', $bill)->first();
        abort_if($row === null, 404);

        $data = $this->validated($request, $bill);
        $old = collect((array) $row)->only(array_keys($data))->all();
        DB::table('map_bills')->where('id', $bill)->update($data + ['updated_at' => now()]);

        MapProviderAudit::record($request->user(), 'bill_edited', 'Listing Map Provider: payment of '.$row->paid_on.' edited.', $old, $data);

        return response()->json(['data' => $this->rows()]);
    }

    public function destroy(Request $request, int $bill): JsonResponse
    {
        $row = DB::table('map_bills')->where('id', $bill)->first();
        abort_if($row === null, 404);

        DB::table('map_bills')->where('id', $bill)->delete();
        MapProviderAudit::record($request->user(), 'bill_deleted', 'Listing Map Provider: payment of US$'.number_format((float) $row->amount_usd, 2).' on '.$row->paid_on.' deleted.', (array) $row, []);

        return response()->json(['data' => $this->rows()]);
    }

    private function validated(Request $request, ?int $ignore = null): array
    {
        $data = $request->validate([
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'amount_usd' => 'required|numeric|min:0.01|max:10000000',
            'period_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'reference' => ['nullable', 'string', 'max:64', Rule::unique('map_bills', 'reference')->ignore($ignore)],
            'note' => 'nullable|string|max:500',
        ]);

        return [
            'paid_on' => $data['paid_on'],
            'amount_usd' => round((float) $data['amount_usd'], 2),
            'period_month' => $data['period_month'] ?? null,
            'reference' => ($data['reference'] ?? '') !== '' ? trim($data['reference']) : null,
            'note' => ($data['note'] ?? '') !== '' ? trim($data['note']) : null,
        ];
    }

    /** Newest first, each with our estimate for its month and the part we cannot account for. */
    private function rows(): array
    {
        return DB::table('map_bills')->orderByDesc('paid_on')->orderByDesc('id')->get()->map(function ($b) {
            $estimate = $b->period_month ? MapCost::monthEstimate($b->period_month.'-01')['cost'] : null;

            return [
                'id' => (int) $b->id,
                'paid_on' => $b->paid_on,
                'amount_usd' => (float) $b->amount_usd,
                'period_month' => $b->period_month,
                'reference' => $b->reference,
                'note' => $b->note,
                'our_estimate_usd' => $estimate,
                'unexplained_usd' => $estimate === null ? null : round((float) $b->amount_usd - $estimate, 2),
            ];
        })->all();
    }
}
