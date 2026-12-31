import {
    buildReturn,
    ExchangeRefusal,
    formatQuantity,
    formatRupees,
    indiaToday,
    unitPerShown,
    unitShown,
} from '@local-pos/ui';
import type {
    BuiltReturn,
    CounterCustomer,
    CreditNote,
    DocumentKind,
    ExchangeSaveAnswer,
    ExchangeSaveRequest,
    PreviewTaxRow,
    ReturnBill,
    ReturnBillData,
    ReturnBillLookup,
    ReturnPreviewAnswer,
    ReturnPreviewRequest,
    ReturnRefusal,
    ReturnSaveAnswer,
    ReturnSaveRequest,
    Rounding,
    TaxKind,
    TillReturns,
    UiText,
} from '@local-pos/ui';
import { invoke } from '@tauri-apps/api/core';
import gstStatesFile from '../../server/tests/Fixtures/gst-states.json';
import {
    legalName,
    receiptHeader,
    refusalText,
    saveBody,
    savedInvoice,
    saveRefusal,
    workOut,
    shiftRefusalOf,
} from './billing';
import type { BillingContext, SavedRow, ShopRow } from './billing';
import { billQueue, customerOf } from './held';
import type { CustomerRow } from './held';
import { log } from './log';

/**
 * Returns at the counter app (A7-1b, ADR 0047 §18): packages/ui's
 * ReturnScreen on the counter's own data.
 *
 *  - The bill is found through Rust (`return_find`): one this PC saved,
 *    in its own database, online or not; another counter's only while the
 *    server can be reached, merged with this PC's notes against it that
 *    the server hasn't acknowledged.
 *  - The note is worked out here with the ported `buildReturn`, never by
 *    the server: the same refusals as the web counter, in its words, and
 *    the note as App\Sales\CreditNoteDocument prints it (`creditNoteOf`).
 *  - The save (`return_save`) works it out again on the day it saves;
 *    Rust checks it against the bill and the cashier's rights, numbers it
 *    in the counter's credit note series and queues it for the server.
 *
 * Refunds go by cash, UPI or card: a refund to the customer's account
 * waits for A8, so the bill's customer isn't offered. Nothing typed or
 * found is logged.
 *
 * An exchange (A7-2b) takes the return into a new bill on the billing
 * screen, for the returned bill's customer (`exchange_customer`, from the
 * pulled customers by the ID the bill names). The save works both out
 * again on the day it saves, the note with `buildReturn` and the bill
 * with `buildBill`, and `exchange_save` numbers both in one transaction.
 */

type StateRow = { code: string; name: string; intra_state_levy?: string };

const STATE_ROWS = (gstStatesFile as { states: StateRow[] }).states;

const STATE_NAMES: Map<string, string> = new Map(
    STATE_ROWS.map((row) => [row.code, row.name]),
);

/** SGST, or UTGST in a union territory: the shop's state's intra-state levy. */
function levyOf(code: string | null): string {
    return (
        STATE_ROWS.find((row) => row.code === code)?.intra_state_levy ?? 'SGST'
    );
}

/** A line of the bill as `return_find` gives it (DeviceReturnBills). */
export type BillRowLine = ReturnBillData['lines'][number] & {
    item_id: string | null;
    variant_id: string | null;
    name: string;
    hsn_code: string | null;
    unit_id: string | null;
    unit_symbol: string | null;
    unit_system_key: string | null;
    unit_decimals: number | null;
    uqc_code: string | null;
    unit_price_paise: number;
    tax_kind: TaxKind;
    tax_rate: string;
    cess_rate: string;
    left: string;
    total_paise: number;
};

/** The bill as `return_find` gives it: the server's shape, or the same built here. */
export type BillRow = Omit<ReturnBillData, 'lines'> & {
    id: string;
    number: string;
    document_kind: DocumentKind;
    place_of_supply: string;
    inter_state: boolean;
    prices_include_tax: boolean;
    rounding: Rounding;
    buyer: {
        name: string;
        gstin: string | null;
        address: string | null;
        state_code: string | null;
    } | null;
    lines: BillRowLine[];
    source: 'local' | 'server';
    /** The bill's customer by ID (A7-2a), for an exchange's new bill. */
    party_id: string | null;
    /**
     * Their name as this PC has them (A8-2), for a refund to their
     * account; null with no customer, or one not on this PC.
     */
    customer_name?: string | null;
};

