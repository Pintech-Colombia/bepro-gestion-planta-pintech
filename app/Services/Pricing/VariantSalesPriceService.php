<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\DecimalCalculator;

class VariantSalesPriceService
{
    /** Escala intermedia antes del único redondeo al peso. */
    private const EXACT_SCALE = 10;

    /** El precio de venta al cliente va en pesos enteros, sin centavos. */
    private const PESOS_SCALE = 0;

    public function __construct(
        private readonly DecimalCalculator $calculator
    ) {}

    public function resolveForProduct(Product $product): ?string
    {
        if ($product->current_price === null) {
            return null;
        }

        return $this->applySalesMargin(
            $this->toDecimalString($product->current_price, 4),
            $product->sales_margin
        );
    }

    public function resolveForVariant(ProductVariant $variant): ?string
    {
        if ($variant->current_price === null) {
            return null;
        }

        $variant->loadMissing('product:id,sales_margin');

        return $this->applySalesMargin(
            $this->toDecimalString($variant->current_price, 4),
            $variant->product?->sales_margin
        );
    }

    /**
     * Sin margen (vacío) no hay precio de venta: tomarlo como 0 % ofrecía el producto a su costo sin que nadie lo decidiera.
     * Un 0 escrito a propósito sí vale.
     */
    public function applySalesMargin(string|float $basePrice, float|string|null $salesMargin): ?string
    {
        if ($salesMargin === null || $salesMargin === '') {
            return null;
        }

        $base = $this->toDecimalString($basePrice, 4);
        $marginDecimal = $this->calculator->div((string) $salesMargin, '100', 4);
        $divisor = $this->calculator->sub('1', $marginDecimal, 4);

        if ($this->calculator->cmp($divisor, '0', 4) <= 0) {
            return null;
        }

        return $this->calculator->round(
            $this->calculator->div($base, $divisor, self::EXACT_SCALE),
            self::PESOS_SCALE,
        );
    }

    public function resolveMarginFromSalesPrice(string|float $basePrice, string|float $salesPrice): string
    {
        $base = $this->toDecimalString($basePrice, 6);
        $sale = $this->toDecimalString($salesPrice, 6);

        $ratio = $this->calculator->div($base, $sale, 6);
        $marginDecimal = $this->calculator->sub('1', $ratio, 6);

        return $this->calculator->mul($marginDecimal, '100', 2);
    }

    private function toDecimalString(string|float $value, int $scale = 4): string
    {
        return is_string($value) ? $value : number_format((float) $value, $scale, '.', '');
    }
}
