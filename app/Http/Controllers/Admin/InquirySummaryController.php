<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Reports\Digest\DigestSettingsAudit;
use App\Services\Reports\Digest\InquirySummaryRecipients;
use App\Services\Reports\Digest\InquirySummarySettings;
use App\Support\OfficeRegionMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;

/**
 * Admin: the daily inquiry summary's settings (System Settings > "Daily inquiry summary"): on or off, the Manila time, and
 * the extra addresses for each office region, with who each region's secretaries are, so a region nobody would be sent
 * to shows before it goes live. Admin role only, see routes/api.php.
 */
class InquirySummaryController extends Controller
{
    public function __construct(
        private readonly InquirySummarySettings $settings,
        private readonly InquirySummaryRecipients $recipients,
    ) {}

    /** GET /admin/inquiry-summary/settings */
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    /** PUT /admin/inquiry-summary/settings */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'send_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'team_leaders' => 'sometimes|boolean',
            'extra_recipients' => 'present|array',
            'extra_recipients.*' => 'array|max:'.InquirySummarySettings::MAX_EXTRA,
            'extra_recipients.*.*' => ['email:rfc', 'max:190', fn (string $attribute, mixed $value, \Closure $fail) => filter_var($value, FILTER_VALIDATE_EMAIL) === false ? $fail('That is not an email address a summary can be sent to.') : null],
        ]);

        foreach (array_keys($validated['extra_recipients']) as $region) {
            if (! is_string($region) || ! OfficeRegionMap::isValid($region)) {
                throw ValidationException::withMessages(['extra_recipients' => "'{$region}' is not an office region."]);
            }
        }

        // The summary names clients, agents and listings: where the company has said which domains an extra address may be on, it is held to them.
        $domains = (array) config('digests.extra_domains', []);

        if ($domains !== []) {
            foreach ($validated['extra_recipients'] as $emails) {
                foreach ($emails as $email) {
                    if (! in_array(strtolower((string) substr(strrchr((string) $email, '@'), 1)), $domains, true)) {
                        throw ValidationException::withMessages(['extra_recipients' => "{$email} is not on an allowed domain (".implode(', ', $domains).').']);
                    }
                }
            }
        }

        $before = $this->settings->settings();
        $after = $this->settings->save($validated);

        DigestSettingsAudit::record($request->user(), 'Daily inquiry summary', 'inquiry_summary_settings', $before, $after);

        return response()->json($this->state());
    }

    /**
     * POST /admin/inquiry-summary/test: one sample to the CALLING admin only (never an arbitrary address: the button
     * cannot be used to mail third parties).
     */
    public function test(Request $request): JsonResponse
    {
        $email = $request->user()?->email;

        if (! $email) {
            return response()->json(['message' => 'Your account has no email address.'], 422);
        }

        $exit = Artisan::call('reports:send-inquiry-summaries', ['email' => $email]);

        if ($exit === 0) {
            return response()->json(['message' => "A sample was sent to {$email}."]);
        }

        // Only the one message that is the admin's to act on is passed on: the rest (a mail server's reply) stays in the log.
        return str_contains(Artisan::output(), 'no inquiries')
            ? response()->json(['message' => 'There were no inquiries in the last two weeks to make a sample from.'], 422)
            : response()->json(['message' => 'Send failed — check the server logs.'], 500);
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $settings = $this->settings->settings();

        return [
            'enabled' => $settings['enabled'],
            'send_time' => $settings['send_time'],
            // What the server allows to leave (config/digests.php): off, whitelist or live.
            'send_mode' => (string) config('digests.send_mode', 'off'),
            'team_leaders' => $settings['team_leaders'],
            // How many team leaders have an email address and a team: a number, never who.
            'team_leaders_count' => count($this->recipients->teamLeaders(false)),
            'extra_recipients' => (object) $settings['extra_recipients'],
            'regions' => array_map(fn (array $row): array => [
                'key' => $row['key'],
                'label' => $row['label'],
                'secretaries' => $row['secretaries'],
            ], $this->recipients->byRegion()),
        ];
    }
}
