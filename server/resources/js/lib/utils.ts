import type { InertiaLinkProps } from '@inertiajs/react';

export { cn } from '@local-pos/ui';

export function toUrl(url: NonNullable<InertiaLinkProps['href']>): string {
    return typeof url === 'string' ? url : url.url;
}
