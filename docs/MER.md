# MER / Diccionario de Datos - Pintech

Generado desde el esquema real de PostgreSQL 16 (`migrate:fresh`) el 2026-09-21: 48 tablas (sin `migrations`). Si cambias una
migración, actualiza este documento.

## 1. Contexto

- Motor: PostgreSQL 16 (los tests corren también en SQLite; el CI prueba ambos).
- ORM: Eloquent (Laravel 13). Convenciones: `snake_case`, PK `bigIncrements`, FK con `foreignId`, timestamps estándar.
- **Sin soft deletes:** ninguna tabla tiene `deleted_at`. Los datos maestros se desactivan (`is_active`) y solo se
  eliminan si nunca se usaron; los documentos se cancelan por estado; los movimientos son inmutables. Ver
  `POLITICA_ELIMINACION.md`.
- **Reglas de borrado de las claves foráneas:** `RESTRICT` hacia todo lo que es historial (la base de datos impide
  borrar lo que se usó); `CASCADE` solo en hijos sin valor propio; ningún `SET NULL`. Se indican en cada columna.
- Dinero y cantidades: `DECIMAL`, calculados siempre con `DecimalCalculator` (bcmath). Cada columna numérica pertenece a
  un tipo de `App\Enums\NumberType` (auditoría 3.6, PR 4), que decide su tamaño: cantidad `12,4`, unidades `INTEGER`,
  dinero `16,4`, porcentaje `5,2`, porcentaje calculado `12,4`, factor `14,6`, densidad `10,4` y calidad `4,1`.
  `tests/Feature/Schema/NumberTypeColumnsTest.php` falla si una columna no coincide con su tipo o queda fuera.
- Códigos y nombres que identifican un registro: se guardan en la forma de su `App\Enums\TextFormat` (auditoría 3.6,
  PR 8), que aplican los requests y un cast del modelo (`NormalizedText`): tildes en una sola forma (NFC) y espacios
  colapsados; los códigos y el nombre de producto, además, en mayúsculas. Donde el nombre conserva sus mayúsculas
  (bodegas y catálogos), el índice único es sobre `LOWER(name)`.

## 2. Entidades de negocio

## 2.1 Catálogos

### 2.1.1 `unit_of_measures`

