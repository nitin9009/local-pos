import type { SVGAttributes } from 'react';

/**
 * A plain Local POS mark (a till receipt) until a real logo exists. It is
 * drawn with strokes in the current colour, so callers' `fill-current` has no
 * effect on it; the name beside it says what it is, so it is hidden from
 * screen readers.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            aria-hidden="true"
            focusable="false"
            {...props}
            viewBox="0 0 24 24"
            xmlns="http://www.w3.org/2000/svg"
        >
            <path
                d="M5.5 2.5h13v19l-2.6-1.7-2.6 1.7-2.6-1.7-2.6 1.7-2.6-1.7z"
                fill="none"
                stroke="currentColor"
                strokeWidth="1.8"
                strokeLinejoin="round"
            />
            <path
                d="M9 7.5h6M9 11.5h6M9 15.5h3.5"
                fill="none"
                stroke="currentColor"
                strokeWidth="1.8"
                strokeLinecap="round"
            />
        </svg>
    );
}
