import type { ErrorEvent } from '@sentry/react';
import { describe, expect, it } from 'vitest';
import { scrubBreadcrumb, scrubEvent } from '@/lib/sentry';

const PAGE = 'https://app.test/clients?search=Cliente+Privado#nit-900123';

describe('scrubEvent', () => {
    const event = {
        type: undefined,
        user: { id: '7', email: 'privado@pintech.test', username: 'Privado' },
        request: {
            url: PAGE,
            headers: { 'User-Agent': 'iPhone', Referer: PAGE },
        },
        extra: { arguments: ['Cliente Privado'] },
        exception: {
            values: [
                {
                    type: 'Error',
                    value: 'No se pudo avisar a privado@pintech.test',
                    stacktrace: { frames: [{ filename: PAGE, lineno: 1 }] },
                },
            ],
        },
    } as ErrorEvent;

    it('keeps the error, the page and the user id, and nothing private', () => {
        const scrubbed = scrubEvent(event, PAGE);

        expect(scrubbed.request).toEqual({ url: 'https://app.test/clients' });
        expect(scrubbed.user).toEqual({ id: '7' });
        expect(scrubbed.exception?.values?.[0].value).toBe(
            'No se pudo avisar a [correo]',
        );
        expect(JSON.stringify(scrubbed)).not.toMatch(
            /privado|900123|iPhone|Referer/i,
        );
    });

    it('cleans the addresses and emails inside the error text', () => {
        const text =
            'Network error (https://app.test/clients?search=Cliente+Privado) /lots?q=Privado privado@pintech.test';
        const scrubbed = scrubEvent(
            {
                type: undefined,
                message: text,
                exception: { values: [{ type: 'Error', value: text }] },
            },
            PAGE,
        );

        expect(scrubbed.message).toBe(
            'Network error (https://app.test/clients /lots [correo]',
        );
        expect(scrubbed.exception?.values?.[0].value).toBe(scrubbed.message);
    });

    it('hides the token of the password reset link', () => {
        const { request } = scrubEvent(
            event,
            'https://app.test/reset-password/abc123?email=a@b.test',
        );

        expect(request?.url).toBe('https://app.test/reset-password/[token]');
    });
});

describe('scrubBreadcrumb', () => {
    it('keeps only the address, the method and the status', () => {
        const scrubbed = scrubBreadcrumb({
            category: 'fetch',
            message: 'Cliente Privado',
            data: {
                url: '/clients?search=Cliente+Privado',
                method: 'GET',
                status_code: 500,
                body: 'Cliente Privado',
            },
        });

        expect(scrubbed).toEqual({
            category: 'fetch',
            message: undefined,
            data: { url: '/clients', method: 'GET', status_code: 500 },
        });
    });
});
