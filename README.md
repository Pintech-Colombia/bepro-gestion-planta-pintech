<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="public/images/logo-pintech-on-dark.png">
  <img src="public/images/logo-pintech.png" alt="Pintech" width="260">
</picture>

### Sistema de gestión de planta

ERP web de **Pintech Colombia S.A.S.**, fabricante de pinturas y recubrimientos industriales (marca **BePro Coatings**):
de la materia prima al pedido del cliente, con trazabilidad por lote y costos exactos.

[![quality](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/lint.yml/badge.svg?branch=develop)](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/lint.yml)
[![tests](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/tests.yml/badge.svg?branch=develop)](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/tests.yml)
[![cd](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/cd.yml/badge.svg?branch=develop)](https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech/actions/workflows/cd.yml)
<br>
![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![React 19](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16-4169E1?logo=postgresql&logoColor=white)
![Licencia: propietaria](https://img.shields.io/badge/licencia-propietaria-lightgrey)

</div>

---

## Contenido

- [Qué es](#qué-es)
- [Módulos](#módulos)
- [Stack](#stack)
- [Arquitectura](#arquitectura)
- [Empezar](#empezar)
- [Desarrollo y calidad](#desarrollo-y-calidad)
- [Pruebas](#pruebas)
- [CI/CD y despliegue](#cicd-y-despliegue)
- [Entornos protegidos](#entornos-protegidos)
- [Documentación](#documentación)
- [Cómo contribuir](#cómo-contribuir)
- [Seguridad](#seguridad)
- [Licencia](#licencia)

## Qué es

Pintech reemplaza las hojas de Excel con las que la planta llevaba inventario, fórmulas, órdenes de producción, costos y
cotizaciones. Une a Producción, Administración y Comercial en un solo sistema:

- **Trazabilidad por lote:** cada movimiento de inventario apunta a un lote; la materia prima se consume en orden FIFO.
- **Costos exactos:** dinero y cantidades se calculan con aritmética decimal (`bcmath`), nunca con flotantes.
- **Privacidad de fórmulas:** las materias primas se identifican solo por código; el sistema no guarda su nombre.
- **Acceso por permisos:** cada pantalla y acción exige un permiso; los roles son conjuntos de permisos.
- **Auditoría completa:** todo cambio de datos queda registrado con quién, cuándo y qué cambió.

## Módulos

| Área                    | Qué incluye                                                                                                                                                                                                                                                    |
| :---------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Inventario**          | Materias primas por código, entradas, salidas y ajustes con lote y proveedor, consumo FIFO, vencimientos, bodegas (fábrica y almacenes), inventario de producto terminado por lote y traslados                                                                 |
| **Producción**          | Fórmulas versionadas (con materias primas y productos terminados como ingredientes), órdenes de producción con numeración `OP-AAAA-NNNN`, consumo real, sobreconsumo con motivo, saldos de producción, termoencogido, estampitas de lote, PDF y Excel de la OP |
| **Comercial**           | Clientes, cotizaciones con PDF, pedidos con aprobación (por aprobar, retenido, aprobado), solicitudes de desarrollo de pinturas (I+D)                                                                                                                          |
| **Productos y precios** | Portafolio con presentaciones, costo teórico por fórmula, lista de precios con margen                                                                                                                                                                          |
| **Control y calidad**   | Alertas operativas (stock bajo, vencimientos, variación de precio, sobreconsumo, sustancias controladas para SICOQ), códigos QR por lote con página pública y certificado de calidad                                                                           |
| **Sistema**             | Usuarios, roles y permisos, auditoría, configuración de catálogos, dashboard por permisos                                                                                                                                                                      |

**Roles del sistema** (`App\Enums\SystemRole`): SuperAdmin (soporte técnico), Admin (gerencia y jefatura de
producción), Producción, Operador, Comercial y Coordinación comercial. Se pueden crear roles a medida desde la
aplicación. Matriz completa en [`docs/MATRIZ_RBAC.md`](docs/MATRIZ_RBAC.md).

## Stack

| Capa                 | Tecnología                                                                            |
| :------------------- | :------------------------------------------------------------------------------------ |
| Backend              | PHP 8.3, Laravel 13, Laravel Fortify (autenticación)                                  |
| Frontend             | React 19, Inertia.js 3, TypeScript, Tailwind CSS 4, Vite 8, Wayfinder (rutas tipadas) |
| Base de datos        | PostgreSQL 16 (también en las pruebas; SQLite en memoria como opción rápida)          |
| Permisos y auditoría | Spatie Laravel Permission, Spatie Laravel Activitylog                                 |
| Documentos           | DomPDF (PDF), Laravel Excel (XLSX)                                                    |
| Correo               | Resend (API)                                                                          |
| Colas y caché        | Base de datos                                                                         |
| Pruebas              | Pest 4, Vitest                                                                        |
| Infraestructura      | Docker, GitHub Actions, GHCR, Trivy                                                   |

## Arquitectura

Cada petición sigue el mismo camino:

```
Ruta (permiso)  →  Form Request (validación y autorización)  →  Controlador delgado
                                                                   ├─ Filtro   (listados: búsqueda, fechas, estados)
                                                                   ├─ Acción   (un caso de uso de escritura, en una transacción)
                                                                   └─ Servicio (lógica de dominio reutilizable)
                                                                        └─ DecimalCalculator (dinero y cantidades)
```

Reglas que el código no rompe:

- **Decimales exactos:** todo cálculo de dinero o cantidad pasa por `App\Services\DecimalCalculator`.
- **Numeración concurrente:** los consecutivos de OP y cotización usan bloqueos consultivos de PostgreSQL.
- **Sin borrado lógico:** los catálogos se desactivan (`is_active`), los documentos se anulan por estado y los errores
  del kárdex se corrigen con un movimiento contrario ([`docs/POLITICA_ELIMINACION.md`](docs/POLITICA_ELIMINACION.md)).
- **Zona horaria:** la aplicación y la base trabajan en UTC; lo que ve el usuario sale en la hora de la planta
  (`America/Bogota`).
- **Rutas tipadas:** el frontend nunca escribe URLs a mano; usa las funciones que genera Wayfinder.

Detalle en [`docs/ARQUITECTURA.md`](docs/ARQUITECTURA.md) y [`docs/STANDARDS.md`](docs/STANDARDS.md). El contrato de
interfaz (colores, tipografía, formularios, listados) está en [`DESIGN.md`](DESIGN.md).

## Empezar

### Requisitos

**Con Docker (recomendado):** Docker Desktop (con Compose) y Git. No hace falta instalar PHP, Node ni PostgreSQL.

**Sin Docker:** PHP 8.3 con las extensiones `bcmath` (obligatoria), `pdo_pgsql`, `gd`, `intl` y `zip`; Composer 2;
Node 22 (ver `.nvmrc`); PostgreSQL 16.

### Con Docker

```bash
git clone https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech.git
cd bepro-gestion-planta-pintech
cp .env.example .env                                   # ajusta DB_PASSWORD

docker compose -f compose.dev.yaml up -d --build
docker compose -f compose.dev.yaml exec php-fpm php artisan migrate --seed
```

Al levantar, el contenedor genera `APP_KEY` si falta, limpia cachés y enlaza `storage`. Servicios:

| Servicio                   | Dirección             |
| :------------------------- | :-------------------- |
| Aplicación                 | http://localhost:8000 |
| Vite (recarga en caliente) | http://localhost:5173 |
| PostgreSQL                 | `localhost:5432`      |

> `vendor/` y `node_modules/` viven en volúmenes de Docker, no en tu carpeta. Si cambia `composer.lock` o
> `package-lock.json`, instala dentro del contenedor (comandos en [`CLAUDE.md`](CLAUDE.md), «Docker»).
> Si ya tienes PostgreSQL local en el puerto 5432, detenlo o cambia `POSTGRES_PORT` en `.env`.

### Sin Docker

```bash
git clone https://github.com/Pintech-Colombia/bepro-gestion-planta-pintech.git
cd bepro-gestion-planta-pintech
composer install && npm install
cp .env.example .env && php artisan key:generate       # configura DB_* hacia tu PostgreSQL
php artisan migrate --seed
composer dev                                           # servidor, cola, logs y Vite a la vez
```

### Datos y usuarios de prueba

`db:seed` siembra los catálogos base y, en desarrollo, datos ficticios: materias primas, productos, fórmulas, lotes y
pedidos. También crea un usuario por rol, solo en `local` y `testing`, con correos ficticios (`admin@pintech.test`,
`produccion@pintech.test`…, lista en [`CLAUDE.md`](CLAUDE.md), «Demo Credentials»); la contraseña se define con
`SEED_USER_PASSWORD` en `.env`.

### Correo

En desarrollo, `MAIL_MAILER=log` escribe los correos en `storage/logs`. En staging y producción se envían con Resend:
`MAIL_MAILER=resend` y `RESEND_API_KEY`. Las pruebas usan `array` (`phpunit.xml`).

## Desarrollo y calidad

```bash
composer dev               # servidor + cola + logs (pail) + Vite
composer ci:check          # todo lo que revisa el CI: ESLint, Prettier, TypeScript, Vitest, Pint y Pest
composer lint              # formatea el PHP (Pint)
npm run lint               # corrige con ESLint
npm run format             # formatea con Prettier
npm run types:check        # TypeScript sin compilar
php artisan optimize:clear # limpia todas las cachés
```

### Xdebug

Viene instalado en el contenedor de desarrollo (nunca en producción), pero apagado: encendido, cada página tardaba de 6
a 11 veces más. El modo se elige al levantar `php-fpm`, sin reconstruir la imagen:

```bash
XDEBUG_MODE=debug docker compose -f compose.dev.yaml up -d php-fpm   # encenderlo
docker compose -f compose.dev.yaml up -d php-fpm                     # apagarlo
docker compose -f compose.dev.yaml restart web                       # después de cualquiera de los dos (si no, Nginx da 502)
docker compose -f compose.dev.yaml exec -e XDEBUG_MODE=debug -e XDEBUG_TRIGGER=1 php-fpm php artisan <comando>  # un solo comando
```

Aun encendido, solo actúa en las peticiones que lo piden (`?XDEBUG_TRIGGER=1` o la extensión «Xdebug helper»); el
editor escucha en el puerto 9003.

## Pruebas

Pest corre por defecto sobre **PostgreSQL 16**, el motor de producción (`phpunit.xml` apunta a `pintech_erp_test` en
`127.0.0.1`). Hace falta el contenedor de PostgreSQL arriba, la base de pruebas creada una vez y un `npm run build`
reciente (con un `public/build` viejo fallan las páginas que cargan los assets con `@vite`):

```bash
docker compose -f compose.dev.yaml up -d postgres
docker compose -f compose.dev.yaml exec -T postgres psql -U postgres -c "CREATE DATABASE pintech_erp_test"

./vendor/bin/pest --parallel                              # toda la suite
./vendor/bin/pest tests/Feature/Quotations                # una carpeta
./vendor/bin/pest --filter="creates a production order"   # por nombre
npm run test:js                                           # funciones puras del frontend (Vitest)
```

Si cambiaste `POSTGRES_PORT` en `.env`, pasa ese puerto a las pruebas: `DB_PORT=5433 ./vendor/bin/pest --parallel`.

Con Docker, dentro del contenedor (la `-e` es obligatoria: sin ella apunta a la base de desarrollo y la guarda de
pruebas lo rechaza):

```bash
docker compose -f compose.dev.yaml exec -e DB_DATABASE=pintech_erp_test php-fpm ./vendor/bin/pest --parallel
```

SQLite en memoria queda como opción rápida, pero **no reemplaza** la corrida en PostgreSQL (el CI solo corre
PostgreSQL): no tiene los bloqueos consultivos de los consecutivos ni las restricciones `CHECK` de inventario, e ignora
el largo de los `varchar`.

```bash
DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/pest --parallel
```

Las pruebas solo aceptan una base `:memory:` o cuyo nombre termine en `_test` (`tests/Support/TestDatabaseGuard.php`).

## CI/CD y despliegue

| Workflow   | Cuándo                          | Qué hace                                                                                                                               |
| :--------- | :------------------------------ | :------------------------------------------------------------------------------------------------------------------------------------- |
| `quality`  | Cada PR                         | Pint, Prettier, ESLint, TypeScript y Vitest en modo comprobación; `composer audit` y `npm audit` (bloquean si el PR toca dependencias) |
| `tests`    | Cada PR                         | La suite de Pest en PostgreSQL 16                                                                                                      |
| `security` | Cada PR y todos los días        | Escaneo de imágenes y lockfiles con Trivy: un aviso nuevo pone el job en rojo aunque nadie haga push                                   |
| `cd`       | Cada merge a `develop` o `main` | Prueba el commit fusionado, compila la imagen una vez, la escanea y la despliega                                                       |

- **Merge a `develop`** → staging, automático.
- **Merge a `main`** → producción, con la **misma imagen** que pasó por staging y con aprobación manual en GitHub. Un
  hotfix cuyo árbol no tiene imagen se compila y pasa primero por staging.

Staging y producción usan la misma imagen (`.docker/production/app/Dockerfile`: Nginx y PHP-FPM sobre
`serversideup/php`), publicada en GHCR. Nunca se compila en el servidor. El script `pintech-deploy`
despliega por digest: migra antes de cambiar los contenedores, sincroniza los roles (`RolePermissionSeeder`) y vuelve
sola a la imagen anterior si la nueva no responde sana.

Operación del servidor, copias de seguridad y restauración: [`.docker/server/README.md`](.docker/server/README.md).

Para que el CI sirva de barrera, `develop` y `main` deben estar **protegidas** en GitHub, con `quality` y `tests` como
checks obligatorios.

**Dependencias:** Dependabot abre cada lunes PR contra `develop` (Composer, npm e imágenes de Docker; GitHub Actions
cada mes). Pasan por el mismo CI; una versión mayor de un paquete que genera documentos (`dompdf`,
`maatwebsite/excel`) exige además revisar a mano un PDF y un Excel.

## Entornos protegidos

Todo entorno que no sea `local` ni `testing` (también un `APP_ENV` mal escrito) queda protegido por
`App\Support\DeploymentEnvironment`:

- **Comandos destructivos bloqueados** (`migrate:fresh`, `migrate:rollback`, `db:wipe` y similares). Un cambio de
  esquema va siempre en una migración nueva, compatible con la versión anterior.
- **Contraseñas exigentes:** 12 caracteres, mayúsculas y minúsculas, números, símbolos y no filtradas.
- **Sin usuarios de prueba:** los usuarios no se siembran; el primero se crea con `users:create-admin` y los demás
  desde la pantalla de usuarios.
- **Datos de prueba solo en staging:** en producción, `db:seed` siembra solo unidades, bodegas y roles; en staging,
  además, los datos de demostración (`DemoDataSeeder`). Los datos reales entran por pantalla o con
  `php artisan import:base-data`.

En un entorno nuevo, el primer usuario se crea con `php artisan users:create-admin` y los catálogos base con
`php artisan db:seed --force`. Staging se puede resetear solo a mano y por una persona; producción nunca. Cómo se
corren estos comandos en el servidor: [`.docker/server/README.md`](.docker/server/README.md), «Comandos sueltos».

## Documentación

| Documento                                                                        | Contenido                                                                       |
| :------------------------------------------------------------------------------- | :------------------------------------------------------------------------------ |
| [`DESIGN.md`](DESIGN.md)                                                         | Contrato de interfaz: temas, colores, tonos, tipografía, formularios y listados |
| [`docs/ARQUITECTURA.md`](docs/ARQUITECTURA.md)                                   | Arquitectura y decisiones de diseño                                             |
| [`docs/STANDARDS.md`](docs/STANDARDS.md)                                         | Estándares de código y convenciones                                             |
| [`docs/MER.md`](docs/MER.md)                                                     | Modelo entidad-relación y diccionario de datos                                  |
| [`docs/MATRIZ_RBAC.md`](docs/MATRIZ_RBAC.md)                                     | Roles, permisos y decisiones de implementación                                  |
| [`docs/POLITICA_COSTOS_MATERIA_PRIMA.md`](docs/POLITICA_COSTOS_MATERIA_PRIMA.md) | Costeo FIFO y precio de referencia                                              |
| [`docs/POLITICA_ELIMINACION.md`](docs/POLITICA_ELIMINACION.md)                   | Qué se desactiva, qué se anula y qué se borra                                   |
| [`docs/SISTEMA_AUDITORIA.md`](docs/SISTEMA_AUDITORIA.md)                         | Registro de actividad y eventos de seguridad                                    |
| [`docs/COMPONENTES_UI.md`](docs/COMPONENTES_UI.md)                               | Componentes reutilizables                                                       |
| [`docs/production-exports.md`](docs/production-exports.md)                       | PDF y Excel de la orden de producción                                           |
| [`docs/LOGOS.md`](docs/LOGOS.md)                                                 | Logos e imágenes de marca                                                       |
| [`CLAUDE.md`](CLAUDE.md)                                                         | Comandos, reglas de negocio e invariantes, en resumen                           |

## Cómo contribuir

1. Crea una rama desde `develop`: `feat/…`, `fix/…`, `refactor/…`, `docs/…` o `chore/…`.
2. Escribe los commits con [Conventional Commits](https://www.conventionalcommits.org/) (`feat:`, `fix:`, `docs:`…).
3. Antes de abrir el PR, corre `composer ci:check`.
4. Abre el PR hacia `develop`. Se fusiona con el CI en verde y la revisión hecha.
5. `main` solo recibe lo que ya pasó por staging.

El código va en inglés (clases, métodos, columnas); los textos de la interfaz y los comentarios, en español.

## Seguridad

Es un sistema de uso interno de Pintech Colombia S.A.S. Si encuentras una vulnerabilidad, repórtala directamente al
responsable de TI de la empresa, con los pasos para reproducirla, y no la compartas por otros medios.

Ninguna página del sistema se deja indexar en buscadores (`X-Robots-Tag: noindex`).

## Licencia

Software propietario. © 2026 Pintech Colombia S.A.S. Todos los derechos reservados. No se permite copiar, modificar
ni distribuir este código sin autorización escrita de la empresa.

Desarrollado por Andrés Stiven Cebay Ceballos.
