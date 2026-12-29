# Estándares de Desarrollo y Guía de Estilo

Este documento establece las reglas técnicas y de organización para asegurar la calidad, escalabilidad y profesionalismo del código. Todo colaborador (incluyendo el autor principal) debe seguir estas normas.

## 1. Idioma y Nomenclatura (Naming Conventions)

### 🌍 Regla de Oro: El código se escribe en INGLÉS.
Toda la lógica de programación, variables y base de datos debe estar en inglés para mantener la consistencia con el framework (Laravel) y los estándares globales.

* **Variables:** `camelCase` (ej: `$isUserActive`, `$totalPrice`).
* **Funciones/Métodos:** `camelCase` (ej: `calculateTotal()`, `storeRecord()`).
* **Clases/Modelos:** `PascalCase` y en singular (ej: `User`, `OrderService`).
* **Base de Datos:** Tablas en plural y `snake_case` (ej: `users`, `order_items`). Columnas en `snake_case` (ej: `created_at`, `email_verified_at`).

| Entidad | Bien (Inglés) | Mal (Español) |
| :---    | :---          | :---          |
| Variable | `$isPaid`     | `$estaPagado` |
| Método | `updateProfile()` | `actualizarPerfil()` |
| Tabla BD | `products`    | `productos`   |

---

## 2. Estándar de Código (PHP/Laravel)

Seguiremos el estándar **PSR-12**, que es el utilizado por Laravel de forma nativa.
* Uso estricto de tipos (`declare(strict_types=1);`) si se adopta, debe ser en **todos** los archivos del mismo tipo, no selectivamente.
* Validaciones siempre en **Form Requests**, no en el Controlador.
* **Números e IDs en los Form Requests** (auditoría 3.6, PR 5). `tests/Feature/Validation/NumericRequestRulesTest.php`
  recorre todos los requests de escritura y falla si alguno no cumple:
  * todo número que se digita usa la regla de su tipo, `NumberType::X->rules()`. Si tiene un tope de negocio, se pasa
    como argumento (`rules(ProductionOrder::MAX_QUANTITY)`). Un `numeric` sin `decimal` y `max` deja pasar lo que la
    columna no guarda, y PostgreSQL responde con un 500;
  * todo entero que no es ID lleva `max`, y todo ID lleva `integer` **antes** del `exists`;
  * un ID enviado que entra en una consulta o en un `exists` dentro de otra regla o de un `after()` se lee con
    `ReadsIdInput::idInput()`, nunca tal como llegó: esas reglas corren aunque el ID ya tenga su error. Compararlo en
    PHP con `(int)` sí es seguro;
  * un campo numérico nuevo se agrega al mapa del test con la columna donde se guarda.
* **Valores calculados que se guardan** (saldo + cantidad, fórmula × cantidad de la OP, totales): antes de guardarlos
  se pasan por `NumberType::X->ensureFits()`, que responde con un 422 en el campo que lo causó.
* **Parámetros de ruta con modelo** (`/products/{product}`): su nombre está en `ModelRouteParameters::NAMES`, que les da el
  patrón `[0-9]{1,18}`. Una URL como `/products/abc` responde 404, no el 500 de PostgreSQL. Una ruta nueva con un modelo y
  un nombre nuevo falla `ModelRouteParametersTest` hasta que se agregue. Nunca `->where()` ni `->whereNumber()` en la
  ruta: pisan el patrón y dejan pasar cualquier cantidad de dígitos.
* **Texto que escribe el usuario:** el middleware `StripControlCharacters` quita los caracteres de control (NUL y
  similares) de todo lo que entra, salvo contraseñas y archivos. No hace falta una regla por campo.
* **Búsquedas con `LIKE`:** siempre `QueryFilter::likeCondition()` y `likeContains()`, que escapan `%` y `_` con `!` como
  carácter de escape. Nunca la barra invertida: el lector de parámetros de PDO para PostgreSQL toma `'\'` como una comilla
  escapada y los `?` que siguen dejan de ser parámetros.
