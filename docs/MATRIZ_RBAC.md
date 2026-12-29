# 🛡️ Matriz de Control de Accesos y Permisos (RBAC) — v2

> **Estado:** borrador para cerrar la tarea 2.1 · **Fecha:** 2026-09-11
> **Fuente de verdad:** esta matriz define el comportamiento objetivo. Los permisos actuales se generaron
> con vibe coding y **no son un contrato**; donde la matriz y el código difieren, gana la matriz
> (ver §6 para las diferencias que habrá que comunicar a los usuarios).
>
> **Instrucciones en Obsidian:** `[x]` activa un permiso, `[ ]` lo deja inactivo. Para añadir un rol, agrega
> una columna; para añadir un permiso, agrega una fila.
>
> **Leyenda de la columna Descripción:**
> 🔁 cambié tu valor (motivo al lado) · ⚠️ cambia respecto a lo que el software hace hoy · ❓ decisión pendiente (§7)

---

## 0. Quién es quién en Pintech

| Rol | Quién es en la empresa | Consecuencia para la matriz |
| --- | --- | --- |
| **SuperAdmin** | Soporte / tecnología | Todos los permisos vía seeder (sin `Gate::before`). Único que gestiona roles, catálogos, auditoría y borrados físicos. |
| **Admin** | La jefa de la empresa **y** jefa de producción | Conserva el control del catálogo técnico: fórmulas, productos, costos, cancelaciones y revisiones sensibles. |
| **Producción** | Auxiliares y ayudantes de la jefa | Ejecutan y supervisan en planta (crear, operar, revisar y completar órdenes), pero no definen fórmulas ni productos. |
| **Operador** | Personal de planta | Ejecuta las órdenes. |
| **Comercial** | Ventas | Clientes, cotizaciones, pedidos y solicitudes de desarrollo. Ve precios, nunca costos. |
| **Coordinación comercial** | La encargada de cartera: valida que el cliente esté al día antes de que un pedido pase a la planta (antes, en el punto de venta de Cali). En rango, sigue a la jefa y al jefe | Todo lo de Comercial, más ver todas las cotizaciones y pedidos, editar pedidos y clientes, cambiar el estado de pedidos, despachar producto terminado, gestionar documentos de producto, ver alertas y **aprobar o retener pedidos**. Nunca ve costos, fórmulas, OP ni materias primas. |

**Regla de asignación:** un rol por usuario, sin permisos directos por usuario en esta fase. Si alguien necesita otra
combinación, se crea un rol nuevo.

---

## 1. Convenciones

- **Formato de la key:** `modulo.accion`, snake_case, en inglés (`products.deactivate`, no `products.desactive`).
- **`view_own` y `view_all`:** en los módulos con dueño (cotizaciones, pedidos, desarrollo de pinturas) no existe un
  `view` a secas. `view_own` = ver los registros propios (`created_by = yo`); `view_all` = ver los de todos (incluye los
  propios). Para entrar al módulo basta con tener uno de los dos. Las acciones sobre registros ajenos (editar, cambiar
  estado, convertir) exigen además `view_all`. Los módulos sin dueño (productos, alertas…) siguen usando `view`.
- **Granularidad:** un permiso = una capacidad que el negocio querría poder apagar por separado. No un permiso por endpoint.

## 2. Principios de diseño (aplican a toda la matriz)

1. **Un costo es un costo.** Un único permiso, `costs.view`, controla la visibilidad de costos en **todo** el sistema:
   página de costos, columnas de costo en materias primas y productos, costo de remanentes, preview de costos de la orden
   y costos en PDF/Excel de órdenes. Así ningún módulo puede filtrar costos por olvidarse de su propio `view_costs`.
2. **Precio ≠ costo.** El *costo* es lo que le cuesta a Pintech producir (materia prima, envase, CIF). El *precio* es lo
   que paga el cliente. Comercial ve precios (los necesita para cotizar), pero **nunca** ve costos ni márgenes.
   Ejemplo real: `PriceListService` ya muestra los precios a comercial y oculta los costos si no es admin.
   **Ojo con los nombres de columna:** `current_price` de productos y presentaciones es el *precio interno*
   (costo × (1 + CIF %)) y cuenta como costo, igual que `sales_margin`; el precio de venta es `sales_price`, calculado en
   servidor. En materias primas, `current_price`, `previous_price` y el `unit_price` de los lotes también son costo.
3. **Admin desactiva, SuperAdmin elimina.** Donde existe `deactivate`, el borrado físico queda solo para SuperAdmin
   y **solo si el registro está intacto** (sin relaciones). Si tiene historial, la eliminación se niega y se ofrece desactivar.
4. **Los documentos transaccionales no se eliminan, se cancelan.** Órdenes de producción, pedidos y cotizaciones
   tienen un estado `cancelled`/`rejected`; borrarlos rompería la trazabilidad y dejaría huecos en el consecutivo.