Catálogo de unidades de medida (Configuración → Catálogos), auditado (`unidades_medida`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `code` | VARCHAR(20) |  | UNIQUE |
| `name` | VARCHAR(100) |  |  |
| `symbol` | VARCHAR(10) |  |  |
| `description` | TEXT | sí |  |
| `to_kg_conversion` | DECIMAL(14,6) | sí | Excluyente con `to_liter_conversion`: una unidad se convierte por peso o por volumen, o no se convierte. Si la usan fórmulas o materias primas, no cambia de base ni queda sin equivalencia; corregir el valor exige confirmación y recalcula los costos que dependen de ella (`RecalculateUnitDependentCosts`) |
| `to_liter_conversion` | DECIMAL(14,6) | sí | `FormulaService::convertQuantity()` convierte con estas equivalencias (costo de lista, sin redondeo intermedio); `getConversionFactor()` da el factor de 6 decimales que guarda la línea de la OP |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.1.2 `product_categories`

Categorías de productos (Configuración → Catálogos), auditadas (`categorias_producto`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(100) |  | UNIQUE sobre `LOWER(name)` (`product_categories_name_lower_unique`) |
| `description` | TEXT | sí |  |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.1.3 `raw_material_categories`

Categorías de materias primas (Configuración → Catálogos), auditadas (`categorias_materia_prima`). El **tipo de insumo**
decide dónde se ofrecen sus materias primas: fórmulas (químico), presentaciones (envase), OP (etiqueta) o termoencogido
(empaque secundario). No se puede cambiar el tipo de una categoría con materias primas, ni pasar una materia prima en
uso (envase de una presentación, línea de fórmula) a una categoría de otro tipo.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(100) |  | Junto con la familia identifica la categoría: UNIQUE sobre `(family_id, LOWER(name))` (`raw_material_categories_family_name_lower_unique`). «BASE AGUA» puede estar en Resina y en Solvente |
| `description` | TEXT | sí |  |
| `family_id` | BIGINT | sí | FK → `raw_material_families` (RESTRICT). Nula solo en categorías anteriores a las familias; el formulario la exige |
| `type` | VARCHAR(255) |  | `RawMaterialType`, default `chemical` |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.1.3b `raw_material_families`

Familias de materia prima (Configuración → Catálogos), auditadas (`familias_materia_prima`): Aditivo, Pigmento, Resina…
Agrupan las categorías para buscar e informar por familia. La materia prima solo apunta a su categoría, y el tipo de
insumo vive en la categoría: una familia puede reunir tipos distintos («Envase y empaque»: envases y empaque
secundario). Una familia con categorías se desactiva; una sin categorías se elimina.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(100) |  | UNIQUE sobre `LOWER(name)` (`raw_material_families_name_lower_unique`) |
| `description` | TEXT | sí |  |
| `consumption_tolerance_percentage` | DECIMAL(5,2) | sí | Tolerancia de consumo de sus materias primas en la OP (0 a 100). Nula = la general (`config/production.php`) |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.1.4 `shrink_wrap_types`

Tipos de termoencogido (3.8, Configuración → Catálogos), auditados (`tipos_termoencogido`). Cada tipo es una receta de
empaque secundario que se gasta en cada aplicación («Galón» = 1 bolsa + 1 bandeja). Los gestionan Admin y SuperAdmin
(`shrink_wrap_types.manage`). Un tipo usado se desactiva; uno sin uso se elimina con su receta.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(100) |  | UNIQUE sobre `LOWER(name)` (`shrink_wrap_types_name_lower_unique`) |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.1.5 `shrink_wrap_type_items`

Receta de un tipo de termoencogido: cuánto de cada materia prima de tipo Empaque secundario gasta una aplicación.
Auditada línea por línea (`tipos_termoencogido`): al editar se sincroniza, no se borra y se recrea. Una materia prima en
una receta tiene actividad (no se elimina) y no puede pasar a una categoría de otro tipo.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `shrink_wrap_type_id` | BIGINT |  | FK → `shrink_wrap_types` (CASCADE) |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `quantity` | DECIMAL(12,4) |  | por aplicación, > 0 |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: UNIQUE (`shrink_wrap_type_id`, `raw_material_id`) · `raw_material_id`.

### 2.1.6 `suppliers`

Proveedores de materia prima (Configuración → Catálogos), auditados (`proveedores`). Los gestionan Admin y SuperAdmin
(`suppliers.manage`). Un proveedor con lotes se desactiva; uno sin lotes se elimina.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(150) |  | UNIQUE sobre `LOWER(name)` (`suppliers_name_lower_unique`) |
| `nit` | VARCHAR(20) | sí | UNIQUE; varios nulos no chocan |
| `contact_name` | VARCHAR(255) | sí |  |
| `phone` | VARCHAR(20) | sí |  |
| `email` | VARCHAR(255) | sí |  |
| `notes` | TEXT | sí | máximo 2000 caracteres en la validación |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `is_active`.

## 2.2 Bodegas

### 2.2.1 `warehouses`

Bodegas (fábrica y almacenamiento).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(100) |  | UNIQUE sobre `LOWER(name)` (`warehouses_name_lower_unique`) |
| `city` | VARCHAR(100) |  |  |
| `address` | VARCHAR(255) | sí |  |
| `type` | VARCHAR(255) |  | default `storage` |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.2.2 `warehouse_user`

Bodegas asignadas a cada usuario.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `user_id` | BIGINT |  | FK → `users` (CASCADE) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (CASCADE) |
| `is_default` | BOOLEAN |  | default `false` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (user_id, warehouse_id)`

## 2.3 Materia prima

### 2.3.1 `raw_materials`

Materias primas. **Sin columna `name`**: se identifican solo por `code` (privacidad de fórmulas).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `code` | VARCHAR(50) |  | UNIQUE. En mayúsculas (`TextFormat::Code`) |
| `unit_of_measure_id` | BIGINT |  | FK → `unit_of_measures` (RESTRICT). No cambia si la materia prima tiene lotes, movimientos, fórmulas u otro uso (RM-04) |
| `current_price` | DECIMAL(16,4) | sí |  |
| `previous_price` | DECIMAL(16,4) | sí |  |
| `minimum_stock` | DECIMAL(12,4) |  | default `0` |
| `alert_days_before_expiry` | INTEGER |  | default `30` |
| `tracks_inventory` | BOOLEAN |  | default `true` |
| `is_controlled_substance` | BOOLEAN |  | default `false`. Sustancia controlada: sus movimientos se registran en SICOQ (Ministerio de Justicia) |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `category_id` | BIGINT | sí | FK → `raw_material_categories` (RESTRICT) |
| `price_variation_threshold` | DECIMAL(5,2) | sí |  |

### 2.3.2 `inventory_batches`

Lotes de materia prima (base del costeo FIFO).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `initial_quantity` | DECIMAL(12,4) |  |  |
| `remaining_quantity` | DECIMAL(12,4) |  |  |
| `unit_price` | DECIMAL(16,4) |  |  |
| `entry_date` | DATE |  |  |
| `expiry_date` | DATE | sí | vencimiento del lote; `Y-m-d`, no anterior a la fecha del movimiento que lo crea |
| `supplier_id` | BIGINT | sí | FK → `suppliers` (RESTRICT). Obligatorio al crear un lote desde la entrada de MP; admite nulos para la carga inicial |
| `lot_number` | VARCHAR(50) | sí | Lo asigna el sistema: `MP-AAAA-NNNN`, consecutivo por año de registro. Índice único parcial sobre `MP-%`; los lotes anteriores conservan su código |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `supplier_id` (lotes de un proveedor; la búsqueda de movimientos y la comprobación de la FK).

Restricciones: `((unit_price >= (0)::numeric))` · `((initial_quantity >= (0)::numeric))` · `((remaining_quantity >= (0)::numeric))` · `((remaining_quantity <= initial_quantity))`

### 2.3.3 `inventory_movements`

Movimientos de materia prima (libro contable: inmutable).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `batch_id` | BIGINT | sí | FK → `inventory_batches` (RESTRICT) |
| `production_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT) |
| `shrink_wrap_id` | BIGINT | sí | FK → `shrink_wraps` (RESTRICT). Salida de un termoencogido (3.8): enlazada al registro, no a la OP, porque es gasto general. Migración aparte (`2026_10_05_130002`): esta tabla es anterior a `shrink_wraps` |
| `type` | VARCHAR(255) |  |  |
| `quantity` | DECIMAL(12,4) |  |  |
| `cost_price` | DECIMAL(16,4) |  |  |
| `movement_date` | DATE |  | fecha de planta del movimiento; no futura (`PlantDate`). En una entrada, tampoco más de un mes atrás (`InventoryMovement::ENTRY_DATE_WINDOW_MONTHS`); en una entrada a lote nuevo también es su `entry_date`, que ordena el FIFO |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: (`movement_date`, `id`) (orden del historial) · `batch_id` (movimientos de un lote).

Restricciones: `((quantity > (0)::numeric))` · `((cost_price >= (0)::numeric))`

## 2.4 Productos y fórmulas

### 2.4.1 `products`

Productos terminados.

**Unidad del producto.** Todo lo del producto va en su unidad (`unit_of_measure_id`): la fórmula es por 1 unidad, la OP,
el contenido de las presentaciones, el saldo y el costo `current_cost`. Las cantidades sin sufijo de la OP, del saldo
y de su consumo (`remnant_quantity`, `original_quantity`, `available_quantity`, `quantity`) y `unit_cost` van en esa
unidad; `kg_per_product_unit` y `reference_kg_per_product_unit` son los kilos de una unidad: en pintura, galones y
kg/gal. Hasta el 2026-12-04 se llamaban `*_gallons`, `cost_per_gallon` y `*density_kg_per_gallon`. En una unidad de peso (kg) los kilos por unidad salen de su
equivalencia (`Product::fixedKgPerUnit`, 1 en kg): la OP los fija en el servidor y el producto no lleva peso de
referencia. En las demás (galón, litro, unidad) se digitan. La unidad no cambia con fórmulas, OP o presentaciones con
historial.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(150) |  | UNIQUE. Único identificador del producto, en mayúsculas (`TextFormat::ProductName`) |
| `description` | TEXT | sí |  |
| `category_id` | BIGINT |  | FK → `product_categories` (RESTRICT) |
| `unit_of_measure_id` | BIGINT |  | FK → `unit_of_measures` (RESTRICT). La unidad del producto (ver arriba). Una de peso debe caber en 4 decimales a kg |
| `current_cost` | DECIMAL(16,4) | sí |  |
| `cif_percentage` | DECIMAL(5,2) | sí |  |
| `sales_margin` | DECIMAL(5,2) | sí |  |
| `current_price` | DECIMAL(16,4) | sí |  |
| `price_threshold` | DECIMAL(5,2) |  | default `3` |
| `reference_kg_per_product_unit` | DECIMAL(10,4) | sí | Kilos por unidad de referencia (kg/gal en pintura; vacío y prohibido en una unidad de peso), para la lista de precios cuando el producto va dentro de la fórmula de otro. Vacío: se usa el peso del último lote. La OP siempre pide el peso real. No es un costo: viaja sin `costs.view` |
| `quality_viscosity_lower` | DECIMAL(4,1) | sí |  |
| `quality_viscosity_upper` | DECIMAL(4,1) | sí |  |
| `quality_fineness_lower` | DECIMAL(4,1) | sí |  |
| `quality_fineness_upper` | DECIMAL(4,1) | sí |  |
| `quality_solids_lower` | DECIMAL(4,1) | sí |  |
| `quality_solids_upper` | DECIMAL(4,1) | sí |  |
| `is_active` | BOOLEAN |  | default `true` |
| `is_for_sale` | BOOLEAN |  | default `true`. En `false` (una pasta que solo va dentro de otros productos) no sale en la lista de precios ni se cotiza, se pide o sale por «Venta»; sigue en fórmulas, OP, inventario y costos (`Product::scopeSellable`) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.4.2 `product_variants`

Presentaciones (SKU) de cada producto. La variante se identifica por su presentación dentro del producto; donde no
se ve el producto, se nombra «Producto · Presentación» (`ProductVariant::display_name`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `code` | VARCHAR(80) |  | UNIQUE. En mayúsculas (`TextFormat::Code`) |
| `unit_of_measure_id` | BIGINT |  | FK → `unit_of_measures` (RESTRICT). Siempre la del producto: no se digita, se copia al guardar |
| `presentation_value` | DECIMAL(12,4) |  | Contenido en la unidad del producto, obligatorio (antes vacío contaba como 1) |
| `presentation_label` | VARCHAR(50) |  | UNIQUE por producto sin distinguir mayúsculas, contando las inactivas (`product_variants_product_presentation_lower_unique` sobre `(product_id, LOWER(presentation_label))`) |
| `current_cost` | DECIMAL(16,4) | sí |  |
| `current_price` | DECIMAL(16,4) | sí |  |
| `package_raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT) |
| `label_raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT). Etiqueta habitual, de tipo Etiqueta |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.4.3 `product_documents`

Fichas técnicas y hojas de seguridad por producto.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `document_type` | VARCHAR(255) |  |  |
| `file_name` | VARCHAR(255) |  |  |
| `file_path` | VARCHAR(500) |  |  |
| `file_size` | BIGINT |  | default `0` |
| `mime_type` | VARCHAR(100) |  | default `application/pdf` |
| `version` | INTEGER |  | default `1` |
| `is_current` | BOOLEAN |  | default `true` |
| `uploaded_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.4.4 `formulas`

Versiones de fórmula por producto. Varias pueden estar activas (se produce con cualquiera; un mismo gris en distintos RAL),
pero **una sola es la referencia de precio**: la que costea el producto (D-FOR1, auditoría 3.6, PR 9).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `version` | INTEGER |  | default `1`. Única por producto `(product_id, version)`; la siguiente la pone el modelo al crear |
| `name` | VARCHAR(60) | sí | Nombre corto para distinguir las activas en el selector de la OP («RAL 7035»). Espacios normalizados (`TextFormat::Name`); no es único |
| `is_active` | BOOLEAN |  | default `true` |
| `is_price_reference` | BOOLEAN |  | default `false`. Índice único parcial `formulas_one_price_reference` (`product_id` WHERE `is_price_reference`, PostgreSQL y SQLite). En PostgreSQL, CHECK `formulas_price_reference_is_active` (la de referencia está activa) |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Reglas:
- La primera fórmula activa de un producto queda de referencia, y también la que se reactiva en un producto sin
  referencia (evento `saving` del modelo). Sin eventos (`WithoutModelEvents` en `DatabaseSeeder`, `saveQuietly`) la regla
  no actúa: quien cargue así marca la referencia a mano, como `FormulaSeeder`.
- Cambiar la referencia es una acción explícita («Usar para el precio», `SetPriceReferenceFormulaAction`). La de
  referencia no se desactiva ni se elimina.
- Con el producto inactivo, sus fórmulas solo se desactivan o se eliminan (D-FOR3, P9-13).
- Toda escritura bloquea primero la fila del producto (`LocksFormulaProduct`); crear una OP la toma compartida.
- Cada línea (`formula_details.unit_of_measure_id`) debe convertirse a la unidad de su materia prima (FOR-02).

### 2.4.5 `formula_details`

Ingredientes de cada fórmula: una materia prima **o** un producto (PT consumible). CHECK en PostgreSQL
(`formula_details_material_or_product`): exactamente uno de los dos; la forma de costeo solo en la línea de producto.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `formula_id` | BIGINT |  | FK → `formulas` (CASCADE) |
| `raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT). Nula en una línea de producto |
| `product_id` | BIGINT | sí | FK → `products` (RESTRICT). El producto usado como ingrediente; en una unidad de peso |
| `costing_basis` | VARCHAR(20) | sí | «Se costea como» (`FormulaLineCostingBasis`): `bulk` (granel) o `presentation`. Nula solo en una línea de la carga inicial sin completar |
| `costing_variant_id` | BIGINT | sí | FK → `product_variants` (RESTRICT). La presentación con que se costea, si es `presentation` |
| `quantity` | DECIMAL(12,4) |  |  |
| `unit_of_measure_id` | BIGINT |  | FK → `unit_of_measures` (RESTRICT) |
| `step_order` | SMALLINT |  | default `0` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

