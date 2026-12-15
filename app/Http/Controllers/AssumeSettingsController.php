<?php

namespace App\Http\Controllers;

use App\Services\Listing\AssumeFinanceSettings;
use Illuminate\Http\Request;

/**
 * The site's home-loan rates (AssumeFinanceSettings): Pasalo estimates, the listing page's calculator, ASA-GPT and
 * Claude's loan calculator all price with them.
 *
 * `config()` is public: the listing page and the listing wizard's live preview need the same numbers the server
 * computes with. It answers the rates in force today (after the Pag-IBIG promotion's end date, its regular rate).
 * The admin form reads and writes the values as saved.
 */
class AssumeSettingsController extends Controller
{
    public function __construct(private AssumeFinanceSettings $settings)
    {
    }

    /** Public: the rates the site is pricing with today. */
    public function config()
    {
        return response()->json($this->settings->settings());
    }

    /** Admin: the values as saved, for the settings form, plus whether the Pag-IBIG promotion is still on. */
    public function show()
    {
        return response()->json([...$this->settings->stored(), 'pagibig_promo_active' => $this->settings->settings()['pagibig_promo_active']]);
    }

    /** Admin: update them. Values are clamped by the service on the way in and out. */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'bank_rate_pct' => 'required|numeric|min:0|max:30',
            'bank_term_years' => 'required|integer|min:1|max:40',
            'pagibig_rate_pct' => 'required|numeric|min:0|max:30',
            'pagibig_term_years' => 'required|integer|min:1|max:40',
            'pagibig_promo_ends_on' => 'sometimes|nullable|date_format:Y-m-d',
            'pagibig_regular_rate_pct' => 'sometimes|numeric|min:0|max:30',
            'pagibig_max_loan' => 'required|numeric|min:0',
            'dti_ratio' => 'required|numeric|min:0.10|max:0.60',
        ]);

        $this->settings->saveSettings($validated);

        return $this->show();
    }
}
