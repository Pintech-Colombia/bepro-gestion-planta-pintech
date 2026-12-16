# Servidor: staging y producción

Cómo corre Pintech en el VPS y cómo se opera. Staging y producción viven en el mismo servidor, aislados: cada uno es
un proyecto de Docker Compose aparte, con su base, sus archivos, su túnel y sus límites de recursos.

## Qué hay en el servidor

```text
/usr/local/bin/pintech-deploy      despliega un digest (lo único que puede correr el usuario `deploy` del CI)
/usr/local/bin/pintech-backup      copia diaria de la base, de storage y de deploys.log
/etc/sudoers.d/pintech-deploy      sudoers.example
/etc/cron.d/pintech-backup         pintech-backup.cron, con las direcciones de Healthchecks (permisos 600)
/etc/cron.d/pintech-disk           pintech-disk.cron: aviso de disco y limpieza de imágenes (permisos 600)
/home/deploy/.ssh/authorized_keys  authorized_keys.example

/srv/pintech/<entorno>/            staging o prod (dueño root, permisos 700)
  compose.yaml                     copia de compose.prod.yaml del repositorio
  .env                             server.env.example completado (permisos 600)
  tunnel.env                       TUNNEL_TOKEN=<token del túnel de ese entorno> (permisos 600)
  deploys.log                      un renglón por despliegue: fecha, digest, commit y resultado
  deploy-logs/                     salida completa de cada despliegue (<fecha UTC>-<digest>.log, los 30 más nuevos)
  last-deploy.log                  enlace al log del último despliegue
  backups/                         daily/, weekly/ (solo prod) y predeploy/ (solo prod)
```

Nada se compila en el servidor: la imagen la compila el CI una vez (workflow `cd`) y se baja de GHCR por digest. El VPS
necesita un token de **solo lectura** de GHCR (`sudo docker login ghcr.io`).

`compose.yaml` y los scripts no se actualizan con un despliegue: si cambian en el repositorio, se copian a mano al
servidor.

## Desplegar

Es automático, con el workflow `cd` de GitHub Actions:

| Merge a | Qué hace |
|---|---|
| `develop` | Pruebas del commit → imagen → Trivy (avisa, no frena) → staging |
| `main` | Pruebas → la imagen del mismo árbol de archivos, sin recompilar → Trivy (frena) → espera tu aprobación → producción |
| `main` sin imagen de ese árbol (hotfix) | Pruebas → compila → Trivy (frena) → staging → espera tu aprobación → producción |

**Aprobar producción:** Actions → la corrida de `cd` → «Review deployments» → `production` → «Approve and deploy».

**Producción solo recibe lo que ya quedó en servicio en staging.** `pintech-deploy` busca el digest en
`/srv/pintech/staging/deploys.log` (una fila `ok` u `ok-con-avisos`) o en el de producción (volver atrás a una imagen
que ya estuvo en servicio allí). Si no lo encuentra, no hace nada y anota `rechazado-sin-staging`: una imagen que staging
revirtió no llega a producción aunque se apruebe. La comprobación está en el servidor porque solo ahí se sabe si la
imagen quedó en servicio, y protege igual un despliegue lanzado a mano. Sirve porque los dos entornos viven en el mismo
VPS: si algún día se separan, hay que rehacerla.