## 2.5 Producción

### 2.5.1 `production_orders`

Órdenes de producción (OP-YYYY-XXXX).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `order_number` | VARCHAR(20) |  | UNIQUE |
| `lot_number` | INTEGER |  | UNIQUE. Se asigna al crear la orden; identifica el lote en documentos, QR y movimientos de PT |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `formula_id` | BIGINT |  | FK → `formulas` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `quantity` | DECIMAL(12,4) |  |  |
| `actual_quantity` | DECIMAL(12,4) | sí |  |
| `yield_real_quantity` | DECIMAL(12,4) | sí | En galones: lo envasado más el sobrante |
| `yield_theoretical_quantity` | DECIMAL(12,4) | sí |  |
| `yield_variance_quantity` | DECIMAL(12,4) | sí |  |
| `yield_percentage` | DECIMAL(5,2) | sí |  |
| `status` | VARCHAR(255) |  | default `pending` |
| `planned_date` | DATE |  | fecha de planta planificada; al crear la OP, no antes de hoy en planta (`PlantDate`) |
| `completion_date` | DATE | sí |  |
| `notes` | TEXT | sí |  |
| `color` | VARCHAR(100) | sí | Color que pide el cliente («RAL 3020»), escrito a mano. Se une al nombre del producto solo para mostrar; no separa inventario |
| `agitation_start_time` | TIMESTAMP | sí |  |
| `agitation_end_time` | TIMESTAMP | sí |  |
| `viscosity_ku` | DECIMAL(4,1) | sí |  |
| `grinding_hg` | DECIMAL(4,1) | sí |  |
| `quality_solids` | DECIMAL(4,1) | sí |  |
| `responsible_name` | VARCHAR(150) | sí |  |
| `packaging_start_time` | TIMESTAMP | sí |  |
| `packaging_end_time` | TIMESTAMP | sí |  |
| `spillage_quantity` | DECIMAL(12,4) |  | default `0`; en kg |
| `remnant_quantity` | DECIMAL(12,4) | sí | Calculada por el servidor: `remnant_quantity_kg` ÷ `kg_per_product_unit` |
| `remnant_quantity_kg` | DECIMAL(12,4) | sí | Sobrante pesado, tal como se digitó, al enviar a revisión o al completar; el saldo de PT (`production_remnants`) nace al completar |
| `remnant_notes` | TEXT | sí | Observaciones del saldo sobrante |
| `kg_per_product_unit` | DECIMAL(10,4) | sí | Kilos por unidad del producto. En una unidad de peso lo fija el servidor (1 en kg) |
| `cif_percentage` | DECIMAL(5,2) | sí | CIF del producto el día en que se completó: el de sus lotes y su saldo. Nulo mientras está abierta (usa el del producto) |
| `cif_percentage_estimated` | BOOLEAN |  | Default false. true = completada antes de la columna, sin lote ni saldo que fijara el CIF: se tomó el del producto al migrar |
| `consumption_tolerance_percentage` | DECIMAL(5,2) | sí | Tolerancia general con que se evaluó al completar (`config/production.php`): la del producto terminado que va como ingrediente y la de las líneas de MP completadas antes de la tolerancia por familia. Nula mientras está abierta y en las completadas antes de la columna (no se marcan) |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `submitted_by` | BIGINT | sí | FK → `users` (RESTRICT) |
| `submitted_at` | TIMESTAMP | sí |  |
| `reviewed_by` | BIGINT | sí | FK → `users` (RESTRICT) |
| `reviewed_at` | TIMESTAMP | sí |  |
| `rejection_reason` | TEXT | sí |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `quality_responsible_user_id` | BIGINT | sí | FK → `users` (RESTRICT) |

