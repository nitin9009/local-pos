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
