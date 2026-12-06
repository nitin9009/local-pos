/**
 * A preview of invoice numbers (ADR 0025 §5), mirroring
 * App\Settings\SeriesFormat: {FY}, {FY:-}, {BR}, {CTR} and {SEQ:n}. The
 * server checks every rule again; this only shows the first number.
 */

export type SeriesSample = { year: number; branch: string; counter: string };

const TOKEN = /\{(FY|FY:-|BR|CTR|SEQ:(\d{1,2}))\}/g;

export function seriesPreview(format: string, sample: SeriesSample): string {
    const short = String(sample.year % 100).padStart(2, '0');
    const next = String((sample.year + 1) % 100).padStart(2, '0');

    return format.replace(
        TOKEN,
        (token: string, name: string, width?: string) => {
            switch (name) {
                case 'FY':
                    return `${short}${next}`;
                case 'FY:-':
                    return `${short}-${next}`;
                case 'BR':
                    return sample.branch;
                case 'CTR':
                    return sample.counter;
                default:
                    return '1'.padStart(Number(width ?? '1'), '0');
            }
        },
    );
}

/**
 * What's wrong with the format, as the form can tell before saving: the
 * first number is over 16 characters, or the text around the tokens has a
 * character GST doesn't allow. The server checks every rule again, with
 * the longest real codes.
 */
export function seriesProblem(
    format: string,
    sample: SeriesSample,
): 'characters' | 'length' | null {
    const literal = format.replace(TOKEN, '');

    if (literal !== '' && !/^[A-Za-z0-9/-]+$/.test(literal)) {
        return 'characters';
    }

    return seriesPreview(format, sample).length > 16 ? 'length' : null;
}
