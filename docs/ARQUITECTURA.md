# Arquitectura del backend

Dónde va cada cosa, quién llama a quién y quién abre la transacción. Las reglas que se pueden vigilar están en
`tests/Unit/Architecture/LayersTest.php`: si una cambia, cambian los dos.

## 1. Principios

1. **Simple primero.** Lo mantiene una persona. Laravel, Inertia y React alcanzan.
2. **Una abstracción necesita un problema de hoy.** Sin repositorios, interfaces con una sola implementación, DTO ni
   value objects hasta que algo concreto los pida. Una consulta repetida va primero en un scope del modelo.
3. **Una regla de negocio vive en un solo sitio.** Si dos pantallas la necesitan, se une; no se copia.
4. **El tamaño no es el criterio.** Un archivo largo que hace una sola cosa está bien.
5. **«En otro módulo está así» no es un argumento.** Hay código anterior a esta regla (§9).

## 2. Qué va en cada pieza

| Pieza | Qué hace | Qué no hace |
|---|---|---|
| **Form Request** | Valida la forma de los datos y pregunta el permiso | No escribe. Su revisión no reemplaza la que se hace con la fila bloqueada |
| **Controller** | Recibe, llama a **una** Action o a Services de lectura, y responde | No abre transacciones, no bloquea filas, no decide reglas |
| **Action** | Un caso de uso que **escribe**: lo que pide una persona. Un método `execute()` | No conoce la petición, la sesión ni Inertia |
| **Service** | Lee, calcula o arma datos. Escribe solo en los casos de §4 | No llama Actions. No recibe Form Requests |
| **Model** | Relaciones, casts, scopes, auditoría y reglas de su propia fila y sus líneas | Ver §5 |
| **Filter** | Filtros de un listado (`QueryFilter`) | Lo aplica el controlador; el Service recibe la consulta ya filtrada |
| **Policy** | Quién puede hacer qué, según permiso y estado | No escribe ni valida cantidades |
| **Job, comando, listener** | Otra entrada, como el controlador. Llama a una Action o a un Service | No tiene reglas propias |
| **Enum** (`app/Enums`) | Valores cerrados (estados, tipos, permisos, formatos) con lo que depende solo del valor: etiqueta, tono, a qué estado pasa, límites | No consulta la base ni mira quién es el usuario |
| **Rule** (`app/Rules`) | Una validación que usan varios Form Requests (`PlantDate`, `UniqueIgnoringCase`). Puede consultar | No escribe ni reemplaza la revisión con la fila bloqueada |
| **Cast** (`app/Casts`) | Deja un valor en la forma de su columna al guardarlo (`WholeUnits`, `NormalizedText`) | No consulta ni decide reglas |
| **Support** (`app/Support`) | Piezas técnicas sin módulo: formato de números y archivos, opciones para el front, entorno, dominio del QR, respuestas de error | No consulta ni guarda datos del negocio. Una regla de negocio nueva no va aquí |

## 3. Cuándo escribir es una Action

Es una Action si cumple **al menos una**:

- necesita transacción o bloquear una fila;
- tiene una regla que depende de lo que ya hay guardado;
- cambia más de un registro o dispara otra cosa (recálculo, alerta, aviso, archivo).

Si no cumple ninguna, se queda en el controlador: `Client::create($request->validated())` está bien ahí.

**Al borrar** es la misma regla (qué se puede borrar está en `POLITICA_ELIMINACION.md`):

- Un registro solo: el controlador llama a `DeleteUnusedRecordAction`.
- El registro **y sus hijos**: una Action propia decide los hijos y llama a `DeleteUnusedRecordAction`, como
  `DeleteFormulaAction`. El controlador no le pasa la función que los borra.

**Lo que solo lee, calcula o arma datos no es una Action**, aunque sea para un PDF o una vista previa. Va en
`app/Services/<Módulo>/` con el nombre de lo que entrega (`ProductLineCosts`, `RawMaterialKardexService`).

## 4. Cuándo un Service puede escribir

