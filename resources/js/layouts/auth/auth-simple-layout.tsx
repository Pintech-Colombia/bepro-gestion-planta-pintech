/**
 * Layout de las pantallas de acceso: el logo arriba, una tarjeta centrada con el título y el formulario, y el pie con la
 * razón social. No lleva fotos ni textos que describan el sistema: quien llegue al login sin cuenta no debe saber qué
 * hay detrás.
 */
import { Link, usePage } from '@inertiajs/react';
import { Card, CardContent } from '@/components/ui/card';
import { AuthHeading } from '@/layouts/auth/auth-heading';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { name, companyName } = usePage().props;

    return (
        <div className="flex min-h-svh flex-col bg-background">
            <header className="mx-auto w-full max-w-5xl px-4 pt-6 sm:px-6 sm:pt-10">
                {/* Con sesión abierta (confirmar contraseña, verificar correo), es la salida de vuelta al sistema. */}
                <Link href={home()} className="inline-flex">
                    <img
                        src="/images/logo-pintech.png"
                        alt={name}
                        className="h-10 w-auto sm:h-12"
                        draggable={false}
                    />
                </Link>
            </header>

            <main className="flex flex-1 items-center justify-center px-4 py-10 sm:px-6">
                <Card className="w-full max-w-md py-8 sm:py-10">
                    <CardContent className="flex flex-col gap-6 sm:px-10">
                        <AuthHeading title={title} description={description} />
                        {children}
                    </CardContent>
                </Card>
            </main>

            <footer className="mx-auto w-full max-w-5xl px-4 pb-6 sm:px-6">
                <p className="border-t pt-5 text-xs text-muted-foreground">
                    © {new Date().getFullYear()} {companyName}
                </p>
            </footer>
        </div>
    );
}
