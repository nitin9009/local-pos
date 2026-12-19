import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    InvitationStatus,
    InvitationWhen,
} from '@/components/invitation-status';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

afterEach(() => cleanup());

/*
 * An invitation saved but not yet emailed (the queued job issues its token
 * and expiry) is "Sending", never "Expired · Expired on —".
 */
describe('invitation status', () => {
    it('says an invitation is being sent until its email goes', () => {
        render(
            <>
                <InvitationStatus status="sending" />
                <InvitationWhen
                    invitation={{
                        status: 'sending',
                        expires_at: null,
                        accepted_at: null,
                        revoked_at: null,
                    }}
                />
            </>,
        );

        expect(screen.getByText('Sending')).toBeTruthy();
        expect(
            screen.getByText(
                'Being sent. If it hasn’t arrived in a few minutes, send it again.',
            ),
        ).toBeTruthy();
        expect(screen.queryByText(/Expired/)).toBeNull();
    });
});