1. **Es una pieza que comparten varias Actions o Services**: el FIFO, `RemnantLedger`, `VersionedDocumentStore`.
2. **Es la puerta única del inventario.** Son dos y la lista está cerrada: `ManualInventoryMovementService` (movimiento manual
   de materia prima) y `FinishedInventoryMovementService` (producto terminado). El controlador las llama directamente. No
   son Actions porque otros Services las usan. `InventoryConsumptionRecorder` no es otra puerta: solo registra la salida
   de lo que ya repartió el FIFO.
3. **Guarda datos que deriva el sistema**: costos, precios de referencia, alertas. Nadie los pide; salen de otro cambio.

## 5. Quién llama a quién

```
Controller · Job · Comando · Listener
   ├─ Action ──► otra Action
   │     └────► Service ──► otro Service ──► Model
   └─ Service (leer, datos derivados o puerta del inventario)
```

- Una Action puede llamar a otra Action y a Services.
- **Un Service nunca llama Actions ni depende de `App\Http`.** Si lo necesita, ese Service es un caso de uso: hazlo Action.
- Las dependencias se piden por el constructor (`private readonly`), no con `app()`.

**Modelos.** Eloquent los crea sin inyectar por el constructor, así que ahí sí se usa `app()`, pero solo con
`DecimalCalculator` y `TimezoneService`: calculan, no consultan ni guardan. Un modelo no llama Actions, Jobs ni otros
Services. Única excepción: `InventoryMovement` avisa a `AlertService` al guardar, para que el aviso de sustancia controlada
salga sin importar quién mueva el inventario. Un método del modelo puede guardar sus propias líneas
(`Formula::replaceDetails`); la transacción la abre quien lo llama.

**Petición y sesión.** Actions y Services no usan `request()`, `auth()` ni `session()`: el usuario llega como parámetro.
En la cola o en un comando esos valores están vacíos o son falsos, y nadie se entera. Única excepción permanente:
`AlertService` pone en la sesión el aviso en pantalla de una alerta nueva, y antes pregunta si hay sesión.

## 6. Transacciones

**En una Action:**

1. **Cada Action abre la suya**, aunque normalmente la llame otra. Con `DB::transaction` o por medio de
   `ProductionOrderLock::write`, que abre la transacción, bloquea la OP y revisa otra vez el permiso.
2. **Si una Action llama a otra, manda la de afuera.** La interna queda como punto de guardado: si la externa falla, se
   deshace todo.
3. **Los reintentos (`attempts: 3`) valen en la de afuera.** Dentro de otra transacción, Laravel no reintenta la interna:
   le pasa el choque a la externa.

**En un Service:**

| Qué hace | Cuándo | Ejemplos |
|---|---|---|
| **La abre** | Lo suyo es todo o nada aunque lo llamen solo. Si ya hay una, queda como punto de guardado | `FifoStockAllocatorService`, `VersionedDocumentStore`, `ProductionOrderLock::write`, las puertas del inventario, los recálculos |
| **La abre solo para una inserción que puede chocar** | Si choca, se deshace esa inserción y lo demás sigue | `ProductionOrderQrCodeService::findOrCreate` |
| **Exige que ya exista** y si no, lanza `LogicException` | Entrega un bloqueo o un número que solo sirve mientras quien llama sigue escribiendo | `ProductionOrderLock::lockFor`, `YearlySequenceNumberGenerator` |
| **Ni la abre ni la exige** | Guarda una parte de algo mayor. La transacción la abre quien llama, y el bloqueo también | `RemnantLedger`, `ProductLinePlanner` |

Un Service **no** abre una transacción para envolver un caso de uso completo: eso es una Action.

**Siempre:**

- **Se decide con la fila bloqueada.** Bloquea, vuelve a leer y revisa otra vez el estado: lo que vio la petición pudo
  cambiar mientras esperaba.
- **Un mismo orden de bloqueo**: la OP primero; después sus saldos y lotes. En otro orden, dos operaciones a la vez se
  bloquean entre sí.