type FindAnswer = {
    bill: BillRow | null;
    refused: { key: string; message: string | null } | null;
};

/** What `return_save` refuses, by key (store::returns::Refusal). */
export type SaveRefusal = {
    key: string;
    field: string | null;
    date: string | null;
    line_no: number | null;
    mode: string | null;
};

type NoteAnswer = {
    saved: { id: string; number: string; entry: { date: string } } | null;
    refused: SaveRefusal | null;
};

function stateOf(code: string): { code: string; name: string } {
    return { code, name: STATE_NAMES.get(code) ?? code };
}

/** A line's unit as shown: its symbol in the reader's language, else its UQC. */
function unitsOf(
    line: BillRowLine,
    t: UiText['t'],
): { unit: string; perUnit: string; decimals: number } {
    if (line.unit_symbol === null) {
        const uqc = line.uqc_code ?? '';

        return { unit: uqc, perUnit: uqc, decimals: 3 };
    }

    return {
        unit: unitShown(line.unit_system_key, line.unit_symbol, t),
        perUnit: unitPerShown(line.unit_system_key, line.unit_symbol, t),
        decimals: line.unit_decimals ?? 0,
    };
}

/**
 * The bill as the return screen shows it. A line is known by its number
 * on the bill; its customer, by name, may be refunded to their account
 * (A8-2), up to what the bill took on credit.
 */
export function returnBillOf(row: BillRow, t: UiText['t']): ReturnBill {
    return {
        id: row.id,
        number: row.number,
        date: row.date,
        document_kind: row.document_kind,
        total_paise: row.total_paise,
        customer:
            row.party_id !== null && (row.customer_name ?? null) !== null
                ? { name: row.customer_name ?? '' }
                : null,
        lines: row.lines.map((line) => {
            const { unit, perUnit, decimals } = unitsOf(line, t);

            return {
                id: String(line.line_no),
                name: line.name,
                unit,
                per_unit: perUnit,
                decimals,
                tax_kind: line.tax_kind,
                rate: line.tax_rate,
                total_paise: line.total_paise,
                sold: line.sold,
                returned: line.returned,
                left: line.left,
            };
        }),
        refundable: row.refundable,
    };
}

/** What `return_find` refused, in the cashier's words. */
export function findRefusalText(
    refused: { key: string; message: string | null },
    t: UiText['t'],
): string {
    switch (refused.key) {
        case 'type_number':
            return t('Type the bill’s number.');
        case 'not_allowed':
            return t(
                'You can’t take returns here: your role needs “Accept returns within the role’s return limit” at this counter.',
            );
        case 'needs_server':
            return t(
                'This bill wasn’t saved on this PC. Another counter’s bill can be returned only while the server can be reached: connect to the internet and try again.',
            );
        case 'not_found':
            // The server's own sentence, already in the reader's language.
            return refused.message ?? t('No bill with this number was found.');
        case 'session_ended':
            return t(
                'Your counter session has ended. Sign in with your PIN again.',
            );
        case 'paused':
            return t(
                'The server asked this counter to wait. Try again in a few minutes.',
            );
        case 'no_shop':
        case 'no_gstin':
        case 'no_state':
            return refusalText(refused.key, t);
        default:
            return t(
                'The server could not look the bill up just now. Try again in a minute.',
            );
    }
}

/** Finds the bill: `rows` keeps what was found, for the preview and the save. */
export async function findReturnBill(
    number: string,
    rows: Map<string, BillRow>,
    t: UiText['t'],
): Promise<ReturnBillLookup> {
    let answer: FindAnswer;
    try {
        answer = await invoke<FindAnswer>('return_find', { number });
    } catch {
        void log('warn', 'The return screen could not look a bill up');

        return {
            bill: null,
            error: t(
                'The bill could not be looked up on this PC. Try again; if it keeps happening, restart the app.',
            ),
        };
    }

    if (answer.bill === null) {
        return {
            bill: null,
            error: findRefusalText(
                answer.refused ?? { key: 'server_error', message: null },
                t,
            ),
        };
    }

    rows.set(answer.bill.id, answer.bill);

    return { bill: returnBillOf(answer.bill, t), error: null };
}

