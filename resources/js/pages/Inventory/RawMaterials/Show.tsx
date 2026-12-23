import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import RawMaterialController from '@/actions/App/Http/Controllers/Inventory/RawMaterialController';
import { ActiveBadge } from '@/components/active-badge';
import { DetailItem, DetailList } from '@/components/detail-list';
import { DetailTable } from '@/components/detail-table';
import type { DetailTableColumn } from '@/components/detail-table';
import { EmptyCell } from '@/components/empty-cell';
import { FormattedDate } from '@/components/formatted-date';
import { FormattedNumber } from '@/components/formatted-number';
import { PageHeader } from '@/components/page-header';
import Pagination from '@/components/pagination';
import {
    RawMaterialConsumptionPanel,
    RawMaterialPricesPanel,
} from '@/components/raw-materials/raw-material-analysis';
import type { RawMaterialAnalysisData } from '@/components/raw-materials/raw-material-analysis';
import { RawMaterialKardexPanel } from '@/components/raw-materials/raw-material-kardex';
import type { RawMaterialKardexData } from '@/components/raw-materials/raw-material-kardex';
import { SectionTabsList, SectionTabsTrigger } from '@/components/section-tabs';
import { ToneBadge } from '@/components/tone-badge';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent } from '@/components/ui/tabs';
import { useUrlTab } from '@/hooks/use-url-tab';
import { formatKind } from '@/lib/formatters';
import { breadcrumbHref } from '@/lib/navigation';
import { DeleteRawMaterialDialog } from '@/pages/Inventory/RawMaterials/DeleteRawMaterialDialog';
import type { Paginated } from '@/types/ui';

// Los lotes, sus precios, el consumo y el Kardex de la MP en una sola barra de pestañas; la elegida queda en la URL.
const BATCHES_TABS = [
    'active',
    'exhausted',
    'prices',
    'consumption',
    'kardex',
] as const;
const BATCHES_CLEAR_PARAMS = ['batches_page', 'kardex_page'] as const;
const BATCHES_RELOAD_ONLY = [
    'batchesTab',
    'activeBatches',
    'exhaustedBatches',
    'activeBatchCount',
    'exhaustedBatchCount',
    'totalAvailableQuantity',
    'hasAvailableStock',
    'kardex',
];

type BatchesTab = (typeof BATCHES_TABS)[number];

type BatchSummary = {
    id: number;
    lot_number: string | null;
    supplier: string | null;
    initial_quantity: string;
    unit_price?: string;
    entry_date: string;
    expiry_date: string | null;
};

type ActiveBatch = BatchSummary & {
    remaining_quantity: string;
    consumes_first: boolean;
};

type Props = {
    returnTo?: string | null;
    rawMaterial: {
        id: number;
        code: string;
        current_price?: string | null;
        previous_price?: string | null;
        minimum_stock: string;
        alert_days_before_expiry: number;
        tracks_inventory: boolean;
        is_controlled_substance: boolean;
        is_active: boolean;
        unit_of_measure: { id: number; name: string; symbol: string } | null;
        category: {
            id: number;
            name: string;
            family_name: string | null;
            type_label: string;
        } | null;
    };
    batchesTab: BatchesTab;
    activeBatches: ActiveBatch[];
    exhaustedBatches: Paginated<BatchSummary> | null;
    activeBatchCount: number;
    exhaustedBatchCount: number;
    totalAvailableQuantity: string;
    can: {
        update: boolean;
        delete: boolean;
        reactivate: boolean;
        deletePermanently: boolean;
        viewCosts: boolean;
        viewProductionOrders: boolean;
        viewShrinkWraps: boolean;
        viewKardex: boolean;
    };
    hasAvailableStock: boolean;
    hasActivity: boolean;
    analysis: RawMaterialAnalysisData;
    /** Solo con su pestaña abierta y permiso para ver movimientos. */
    kardex: RawMaterialKardexData | null;
};

/** Mientras llegan los datos de una pestaña que solo se consulta al abrirla. */
function TabLoading() {
    return (
        <div
            aria-busy="true"
            className="space-y-2 rounded-lg border border-border p-4"
        >
            <Skeleton className="h-4 w-1/3" />
            <Skeleton className="h-4 w-full" />
            <Skeleton className="h-4 w-5/6" />
        </div>
    );
}