- **Lo que sale del sistema va después de guardar**: jobs con `dispatchAfterCommit` y avisos con `DB::afterCommit`. Un
  archivo nuevo se borra si la transacción falla.
- **Cómo decir «no se puede»**: depende de cómo lo muestra la pantalla. `ValidationException` si muestra el error por su
  clave, sea de un campo o del estado del documento (`status`, `sales_order`). `DomainException` si el controlador lo
  convierte en un aviso. El código nuevo no devuelve un texto ni verdadero o falso para eso. **Borrar es la excepción**:
  `DeleteUnusedRecordAction` y las Actions que la usan devuelven `false` si hay historial, para que el controlador ofrezca
  desactivar.

## 7. Guía rápida

1. ¿Solo lee, calcula o arma datos? → **Service** de su módulo.
2. ¿Lo pide una persona y tiene transacción, bloqueo, regla o más de un cambio? → **Action**.
3. ¿Es guardar un registro ya validado y nada más? → **Controller**.
4. ¿Es una parte que usan varias Actions? → **Service**.
5. ¿Es sobre quién puede? → **Policy**. ¿Sobre la forma del dato? → **Form Request**.
6. ¿Puede esperar unos segundos? → **Job** que llama a lo anterior.

**Ejemplo.** Agregar un lote a una OP: el Form Request valida, el controlador llama y responde, y la Action hace todo lo
demás.

```php
class PlanBatchConsumptionAction
{
    public function execute(ProductionOrder $order, FinishedProductBatch $batch, string $units, User $user, ?int $lineId = null): ProductionOrderBatchConsumption
    {
        return DB::transaction(function () use (/* … */): ProductionOrderBatchConsumption {
            // 1. Bloquea la OP y revisa otra vez el permiso con el estado bloqueado.
            $lockedOrder = $this->orderLock->lockFor($order, $user, 'planRemnant', /* mensaje */);
            // 2. Bloquea el lote, siempre después de la OP.
            $lockedBatch = FinishedProductBatch::query()->lockForUpdate()->findOrFail($batch->id);
            // 3. Revisa la regla con los datos bloqueados y guarda.
        }, attempts: 3);
    }
}
```

**Nombres.** `CreateProductionOrderAction`: verbo, objeto y `Action`. Un Service se llama por lo que entrega o cuida; el
sufijo `Service` es opcional y `Action` no se usa. Una Action tiene un método `execute()`; el de un Service dice lo que
entrega o hace, como `forOrder()` o `forQuotation()`. Dinero, costos y cantidades se reciben como `string|int|float` y se
calculan con `DecimalCalculator`, nunca con `float`.

## 8. Módulos

Las carpetas son las capas de Laravel (`Actions`, `Services`, `Http/Requests`, tests), con el **mismo nombre de módulo** en
todas. No hay `app/Modules`: una persona no necesita límites tan fuertes, y mover modelos rompe datos guardados (§10).

| Módulo | Qué cubre | Usa |
|---|---|---|
| `Production` | Órdenes, envasado, saldos y estampitas | Formulas, Inventory, FinishedInventory, Pricing, QrCodes, Alerts |
| `ShrinkWraps` | Termoencogido y sus tipos | Inventory, RawMaterials, Alerts |
| `Formulas` | Versiones, líneas y ciclos | Products, RawMaterials, Pricing |
| `RawMaterials` | Ficha, precio de referencia y uso | Inventory, Alerts |
| `Inventory` | Lotes y movimientos de materia prima, FIFO, kardex | RawMaterials, Warehouses, Alerts, Import |
| `FinishedInventory` | Lotes y movimientos de producto terminado | Products, Warehouses, Production, Pricing |
| `Products` | Productos, presentaciones y documentos | Pricing |
| `Pricing` | Recálculo de costos, márgenes y lista de precios | Products, Formulas, Production, FinishedInventory |
| `Quotations` | Cotizaciones | Clients, Products, Pricing, SalesOrders |
| `SalesOrders` | Pedidos y su aprobación | Clients, Products |
| `Clients` | Clientes | — |
| `PaintDevelopmentRequests` | Solicitudes de I+D | Alerts |
| `QrCodes` | QR, página pública y certificados | Production, Products |
| `Users`, `Roles`, `Warehouses`, `Catalogs` | Administración | — |
| `Dashboard`, `Audit` | Solo leen de los demás; ninguno depende de ellos | Todos |
| `Alerts`, `Import` | Alertas y carga de datos base | Varios |

