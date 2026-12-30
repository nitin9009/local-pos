import { Fragment, useId, useState } from 'react';
import type { ReactNode } from 'react';
import { isNoLimit } from '../limits';
import { formatRupees, rupeesToPaise } from '../money';
import { useUiText } from '../text';
import type { RefundInput, TillReturns } from './types';

const field =
    'h-10 w-full rounded-md border border-input bg-background px-3 text-base outline-none focus-visible:ring-2 focus-visible:ring-ring';

/** The modes a refund may go by, in the order the panel offers them. */
const REFUND_MODES = ['cash', 'upi', 'card', 'credit'] as const;

/** Where a refund may go: what the returned bill allows. */
export type RefundSource = {
    /** The bill's customer by name; credit goes back only to them. */
    customerName: string | null;
    /** What each mode the bill was paid in may still refund. */
    refundable: Record<string, number>;
    /** The counter's own payment modes. */
    paymentModes: string[];
    /** May refund more in a mode than the bill took in it (sales.approve). */
    mayExceed: boolean;
};

/** The user's return limit, or "No limit" for a role without one. */
export function ReturnLimit({ returns }: { returns: TillReturns }) {
    const { t } = useUiText();

    return (
        <p className="text-sm">
            {isNoLimit('max_return_paise', returns.max_return_paise)
                ? t('Your return limit: No limit')
                : t('Your return limit: ₹:limit', {
                      limit: formatRupees(returns.max_return_paise),
                  })}
        </p>
    );
}

function FieldError({ id, text }: { id: string; text: string | null }) {
    return text === null ? null : (
        <p id={id} className="text-sm text-destructive">
            {text}
        </p>
    );
}

/**
 * A refund by mode (W2b-1, shared with W2b-2's exchange): all of it one
 * way, or split. Each mode shows what the bill may still refund in it;
 * above that is refused unless the user may approve beyond. Credit goes
 * back only to the bill's customer. UPI and card refunds need the
 * cashier's tick that they were made. `collect()` checks it all and gives
 * the refunds, or null with the reasons shown under their fields.
 *
 * Changing a mode, the split or an amount clears what was said about the
 * refunds as a whole, and about that amount: the cashier is correcting it
 * (A7-1b). `onEdit` lets the caller clear what the save said too.
 */
