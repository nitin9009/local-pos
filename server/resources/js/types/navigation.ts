import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    /** A translation key, marked with tk(); translated where it renders. */
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
};

/** A sidebar entry built and permission-filtered on the server (App\Http\Navigation). */
export type ServerNavItem = {
    group: string;
    title: string;
    href: string;
    icon: string;
};

export type Tenant = {
    id: string;
    name: string;
};
