<?php

declare(strict_types=1);

namespace App\Actions\PaintDevelopmentRequests;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Models\User;
use App\Services\PaintDevelopmentRequests\PaintDevelopmentRequestAttributes;
use Illuminate\Support\Facades\DB;

/**
 * Crea la solicitud en borrador y, con «Guardar y enviar», la envía. Todo o nada: si no se puede enviar, no se crea.
 */
class CreatePaintDevelopmentRequestAction
{
    public function __construct(
        private readonly PaintDevelopmentRequestAttributes $attributes,
        private readonly SubmitPaintDevelopmentRequestAction $submitRequest,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $user, bool $draft = true): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($data, $user, $draft): PaintDevelopmentRequest {
            $request = new PaintDevelopmentRequest([
                'status' => PaintDevelopmentRequestStatus::Draft,
                ...$this->attributes->fromData($data),
                'schema_version' => 1,
                'created_by' => $user->id,
            ]);
            $request->request_number = $this->generateRequestNumber();
            $request->save();

            if (! $draft) {
                $request = $this->submitRequest->execute($request);
            }

            return $request->load(['creator']);
        });
    }

    private function generateRequestNumber(): int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(801340)');
        }

        $lastNumber = PaintDevelopmentRequest::query()->max('request_number');

        return $lastNumber !== null
            ? (int) $lastNumber + 1
            : 1;
    }
}
