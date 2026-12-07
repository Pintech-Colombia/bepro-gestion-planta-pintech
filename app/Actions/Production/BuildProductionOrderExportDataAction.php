<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Models\UnitOfMeasure;
use App\Services\TimezoneService;
use App\Support\NumberFormat;

class BuildProductionOrderExportDataAction
{
    public function __construct(
        private readonly BuildProductionOrderShowDataAction $buildShowData,
        private readonly BuildProductionOrderPdfMaterialsAction $buildPdfMaterials,
        private readonly TimezoneService $timezone,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(ProductionOrder $productionOrder): array
    {
        // El PDF y el Excel son la hoja de planta: no llevan costos para ningún rol; los costos se ven en el detalle de
        // la OP (decisión del usuario, 2026-11-23).
        $orderData = $this->buildShowData->execute($productionOrder, includeCosts: false);
        $orderData['pdf_materials'] = $this->buildPdfMaterials->execute($productionOrder);

        // «1623 del 04 de octubre 2026», igual en el PDF y el Excel: el lote con su fecha de fabricación (creación de la
        // OP, en fecha de planta), la del certificado y la estampita. La planeada es referencia interna de planta (B55).
        $manufacturedAt = $this->timezone->toPlantTime($productionOrder->getManufacturingDate());
        $manufacturedOn = $manufacturedAt?->translatedFormat('d \d\e F Y');
        // La FECHA de la hoja también es la de fabricación: la planeada no se imprime.
        $orderData['manufactured_on'] = $manufacturedAt?->format('Y-m-d');
        $orderData['lot_caption'] = $manufacturedOn !== null
            ? "{$productionOrder->lot_number} del {$manufacturedOn}"
            : (string) $productionOrder->lot_number;

        // El rango de calidad del producto junto a cada casilla, con el mismo texto en el PDF y el Excel.
        $product = $productionOrder->product;
        $orderData['expected_ranges'] = [
            'fineness' => $this->expectedRange($product?->quality_fineness_lower, $product?->quality_fineness_upper, 'HG'),
            'viscosity' => $this->expectedRange($product?->quality_viscosity_lower, $product?->quality_viscosity_upper, 'KU'),
            'solids' => $this->expectedRange($product?->quality_solids_lower, $product?->quality_solids_upper, '%'),
        ];

        $orderData['document_unit'] = $this->documentUnit($product?->unitOfMeasure, $productionOrder->kg_per_product_unit);

        return $orderData;
    }

    /**
     * Los textos de la unidad del producto en la hoja, iguales en el PDF y el Excel: la cantidad («333 gal», «80 kg») y el
     * peso por unidad, con el mismo nombre que la pantalla y los mensajes (`UnitOfMeasure::kgPerUnitName`). En una unidad
     * de peso el peso es fijo y se lee «1 kg por kilogramo», sin «(kg/kg)»; en las demás es la casilla «PESO POR GALÓN
     * (kg/gal)» que la planta llena. El peso guardado en la orden manda sobre el de la unidad (cerrada, es historia).
     *
     * @return array{suffix: string, kg_per_unit_label: string, kg_per_unit_value: string}
     */
    private function documentUnit(?UnitOfMeasure $unit, string|int|float|null $kgPerProductUnit): array
    {
        $suffix = $unit !== null ? " {$unit->symbol}" : '';
        $fixedKgPerUnit = $unit?->kgPerUnit();

        if ($unit !== null && $fixedKgPerUnit !== null) {
            return [
                'suffix' => $suffix,
                'kg_per_unit_label' => mb_strtoupper(UnitOfMeasure::kgPerUnitName(null)),
                'kg_per_unit_value' => __(':kilos kg por :unit', [
                    'kilos' => NumberFormat::quantity($kgPerProductUnit ?? $fixedKgPerUnit),
                    'unit' => mb_strtolower($unit->name),
                ]),
            ];
        }

        $measure = UnitOfMeasure::kgPerUnitMeasure($unit);

        return [
            'suffix' => $suffix,
            // Las palabras en mayúsculas como el resto de la hoja; la medida («kg/gal») tal cual.
            'kg_per_unit_label' => mb_strtoupper(UnitOfMeasure::kgPerUnitName($unit))." ({$measure})",
            'kg_per_unit_value' => $kgPerProductUnit !== null ? NumberFormat::quantity($kgPerProductUnit)." {$measure}" : '',
        ];
    }

    /**
     * «Esperado: 95,0 – 105,0 KU», «Esperado: >= 6,0 HG» o null si el producto no tiene ninguna cota.
     */
    private function expectedRange(string|int|float|null $lower, string|int|float|null $upper, string $unit): ?string
    {
        return match (true) {
            $lower !== null && $upper !== null => 'Esperado: '.NumberFormat::measurement($lower, 1).' – '.NumberFormat::measurement($upper, 1)." {$unit}",
            $lower !== null => 'Esperado: >= '.NumberFormat::measurement($lower, 1)." {$unit}",
            $upper !== null => 'Esperado: <= '.NumberFormat::measurement($upper, 1)." {$unit}",
            default => null,
        };
    }
}