/** The return limits buildReturn takes. */
function limitsOf(returns: TillReturns) {
    return {
        maxReturnPaise: returns.max_return_paise,
        mayExceedModeCaps: returns.may_exceed_mode_caps,
    };
}

/** What the screen asked for, by line number on the bill. */
function askedOf(lines: ReturnPreviewRequest['lines']) {
    return lines.map((line) => ({
        lineNo: Number(line.invoice_line_id),
        quantity: line.quantity,
    }));
}

/** buildReturn's refusals in the server's words, under the server's fields. */
export function refusalsOf(
    refusals: ReturnRefusal[],
    row: BillRow,
    asked: ReturnPreviewRequest['lines'],
    returns: TillReturns,
    { t }: UiText,
): Record<string, string> {
    const errors: Record<string, string> = {};

    for (const refusal of refusals) {
        const index = /^lines\.(\d+)\./.exec(refusal.field);
        const line =
            index === null
                ? undefined
                : row.lines.find(
                      (one) =>
                          String(one.line_no) ===
                          asked[Number(index[1])]?.invoice_line_id,
                  );
        errors[refusal.field] ??= refusalSentence(
            refusal.key,
            line,
            returns,
            t,
        );
    }

    return errors;
}

function leftOf(line: BillRowLine | undefined, t: UiText['t']): string {
    if (line === undefined) {
        return '';
    }

    const { unit, perUnit } = unitsOf(line, t);

    return formatQuantity(line.left, unit, perUnit);
}

function refusalSentence(
    key: ReturnRefusal['key'],
    line: BillRowLine | undefined,
    returns: TillReturns,
    t: UiText['t'],
): string {
    switch (key) {
        case 'choose_date':
            return t('Choose a date.');
        case 'date_before_bill':
            return t('A credit note can’t be dated before its bill.');
        case 'choose_lines':
            return t('Choose what comes back.');
        case 'choose_line_once':
            return t('Choose a line of this bill, once.');
        case 'enter_quantity':
            return t('Enter how many come back.');
        case 'all_back':
            return t('All of this line has come back already.');
        case 'more_than_left':
            return t('Only :left of this line is left to return.', {
                left: leftOf(line, t),
            });
        case 'earlier_over_share':
            return t(
                'This bill’s earlier credit notes refunded more than their share, so the rest can’t be worked out here. Ask an Admin to look at its credit notes.',
            );
        case 'over_limit':
            return t(
                'This return is above your limit of ₹:limit. Ask someone with a higher return limit.',
                { limit: formatRupees(returns.max_return_paise) },
            );
    }
}

/**
 * The note as App\Sales\CreditNoteDocument prints it (CGST Rule 53(1A)):
 * the shop as supplier, the buyer as recipient (their GSTIN, address and
 * state only with a GSTIN), the original bill, each line with its gross
 * and its share of the discounts, tax by rate, and the totals. A note
 * that reduces no GST says why.
 */
