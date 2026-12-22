/**
 * Every date and time a user reads, in one unambiguous form: the month as a
 * word, never 4/12/2026, which reads as April in some places and December
 * in others. "4 Dec 2026, 7:07 pm" in English, "4 दिस॰ 2026, 7:07 pm" in
 * Hindi, both in Indian conventions.
 *
 * Options are spelled out rather than dateStyle, whose output varies with
 * the browser's ICU data. DateFormatsTest refuses date formatting anywhere
 * else in resources/js.
 */

type Iso = string | null | undefined;

const DATE: Intl.DateTimeFormatOptions = {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
};

const TIME: Intl.DateTimeFormatOptions = {
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
};

function intlLocale(locale: string): string {
    return `${locale}-IN`;
}

function format(
    iso: Iso,
    locale: string,
    options: Intl.DateTimeFormatOptions,
    empty: string,
): string {
    if (iso === null || iso === undefined || iso === '') {
        return empty;
    }

    const text = new Intl.DateTimeFormat(intlLocale(locale), options).format(
        new Date(iso),
    );

    // ICU's Indian English spells September alone with four letters
    // ("22 Sept 2025" beside "1 Jul 2017"). One style everywhere: "Sep".
    return locale === 'en' ? text.replace(/\bSept\b/, 'Sep') : text;
}

/** "4 Dec 2026, 7:07 pm" */
export function formatDateTime(iso: Iso, locale: string, empty = ''): string {
    return format(iso, locale, { ...DATE, ...TIME }, empty);
}

/** "4 Dec 2026, 7:07:05 pm": for audit trails, where order within a minute matters. */
export function formatDateTimeSeconds(
    iso: Iso,
    locale: string,
    empty = '',
): string {
    return format(iso, locale, { ...DATE, ...TIME, second: '2-digit' }, empty);
}

/** "4 Dec 2026" */
export function formatDate(iso: Iso, locale: string, empty = ''): string {
    return format(iso, locale, DATE, empty);
}

/**
 * "22 Sep 2025" for a calendar date with no time ("2025-09-22"), such as
 * the date a tax rate takes effect: the same day in every time zone.
 */
export function formatCalendarDate(
    ymd: Iso,
    locale: string,
    empty = '',
): string {
    return format(ymd, locale, { ...DATE, timeZone: 'UTC' }, empty);
}

/** "7:07 pm": only where the day is plain from the context (today, a live window). */
export function formatTime(iso: Iso, locale: string, empty = ''): string {
    return format(iso, locale, TIME, empty);
}

/**
 * "Nov 2026" for a month ("2026-11"), such as a bill's tax period: the same
 * month in every time zone.
 */
export function formatMonth(ym: Iso, locale: string, empty = ''): string {
    if (ym === null || ym === undefined || ym === '') {
        return empty;
    }

    return format(
        `${ym}-01`,
        locale,
        { month: 'short', year: 'numeric', timeZone: 'UTC' },
        empty,
    );
}