**Correrlo a mano:** Actions → `cd` → «Run workflow» → `develop` o `main`. Hace lo mismo que un merge, con el último
commit de esa rama. Sirve cuando la corrida del merge no pudo arrancar: si GitHub Actions está caído, la corrida queda en
«startup failure» y GitHub no deja relanzarla. Esperar a que vuelva ([githubstatus.com](https://www.githubstatus.com)) y
correrlo a mano. Desde otra rama no hace nada. Si una corrida de `main` falló a medias, usar «Re-run failed jobs» en esa
misma corrida: «Re-run all jobs» encuentra la imagen ya compilada y se salta staging, así que un hotfix que no quedó en
staging lo rechazaría el servidor.

Si dos merges a la misma rama corren a la vez, despliega solo el último: el más viejo lo avisa («Staging no cambia» o
«Producción no cambia») y deja el entorno como está. En producción se mira al desplegar, después de la aprobación: aprobar
una corrida vieja después de la nueva no hace nada.

**Después de un hotfix,** el arreglo tiene que volver a `develop` con otro PR. Si no, el siguiente merge a `develop`
despliega una versión sin el arreglo y lo borra de staging.

Los dos entornos de GitHub limitan desde dónde se despliega: `staging`, desde `develop` y `main` (`main` por el
hotfix); `production`, solo desde `main`, con aprobación obligatoria. Cada uno guarda sus secretos: `DEPLOY_SSH_KEY`,
`DEPLOY_KNOWN_HOSTS` y `DEPLOY_HOST`.

**Qué se ve en GitHub:** solo las líneas propias de `pintech-deploy`, porque los registros de un repositorio público los
puede leer cualquiera. El resultado sale en el resumen de la corrida: `ok-con-avisos` como advertencia, un fallo como
error (y GitHub avisa por correo). La salida completa de cada despliegue queda en `/srv/pintech/<entorno>/deploy-logs/`
(se guardan los 30 más nuevos), y `last-deploy.log` apunta siempre al último:

```bash
sudo tail -n 100 /srv/pintech/staging/last-deploy.log
sudo ls /srv/pintech/staging/deploy-logs/            # los anteriores, por fecha y digest: relanzar no borra el detalle
```

El primer despliegue con esta versión del script guarda el `last-deploy.log` de la versión anterior como
`deploy-logs/anterior.log`.

### Qué hace `pintech-deploy`

Baja la imagen (hasta 3 intentos de máximo 3 minutos cada uno, con pausas de 15 y 45 segundos: un corte momentáneo o una
descarga colgada no abortan el despliegue; cada intento fallido se ve en GitHub y su error queda en el log), migra con la imagen nueva en un contenedor de un solo uso (los contenedores actuales siguen atendiendo),
sincroniza roles y permisos, reemplaza web, queue y scheduler, y espera su revisión de salud. Si `roles:audit` encuentra
un rol personalizado mal armado, el despliegue sigue y lo deja como ADVERTENCIA en la salida y como `ok-con-avisos` en
`deploys.log`: se corrige desde la pantalla de roles. Si la migración falla, no reemplaza nada. Si la imagen nueva no
queda sana en 90 segundos, vuelve sola a la anterior. En producción hace además una copia de la base antes de migrar. Si
se corta la conexión con GitHub, el despliegue termina igual en el servidor.

Cada despliegue deja un renglón en `deploys.log`, también si falla:

| Estado | Qué pasó |
|---|---|
| `ok` / `ok-con-avisos` | Desplegado (con avisos: `roles:audit` encontró roles mal armados) |
| `ok-sin-staging` | Solo prod: desplegado con la salida de emergencia. El motivo va en una quinta columna |
| `rechazado-sin-staging` | Solo prod: la imagen no quedó en servicio en staging. Nada cambió |
| `fallo-descarga` | No bajó la imagen tras los 3 intentos. Nada cambió |
| `fallo-postgres` | PostgreSQL no quedó sano. Nada cambió |
| `fallo-copia` | Solo prod: falló la copia previa. No se migró nada |
| `fallo-migracion` | Falló la migración o la sincronización de permisos. No se reemplazó ningún contenedor |
| `fallo-salud` | La imagen nueva no quedó sana y no había imagen anterior |
| `revertido` / `revertido-sin-salud` | La imagen nueva no quedó sana y se volvió a la anterior (que en el segundo caso tampoco quedó sana: revisar a mano) |
| `fallo-resto` | La app quedó con la imagen nueva, pero no se pudo levantar el resto (el túnel) |
| `fallo-inesperado` | Falló algo que ningún paso prevé (disco lleno, un permiso): ver el log de ese despliegue para saber en qué paso quedó |

### Actualizar los scripts

El CD no instala `pintech-deploy` ni `pintech-backup`: cuando cambian en el repositorio (ya fusionados), se copian a mano.
Se instalan con el mismo dueño y permisos; no afecta a los contenedores que están corriendo. Se copia el que cambió (o
los dos): `pintech-deploy` llama al `pintech-backup` de su misma carpeta, así que uno viejo seguiría en uso sin aviso.

```bash
# Mac, en la carpeta del proyecto (con develop o main al día)
scp .docker/server/pintech-deploy .docker/server/pintech-backup contabo:~/
# Servidor
sudo install -o root -g root -m 755 ~/pintech-deploy ~/pintech-backup /usr/local/bin/ && rm ~/pintech-deploy ~/pintech-backup
sudo -u deploy sudo -n /usr/local/bin/pintech-deploy   # «Uso: pintech-deploy…»: instalado y no despliega nada
```

Volver atrás es reinstalar la versión anterior del archivo (está en git). Si se vuelve a una versión sin `deploy-logs/`,
antes se borra el enlace (`sudo rm /srv/pintech/<entorno>/last-deploy.log`): si no, esa versión escribiría encima del
último log a través del enlace.

El cron de las copias (`pintech-backup.cron`) tampoco se instala solo: ver «Aviso si la copia falla o no corre».

### Desplegar a mano y volver atrás

Volver atrás es desplegar el digest anterior. Solo vuelve el código: la base no se deshace. Por eso las migraciones son
siempre compatibles hacia atrás: agregar columnas o tablas; para borrar o renombrar, primero se deja de usar en un
despliegue y se borra en otro posterior.

- **Desde GitHub, solo staging:** Actions → la corrida de `cd` del commit al que se quiere volver → volver a lanzar el
  job «desplegar en staging». En producción no sirve: su job comprueba siempre que la corrida sea la del último commit de
  `main` (un relanzamiento puede ser recuperar una corrida fallida, y aprobarlo no debe volver atrás sin querer). En
  producción se vuelve atrás en el servidor (abajo) o con un PR que revierta el cambio en `main`.
- **En el servidor,** con el digest de la **última fila `ok`, `ok-con-avisos` u `ok-sin-staging` anterior a la actual**
  de `deploys.log` (las filas de fallo son imágenes que nunca quedaron en servicio):

```bash
sudo tail -n 5 /srv/pintech/staging/deploys.log
sudo pintech-deploy staging sha256:<digest>
```

### Producción rechazada sin staging

Si producción falla con `rechazado-sin-staging` en una release normal, casi siempre es una de estas dos:

- **Staging todavía la está desplegando** (aprobaste producción mientras corría el job de staging de `develop`): esperar
  a que termine y usar «Re-run failed jobs» en la corrida de `main`.
- **Staging nunca la desplegó:** se fusionó otro commit a `develop` antes de que la corrida de esta imagen llegara a
  staging, así que la saltó por no ser la última, y la corrida de `main` reutilizó la imagen sin pasar por staging.
  Desplegarla en staging a mano, comprobarla, y relanzar el job de producción:

```bash
sudo pintech-deploy staging sha256:<digest>   # el digest sale en el resumen de la corrida de main
```

Staging queda en esa versión hasta el siguiente merge a `develop`.

### Salida de emergencia: producción sin pasar por staging

**Solo para una emergencia:** producción necesita un arreglo urgente y staging está caído por otra razón (o, tras
restaurar el VPS, su `deploys.log` no tiene esa imagen). Solo root puede usarla, a mano; el CI no: su llave solo pasa
entorno y digest, y `sudo` limpia el entorno. El motivo es obligatorio y queda en `deploys.log`:

```bash
sudo env PINTECH_SKIP_STAGING_CHECK=1 PINTECH_SKIP_REASON="staging caído por <causa>; arreglo de <qué>" \
  pintech-deploy prod sha256:<digest>
```

El despliegue hace todo lo demás igual (copia previa, migración, salud y vuelta atrás) y queda como `ok-sin-staging`.
**Después:**

1. Reparar staging.
2. Desplegar allí **esa misma imagen**, para que el registro de staging la tenga:
   `sudo pintech-deploy staging sha256:<digest>`. («Re-run failed jobs» en la corrida solo sirve si la imagen se compiló
   en ella, un hotfix: si venía de `develop`, el job de staging se vuelve a saltar.)
3. Si salió como hotfix, llevar el arreglo a `develop` con otro PR.

## Comandos sueltos

La carpeta del entorno es solo de root, así que `andres` no puede entrar con `cd`. Con `--project-directory`,
`docker compose` sabe qué proyecto, archivo e imagen usar (del `.env`):

```bash
sudo docker compose --project-directory /srv/pintech/staging ps                       # estado y salud de cada servicio
sudo docker compose --project-directory /srv/pintech/staging logs --tail=100 web      # registros (también queue, scheduler, postgres, tunnel)
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan users:create-admin   # primer usuario (pide los datos)
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan db:seed --force      # datos de demostración, solo staging y una vez
```

Las reglas de los entornos protegidos (qué siembra `db:seed` y qué comandos se bloquean) están en el README principal,
«Entornos protegidos».

**Usuario de soporte** sobre una cuenta existente y activa:

```bash
sudo docker compose --project-directory /srv/pintech/<entorno> run --rm web php artisan users:grant-super-admin {email}
```

### Resetear la base de staging

Es una excepción: a mano, por una persona, nunca el despliegue automático ni un agente. `ALLOW_DESTRUCTIVE_COMMANDS=true`
se pasa **solo al contenedor suelto** que corre el comando y nunca se escribe en el `.env`: así no hay que acordarse de
quitarla, y los contenedores que siguen corriendo nunca la ven. Funciona aunque el contenedor tenga la configuración en
caché, porque la aplicación lee la variable del entorno del proceso, no de `config()`.

```bash
sudo docker compose --project-directory /srv/pintech/staging run --rm -e ALLOW_DESTRUCTIVE_COMMANDS=true web php artisan migrate:fresh --force
```

Después, `users:create-admin` y `db:seed --force` como arriba, sin la variable. Producción no se puede resetear: ignora
la variable.

### Recalcular precios y costos a mano

Un recálculo de costo que agota sus intentos deja la alerta «Fallo de recálculo» en la campana, con el comando que lo
repite. Los dos se pueden correr en cualquier momento: solo recalculan, no borran nada.

```bash
# Una materia prima (el ID que dice la alerta): su precio de referencia, si controla inventario, y los costos de los
# productos y presentaciones que la usan. Solo encola: el trabajo lo hace el servicio `queue`, y la alerta se resuelve
# sola cuando termina bien.
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan costs:recalculate-raw-material 12
# Sin ID: el precio de referencia de todas las activas que controlan inventario (y los costos de las que cambien).
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan costs:recalculate-raw-material
# Costo de todos los productos con fórmula de referencia (o de uno, con su ID). Corre ahí mismo, sin la cola. Sin ID,
# resuelve las alertas de los recálculos de unidad y de producto, que es lo que cubre.
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan costs:recalculate-product
```

En producción, lo mismo con `/srv/pintech/prod`.

## Correo

Hoy solo sale el correo para restablecer la contraseña. Se envía por la **API de Resend** (`MAIL_MAILER=resend`), desde
`no-reply@beprocoatingserp.com`. Va por HTTPS, así que no depende de que el VPS deje salir los puertos de correo.

- **Dominio:** `beprocoatingserp.com`, verificado en Resend (cuenta de `pintech.sistemas`, región us-east-1). Sus
  registros viven en Cloudflare: el TXT `resend._domainkey` (DKIM), los CNAME `send` y `rsend` («DNS only») y el TXT
  `_dmarc`. Si alguno se borra, los correos dejan de salir o llegan a spam.
- **Clave:** una por entorno, con permiso **solo de envío** y limitada al dominio, en Bitwarden. Va en `RESEND_API_KEY`
  del `.env`. Resend la muestra una sola vez.
- **Seguimiento de clics y de aperturas apagado:** el de clics reescribiría el enlace con el token de restablecimiento.
- **Plan gratis:** 3.000 correos al mes y 100 al día, compartidos por los dos entornos. Al pasarse, Resend rechaza los
  envíos hasta el día siguiente; no cobra.

El correo sale por la cola. Si Resend lo rechaza (clave mala, dominio sin verificar, cuota), el servicio `queue` lo
intenta 3 veces y lo deja en `failed_jobs` con el motivo. El usuario ve igual «te enviamos el enlace».

```bash
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan queue:failed      # qué falló y por qué
sudo docker compose --project-directory /srv/pintech/staging run --rm web php artisan queue:retry all   # reenviar tras arreglarlo
```

El panel de Resend («Emails» y «Logs») muestra cada envío y si llegó.

### Cambiar la clave o el proveedor

El `.env` se lee al arrancar cada contenedor. Después de editarlo (`sudo nano /srv/pintech/<entorno>/.env`) hay que
recrear los servicios de la app. `queue:work` y la caché de configuración de `web` no ven el cambio de otra forma:

```bash
sudo docker compose --project-directory /srv/pintech/staging up -d --force-recreate --wait web queue scheduler
```

- **Clave filtrada:** se revoca en Resend → API keys, se crea otra, se guarda en Bitwarden y se cambia en el `.env`.
- **Otro proveedor:** ni el código ni la imagen cambian. Se cambian `MAIL_MAILER` y sus variables en el `.env` (otro
  driver de Laravel, o `smtp` con `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME` y `MAIL_PASSWORD`). Antes, los registros DNS
  del nuevo proveedor van en Cloudflare, y después se borran los de Resend.
- **Sin enviar:** `MAIL_MAILER=log` escribe los correos en el log de Laravel.

**Prueba tras cualquier cambio:** pedir «¿Olvidaste tu contraseña?» con un usuario real. Hay que mirarlo en un Gmail y en
un buzón `@pintech.com.co`. En «Mostrar original» deben decir PASS SPF, DKIM y DMARC, y el enlace debe abrir el entorno
correcto (`APP_URL`).

## Errores (Sentry)

Los errores no controlados de la app, de la cola y del navegador llegan por correo a `pintech.sistemas` desde Sentry (se
entra con Google; región de datos: Estados Unidos). El log de Laravel sigue igual y tiene el detalle que a Sentry no se le
manda.

- **Claves:** `SENTRY_LARAVEL_DSN` (proyecto `pintech-laravel`) y `SENTRY_BROWSER_DSN` (`pintech-react`) en el `.env`, las
  mismas en los dos entornos (en Bitwarden). Sentry los separa por `APP_ENV`. Solo sirven para enviar errores, no para
  leerlos; la del navegador se ve en el código de la página, como en todo sitio que usa Sentry.
- **Qué sale:** el error, el archivo y la línea, la pantalla, el ID del usuario, el SQL sin valores y el commit de la
  imagen. **Nunca** formularios, filtros, correos, IP ni filas de la base: `config/sentry.php`, `SentryEventScrubber` y
  `SentryPrivacyTest`; en el navegador, `resources/js/lib/sentry.ts`, que no corre en el dominio del QR. El texto de un
  error escrito por la app sí va: no le pongas nombres, fórmulas ni precios.
- **Plan gratis:** 5.000 errores al mes y un usuario, para los dos entornos. Al pasarse, Sentry descarta los demás. Por
  eso la base caída avisa una vez por hora y no en cada intento, y los cortes de señal de los usuarios no se envían.
- **Apagarlo:** dejar vacía la clave que corresponda.

Tras cambiar la clave hay que recrear los servicios de la app (como en «Cambiar la clave o el proveedor») y probar con un
error de prueba:

```bash
sudo docker compose --project-directory /srv/pintech/staging exec web php artisan sentry:test
```

## Copias de seguridad

`pintech-backup` corre todos los días a las 02:00 de Colombia (`pintech-backup.cron`) y guarda en
`/srv/pintech/<entorno>/backups/`:

| | Qué | Retención |
|---|---|---|
| `daily/db-<fecha>.dump` | La base completa (`pg_dump`, formato personalizado), comprobada con `pg_restore --list` | staging 3, prod 14 |
| `daily/storage-<fecha>.tar.gz` | `storage`: archivos subidos, PDFs generados y logs (sin cachés ni sesiones) | staging 3, prod 14 |
| `weekly/` | La copia del domingo | prod 8 |
| `daily/deploys-<fecha>.log` | El registro de despliegues (`deploys.log`): producción lo necesita para comprobar que una imagen pasó por staging | staging 3, prod 14 |
| `predeploy/db-<fecha>.dump` | La base justo antes de migrar en un despliegue | prod 5 |

A mano: `sudo pintech-backup staging`. El registro queda en `/var/log/pintech-backup.log`.

Además, la copia diaria (y la del domingo) se sube **cifrada a Cloudflare R2**, en el bucket `pintech-backups`:

| En R2 | Se borra sola a los (regla del bucket) |
|---|---|
| `staging/` | 7 días |
| `prod/daily/` | 30 días |
| `prod/weekly/` | 90 días |

La copia `predeploy` se queda solo en el VPS: sirve para deshacer una migración en el mismo servidor, y una falla de R2
nunca debe bloquear un despliegue. Si la subida falla, las copias locales quedan bien y el log dice `ERROR`. Sin
`/etc/pintech/rclone.conf` pasa lo mismo: copia local y `ERROR: sin copia fuera del VPS`.

### Aviso si la copia falla o no corre (Healthchecks.io)

Al terminar, el cron le dice a [Healthchecks.io](https://healthchecks.io) cómo salió la copia. Llega un correo a
`pintech.sistemas` si falló (en el momento) o si nadie avisó una hora después (no corrió, o el VPS estaba apagado). Solo
sale el resultado, nunca la copia ni el log. Si Healthchecks no responde, la copia queda hecha igual.

1. **En Healthchecks:** un chequeo por entorno («Copia staging»). Schedule **Cron**, `0 7 * * *`, zona `UTC`, Grace Time
   1 hora. En producción, `15 7 * * *`.
2. **Dirección (ping URL):** en Bitwarden, nunca en el repositorio: quien la tenga puede mandar avisos falsos.
3. **Copiar el cron al servidor** (con `develop` o `main` al día). Deja las direcciones en `CAMBIAR`: si ya estaban
   puestas, hay que repetir el paso 4 en cada entorno.

```bash
# Mac, en la carpeta del proyecto
scp .docker/server/pintech-backup.cron contabo:~/
# Servidor
sudo install -o root -g root -m 600 ~/pintech-backup.cron /etc/cron.d/pintech-backup && rm ~/pintech-backup.cron
```

4. **Poner la dirección.** `read` va solo: espera a que se pegue, sin mostrarla. En producción, `PING_PROD`.

```bash
read -rs PING
```

```bash
CRON=/etc/cron.d/pintech-backup NAME=PING_STAGING
if [[ "$PING" =~ ^https://hc-ping\.com/[0-9a-f-]{36}$ ]]; then
  # Por la entrada y no como argumento: sudo guarda los argumentos en su registro.
  printf 's|^%s=.*|%s=%s|\n' "$NAME" "$NAME" "$PING" | sudo sed -i -f /dev/stdin "$CRON"
  sudo grep -q "^$NAME=https://hc-ping.com/[0-9a-f]" "$CRON" && echo "Dirección guardada" || echo "NO se guardó: falta el paso 3"
else
  echo "Eso no es una dirección de Healthchecks: no se cambió nada"
fi
unset PING; sudo ls -l "$CRON"
```

Probar con una copia real, sin esperar a la noche (el chequeo queda en verde):

```bash
sudo bash -c 'source <(grep ^PING_ /etc/cron.d/pintech-backup); pintech-backup staging; curl -fsS -m 10 --retry 5 "$PING_STAGING/$?"; echo'
```

Probar el correo de fallo, sin dañar nada (para volver a verde, repetir la anterior):

```bash
sudo bash -c 'source <(grep ^PING_ /etc/cron.d/pintech-backup); curl -fsS -m 10 --retry 5 "$PING_STAGING/1"; echo'
```

### Aviso si la cola o las tareas programadas se detienen (Healthchecks.io)

Cada 10 minutos el programador encola `PingQueueHealthcheck` y la cola le avisa a Healthchecks. Si falla cualquiera de los
dos, a los 30 minutos llega un correo: mirar `docker compose ps` y los logs de `scheduler` y `queue`.

1. **En Healthchecks:** un chequeo por entorno («Cola staging»). Schedule **Cron**, `*/10 * * * *`, zona `UTC`, Grace Time
   30 minutos.
2. **Servidor:** su dirección en `HEALTHCHECKS_QUEUE_PING_URL` del `.env`, y recrear los servicios de la app.

### Disco: aviso si se llena y limpieza de imágenes

`pintech-disk.cron` revisa el disco cada hora. Llega un correo al pasar del 80 % o si el VPS deja de avisar (apagado o sin
internet). Hay un solo disco y un solo chequeo para los dos entornos.

1. **En Healthchecks:** «Disco servidor». Schedule **Cron**, `5 * * * *`, zona `UTC`, Grace Time 30 minutos.
2. **Copiar el cron y poner la dirección:** los pasos 2 a 4 de la copia, con `pintech-disk.cron`,
   `/etc/cron.d/pintech-disk` y, en el bloque del paso 4, `CRON=/etc/cron.d/pintech-disk NAME=PING_DISK`.
3. **Probar** sin esperar a la hora, con el uso real:

```bash
df -h /
sudo bash -c 'source <(grep ^PING_ /etc/cron.d/pintech-disk); [ "$(df --output=pcent / | tail -n 1 | tr -dc 0-9)" -lt 80 ]; curl -fsS -m 10 --retry 5 "$PING_DISK/$?"; echo'
```

**Limpieza:** los domingos, el mismo cron borra las imágenes de Docker **sin uso y con más de 14 días**. Cada despliegue deja
una y se acumulaban (134 y 40 GB en diciembre de 2026). No toca volúmenes, copias ni lo que está corriendo. Volver atrás
sigue igual: `pintech-deploy` baja de GHCR la que falte. A mano, y para ver lo que hizo la última vez:

```bash
sudo docker image prune --all --force --filter until=336h | tail -n 1
sudo journalctl -t pintech-disk -n 5
```

Nunca `docker system prune` ni `--volumes`: en los volúmenes están la base y los archivos.

Si avisa, ver qué ocupa el espacio: `sudo docker system df` y `sudo du -xh --max-depth=2 / | sort -h | tail -n 20`.

### Copia fuera del VPS (una sola vez)

Lo que hace falta está en Bitwarden («Cloudflare R2 – pintech-backup-vps»): Access Key ID, Secret Access Key, endpoint
S3 y las dos claves de cifrado. **Sin las claves de cifrado, las copias de R2 no se pueden leer**: deben estar también
fuera del VPS. El token de R2 solo puede leer y escribir en `pintech-backups` y solo desde las IP del VPS (IPv4 e IPv6):
si cambian, se edita el filtro del token en Cloudflare.

**Servidor**, como root (`sudo -i`). rclone se instala desde su sitio oficial, **no con `apt`**: la 1.60 de Ubuntu 24.04
cumple el mínimo que pide Cloudflare (1.59), pero en la práctica cada subida nueva a R2 respondía `501 NotImplemented`
(probado el 2026-12-01); con la 1.76 sube al primer intento con la misma configuración. Como el instalado es más nuevo
que el de Ubuntu, las actualizaciones automáticas ya no lo tocan: se actualiza a mano, de vez en cuando, con el mismo
comando y `RCLONE_VERSION` cambiada a la de <https://downloads.rclone.org/version.txt>. La versión va fija (no
`current`) para saber qué se instala, y el paquete se compara con el `SHA256SUMS` de esa versión antes de `dpkg -i`: si
la descarga llegó dañada o no es ese archivo, no se instala. La arquitectura sale de `dpkg` (amd64 o arm64, por si el
VPS nuevo de una restauración es ARM). Los secretos se leen con `read -s` y se escriben con `printf` y un heredoc, que son del propio bash: no quedan en el
historial, ni en pantalla, ni en la lista de procesos (`ps`), como pasaría pasándolos como argumentos a `rclone`.

```bash
RCLONE_VERSION=v1.76.0
RCLONE_DEB="rclone-$RCLONE_VERSION-linux-$(dpkg --print-architecture).deb"
cd /tmp && curl -fsSLO "https://downloads.rclone.org/$RCLONE_VERSION/$RCLONE_DEB" \
  && curl -fsSL "https://downloads.rclone.org/$RCLONE_VERSION/SHA256SUMS" | grep " $RCLONE_DEB\$" | sha256sum -c - \
  && dpkg -i "$RCLONE_DEB" && rm -f "$RCLONE_DEB" && cd ~ && rclone version | head -1
install -d -m 700 /etc/pintech

read -rp 'Endpoint S3: ' R2_ENDPOINT
read -rp 'Access Key ID: ' R2_KEY
read -rsp 'Secret Access Key: ' R2_SECRET; echo
read -rsp 'Clave de cifrado: ' R2_CRYPT_PASS; echo
read -rsp 'Sal de cifrado: ' R2_CRYPT_SALT; echo
R2_CRYPT_PASS="$(printf '%s' "$R2_CRYPT_PASS" | rclone obscure -)"
R2_CRYPT_SALT="$(printf '%s' "$R2_CRYPT_SALT" | rclone obscure -)"

(umask 077 && cat >/etc/pintech/rclone.conf <<CONF
[r2]
type = s3
provider = Cloudflare
endpoint = $R2_ENDPOINT
access_key_id = $R2_KEY
secret_access_key = $R2_SECRET
acl = private
no_check_bucket = true

[r2crypt]
type = crypt
remote = r2:pintech-backups
filename_encryption = off
directory_name_encryption = false
password = $R2_CRYPT_PASS
password2 = $R2_CRYPT_SALT
CONF
)
unset R2_ENDPOINT R2_KEY R2_SECRET R2_CRYPT_PASS R2_CRYPT_SALT

R2="rclone --config /etc/pintech/rclone.conf"
$R2 lsd r2crypt:                        # sin error: llega a R2 con el token
pintech-backup staging                  # debe terminar con «R2: staging/daily/...»
$R2 ls r2crypt:staging/daily/           # la copia, ya descifrada al listar
```

`no_check_bucket = true`: el token no puede crear buckets, así que rclone no intenta comprobarlo ni crearlo. `filename_encryption=off`: el contenido va cifrado y los nombres quedan legibles (terminan en `.bin` en el bucket), para
que las reglas de borrado por carpeta funcionen.

### Restaurar desde R2

Igual que «Restaurar», pero la copia se **baja primero a un archivo y se comprueba** (`pg_restore --list`) antes de
tocar la base: si la descarga o el descifrado fallan, la base sigue intacta. Probado el 2026-12-01 en staging: la app
estuvo detenida unos 30 s, la base restaurada tenía sus usuarios y los PDF existentes se descargaban.

En un VPS nuevo, antes: editar en Cloudflare el filtro de IP del token (`pintech-backup-vps`) con las IP nuevas,
preparar `/srv/pintech/<entorno>` como en la instalación (con el mismo `.env`, que lleva `APP_KEY`), entrar a GHCR,
levantar `postgres` e instalar rclone y `rclone.conf` como arriba, con los datos de Bitwarden.

```bash
PROJECT=/srv/pintech/staging
R2="sudo rclone --config /etc/pintech/rclone.conf"
$R2 ls r2crypt:staging/daily/
FECHA=<fecha>                            # p. ej. 20261201T070001Z
sudo install -d -m 700 /root/restore

# 1. Bajar y comprobar. Si algo falla aquí, no se ha tocado nada.
$R2 copyto "r2crypt:staging/daily/db-$FECHA.dump" "/root/restore/db-$FECHA.dump"
$R2 copyto "r2crypt:staging/daily/storage-$FECHA.tar.gz" "/root/restore/storage-$FECHA.tar.gz"
sudo cat "/root/restore/db-$FECHA.dump" \
  | sudo docker compose --project-directory "$PROJECT" exec -T postgres pg_restore --list >/dev/null && echo "base OK"
sudo tar -tzf "/root/restore/storage-$FECHA.tar.gz" >/dev/null && echo "storage OK"

# 2. Solo con «base OK» y «storage OK»: restaurar como en «Restaurar», desde los archivos bajados.
sudo docker compose --project-directory "$PROJECT" stop web queue scheduler
sudo docker compose --project-directory "$PROJECT" exec -T postgres sh -c 'dropdb -U "$POSTGRES_USER" --force "$POSTGRES_DB" && createdb -U "$POSTGRES_USER" "$POSTGRES_DB"'
sudo cat "/root/restore/db-$FECHA.dump" \
  | sudo docker compose --project-directory "$PROJECT" exec -T postgres sh -c 'pg_restore --no-owner -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
sudo cat "/root/restore/storage-$FECHA.tar.gz" \
  | sudo docker compose --project-directory "$PROJECT" run --rm --no-deps -T --entrypoint tar web -C /var/www/html -xzf -
sudo docker compose --project-directory "$PROJECT" run --rm web php artisan migrate --force
sudo docker compose --project-directory "$PROJECT" up -d --wait
sudo rm -r /root/restore
```

**En un VPS nuevo, además, los registros de despliegue** (`deploys.log`) de los dos entornos: sin el de staging,
producción rechazaría toda imagen (`rechazado-sin-staging`); sin el suyo, no podría volver atrás a una imagen que solo
estuvo en producción (`ok-sin-staging`). Se baja el más nuevo de cada entorno, cada uno de su carpeta en R2, y solo si
no existe (en el mismo VPS el actual ya está al día). Una copia anterior a B70 no lo trae: en ese caso, desplegar en
staging antes que en producción, o usar la salida de emergencia.

```bash
R2="sudo rclone --config /etc/pintech/rclone.conf"
for env in staging prod; do
  dir="/srv/pintech/$env"
  sudo test -d "$dir" || continue
  sudo test -f "$dir/deploys.log" && { echo "$env: deploys.log ya existe"; continue; }
  last="$($R2 lsf "r2crypt:$env/daily/" --include 'deploys-*' | sort | tail -n 1)"
  [ -n "$last" ] || { echo "$env: no hay deploys.log en R2"; continue; }
  $R2 copyto "r2crypt:$env/daily/$last" "$dir/deploys.log" && sudo chmod 600 "$dir/deploys.log" && echo "$env: $last"
done
```

## Usuario `deploy` (una sola vez)

El usuario con el que GitHub entra al servidor. Tiene una llave por entorno, y cada llave solo puede correr
`pintech-deploy` en su entorno: sin terminal, sin reenvíos y sin copiar archivos. `sudo` no le permite nada más, y no
está en el grupo `docker`, porque ese grupo equivale a ser root. Aunque alguien robara esa llave, lo único que podría
hacer es desplegar una imagen que ya esté en GHCR.

Los bloques marcados **Mac** van en la carpeta del proyecto; los marcados **servidor**, después de `ssh contabo`.
Ejemplo para staging; producción, al final.

**1. Mac: llevar los archivos.** Usa los del repositorio, en una rama que ya traiga este PR.

```bash
ssh contabo 'mkdir -p ~/pintech-install'
scp .docker/server/pintech-deploy .docker/server/sudoers.example contabo:~/pintech-install/
```

**2. Servidor: actualizar el script, crear el usuario y darle permiso solo sobre el script.** `useradd` lo crea sin
contraseña: solo podrá entrar con llave. Un archivo de `sudoers` dañado puede dejarte sin `sudo`: por eso `visudo -cf`
lo comprueba antes de instalarlo y el `&&` no sigue si falla. No afecta a los contenedores que están corriendo.

```bash
cd ~/pintech-install
sudo install -o root -g root -m 755 pintech-deploy /usr/local/bin/
sudo useradd --create-home --shell /bin/bash deploy
sudo visudo -cf sudoers.example && sudo install -o root -g root -m 440 sudoers.example /etc/sudoers.d/pintech-deploy
sudo visudo -c
```

Comprobación:

```bash
id deploy                                              # solo el grupo deploy
sudo -u deploy sudo -n /usr/local/bin/pintech-deploy   # «Uso: pintech-deploy…»: llega al script y no despliega nada
sudo -u deploy sudo -n /bin/ls /root                   # «sudo: a password is required»: nada más le está permitido
```

**3. Servidor: dejarlo entrar por SSH.** Hoy `AllowUsers` solo admite a `andres`. Con **una segunda terminal abierta**,
por si acaso: `sshd -t` valida antes de reiniciar SSH, y reiniciarlo no corta las sesiones abiertas.

```bash
sudo sed -i 's/^AllowUsers andres$/AllowUsers andres deploy/' /etc/ssh/sshd_config.d/00-pintech.conf
sudo sshd -t && sudo systemctl restart ssh
sudo sshd -T | grep -i '^allowusers'
```

Tiene que mostrar `andres` y `deploy`. En una terminal **nueva**, `ssh contabo` tiene que seguir entrando. Si no entra,
en la segunda terminal se devuelve el cambio (ver «Cómo se deshace»).

**4. Mac: generar la llave de staging y guardar los secretos en GitHub.** La llave privada va directo al entorno de
GitHub y se borra del Mac: no se puede volver a leer, ni hace falta (si se pierde, se genera otra). La huella del
servidor se lee por tu conexión SSH de confianza, nunca con `ssh-keyscan`, que le creería a cualquiera que suplante al
servidor. La IP también va como secreto, porque el túnel la oculta y los registros son públicos.

```bash
REPO=Pintech-Colombia/bepro-gestion-planta-pintech
HOST="$(ssh -G contabo | awk '/^hostname /{print $2}')"
KEYDIR="$(mktemp -d)"
ssh-keygen -q -t ed25519 -N '' -C pintech-deploy-staging -f "$KEYDIR/deploy"
gh secret set DEPLOY_SSH_KEY --env staging --repo "$REPO" < "$KEYDIR/deploy"
ssh contabo 'cat > ~/deploy-staging.pub' < "$KEYDIR/deploy.pub"
rm -rf "$KEYDIR"
printf '%s' "$HOST" | gh secret set DEPLOY_HOST --env staging --repo "$REPO"
ssh contabo 'cat /etc/ssh/ssh_host_ed25519_key.pub' | awk -v h="$HOST" '{print h, $1, $2}' \
  | gh secret set DEPLOY_KNOWN_HOSTS --env staging --repo "$REPO"
gh secret list --env staging --repo "$REPO"
```

Tiene que listar los tres secretos.

**5. Servidor: autorizar la llave, limitada a un comando** (`authorized_keys.example`).

```bash
sudo install -d -o deploy -g deploy -m 700 /home/deploy/.ssh
printf 'restrict,command="sudo -n /usr/local/bin/pintech-deploy staging $SSH_ORIGINAL_COMMAND" %s\n' "$(cat ~/deploy-staging.pub)" \
  | sudo tee /home/deploy/.ssh/authorized_keys > /dev/null
sudo chown deploy:deploy /home/deploy/.ssh/authorized_keys
sudo chmod 600 /home/deploy/.ssh/authorized_keys
rm -r ~/deploy-staging.pub ~/pintech-install
sudo cut -c1-100 /home/deploy/.ssh/authorized_keys
```

**6. Mac: comprobar que tu llave no sirve para `deploy`.** Tiene que responder `Permission denied (publickey)`.

```bash
ssh -F /dev/null -o IdentitiesOnly=yes -i ~/.ssh/id_ed25519_contabo deploy@"$(ssh -G contabo | awk '/^hostname /{print $2}')" true
```

La prueba de que la llave de GitHub funciona es el siguiente merge a `develop`: el job «desplegar en staging» tiene que
terminar en verde.

**Producción, cuando exista `/srv/pintech/prod`:** los pasos 4 y 5 con `production` como entorno de GitHub y `prod` en
el `command=`, otra llave (`-C pintech-deploy-production`) y `sudo tee -a` para **agregar** la línea en vez de reemplazar
el archivo.

**Cómo se deshace** (en el servidor; no afecta a los contenedores):

```bash
sudo rm /etc/sudoers.d/pintech-deploy
sudo userdel -r deploy
sudo sed -i 's/^AllowUsers andres deploy$/AllowUsers andres/' /etc/ssh/sshd_config.d/00-pintech.conf
sudo sshd -t && sudo systemctl restart ssh
```

Y en GitHub se borran los secretos: `gh secret delete DEPLOY_SSH_KEY --env staging --repo <repo>` (igual con los otros
dos).
