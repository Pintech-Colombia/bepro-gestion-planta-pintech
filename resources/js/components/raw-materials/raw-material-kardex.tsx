import { router } from '@inertiajs/react';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    CalendarCheck,
    CalendarClock,
    FileSpreadsheet,
} from 'lucide-react';
import type { ReactNode } from 'react';

import RawMaterialKardexExportController from '@/actions/App/Http/Controllers/Inventory/RawMaterialKardexExportController';
import { DetailTable } from '@/components/detail-table';
import type { DetailTableColumn } from '@/components/detail-table';
import { FormattedDate } from '@/components/formatted-date';
import { FormattedNumber } from '@/components/formatted-number';
import { KpiCard } from '@/components/kpi-card';
import Pagination from '@/components/pagination';
import { RecordLink } from '@/components/record-link';
import { Button } from '@/components/ui/button';
import { DateRangePicker } from '@/components/ui/date-range-picker';
import { formatKind } from '@/lib/formatters';
import { show as inventoryMovementShow } from '@/routes/inventory-movements';
import { show as shrinkWrapShow } from '@/routes/production/shrink-wraps';
import { show as productionOrderShow } from '@/routes/production-orders';
import { show as rawMaterialShow } from '@/routes/raw-materials';
import type { InventoryMovementType } from '@/types/enums';
import type { Paginated } from '@/types/ui';

/** `value` solo con `costs.view`. */
type KardexAmount = { quantity: string; value?: string };

type KardexRow = {
    id: number;
    date: string;
    type: InventoryMovementType;
    kind_label: string;
    document: string;
    detail: string | null;
    production_order_id: number | null;
    shrink_wrap_id: number | null;
    warehouse: string;
    lot_number: string | null;
    quantity: string;
    balance: string;
    /** Solo con `costs.view`, como los dos de abajo. */
    unit_cost?: string;
    value?: string;
    balance_value?: string;
};

export type RawMaterialKardexData = {
    from: string;
    to: string;
    /** De todo el rango, no de la página. */
    summary: Record<'opening' | 'entries' | 'exits' | 'closing', KardexAmount>;
    movements: Paginated<KardexRow>;
};

type Props = {
    kardex: RawMaterialKardexData;
    rawMaterialId: number;
    unitSymbol: string;
    can: {
        viewCosts: boolean;
        viewProductionOrders: boolean;
        viewShrinkWraps: boolean;
    };
};

/**
 * Pestaña «Kardex» de la ficha de una MP: sus movimientos del más viejo al más nuevo con el saldo después de cada uno.
 * Los saldos y los totales llegan calculados del servidor (`RawMaterialKardexService`).
 */
