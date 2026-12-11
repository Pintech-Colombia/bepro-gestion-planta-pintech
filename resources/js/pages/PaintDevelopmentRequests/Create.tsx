import { Head } from '@inertiajs/react';

import PaintDevelopmentRequestForm from '@/components/paint-development-requests/PaintDevelopmentRequestForm';
import type { PaintDevOptionLists } from '@/components/paint-development-requests/types';
import {
    create as requestsCreate,
    index as requestsIndex,
    store as requestsStore,
} from '@/routes/paint-development-requests';

export default function PaintDevelopmentRequestCreate({
    canSubmit,
    options,
}: {
    canSubmit: boolean;
    options: PaintDevOptionLists;
}) {
    return (
        <>
            <Head title="Nueva solicitud de desarrollo" />
            <PaintDevelopmentRequestForm
                initialData={{}}
                submitUrl={requestsStore().url}
                method="post"
                cancelHref={requestsIndex().url}
                title="Nueva solicitud de desarrollo"
                saveLabel="Guardar borrador"
                submitLabel="Guardar y enviar"
                canSubmit={canSubmit}
                options={options}
            />
        </>
    );
}

PaintDevelopmentRequestCreate.layout = {
    breadcrumbs: [
        { title: 'Desarrollo de pinturas', href: requestsIndex() },
        { title: 'Nueva solicitud', href: requestsCreate() },
    ],
};
