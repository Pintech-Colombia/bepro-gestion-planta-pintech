/** Una opción cerrada del cuestionario: el código que se guarda y la etiqueta que se ve (`PaintDevelopmentOptions`). */
export type PaintDevOption = { value: string; label: string };

export type PaintDevPayloadKey =
    | 'context_payload'
    | 'performance_payload'
    | 'application_payload'
    | 'specifications_payload';

/** Las listas de opciones por bloque y campo, como las manda el servidor (`PaintDevelopmentOptions::forFrontend`). */
export type PaintDevOptionLists = Record<
    PaintDevPayloadKey,
    Record<string, PaintDevOption[]>
>;

export type StepProps = {
    data: {
        client_name: string;
        project_name: string;
        responsible: string;
        city: string;
        sample_due_date: string;
        current_product: string;
        context_payload: Record<string, unknown>;
        performance_payload: Record<string, unknown>;
        application_payload: Record<string, unknown>;
        specifications_payload: Record<string, unknown>;
    };
    setPayload: (payloadKey: string, field: string, value: unknown) => void;
    setData: (field: string, value: unknown) => void;
    errors: Record<string, string>;
    /** Las listas del bloque del paso, por campo. */
    options: Record<string, PaintDevOption[]>;
};