export function useRefundModes(
    source: RefundSource,
    totalPaise: number | null,
    /** An exchange refunds the difference, not the whole note. */
    exchange = false,
    /** Called whenever the cashier changes the refund. */
    onEdit?: () => void,
): {
    fields: ReactNode;
    collect: () => RefundInput[] | null;
    formError: string | null;
} {
    const { t } = useUiText();
    const id = useId();
    const modeNames: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
        credit: t('the customer’s account'),
    };
    const modeLabels: Record<string, string> = {
        ...modeNames,
        credit: t('To the customer’s account'),
    };
    const modes = REFUND_MODES.filter((mode) =>
        mode === 'credit'
            ? source.customerName !== null
            : mode === 'cash' ||
              (source.refundable[mode] ?? 0) > 0 ||
              source.paymentModes.includes(mode),
    );
    const capOf = (mode: string) => source.refundable[mode] ?? 0;
    const firstFitting =
        modes.find(
            (mode) => totalPaise !== null && capOf(mode) >= totalPaise,
        ) ??
        modes.find((mode) => capOf(mode) > 0) ??
        'cash';
    const [mode, setMode] = useState<string>(firstFitting);
    const [split, setSplit] = useState(false);
    const [amounts, setAmounts] = useState<Record<string, string>>({});
    const [ticks, setTicks] = useState<Record<string, boolean>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    // What no longer holds once the refund changes: the whole's reason,
    // and the changed amount's.
    const edited = (one?: string) => {
        setErrors((now) =>
            Object.fromEntries(
                Object.entries(now).filter(
                    ([key]) => key !== 'form' && key !== one,
                ),
            ),
        );
        onEdit?.();
    };

    const shares: { mode: string; paise: number | null }[] = split
        ? modes.map((one) => ({
              mode: one,
              paise:
                  (amounts[one] ?? '').trim() === ''
                      ? 0
                      : rupeesToPaise(amounts[one] ?? ''),
          }))
        : [{ mode, paise: totalPaise }];
    const shareOf = (one: string) =>
        shares.find((share) => share.mode === one)?.paise ?? 0;
    const splitSum = shares.reduce((sum, share) => sum + (share.paise ?? 0), 0);

    const collect = (): RefundInput[] | null => {
        const found: Record<string, string> = {};

        if (totalPaise === null) {
            setErrors({ form: t('Wait for the refund to update.') });

            return null;
        }

        for (const share of shares) {
            if (share.paise === null) {
                found[share.mode] = t(
                    'Enter amounts in rupees and paise, such as 49.50.',
                );
            } else if (
                share.paise > 0 &&
                !source.mayExceed &&
                share.paise > capOf(share.mode)
            ) {
                found[share.mode] = t(
                    'This bill can be refunded ₹:left at most by :mode. Refund the rest another way, or ask someone who approves returns.',
                    {
                        left: formatRupees(capOf(share.mode)),
                        mode: modeNames[share.mode] ?? share.mode,
                    },
                );
            }
        }

        if (
            split &&
            Object.keys(found).length === 0 &&
            splitSum !== totalPaise
        ) {
            const figures = {
                paid: formatRupees(splitSum),
                total: formatRupees(totalPaise),
            };
            found.form = exchange
                ? t(
                      'The refunds come to ₹:paid, but we refund ₹:total. They must match exactly.',
                      figures,
                  )
                : t(
                      'The refunds come to ₹:paid, but the credit note is ₹:total. They must match exactly.',
                      figures,
                  );
        }

        if (shareOf('upi') > 0 && ticks.upi !== true) {
            found['upi-tick'] = t('Tick that the UPI refund has been sent.');
        }

        if (shareOf('card') > 0 && ticks.card !== true) {
            found['card-tick'] = t(
                'Tick that the refund was made on the card machine.',
            );
        }

        setErrors(found);

        if (Object.keys(found).length > 0) {
            return null;
        }

        return shares
            .filter((share) => (share.paise ?? 0) > 0)
            .map((share) => ({
                mode: share.mode,
                amount_paise: share.paise ?? 0,
            }));
    };

    // A mode the bill wasn't paid in says so, rather than "up to ₹0".
    const capText = (one: string) => {
        const mode = modeLabels[one] ?? one;
        const cap = formatRupees(capOf(one));

        if (capOf(one) <= 0 && one !== 'credit') {
            return source.mayExceed
                ? t(
                      ':mode: the bill wasn’t paid this way (you may still refund by it)',
                      { mode },
                  )
                : t(':mode: the bill wasn’t paid this way', { mode });
        }

        return source.mayExceed
            ? t(':mode: up to ₹:cap from this bill (you may refund more)', {
                  mode,
                  cap,
              })
            : t(':mode: up to ₹:cap', { mode, cap });
    };

    const tick = (one: 'upi' | 'card', label: string) => (
        <>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={ticks[one] === true}
                    aria-invalid={errors[`${one}-tick`] !== undefined}
                    aria-describedby={
                        errors[`${one}-tick`] !== undefined
                            ? `${id}-${one}-tick-error`
                            : undefined
                    }
                    onChange={(event) =>
                        setTicks((now) => ({
                            ...now,
                            [one]: event.target.checked,
                        }))
                    }
                />
                {label}
            </label>
            <FieldError
                id={`${id}-${one}-tick-error`}
                text={errors[`${one}-tick`] ?? null}
            />
        </>
    );

    const fields = (
        <>
            {!split && (
                <fieldset className="flex flex-col gap-1">
                    <legend className="text-sm">{t('Refund by')}</legend>
                    {modes.map((one) => (
                        <Fragment key={one}>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name={`${id}-mode`}
                                    autoFocus={one === mode}
                                    checked={one === mode}
                                    aria-describedby={
                                        errors[one] !== undefined
                                            ? `${id}-${one}-error`
                                            : undefined
                                    }
                                    onChange={() => {
                                        setMode(one);
                                        edited();
                                    }}
                                />
                                {capText(one)}
                            </label>
                            <FieldError
                                id={`${id}-${one}-error`}
                                text={errors[one] ?? null}
                            />
                        </Fragment>
                    ))}
                </fieldset>
            )}
            {modes.length > 1 && (
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={split}
                        onChange={(event) => {
                            setSplit(event.target.checked);
                            edited();
                        }}
                    />
                    {t('Split between refund modes')}
                </label>
            )}
            {split &&
                modes.map((one) => (
                    <Fragment key={one}>
                        <label
                            htmlFor={`${id}-amount-${one}`}
                            className="text-sm"
                        >
                            {capText(one)}
                        </label>
                        <input
                            id={`${id}-amount-${one}`}
                            inputMode="decimal"
                            autoComplete="off"
                            className={field}
                            value={amounts[one] ?? ''}
                            aria-invalid={errors[one] !== undefined}
                            aria-describedby={
                                errors[one] !== undefined
                                    ? `${id}-${one}-error`
                                    : undefined
                            }
                            onChange={(event) => {
                                setAmounts((now) => ({
                                    ...now,
                                    [one]: event.target.value,
                                }));
                                edited(one);
                            }}
                        />
                        <FieldError
                            id={`${id}-${one}-error`}
                            text={errors[one] ?? null}
                        />
                    </Fragment>
                ))}
            {split && totalPaise !== null && splitSum !== totalPaise && (
                <p className="text-sm">
                    {splitSum < totalPaise
                        ? t('Left to refund: ₹:left', {
                              left: formatRupees(totalPaise - splitSum),
                          })
                        : t('₹:over more than the refund', {
                              over: formatRupees(splitSum - totalPaise),
                          })}
                </p>
            )}
            {shareOf('credit') > 0 && source.customerName !== null && (
                <p className="text-sm font-medium">
                    {t('₹:amount comes off the balance of :name.', {
                        amount: formatRupees(shareOf('credit')),
                        name: source.customerName,
                    })}
                </p>
            )}
            {shareOf('upi') > 0 &&
                tick(
                    'upi',
                    t('I have sent ₹:amount back by UPI.', {
                        amount: formatRupees(shareOf('upi')),
                    }),
                )}
            {shareOf('card') > 0 &&
                tick('card', t('Refunded on the card machine.'))}
        </>
    );

    return { fields, collect, formError: errors.form ?? null };
}
