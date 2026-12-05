<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Reports\Digest\DigestSettingsAudit;
use App\Services\Reports\Digest\MorningBriefSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Admin: the morning brief and urgent alerts settings (System Settings > "Morning brief and alerts"): each on or off and
 * the Manila time of the brief. Admin role only, see routes/api.php.
 */
class MorningBriefController extends Controller
{
    public function __construct(private readonly MorningBriefSettings $settings) {}

    /** GET /admin/morning-brief/settings */
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    /** PUT /admin/morning-brief/settings */
    public function update(Request $request): JsonResponse
    {
        $before = $this->settings->settings();
        $after = $this->settings->save($request->validate([
            'enabled' => 'required|boolean',
            'alerts_enabled' => 'required|boolean',
            'send_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]));

        DigestSettingsAudit::record($request->user(), 'Morning brief and alerts', 'morning_brief_settings', $before, $after);

        return response()->json($this->state());
    }

    /** POST /admin/morning-brief/test: a sample brief to the CALLING admin only (never an arbitrary address). */
    public function test(Request $request): JsonResponse
    {
        $email = $request->user()?->email;

        if (! $email) {
            return response()->json(['message' => 'Your account has no email address.'], 422);
        }

        $exit = Artisan::call('reports:send-morning-brief', ['email' => $email]);

        // What went wrong (a mail server's reply can name the sending account) stays in the server log.
        return $exit === 0
            ? response()->json(['message' => "A sample was sent to {$email}."])
            : response()->json(['message' => 'Send failed — check the server logs.'], 500);
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return $this->settings->settings() + [
            // What the server allows to leave (config/digests.php): off, whitelist or live.
            'send_mode' => (string) config('digests.send_mode', 'off'),
        ];
    }
}