- Producción, Costos, Fórmulas y Producto terminado se usan entre sí. Es el negocio (el costo sale de la orden y la orden
  necesita el costo) y no hay que forzar una separación.
- **Un módulo nuevo depende de los que existen, nunca al revés.**
- `Actions/Shared` es lo que usan varios módulos (`DeleteUnusedRecordAction`). `Actions/Fortify` son las clases que publica
  Fortify, con sus nombres.
- En la raíz de `Services` están solo los cinco compartidos: `DecimalCalculator`, `TimezoneService`,
  `DeactivationGuardService`, `YearlySequenceNumberGenerator` y `VersionedDocumentStore`. Todos los demás viven en la
  carpeta de su módulo, y uno nuevo nace en la suya: el test falla si aparece otro en la raíz.

## 9. Código anterior a la regla

Todavía hay módulos que escriben desde el controlador o desde un Service. Funcionan, pero **no son ejemplo a seguir**. Se
corrigen por módulo, en su propia rama y sin cambiar comportamiento. Antes de mover un módulo se buscan las reglas que no
tienen test y se cubren primero. En las listas de excepciones del test ya no queda código por corregir: las que hay son
permanentes y cada una dice por qué.

El test **no** ve: un controlador que guarda dos registros sin transacción, un caso de uso escrito dentro de un Service, una
Action que solo lee ni un controlador que decide qué hijos se borran. Eso se revisa a mano con §7.

Para seguir un ejemplo: Cotizaciones (`app/Actions/Quotations` y `app/Services/Quotations`), Productos
(`app/Actions/Products`), Pedidos (`app/Actions/SalesOrders`) y Fórmulas (`app/Actions/Formulas`).

## 10. Qué clases no se mueven

Los Services y las Actions se pueden mover: su nombre no se guarda en la base. Estas no:

| Clase | Por qué |
|---|---|
| **Models** | La auditoría (`activity_logs`), los roles (`model_has_roles`) y los avisos guardan el nombre completo (`App\Models\User`). No hay `morphMap`: al moverlos se pierde el historial y los usuarios quedan sin rol |
| **Notifications** | `notifications.type` guarda la clase |
| **Jobs** | Los trabajos pendientes en la cola guardan su clase y fallarían después del despliegue |
| **Controllers** | Wayfinder genera los imports `@/actions/…` del front con su ruta. Si se mueve uno, `npm run types:check` lo detecta |
| **Los cinco Services de la raíz (§8)** | Los comparten varios módulos, y `DecimalCalculator` y `TimezoneService` los usa casi todo. Moverlos no aporta nada |
| **Services `…Backfill`** | Los llaman migraciones que ya corrieron. Sin ellos no se puede crear una base nueva. `EstimatedTransferCostBackfill` se usa además al completar una OP |
| **Enums a una subcarpeta** | Los tests de contratos solo recorren `app/Enums/*.php`: uno en una subcarpeta queda sin vigilar |

Al mover un Service o una Action, busca su nombre también en `resources/views`, `routes/console.php`, `database/`,
`.github/workflows/mutation.yml` y `LayersTest`: ahí el editor puede no encontrarlo. Dos clases de la misma carpeta se
usan sin `use`: al separarlas hay que importarlas, porque PHP solo falla cuando pasa por esa línea.

## 11. Qué se prueba primero

1. El FIFO, los decimales y los costos.
2. Las Actions: que guarden lo que deben, que rechacen lo que no y que no dejen nada a medias.
3. Las validaciones y los permisos de cada ruta.