* **Los hooks `after()`** corren aunque las reglas ya hayan fallado: no convierten con `(string)` ni `trim()` un valor que
  pudo llegar como arreglo (`is_string()` primero).
* **NIT y teléfono de contacto** (cliente, cotización, pedido, usuario): el trait `ClientContactRules` y las constantes de
  `Client`. **Horas de la OP:** `OperationalTimes` (lectura y reglas, sin atarse al formato del campo).
* **Cada campo de un FormRequest tiene su nombre en español** en `attributes()` o en `lang/es/validation.php`
  (`ValidationAttributesTest`).
* Los controladores son delgados: lo que escribe con reglas va en una **Action**; lo que lee o calcula, en un **Service**
  (`ARQUITECTURA.md`).

---

## 3. Control de Versiones (Git)

### 🌿 GitFlow Simplificado
* `main`: Código en producción, siempre estable.
* `develop`: Rama de integración para desarrollo.
* `feature/PT-XXX-descripcion`: Ramas para nuevas funcionalidades o tareas de las Issues.

### 💬 Mensajes de Commit (Conventional Commits)
Usaremos el estándar de commits convencionales en inglés:
* `feat:` Una nueva funcionalidad.
* `fix:` Corrección de un error.
* `docs:` Cambios en la documentación.
* `style:` Cambios que no afectan la lógica (espacios, formato).
* `refactor:` Cambio de código que no añade funciones ni corrige bugs.

*Ejemplo:* `feat: add email verification to user registration`

---

## 4. Documentación de Issues
Las Issues en GitHub se redactarán en **Español** para facilitar la comunicación del negocio, pero siempre referenciando el código de actividad (ej: `[PT-PP-01]`).

---

## 5. Definición de Terminado (Definition of Done - DoD)
Una tarea se considera finalizada solo si:
1. El código sigue los estándares de este documento.
2. No existen variables o comentarios "muertos" (borradores).
3. La funcionalidad ha sido probada localmente.
4. Se ha actualizado la documentación técnica si es necesario.

---

## 6. Estándares de Interfaz de Usuario (UI/UX)

### 📊 Listados y acciones de fila
Los listados siguen `DESIGN.md` §9 (contrato de UX):

* **Componentes**: `<DataListing>` (una sola definición de columnas pinta la tabla en el computador y tarjetas en el
  celular) y `<RowActions>` (menú «⋯» con las acciones secundarias de la fila, sin color; solo «Eliminar» en rojo, al
  final).
* **Enlace**: el identificador de la fila (código, número, nombre) abre el detalle, o la edición si no hay detalle; sin
  permiso es texto normal.
* **Acción bloqueada**: visible en el menú con su motivo debajo (`disabledReason`), nunca oculta sin explicación.
* **Marco de página**: ancho completo, envoltorio `space-y-6 p-6`, sin `max-w-*`, `mx-auto` ni fondo propio.
* No se escriben tablas a mano en `pages/` (lo vigila `design-contract.test.ts`); las tablas de detalle exceptuadas
  esperan su propio plan.
* **Text Wrapping**: para descripciones largas o campos de logs, usar `wrap-break-word` para no romper la tabla.

---

## 6b. Convenciones de Modelos Eloquent

Todo modelo debe seguir este patrón estandarizado:

### Estructura obligatoria
1. **PHPDoc `@property`**: Documentar todas las columnas y relaciones.
2. **`#[Fillable]`**: Usar el atributo PHP 8 en lugar de `protected $fillable`.
3. **`HasFactory` con genéricos**: `/** @use HasFactory<\Database\Factories\ModelFactory> */`.
4. **`casts()` como método**: No como propiedad.
5. **Enum casting**: toda columna de valores cerrados tiene un enum en `app/Enums/` y su cast (ver §6c).
6. **`scopeActive()`**: Todos los modelos con columna `is_active` deben implementar este scope.
7. **`LogsActivity` estandarizado**: Siempre con `useLogName()` y `setDescriptionForEvent()`.