export function creditNoteOf(
    row: BillRow,
    built: Extract<BuiltReturn, { ok: true }>,
    shop: ShopRow,
    date: string,
    t: UiText['t'],
): CreditNote {
    const againstBillOfSupply = !built.gstReduced && !built.afterCutoff;
    const byNo = new Map(row.lines.map((line) => [line.line_no, line]));
    const lines = built.lines.map((asked, i) => {
        const line = byNo.get(asked.lineNo);
        const tax = built.tax.lines[i];
        if (line === undefined || tax === undefined) {
            throw new RangeError('A note line names no line of its bill.');
        }

        return { line, tax };
    });
    const summary = new Map<string, PreviewTaxRow>();

    for (const { line, tax } of lines) {
        const key = `${line.tax_rate}|${line.cess_rate}|${line.tax_kind}`;
        const now = summary.get(key) ?? {
            rate: line.tax_rate,
            cess_rate: line.cess_rate,
            tax_kind: line.tax_kind,
            taxable_paise: 0,
            cgst_paise: 0,
            sgst_paise: 0,
            igst_paise: 0,
            cess_paise: 0,
        };
        now.taxable_paise += tax.taxablePaise;
        now.cgst_paise += tax.cgstPaise;
        now.sgst_paise += tax.sgstPaise;
        now.igst_paise += tax.igstPaise;
        now.cess_paise += tax.cessPaise;
        summary.set(key, now);
    }

    const notes: string[] = [];
    if (built.afterCutoff) {
        notes.push(
            t(
                'GST can’t be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.',
            ),
        );
    } else if (againstBillOfSupply) {
        notes.push(
            t('No GST: against bill of supply :number.', {
                number: row.number,
            }),
        );
    }

    const buyer = row.buyer;
    const recipient =
        buyer === null ||
        (buyer.name === '' && buyer.gstin === null && buyer.address === null)
            ? null
            : {
                  name: buyer.name === '' ? null : buyer.name,
                  address: buyer.address,
                  gstin: buyer.gstin,
                  state:
                      buyer.state_code === null
                          ? null
                          : stateOf(buyer.state_code),
              };

    return {
        number: null,
        date,
        supplier: {
            name: shop.name,
            legal_name: legalName(shop),
            address: shop.address,
            gstin: shop.gstin,
            state: stateOf(shop.state_code ?? ''),
            as_of_today: false,
        },
        recipient,
        original: {
            number: row.number,
            date: row.date,
            bill_of_supply: againstBillOfSupply,
        },
        place_of_supply: stateOf(row.place_of_supply),
        inter_state: row.inter_state,
        gst_reduced: built.gstReduced,
        notes,
        lines: lines.map(({ line, tax }) => {
            const { unit, perUnit } = unitsOf(line, t);

            return {
                name: line.name,
                hsn: line.hsn_code,
                quantity: tax.quantity,
                unit,
                per_unit: perUnit,
                uqc: line.uqc_code ?? '',
                price_paise: line.unit_price_paise,
                gross_paise: tax.grossPaise,
                discount_paise: tax.lineDiscountPaise + tax.billDiscountPaise,
                tax_kind: tax.taxKind,
                rate: line.tax_rate,
                taxable_paise: tax.taxablePaise,
                tax_paise:
                    tax.cgstPaise +
                    tax.sgstPaise +
                    tax.igstPaise +
                    tax.cessPaise,
                total_paise: tax.totalPaise,
            };
        }),
        tax_summary: [...summary.values()],
        totals: {
            taxable_paise: built.tax.taxablePaise,
            exempt_paise: built.tax.exemptPaise,
            nil_rated_paise: built.tax.nilRatedPaise,
            non_gst_paise: built.tax.nonGstPaise,
            cgst_paise: built.tax.cgstPaise,
            sgst_paise: built.tax.sgstPaise,
            igst_paise: built.tax.igstPaise,
            cess_paise: built.tax.cessPaise,
            round_off_paise: built.tax.roundOffPaise,
            total_paise: built.tax.totalPaise,
        },
        refunds: [],
        exchanged_for: null,
        signatory: shop.signatory,
    };
}

/** The note as it would be saved today, or why not. */
export function workOutReturn(
    row: BillRow,
    lines: ReturnPreviewRequest['lines'],
    returns: TillReturns,
    date: string,
    text: UiText,
):
    | { built: Extract<BuiltReturn, { ok: true }>; errors: null }
    | { built: null; errors: Record<string, string> } {
    const built = buildReturn(row, askedOf(lines), date, limitsOf(returns));

    return built.ok
        ? { built, errors: null }
        : {
              built: null,
              errors: refusalsOf(built.refusals, row, lines, returns, text),
          };
}