### 2.5.2 `production_order_details`

Consumo de materia prima por lote en cada orden.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (CASCADE) |
| `batch_id` | BIGINT | sí | FK → `inventory_batches` (RESTRICT) |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `planned_quantity` | DECIMAL(12,4) |  |  |
| `conversion_factor` | DECIMAL(14,6) | sí | Equivalencia con que se creó la línea (1 unidad de la fórmula = N de la MP). La OP convierte siempre con ella, aunque la unidad cambie en el catálogo. NULL = sin conversión |
| `actual_quantity` | DECIMAL(12,4) | sí |  |
| `unit_cost` | DECIMAL(16,4) |  |  |
| `total_cost` | DECIMAL(16,4) |  |  |
| `consumption_tolerance_percentage` | DECIMAL(5,2) | sí | Tolerancia con que se evaluó la línea al completar: la de la familia de su MP o la general. Nula mientras está abierta y en las completadas antes de la columna (usan la de la orden) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `step_order` | SMALLINT |  | default `0` |

Índices: `raw_material_id` (uso de la MP en su listado y su ficha).

### 2.5.3 `production_order_line_adjustments`

Ajustes de línea registrados durante la orden.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (CASCADE) |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `quantity` | DECIMAL(12,4) |  |  |
| `reason` | VARCHAR(500) |  |  |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `raw_material_id` (uso de la MP en su listado y su ficha).

### 2.5.3b `production_order_consumption_reasons`

Motivo de cada materia prima que se pasó de lo planeado en la OP más allá de la tolerancia de consumo (sumando sus
líneas y sus ajustes de línea; el exceso que viene solo de ajustes no lo pide), o de cada producto terminado que la OP
lleva como ingrediente (lo gastado de todas sus líneas contra lo planeado, en kilos, con el mismo %). Cada fila es de una
materia prima **o** de un producto (CHECK en PostgreSQL). Lo escribe quien envía a revisión o completa; si deja de
pasarse, se borra al guardar. Auditado (log `ordenes_produccion`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (CASCADE) |
| `raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT). Único con la OP. Nulo en el motivo de un producto |
| `product_id` | BIGINT | sí | FK → `products` (RESTRICT). Único con la OP. Nulo en el motivo de una materia prima |
| `reason` | VARCHAR(500) |  |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Única: (`production_order_id`, `raw_material_id`).

### 2.5.4 `production_order_packaging_plan`

Plan de envasado por presentación.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (CASCADE) |
| `product_variant_id` | BIGINT |  | FK → `product_variants` (RESTRICT) |
| `planned_units` | INTEGER |  |  |
| `actual_units` | INTEGER | sí |  |
| `new_containers_used` | INTEGER | sí | Envases nuevos descontados. Vacío = tantos como unidades; los reutilizados no se descuentan ni cuestan |
| `package_raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT). Envase consumido, guardado al completar; con la OP abierta vale el de la presentación |
| `label_raw_material_id` | BIGINT | sí | FK → `raw_materials` (RESTRICT). Se copia de la presentación al agregar el plan; se puede cambiar con la OP abierta |
| `labels_used` | INTEGER | sí | Etiquetas consumidas. Vacío = tantas como unidades |
| `notes` | TEXT | sí |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (production_order_id, product_variant_id)`: una presentación va una sola vez por orden.

### 2.5.5 `production_remnants`

Saldos de producción sobrantes de una orden. Sus kilos disponibles solo cambian con un movimiento de su historial
(§2.5.7): un saldo agotado por baja queda `consumed` igual que uno usado, y el historial dice cuál fue.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `source_order_id` | BIGINT |  | FK → `production_orders` (RESTRICT); UNIQUE |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `original_quantity` | DECIMAL(12,4) |  |  |
| `original_quantity_kg` | DECIMAL(12,4) |  |  |
| `available_quantity` | DECIMAL(12,4) |  |  |
| `available_quantity_kg` | DECIMAL(12,4) |  |  |
| `kg_per_product_unit` | DECIMAL(10,4) |  |  |
| `unit_cost` | DECIMAL(16,4) | sí |  |
| `status` | VARCHAR(255) |  | default `available` |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.5.6 `remnant_consumptions`

Saldos de PT que usa una orden. Cada fila es una **línea planeada** de la orden destino hasta que esta se completa: ahí
se descuenta del saldo (`applied_at`) con los galones y el costo reales. Mientras está planeada, sus kilos quedan
comprometidos: lo libre de un saldo es lo disponible menos las líneas sin aplicar de órdenes abiertas. Una orden
cancelada conserva sus líneas como historial, sin reservar nada.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `remnant_id` | BIGINT |  | FK → `production_remnants` (RESTRICT) |
| `target_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT) |
| `production_order_product_line_id` | BIGINT | sí | FK → `production_order_product_lines` (RESTRICT), con índice. La línea de «Productos a usar» de la que el saldo es fuente (la del producto del saldo; si la orden no la tiene, nace como agregada). Los consumos anteriores a las líneas recibieron una línea agregada de su producto en su OP (`RemnantConsumptionLineBackfill`). Nula solo si lo escribe una imagen anterior |
| `consumed_cost` | DECIMAL(16,4) | sí | Nulo hasta aplicarse (y si el saldo no tiene costo) |
| `quantity` | DECIMAL(12,4) |  | Estimado mientras está planeada; real al aplicarse |
| `quantity_kg` | DECIMAL(12,4) |  | Los kilos planeados; al aplicarse, los descontados (un resto de menos de 0,0001 gal agota el saldo) |
| `consumed_by` | BIGINT |  | FK → `users` (RESTRICT). Quién planeó la línea |
| `consumed_at` | TIMESTAMP |  | Cuándo se planeó |
| `applied_at` | TIMESTAMP | sí | Cuándo se descontó del saldo (al completar la orden). Nulo = planeada. Índice (`remnant_id`, `applied_at`) |
| `notes` | TEXT | sí |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.5.7 `production_remnant_movements`

