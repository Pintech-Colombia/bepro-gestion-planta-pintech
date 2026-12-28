# Guía Técnica: Exportación de Órdenes de Producción (PDF y Excel)

Esta guía documenta la implementación técnica de las funcionalidades de exportación para las Órdenes de Producción en Pintech.

## 1. Arquitectura de Datos

Para asegurar que tanto la pantalla, el PDF y el Excel muestren la misma información, se centralizó la lógica de datos en el controlador.

- **Archivo**: `app/Http/Controllers/ProductionOrderController.php`
- **Método Clave**: `buildOrderData(ProductionOrder $productionOrder)`
  - Este método realiza el `eager loading` de todas las relaciones necesarias (producto, fórmula, bodega, movimientos de inventario).
  - Transforma los datos crudos de Eloquent en un array estructurado y limpio.
  - Calcula costos totales y rendimientos en un solo lugar.

> [!TIP]
> Si necesitas añadir un nuevo campo a la exportación, primero añádelo en `buildOrderData` para que esté disponible en todos los formatos.

---

## 2. Exportación a PDF (Ficha FPR-01)

Se utiliza la librería `barryvdh/laravel-dompdf` para generar un documento que cumpla con los estándares industriales de Pintech.

### Archivos Relacionados
- **Vista Blade**: `resources/views/pdf/production-order.blade.php`
- **Estilos**: Inline CSS dentro de la misma vista (necesario para DomPDF).

### Detalles de Implementación
- **Consistencia Visual**: La plantilla está dividida en 8 secciones numeradas que replican el formulario físico.
- **Optimización de Imagen**: El logo se redimensionó de 24MP a 600px para reducir el tiempo de generación de 10s a <0.5s.
- **Base64**: El logo se inyecta como string Base64 para evitar problemas de permisos de archivos o rutas relativas dentro del motor PDF.

### Cómo editar el diseño del PDF
1. Abre `resources/views/pdf/production-order.blade.php`.
2. Modifica el bloque `<style>` para cambiar colores (como el verde de las cabeceras `#4a7c59`).
3. Usa clases como `.section-header` o `.label` para mantener la uniformidad.

---

## 3. Exportación a Excel

Se utiliza `maatwebsite/excel` con una sola hoja generada desde una vista Blade (`FromView`), con el mismo contenido
que el PDF.

### Archivos Relacionados
- **Clase**: `app/Exports/ProductionOrderExport.php` (`FromView`, `ShouldAutoSize`, `WithColumnWidths`, `WithDrawings`
  para el logo, `WithTitle`).
- **Vista**: `resources/views/excel/production-order.blade.php`.
- **Datos**: `app/Actions/Production/BuildProductionOrderExportDataAction.php` (compartidos con el PDF; los costos solo
  con `costs.view`).

### Cómo editar el Excel
- **Cambiar campos o estilos**: edita la vista `excel/production-order.blade.php`.
- **Cambiar anchos de columna o el logo**: `columnWidths()` y `drawings()` en `ProductionOrderExport`.

### Kardex de materia prima
La descarga de la pestaña «Kardex» de la ficha de una MP (`raw-materials.kardex.export-excel`): una MP, todas las filas
del rango, sin cola.

- **Datos**: `RawMaterialKardexService::complete()`, el mismo cálculo de la pantalla (`page()`) sin páginas. No calcules
  nada en la exportación: un número nuevo se agrega en el servicio y sale en los dos lados.
- **Clase**: `app/Exports/RawMaterialKardexExport.php`. Escribe las celdas en `AfterSheet`, sin vista Blade. Al contrario de
  la hoja de la OP, cantidades, costos y fechas van como **número** (para sumarlos y filtrarlos) y los textos con
  `setCellValueExplicit(..., TYPE_STRING)`: un motivo que empiece por «=» no se vuelve fórmula.
- **Saldos**: valores, no fórmulas.
- **Costos**: sin `costs.view` la hoja no tiene esas columnas (9 en lugar de 14).
- **Impresión**: carta horizontal, a una hoja de ancho, con el encabezado de la tabla repetido en cada hoja.
- **Columnas, anchos y formatos**: `columns()`.

### Inventario valorizado de materia prima
La descarga de «Inventario valorizado» (`raw-material-valuation.export-excel`): una fila por MP con existencia a la fecha
elegida, con los filtros de la pantalla, sin cola. Exige `costs.view` y `raw_materials.view`.

- **Datos**: `RawMaterialValuationService::complete()`, el mismo cálculo de la pantalla (`page()`). El valor de cada MP es
  el saldo final de su Kardex ese día (`RawMaterialValuationTest` los compara).
- **Clase**: `app/Exports/RawMaterialValuationExport.php`. «Incluye» dice los filtros puestos: con uno, el total no es el de
  todo el inventario.
- **% del total**: sobre todo el inventario a esa fecha, también con filtros; la fila del total dice qué parte es lo
  filtrado.
- **Costo**: el real de cada lote. Contabilidad valora a costo promedio, así que su total puede ser distinto.

### Existencias de materia prima por lote
La descarga de «Materias primas» (`raw-materials.stock.export-excel`) para contar la bodega: una fila por lote con saldo,
con los filtros del listado, sin cola. Exige `raw_materials.view` y nunca lleva costos.