/** The preview: worked out here, on the shop's day. */
export function previewReturn(
    request: ReturnPreviewRequest,
    row: BillRow | undefined,
    context: BillingContext,
    shop: ShopRow,
    text: UiText,
    today: string = indiaToday(),
): ReturnPreviewAnswer {
    if (row === undefined || context.returns === null) {
        return {
            seq: request.seq,
            note: null,
            errors: {
                invoice_id: text.t('Find the bill the goods were sold on.'),
            },
        };
    }

    const worked = workOutReturn(
        row,
        request.lines,
        context.returns,
        today,
        text,
    );

    return worked.built === null
        ? { seq: request.seq, note: null, errors: worked.errors }
        : {
              seq: request.seq,
              note: creditNoteOf(row, worked.built, shop, today, text.t),
              errors: null,
          };
}

/** The note as `return_save` takes it: format v1's lines and figures. */
export function noteBody(
    request: ReturnSaveRequest,
    built: Extract<BuiltReturn, { ok: true }>,
    receipt?: unknown,
): Record<string, unknown> {
    return {
        ...(receipt === undefined ? {} : { receipt }),
        id: request.id,
        bill_id: request.invoice_id,
        gst_reduced: built.gstReduced,
        lines: built.lines.map((asked, i) => {
            const tax = built.tax.lines[i];

            return {
                invoice_line_no: asked.lineNo,
                quantity: tax?.quantity ?? asked.quantity,
                gross_paise: tax?.grossPaise ?? 0,
                line_discount_paise: tax?.lineDiscountPaise ?? 0,
                bill_discount_paise: tax?.billDiscountPaise ?? 0,
                taxable_paise: tax?.taxablePaise ?? 0,
                cgst_paise: tax?.cgstPaise ?? 0,
                sgst_paise: tax?.sgstPaise ?? 0,
                igst_paise: tax?.igstPaise ?? 0,
                cess_paise: tax?.cessPaise ?? 0,
                total_paise: tax?.totalPaise ?? 0,
            };
        }),
        round_off_paise: built.tax.roundOffPaise,
        total_paise: built.tax.totalPaise,
        refunds: request.refunds,
    };
}

/** What a refusal says the cashier needs for the back office's series. */
export type SaveWords = {
    counter: string;
    formatDate: (date: string) => string;
};

/**
 * What `return_save` refused, under the field the screen shows it by:
 * `refunds` for the refund panel, `lines.N.quantity` for a line, and
 * `return` for the return as a whole.
 */
