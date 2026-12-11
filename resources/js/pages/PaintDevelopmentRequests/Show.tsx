import { Head, Link, router, useForm } from '@inertiajs/react';
import { CheckCircle2, Clock, FileText, XCircle } from 'lucide-react';
import { useState } from 'react';

import { DetailItem, DetailList } from '@/components/detail-list';
import { FormField } from '@/components/form-field';
import { FormattedDate } from '@/components/formatted-date';
import { FormattedNumber } from '@/components/formatted-number';
import { PageHeader } from '@/components/page-header';
import { payloadFieldApplies } from '@/components/paint-development-requests/conditional-fields';
import { isNumericPayloadValue } from '@/components/paint-development-requests/numeric-payload';
import type {
    PaintDevOption,
    PaintDevOptionLists,
    PaintDevPayloadKey,
} from '@/components/paint-development-requests/types';
import { StatusBadge } from '@/components/status-badge';

import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import {
    edit as requestsEdit,
    index as requestsIndex,
    show as requestsShow,
    submit as requestsSubmit,
    updateStatus as requestsUpdateStatus,
    exportPdf as requestsExportPdf,
} from '@/routes/paint-development-requests';
import type { PaintDevelopmentRequestStatus } from '@/types/enums';

type Payload = Record<string, unknown>;

type Props = {
    request: {
        id: number;
        request_number: number;
        client_name: string | null;
        project_name: string;
        responsible: string;
        city: string;
        sample_due_date: string | null;
        current_product: string | null;
        context_payload: Payload;
        performance_payload: Payload;
        application_payload: Payload;
        specifications_payload: Payload;
        schema_version: number;
        status: PaintDevelopmentRequestStatus;
        status_label: string;
        review_notes: string | null;
        reviewed_at: string | null;
        reviewer: { name: string } | null;
        created_at: string;
        creator: { name: string; email: string } | null;
    };
    can: {
        update: boolean;
        exportPdf: boolean;
        updateStatus: boolean;
        submit: boolean;
    };
    nextStatusOptions: { value: string; label: string }[];
    /** Las opciones cerradas del cuestionario: el JSON guarda el código y aquí se lee la etiqueta. */
    options: PaintDevOptionLists;
};

// La etiqueta de cada código en los campos con opciones; un valor fuera de la lista se muestra tal cual.
function formatPayloadValue(
    value: unknown,
    options: PaintDevOption[] | undefined,
): string {
    const label = (item: unknown): string =>
        options?.find((option) => option.value === item)?.label ?? String(item);

    if (Array.isArray(value)) {
        return value.map(label).join(', ');
    }

    if (value === null || value === undefined) {
        return '';
    }

    return label(value);
}

// Una sección de respuestas, a todo el ancho y en dos columnas.
function PayloadSection({
    title,
    payloadKey,
    payload,
    options,
}: {
    title: string;
    payloadKey: PaintDevPayloadKey;
    payload: Payload;
    options: Record<string, PaintDevOption[]>;
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
            </CardHeader>
            <CardContent>
                <DetailList columns={2}>
                    {Object.entries(payload)
                        .filter(([key]) => payloadFieldApplies(key, payload))
                        .map(([key, value]) => (
                            <DetailItem
                                key={key}
                                label={key
                                    .replace(/_/g, ' ')
                                    .replace(/^\w/, (c) => c.toUpperCase())}
                                value={
                                    isNumericPayloadValue(
                                        payloadKey,
                                        key,
                                        value,
                                    ) ? (
                                        <FormattedNumber
                                            value={value}
                                            kind="quantity"
                                        />
                                    ) : (
                                        formatPayloadValue(
                                            value,
                                            // Solo las listas propias: una clave como «toString» no es una lista.
                                            Object.hasOwn(options, key)
                                                ? options[key]
                                                : undefined,
                                        )
                                    )
                                }
                                valueClassName="whitespace-pre-wrap"
                            />
                        ))}
                </DetailList>
            </CardContent>
        </Card>
    );
}