Historial de cada saldo de PT: un libro que no se edita ni se borra (un error se corrige con otro movimiento y una
nota). Lo escribe solo `RemnantLedger`: el nacimiento al completar la OP de origen, un consumo por cada línea aplicada al
completar otra OP, la baja, la corrección (`production_remnants.adjust`) y el «cuñete abierto»: lo que quedó, pesado, en
un envase abierto de un lote de su OP que otra OP usó (si la OP no tenía saldo, nace con ese movimiento y lo original en 0: lo original es lo que su OP dejó de saldo al
completarse). Los saldos
anteriores a la tabla se rellenaron con su nacimiento y sus consumos aplicados (`RemnantMovementBackfill`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_remnant_id` | BIGINT |  | FK → `production_remnants` (RESTRICT). Índice (`production_remnant_id`, `created_at`) |
| `type` | VARCHAR(20) |  | `RemnantMovementType`: birth, consumption, write_off, correction, opened_unit. CHECK `production_remnant_movements_type_check` |
| `quantity_kg` | DECIMAL(12,4) |  | Sin signo (el tipo dice si entran o salen), salvo en la corrección: la diferencia con signo entre los kilos pesados y los que tenía |
| `balance_after_kg` | DECIMAL(12,4) |  | Los kilos disponibles del saldo después del movimiento |
| `production_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT). La OP donde nació o donde se usó (en el cuñete abierto, la que abrió el envase); nula en la baja y la corrección |
| `remnant_consumption_id` | BIGINT | sí | FK → `remnant_consumptions` (RESTRICT). La línea aplicada, en un consumo |
| `production_order_batch_consumption_id` | BIGINT | sí | FK → `production_order_batch_consumptions` (RESTRICT). El lote abierto, en el cuñete abierto |
| `notes` | TEXT | sí | Obligatoria en la baja y la corrección (10 a 1.000 caracteres) |
| `user_id` | BIGINT | sí | FK → `users` (RESTRICT). Quién completó la OP, dio de baja o corrigió. Nulo solo en el ajuste que dejó el relleno si los kilos viejos no cuadraban |
| `created_at` | TIMESTAMP | sí | La fecha del movimiento |
| `updated_at` | TIMESTAMP | sí |  |

### 2.5.7b `production_order_product_lines`

«Productos a usar» de una OP: el producto terminado que lleva como ingrediente. Las de la fórmula se copian al crear la
OP con sus kilos planeados (cantidad por galón × equivalencia a kilos de su unidad × galones de la OP); las agregadas
nacen al usar en la OP un saldo o un lote de un producto que la fórmula no lleva, sin plan, y se van con su última
fuente. Sus fuentes son saldos (`remnant_consumptions`) y lotes (`production_order_batch_consumptions`), siempre del
mismo producto, que elige una persona (la OP nace sin fuentes). Una línea de la fórmula sin ninguna fuente no deja enviar
a revisión ni completar. Lo gastado de cada línea se escribe en la tabla de consumo, como una materia prima, y se guarda al
enviar a revisión o completar (`actual_kg`, obligatorio para cada línea de la orden).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (RESTRICT). Índice (`production_order_id`, `product_id`) |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `step_order` | INT | sí | El paso de la fórmula; nulo en una agregada |
| `planned_kg` | DECIMAL(12,4) | sí | Kilos planeados; nulo en una agregada |
| `actual_kg` | DECIMAL(12,4) | sí | Kilos gastados, escritos al enviar a revisión o completar. Nulo hasta entonces. No mueve el costo: el costo sale de lo que se saca de las fuentes |
| `origin` | VARCHAR(20) |  | `ProductionOrderProductLineOrigin`: formula, added |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.5.7c `production_order_batch_consumptions`

Lotes de PT que usa una OP como fuente de una línea de producto, en unidades enteras (las que se sacan de bodega,
elegidas por una persona y editables hasta completar). Sin aplicar, sus unidades quedan **comprometidas** en la
bodega: lo libre de un lote es su stock menos las fuentes sin aplicar de órdenes abiertas (`AvailableBatchesService`), y
ninguna salida de PT (venta, muestra, deterioro, ajuste, traslado) toma lo comprometido. Al enviar a revisión o completar
se guarda lo que quedó, pesado, en el envase abierto (lo gastado va por línea, en `production_order_product_lines.actual_kg`). Al completar salen las unidades
(«Transformación», con la OP que consume), lo que quedó vuelve al saldo de la OP que fabricó el lote y se fijan los kilos
por unidad y el costo (`BatchSourceDrawdown`).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (RESTRICT), con índice |
| `production_order_product_line_id` | BIGINT |  | FK → `production_order_product_lines` (RESTRICT) |
| `finished_product_batch_id` | BIGINT |  | FK → `finished_product_batches` (RESTRICT). Índice (`finished_product_batch_id`, `warehouse_id`) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT). La bodega de la OP |
| `units` | INT |  | Unidades enteras que salen al completar |
| `leftover_kg` | DECIMAL(12,4) | sí | Lo que quedó en el envase abierto, pesado (no pasa de una unidad). Nulo: no quedó nada |
| `kg_per_unit` | DECIMAL(12,4) | sí | Galones de la presentación × peso por galón de la OP del lote, fijado al completar |
| `consumed_cost` | DECIMAL(16,4) | sí | Al completar: unidades × costo de traslado − valor de lo que volvió al saldo |
| `applied_at` | TIMESTAMP | sí | Cuándo salieron del inventario. Nulo = comprometidas |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.5.8 `production_costs`

Historial de costos calculados.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `formula_id` | BIGINT |  | FK → `formulas` (RESTRICT) |
| `cost` | DECIMAL(16,4) |  |  |
| `variation_percentage` | DECIMAL(12,4) | sí |  |
| `calculated_at` | TIMESTAMP |  | default `CURRENT_TIMESTAMP` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `production_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT); UNIQUE |
| `unit_cost` | DECIMAL(16,4) | sí |  |

### 2.5.9 `shrink_wraps`

Registros de termoencogido (3.8), auditados (`termoencogidos`; sin el costo, que se calcula después de crear el
registro). El operario elige una OP **completada en los últimos 6 meses** (`ShrinkWrap::ORDER_WINDOW_MONTHS`), un tipo
activo y las aplicaciones; al guardar se descuenta receta × aplicaciones de la bodega de la OP, por FIFO, y el costo
queda como **gasto general**: no entra al lote ni a la OP. Las salidas se fechan con el **día del registro**, no con
`wrapped_at`: el FIFO toma los lotes con saldo hoy, y fecharlas atrás podría dejar una salida anterior a la entrada de su
lote. Inmutables: un error se corrige con un movimiento opuesto y una nota.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `production_order_id` | BIGINT |  | FK → `production_orders` (RESTRICT) |
| `shrink_wrap_type_id` | BIGINT |  | FK → `shrink_wrap_types` (RESTRICT): un tipo usado ya no se elimina |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT). Copiada de la OP |
| `applications` | INTEGER |  | entero ≥ 1 |
| `wrapped_at` | DATE |  | fecha de planta del termoencogido; entre la de completar la OP y hoy |
| `total_cost` | DECIMAL(16,4) |  | suma del costo de sus líneas |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `wrapped_at` · `production_order_id` · `shrink_wrap_type_id`.

### 2.5.10 `shrink_wrap_items`

Lo que gastó un termoencogido de cada materia prima: **copia** de la receta del tipo al registrarlo (editar el tipo
después no cambia el historial), lo descontado y su costo.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `shrink_wrap_id` | BIGINT |  | FK → `shrink_wraps` (CASCADE; los registros no se eliminan) |
| `raw_material_id` | BIGINT |  | FK → `raw_materials` (RESTRICT) |
| `quantity_per_application` | DECIMAL(12,4) |  | copiada de la receta |
| `quantity` | DECIMAL(12,4) |  | por aplicación × aplicaciones |
| `total_cost` | DECIMAL(16,4) |  | FIFO, o precio de referencia sin control de inventario |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: UNIQUE (`shrink_wrap_id`, `raw_material_id`) · `raw_material_id`.

## 2.6 Producto terminado

### 2.6.1 `finished_inventories`

Stock de producto terminado por presentación y bodega (saldo calculado).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `product_variant_id` | BIGINT | sí | FK → `product_variants` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `quantity` | INTEGER |  | default `0` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (product_id, product_variant_id, warehouse_id)` · `CHECK (quantity >= 0)`, solo PostgreSQL

