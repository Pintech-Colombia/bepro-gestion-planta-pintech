import type { ComponentProps, ReactNode } from 'react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';

type CopyButtonProps = Omit<
    ComponentProps<typeof Button>,
    'type' | 'onClick' | 'children' | 'asChild'
> & {
    /** Lo que se copia. */
    text: string;
    label: string;
    icon?: ReactNode;
};

/**
 * Copia un texto y lo confirma en el mismo botón. El navegador puede negarse (permiso bloqueado, página sin foco): se
 * dice, porque si no la persona pegaría lo que tenía copiado antes creyendo que es esto.
 */
export function CopyButton({ text, label, icon, ...props }: CopyButtonProps) {
    const [, copy] = useClipboard();
    const [result, setResult] = useState<string | null>(null);

    const handleCopy = async () => {
        setResult((await copy(text)) ? 'Copiado' : 'No se pudo copiar');
        window.setTimeout(() => setResult(null), 2000);
    };

    return (
        <Button {...props} type="button" onClick={handleCopy}>
            {icon}
            {result ?? label}
        </Button>
    );
}
