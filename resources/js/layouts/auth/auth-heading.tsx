import { Head } from '@inertiajs/react';

/**
 * Título y descripción de una pantalla de acceso. El título va también a la pestaña (`<Head>`), para que los dos digan
 * siempre lo mismo (DESIGN.md §1).
 */
export function AuthHeading({
    title = '',
    description,
}: {
    title?: string;
    description?: string;
}) {
    return (
        <div className="space-y-2">
            <Head title={title} />
            <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                {title}
            </h1>
            {description && (
                <p className="text-sm text-muted-foreground">{description}</p>
            )}
        </div>
    );
}