export function saveRefusalOf(
    refused: SaveRefusal,
    request: ReturnSaveRequest,
    row: BillRow | undefined,
    returns: TillReturns,
    total: number,
    words: SaveWords,
    t: UiText['t'],
): Record<string, string> {
    const modeNames: Record<string, string> = {
        cash: t('Cash'),
        upi: t('UPI'),
        card: t('Card'),
    };
    const { counter } = words;
    switch (refused.key) {
        case 'more_than_left': {
            const i = request.lines.findIndex(
                (line) => line.invoice_line_id === String(refused.line_no),
            );
            const line = row?.lines.find(
                (one) => one.line_no === refused.line_no,
            );

            return {
                [i < 0 ? 'return' : `lines.${String(i)}.quantity`]: t(
                    'Only :left of this line is left to return.',
                    { left: leftOf(line, t) },
                ),
            };
        }
        case 'over_limit':
            return {
                return: refusalSentence('over_limit', undefined, returns, t),
            };
        case 'before_bill':
            return {
                return: t('A credit note can’t be dated before its bill.'),
            };
        case 'credit_no_customer':
            return {
                refunds: t(
                    'Only a bill with a customer can be refunded to their account. Refund by cash, UPI or card.',
                ),
            };
        case 'refunds_dont_add':
            return {
                refunds: t(
                    'The refunds come to ₹:paid, but the credit note is ₹:total. They must match exactly.',
                    {
                        paid: formatRupees(
                            request.refunds.reduce(
                                (sum, refund) => sum + refund.amount_paise,
                                0,
                            ),
                        ),
                        total: formatRupees(total),
                    },
                ),
            };
        case 'over_mode_cap':
            return {
                refunds: t(
                    'This bill can be refunded ₹:left at most by :mode. Refund the rest another way, or ask someone who approves returns.',
                    {
                        left: formatRupees(
                            row?.refundable[refused.mode ?? ''] ?? 0,
                        ),
                        mode:
                            modeNames[refused.mode ?? ''] ?? refused.mode ?? '',
                    },
                ),
            };
        case 'not_allowed':
            return {
                return: t(
                    'You can’t take returns here: your role needs “Accept returns within the role’s return limit” at this counter.',
                ),
            };
        case 'find_again':
            return {
                return: t(
                    'Find the bill again before saving: it isn’t one saved on this PC, and the server’s answer about it has gone. Close the return and take it again.',
                ),
            };
        case 'work_out_again':
            return {
                return: t(
                    'The return wasn’t saved: the date changed whether it reduces GST. Close the return and take it again.',
                ),
            };
        case 'no_shop':
            return { return: refusalText('no_shop', t) };
        case 'no_shift':
        case 'shift_not_yours':
            return { return: shiftRefusalOf(refused.key, t) ?? '' };
        case 'no_series':
            return {
                return: t(
                    'This counter can’t number credit notes yet. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and check “Credit note number format”: it must end with the running number, such as {CTR}/R{FY}/{SEQ:4}. Then wait for the items to update here.',
                    { counter },
                ),
            };
        case 'series_full':
            return {
                return: t(
                    'This counter has used every credit note number its format allows this year. In the back office, open Business → Settings, choose “Counter: :counter” under “Settings for”, and give “Credit note number format” more digits. Then wait for the items to update here.',
                    { counter },
                ),
            };
        case 'date_behind':
            return {
                return: t(
                    'The return wasn’t saved: this PC’s date is before :date, the date of the last bill or credit note saved here. Correct the PC’s date and time, then save again.',
                    { date: words.formatDate(refused.date ?? '') },
                ),
            };
        case 'clock_behind':
            return {
                return: t(
                    'The return wasn’t saved: this PC’s clock is behind a time it has already seen. Correct the PC’s date and time, and connect to the internet.',
                ),
            };
        case 'lease_expired':
            return {
                return: t(
                    'The return wasn’t saved: this counter hasn’t reached the server for 7 days. Connect to the internet, then save again.',
                ),
            };
        default:
            return {
                return: t(
                    'The return wasn’t saved: this app sent something it couldn’t check. Close the return and take it again; if it keeps happening, restart the app.',
                ),
            };
    }
}

/**
 * Saves the note: worked out again on the day it saves, then through
 * `return_save`. The saved note prints as the screen showed it, with its
 * number, date and refunds.
 */
export async function saveReturn(
    request: ReturnSaveRequest,
    row: BillRow | undefined,
    context: BillingContext,
    shop: ShopRow,
    words: SaveWords,
    text: UiText,
): Promise<ReturnSaveAnswer> {
    const { t } = text;
    if (row === undefined || context.returns === null) {
        return {
            note: null,
            errors: { return: t('Find the bill the goods were sold on.') },
        };
    }

    const today = indiaToday();
    const worked = workOutReturn(
        row,
        request.lines,
        context.returns,
        today,
        text,
    );
    if (worked.built === null) {
        return { note: null, errors: worked.errors };
    }

    // What its receipt prints (A7-1c), saved with the note: the note as it
    // shows, with the shop's state's levy. Rust writes in the shop's details
    // and the counter's code, and the number, date and refunds from the
    // entry.
    const receipt = {
        note: creditNoteOf(row, worked.built, shop, today, t),
        levy: levyOf(shop.state_code),
        counter: null,
    };
    let answer: NoteAnswer;
    try {
        answer = await invoke<NoteAnswer>('return_save', {
            note: noteBody(request, worked.built, receipt),
        });
    } catch (error) {
        void log('warn', 'A credit note could not be saved on this PC');

        return {
            note: null,
            errors: {
                refunds:
                    error === 'signed_out' || error === 'must_change'
                        ? t(
                              'The return wasn’t saved: nobody is signed in. Sign in with your PIN, then take the return again.',
                          )
                        : t(
                              'The return wasn’t saved on this PC, and nothing was printed. Try again; if it keeps happening, restart the app.',
                          ),
            },
        };
    }

    if (answer.saved === null) {
        return {
            note: null,
            errors: saveRefusalOf(
                answer.refused ?? {
                    key: 'malformed',
                    field: null,
                    date: null,
                    line_no: null,
                    mode: null,
                },
                request,
                row,
                context.returns,
                worked.built.tax.totalPaise,
                words,
                t,
            ),
        };
    }

    const note = creditNoteOf(
        row,
        worked.built,
        shop,
        answer.saved.entry.date,
        t,
    );

    return {
        note: {
            ...note,
            id: answer.saved.id,
            number: answer.saved.number,
            refunds: request.refunds,
        },
        errors: null,
    };
}