- **Datos**: `RawMaterialStockService::countRows()`, lo que queda hoy en cada lote. Una MP sin existencia también sale, en
  0; las que no controlan inventario, no.
- **Clase**: `app/Exports/RawMaterialStockExport.php`. «Contado» va vacía y «Diferencia» es una fórmula.

### Movimiento de materia prima del mes
La descarga «Movimiento del mes» de Movimientos de MP (`inventory-movements.monthly.export-excel`, con `month` en `Y-m`; sin él, el último mes cerrado),
para que contabilidad registre las salidas sin deducirlas de los saldos. Exige `inventory_movements.view` y `raw_materials.view`; sin cola.

- **Datos**: `RawMaterialMonthlyMovementService::forMonth()`. Solo las MP con algún movimiento en el mes, y solo
  movimientos con lote, como el Kardex: su saldo final es el mismo (`RawMaterialMonthlyMovementTest` los compara).
- **Hoja «Movimiento»**: una fila por MP; inicial + compras + ajustes − salidas = final. Nunca lleva costos: contabilidad
  valora las salidas a costo promedio y aquí cada lote sale al suyo.
- **Hoja «Compras»**: una fila por lote que entró en el mes. El precio y el valor, solo con `costs.view`.
- **Compra o ajuste**: compra es la entrada que creó su lote (`InventoryMovement::createdItsBatch()`, la misma regla del
  Kardex); una entrada a un lote que ya existía es un ajuste. La carga inicial (`BaseDataImporter::BATCH_NOTE`) no es
  compra: cuenta en el saldo inicial aunque el lote tenga fecha del mes.
- **Salidas**: todas, también las manuales, que hoy no se distinguen de una corrección. La hoja lo dice.
- **Clases**: `RawMaterialMonthlyMovementExport` reúne `RawMaterialMonthlySummarySheet` y
  `RawMaterialMonthlyPurchasesSheet`.

### Plantilla para cargar otra base (`export:base-data`)
`php artisan export:base-data <archivo.xlsx>` escribe la plantilla canónica que lee `import:base-data`, con las
existencias de hoy (`BaseDataExporter`, sobre el mismo `RawMaterialStockService`). Es un comando y no una pantalla: se usa
una vez, al arrancar producción. El archivo lleva costos y proveedores reales: nunca va al repositorio.

- **No lleva** el historial de movimientos, los datos de contacto de los proveedores ni el umbral de variación de precio de
  una MP: la plantilla no tiene esas columnas.
- **Los lotes se numeran de nuevo** al cargarlos.
- **Una MP agotada** lleva su último precio en `precio_referencia`: sin él, los costos la tomarían en 0.
- **Lo inactivo** solo va si lo usa una MP o un lote que sí va, y al cargarlo queda activo.

### Lo común de los informes de inventario
`app/Exports/ReportSheetExport.php` (Kardex, inventario valorizado, existencias por lote y movimiento del mes): logo, título, colores,
formatos, números como número y textos como texto, e impresión en carta horizontal. Un informe nuevo extiende esa clase y
define `columns()` y `writeSheet()`; para una tabla sin total basta `writePlainTable()`.

---

## 4. Integración Frontend

### Rutas y Wayfinder
- Las rutas se definieron en `routes/web.php` con nombres específicos:
  - `production-orders.export-pdf`
  - `production-orders.export-excel`
- Se ejecutó `php artisan wayfinder:generate` para crear las funciones de TypeScript en `@/actions/ProductionOrderController`.

### UI (React)
- **Archivo**: `resources/js/pages/Production/Orders/Show.tsx`
- Se añadieron los botones en el componente de cabecera utilizando el hook `useHttp` o redirección directa para descargas de archivos.

---

## 5. Notas de Mantenimiento y Solución de Problemas

- **Error "Array offset on null"**: Se corrigió asegurando que el acceso a propiedades de objetos relacionados (como el código del producto) sea seguro mediante validaciones de existencia.
- **Lentitud**: La causa principal era una imagen de logo de 24MP. Se optimizó a 600px.
- **Rendimiento Financiero**: El resumen financiero solo se muestra si el estado de la orden es `completed`.

---

## 6. Deuda Técnica y Refactorizaciones Pendientes (Próximamente)

Para futuras versiones (v1.1+), se han identificado las siguientes mejoras:

- **[ ] Reorganizar Diseño de Envases (Excel)**: Actualmente el listado de envases está en una celda combinada. Se podría desglosar en una tabla más específica si la jefa lo requiere.
- **[ ] Refactorización del Controlador**: Mover la lógica de `buildOrderData` del controlador a un **Eloquent Resource** o un **Service** dedicado para mantener el controlador "delgado" (Slim Controller).
- **[ ] Helper Global de Formato**: Crear un helper en PHP para estandarizar el formato de números y moneda, similar al `formatters.ts` del frontend.

---

## Comandos Útiles usados en esta rama
```bash
# Generar tipos de rutas para el frontend
php artisan wayfinder:generate

# Formatear código PHP según estándares del proyecto
./vendor/bin/pint --format agent

# Ejecutar tests de exportación
./vendor/bin/pest tests/Feature/Production/ProductionOrderExportTest.php
```
