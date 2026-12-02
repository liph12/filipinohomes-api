<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ListingDraft;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\McpCapabilities\McpSwitchAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Admin: the switch that lets Claude prepare listings (System Settings > AI access), and how much it is
 * being used. Admin role only, see routes/api.php. What a prepared listing is, and what the switch does:
 * docs/mcp.md, "Prepared listings". Turning the switch off takes nothing away from the people who already
 * have one prepared: they finish it, or it expires.
 */
class McpDraftSwitchController extends Controller
{
    /** GET /admin/mcp-drafts: the switch, and how many there are. */
    public function show(): JsonResponse
    {
        return $this->state() ?? $this->notReady();
    }

    /** PUT /admin/mcp-drafts: set the switch to off, admins or on. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(DraftSwitch::MODES)]]);

        // Before the migration has run on this server there is nowhere to keep one: the switch stays where it was.
        if (! Schema::hasTable('listing_drafts')) {
            return $this->notReady();
        }

        $from = DraftSwitch::mode();

        DraftSwitch::set($data['mode']);

        if ($from !== $data['mode']) {
            McpSwitchAudit::record($request->user(), 'Claude prepares listings', DraftSwitch::KEY, $from, $data['mode']);
        }

        return $this->state() ?? $this->notReady();
    }

    private function state(): ?JsonResponse
    {
        if (! Schema::hasTable('listing_drafts')) {
            return null;
        }

        return response()->json([
            'mode' => DraftSwitch::mode(),
            'counts' => [
                'open' => ListingDraft::query()->where('status', ListingDraft::OPEN)->where('expires_at', '>', now())->count(),
                'made_7d' => ListingDraft::query()->where('created_at', '>=', now()->subDays(7))->count(),
                'published_30d' => ListingDraft::query()->where('status', ListingDraft::PUBLISHED)->where('published_at', '>=', now()->subDays(30))->count(),
            ],
        ]);
    }

    /** This server has not been set up for prepared listings yet (the website can be ahead of the API). */
    private function notReady(): JsonResponse
    {
        return response()->json(['message' => 'Prepared listings are not set up on this server yet.'], 404);
    }
}