### Orden de secciones en el modelo
1. Traits
2. Constants / Attributes (`#[Fillable]`, `#[Hidden]`)
3. `booted()` / hooks de ciclo de vida
4. `getActivitylogOptions()`
5. `casts()`
6. Scopes
7. Relationships
8. Accessors / Mutators
9. Custom methods

### Validación product/variant
Modelos que trabajan con `product_id` + `product_variant_id` deben usar el trait `ValidatesProductVariant` (`app/Models/Concerns/`).

---

## 6c. Enums y valores cerrados

El mecanismo en la base (CHECK por columna y la lista de enums) está en `MER.md` §4. Aquí, el porqué y la receta.

### Enum, catálogo o lista de opciones
- **Enum PHP** (`app/Enums/`): cuando un valor nuevo exige código (estados, tipos, motivos). El enum es la única
  fuente: la base, la validación y el front se comprueban contra él.
- **Tabla catálogo con FK**: cuando el negocio agrega valores desde pantalla sin programar (unidades, categorías).
- **Lista de opciones dentro de un JSON**: respuestas cerradas de un cuestionario (`PaintDevelopmentOptions`). Se
  guarda el código, nunca la etiqueta, y se valida contra la lista.

### Por qué hay dos formas en las migraciones
Las migraciones anteriores al 2026-12-11 usan `->enum()` y **no se editan**, porque ya corrieron en staging. En
PostgreSQL, `->enum()` crea un `varchar` con un CHECK llamado `{tabla}_{columna}_check`, el mismo nombre que usa el
estándar: el resultado es idéntico. Desde esa fecha, una migración nueva usa `->string()` y agrega el CHECK aparte, con
los valores escritos a mano (una migración no lee el enum: el enum cambia y la migración no). No se usan los tipos
`CREATE TYPE ... AS ENUM` de PostgreSQL. SQLite no garantiza los CHECK, así que el test que los vigila
(`EnumCheckConstraintsTest`) solo corre en PostgreSQL (el motor de la suite y del CI); con la opción SQLite se salta.

### Cómo se construye un enum
- Respaldado por `string` (o `int` si el valor es un número, como `QuotationValidity`), valores en inglés y
  `snake_case`, casos en PascalCase.
- Si se muestra en pantalla implementa `HasLabel`: `label()` con un `match` **sin `default`** y textos con `__()`, para
  que un caso nuevo sin etiqueta falle. Todo enum que castea un modelo debe tenerla (`EnumContractsTest`).
- Si se pinta con color implementa `HasTone` y se registra en `App\Support\ToneEnums::ALL`: llega al front en la prop
  compartida `enums` con etiqueta y tono, y se muestra con `<StatusBadge>` o `<EnumLabel>`. Los controladores no
  mandan `*_label` de esos enums (sí de los demás, que no viajan en la prop). El color se decide solo en `tone()`.
- Los conjuntos de casos viven en el enum (`ProductionOrderStatus::inPlant()`, `RemnantStatus::withStock()`), no
  repetidos en servicios o consultas.
- Un estado que cambia con un selector genérico usa `HasTransitions`: `nextTransitions()` en el enum,
  `transitionRule()` en el Form Request y `canTransitionTo()` en la Action, sobre la fila bloqueada. No armar la
  regla con `Rule::enum(...)->only($siguientes)`: con una lista vacía (un estado final) Laravel acepta cualquier caso.
- Se valida con `Rule::enum(...)`, nunca con `in:` y los valores escritos a mano.

### Agregar o quitar un caso
1. El caso en el enum, con su etiqueta (y su tono si tiene).
2. Una migración nueva que quite y vuelva a crear el CHECK de cada columna que lo usa. Para quitar un caso, antes
   reasignar las filas que lo tienen.
