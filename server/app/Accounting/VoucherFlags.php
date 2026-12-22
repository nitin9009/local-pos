<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Models\VoucherFlag;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;

/**
 * Reads what vouchers leave for review (ADR 0040 §6), for S8's list: a
 * sale "sold without a cost", then "cost corrected on <date>" once stock
 * coming in has corrected it; a correction's amount; a credit sale over
 * the customer's limit. Two queries, whatever the number of vouchers.
 */
final readonly class VoucherFlags
{
    /**
     * @param  list<string>  $voucherIds
     * @return array<string, list<array{flag: string, variant_id: string|null, branch_id: string|null, amount_paise: int|null, corrected_on: string|null}>> by voucher ID; corrected_on (a day in India) only for a sale's missing cost, once corrected
     */
    public function forVouchers(array $voucherIds): array
    {
        if ($voucherIds === []) {
            return [];
        }

        $flags = VoucherFlag::query()
            ->join('vouchers', fn ($join) => $join->on('vouchers.tenant_id', '=', 'voucher_flags.tenant_id')->on('vouchers.id', '=', 'voucher_flags.voucher_id'))
            ->whereIn('voucher_flags.voucher_id', $voucherIds)
            ->orderBy('voucher_flags.voucher_id')
            ->orderBy('voucher_flags.id')
            ->get(['voucher_flags.voucher_id', 'voucher_flags.flag', 'voucher_flags.variant_id', 'voucher_flags.branch_id', 'voucher_flags.amount_paise', 'vouchers.posted_at']);

        $missing = $flags->where('flag', VoucherFlag::SOLD_WITHOUT_COST);
        $corrections = $missing->isEmpty() ? collect() : VoucherFlag::query()
            ->join('vouchers', fn ($join) => $join->on('vouchers.tenant_id', '=', 'voucher_flags.tenant_id')->on('vouchers.id', '=', 'voucher_flags.voucher_id'))
            ->where('voucher_flags.flag', VoucherFlag::COST_CORRECTED)
            ->whereIn('voucher_flags.variant_id', $missing->pluck('variant_id')->unique()->values()->all())
            ->orderBy('vouchers.posted_at')
            ->get(['voucher_flags.variant_id', 'voucher_flags.branch_id', 'vouchers.posted_at']);

        $read = [];

        foreach ($flags as $flag) {
            $correctedOn = null;

            if ($flag->flag === VoucherFlag::SOLD_WITHOUT_COST) {
                // The first correction for that variant at that branch posted after the sale.
                $first = $corrections->first(fn (VoucherFlag $correction): bool => $correction->variant_id === $flag->variant_id
                    && $correction->branch_id === $flag->branch_id
                    && self::postedAt($correction) >= self::postedAt($flag));
                $correctedOn = $first instanceof VoucherFlag ? self::postedAt($first)->setTimezone(TaxRates::TIMEZONE)->toDateString() : null;
            }

            $read[$flag->voucher_id][] = [
                'flag' => $flag->flag,
                'variant_id' => $flag->variant_id,
                'branch_id' => $flag->branch_id,
                'amount_paise' => $flag->amount_paise,
                'corrected_on' => $correctedOn,
            ];
        }

        return $read;
    }

    /** The joined voucher's posted_at. */
    private static function postedAt(VoucherFlag $flag): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $flag->getAttribute('posted_at'));
    }
}