export default function PaintDevelopmentRequestShow({
    request,
    can,
    nextStatusOptions,
    options,
}: Props) {
    const [statusDialogOpen, setStatusDialogOpen] = useState(false);
    // Con `useForm`, un 422 del servidor (transición que ya no aplica, notas muy largas) se muestra bajo su campo.
    const statusForm = useForm({ status: '', review_notes: '' });
    const [submitDialogOpen, setSubmitDialogOpen] = useState(false);
    // El servidor puede rechazar el envío (por ejemplo, la fecha de muestra ya pasó: D-PDR2).
    const [submitError, setSubmitError] = useState<string | null>(null);

    const handleStatusSubmit = () => {
        statusForm.patch(requestsUpdateStatus(request.id).url, {
            onSuccess: () => setStatusDialogOpen(false),
        });
    };

    const statusIcon =
        request.status === 'approved' ? (
            <CheckCircle2 className="h-5 w-5 text-success-text" />
        ) : request.status === 'rejected' ? (
            <XCircle className="h-5 w-5 text-destructive-text" />
        ) : (
            <Clock className="h-5 w-5 text-info-text" />
        );

    return (
        <>
            <Head title={`Solicitud ${request.request_number}`} />

            <div className="space-y-6 p-6">
                <PageHeader
                    title={`Solicitud ${request.request_number}`}
                    badge={
                        <div className="flex items-center gap-2">
                            {statusIcon}
                            <StatusBadge
                                enum="PaintDevelopmentRequestStatus"
                                value={request.status}
                            />
                        </div>
                    }
                    actions={
                        <>
                            {can.submit && (
                                <Button
                                    variant="default"
                                    onClick={() => setSubmitDialogOpen(true)}
                                >
                                    Enviar
                                </Button>
                            )}
                            {can.update && (
                                <Button variant="outline" asChild>
                                    <Link href={requestsEdit(request.id).url}>
                                        Editar
                                    </Link>
                                </Button>
                            )}
                            {can.exportPdf && (
                                <Button variant="outline" asChild>
                                    <a
                                        href={requestsExportPdf(request.id).url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        <FileText className="size-4" />
                                        Ver PDF
                                    </a>
                                </Button>
                            )}
                            {can.updateStatus &&
                                nextStatusOptions.length > 0 && (
                                    <Button
                                        variant="secondary"
                                        onClick={() => {
                                            statusForm.clearErrors();
                                            statusForm.setData({
                                                status: '',
                                                review_notes:
                                                    request.review_notes ?? '',
                                            });
                                            setStatusDialogOpen(true);
                                        }}
                                    >
                                        Cambiar estado
                                    </Button>
                                )}
                        </>
                    }
                />

                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>Identificación</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <DetailList columns={1}>
                                <DetailItem
                                    label="Proyecto"
                                    value={request.project_name}
                                />
                                <DetailItem
                                    label="Cliente"
                                    value={request.client_name}
                                />
                                <DetailItem
                                    label="Responsable"
                                    value={request.responsible}
                                />
                                <DetailItem
                                    label="Ciudad"
                                    value={request.city}
                                />
                                <DetailItem
                                    label="Fecha muestra"
                                    value={
                                        <FormattedDate
                                            value={request.sample_due_date}
                                            format="short"
                                        />
                                    }
                                />
                                <DetailItem
                                    label="Producto actual"
                                    value={request.current_product}
                                />
                            </DetailList>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Auditoría</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <DetailList columns={1}>
                                <DetailItem
                                    label="Creado por"
                                    value={request.creator?.name}
                                />
                                <DetailItem
                                    label="Fecha creación"
                                    value={
                                        <FormattedDate
                                            value={request.created_at}
                                            format="datetime"
                                        />
                                    }
                                />
                                {request.reviewer && (
                                    <>
                                        <DetailItem
                                            label="Revisado por"
                                            value={request.reviewer.name}
                                        />
                                        <DetailItem
                                            label="Fecha revisión"
                                            value={
                                                <FormattedDate
                                                    value={request.reviewed_at}
                                                    format="datetime"
                                                />
                                            }
                                        />
                                    </>
                                )}
                                {request.review_notes && (
                                    <DetailItem
                                        label="Notas de revisión"
                                        value={request.review_notes}
                                        valueClassName="whitespace-pre-wrap"
                                    />
                                )}
                            </DetailList>
                        </CardContent>
                    </Card>
                </div>

                <PayloadSection
                    title="1. Contexto — Proyecto, sustrato y exposición"
                    payloadKey="context_payload"
                    payload={request.context_payload}
                    options={options.context_payload}
                />

                <PayloadSection
                    title="2. Desempeño — Función, resistencia y acabado"
                    payloadKey="performance_payload"
                    payload={request.performance_payload}
                    options={options.performance_payload}
                />

                <PayloadSection
                    title="3. Aplicación — Método, espesores y tecnología"
                    payloadKey="application_payload"
                    payload={request.application_payload}
                    options={options.application_payload}
                />

                <PayloadSection
                    title="4. Especificaciones — Control, suministro y aprobación"
                    payloadKey="specifications_payload"
                    payload={request.specifications_payload}
                    options={options.specifications_payload}
                />
            </div>

            <Dialog open={statusDialogOpen} onOpenChange={setStatusDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cambiar estado</DialogTitle>
                        <DialogDescription>
                            Selecciona el nuevo estado para esta solicitud.
                        </DialogDescription>
                    </DialogHeader>
                    {/* `Select` de la app, no el nativo: al abrir, el foco va al primer campo y en el iPhone un
                        `<select>` nativo enfocado despliega su lista antes de leer la ventana. */}
                    <DialogBody className="space-y-4">
                        <FormField
                            id="status"
                            label="Nuevo estado"
                            required
                            error={statusForm.errors.status}
                        >
                            {(control) => (
                                <Select
                                    value={statusForm.data.status}
                                    onValueChange={(value) =>
                                        statusForm.setData('status', value)
                                    }
                                >
                                    <SelectTrigger {...control}>
                                        <SelectValue placeholder="Selecciona un estado" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {nextStatusOptions.map((opt) => (
                                            <SelectItem
                                                key={opt.value}
                                                value={opt.value}
                                            >
                                                {opt.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </FormField>
                        <FormField
                            id="review_notes"
                            label="Notas de revisión"
                            error={statusForm.errors.review_notes}
                        >
                            <Textarea
                                value={statusForm.data.review_notes}
                                onChange={(e) =>
                                    statusForm.setData(
                                        'review_notes',
                                        e.target.value,
                                    )
                                }
                                placeholder="Observaciones sobre la decisión..."
                            />
                        </FormField>
                    </DialogBody>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setStatusDialogOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={handleStatusSubmit}
                            disabled={
                                !statusForm.data.status || statusForm.processing
                            }
                        >
                            Guardar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Confirm submit dialog */}
            <Dialog
                open={submitDialogOpen}
                onOpenChange={(open) => {
                    setSubmitDialogOpen(open);
                    setSubmitError(null);
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Enviar solicitud</DialogTitle>
                        <DialogDescription>
                            ¿Enviar esta solicitud para revisión? No podrás
                            editarla después.
                        </DialogDescription>
                    </DialogHeader>
                    {submitError && (
                        <p className="text-sm text-destructive">
                            {submitError}
                        </p>
                    )}
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setSubmitDialogOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={() => {
                                router.patch(
                                    requestsSubmit(request.id).url,
                                    {},
                                    {
                                        onSuccess: () =>
                                            setSubmitDialogOpen(false),
                                        onError: (errors) =>
                                            setSubmitError(
                                                Object.values(errors)[0] ??
                                                    null,
                                            ),
                                    },
                                );
                            }}
                        >
                            Enviar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

// Las migas son la única forma de volver al listado (DESIGN.md §10).
PaintDevelopmentRequestShow.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Desarrollo de pinturas', href: requestsIndex() },
        {
            title: `Solicitud ${props.request.request_number}`,
            href: requestsShow(props.request.id),
        },
    ],
});
