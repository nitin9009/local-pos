import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/lib/i18n';
import type { PriceRow } from '@/lib/price-lists';
import { rupees, sourceText } from '@/lib/price-lists';

/**
 * One price on a price list: what its customers pay with and without tax,
 * how the list came to it, the normal price and MRP beside it, and for
 * those who may see cost, the cost and margin.
 */
export default function PriceDetails({
    row,
    discount,
}: {
    row: PriceRow;
    discount: string;
}) {
    const { t } = useTrans();
    const belowCost =
        typeof row.margin_paise === 'number' && row.margin_paise < 0;

    return (
        <div className="grid gap-2 text-sm">
            <dl className="flex flex-wrap gap-x-6 gap-y-1">
                <Detail term={t('With tax')} strong>
                    {rupees(row.with_tax_paise)}
                </Detail>
                <Detail term={t('Without tax')} strong>
                    {rupees(row.without_tax_paise)}
                </Detail>
                <Detail term={t('Price basis')}>
                    {sourceText(row, discount, t)}
                </Detail>
                <Detail term={t('Normal price')}>
                    {rupees(row.normal_paise)}
                </Detail>
                <Detail term={t('MRP')}>{rupees(row.mrp_paise)}</Detail>
                {row.cost_paise !== undefined && (
                    <>
                        <Detail term={t('Cost')}>
                            {rupees(row.cost_paise)}
                        </Detail>
                        <Detail term={t('Margin')}>
                            {rupees(row.margin_paise)}
                        </Detail>
                    </>
                )}
            </dl>
            {(row.above_mrp || belowCost) && (
                <div className="flex flex-wrap gap-2">
                    {row.above_mrp && (
                        <Badge variant="destructive">
                            {t('Above the MRP')}
                        </Badge>
                    )}
                    {belowCost && (
                        <Badge variant="destructive">{t('Below cost')}</Badge>
                    )}
                </div>
            )}
        </div>
    );
}

function Detail({
    term,
    strong = false,
    children,
}: {
    term: string;
    strong?: boolean;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="text-muted-foreground">{term}</dt>
            <dd className={strong ? 'font-semibold' : undefined}>{children}</dd>
        </div>
    );
}
