const CHARACTERS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
const FORMAT = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/;

/** A GSTIN as it is stored: capitals, no spaces. */
export function normaliseGstin(text: string): string {
    return text.replace(/\s+/g, '').toUpperCase();
}

/**
 * Whether the text is a well-formed GSTIN: its format, and its 15th
 * character's mod-36 check. The server decides (App\Settings\Gstin, which
 * this follows); here it only tells when one has been typed in full.
 */
export function isValidGstin(text: string): boolean {
    const gstin = normaliseGstin(text);

    if (!FORMAT.test(gstin)) {
        return false;
    }

    let sum = 0;

    for (let position = 0; position < 14; position++) {
        const product =
            CHARACTERS.indexOf(gstin[position]) * (position % 2 === 0 ? 1 : 2);
        sum += Math.floor(product / 36) + (product % 36);
    }

    return gstin[14] === CHARACTERS[(36 - (sum % 36)) % 36];
}