/**
 * The returned bill's customer for an exchange's new bill (A7-2b): none for
 * a walk-in; else from this PC's pulled customers, by the ID the bill
 * names, never the phone. Throws an `ExchangeRefusal` when the customer
 * isn't on the PC yet.
 */
export async function exchangeCustomer(
    row: BillRow | undefined,
    t: UiText['t'],
): Promise<CounterCustomer | null> {
    if (row === undefined) {
        throw new ExchangeRefusal(t('Find the bill the goods were sold on.'));
    }

    if (row.party_id === null) {
        return null;
    }

    try {
        const found = await invoke<CustomerRow>('exchange_customer', {
            partyId: row.party_id,
        });

        return { ...customerOf(found), phone: null };
    } catch (error) {
        throw new ExchangeRefusal(
            error === 'customer_not_here'
                ? t(
                      'This bill’s customer isn’t on this PC yet, so the exchange can’t bill them. Connect to the internet and wait for the items to update, or take a return, then a new sale.',
                  )
                : error === 'not_allowed'
                  ? exchangeNotAllowed(t)
                  : t(
                        'The bill’s customer could not be read on this PC. Try again; if it keeps happening, restart the app.',
                    ),
        );
    }
}

function exchangeNotAllowed(t: UiText['t']): string {
    return t(
        'You can’t take an exchange here: your role needs “Create bills and take payments” and “Accept returns within the role’s return limit” at this counter.',
    );
}

/** What `exchange_save` refuses (store::exchanges::RefusalView). */
type ExchangeRefusalRow = {
    key: string;
    /** Which document it is about; none for the exchange as a whole. */
    document: 'return' | 'bill' | null;
    field: string | null;
    doc_type: string | null;
    date: string | null;
    line_no: number | null;
    mode: string | null;
};

type ExchangeAnswerRow = {
    saved: {
        note: { id: string; number: string; entry: { date: string } };
        bill: SavedRow;
    } | null;
    refused: ExchangeRefusalRow | null;
};

/** The return's refusals go back to the return screen, under `return.`. */
function onReturn(errors: Record<string, string>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).map(([key, reason]) => [
            `return.${key}`,
            reason,
        ]),
    );
}

/**
 * What `exchange_save` refused, where the screens show it: the return's
 * under `return.` (the return screen takes over), the new bill's by its
 * field, and the exchange's own in the payment panel.
 */
export function exchangeRefusalOf(
    refused: ExchangeRefusalRow,
    request: ExchangeSaveRequest,
    row: BillRow | undefined,
    returns: TillReturns,
    total: number,
    words: SaveWords,
    t: UiText['t'],
): Record<string, string> {
    if (refused.document === 'return') {
        return onReturn(
            saveRefusalOf(
                refused,
                {
                    id: request.id,
                    invoice_id: request.invoice_id,
                    lines: request.lines,
                    refunds: request.refunds,
                },
                row,
                returns,
                total,
                words,
                t,
            ),
        );
    }

    if (refused.document === 'bill') {
        return saveRefusal(refused, words, t);
    }

    switch (refused.key) {
        case 'not_allowed':
            return { payments: exchangeNotAllowed(t) };
        case 'part_saved':
            return {
                payments: t(
                    'Part of this exchange was saved already, by someone else or on its own. Start a new exchange.',
                ),
            };
        case 'other_customer':
            return {
                payments: t(
                    'An exchange bills the customer of the bill returned. To bill anyone else, take a return, then a new sale.',
                ),
            };
        case 'payments_not_needed':
            return {
                payments: t(
                    'The return covers the new bill, so nothing is paid: refund the difference instead.',
                ),
            };
        case 'refunds_not_needed':
            return {
                payments: t(
                    'The new bill is more than the return, so nothing is refunded: take the difference as payment instead.',
                ),
            };
        default:
            // The PC's clock, date, lease or shop: as a bill's save says it.
            return saveRefusal(refused, words, t);
    }
}

