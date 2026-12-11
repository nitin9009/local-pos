import { useState } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCalendarDate } from '@/lib/dates';
import { useTrans } from '@/lib/i18n';

/**
 * A date field that also shows the chosen date with the month as a word,
 * so it can't be misread as day-month or month-day. The sentence is
 * `shown`'s, such as "From 4 Dec 2026".
 */
export default function DateField({
    id,
    name,
    label,
    min,
    max,
    defaultValue,
    required = true,
    shown,
    error,
}: {
    id: string;
    name: string;
    label: string;
    min?: string;
    max?: string;
    defaultValue: string;
    required?: boolean;
    shown: (date: string) => string;
    error?: string;
}) {
    const { t, locale } = useTrans();
    const [value, setValue] = useState(defaultValue);

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="date"
                name={name}
                required={required}
                min={min}
                max={max}
                value={value}
                aria-describedby={`${id}-shown`}
                onChange={(event) => setValue(event.target.value)}
            />
            <p id={`${id}-shown`} className="text-sm text-muted-foreground">
                {value === ''
                    ? t('No date chosen')
                    : shown(formatCalendarDate(value, locale))}
            </p>
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}
