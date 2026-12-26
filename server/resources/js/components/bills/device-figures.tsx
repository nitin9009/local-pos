import { tk, useTrans } from '@/lib/i18n';
import { formatRupees } from '@/lib/money';

/**
 * Where a counter app's bill and the server's working of it part (ADR
 * 0044): the bill posted as printed, and these are the server's figures,
 * or the gap an Admin accepted to Round-off. A credit note's the same way
 * (S7b-2), with whether it reduces GST: the server's cutoff wins.
 */
export type DeviceFiguresData = {
    printed_total_paise: number;
    server_total_paise: number | null;
    difference_paise: number;
    reason: 'recomputed' | 'accepted';
    lines: {
        line_no: number;
        field: string;
        printed: number | string;
        server: number | string | null;
    }[];
};

const FIELD_LABELS: Record<string, string> = {
    cgst_paise: tk('CGST (₹)'),
    sgst_paise: tk('SGST (₹)'),
    igst_paise: tk('IGST (₹)'),
    cess_paise: tk('Cess (₹)'),
    tax_rate: tk('Tax rate (%)'),
    tax_kind: tk('Tax kind'),
    total_paise: tk('Total (₹)'),
    round_off_paise: tk('Round-off (₹)'),
    gst_reduced: tk('Reduces GST'),
};

const YES_NO: Record<string, string> = { yes: tk('Yes'), no: tk('No') };

const TAX_KIND_LABELS: Record<string, string> = {
    taxable: tk('Taxable'),
    exempt: tk('Exempt'),
    nil_rated: tk('Nil-rated'),
    non_gst: tk('Non-GST'),
};

export default function DeviceFigures({
    figures,
    note = false,
}: {
    figures: DeviceFiguresData;
    /** A credit note's figures, not a bill's. */
    note?: boolean;
}) {
    const { t } = useTrans();
    const shown = (field: string, value: number | string | null): string => {
        if (value === null) {
            return '—';
        }

        if (field.endsWith('_paise') && typeof value === 'number') {
            return formatRupees(value);
        }

        if (field === 'gst_reduced') {
            return t(YES_NO[String(value)] ?? String(value));
        }

        return field === 'tax_kind'
            ? t(TAX_KIND_LABELS[String(value)] ?? String(value))
            : String(value);
    };

    return (
        <section aria-labelledby="bill-device-figures" className="space-y-2">
            <h2 id="bill-device-figures" className="font-semibold">
                {figures.reason === 'accepted'
                    ? t('Figures accepted as printed')
                    : t('The server’s figures differ')}
            </h2>
            <p className="text-sm text-muted-foreground">
                {note
                    ? figures.reason === 'accepted'
                        ? t(
                              'The counter app’s figures didn’t add up. An Admin accepted the credit note as printed, and the gap went to Round-off. The figures differ by ₹:amount in all.',
                              {
                                  amount: formatRupees(
                                      figures.difference_paise,
                                  ),
                              },
                          )
                        : t(
                              'The credit note is in the books as the counter app printed it, except that it reduces GST only where the server allows. Worked out on the server from its bill’s own tax, it differs by ₹:amount.',
                              {
                                  amount: formatRupees(
                                      figures.difference_paise,
                                  ),
                              },
                          )
                    : figures.reason === 'accepted'
                      ? t(
                            'The counter app’s figures didn’t add up. An Admin accepted the bill as printed, and ₹:amount went to Round-off.',
                            { amount: formatRupees(figures.difference_paise) },
                        )
                      : t(
                            'The bill is in the books as the counter app printed it. Worked out on the server with the tax rates in force on its date, it differs by ₹:amount.',
                            { amount: formatRupees(figures.difference_paise) },
                        )}
            </p>
            {figures.lines.length > 0 && (
                <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">
                            {t('Printed figures and the server’s')}
                        </caption>
                        <thead className="bg-muted text-muted-foreground">
                            <tr>
                                <th scope="col" className="px-3 py-2">
                                    {t('Line')}
                                </th>
                                <th scope="col" className="px-3 py-2">
                                    {t('Figure')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right"
                                >
                                    {t('Printed')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-3 py-2 text-right"
                                >
                                    {t('Server')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {figures.lines.map((line) => (
                                <tr
                                    key={`${line.line_no}-${line.field}`}
                                    className="border-t"
                                >
                                    <td className="px-3 py-2">
                                        {line.line_no === 0
                                            ? note
                                                ? t('Credit note')
                                                : t('Bill')
                                            : line.line_no}
                                    </td>
                                    <td className="px-3 py-2">
                                        {t(
                                            FIELD_LABELS[line.field] ??
                                                line.field,
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {shown(line.field, line.printed)}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {shown(line.field, line.server)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