/**
 * Saves an exchange on this PC (A7-2b): the note and the new bill worked
 * out again on the day it saves, then both through `exchange_save`, which
 * sets the smaller total against the other and numbers both in one
 * transaction. Never throws: a failure is a refusal the cashier reads.
 */
export async function saveExchange(
    request: ExchangeSaveRequest,
    row: BillRow | undefined,
    context: BillingContext,
    shop: ShopRow,
    words: SaveWords,
    text: UiText,
    queue = billQueue,
): Promise<ExchangeSaveAnswer> {
    const { t } = text;
    if (row === undefined || context.returns === null || !context.exchanges) {
        return {
            exchange: null,
            errors: {
                'return.return': t('Find the bill the goods were sold on.'),
            },
        };
    }

    const today = indiaToday();
    const worked = workOutReturn(
        row,
        request.lines,
        context.returns,
        today,
        text,
    );
    if (worked.built === null) {
        return { exchange: null, errors: onReturn(worked.errors) };
    }

    // The new bill is the returned bill's customer's, whoever the screen
    // shows: Rust refuses any other.
    const sale = {
        ...request.sale,
        id: request.bill_id,
        party_id: row.party_id,
        payments: request.payments,
    };
    const built = await workOut(sale, context, shop, today, t);
    if (built.bill === null) {
        return { exchange: null, errors: built.errors };
    }

    const note = creditNoteOf(row, worked.built, shop, today, t);
    let answer: ExchangeAnswerRow;
    try {
        answer = await queue.run(() =>
            invoke<ExchangeAnswerRow>('exchange_save', {
                note: noteBody(
                    {
                        id: request.id,
                        invoice_id: request.invoice_id,
                        lines: request.lines,
                        refunds: request.refunds,
                    },
                    worked.built,
                    { note, levy: levyOf(shop.state_code), counter: null },
                ),
                bill: saveBody(sale, built.terms, {
                    header: receiptHeader(shop),
                    counter: shop.counter_code,
                    bill: built.bill,
                }),
            }),
        );
    } catch (error) {
        void log('warn', 'An exchange could not be saved on this PC');

        return {
            exchange: null,
            errors: {
                payments:
                    error === 'signed_out' || error === 'must_change'
                        ? t(
                              'The exchange wasn’t saved: nobody is signed in. Sign in with your PIN, then take the exchange again.',
                          )
                        : t(
                              'The exchange wasn’t saved on this PC, and nothing was printed. Save again; if it keeps happening, restart the app.',
                          ),
            },
        };
    }

    if (answer.saved === null) {
        return {
            exchange: null,
            errors: exchangeRefusalOf(
                answer.refused ?? {
                    key: 'malformed',
                    document: 'return',
                    field: null,
                    doc_type: null,
                    date: null,
                    line_no: null,
                    mode: null,
                },
                request,
                row,
                context.returns,
                worked.built.tax.totalPaise,
                words,
                t,
            ),
        };
    }

    // The smaller total is set against the other; the rest is refunded or
    // paid, as the screen settled it.
    const { note: savedNote, bill: savedBill } = answer.saved;
    const set = Math.min(
        worked.built.tax.totalPaise,
        built.bill.totals.total_paise,
    );
    const invoice = savedInvoice(savedBill, built.bill, request.payments);

    return {
        exchange: {
            note: {
                ...creditNoteOf(
                    row,
                    worked.built,
                    shop,
                    savedNote.entry.date,
                    t,
                ),
                id: savedNote.id,
                number: savedNote.number,
                refunds: [
                    { mode: 'exchange', amount_paise: set },
                    ...request.refunds,
                ],
                exchanged_for: savedBill.number,
            },
            invoice: {
                ...invoice,
                payments: [
                    {
                        mode: 'exchange',
                        amount_paise: set,
                        tendered_paise: null,
                        credit_note_number: savedNote.number,
                    },
                    ...request.payments,
                ],
            },
        },
        errors: null,
    };
}
