import { Head } from '@inertiajs/react';
import { Boxes, FileSpreadsheet, Wallet } from 'lucide-react';

import { DataListing } from '@/components/data-listing';
import type { DataListingColumn } from '@/components/data-listing';
import { DataTableFilters } from '@/components/data-table-filters';
import type { FilterField } from '@/components/data-table-filters';
import { formatSafeDate } from '@/components/formatted-date';
import { FormattedNumber } from '@/components/formatted-number';
import { KpiCard } from '@/components/kpi-card';
import { PageHeader } from '@/components/page-header';
import Pagination from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatKind } from '@/lib/formatters';
import { hasActiveFilters } from '@/lib/table-filters';
import {
    exportExcel as valuationExportExcel,
    index as valuationIndex,
} from '@/routes/raw-material-valuation';
import {
    index as rawMaterialsIndex,
    show as rawMaterialsShow,
} from '@/routes/raw-materials';
import type { Paginated } from '@/types/ui';

type ValuationRow = {
    id: number;
    code: string;
    family: string | null;
    category: string | null;
    unit_symbol: string | null;
    quantity: string;
    /** `null` con existencia 0: los lotes se compensaron en cantidad, pero no en valor. */
    unit_cost: string | null;
    value: string;
    /** En %, sobre todo el inventario a esa fecha, también con filtros; `null` si vale 0. */
    share: string | null;
};

type Props = {
    valuation: {
        date: string;
        /** De todas las MP filtradas, no de la página. */
        total: string;
        count: number;
        /** Qué parte de todo el inventario es `total`, en %. */
        share: string | null;
        rows: Paginated<ValuationRow>;
    };
    filters: { search?: string; family?: string; date?: string };
    familyOptions: { value: string; label: string }[];
    can: { viewKardex: boolean };
};

const columns: DataListingColumn<ValuationRow>[] = [
    {
        key: 'code',
        header: 'Código',
        cell: (item) => item.code,
        mobile: 'title',
        className: 'font-mono',
        cardClassName: 'font-mono',
    },
    {
        key: 'family',
        header: 'Familia',
        cell: (item) => item.family,
        mobile: 'meta',
    },
    {
        key: 'category',
        header: 'Categoría',
        cell: (item) => item.category,
        mobile: 'subtitle',
    },
    {
        key: 'quantity',
        header: 'Existencia',
        cell: (item) => (
            <>
                <FormattedNumber value={item.quantity} kind="quantity" />
                {item.unit_symbol && ` ${item.unit_symbol}`}
            </>
        ),
        mobile: 'meta',
        align: 'right',
        className: 'whitespace-nowrap',
    },
    {
        key: 'unit_cost',
        header: 'Costo unitario',
        cell: (item) =>
            item.unit_cost && (
                <FormattedNumber value={item.unit_cost} kind="unitCost" />
            ),
        mobile: 'meta',
        align: 'right',
    },
    {
        key: 'value',
        header: 'Valor',
        cell: (item) => <FormattedNumber value={item.value} kind="cost" bold />,
        mobile: 'primary',
        align: 'right',
    },
    {
        key: 'share',
        header: '% del total',
        cell: (item) =>
            item.share && <FormattedNumber value={item.share} kind="percent" />,
        mobile: 'meta',
        align: 'right',
    },
];

/**
 * Inventario valorizado de MP: cuánto había de cada una a una fecha y cuánto valía. Las cifras llegan calculadas del
 * servidor (`RawMaterialValuationService`).
 */
export default function RawMaterialsValuation({
    valuation,
    filters,
    familyOptions,
    can,
}: Props) {
    const {
        filters: filterState,
        setFilter,
        setFilterImmediate,
        clearFilters,
    } = useFilters({
        routeUrl: valuationIndex().url,
        initialFilters: filters,
    });

    const filterFields: FilterField[] = [
        {
            type: 'text',
            name: 'search',
            label: 'Buscar por código o categoría',
        },
        {
            type: 'select',
            name: 'family',
            label: 'Familia',
            options: familyOptions,
        },
        {
            type: 'date',
            name: 'date',
            label: 'A la fecha',
            placeholder: 'A hoy',
            min: '2000-01-01',
        },
    ];

    const date = formatSafeDate(valuation.date, 'short');
    // Con búsqueda o familia, las cifras ya no son las de todo el inventario.
    const isPartial = Boolean(filters.search || filters.family);

    return (
        <>
            <Head title="Inventario valorizado" />

            <div className="space-y-6 p-6">
                <PageHeader
                    title="Inventario valorizado"
                    description="Existencia y valor de cada materia prima, al costo real de cada lote. Contabilidad usa costo promedio: su total puede ser distinto."
                    actions={
                        // Los filtros con los que respondió el servidor: lo mismo que se ve, con todas las filas.
                        <Button variant="outline" asChild>
                            <a
                                href={
                                    valuationExportExcel({ query: filters }).url
                                }
                            >
                                <FileSpreadsheet className="size-4" />
                                Excel
                            </a>
                        </Button>
                    }
                />

                <DataTableFilters
                    fields={filterFields}
                    filters={filterState}
                    onFilter={setFilter}
                    onFilterImmediate={setFilterImmediate}
                    onClear={clearFilters}
                />

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <KpiCard
                        icon={Wallet}
                        label={
                            isPartial
                                ? 'Valor de lo filtrado'
                                : 'Valor del inventario'
                        }
                        value={formatKind(valuation.total, 'cost')}
                        note={
                            isPartial && valuation.share !== null
                                ? `${formatKind(valuation.share, 'percent')} del inventario, al ${date}.`
                                : `Al ${date}.`
                        }
                    />
                    <KpiCard
                        icon={Boxes}
                        label="Materias primas con existencia"
                        value={formatKind(valuation.count, 'units')}
                        note={
                            isPartial
                                ? `Con estos filtros, al ${date}.`
                                : `Al ${date}.`
                        }
                    />
                </div>

                <DataListing
                    rows={valuation.rows.data}
                    rowKey={(item) => item.id}
                    // Abre el Kardex terminado en la misma fecha: su saldo final es el de esta fila.
                    rowHref={(item) =>
                        rawMaterialsShow(
                            { raw_material: item.id },
                            can.viewKardex
                                ? {
                                      query: {
                                          batches: 'kardex',
                                          kardex_to: valuation.date,
                                      },
                                  }
                                : undefined,
                        ).url
                    }
                    rowLabel={(item) => item.code}
                    columns={columns}
                    empty="No hay materias primas con existencia."
                    hasFilters={hasActiveFilters(filters)}
                    onClearFilters={clearFilters}
                />

                <Pagination
                    paginator={valuation.rows}
                    noun={{ one: 'materia prima', other: 'materias primas' }}
                />
            </div>
        </>
    );
}

RawMaterialsValuation.layout = {
    breadcrumbs: [
        { title: 'Materias primas', href: rawMaterialsIndex() },
        { title: 'Inventario valorizado', href: valuationIndex() },
    ],
};
