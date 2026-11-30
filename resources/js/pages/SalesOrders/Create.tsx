import { Head, useForm } from '@inertiajs/react';

import { store as salesOrderStore } from '@/actions/App/Http/Controllers/SalesOrderController';
import { FormActions } from '@/components/form-actions';
import { FormField } from '@/components/form-field';
import { FormPage } from '@/components/form-page';
import { PageHeader } from '@/components/page-header';
import { PlantDateInput } from '@/components/plant-date-input';
import {
    SalesOrderItemsCard,
    toSalesOrderItemsPayload,
} from '@/components/sales-orders/sales-order-items-card';
import type {
    SalesOrderItemRow,
    SalesOrderProductOption,
} from '@/components/sales-orders/sales-order-items-card';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { SHIPPING_ADDRESS_MAX_LENGTH } from '@/lib/shipping-address';
import {
    create as salesOrdersCreate,
    index as salesOrdersIndex,
} from '@/routes/sales-orders';

type ClientOption = {
    id: number;
    business_name: string;
    nit: string | null;
    contact_name: string | null;
    phone: string | null;
    shipping_address: string | null;
};

type Props = {
    clients: ClientOption[];
    products: SalesOrderProductOption[];
    priorityOptions: { value: string; label: string }[];
};

export default function SalesOrdersCreate({
    clients,
    products,
    priorityOptions,
}: Props) {
    const { data, setData, post, processing, errors, clearErrors, transform } =
        useForm({
            client_id: '',
            client_business_name: '',
            client_nit: '',
            client_contact_name: '',
            client_phone: '',
            priority: 'medium',
            required_date: '',
            shipping_address: '',
            notes: '',
            items: [] as SalesOrderItemRow[],
        });

    // El cliente elegido: la nota de la dirección cambia si tiene una registrada o no (D-CLI3).
    const selectedClient = clients.find((c) => String(c.id) === data.client_id);

    const clientOptions = clients.map((c) => ({
        id: String(c.id),
        label: `${c.business_name}${c.contact_name ? ` — ${c.contact_name}` : ''}`,
    }));

    const handleSubmit = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        transform((formData) => ({
            ...formData,
            items: toSalesOrderItemsPayload(formData.items),
        }));
        post(salesOrderStore().url);
    };

    return (
        <>
            <Head title="Nuevo pedido" />

            <FormPage width="wide">
                <PageHeader title="Nuevo pedido" />

                <form noValidate onSubmit={handleSubmit} className="space-y-6">
                    <Card>
                        <CardHeader>
                            <CardTitle>Información general</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <FormField
                                    id="client_id"
                                    label="Cliente"
                                    required
                                    error={errors.client_id}
                                >
                                    <Combobox
                                        options={clientOptions}
                                        value={data.client_id}
                                        onChange={(value) => {
                                            const client = clients.find(
                                                (c) => String(c.id) === value,
                                            );

                                            if (client) {
                                                setData(
                                                    'client_id',
                                                    String(value),
                                                );
                                                setData(
                                                    'client_business_name',
                                                    client.business_name,
                                                );
                                                setData(
                                                    'client_nit',
                                                    client.nit ?? '',
                                                );
                                                setData(
                                                    'client_contact_name',
                                                    client.contact_name ?? '',
                                                );
                                                setData(
                                                    'client_phone',
                                                    client.phone ?? '',
                                                );
                                                setData(
                                                    'shipping_address',
                                                    client.shipping_address ??
                                                        '',
                                                );
                                            } else {
                                                setData(
                                                    'client_id',
                                                    String(value),
                                                );
                                            }
                                        }}
                                        placeholder="Seleccionar cliente..."
                                    />
                                </FormField>

                                <FormField
                                    id="required_date"
                                    label="Fecha requerida"
                                    required
                                    error={errors.required_date}
                                >
                                    <PlantDateInput
                                        notPast
                                        value={data.required_date}
                                        onChange={(value) =>
                                            setData('required_date', value)
                                        }
                                    />
                                </FormField>

                                <FormField
                                    id="priority"
                                    label="Prioridad"
                                    required
                                    error={errors.priority}
                                >
                                    {(control) => (
                                        <Select
                                            value={data.priority}
                                            onValueChange={(value) =>
                                                setData('priority', value)
                                            }
                                        >
                                            <SelectTrigger {...control}>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {priorityOptions.map(
                                                    (option) => (
                                                        <SelectItem
                                                            key={option.value}
                                                            value={option.value}
                                                        >
                                                            {option.label}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    )}
                                </FormField>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <FormField
                                    id="client_business_name"
                                    label="Razón social"
                                >
                                    <Input
                                        value={data.client_business_name}
                                        readOnly
                                        className="bg-muted/50"
                                    />
                                </FormField>
                                <FormField id="client_nit" label="NIT">
                                    <Input
                                        value={data.client_nit}
                                        readOnly
                                        className="bg-muted/50"
                                    />
                                </FormField>
                                <FormField
                                    id="client_contact_name"
                                    label="Contacto"
                                    error={errors.client_contact_name}
                                >
                                    <Input
                                        value={data.client_contact_name}
                                        onChange={(e) =>
                                            setData(
                                                'client_contact_name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Nombre del contacto para este pedido"
                                    />
                                </FormField>
                                <FormField
                                    id="client_phone"
                                    label="Teléfono"
                                    error={errors.client_phone}
                                >
                                    <Input
                                        value={data.client_phone}
                                        onChange={(e) =>
                                            setData(
                                                'client_phone',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Teléfono de contacto para este pedido"
                                    />
                                </FormField>
                            </div>

                            <FormField
                                id="shipping_address"
                                label="Dirección de entrega"
                                required
                                error={errors.shipping_address}
                                help={
                                    selectedClient
                                        ? selectedClient.shipping_address
                                            ? 'Dirección registrada del cliente. Cámbiala si este pedido va a otro lugar; la del cliente no se modifica.'
                                            : 'Este cliente no tiene dirección registrada: escribe a dónde va este pedido.'
                                        : undefined
                                }
                            >
                                <Textarea
                                    maxLength={SHIPPING_ADDRESS_MAX_LENGTH}
                                    value={data.shipping_address}
                                    onChange={(e) =>
                                        setData(
                                            'shipping_address',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Calle, número, barrio, ciudad"
                                />
                            </FormField>

                            <FormField
                                id="notes"
                                label="Notas"
                                error={errors.notes}
                            >
                                <Textarea
                                    value={data.notes}
                                    onChange={(e) =>
                                        setData('notes', e.target.value)
                                    }
                                    placeholder="Observaciones adicionales..."
                                />
                            </FormField>
                        </CardContent>
                    </Card>

                    <SalesOrderItemsCard
                        products={products}
                        items={data.items}
                        errors={errors}
                        onItemsChange={(items) => setData('items', items)}
                        clearErrors={clearErrors}
                    />

                    <FormActions
                        submitLabel="Guardar pedido"
                        processing={processing}
                        cancelHref={salesOrdersIndex().url}
                    />
                </form>
            </FormPage>
        </>
    );
}

SalesOrdersCreate.layout = {
    breadcrumbs: [
        { title: 'Pedidos', href: salesOrdersIndex() },
        { title: 'Nuevo pedido', href: salesOrdersCreate() },
    ],
};
