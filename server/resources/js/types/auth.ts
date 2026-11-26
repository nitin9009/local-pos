/** The signed-in user, as HandleInertiaRequests shares it (ADR 0019). */
export type User = {
    id: string;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled: boolean;
    is_super_admin: boolean;
    locale: string;
};

export type Auth = {
    user: User | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
