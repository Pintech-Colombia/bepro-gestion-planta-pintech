<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Alertas de desarrollo de pintura de antes de #126: no guardaban su solicitud y nunca se cerraban. Se les asigna la
 * solicitud por el número que trae el mensaje («Nueva solicitud de desarrollo 12 — cliente») y se cierran las de
 * solicitudes que ya salieron de «Enviada». Solo datos: no cambia el esquema. Sin `down`: reabrir alertas ya atendidas
 * no tiene sentido.
 */
return new class extends Migration
{
    public function up(): void
    {
        $alerts = DB::table('alerts')
            ->where('type', 'paint_development_request')
            ->whereNull('source_key')
            ->where('is_resolved', false)
            ->get(['id', 'message']);

        foreach ($alerts as $alert) {
            if (! preg_match('/Nueva solicitud de desarrollo (\d+)/u', (string) $alert->message, $match)) {
                continue;
            }

            $request = DB::table('paint_development_requests')
                ->where('request_number', $match[1])
                ->first(['id', 'status']);

            if ($request === null) {
                continue;
            }

            DB::table('alerts')->where('id', $alert->id)->update([
                'source_key' => "paint_development_request:{$request->id}",
                ...($request->status !== 'submitted' ? ['is_resolved' => true, 'resolved_at' => now()] : []),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        //
    }
};
