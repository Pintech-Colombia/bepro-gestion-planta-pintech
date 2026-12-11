<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Contracts\HasTone;

enum AlertType: string implements HasTone
{
    case LowStock = 'low_stock';
    case UpcomingExpiration = 'upcoming_expiration';
    case PriceVariation = 'price_variation';
    case PaintDevelopmentRequest = 'paint_development_request';
    case Overconsumption = 'overconsumption';
    case RecalculationFailure = 'recalculation_failure';
    case Sicoq = 'sicoq';

    public function label(): string
    {
        return match ($this) {
            self::LowStock => __('Stock bajo'),
            self::UpcomingExpiration => __('Vencimiento próximo'),
            self::PriceVariation => __('Variación de precio'),
            self::PaintDevelopmentRequest => __('Solicitud de desarrollo de pintura'),
            self::Overconsumption => __('Sobreconsumo'),
            self::RecalculationFailure => __('Fallo de recálculo'),
            self::Sicoq => __('Registrar en SICOQ'),
        };
    }

    /**
     * Tono de la pastilla (DESIGN.md §4). Son tipos, no estados: todos neutros; se distinguen por icono y etiqueta.
     */
    public function tone(): Tone
    {
        return match ($this) {
            self::LowStock,
            self::UpcomingExpiration,
            self::PriceVariation,
            self::PaintDevelopmentRequest,
            self::Overconsumption,
            self::RecalculationFailure,
            self::Sicoq => Tone::Neutral,
        };
    }

    /**
     * Permiso del módulo al que pertenece la alerta; se exige además de alerts.view (Alert::scopeVisibleTo).
     * Sin `default`: un tipo nuevo obliga a decidir quién lo ve.
     */
    public function requiredPermission(): Permission
    {
        return match ($this) {
            self::LowStock,
            self::UpcomingExpiration => Permission::RawMaterialsView,
            // El mensaje lleva el precio anterior y el nuevo de la materia prima: es costo.
            self::PriceVariation => Permission::CostsView,
            // El mensaje lleva el cliente de una solicitud que puede no ser propia.
            self::PaintDevelopmentRequest => Permission::PaintDevelopmentRequestsViewAll,
            // El mensaje lleva el costo del exceso y el margen real de la OP.
            self::Overconsumption => Permission::CostsView,
            // Lo que quedó sin recalcular es un precio o un costo.
            self::RecalculationFailure => Permission::CostsView,
            // Solo a quien registra los movimientos de las sustancias controladas en SICOQ.
            self::Sicoq => Permission::RawMaterialsReceiveSicoqAlerts,
        };
    }
}
