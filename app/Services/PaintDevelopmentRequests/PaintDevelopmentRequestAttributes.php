<?php

declare(strict_types=1);

namespace App\Services\PaintDevelopmentRequests;

/**
 * Las columnas que llena el formulario de la solicitud, iguales al crear y al editar. Un bloque que no llega queda vacío.
 */
class PaintDevelopmentRequestAttributes
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function fromData(array $data): array
    {
        return [
            'client_name' => $data['client_name'],
            'project_name' => $data['project_name'],
            'responsible' => $data['responsible'],
            'city' => $data['city'],
            'sample_due_date' => $data['sample_due_date'],
            'current_product' => $data['current_product'] ?? null,
            'context_payload' => $data['context_payload'] ?? [],
            'performance_payload' => $data['performance_payload'] ?? [],
            'application_payload' => $data['application_payload'] ?? [],
            'specifications_payload' => $data['specifications_payload'] ?? [],
        ];
    }
}