export function RawMaterialKardexPanel({
    kardex,
    rawMaterialId,
    unitSymbol,
    can,
}: Props) {
    const { summary, movements } = kardex;

    // Conserva los demás parámetros de la URL (la pestaña, `return_to`). Sin fechas, el servidor vuelve a los 3 meses.
    const changeRange = (from: string | undefined, to: string | undefined) => {
        router.get(
            rawMaterialShow.url(rawMaterialId, {
                mergeQuery: {
                    kardex_from: from,
                    kardex_to: to,
                    kardex_page: undefined,
                },
            }),
            {},
            { preserveState: true, preserveScroll: true, only: ['kardex'] },
        );
    };

    const quantity = (amount: KardexAmount) =>
        `${formatKind(amount.quantity, 'quantity')} ${unitSymbol}`;
    const value = (amount: KardexAmount) =>
        can.viewCosts ? formatKind(amount.value, 'cost') : undefined;

    const documentHref = (row: KardexRow): string | null => {
        if (row.production_order_id !== null) {
            return can.viewProductionOrders
                ? productionOrderShow(row.production_order_id).url
                : null;
        }

        if (row.shrink_wrap_id !== null) {
            return can.viewShrinkWraps
                ? shrinkWrapShow(row.shrink_wrap_id).url
                : null;
        }

        return inventoryMovementShow(row.id).url;
    };

    const costColumn = (
        key: string,
        header: string,
        cell: (row: KardexRow) => ReactNode,
    ): DetailTableColumn<KardexRow>[] =>
        can.viewCosts ? [{ key, header, cell, align: 'right' }] : [];

    const columns: DetailTableColumn<KardexRow>[] = [
        {
            key: 'date',
            header: 'Fecha',
            cell: (row) => <FormattedDate value={row.date} />,
            className: 'whitespace-nowrap',
        },
        { key: 'kind', header: 'Tipo', cell: (row) => row.kind_label },
        {
            key: 'document',
            header: 'Documento',
            cell: (row) => {
                const href = documentHref(row);

                return href ? (
                    <RecordLink href={href}>{row.document}</RecordLink>
                ) : (
                    row.document
                );
            },
            className: 'whitespace-nowrap',
        },
        { key: 'warehouse', header: 'Bodega', cell: (row) => row.warehouse },
        {
            key: 'lot',
            header: 'Lote',
            cell: (row) => row.lot_number,
            className: 'font-mono whitespace-nowrap',
        },
        {
            key: 'detail',
            header: 'Proveedor o motivo',
            cell: (row) => row.detail,
        },
        {
            key: 'entry',
            header: 'Entrada',
            cell: (row) =>
                row.type === 'entry' ? (
                    <span className="text-success-text">
                        +
                        <FormattedNumber value={row.quantity} kind="quantity" />
                    </span>
                ) : null,
            align: 'right',
        },
        {
            key: 'exit',
            header: 'Salida',
            cell: (row) =>
                row.type === 'exit' ? (
                    <span className="text-warning-text">
                        −
                        <FormattedNumber value={row.quantity} kind="quantity" />
                    </span>
                ) : null,
            align: 'right',
        },
        ...costColumn('unit_cost', 'Costo unitario', (row) => (
            <FormattedNumber value={row.unit_cost} kind="unitCost" />
        )),
        ...costColumn('value', 'Valor', (row) => (
            <FormattedNumber value={row.value} kind="cost" />
        )),
        {
            key: 'balance',
            header: 'Saldo',
            cell: (row) => (
                <FormattedNumber value={row.balance} kind="quantity" bold />
            ),
            align: 'right',
        },
        ...costColumn('balance_value', 'Valor del saldo', (row) => (
            <FormattedNumber value={row.balance_value} kind="cost" />
        )),
    ];

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <DateRangePicker
                    valueFrom={kardex.from}
                    valueTo={kardex.to}
                    label="Rango del Kardex"
                    onChange={changeRange}
                    className="w-full md:w-72"
                />
                {/* Las mismas fechas de la pantalla, con todas las filas del rango. */}
                <Button variant="outline" asChild>
                    <a
                        href={RawMaterialKardexExportController.url(
                            rawMaterialId,
                            {
                                query: {
                                    kardex_from: kardex.from,
                                    kardex_to: kardex.to,
                                },
                            },
                        )}
                    >
                        <FileSpreadsheet className="size-4" />
                        Excel
                    </a>
                </Button>
            </div>

            {/* Fuera de la tabla: en el celular, un total en la última columna no se vería (DESIGN.md §9). */}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <KpiCard
                    icon={CalendarClock}
                    label="Saldo inicial"
                    value={quantity(summary.opening)}
                    note={value(summary.opening)}
                />
                <KpiCard
                    icon={ArrowDownToLine}
                    label="Entradas"
                    value={quantity(summary.entries)}
                    note={value(summary.entries)}
                />
                <KpiCard
                    icon={ArrowUpFromLine}
                    label="Salidas"
                    value={quantity(summary.exits)}
                    note={value(summary.exits)}
                />
                <KpiCard
                    icon={CalendarCheck}
                    label="Saldo final"
                    value={quantity(summary.closing)}
                    note={value(summary.closing)}
                />
            </div>

            <DetailTable
                rows={movements.data}
                rowKey={(row) => row.id}
                caption="Movimientos de la materia prima con su saldo"
                columns={columns}
                empty="No hay movimientos en estas fechas. Amplía el rango para ver los anteriores."
            />

            <Pagination
                paginator={movements}
                noun={{ one: 'movimiento', other: 'movimientos' }}
            />
        </div>
    );
}
