# Sistema de Auditoría y Registro de Actividad

Pintech utiliza un sistema de auditoría centralizado para garantizar la trazabilidad de las acciones administrativas y operativas críticas.

## 1. Stack Tecnológico
- **Librería**: `spatie/laravel-activitylog` (v4.0+)
- **Almacenamiento**: Tabla `activity_logs` en base de datos central.

## 2. Configuración y Mantenimiento

### 2.1 Retención de Datos
Para mantener la salud de la base de datos y evitar el crecimiento infinito (bloat), se ha configurado una política de retención:
- **Periodo**: 180 días (6 meses).
- **Configuración**: `activitylog.delete_records_older_than_days` en `config/activitylog.php`.

### 2.2 Limpieza Automática
Se ha programado una tarea en el Scheduler de Laravel (`routes/console.php`):
- **Comando**: `activitylog:clean --force` (sin `--force`, en producción pide confirmación y el programador lo cancela)
- **Frecuencia**: Diario (mientras sea posible) -> `dailyAt('03:00')`.

## 3. Implementación en Modelos

Para que un modelo sea auditado, debe implementar el trait `LogsActivity` y definir el método `getActivitylogOptions`.

### 3.1 Modelos Auditados Actualmente
La tabla muestra algunos ejemplos. Todo modelo nuevo se audita o se justifica en `AUDIT_EXEMPT_MODELS` (`tests/Feature/Models/AuditedModelsTest.php`). Dentro de un modelo auditado, toda columna asignable se registra o se justifica en `AUDIT_EXCLUDED_ATTRIBUTES` (mismo archivo): una columna nueva no puede quedar fuera sin avisar.

| Modelo | Eventos Registrados |
| :--- | :--- |
| `User` | Creación, Edición, Cambio de Estado, Eliminación. |
| `RawMaterial` | Cambios en precios y datos maestros. |
| `Formula` | Versiones de recetas y cambios en composición: cada línea (`FormulaDetail`) se audita en el mismo log `formulas`, con el producto, la versión, el paso y el código de la materia prima en la descripción («Línea de fórmula "RAL 7016 v3 · paso 2 · S-11" creada»). Al editar, las líneas se emparejan por contenido (la secuencia común de materias primas, como un comparador de texto) y queda solo lo que cambió: una cantidad o unidad como actualización, un paso quitado o agregado como un solo borrado o creación (el paso va en la descripción, no como cambio); guardar sin cambios no deja nada. Al eliminar una fórmula sin uso, cada línea deja su borrado. Las líneas que crean los seeders no dejan registro: la siembra corre sin eventos de modelo (`WithoutModelEvents` en `DatabaseSeeder`). |
| `InventoryBatch` | Movimientos de lotes y cambios de stock. |
| `ProductionOrder` | Cambios de estado (Pendiente -> Finalizada). |
| `InventoryMovement` | Registro de trazabilidad de entradas/salidas. |

### 3.2 No guardar lo leído a medias
Un modelo auditado **no se guarda** (`update`, `save`, `increment`) después de leerlo con columnas parciales (`select([...])`, `get([...])`, una relación `rawMaterial:id,code`). La auditoría compara lo leído contra la fila guardada y registraría cada atributo auditado que no se leyó como cambio («código: vacío → MP-01»). Si se va a guardar, se lee la fila completa; si la escritura no debe auditarse, se usa `Model::query()->update()` sin instanciar el modelo. Leer a medias para mostrar o calcular sí está bien.

En las pruebas lo vigila `tests/Support/PartialReadAuditGuard.php` (registrada en `tests/TestCase.php`): si se actualiza un modelo con `LogsActivity` que vino de la base sin alguno de los atributos de su `logOnly`, lanza `LogicException` con el modelo y el atributo.

### 3.3 Eventos Especiales
Además de los cambios en modelos, se registran eventos de seguridad:
- **Inicios de sesión fallidos**: Capturados mediante listener `LogFailedLoginAttempt`. Registra IP y navegador.
- **Roles**: `AssignUserRoleAction` asigna el rol y lo registra en la misma transacción (rol inicial y cambios, desde la pantalla de usuarios o la consola). Todo cambio de rol de un usuario pasa por ella.
- **Contraseña restablecida**: Listener `LogPasswordReset`. Registra el usuario, la IP y el navegador, nunca la contraseña. El navegador se limpia con `AuditUserAgent`: una cabecera con bytes inválidos no se puede guardar como JSON.
- **Contraseña cambiada** (por la persona en su perfil o por un administrador): `ChangeUserPasswordAction` la guarda y la registra en la misma transacción (quién, a quién, cuándo, la IP y el navegador), nunca la contraseña.
- **Usuarios de una bodega**: `AssignWarehouseUsersAction` registra los agregados, los retirados y los cambios de bodega por defecto, también en la bodega que deja de serlo.

## 4. Visualización de Actividad

### 4.1 Widget de Actividad Reciente
Ubicado en el Dashboard de Gestión de Usuarios (`resources/js/Pages/Admin/Users/Index.tsx`).
- Muestra los últimos **5 eventos**.
- Codificación por colores (Emerald para creación, Amber para edición, Rose para eliminación, Indigo para seguridad).

### 4.2 Centro de Auditoría Completo
Accesible desde la barra lateral (Sistema -> Registro de Auditoría).
- Enlace: `/admin/audit-logs`
- Permite filtrado avanzado por fecha, usuario, modelo y tipo de evento.

---
**Nota para Desarrolladores**: Evitar registrar campos sensibles como `password` o `remember_token` configurando `dontLogIfAttributesChangedOnly()` en las opciones del log de cada modelo.
