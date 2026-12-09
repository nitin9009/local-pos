import { EmptyState } from '@local-pos/ui';
import { Form, Head } from '@inertiajs/react';
import { Ruler } from 'lucide-react';
import { ActionButton, ConfirmAction } from '@/components/confirm-action';
import FormErrors from '@/components/form-errors';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { tk, useTrans } from '@/lib/i18n';
import {
    archive as archiveUnit,
    restore as restoreUnit,
    index as unitsIndex,
    store as storeUnit,
    update as updateUnit,
} from '@/routes/units';
import {
    archive as archiveConversion,
    store as storeConversion,
} from '@/routes/units/conversions';

type Unit = {
    id: string;
    name: string;
    symbol: string;
    uqc_code: string;
    uqc_name: string;
    decimals: number;
    is_default: boolean;
};

type UnitLabel = { id: string; name: string; symbol: string } | null;

type Conversion = {
    id: string;
    from: UnitLabel;
    to: UnitLabel;
    factor: string;
};

type Props = {
    units: Unit[];
    archivedUnits: { id: string; name: string; symbol: string }[];
    conversions: Conversion[];
    uqcCodes: { code: string; name: string }[];
    canManage: boolean;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';

/**
 * Units of measure and their fixed conversions (ADR 0026 §2). Each unit
 * maps to a GST unit code (UQC) for returns. Units and conversions are
 * archived, never deleted; a wrong conversion is archived and added again.
 */
export default function UnitsIndex({
    units,
    archivedUnits,
    conversions,
    uqcCodes,
    canManage,
}: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Units')} />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title={t('Units')}
                    description={t(
                        'The units you sell and buy in, each with its GST unit code (UQC) for returns.',
                    )}
                />

                {canManage && <UnitForm uqcCodes={uqcCodes} />}

                <section aria-labelledby="units-heading" className="grid gap-4">
                    <h2 id="units-heading" className="text-lg font-semibold">
                        {t('Units in use')}
                    </h2>
                    {units.length === 0 ? (
                        <EmptyState
                            icon={<Ruler />}
                            title={t('No units yet')}
                            description={t(
                                'Add the units your items are counted, weighed or measured in.',
                            )}
                        />
                    ) : (
                        <ul className="grid gap-3">
                            {units.map((unit) => (
                                <UnitRow
                                    key={unit.id}
                                    unit={unit}
                                    uqcCodes={uqcCodes}
                                    canManage={canManage}
                                />
                            ))}
                        </ul>
                    )}
                    {archivedUnits.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold">
                                {t('Archived units')}
                            </h3>
                            <ul className="grid gap-2">
                                {archivedUnits.map((unit) => (
                                    <li
                                        key={unit.id}
                                        className="flex flex-wrap items-center gap-3 text-sm"
                                    >
                                        <span id={`archived-unit-${unit.id}`}>
                                            {unit.name} ({unit.symbol})
                                        </span>
                                        {canManage && (
                                            <ActionButton
                                                form={restoreUnit.form(unit.id)}
                                                label={t('Restore')}
                                                describedBy={`archived-unit-${unit.id}`}
                                            />
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </section>

                <section
                    aria-labelledby="conversions-heading"
                    className="grid gap-4"
                >
                    <h2
                        id="conversions-heading"
                        className="text-lg font-semibold"
                    >
                        {t('Conversions')}
                    </h2>
                    {conversions.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('No conversions yet.')}
                        </p>
                    ) : (
                        <ul className="grid gap-2">
                            {conversions.map((conversion) => (
                                <ConversionRow
                                    key={conversion.id}
                                    conversion={conversion}
                                    canManage={canManage}
                                />
                            ))}
                        </ul>
                    )}
                    {canManage && units.length > 1 && (
                        <ConversionForm units={units} />
                    )}
                </section>
            </div>
        </>
    );
}

function UnitFields({
    idPrefix,
    unit,
    uqcCodes,
    errors,
}: {
    idPrefix: string;
    unit?: Unit;
    uqcCodes: Props['uqcCodes'];
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-name`}>{t('Name')}</Label>
                <Input
                    id={`${idPrefix}-name`}
                    name="name"
                    required
                    maxLength={50}
                    defaultValue={unit?.name}
                />
                <InputError
                    id={`${idPrefix}-name-error`}
                    message={errors.name}
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-symbol`}>{t('Symbol')}</Label>
                <Input
                    id={`${idPrefix}-symbol`}
                    name="symbol"
                    required
                    maxLength={10}
                    defaultValue={unit?.symbol}
                />
                <InputError
                    id={`${idPrefix}-symbol-error`}
                    message={errors.symbol}
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-uqc`}>
                    {t('GST unit code (UQC)')}
                </Label>
                <select
                    id={`${idPrefix}-uqc`}
                    name="uqc_code"
                    required
                    className={selectClass}
                    defaultValue={unit?.uqc_code ?? ''}
                >
                    <option value="" disabled>
                        {t('Choose the code')}
                    </option>
                    {uqcCodes.map((code) => (
                        <option key={code.code} value={code.code}>
                            {code.code} · {code.name}
                        </option>
                    ))}
                </select>
                <InputError
                    id={`${idPrefix}-uqc-error`}
                    message={errors.uqc_code}
                />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-decimals`}>
                    {t('Decimal places in a quantity')}
                </Label>
                <select
                    id={`${idPrefix}-decimals`}
                    name="decimals"
                    className={selectClass}
                    defaultValue={String(unit?.decimals ?? 0)}
                >
                    {[0, 1, 2, 3].map((places) => (
                        <option key={places} value={places}>
                            {places}
                        </option>
                    ))}
                </select>
                <InputError
                    id={`${idPrefix}-decimals-error`}
                    message={errors.decimals}
                />
            </div>
        </div>
    );
}

function UnitForm({ uqcCodes }: { uqcCodes: Props['uqcCodes'] }) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...storeUnit.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4">
                    <legend className="text-base font-semibold">
                        {t('Add a unit')}
                    </legend>
                    <FormErrors errors={errors} />
                    <UnitFields
                        idPrefix="new-unit"
                        uqcCodes={uqcCodes}
                        errors={errors}
                    />
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Add unit')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

function UnitRow({
    unit,
    uqcCodes,
    canManage,
}: {
    unit: Unit;
    uqcCodes: Props['uqcCodes'];
    canManage: boolean;
}) {
    const { t } = useTrans();
    const nameId = `unit-${unit.id}-name`;

    return (
        <li className="grid gap-3 rounded-xl border p-4">
            <div className="flex flex-wrap items-center gap-2">
                <span id={nameId} className="font-medium">
                    {unit.name}
                </span>
                <span className="font-mono text-sm text-muted-foreground">
                    {unit.symbol}
                </span>
                {unit.is_default && (
                    <Badge variant="secondary">{t('Default')}</Badge>
                )}
            </div>
            <dl className="grid gap-1 text-sm sm:grid-cols-2">
                <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                        {t('GST unit code (UQC)')}
                    </dt>
                    <dd>
                        <span className="font-mono">{unit.uqc_code}</span> ·{' '}
                        {unit.uqc_name}
                    </dd>
                </div>
                <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                        {t('Decimal places in a quantity')}
                    </dt>
                    <dd>{unit.decimals}</dd>
                </div>
            </dl>
            {canManage && (
                <div className="flex flex-wrap items-start gap-3">
                    <details className="grow">
                        <summary className="cursor-pointer text-sm font-medium underline-offset-4 hover:underline">
                            {t('Change')}
                            <span className="sr-only"> {unit.name}</span>
                        </summary>
                        <Form
                            noValidate
                            {...updateUnit.form(unit.id)}
                            options={{ preserveScroll: true }}
                            className="mt-3 grid gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors errors={errors} />
                                    <UnitFields
                                        idPrefix={`unit-${unit.id}`}
                                        unit={unit}
                                        uqcCodes={uqcCodes}
                                        errors={errors}
                                    />
                                    <div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {t('Save')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </details>
                    <ConfirmAction
                        form={archiveUnit.form(unit.id)}
                        label={t('Archive')}
                        describedBy={nameId}
                        title={t('Archive “:name”?', { name: unit.name })}
                        description={t(
                            'Items counted in it keep it, but no new item or pack can use it until it’s restored.',
                        )}
                        confirmLabel={t('Archive the unit')}
                    />
                </div>
            )}
        </li>
    );
}

function ConversionRow({
    conversion,
    canManage,
}: {
    conversion: Conversion;
    canManage: boolean;
}) {
    const { t } = useTrans();
    const textId = `conversion-${conversion.id}`;

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3">
            <span id={textId}>
                {t('1 :from = :factor :to', {
                    from: conversion.from?.symbol ?? '?',
                    factor: conversion.factor,
                    to: conversion.to?.symbol ?? '?',
                })}
            </span>
            {canManage && (
                <ConfirmAction
                    form={archiveConversion.form(conversion.id)}
                    label={t('Archive')}
                    describedBy={textId}
                    title={t('Archive this conversion?')}
                    description={t(
                        'Packs already made keep their size. To change a conversion, archive it and add the right one.',
                    )}
                    confirmLabel={t('Archive the conversion')}
                />
            )}
        </li>
    );
}

function ConversionForm({ units }: { units: Unit[] }) {
    const { t } = useTrans();

    return (
        <Form
            noValidate
            {...storeConversion.form()}
            options={{ preserveScroll: true }}
            resetOnSuccess
            className="grid gap-4 rounded-xl border p-4"
        >
            {({ processing, errors }) => (
                <fieldset className="grid gap-4">
                    <legend className="text-base font-semibold">
                        {t('Add a conversion')}
                    </legend>
                    <FormErrors errors={errors} />
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="grid gap-2">
                            <Label htmlFor="conversion-from">
                                {t('One of this unit')}
                            </Label>
                            <select
                                id="conversion-from"
                                name="from_unit_id"
                                required
                                className={selectClass}
                                defaultValue=""
                            >
                                <option value="" disabled>
                                    {t('Choose a unit')}
                                </option>
                                {units.map((unit) => (
                                    <option key={unit.id} value={unit.id}>
                                        {unit.name} ({unit.symbol})
                                    </option>
                                ))}
                            </select>
                            <InputError
                                id="conversion-from-error"
                                message={errors.from_unit_id}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="conversion-factor">
                                {t('Equals this many')}
                            </Label>
                            <Input
                                id="conversion-factor"
                                name="factor"
                                required
                                inputMode="decimal"
                                maxLength={20}
                                className="font-mono"
                            />
                            <InputError
                                id="conversion-factor-error"
                                message={errors.factor}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="conversion-to">
                                {t('Of this unit')}
                            </Label>
                            <select
                                id="conversion-to"
                                name="to_unit_id"
                                required
                                className={selectClass}
                                defaultValue=""
                            >
                                <option value="" disabled>
                                    {t('Choose a unit')}
                                </option>
                                {units.map((unit) => (
                                    <option key={unit.id} value={unit.id}>
                                        {unit.name} ({unit.symbol})
                                    </option>
                                ))}
                            </select>
                            <InputError
                                id="conversion-to-error"
                                message={errors.to_unit_id}
                            />
                        </div>
                    </div>
                    <div>
                        <Button type="submit" disabled={processing}>
                            {t('Add conversion')}
                        </Button>
                    </div>
                </fieldset>
            )}
        </Form>
    );
}

UnitsIndex.layout = {
    breadcrumbs: [
        {
            title: tk('Units'),
            href: unitsIndex(),
        },
    ],
};
