import { useState } from 'react';
import FormField from '@/components/form-field';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';

/** A price list's name, percentage and rounding: for a new one, or to change it. */
export default function PriceListFields({
    idPrefix,
    list,
    nameMax,
    errors,
}: {
    idPrefix: string;
    list?: { name: string; discount: string; round_to_rupee: boolean };
    nameMax: number;
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTrans();
    const [round, setRound] = useState(list?.round_to_rupee ?? false);

    return (
        <div className="grid gap-3">
            <div className="grid gap-3 sm:grid-cols-2">
                <FormField
                    id={`${idPrefix}-name`}
                    label={t('Name')}
                    error={errors.name}
                >
                    <Input
                        id={`${idPrefix}-name`}
                        name="name"
                        required
                        maxLength={nameMax}
                        defaultValue={list?.name}
                    />
                </FormField>
                <FormField
                    id={`${idPrefix}-discount`}
                    label={t('Percentage off the normal price (optional)')}
                    error={errors.discount}
                >
                    <Input
                        id={`${idPrefix}-discount`}
                        name="discount"
                        inputMode="decimal"
                        maxLength={10}
                        defaultValue={list?.discount}
                    />
                </FormField>
            </div>
            <input
                type="hidden"
                name="round_to_rupee"
                value={round ? '1' : '0'}
            />
            <div className="flex items-center gap-2 text-sm">
                <input
                    id={`${idPrefix}-round`}
                    type="checkbox"
                    data-field="round_to_rupee"
                    checked={round}
                    onChange={(event) => setRound(event.target.checked)}
                />
                <Label htmlFor={`${idPrefix}-round`}>
                    {t('Round worked-out prices to the nearest ₹1')}
                </Label>
            </div>
            <InputError
                id={`${idPrefix}-round-error`}
                message={errors.round_to_rupee}
            />
        </div>
    );
}
