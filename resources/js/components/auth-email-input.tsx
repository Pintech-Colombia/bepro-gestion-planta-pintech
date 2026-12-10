import { Mail } from 'lucide-react';
import type { ComponentProps } from 'react';
import { Input } from '@/components/ui/input';

/** El campo de correo de las pantallas de acceso (login y recuperación), con el ícono del sobre. */
export function AuthEmailInput(props: ComponentProps<typeof Input>) {
    return (
        <div className="relative">
            <Mail
                aria-hidden="true"
                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                type="email"
                name="email"
                autoComplete="email"
                placeholder="nombre@empresa.com"
                {...props}
                className="pl-9"
            />
        </div>
    );
}
