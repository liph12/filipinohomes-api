<?php

namespace App\Services\Listing;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The site's home-loan rates: one place, edited by an admin (System Settings > Loan rates).
 *
 * Every monthly-payment figure reads from here so that one listing never shows three different monthly payments: the
 * Pasalo estimates (AssumeComputation), the listing page's calculator and its "Est. ₱/mo" (through the public
 * /assume-config), and ASA-GPT and Claude's loan calculator (AffordCommandService, CostCommandService,
 * InvestCommandService, and HomeLoan through them).
 *
 * The Pag-IBIG rate is a promotional one with an end date. From the day after `pagibig_promo_ends_on` (Manila time)
 * every reader gets `pagibig_regular_rate_pct` instead, with no one having to remember to change it.
 *
 * Stored as one JSON blob under a single `settings` key. Every value is CLAMPED on read, so a typo in the admin form
 * (700% instead of 7.00%) can't misprice the catalogue.
 *
 * ⚠️ Setting::get() is an uncached SELECT and these are read on public listing pages, so reads go through a short cache;
 * writes clear it. A read that fails (no settings table yet) answers with the defaults rather than an error.
 */
class AssumeFinanceSettings
{
    public const SETTINGS_KEY = 'assume_finance';
    private const CACHE_KEY = 'assume_finance_settings';
    private const CACHE_TTL = 300;

    public const DEFAULTS = [
        // Market bank rates sat around 7.7–7.8% when this was specified.
        'bank_rate_pct' => 7.75,
        'bank_term_years' => 20,
        // Pag-IBIG promotional rate, until pagibig_promo_ends_on.
        'pagibig_rate_pct' => 5.75,
        'pagibig_term_years' => 30,
        // The last day the promotional rate applies (Y-m-d, Manila); null = no end date.
        'pagibig_promo_ends_on' => '2026-12-31',
        // What Pag-IBIG charges once the promotion has ended.
        'pagibig_regular_rate_pct' => 6.25,
        // Pag-IBIG will not lend beyond this, so above it we show no estimate
        // rather than an impossible one.
        'pagibig_max_loan' => 10000000,
        // Lenders cap the monthly payment at roughly a third of gross income;
        // this drives the "income needed" line.
        'dti_ratio' => 0.35,
    ];

    /** How far above the bank rate the "higher bank rate" comparison column sits. */
    private const BANK_HIGH_STEP_PCT = 1.0;

    /**
     * The rates in force today: what every estimate prices with. `pagibig_rate_pct` is the promotional rate until its end
     * date and the regular rate after; `pagibig_promo_active` says which.
     *
     * @return array{bank_rate_pct:float,bank_term_years:int,pagibig_rate_pct:float,pagibig_term_years:int,pagibig_promo_ends_on:?string,pagibig_regular_rate_pct:float,pagibig_max_loan:float,dti_ratio:float,pagibig_promo_rate_pct:float,pagibig_promo_active:bool}
     */
    public function settings(): array
    {
        $stored = $this->stored();
        $active = $this->promoActive($stored['pagibig_promo_ends_on']);

        return [
            ...$stored,
            'pagibig_rate_pct' => $active ? $stored['pagibig_rate_pct'] : $stored['pagibig_regular_rate_pct'],
            'pagibig_promo_rate_pct' => $stored['pagibig_rate_pct'],
            'pagibig_promo_active' => $active,
        ];
    }

    /**
     * The values as an admin saved them (the promotional Pag-IBIG rate stays as entered after its end date), for the
     * settings form.
     *
     * @return array{bank_rate_pct:float,bank_term_years:int,pagibig_rate_pct:float,pagibig_term_years:int,pagibig_promo_ends_on:?string,pagibig_regular_rate_pct:float,pagibig_max_loan:float,dti_ratio:float}
     */
    public function stored(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            try {
                $raw = Setting::get(self::SETTINGS_KEY);
            } catch (Throwable) {
                $raw = null;
            }
            $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

            return $this->clamp([...self::DEFAULTS, ...(is_array($stored) ? $stored : [])]);
        });
    }

    public function saveSettings(array $input): array
    {
        // Clamp before storing as well as on read: the stored blob is what an
        // admin sees next time they open the form, and it should never show
        // them a value the site would refuse to use.
        Setting::set(self::SETTINGS_KEY, json_encode($this->clamp([...$this->stored(), ...$input])));
        Cache::forget(self::CACHE_KEY);

        return $this->stored();
    }

    /**
     * The defaults ASA-GPT and the loan calculator use when the buyer names no rate or term: the bank's.
     *
     * @return array{rate_pct: float, term_years: int}
     */
    public function usual(): array
    {
        $s = $this->settings();

        return ['rate_pct' => $s['bank_rate_pct'], 'term_years' => $s['bank_term_years']];
    }

    /**
     * The three rates the loan tables compare across: Pag-IBIG's (as in force today), the bank's, and a bank rate one
     * point higher to show what a less favourable offer costs. Labels carry the figure ("Pag-IBIG 5.75%").
     *
     * @return list<array{label: string, rate: float}>
     */
    public function comparison(): array
    {
        $s = $this->settings();
        $high = round($s['bank_rate_pct'] + self::BANK_HIGH_STEP_PCT, 2);

        return [
            ['label' => 'Pag-IBIG '.self::pct($s['pagibig_rate_pct']).'%', 'rate' => $s['pagibig_rate_pct']],
            ['label' => 'Bank '.self::pct($s['bank_rate_pct']).'%', 'rate' => $s['bank_rate_pct']],
            ['label' => 'Bank '.self::pct($high).'%', 'rate' => $high],
        ];
    }

    /** 7.0 → "7", 7.75 → "7.75". */
    public static function pct(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** True through the end date (Manila), false from the day after; no end date = always on. */
    private function promoActive(?string $endsOn): bool
    {
        return $endsOn === null || now('Asia/Manila')->toDateString() <= $endsOn;
    }

    /** Bounds chosen to allow any believable Philippine rate and nothing absurd. */
    private function clamp(array $v): array
    {
        return [
            'bank_rate_pct' => max(0.0, min(30.0, (float) $v['bank_rate_pct'])),
            'bank_term_years' => max(1, min(40, (int) $v['bank_term_years'])),
            'pagibig_rate_pct' => max(0.0, min(30.0, (float) $v['pagibig_rate_pct'])),
            'pagibig_term_years' => max(1, min(40, (int) $v['pagibig_term_years'])),
            'pagibig_promo_ends_on' => self::date($v['pagibig_promo_ends_on'] ?? null),
            'pagibig_regular_rate_pct' => max(0.0, min(30.0, (float) $v['pagibig_regular_rate_pct'])),
            'pagibig_max_loan' => max(0.0, (float) $v['pagibig_max_loan']),
            // A DTI outside 10–60% would make the "income needed" line nonsense.
            'dti_ratio' => max(0.10, min(0.60, (float) $v['dti_ratio'])),
        ];
    }

    /** A real calendar date as Y-m-d, or null. */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
