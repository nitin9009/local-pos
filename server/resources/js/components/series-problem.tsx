import { useTrans } from '@/lib/i18n';

/** What the form can already tell is wrong with a format (CGST Rule 46). */
export function SeriesProblem({
    problem,
}: {
    problem: 'characters' | 'length' | null;
}) {
    const { t } = useTrans();

    if (problem === null) {
        return null;
    }

    return (
        <p role="alert" className="text-sm text-destructive-foreground">
            {problem === 'length'
                ? t('GST invoice numbers can be at most 16 characters.')
                : t(
                      'Outside the {…} parts, use only letters, digits, "-" and "/".',
                  )}
        </p>
    );
}