3. El tipo en `resources/js/types/enums.ts`.

Si falta una pieza, fallan `EnumCheckConstraintsTest` (CHECK contra el enum), `EnumTypeScriptContractTest` (tipo TS
contra el enum), `ToneEnumsTest` o `EnumContractsTest`.

---

## 7. Forms (Inertia + React)

- MUST use `useForm` from @inertiajs/react.
- NEVER use manual `useState` for form data, errors, or loading in Inertia pages.
- Use `processing` and `errors` from useForm for UI feedback.
- Initialize `useForm` values directly from props (Avoid useEffect for initialization).

Reason:
Ensures consistency, reduces boilerplate, and provides native integration with Laravel's validation system.
---

## 8. Búsqueda y Paginación (Search & Pagination)

Para garantizar consistencia y persistencia en los filtros, todas las listas deben seguir este patrón:

### Backend (Controller)
1. Capturar el filtro: `$search = $request->input('search');`
2. Aplicar filtro con SQL portable y los comodines escapados: en un `QueryFilter`, `$this->applySearch(['name'], $value)`; fuera de uno,
   `->when($search, fn ($q, $s) => $q->whereRaw(QueryFilter::likeCondition('name'), [QueryFilter::likeContains($s)]))`.
   Nunca `LOWER(name) LIKE ?` con `"%{$s}%"`: `%` y `_` de lo que escribe el usuario quedarían como comodines.
3. Paginación con persistencia y límite de botones: `->paginate(15)->onEachSide(1)->withQueryString()`
   - `onEachSide(1)` limita la paginación a máximo 7 botones (primero, último, actual, y 1 a cada lado)
   - Evita paginaciones extensas que rompen el layout en listados grandes

### Frontend (React)
1. Usar `useForm` de Inertia para el estado de búsqueda.
2. Enviar vía `get()` con `preserveState`:
```typescript
form.get(route().url, { 
    preserveState: true, 
    replace: true 
});
```

---

## 9. Seeders y Datos de Prueba

Los seeders deben ser seguros para ejecución repetida y protegidos contra entornos no deseados.

*   **Idempotencia**: Usar `firstOrCreate()` en lugar de `create()`, y **nunca** `updateOrCreate()`: los catálogos se
    editan desde la aplicación y volver a sembrar no debe deshacer esos cambios (lo comprueba `DatabaseSeederTest`).
    Con producción, un dato base se cambia desde la pantalla (queda auditado) o con una migración de datos, nunca
    volviendo a correr un seeder. La única excepción es `RolePermissionSeeder`, que en cada despliegue sincroniza los
    roles del sistema con el código.
*   **Seguridad**: base (unidades, bodegas, roles) en todos los entornos. Los datos de demostración (catálogos de MP,
    MP, categorías de producto, productos, presentaciones, fórmulas, lotes y pedidos) extienden `DemoDataSeeder`, que
    solo los corre donde `DeploymentEnvironment::allowsDemoData()` lo permite: `local`, `testing` y `staging`, nunca en
    producción. Los usuarios de prueba y sus bodegas (`UserSeeder`, `WarehouseUserSeeder`), solo donde el entorno no
    está protegido (`local` y `testing`): su contraseña de respaldo está en el repositorio.
```php
class ProductSeeder extends DemoDataSeeder
```
*   **Sin Faker ni factories**: la imagen del servidor se compila sin dependencias de desarrollo, y los datos de
    demostración también se siembran en staging. Los seeders usan datos fijos (lo comprueba `DatabaseSeederTest`).
*   **Sin datos reales**: el repositorio es público. Fórmulas, clientes y precios de la planta nunca van en un seeder,
    una prueba ni `docs/`: entran por la aplicación.
*   **Limpieza**: No usar `truncate()` a menos que sea estrictamente necesario para la lógica del seeder base.