5. **Los movimientos de inventario son inmutables.** Movimientos MP y PT no se editan ni se eliminan; un error se
   corrige con un movimiento compensatorio registrado a mano, con una nota. (Sin acción "Revertir": decisión del
   2026-09-21, ver §5.)
6. **Permiso ≠ regla de estado.** El permiso dice *"este rol puede completar órdenes"*; la regla de estado dice
   *"esta orden está en un estado completable"*. Las reglas de estado y de dueño **no** son permisos (§4).

---

## 3. Matriz

| Módulo | Permiso (key) | SuperAdmin | Admin | Producción | Operador | Comercial | Coord. comercial | Descripción |
| :-- | :-- | :-: | :-: | :-: | :-: | :-: | :-: | :-- |
| **Dashboard** | `dashboard.view` | [x] | [x] | [x] | [x] | [x] | [x] | Las tarjetas se muestran según los permisos de cada módulo (ver §5, Dashboard). |
| **Usuarios** | `users.view` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Listado de personal. |
| | `users.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Crear empleado asignando rol. |
| | `users.edit` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Datos, firma, activar/desactivar (`is_active`) y poner una contraseña nueva a otro usuario (la propia, en el perfil). |
| | `users.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Borrado físico solo si el usuario está intacto; si tiene actividad → desactivar. ⚠️ hoy Admin puede borrar. |
| | `users.manage_roles` | [x] | [x]\* | [ ] | [ ] | [ ] | [ ] | \*Admin asigna admin/producción/comercial/operador. `super-admin` nunca aparece para Admin (filtrado en servidor). |
| **Roles** | `roles.view` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Exclusivo de SuperAdmin. |
| | `roles.create` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Exclusivo de SuperAdmin. |
| | `roles.edit` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Incluye asignar permisos al rol. |
| | `roles.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Los 6 roles del sistema no se pueden eliminar ni renombrar. No se elimina un rol con usuarios asignados. |
| **Auditoría** | `audit_logs.view` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy lo ve Admin (vía `Gate::define('view-audit-logs')`). |
| **Catálogos** (Configuración) | `catalogs.view` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Unidades de medida, categorías de producto y de materia prima, tipos de termoencogido y proveedores. Los `<select>` de los formularios **no** requieren este permiso. |
| | `catalogs.create` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | CRUDs de la Fase 3 (3.1, 3.2). Viven en el menú Configuración. |
| | `catalogs.edit` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | |
| | `catalogs.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Solo si nadie usa el valor; si no, desactivar. |
| | `suppliers.manage` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | 🆕 Crear, editar, desactivar y eliminar proveedores, en Configuración → Catálogos (la pestaña se ve con `catalogs.view`, del que depende). No es reservado: a diferencia de `catalogs.*`, también lo tiene Admin, que registra las entradas de materia prima. La ficha del movimiento de MP muestra el nombre del proveedor a quien ve movimientos, sin NIT ni contacto. |
| **Productos** | `products.view` | [x] | [x] | [x] | [ ] | [x] | [x] | |
| | `products.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy Producción puede crear. Cambio intencional (§0). |
| | `products.edit` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy Producción puede editar; cambio intencional (§0). Cambiar CIF % o umbral de precio exige además `costs.update`. |
| | `products.deactivate` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | 🔁 corregido el typo `desactive`. |
| | `products.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Solo si está intacto. ⚠️ hoy Admin puede, y **sin comprobar relaciones**. |
| | `products.manage_variants` | [x] | [x] | [x] | [ ] | [ ] | [ ] | Presentaciones, dentro de la página del producto (no tendrán página propia). |
| | `products.manage_documents` | [x] | [x] | [ ] | [ ] | [ ] | [x] | Subir y eliminar fichas técnicas y hojas de seguridad. |
| | `products.download_documents` | [x] | [x] | [x] | [ ] | [x] | [x] | 🆕 Hoy lo hace cualquiera que vea el producto; se separa de `manage_documents`. |
| **Costos** | `costs.view` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | 🆕 alcance global (principio 1): sustituye a `products.view_costs`, `raw_materials.view_costs` y `production_orders.preview_costs`, y oculta el costo de remanentes. Con `raw_materials.view`, también el «Inventario valorizado» de MP y su descarga a Excel (`raw-material-valuation.*`). |
| | `costs.update` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Margen de venta (solo en la lista de precios), CIF % y umbral de precio (en el formulario de producto). También el precio manual de las materias primas sin control de inventario y el interruptor «Controla inventario» (ver `raw_materials.edit`). **Exige `price_lists.view`** (2026-11-30): el margen se edita en la lista de precios. |
| **Fórmulas** | `formulas.view` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy Producción ve, crea y edita fórmulas. Cambio intencional (§0). |
| | `formulas.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ |
| | `formulas.edit` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ |
| | `formulas.activate` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Activar y desactivar cada versión (varias activas por producto) y elegir la de referencia de precio («Usar para el precio»). |
| | `formulas.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Solo si ninguna orden la usó. ⚠️ hoy Admin puede. |
| **Materias primas** | `raw_materials.view` | [x] | [x] | [x] | [ ] | [ ] | [ ] | Sin costos salvo `costs.view`. También la descarga «Existencias por lote», que nunca lleva costos. |
| | `raw_materials.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Crearla **sin control de inventario** exige además `costs.update`: su precio se escribe a mano y entra en los costos. |
| | `raw_materials.edit` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Cambiar «Controla inventario» (en cualquier sentido) o el precio manual exige además `costs.update`. Hoy los dos permisos van juntos en los roles del sistema; la regla aplica a roles personalizados. |
| | `raw_materials.deactivate` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | 🆕 Se separa de `delete`. Se niega si hay lotes con stock. |
| | `raw_materials.reactivate` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | |
| | `raw_materials.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Borrado físico solo si no tiene lotes, movimientos, fórmulas ni órdenes. |
| | `raw_materials.receive_sicoq_alerts` | [x] | [x] | [x] | [ ] | [ ] | [ ] | 🆕 Recibe el aviso «Registrar en SICOQ» de cada movimiento de una sustancia controlada (entrada, salida, consumo de OP o termoencogido), con la cantidad y el saldo que queda. Exige `alerts.resolve`: quien lo recibe lo marca como registrado. A diferencia de §8.10, **sí cuenta** en la regla contra la escalada: da acceso a un tipo de alerta. |
| **Órdenes de producción** | `production_orders.view` | [x] | [x] | [x] | [x] | [ ] | [ ] | 🔁 Comercial `[ ]` (§7.3). Sin costos salvo `costs.view`. |
| | `production_orders.create` | [x] | [x] | [x] | [ ] | [ ] | [ ] | También corrige el **color** de la orden mientras está abierta (pendiente, en curso o en revisión): quien lo escribe al crear puede corregirlo. Al completar se congela (3.4). |
| | `production_orders.operate` | [x] | [x] | [x] | [x] | [ ] | [ ] | Iniciar, ajustes de línea, plan de empaque y saldos de PT a usar. Los saldos se agregan y se quitan con la orden pendiente o en curso; en revisión, solo quien puede revisarla, como los ajustes de línea (D-OPX1, §8.9). |
| | `production_orders.submit_for_review` | [x] | [x] | [x] | [x] | [ ] | [ ] | ⚠️ hoy solo Operador puede enviar a revisión. |
| | `production_orders.reject_review` | [x] | [x] | [x] | [ ] | [ ] | [ ] | |
| | `production_orders.complete` | [x] | [x] | [x] | [ ] | [ ] | [ ] | Descuenta inventario FIFO. |
| | `production_orders.cancel` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Botón «Cancelar orden» del detalle (D-OPX2): solo con la orden pendiente o en curso (`ProductionOrderStatus::cancellable()`), con motivo obligatorio de 10 a 1.000 caracteres. Los saldos planeados en la orden no se habían descontado (se descuentan al completar), así que no hay nada que devolver; solo los descontados antes de que los saldos se planearan quedan escritos en la nota de cancelación. **Una orden no se elimina** (principio 4). |
| | `production_orders.export` | [x] | [x] | [x] | [x] | [ ] | [ ] | PDF + Excel juntos. Los costos del archivo dependen de `costs.view`. |
| | `production_orders.print_labels` | [x] | [x] | [x] | [ ] | [ ] | [ ] | Estampita de lote (DYMO) de una presentación del plan de envasado, en cualquier estado menos cancelada; las copias se eligen al imprimir. La primera impresión crea el QR de la orden; no reactiva un QR desactivado. |
| **Remanentes** | `production_remnants.view` | [x] | [x] | [x] | [x] | [ ] | [ ] | Listado, detalle e historial de cada saldo (nacimiento, consumos en OP, bajas y correcciones). El costo por galón solo con `costs.view`. |
| | `production_remnants.adjust` | [x] | [x] | [x] | [x] | [ ] | [ ] | 🆕 «Ajustar saldos»: dar de baja un saldo (queda en 0 kg) y corregir sus kilos a lo pesado, para arriba o para abajo, siempre con nota de 10 a 1.000 caracteres. No baja de lo planeado en órdenes abiertas. Requiere `production_remnants.view`. No es reservado (§8.11). |
| **Termoencogido** | `shrink_wraps.view` | [x] | [x] | [x] | [x] | [ ] | [ ] | 🆕 (3.8) Listado y detalle de los registros de termoencogido. El costo (gasto general) solo con `costs.view`. |
| | `shrink_wraps.create` | [x] | [x] | [x] | [x] | [ ] | [ ] | 🆕 (3.8) Registrar un termoencogido: OP completada, tipo y aplicaciones; descuenta el empaque secundario de la bodega de la OP. Inmutable: no existen `edit` ni `delete` (un error se corrige con un movimiento opuesto). |
| | `shrink_wrap_types.manage` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | 🆕 (3.8) Crear, editar, desactivar y eliminar los tipos de termoencogido y su receta, en Configuración → Catálogos (la pestaña se ve con `catalogs.view`, del que depende). No es reservado: a diferencia de `catalogs.*`, también lo tiene Admin. |
| **Movimientos MP** | `inventory_movements.view` | [x] | [x] | [x] | [x] | [ ] | [ ] | ⚠️ hoy Operador no los ve. Con `raw_materials.view`, también la pestaña «Kardex» de la ficha de MP y su descarga a Excel: los costos y valores solo con `costs.view`; la OP y el termoencogido enlazan solo con `production_orders.view` y `shrink_wraps.view`. También, con `raw_materials.view`, la descarga «Movimiento del mes»: el precio de las compras, solo con `costs.view`. |
| | `inventory_movements.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy Producción puede crear. Inmutables: no existen `edit` ni `delete` (principio 5). |
| **Inventario PT** | `finished_inventory.view` | [x] | [x] | [x] | [x] | [x] | [x] | ⚠️ hoy Operador no lo ve. Sin precios; el costo de traslado de cada lote solo con `costs.view` (principio 1) y la OP del lote enlaza solo con `production_orders.view`. Muestra todas las bodegas activas, como el stock de la lista de precios: las asignadas solo limitan los movimientos. |
| | `finished_inventory_movements.view` | [x] | [x] | [x] | [ ] | [ ] | [x] | 🔁 key renombrada (`finished_inventory.movements.view` → dos segmentos, como el resto). Solo los de sus bodegas asignadas, también las inactivas (§4). |
| | `finished_inventory_movements.create` | [x] | [x] | [x] | [ ] | [ ] | [x] | Inmutables (ya lo son hoy). Solo en sus bodegas asignadas activas; el destino de un traslado es cualquiera activa (§4). |
| **Cotizaciones** | `quotations.view_own` | [x] | [x] | [ ] | [ ] | [x] | [x] | Solo las propias (`created_by`). |
| | `quotations.view_all` | [x] | [x] | [ ] | [ ] | [ ] | [x] | |
| | `quotations.create` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| | `quotations.edit` | [x] | [x] | [ ] | [ ] | [x] | [x] | Solo en borrador. |
| | `quotations.update_status` | [x] | [x] | [ ] | [ ] | [x] | [x] | Se bloquea una vez convertida en pedido. |
| | `quotations.convert_to_order` | [x] | [x] | [ ] | [ ] | [x] | [x] | Solo si está aceptada y no se convirtió antes. |
| | `quotations.export_pdf` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| **Pedidos de venta** | `sales_orders.view_own` | [x] | [x] | [x] | [ ] | [x] | [x] | Solo los propios (`created_by`). |
| | `sales_orders.view_all` | [x] | [x] | [x] | [ ] | [ ] | [x] | |
| | `sales_orders.create` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| | `sales_orders.edit` | [x] | [x] | [ ] | [ ] | [ ] | [x] | Contacto, dirección, prioridad, fecha y notas, y los productos (producto, presentación, cantidad y color). **Solo mientras no arranca: «Por aprobar», «Retenido» o «Pendiente»** (así quien aprueba corrige la dirección o la prioridad antes de aprobar); en cuanto arranca queda congelado. Cambiar los productos de un pedido «Pendiente» lo devuelve a «Por aprobar». |
| | `sales_orders.edit_own` | [x] | [x] | [ ] | [ ] | [x] | [x] | 🆕 (2026-11-30) Editar **sus propios** pedidos (datos y productos) **solo antes de la aprobación** («Por aprobar» o «Retenido»). **Nunca la fecha estimada de entrega**: es la respuesta de la planta y de coordinación al cliente (solo `sales_orders.edit`). Admin y coordinación lo tienen para conservar todo lo de Comercial, pero ya editan más con `sales_orders.edit`. |
| | `sales_orders.update_status` | [x] | [x] | [x] | [ ] | [ ] | [x] | 🔁 Producción `[x]` (confirmado): es quien sabe cuándo el pedido pasa a `in_progress`/`ready` (hoy ya lo hace). Un pedido «Por aprobar» no tiene transiciones (solo sale aprobándolo o reteniéndolo); uno «Retenido» solo se cancela, y eso exige además `sales_orders.approve` (cancelar por cartera es decisión comercial, no de la planta). |
| | `sales_orders.approve` | [x] | [x] | [ ] | [ ] | [ ] | [x] | 🆕 Aprobar (total, o parcial con nota obligatoria) un pedido «Por aprobar» o «Retenido», y retener con motivo uno «Por aprobar». Depende de `view_all`: decide sobre pedidos ajenos. |
| | `sales_orders.receive_approval_requests` | [x] | [ ] | [ ] | [ ] | [ ] | [x] | 🆕 Recibe el aviso «por aprobar» de cada pedido nuevo. **Solo elige destinatarios**: no abre ninguna pantalla ni permite ninguna acción (§8.10). SuperAdmin lo tiene por regla. Depende de `view_all`: sin él, el enlace del aviso daría 403. |
| **Clientes** | `clients.view` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| | `clients.create` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| | `clients.edit` | [x] | [x] | [ ] | [ ] | [ ] | [x] | |
| | `clients.deactivate` | [x] | [x] | [ ] | [ ] | [ ] | [x] | 🆕 Casilla "Cliente activo" al editar (`POLITICA_ELIMINACION.md`). Un cliente inactivo no aparece en cotizaciones ni pedidos nuevos; los abiertos siguen su curso. |
| | `clients.delete` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Borrado físico solo si no tiene cotizaciones ni pedidos (`POLITICA_ELIMINACION.md`). |
| **Listas de precios** | `price_lists.view` | [x] | [x] | [ ] | [ ] | [x] | [x] | Comercial ve precios; los costos solo con `costs.view`. |
| **Desarrollo de pinturas** | `paint_development_requests.view_own` | [x] | [x] | [ ] | [ ] | [x] | [x] | Solo las propias (`created_by`). ⚠️ hoy Producción las ve todas; se retira: solo la jefa recibe y revisa estas solicitudes. |
| | `paint_development_requests.view_all` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ |
| | `paint_development_requests.create` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| | `paint_development_requests.edit` | [x] | [x] | [ ] | [ ] | [x] | [x] | Solo en borrador. |
| | `paint_development_requests.submit` | [x] | [x] | [ ] | [ ] | [x] | [x] | También «Guardar y enviar» al crear o editar (sin él, solo se guarda en borrador) y pasar un borrador a «Enviada» desde «Cambiar estado». |
| | `paint_development_requests.update_status` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | En revisión → aprobada/rechazada. ⚠️ hoy lo hace Producción; pasa a solo Admin. |
| | `paint_development_requests.export_pdf` | [x] | [x] | [ ] | [ ] | [x] | [x] | |
| **Alertas** | `alerts.view` | [x] | [x] | [x] | [ ] | [ ] | [x] | Incluye la campana de notificaciones de la cabecera. |
| | `alerts.resolve` | [x] | [x] | [x] | [ ] | [ ] | [ ] | Producción lo tiene desde el 2026-12-01: marca como registrados los avisos de SICOQ (y resuelve las demás alertas que ve). |
| **Códigos QR** | `qr_codes.view` | [x] | [x] | [x] | [ ] | [x] | [x] | ⚠️ hoy Comercial no los ve. La landing pública (`{QR_HOST}/{token}`, dominio propio) no requiere sesión. La imagen del QR de la OP pide `production_orders.view`. |
| | `qr_codes.update` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | ⚠️ hoy Producción puede editar. |
| | `qr_codes.manage_documents` | [x] | [x] | [x] | [ ] | [ ] | [ ] | 🆕 Subir el certificado de calidad de una orden completada y eliminar sus versiones. |
| **Bodegas** | `warehouses.view` | [x] | [x] | [x] | [ ] | [x] | [x] | Solo las bodegas asignadas. |
| | `warehouses.view_all` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Todas las bodegas, también en el selector de bodega de la cabecera. |
| | `warehouses.create` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | |
| | `warehouses.edit` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | Incluye activar/desactivar. |
| | `warehouses.assign_users` | [x] | [x] | [ ] | [ ] | [ ] | [ ] | |
| | `warehouses.delete` | [x] | [ ] | [ ] | [ ] | [ ] | [ ] | Solo si está intacta. ⚠️ hoy Admin puede. |

**Total: 96 permisos en 22 módulos.** Por rol: SuperAdmin 96 · Admin 82 · Producción 30 · Operador 11 · Comercial 23 ·
Coordinación comercial 35.
(La v1 tenía 83. Entran 6: los 4 de catálogos, `products.download_documents` y `raw_materials.deactivate`.
Salen 5: ver §6. `products.desactive` solo se renombra, igual que los `view` de módulos con dueño → `view_own`.)
(3.8, termoencogido: entran `shrink_wrap_types.manage`, `shrink_wraps.view` y `shrink_wraps.create`, módulo Termoencogido.)
(Proveedores: entra `suppliers.manage`, módulo Catálogos.)
(Aprobación de pedidos: entran `sales_orders.approve` y `sales_orders.receive_approval_requests`, módulo Pedidos, y el
rol del sistema «Coordinación comercial» (`commercial-coordination`): los 22 de Comercial, 10 más y los 2 nuevos. Para
registrar movimientos de PT necesita bodegas asignadas: al crear su usuario se le asigna su bodega.)

---

## 4. Reglas de estado y de dueño (NO son permisos)

Viven en las policies/Actions junto al permiso, nunca en la matriz. Se listan aquí para que no se pierdan al migrar.

| Regla | Dónde vive hoy |
| --- | --- |
| Nadie edita, desactiva, elimina ni le cambia la contraseña a un usuario con permisos que él no tiene (así, Admin no toca a un SuperAdmin) | `UserPolicy` (`User::holdsAllPermissions`) |
| Nadie asigna un rol con permisos que él no tiene | `AssignableRoleService` |
| Nadie puede desactivarse, eliminarse ni quitarse el rol a sí mismo | `UpdateUserAction` y `DeleteUserAction` |
| Siempre debe quedar al menos un SuperAdmin activo (única regla ligada a un rol) | `LastSuperAdminGuard`, al editar y al eliminar |
| Cotización: editar solo en `draft`; cambiar estado bloqueado si ya se convirtió; convertir solo si `accepted` | `QuotationPolicy` |
| Registros con dueño: sin `view_all` solo se actúa sobre los propios | `scopeVisibleTo` en `Quotation`, `SalesOrder`, `PaintDevelopmentRequest` |
| Orden: `operate` solo en `in_progress`/`pending_review` (los saldos, también en `pending`); `complete` solo en `pending_review` (toda orden se revisa antes de completarse); `reject_review` solo en `pending_review` | `ProductionOrderPolicy` |
| Orden en `pending_review`: **solo quien puede revisar** (`complete`) sigue operando | Hoy: `hasRole('operador')` → se reescribe sin rol |
| Orden: agregar o quitar un saldo de PT en `pending` o `in_progress`; en `pending_review`, solo quien puede revisar (§8.9) | `ProductionOrderPolicy::planRemnant` |
| Orden: toda escritura en una orden abierta bloquea la fila y vuelve a evaluar la habilidad con el estado bloqueado (el estado pudo cambiar mientras esperaba) | `ProductionOrderLock` |
| Pedido: todo pedido nace «Por aprobar» (`pending_approval`), también el que viene de una cotización | `SalesOrderController::store`, `ConvertQuotationToOrderAction` |
| Pedido: `edit` en «Por aprobar», «Retenido» o «Pendiente»; las transiciones de estado siguen `SalesOrderStatus::nextTransitions()` («Por aprobar» no tiene ninguna; «Retenido» solo pasa a cancelado, y solo con `sales_orders.approve`) | `SalesOrderPolicy::update/updateStatus`, `UpdateSalesOrderStatusRequest` |
| Pedido: aprobar en «Por aprobar» o «Retenido»; retener solo en «Por aprobar» (con motivo). Aprobar un retenido conserva los datos de la retención | `SalesOrderPolicy::approve/hold` |
| Pedido: aprobar parcial parte el pedido: lo no aprobado pasa a un pedido nuevo retenido, enlazado al original (mismo cliente y creador, la nota como motivo). Exige al menos una unidad aprobada y al menos una que pase al resto | `ApproveSalesOrderAction`, `SalesOrderRemainderSplitter` |
| Pedido: aprobar y retener bloquean la fila y vuelven a evaluar la habilidad con el estado bloqueado; si cambió, error «El pedido ya cambió de estado» | `SalesOrderDecisionLock` |
| Pedido: aprobar y editar productos llevan la huella de las líneas que se veían; si cambiaron (otra edición o una aprobación parcial), error «El pedido cambió mientras lo tenías abierto» y no se guarda nada | `SalesOrder::linesVersion`, `SalesOrderDecisionLock::lockSeen` |
| Movimientos de PT: sin `warehouses.view_all`, solo se ven los de las bodegas asignadas y solo se registra en las activas; el destino de un traslado es libre. Completar una OP no pasa por aquí | `Warehouse::scopeVisibleTo`, `FinishedInventoryMovement::scopeVisibleTo`, `FinishedInventoryMovementPolicy`, `StoreFinishedInventoryMovementRequest` |
| Movimiento MP generado por una orden (`production_order_id`) no se toca | `InventoryMovementPolicy` |
| Desactivar materia prima: se niega si hay lotes con stock | `RemoveRawMaterialAction` (`DeactivationGuardService::rawMaterialBlocker`) |

## 5. Accesos implícitos (sin permiso) y notas de implementación

- **Perfil propio (con su contraseña, que pide la actual) y apariencia:** todo usuario autenticado. **Se elimina la auto-eliminación de cuenta** ✅ (retirada en la 2.2, lote 4)
  (ruta `DELETE settings/profile`); una cuenta solo la desactiva un Admin.
- **Cambio de bodega activa** (`warehouses.set-current`): todo usuario autenticado, pero solo entre sus bodegas asignadas
  (o todas, con `warehouses.view_all`).
- **Dashboard:** no hay permisos `dashboard.*` por bloque. La entrada exige `dashboard.view`. Sin perfiles: cada bloque
  aparece solo con su permiso (`DashboardService`), así un rol con permisos de varias áreas ve todos los suyos. Cifras
  del mes y gráfico de kilos → `production_orders.view`; OP por revisar → `production_orders.complete`; OP abiertas →
  `production_orders.view`; pedidos por aprobar → `sales_orders.approve`; alertas → `alerts.view` (y el permiso de
  cada tipo); cotizaciones (cifras, gráfico y por vencer) → `quotations.view_own|view_all`; pedidos en curso →
  `sales_orders.view_own|view_all`; valor del inventario de MP y de PT → `costs.view`. Sin ningún bloque, un aviso.
  Un rol nuevo nunca recibe un error.
- **Movimientos MP inmutables — ✅ retirado (2026-09-14):** se eliminaron las rutas `inventory-movements.edit/update/destroy`,
  su lógica en `ManualInventoryMovementService` y la página de edición, que era un placeholder desde el commit inicial:
  **la interfaz nunca permitió editar ni borrar**, pero el backend lo aceptaba por petición directa y podía reescribir el
  costo de un lote.
  Un error se corrige con un movimiento compensatorio manual (salida o entrada sobre el mismo lote) y una nota. Se
  descartó (2026-09-21) añadir motivo y una acción "Revertir movimiento": la corrección manual basta.
- **Avisos personales (campana):** todo usuario autenticado ve y marca leídos los suyos, sin permiso (rutas
  `notifications.read` y `notifications.read-all`). Hoy son los de pedidos: «por aprobar» a quien tiene
  `sales_orders.receive_approval_requests`; «aprobado» a quien tiene `production_orders.create`; «retenido» y
  «liberado» (un retenido que se aprueba) a quien creó el pedido. Siempre a usuarios activos y nunca a quien hizo la
  acción. Las alertas siguen bajo `alerts.view`, en la misma campana.
- **Variantes:** siguen dentro de la página del producto. **Esto cambia la tarea 3.3** (ya no tendrán index ni
  páginas propias).

## 6. Diferencias respecto al comportamiento actual

Para comunicar a los usuarios antes de desplegar.

**Pierden acceso**
- **Producción:** crear y editar productos, todo el módulo de fórmulas, crear y editar movimientos MP, resolver
  alertas, editar códigos QR, ver y revisar solicitudes de desarrollo de pinturas.
- **Admin:** eliminar usuarios, productos, fórmulas, materias primas y bodegas (conserva la desactivación);
  ver la auditoría.
- **Todos:** editar y eliminar movimientos MP; eliminar su propia cuenta; ver costos sin `costs.view` (remanentes).

**Ganan acceso**
- **Operador:** ver movimientos MP e inventario PT.
- **Comercial:** ver códigos QR.
- **Admin y Producción:** enviar órdenes a revisión (hoy solo Operador).

**Permisos de la v1 que salen y por qué**

| Permiso v1 | Motivo |
| --- | --- |
| `products.view_costs`, `raw_materials.view_costs`, `production_orders.preview_costs` | Unificados en `costs.view` (principio 1). |
| `sales_orders.delete` | Un pedido se cancela por estado (principio 4). |
| `quotations.delete` | Hoy no tiene ruta. Se rechaza por estado; borrarla dejaría un hueco en el consecutivo. |
| `products.desactive` | Typo → `products.deactivate`. |

**Permisos que propuse en el plan y descarté tras tus notas:** `users.deactivate` y `users.manage_signatures` (se quedan
en `users.edit`), `roles.assign_permissions` (redundante: roles es 100 % SuperAdmin), `alerts.receive_notifications`
(sigue descartado: la campana se muestra a todos y sus avisos personales no dependen de permisos; `alerts.view` solo
decide si se ven las alertas; `sales_orders.receive_approval_requests` **elige destinatarios** de un aviso, no da
visibilidad), `finished_inventory.view_costs` (el costo de traslado de los lotes lo decide `costs.view`, principio 1),
`quotations.view_costs` (quien ve cotizaciones ya puede ver precios), `profile.delete_own` (se elimina la función),
`inventory_movements.edit/delete` (inmutables), `production_orders.delete` (no existe).

## 7. Decisiones

1. ✅ **Producción y el catálogo técnico — intencional.** Admin es la jefa de producción y de la empresa; Producción son
   sus auxiliares. Fórmulas y creación/edición de productos quedan en Admin.
2. ✅ **Desarrollo de pinturas — solo Admin.** Solo la jefa recibe y revisa las solicitudes. Producción y Operador no
   tienen acceso (se valoró dar vista al Operador y se descartó). Comercial ve y gestiona solo las suyas.
3. ✅ **Comercial en órdenes de producción — sin acceso.** La necesidad real (*"¿mi pedido ya se está fabricando?"*) la
   cubre el **estado del pedido**, que Producción actualiza (punto 4) y Comercial ya ve en sus pedidos. Hoy, además, una
   orden de producción no está vinculada a ningún pedido, así que el índice de órdenes no le diría si *su* pedido está en
   producción; solo le mostraría la operación de planta (cantidades, operarios, consumos), que no es asunto comercial.
   Para saber si hay stock de un producto, Comercial ya tiene `finished_inventory.view`.
   *Mejora futura:* cuando la tarea 3.4 (flujo de color cotización → pedido → orden) cree el vínculo pedido ↔ orden, se
   puede mostrar en el detalle del pedido una insignia de solo lectura con el estado de su orden, sin dar `production_orders.view`.
4. ✅ **`sales_orders.update_status` para Producción — sí.** Es quien marca cuándo el pedido pasa a `in_progress`/`ready`.
5. ✅ **Nomenclatura `view_own` / `view_all`** en los módulos con dueño (§1).

**No quedan decisiones abiertas** en la matriz.

## 8. Decisiones de implementación (citadas desde el código)

Estas decisiones se tomaron durante la Fase 2 y las citan los docblocks del código. El plan que las originó
(`PLAN_FASE_2_RBAC.md`) y la revisión de la rama (`REVISION_RAMA_RBAC.md`) se archivaron fuera del repositorio; lo que
el código necesita saber vive aquí.

| # | Decisión | Dónde se aplica |
| :--- | :--- | :--- |
| 8.1 | **SuperAdmin sin `Gate::before`.** Recibe todos los permisos por seeder. Un bypass cortaría la ejecución antes de los invariantes de estado y dejaría completar una orden ya completada (doble descuento FIFO) o convertir dos veces una cotización | `SystemRole`, `RolePermissionSeeder` |
| 8.2 | **Permisos reservados.** Un rol creado desde la UI nunca puede tener los permisos exclusivos de SuperAdmin, ni al copiar otro rol | `Permission::isReserved()`, `RoleFormRequest` |
| 8.3 | **Los roles del sistema se ven en solo lectura.** La pantalla de roles no permite editarlos ni borrarlos | `RoleController`, `role-permissions-fields.tsx` |
| 8.4 | **No se asigna lo que no se tiene.** Nadie asigna un rol con permisos que él mismo no posee (`User::holdsAllPermissions`) | `AssignableRoleService`, `UserPolicy` |
| 8.5 | **`dashboard.view` es obligatorio** en todo rol personalizado | `RoleFormRequest` |
| 8.6 | **`roles:audit` solo avisa, nunca corrige.** Lista roles personalizados con permisos reservados, obligatorios faltantes o dependencias rotas; se ejecuta en cada despliegue | `AuditCustomRolesCommand` |
| 8.7 | **`visibleTo()` sin usuario no devuelve nada.** Con `view_all` ve todo; con `view_own`, solo lo propio; sin usuario, ningún registro (antes se trataba como admin sin restricción) | `Quotation`, `SalesOrder`, `PaintDevelopmentRequest` |
| 8.8 | **Los permisos se agrupan por módulo** para la pantalla de roles, desde el propio enum | `PermissionCatalogService`, `PermissionModule` |
| 8.9 | **Saldos de PT planeados (reemplaza D-OPX1, «solo en curso»).** Usar un saldo es una línea planeada de la orden: se agrega y se quita con `production_orders.operate` desde que la orden está pendiente (sale en el PDF que se imprime para planta), y en revisión solo con `production_orders.complete`. El inventario del saldo se mueve al completar; mientras tanto la línea reserva sus kilos para que otra orden abierta no los planee | `ProductionOrderPolicy::planRemnant`, `PlanRemnantConsumptionAction`, `AvailableRemnantsService` |
| 8.10 | **Permisos que solo eligen destinatarios.** `sales_orders.receive_approval_requests` no da acceso a nada: decide a quién le llega el aviso «por aprobar». La regla contra la escalada (§8.4) no lo cuenta, así Admin asigna el rol «Coordinación comercial» y edita o desactiva a ese usuario sin recibir él esos avisos. Es una lista explícita y sin `default`: cada permiso nuevo decide si es de este tipo | `Permission::isRecipientOnly()`, `User::holdsAllPermissions` |
| 8.11 | **Saldos manuales.** Un saldo de PT no se crea a mano (no tendría OP de origen); se da de baja o se corrige con `production_remnants.adjust`, que tienen Admin, Producción y **el operario** (decisión del 2026-11-18: él maneja los saldos en planta y sabe cuál se secó o cuánto pesa; cada ajuste lleva nota y queda a su nombre en el historial). Cada cambio de kilos (nacer, consumirse al completar una OP, baja, corrección) deja un movimiento en `production_remnant_movements`, escrito por una sola pieza. La corrección recibe los kilos pesados, no la diferencia. Ni la baja ni la corrección dejan el saldo por debajo de lo planeado en órdenes abiertas | `RemnantLedger`, `WriteOffRemnantAction`, `CorrectRemnantAction`, `ProductionRemnantPolicy` |
