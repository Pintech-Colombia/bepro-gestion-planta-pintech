/**
 * Layout del login y de «¿Olvidaste tu contraseña?»: la foto a la izquierda (solo desde `md`) y el formulario a la
 * derecha. Ni la foto ni el formulario llevan textos que describan el sistema: quien llegue sin cuenta no debe saber
 * qué hay detrás.
 *
 * La foto (`side-login.webp`) se generó con Gemini (IA) el 2026-12-10: no lleva crédito. Se sirve a 1000×1333 en WebP
 * (unos 85 KB); si se cambia, se reduce igual (Squoosh) antes de subirla.
 */
import { Link, usePage } from '@inertiajs/react';
import { Card } from '@/components/ui/card';
import { AuthHeading } from '@/layouts/auth/auth-heading';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSplitLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { name, companyName } = usePage().props;

    return (
        <div className="flex min-h-svh items-center justify-center bg-background p-4">
            <Card className="w-full max-w-4xl flex-row gap-0 overflow-hidden py-0">
                <div className="relative hidden w-1/2 md:block">
                    <img
                        src="/images/side-login.webp"
                        alt=""
                        // En el celular el panel está oculto: así el navegador no la descarga.
                        loading="lazy"
                        className="absolute inset-0 size-full object-cover"
                        draggable={false}
                    />
                    <div className="absolute inset-0 bg-primary/40" />
                </div>

                <div className="flex w-full flex-col justify-center gap-6 px-6 py-10 sm:px-10 md:w-1/2">
                    {/* Lleva al inicio, igual que en las demás pantallas de acceso. */}
                    <Link href={home()} className="inline-flex self-start">
                        <img
                            src="/images/logo-pintech.png"
                            alt={name}
                            className="h-10 w-auto"
                            draggable={false}
                        />
                    </Link>
                    <AuthHeading title={title} description={description} />
                    {children}
                    <p className="text-xs text-muted-foreground">
                        © {new Date().getFullYear()} {companyName}
                    </p>
                </div>
            </Card>
        </div>
    );
}
