import { ArrowDown, ArrowLeftRight, ArrowUp } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

import { useEnumCase } from '@/hooks/use-enum-case';
import { pillClasses, toneClasses } from '@/lib/tones';
import { cn } from '@/lib/utils';
import type { InventoryMovementType } from '@/types/enums';

type MovementDirectionBadgeProps = {
    /** `entry` o `exit` (columna `type` de los movimientos de MP y PT), o `transfer` para un traslado de PT. */
    type: InventoryMovementType | 'transfer';
    className?: string;
};

/** Icono de cada dirección (DESIGN.md §4): lo único que decide el componente. */
const icons: Record<InventoryMovementType | 'transfer', LucideIcon> = {
    entry: ArrowDown,
    exit: ArrowUp,
    transfer: ArrowLeftRight,
};

/**
 * Pastilla de dirección de un movimiento de inventario: icono + etiqueta (DESIGN.md §4). El signo (+/−) va en la
 * cantidad de la fila, no aquí, para no repetirlo.
 *
 * La etiqueta y el tono salen del enum en PHP, como en `<StatusBadge>`: entrada y salida de `InventoryMovementType`, y
 * el traslado de `FinishedInventoryMovementReason` (es una razón, no un tipo). Sin la prop `enums` (sin sesión) se muestra
 * el valor tal cual, en neutro.
 */
export function MovementDirectionBadge({
    type,
    className,
}: MovementDirectionBadgeProps) {
    const enumCase = useEnumCase(
        type === 'transfer'
            ? 'FinishedInventoryMovementReason'
            : 'InventoryMovementType',
        type,
    );
    const Icon = icons[type];
    const label = enumCase?.label ?? type;

    return (
        <span
            className={cn(
                pillClasses,
                toneClasses[enumCase?.tone ?? 'neutral'],
                className,
            )}
        >
            <Icon className="size-3.5" aria-hidden="true" />
            {label}
        </span>
    );
}