/**
 * Raw materials show page displaying detail, batch inventory tabs, and deletion/reactivation controls.
 */
export default function RawMaterialsShow({
    rawMaterial,
    batchesTab,
    activeBatches,
    exhaustedBatches,
    activeBatchCount,
    exhaustedBatchCount,
    totalAvailableQuantity,
    can,
    hasAvailableStock,
    hasActivity,
    analysis,
    kardex,
}: Props) {
    // El servidor decide si «eliminar» borra o desactiva (permiso de borrado y sin historial).
    const deactivates = !can.deletePermanently;

    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleteProcessing, setDeleteProcessing] = useState(false);

    const {
        tab: activeTab,
        setTab: setActiveTab,
        isLoading: batchesLoading,
    } = useUrlTab({
        param: 'batches',
        tabs: BATCHES_TABS,
        defaultTab: 'active',
        value: batchesTab,
        clearParams: BATCHES_CLEAR_PARAMS,
        reloadOnly: BATCHES_RELOAD_ONLY,
    });

    const handleDeleteConfirm = () => {
        setDeleteProcessing(true);
        router.delete(RawMaterialController.destroy.url(rawMaterial.id), {
            preserveScroll: true,
            onFinish: () => {
                setDeleteProcessing(false);
                setDeleteOpen(false);
            },
        });
    };

    const handleReactivate = () => {
        router.patch(RawMaterialController.reactivate.url(rawMaterial.id));
    };

    // Columnas iguales en las dos tablas de lotes; cada tabla agrega su Lote y la de existencia, Disponible.
    const sharedBatchColumns: DetailTableColumn<BatchSummary>[] = [
        {
            key: 'supplier',
            header: 'Proveedor',
            cell: (batch) => batch.supplier,
        },
        {
            key: 'entry',
            header: 'Entrada',
            cell: (batch) => <FormattedDate value={batch.entry_date} />,
            className: 'whitespace-nowrap',
        },
        {
            key: 'expiry',
            header: 'Vence',
            cell: (batch) =>
                batch.expiry_date ? (
                    <FormattedDate value={batch.expiry_date} />
                ) : null,
            className: 'whitespace-nowrap',
        },
        ...(can.viewCosts
            ? [
                  {
                      key: 'price',
                      header: 'Precio unitario',
                      cell: (batch: BatchSummary) => (
                          <FormattedNumber
                              value={batch.unit_price}
                              kind="unitCost"
                          />
                      ),
                      align: 'right' as const,
                  },
              ]
            : []),
        {
            key: 'initial',
            header: 'Cantidad inicial',
            cell: (batch) => (
                <FormattedNumber
                    value={batch.initial_quantity}
                    kind="quantity"
                />
            ),
            align: 'right',
        },
    ];

    const activeBatchColumns: DetailTableColumn<ActiveBatch>[] = [
        {
            key: 'lot',
            header: 'Lote',
            cell: (batch) => {
                if (!batch.lot_number && !batch.consumes_first) {
                    return null;
                }

                return (
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono">
                            {batch.lot_number ?? <EmptyCell />}
                        </span>
                        {batch.consumes_first && (
                            <ToneBadge tone="info">
                                Se consume primero
                            </ToneBadge>
                        )}
                    </div>
                );
            },
        },
        ...sharedBatchColumns,
        {
            key: 'remaining',
            header: 'Disponible',
            cell: (batch) => (
                <FormattedNumber
                    value={batch.remaining_quantity}
                    kind="quantity"
                    bold
                    colorize
                />
            ),
            align: 'right',
        },
    ];

    const exhaustedBatchColumns: DetailTableColumn<BatchSummary>[] = [
        {
            key: 'lot',
            header: 'Lote',
            cell: (batch) => batch.lot_number,
            className: 'font-mono',
        },
        ...sharedBatchColumns,
    ];

    const hasAnyBatch = activeBatchCount > 0 || exhaustedBatchCount > 0;
    const showBatchesTabs = rawMaterial.tracks_inventory || hasAnyBatch;
    const showKardexTab = showBatchesTabs && can.viewKardex;
    const unitSymbol = rawMaterial.unit_of_measure?.symbol ?? '';
    // Una pestaña que este usuario o esta MP no tienen (precios sin costos, Kardex sin permiso, lotes de una MP sin inventario ni lotes)
    // cae en la primera que sí tiene.
    const currentTab =
        (activeTab === 'prices' && !analysis.prices) ||
        (activeTab === 'kardex' && !showKardexTab) ||
        (!showBatchesTabs &&
            (activeTab === 'active' || activeTab === 'exhausted'))
            ? showBatchesTabs
                ? 'active'
                : 'consumption'
            : activeTab;
    const loadingExhausted =
        batchesLoading && activeTab === 'exhausted' && !exhaustedBatches;

    return (
        <>
            <Head title={rawMaterial.code} />

            <div className="space-y-6 p-6">
                <PageHeader
                    title={rawMaterial.code}
                    badge={
                        <ActiveBadge
                            isActive={rawMaterial.is_active}
                            feminine
                        />
                    }
                    description="Detalle de materia prima y lotes asociados."
                    actions={
                        <>
                            {can.update && (
                                <Button asChild>
                                    <Link
                                        href={RawMaterialController.edit.url(
                                            rawMaterial.id,
                                        )}
                                    >
                                        Editar
                                    </Link>
                                </Button>
                            )}

                            {can.delete && !hasAvailableStock && (
                                <Button
                                    variant={
                                        deactivates ? 'warning' : 'destructive'
                                    }
                                    onClick={() => setDeleteOpen(true)}
                                >
                                    {deactivates ? 'Desactivar' : 'Eliminar'}
                                </Button>
                            )}

                            {can.delete && hasAvailableStock && (
                                <Button variant="outline" disabled>
                                    Desactivar (Con stock en bodega)
                                </Button>
                            )}

                            {can.reactivate && (
                                <Button
                                    variant="outline"
                                    onClick={handleReactivate}
                                >
                                    Reactivar
                                </Button>
                            )}
                        </>
                    }
                />

                {/* Información general */}
                <Card>
                    <CardContent>
                        <DetailList columns={2}>
                            <DetailItem
                                label="Código interno"
                                value={rawMaterial.code}
                                valueClassName="font-mono"
                            />

                            <DetailItem
                                label="Familia"
                                value={rawMaterial.category?.family_name}
                            />

                            <DetailItem
                                label="Categoría"
                                value={rawMaterial.category?.name}
                            />

                            <DetailItem
                                label="Tipo de insumo"
                                value={rawMaterial.category?.type_label}
                            />

                            <DetailItem
                                label="Controla inventario"
                                value={
                                    rawMaterial.tracks_inventory
                                        ? 'Sí'
                                        : 'No (consumo sin descontar saldo, a precio fijado a mano)'
                                }
                            />

                            <DetailItem
                                label="Sustancia controlada (SICOQ)"
                                value={
                                    rawMaterial.is_controlled_substance
                                        ? 'Sí'
                                        : 'No'
                                }
                            />

                            <DetailItem
                                label="Unidad"
                                value={
                                    rawMaterial.unit_of_measure &&
                                    `${rawMaterial.unit_of_measure.name} (${rawMaterial.unit_of_measure.symbol})`
                                }
                            />

                            {can.viewCosts && (
                                <>
                                    <DetailItem
                                        label="Precio actual"
                                        value={
                                            <FormattedNumber
                                                value={
                                                    rawMaterial.current_price
                                                }
                                                kind="unitCost"
                                                emptyValue="Sin precio de referencia"
                                            />
                                        }
                                    />

                                    <DetailItem
                                        label="Precio anterior"
                                        value={
                                            <FormattedNumber
                                                value={
                                                    rawMaterial.previous_price
                                                }
                                                kind="unitCost"
                                            />
                                        }
                                    />
                                </>
                            )}

                            <DetailItem
                                label="Stock mínimo"
                                value={
                                    <FormattedNumber
                                        value={rawMaterial.minimum_stock}
                                        kind="quantity"
                                    />
                                }
                            />

                            <DetailItem
                                label="Alerta por vencimiento"
                                value={`${rawMaterial.alert_days_before_expiry} días`}
                            />

                            <DetailItem
                                label="Total disponible (lotes)"
                                value={
                                    <FormattedNumber
                                        value={totalAvailableQuantity}
                                        kind="quantity"
                                    />
                                }
                            />
                        </DetailList>
                    </CardContent>
                </Card>

                {/* Lotes, sus precios y el consumo: el total disponible ya está en la ficha de arriba. */}
                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Lotes y consumo</h2>

                    {!rawMaterial.tracks_inventory && (
                        <Alert>
                            <AlertDescription>
                                {hasAnyBatch
                                    ? 'Esta MP ya no controla inventario: estos lotes son de cuando sí lo controlaba.'
                                    : 'Esta MP no controla inventario: no tiene lotes.'}
                            </AlertDescription>
                        </Alert>
                    )}

                    <Tabs
                        value={currentTab}
                        onValueChange={setActiveTab}
                        className="space-y-4"
                    >
                        <SectionTabsList>
                            {showBatchesTabs && (
                                <>
                                    <SectionTabsTrigger value="active">
                                        Con existencia (
                                        {formatKind(activeBatchCount, 'units')})
                                    </SectionTabsTrigger>
                                    <SectionTabsTrigger value="exhausted">
                                        Historial (
                                        {formatKind(
                                            exhaustedBatchCount,
                                            'units',
                                        )}
                                        )
                                    </SectionTabsTrigger>
                                </>
                            )}
                            {analysis.prices && (
                                <SectionTabsTrigger value="prices">
                                    Precios
                                </SectionTabsTrigger>
                            )}
                            <SectionTabsTrigger value="consumption">
                                Consumo
                            </SectionTabsTrigger>
                            {showKardexTab && (
                                <SectionTabsTrigger value="kardex">
                                    Kardex
                                </SectionTabsTrigger>
                            )}
                        </SectionTabsList>

                        <TabsContent value="active">
                            <DetailTable
                                rows={activeBatches}
                                rowKey={(batch) => batch.id}
                                caption="Lotes con existencia"
                                columns={activeBatchColumns}
                                empty="No hay lotes con existencia."
                            />
                        </TabsContent>

                        <TabsContent value="exhausted" className="space-y-4">
                            {loadingExhausted ? (
                                <TabLoading />
                            ) : (
                                <>
                                    <DetailTable
                                        rows={exhaustedBatches?.data ?? []}
                                        rowKey={(batch) => batch.id}
                                        caption="Historial de lotes agotados"
                                        columns={exhaustedBatchColumns}
                                        empty="No hay lotes agotados."
                                    />

                                    {exhaustedBatches && (
                                        <Pagination
                                            paginator={exhaustedBatches}
                                            noun={{
                                                one: 'lote',
                                                other: 'lotes',
                                            }}
                                        />
                                    )}
                                </>
                            )}
                        </TabsContent>

                        {analysis.prices && (
                            <TabsContent value="prices">
                                <RawMaterialPricesPanel
                                    prices={analysis.prices}
                                    unitSymbol={unitSymbol}
                                    currentPrice={rawMaterial.current_price}
                                />
                            </TabsContent>
                        )}

                        <TabsContent value="consumption">
                            <RawMaterialConsumptionPanel
                                consumption={analysis.consumption}
                                unitSymbol={unitSymbol}
                                tracksInventory={rawMaterial.tracks_inventory}
                                canViewProductionOrders={
                                    can.viewProductionOrders
                                }
                            />
                        </TabsContent>

                        {showKardexTab && (
                            <TabsContent value="kardex">
                                {kardex ? (
                                    <RawMaterialKardexPanel
                                        kardex={kardex}
                                        rawMaterialId={rawMaterial.id}
                                        unitSymbol={unitSymbol}
                                        can={can}
                                    />
                                ) : (
                                    <TabLoading />
                                )}
                            </TabsContent>
                        )}
                    </Tabs>
                </section>
            </div>

            <DeleteRawMaterialDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                rawMaterial={rawMaterial}
                hasActivity={hasActivity}
                deletesPermanently={can.deletePermanently}
                processing={deleteProcessing}
                onConfirm={handleDeleteConfirm}
            />
        </>
    );
}

// Las migas son la única forma de volver al listado (DESIGN.md §10); el listado conserva sus filtros con `returnTo`.
RawMaterialsShow.layout = (props: Props) => ({
    breadcrumbs: [
        {
            title: 'Materias primas',
            href: breadcrumbHref(
                props.returnTo,
                RawMaterialController.index.url(),
            ),
        },
        {
            title: props.rawMaterial.code,
            href: RawMaterialController.show.url(props.rawMaterial.id),
        },
    ],
});
