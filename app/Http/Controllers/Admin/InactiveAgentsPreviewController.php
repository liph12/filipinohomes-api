<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agent\InactiveAgentsPreviewService as Preview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin: how many agents would be hidden under a "not seen for N days" rule, and what goes with them (public listings, profile
 * pages, inquiries). A read-only dry run: nothing here changes an agent. Admin role only, see routes/api.php.
 *
 *   GET /admin/inactive-agents/preview?days=&region=&has_listings=1|0&q=&sort=&dir=&page=&per_page=
 *   GET /admin/inactive-agents/export?days=&region=&has_listings=&q=&sort=&dir=      CSV
 */
class InactiveAgentsPreviewController extends Controller
{
    public function __construct(private readonly Preview $preview) {}

    public function show(Request $request): JsonResponse
    {
        $v = $this->validated($request);

        return response()->json($this->preview->preview(Preview::clampDays($v['days'] ?? 30), $v));
    }

    public function export(Request $request): StreamedResponse
    {
        $v = $this->validated($request);
        $days = Preview::clampDays($v['days'] ?? 30);
        $rows = $this->preview->exportRows($days, $v);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Agent', 'Region', 'Team', 'Last seen', 'Never signed in', 'Public listings', 'Inquiries (30 days)', 'Inquiries (90 days)', 'Open inquiries', 'Unanswered', 'LR status'], ',', '"', '\\');

            foreach ($rows as $r) {
                fputcsv($out, array_map([self::class, 'cell'], [
                    $r['name'], $r['region_label'] ?? 'No region', $r['team'] ?? '', $r['last_seen_at'] ?? '', $r['never_signed_in'] ? 'yes' : 'no',
                    $r['listings'], $r['inquiries_30d'], $r['inquiries_90d'], $r['open_inquiries'], $r['unanswered_inquiries'], $r['lr_status'] ?? '',
                ]), ',', '"', '\\');
            }

            fclose($out);
        }, "inactive-agents-{$days}-days.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'days' => 'sometimes|integer|min:'.Preview::MIN_DAYS.'|max:'.Preview::MAX_DAYS,
            'region' => 'sometimes|nullable|string|max:32',
            'has_listings' => 'sometimes|nullable|in:0,1',
            'q' => 'sometimes|nullable|string|max:100',
            'sort' => 'sometimes|nullable|in:'.implode(',', Preview::SORTS),
            'dir' => 'sometimes|nullable|in:asc,desc',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:5|max:100',
        ]);
    }

    /** A spreadsheet runs a cell that starts with = + - @ as a formula; names are typed by agents, so such a cell is made text. */
    public static function cell(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