### 2.6.2 `finished_product_batches`

Lotes de producto terminado.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `product_variant_id` | BIGINT |  | FK → `product_variants` (RESTRICT). La presentación de la fila del plan de envasado |
| `production_order_id` | BIGINT |  | FK → `production_orders` (RESTRICT). Todo lote nace al completar una OP |
| `initial_quantity` | INTEGER |  |  |
| `transfer_unit_cost` | DECIMAL(16,4) | sí | Costo de traslado por unidad: el costo de la entrada «Producción» con el CIF del producto (sin CIF, el mismo costo), fijo desde que se completa la OP. Es el costo con el que el lote entra a otra OP. Nulo en un lote anterior a la columna sin entrada de producción |
| `transfer_cost_estimated` | BOOLEAN |  | default `false`. `true` en los lotes anteriores a la columna: costo calculado después, con el CIF que tenía el producto al migrar |
| `entry_date` | DATE |  | Fecha de planta en que se completó la OP |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `product_variant_id` (historial de la presentación en la ficha de producto).

Restricciones: `UNIQUE (production_order_id, product_variant_id)`. El lote se identifica por el `lot_number` de su OP más la presentación.

### 2.6.3 `finished_product_batch_stocks`

Stock de cada lote de producto terminado por bodega.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `finished_product_batch_id` | BIGINT |  | FK → `finished_product_batches` (CASCADE) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `quantity` | INTEGER |  |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (finished_product_batch_id, warehouse_id)` · `CHECK (quantity >= 0)`, solo PostgreSQL

### 2.6.4 `finished_inventory_movements`

Movimientos de producto terminado (libro contable: inmutable).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `product_variant_id` | BIGINT | sí | FK → `product_variants` (RESTRICT) |
| `warehouse_id` | BIGINT |  | FK → `warehouses` (RESTRICT) |
| `production_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT). En una entrada «Producción», la OP que fabricó el lote; en una salida «Transformación», la OP que lo consumió como ingrediente (esa no se puede devolver a mano) |
| `type` | VARCHAR(255) |  |  |
| `reason` | VARCHAR(50) |  | `FinishedInventoryMovementReason`. «Producción» y «Transformación» las escribe solo completar una OP; las «Transformación» manuales anteriores conservan su motivo |
| `quantity` | INTEGER |  |  |
| `movement_date` | DATE |  | fecha de planta del movimiento; no futura (`PlantDate`) |
| `notes` | TEXT | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `cost_price` | DECIMAL(16,4) | sí |  |
| `finished_product_batch_id` | BIGINT |  | FK → `finished_product_batches` (RESTRICT) |

Índices: `production_order_id` (detalle de la OP) · `finished_product_batch_id` (devoluciones de un lote).

Restricciones: `CHECK (quantity > 0)`, solo PostgreSQL.

## 2.7 QR

### 2.7.1 `qr_codes`

QR por orden de producción para la landing pública.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `production_order_id` | BIGINT |  | FK → `production_orders` (CASCADE); UNIQUE |
| `token` | VARCHAR(100) |  | UNIQUE |
| `url` | VARCHAR(500) |  |  |
| `is_active` | BOOLEAN |  | default `true` |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.7.2 `qr_documents`

