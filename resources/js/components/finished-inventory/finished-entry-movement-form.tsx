import { router, useForm, usePage } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';

import { FormActions } from '@/components/form-actions';
import { SheetBody, SheetFooter } from '@/components/ui/sheet';
import { idPayload } from '@/lib/numeric-input';
import { store as storeFinishedMovement } from '@/routes/finished-inventory-movements';
import type { FinishedInventoryMovementReason } from '@/types/enums';
import type {
    FinishedBatchOption,
    FinishedEntryVariantOption,
    FinishedReasonOption,
    FinishedWarehouseOption,
} from '@/types/finished-inventory';
import { FinishedMovementFormFields } from './finished-movement-form-fields';
import type { FinishedMovementFormData } from './finished-movement-form-fields';

type Props = {
    /** Presentaciones con algún lote (`entryVariants`): el lote de una entrada puede estar agotado. */
    variantChoices: FinishedEntryVariantOption[];
    /** Lotes de la presentación elegida (`entryBatches`), pedidos al servidor al elegirla (D4). */
    batches: FinishedBatchOption[];
    warehouses: FinishedWarehouseOption[];
    /** Las razones que acepta el servidor para este tipo (`entryReasonOptions`/`exitReasonOptions`). */
    reasons: FinishedReasonOption[];
    defaultWarehouseId?: number | null;
    onSuccess?: () => void;
    onCancel: () => void;
};

export function FinishedEntryMovementForm({
    variantChoices,
    batches,
    warehouses,
    reasons,
    defaultWarehouseId,
    onSuccess,
    onCancel,
}: Props) {
    const { plantToday } = usePage().props;
    const form = useForm<FinishedMovementFormData>({
        finished_product_batch_id: '',
        warehouse_id: defaultWarehouseId ? String(defaultWarehouseId) : '',
        type: 'entry' as const,
        reason: 'adjustment' as FinishedInventoryMovementReason,
        quantity: '',
        movement_date: plantToday,
        notes: '',
    });

    const [batchesLoading, setBatchesLoading] = useState(false);
    const [batchesLoadFailed, setBatchesLoadFailed] = useState(false);
    // `router.reload` va en paralelo y no cancela la anterior: sin esto, la respuesta de una presentación elegida antes
    // podría llegar de última y dejar sin lotes la que está elegida.
    const cancelToken = useRef<{ cancel: VoidFunction } | null>(null);
    const latestRequest = useRef(0);
    const requestedVariantId = useRef<number | null>(null);

    // Recarga parcial: solo `entryBatches`, sin tocar la URL del historial (los filtros siguen igual).
    const loadBatches = useCallback((variantId: number | null) => {
        cancelToken.current?.cancel();
        cancelToken.current = null;
        requestedVariantId.current = variantId;
        setBatchesLoadFailed(false);

        if (variantId === null) {
            setBatchesLoading(false);

            return;
        }

        const request = ++latestRequest.current;
        const isLatest = () => request === latestRequest.current;
        const failed = () => {
            if (isLatest()) {
                setBatchesLoadFailed(true);
            }

            return false;
        };

        setBatchesLoading(true);
        router.reload({
            only: ['entryBatches'],
            data: { entry_variant_id: variantId },
            preserveUrl: true,
            onCancelToken: (token) => {
                cancelToken.current = token;
            },
            onFinish: () => {
                if (isLatest()) {
                    setBatchesLoading(false);
                }
            },
            onNetworkError: failed,
            onHttpException: failed,
        });
    }, []);

    const retryBatches = () => loadBatches(requestedVariantId.current);

    useEffect(() => () => cancelToken.current?.cancel(), []);

    const submit = (event: SubmitEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            finished_product_batch_id: idPayload(
                data.finished_product_batch_id,
            ),
            warehouse_id: idPayload(data.warehouse_id),
        }));

        form.post(storeFinishedMovement.url(), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onSuccess?.();
            },
        });
    };

    return (
        <form
            noValidate
            onSubmit={submit}
            className="flex min-h-0 flex-1 flex-col"
        >
            <SheetBody>
                <FinishedMovementFormFields
                    form={form}
                    batches={batches}
                    warehouses={warehouses}
                    reasons={reasons}
                    variantChoices={variantChoices}
                    onVariantChange={loadBatches}
                    batchesLoading={batchesLoading}
                    onRetryBatches={
                        batchesLoadFailed ? retryBatches : undefined
                    }
                />
            </SheetBody>

            <SheetFooter>
                <FormActions
                    submitLabel="Registrar entrada"
                    processing={form.processing}
                    onCancel={onCancel}
                />
            </SheetFooter>
        </form>
    );
}
