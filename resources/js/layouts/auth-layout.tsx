import { AuthFlashError } from '@/components/auth-flash-error';
import AuthLayoutTemplate from '@/layouts/auth/auth-simple-layout';
import AuthSplitTemplate from '@/layouts/auth/auth-split-layout';

export default function AuthLayout({
    title = '',
    description = '',
    children,
}: {
    title?: string;
    description?: string;
    children: React.ReactNode;
}) {
    return (
        <AuthLayoutTemplate title={title} description={description}>
            <AuthFlashError />
            {children}
        </AuthLayoutTemplate>
    );
}

/** El login y «¿Olvidaste tu contraseña?», con la foto al lado. */
export function AuthSplitLayout({
    title = '',
    description = '',
    children,
}: {
    title?: string;
    description?: string;
    children: React.ReactNode;
}) {
    return (
        <AuthSplitTemplate title={title} description={description}>
            <AuthFlashError />
            {children}
        </AuthSplitTemplate>
    );
}