Documentos asociados al QR.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `qr_code_id` | BIGINT |  | FK → `qr_codes` (CASCADE) |
| `document_type` | VARCHAR(255) |  |  |
| `file_name` | VARCHAR(255) |  |  |
| `file_path` | VARCHAR(500) |  |  |
| `file_size` | BIGINT |  | default `0` |
| `mime_type` | VARCHAR(100) |  | default `application/pdf` |
| `version` | INTEGER |  | default `1` |
| `is_current` | BOOLEAN |  | default `true` |
| `uploaded_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

## 2.8 Comercial

### 2.8.1 `clients`

Clientes.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `business_name` | VARCHAR(255) |  |  |
| `nit` | VARCHAR(255) | sí | UNIQUE (varios NULL no chocan). Texto con los espacios colapsados |
| `contact_name` | VARCHAR(255) | sí |  |
| `phone` | VARCHAR(255) | sí |  |
| `shipping_address` | VARCHAR(255) | sí |  |
| `is_active` | BOOLEAN |  | default `true` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.8.2 `quotations`

Cotizaciones (COT-YYYY-XXXX). Se cancelan por estado, nunca se eliminan.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `client_id` | BIGINT |  | FK → `clients` (RESTRICT) |
| `client_business_name` | VARCHAR(255) | sí |  |
| `client_nit` | VARCHAR(255) | sí |  |
| `client_contact_name` | VARCHAR(255) | sí |  |
| `client_phone` | VARCHAR(255) | sí |  |
| `quotation_number` | INTEGER |  | UNIQUE |
| `technology` | VARCHAR(255) | sí |  |
| `line` | VARCHAR(255) | sí |  |
| `thickness_mils` | VARCHAR(255) | sí |  |
| `application_method` | VARCHAR(255) | sí |  |
| `quotation_date` | DATE | sí | fecha de planta de la cotización; no futura (`PlantDate`); vacía al crear → hoy en planta |
| `validity_days` | SMALLINT | sí |  |
| `payment_method` | VARCHAR(255) | sí |  |
| `delivery_time` | VARCHAR(255) | sí |  |
| `area` | VARCHAR(255) | sí |  |
| `notes` | TEXT | sí |  |
| `subtotal` | DECIMAL(16,4) |  |  |
| `iva_percentage` | DECIMAL(5,2) |  |  |
| `iva_amount` | DECIMAL(16,4) |  |  |
| `total` | DECIMAL(16,4) |  |  |
| `status` | VARCHAR(20) |  | default `draft` |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `convert_to_order_id` | BIGINT | sí | FK → `sales_orders` (RESTRICT); UNIQUE |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 2.8.3 `quotation_items`

Ítems de cada cotización.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `quotation_id` | BIGINT |  | FK → `quotations` (RESTRICT) |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `product_variant_id` | BIGINT |  | FK → `product_variants` (RESTRICT) |
| `type` | VARCHAR(20) | sí |  |
| `description` | VARCHAR(255) | sí |  |
| `color` | VARCHAR(100) | sí |  |
| `quantity` | INTEGER |  |  |
| `list_unit_price` | DECIMAL(16,4) |  |  |
| `price_adjustment_pct` | DECIMAL(5,2) |  | default `0` |
| `unit_price` | DECIMAL(16,4) |  |  |
| `subtotal` | DECIMAL(16,4) |  |  |
| `sort_order` | INTEGER |  | default `0` |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `product_variant_id` (historial de la presentación en la ficha de producto).

### 2.8.4 `sales_orders`

Pedidos de venta. Se cancelan por estado, nunca se eliminan. Todo pedido nace «Por aprobar» (`pending_approval`):
quien tiene `sales_orders.approve` lo aprueba (pasa a `pending`) o lo retiene (`on_hold`, con motivo); un retenido se
aprueba después o se cancela. La decisión queda en las columnas `approved_*` y `held_*`: al aprobar un retenido, los
datos de la retención se conservan. Aprobar parcial parte el pedido: lo aprobado se queda en él y lo no aprobado pasa
a un pedido nuevo «Retenido» (`parent_sales_order_id` = el original), con el mismo cliente y creador y la nota como
motivo; sus líneas se mueven (0 aprobado) o se reducen y la diferencia se crea en el nuevo, nunca se borran.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `client_id` | BIGINT |  | FK → `clients` (RESTRICT) |
| `status` | VARCHAR(255) |  | default `pending_approval`; CHECK `sales_orders_status_check` con los valores de `SalesOrderStatus` |
| `required_date` | DATE | sí | fecha requerida por el cliente; al crear o convertir, no antes de hoy en planta (`PlantDate`) |
| `estimated_delivery_date` | DATE | sí | no antes del día de planta en que se creó el pedido (`PlantDate`); la ya guardada se conserva |
| `notes` | TEXT | sí |  |
| `shipping_address` | VARCHAR(255) | sí |  |
| `client_business_name` | VARCHAR(255) | sí |  |
| `client_nit` | VARCHAR(255) | sí |  |
| `client_contact_name` | VARCHAR(255) | sí |  |
| `client_phone` | VARCHAR(255) | sí |  |
| `priority` | VARCHAR(255) |  | default `medium` |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |
| `quotation_id` | BIGINT | sí | FK → `quotations` (RESTRICT); UNIQUE |
| `approved_by` | BIGINT | sí | FK → `users` (RESTRICT); quién aprobó |
| `approved_at` | TIMESTAMP | sí |  |
| `approval_note` | TEXT | sí | nota de la aprobación; obligatoria si es parcial (es el motivo del pedido con el resto) |
| `is_partial_approval` | BOOLEAN |  | default `false`; se guarda y se audita, no se muestra (los enlaces al resto dicen que fue parcial) |
| `held_by` | BIGINT | sí | FK → `users` (RESTRICT); quién lo retuvo |
| `held_at` | TIMESTAMP | sí |  |
| `hold_reason` | TEXT | sí | motivo de la retención |
| `parent_sales_order_id` | BIGINT | sí | FK → `sales_orders` (RESTRICT), con índice; pedido del que salió este como resto de una aprobación parcial. Un resto aprobado parcial otra vez cuelga del segundo, no del primero |

Índices: (`status`, `created_by`) · `created_by` (pedidos por aprobar en cada página; listado de quien ve los suyos).

### 2.8.5 `sales_order_items`

Ítems de cada pedido.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `sales_order_id` | BIGINT |  | FK → `sales_orders` (RESTRICT) |
| `product_id` | BIGINT |  | FK → `products` (RESTRICT) |
| `product_variant_id` | BIGINT | sí | FK → `product_variants` (RESTRICT) |
| `quantity` | INTEGER |  | Solo cambia al aprobar parcial (se reduce a lo aprobado); `sales_order_id` también (pasa al pedido con el resto). Las dos se auditan |
| `color` | VARCHAR(100) | sí | Color que pide el cliente («RAL 3020»): heredado del ítem de la cotización o escrito a mano |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Índices: `sales_order_id` · `product_variant_id` (líneas del pedido; historial de la presentación).

### 2.8.6 `paint_development_requests`

Solicitudes de desarrollo de pintura.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `request_number` | INTEGER |  | UNIQUE |
| `status` | VARCHAR(20) |  | default `draft` |
| `client_name` | VARCHAR(255) |  |  |
| `project_name` | VARCHAR(255) |  |  |
| `responsible` | VARCHAR(255) |  |  |
| `city` | VARCHAR(255) |  |  |
| `sample_due_date` | DATE |  | entrega comprometida de la muestra; no antes de hoy en planta al crear; un borrador conserva la suya (`PlantDate`), pero no se envía a revisión si ya pasó |
| `current_product` | VARCHAR(255) | sí |  |
| `context_payload` | JSONB | sí | respuestas del cuestionario; las de opción cerrada guardan el código (`carbon_steel`), no la etiqueta: las listas viven en `App\Support\PaintDevelopmentOptions` y se validan contra ella (igual en los cuatro bloques) |
| `performance_payload` | JSONB | sí |  |
| `application_payload` | JSONB | sí |  |
| `specifications_payload` | JSONB | sí |  |
| `schema_version` | SMALLINT |  | default `1` |
| `review_notes` | TEXT | sí |  |
| `reviewed_by` | BIGINT | sí | FK → `users` (RESTRICT) |
| `reviewed_at` | TIMESTAMP | sí |  |
| `created_by` | BIGINT |  | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

## 2.9 Alertas

### 2.9.1 `alerts`

Alertas (visibles según el permiso de su tipo).

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `type` | VARCHAR(50) |  |  |
| `raw_material_id` | BIGINT | sí | FK → `raw_materials` (CASCADE) |
| `batch_id` | BIGINT | sí | FK → `inventory_batches` (CASCADE) |
| `production_order_id` | BIGINT | sí | FK → `production_orders` (RESTRICT), con índice. La alerta de sobreconsumo (una por OP) |
| `source_key` | VARCHAR(100) | sí | Origen de la alerta cuando no basta con la MP, el lote o la OP: `recalc:<tipo>:<id>` en los fallos de recálculo. Índice con `is_resolved` |
| `severity` | VARCHAR(255) |  | default `medium` |
| `message` | TEXT |  |  |
| `is_resolved` | BOOLEAN |  | default `false` |
| `resolved_by` | BIGINT | sí | FK → `users` (RESTRICT) |
| `resolved_at` | TIMESTAMP | sí |  |
| `updated_by` | BIGINT | sí | FK → `users` (RESTRICT) |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

## 3. Autenticación, auditoría, permisos e infraestructura

Tablas de Laravel y de paquetes (Fortify, Spatie Activity Log, Spatie Permission, cola y caché).

### 3.1 `users`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(255) |  |  |
| `email` | VARCHAR(255) |  | UNIQUE |
| `phone` | VARCHAR(255) | sí |  |
| `job_title` | VARCHAR(255) | sí |  |
| `email_verified_at` | TIMESTAMP | sí |  |
| `password` | VARCHAR(255) |  |  |
| `is_active` | BOOLEAN |  | default `true` |
| `signature_path` | VARCHAR(255) | sí |  |
| `last_login_at` | TIMESTAMP | sí |  |
| `remember_token` | VARCHAR(100) | sí |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 3.2 `password_reset_tokens`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `email` | VARCHAR(255) |  |  |
| `token` | VARCHAR(255) |  |  |
| `created_at` | TIMESTAMP | sí |  |

### 3.3 `activity_logs`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `log_name` | VARCHAR(255) | sí |  |
| `description` | TEXT |  |  |
| `subject_type` | VARCHAR(255) | sí |  |
| `subject_id` | BIGINT | sí |  |
| `event` | VARCHAR(255) | sí |  |
| `causer_type` | VARCHAR(255) | sí |  |
| `causer_id` | BIGINT | sí |  |
| `attribute_changes` | JSON | sí |  |
| `properties` | JSON | sí |  |
| `batch_uuid` | UUID | sí |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

### 3.4 `cache`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `key` | VARCHAR(255) |  |  |
| `value` | TEXT |  |  |
| `expiration` | INTEGER |  |  |

### 3.5 `cache_locks`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `key` | VARCHAR(255) |  |  |
| `owner` | VARCHAR(255) |  |  |
| `expiration` | INTEGER |  |  |

### 3.6 `jobs`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `queue` | VARCHAR(255) |  |  |
| `payload` | TEXT |  |  |
| `attempts` | SMALLINT |  |  |
| `reserved_at` | INTEGER | sí |  |
| `available_at` | INTEGER |  |  |
| `created_at` | INTEGER |  |  |

### 3.7 `job_batches`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | VARCHAR(255) |  | PK |
| `name` | VARCHAR(255) |  |  |
| `total_jobs` | INTEGER |  |  |
| `pending_jobs` | INTEGER |  |  |
| `failed_jobs` | INTEGER |  |  |
| `failed_job_ids` | TEXT |  |  |
| `options` | TEXT | sí |  |
| `cancelled_at` | INTEGER | sí |  |
| `created_at` | INTEGER |  |  |
| `finished_at` | INTEGER | sí |  |

### 3.8 `failed_jobs`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `uuid` | VARCHAR(255) |  | UNIQUE |
| `connection` | TEXT |  |  |
| `queue` | TEXT |  |  |
| `payload` | TEXT |  |  |
| `exception` | TEXT |  |  |
| `failed_at` | TIMESTAMP |  | default `CURRENT_TIMESTAMP` |

### 3.9 `permissions`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(255) |  |  |
| `guard_name` | VARCHAR(255) |  |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (name, guard_name)`

