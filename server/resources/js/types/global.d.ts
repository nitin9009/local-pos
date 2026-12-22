import type { Auth } from '@/types/auth';
import type { ServerNavItem, Tenant } from '@/types/navigation';

declare module 'react' {
    // Module augmentation must repeat React's type parameter, even though it is unused here.
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            tenant: Tenant | null;
            locale: string;
            locales: Record<string, string>;
            translations: Record<string, string>;
            navigation: ServerNavItem[];
            // Deferred (loaded after the page): undefined until then.
            noticeBell?: { unread: number } | null;
            // Suggest two-factor sign-in (ADR 0027 amendment).
            twoFactorPrompt?: boolean;
            // The "POS counter" button (ADR 0035 §6): sales.bill somewhere.
            counterButton?: boolean;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
