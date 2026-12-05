<?php

namespace App\Services\Zonal;

/**
 * The taxes and fees on passing a piece of land on, the way ASA-GPT, the MCP server's zonal_value and the
 * website's zonal panel work them out: a sale (who pays what, by custom), an inheritance (estate tax) and a
 * donation (donor's tax), each on the higher of the stated value and the BIR zonal value. Arithmetic only,
 * at the rates of the TRAIN law (deaths and gifts from 2018), with the fees at their usual rates.
 *
 * rates() is what the panel gets, so the website recomputes the same figures as the size or the price
 * changes (src/lib/zonalTaxes.ts).
 */
final class PropertyTaxes
{
    public const CGT = 6.0;

    public const DST = 1.5;

    /** The transfer tax ceilings (Local Government Code 135 and 151): a city or Metro Manila, and a province's town. */
    public const TRANSFER_CITY = 0.75;

    public const TRANSFER_PROVINCE = 0.5;

    /** Registry of Deeds by schedule, and the notary: usual rates, not fixed ones. */
    public const REGISTRATION = 0.25;

    public const NOTARIAL = 1.0;

    public const ESTATE = 6.0;

    public const ESTATE_STANDARD = 5_000_000;

    public const FAMILY_HOME_CAP = 10_000_000;

    public const DONOR = 6.0;

    public const DONOR_EXEMPT = 250_000;

    /** The transfer tax ceiling where the land is, from its BIR province and city names. */
    public static function transferRate(string $province, string $city): float
    {
        return $province === 'NCR' || str_contains(ZonalValueService::norm($city), 'CITY') ? self::TRANSFER_CITY : self::TRANSFER_PROVINCE;
    }

    /** @return array<string, float|int> */
    public static function rates(float $transfer = self::TRANSFER_CITY): array
    {
        return [
            'cgt' => self::CGT,
            'dst' => self::DST,
            'transfer' => $transfer,
            'registration' => self::REGISTRATION,
            'notarial' => self::NOTARIAL,
            'estate' => self::ESTATE,
            'estate_standard' => self::ESTATE_STANDARD,
            'family_home_cap' => self::FAMILY_HOME_CAP,
            'donor' => self::DONOR,
            'donor_exempt' => self::DONOR_EXEMPT,
        ];
    }

    /**
     * A sale: capital gains tax for the seller; documentary stamp tax, transfer tax, registration and the notary for
     * the buyer, as the custom goes. The taxes are on the higher of the price and the zonal value; the notary's fee on the
     * price when there is one.
     *
     * @return array{base: float, computed_on: string, seller: list<array>, buyer: list<array>, seller_total: float, buyer_total: float}
     */
    public static function sale(float $zonal, ?float $price, float $transfer): array
    {
        $base = max($price ?? 0.0, $zonal);
        $line = fn (string $key, string $label, float $pct, float $on, bool $upTo = false, bool $about = false): array => [
            'key' => $key, 'label' => $label, 'pct' => $pct, 'amount' => round($on * $pct / 100, 2), 'up_to' => $upTo, 'about' => $about,
        ];
        $seller = [$line('cgt', 'Capital gains tax', self::CGT, $base)];
        $buyer = [
            $line('dst', 'Documentary stamp tax', self::DST, $base),
            $line('transfer', 'Transfer tax', $transfer, $base, upTo: true),
            $line('registration', 'Registration fee', self::REGISTRATION, $base, about: true),
            $line('notarial', 'Notarial fee', self::NOTARIAL, $price ?? $base, about: true),
        ];

        return [
            'base' => round($base, 2),
            'computed_on' => $price !== null && $price >= $zonal ? 'price' : 'zonal value',
            'seller' => $seller,
            'buyer' => $buyer,
            'seller_total' => round(array_sum(array_column($seller, 'amount')), 2),
            'buyer_total' => round(array_sum(array_column($buyer, 'amount')), 2),
        ];
    }

    /**
     * Estate tax on land that is the whole estate: 6% of what is left after the ₱5M standard deduction, the family home
     * (the deceased's share of it, up to ₱10M) and, for land owned with a living spouse, the spouse's half. Then the
     * transfer tax and the registration to put the title in the heirs' names.
     *
     * @return array<string, float|bool>
     */
    public static function estate(float $value, bool $conjugal, bool $familyHome, float $transfer): array
    {
        $share = $conjugal ? $value / 2 : $value;
        $home = $familyHome ? min($share, self::FAMILY_HOME_CAP) : 0.0;
        $spouse = $conjugal ? $value / 2 : 0.0;
        $net = max(0.0, $value - self::ESTATE_STANDARD - $home - $spouse);

        return [
            'value' => round($value, 2),
            'conjugal' => $conjugal,
            'family_home' => $familyHome,
            'standard_deduction' => (float) self::ESTATE_STANDARD,
            'family_home_deduction' => round($home, 2),
            'spouse_share' => round($spouse, 2),
            'net_estate' => round($net, 2),
            'rate' => self::ESTATE,
            'tax' => round($net * self::ESTATE / 100, 2),
            'transfer_tax' => round($value * $transfer / 100, 2),
            'registration' => round($value * self::REGISTRATION / 100, 2),
        ];
    }

    /**
     * Donor's tax: 6% of a year's gifts above ₱250,000 for each donor; land owned with a spouse is two donors of half
     * each. Then the transfer tax and the registration for the title.
     *
     * @return array<string, float|int|bool>
     */
    public static function donation(float $value, bool $conjugal, float $transfer): array
    {
        $donors = $conjugal ? 2 : 1;
        $taxable = $donors * max(0.0, $value / $donors - self::DONOR_EXEMPT);

        return [
            'value' => round($value, 2),
            'conjugal' => $conjugal,
            'donors' => $donors,
            'exempt_each' => (float) self::DONOR_EXEMPT,
            'taxable' => round($taxable, 2),
            'rate' => self::DONOR,
            'tax' => round($taxable * self::DONOR / 100, 2),
            'transfer_tax' => round($value * $transfer / 100, 2),
            'registration' => round($value * self::REGISTRATION / 100, 2),
        ];
    }
}