### 3.10 `roles`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | BIGINT |  | PK |
| `name` | VARCHAR(255) |  |  |
| `guard_name` | VARCHAR(255) |  |  |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

Restricciones: `UNIQUE (name, guard_name)`

### 3.11 `model_has_permissions`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `permission_id` | BIGINT |  | FK → `permissions` (CASCADE) |
| `model_type` | VARCHAR(255) |  |  |
| `model_id` | BIGINT |  |  |

### 3.12 `model_has_roles`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `role_id` | BIGINT |  | FK → `roles` (CASCADE) |
| `model_type` | VARCHAR(255) |  |  |
| `model_id` | BIGINT |  |  |

### 3.13 `role_has_permissions`

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `permission_id` | BIGINT |  | FK → `permissions` (CASCADE) |
| `role_id` | BIGINT |  | FK → `roles` (CASCADE) |

### 3.14 `notifications`

Avisos personales de la campana (notificaciones de Laravel, canal `database`). Hoy, los de pedidos: por aprobar,
aprobado, retenido y liberado. Cada usuario ve y marca leídos solo los suyos. Crece sin límite: se limpiarán los leídos
antiguos cuando haga falta.

| Columna | Tipo | Nulo | Notas |
| --- | --- | :-: | --- |
| `id` | UUID |  | PK |
| `type` | VARCHAR(255) |  | clase del aviso (`App\Notifications\SalesOrders\…`) |
| `notifiable_type` | VARCHAR(255) |  | siempre `App\Models\User` |
| `notifiable_id` | BIGINT |  | índice con `notifiable_type`; sin FK (relación polimórfica) |
| `data` | TEXT |  | JSON: `sales_order_id`, `kind` y `message` ya armado en español |
| `read_at` | TIMESTAMP | sí | null = sin leer |
| `created_at` | TIMESTAMP | sí |  |
| `updated_at` | TIMESTAMP | sí |  |

## 4. Enums PHP (`app/Enums/`)

Las columnas de estado y tipo se guardan como `VARCHAR` y el modelo las castea a su enum (con `label()` en español).
En PostgreSQL cada una tiene un `CHECK` llamado `{tabla}_{columna}_check` con los valores del enum (SQLite no los
garantiza). `EnumCheckConstraintsTest` comprueba que coincidan y que toda columna con cast a un enum tenga el suyo. Agregar o quitar un caso exige una migración nueva que quite y vuelva a crear el
`CHECK` (quitar un caso, además, reasignar antes las filas que lo usan). Por qué unas migraciones usan `->enum()` y
otras `->string()` con el CHECK aparte, cuándo usar enum o catálogo y cómo se construye un enum: `STANDARDS.md` §6c.

| Enum | Columna(s) | Valores |
| --- | --- | --- |
| `AlertType` | `alerts.type` | low_stock, upcoming_expiration, price_variation, paint_development_request, overconsumption, recalculation_failure, sicoq |
| `AlertSeverity` | `alerts.severity` | low, medium, high |
| `WarehouseType` | `warehouses.type` | factory, storage |
| `RawMaterialType` | `raw_material_categories.type` | chemical, container, label, secondary_packaging |
| `InventoryMovementType` | `inventory_movements.type`, `finished_inventory_movements.type` | entry, exit |
| `FinishedInventoryMovementReason` | `finished_inventory_movements.reason` | production, return, adjustment, sale, sample, transfer, transformation, deterioration |
| `ProductionOrderStatus` | `production_orders.status` | pending, in_progress, pending_review, completed, cancelled |
| `RemnantStatus` | `production_remnants.status` | available, partially_consumed, consumed |
| `RemnantMovementType` | `production_remnant_movements.type` | birth, consumption, write_off, correction, opened_unit |
| `ProductionOrderProductLineOrigin` | `production_order_product_lines.origin` | formula, added |
| `QrDocumentType` | `qr_documents.document_type`, `product_documents.document_type` | technical_data_sheet, safety_data_sheet, quality_certificate (este último solo en `qr_documents`) |
| `FormulaLineCostingBasis` | `formula_details.costing_basis` | bulk, presentation |
| `QuotationStatus` | `quotations.status` | draft, sent, accepted, rejected |
| `QuotationValidity` | `quotations.validity_days` | 30, 45, 60 |
| `QuotationItemType` | `quotation_items.type` | primer, self_priming, topcoat, intermediate_coat, reducer |
| `PaymentMethod` | `quotations.payment_method` | cash, credit |
| `SalesOrderStatus` | `sales_orders.status` | pending_approval, on_hold, pending, in_progress, ready, delivered, cancelled |
| `SalesOrderPriority` | `sales_orders.priority` | low, medium, high |
| `PaintDevelopmentRequestStatus` | `paint_development_requests.status` | draft, submitted, in_review, approved, rejected |

Enums sin columna propia: `SystemRole` (nombres de `roles.name` de los roles del sistema), `Permission` y
`PermissionModule` (catálogo de `permissions.name`, ver `MATRIZ_RBAC.md`). El dashboard no tiene perfiles: sus bloques
se deciden por permiso (`DashboardService`).

## 5. Notas de implementación

- Las migraciones originales se editan mientras no haya producción (las bases se recrean con `migrate:fresh --seed`).
  Desde producción, todo cambio de esquema va en una migración nueva.
- Consecutivos (`production_orders.order_number`, `quotations.quotation_number`) generados con
  `pg_advisory_xact_lock` en PostgreSQL.
- La autoría en `activity_logs` (`causer_type`/`causer_id`) es la única relación sin clave foránea.
- Todos los modelos usan el atributo `#[Fillable]` y anotaciones `@property`.
