# Cosmo

Panel central para controlar las instalaciones de **Quasar**, **Neutron**, **Nebula** y las aplicaciones que vengan: ver
en qué versión está cada una y cómo están, actualizarlas desde GitHub, hacer y guardar copias de seguridad y
saber quién hizo qué. También supervisa las **sincronizaciones** de las webs de AFI (ecommerce ↔ FactuSOL, usuarios ↔
Campaign Monitor…) y reúne los accesos al **software** interno.

PHP 8.1+ sin dependencias y **sin base de datos**: los datos son ficheros JSON en `storage/`.
Habla con cada instalación por su API remota (`?r=remote`): la definió Quasar (0.2.0 o superior) y Neutron
(1.0.0 o superior) y Nebula (0.1.0 o superior, la tienda online) la replican con las mismas acciones y respuestas.
Las instalaciones nuevas desde Cosmo (por FTP) son solo de Quasar: Nebula y Neutron se instalan a mano y se dan de
alta para actualizarlas y hacer copias.

## Qué hace

- **Panel de instalaciones**: aplicación y versión (y si hay una más nueva de esa aplicación), estado
  (responde / caída), PHP, última copia, errores del log en 24 h y avisos. Búsqueda, filtros (también por
  aplicación) y operaciones sobre varias a la vez (actualizar cada una a la última de su aplicación, copia,
  comprobar).
- **Avisos de salud** por instalación: caída, BD sin conexión, modo mantenimiento, `debug` activado, sin HTTPS,
  correo en modo `log`, errores en el log, sin copias o copias antiguas, ficheros del núcleo cambiados a mano,
  poco disco, sin permiso de escritura, extensiones que faltan, PHP sin soporte, reloj desfasado. En Neutron,
  además: formulario sin reCAPTCHA, sin contraseña del editor y `site/` sin permiso de escritura. Si una
  instalación responde como otra aplicación distinta de la dada de alta, se avisa y no se actualiza.
- **Actualizaciones** desde las etiquetas `vX.Y.Z` de GitHub, con el CHANGELOG de lo que cambia. Copia previa,
  mantenimiento, autoprueba con vuelta atrás automática, migración de BD y comprobación final.
- **Copias de seguridad** de los tipos de cada aplicación (Quasar y Nebula: completa, BD o ficheros; Neutron: completa o
  solo el contenido de `site/`): se crean en la instalación y se pueden descargar o
  guardar en Cosmo (segunda ubicación, con sha256 verificado). Copias programadas diarias o semanales.
- **Filtrado con IA** (Quasar 0.5.0+): si cada instalación lo tiene activado, modelo, gasto del mes respecto a su
  límite, consultas y errores. Total del mes en el panel, filtro «Con IA» y avisos al 80 % y al agotar el límite.
- **Log** e **integridad** de cada instalación, **mantenimiento** on/off y **disponibilidad** (uptime y tiempo
  de respuesta de 7 días).
- **Actividad**: registro de todas las acciones (usuario, IP, resultado), filtrable.
- **Campañas** (Neutron 1.14.0+): avisos de AFI en el inicio del panel de las webs (`/admin/`), con un botón a una
  página (un servicio, una promoción), para todas las webs o para unas concretas y con fecha de caducidad. Vistas y
  clics de cada una.
- **Sincronizaciones** de las webs de AFI: cada web informa de sus ejecuciones con `client/SyncLogger.php`; Cosmo
  enseña el estado de todas, el detalle de cada ejecución y de cada registro fallido, busca por referencia, avisa si
  una falla o deja de ejecutarse y permite relanzarla o reintentar registros (ver abajo).
- **Software**: accesos directos a las herramientas internas (Pulsar, SAT, Stellar…), en `software` de la configuración.
- **AFI Login** (el login único de AFI, `login.aficat.com`): cuentas del personal y de los clientes, a qué instalaciones
  entra cada una y con qué rol, y activar «Entrar con AFI» en cada instalación (ver abajo).
- **Avisos por webhook** (Slack/Mattermost, Discord, ntfy o JSON) cuando una instalación cae o se recupera,
  o falla una copia o una actualización.
- Usuarios en la configuración, con tres roles.

## Instalación

```bash
php bin/setup.php                  # comprueba el entorno y crea config/config.local.php
php -S localhost:8080 -t public    # en producción, DocumentRoot → public/
```

`setup.php` genera la **clave de cifrado** de los tokens (`key`) y el primer usuario administrador.
Guarda una copia de `config/config.local.php`: sin la clave hay que volver a introducir los tokens.

Requiere las extensiones `curl`, `zip`, `mbstring`, `json` y `sodium` u `openssl` (para cifrar los tokens). `storage/` necesita permiso de
escritura y debe quedar fuera de la web (si el hosting no permite apuntar a `public/`, el `.htaccess` de la
raíz lo redirige todo allí).

### Cron

Comprobaciones, copias programadas y sincronizaciones:

```cron
*/10 * * * * php /ruta/a/cosmo/bin/cron.php --check --backups --quiet
*/5 * * * *  php /ruta/a/cosmo/bin/cron.php --sync --quiet
```

`--check` solo comprueba, `--backups` solo hace las copias programadas y `--sync` las tareas de las sincronizaciones
(sin opciones, todo). Nunca corren dos a la vez; las sincronizaciones tienen su propio bloqueo, para que una copia larga
no retrase sus avisos.

### Aplicaciones y GitHub

Las aplicaciones que se pueden dar de alta están en `apps` (`config/config.php`): nombre, repositorio de GitHub,
primera versión con API remota (`min_version`) y tipos de copia (`backups`). La clave es el identificador que
la aplicación devuelve en su estado (`"app": "neutron"`). Para añadir una nueva basta con una entrada más,
siempre que su API remota replique la de Quasar.

Si los repositorios son privados, crea un token *fine-grained* con acceso a ellos y permiso
**Contents: Read-only**, y ponlo en `config.local.php`:

```php
'github' => ['token' => 'github_pat_…'],
'apps' => ['neutron' => ['repo' => 'otra-cuenta/neutron']],   // solo si cambia algo de config.php
```

(El antiguo `github.repo` se sigue respetando como repositorio de Quasar.)

Las etiquetas y el CHANGELOG se guardan 10 minutos en caché (`github.cache_ttl`); los paquetes descargados
se guardan en `storage/packages` (una etiqueta publicada no cambia).

## Usuarios

En `config/config.local.php`:

```php
'users' => [
    'kim'  => ['name' => 'Kim',  'email' => 'kim@example.com', 'password' => '$2y$…', 'role' => 'admin'],
    'joan' => ['name' => 'Joan', 'password' => '$2y$…', 'role' => 'operator'],
    'anna' => ['name' => 'Anna', 'password' => '$2y$…', 'role' => 'viewer', 'active' => false],
],
```

El hash se genera con `php bin/hash-password.php`. Quitar un usuario de la lista (o `active => false`) cierra
su sesión en la siguiente petición.

| Rol | Puede |
|---|---|
| `admin` | todo: dar de alta, editar y eliminar instalaciones |
| `operator` | comprobar, copias, actualizar, migrar y mantenimiento |
| `viewer` | solo consultar |

Tras `login_max_attempts` fallos (por usuario o por IP) el acceso se bloquea `login_lockout` segundos.

## Dar de alta una instalación

1. En la instalación, en su `config.local.php` (`config/config.local.php` en Quasar; el botón **Generar** del
   formulario de Cosmo crea un token y enseña el fragmento a pegar):

   ```php
   'remote' => ['token' => '…64 caracteres…', 'allow_ips' => ['IP del servidor de Cosmo']],
   ```

2. En Cosmo: **Nueva instalación**, con la aplicación, la URL donde se abre y el mismo token. **Probar
   conexión** lo comprueba sin guardar y elige la aplicación que detecta.

Las instalaciones dadas de alta antes de que hubiera varias aplicaciones son de Quasar.

Las instalaciones con Quasar 0.1.x se ven (versión y estado básico), pero para copias y actualizaciones hay
que subirlas a mano a la 0.2.0 la primera vez.

## Instalaciones nuevas desde Cosmo (por FTP)

*Servidores → Nueva instalación* instala una aplicación desde cero en un hosting compartido sin SSH (p. ej.
Webempresa con wePanel). Por ahora, **Quasar** (0.10.0 o superior).

**Una vez:** *Servidores → Nuevo servidor* con el FTP de la cuenta de hosting (contraseña cifrada, FTPS por
defecto; **Probar conexión** lo comprueba) y *Plantilla de Quasar* con lo que se repite en todos los clientes:
idioma, con qué se entra (usuario o email), verificación en dos pasos, SMTP (contraseña cifrada), límite mensual
de la IA y tablas de los informes.

**En cada cliente:** en el panel del hosting se crea el dominio (con su SSL) y una base de datos con su usuario.
En Cosmo, el formulario: servidor, URL, carpeta del dominio (con un explorador del FTP), versión, datos de la base
de datos, administrador y, opcional, la clave de la IA y los datos de ejemplo. Cosmo:

1. Comprueba que la carpeta existe (nunca la crea) y está vacía (salvo lo que deja el hosting: `index.html`,
   `.htaccess`, `cgi-bin`…) y que el dominio responde por HTTPS con un certificado válido. Si algo falla, no toca nada.
2. Sube por FTP un instalador de un solo uso (`cosmo-install-….php`) que solo guarda el sha256 de una clave y caduca
   a los 15 minutos, y lo pide por la URL: si no responde, la carpeta no es la raíz del dominio (o el dominio no
   ejecuta PHP), lo borra y avisa. Después sube el paquete de la versión (el mismo ZIP de las actualizaciones).
3. Lo llama por HTTPS con la clave y los datos. El instalador descomprime el paquete (conserva el `.htaccess` del
   hosting delante del de la aplicación), hace `require` de `bin/cosmo-setup.php` de la aplicación —que escribe
   `config.local.php` (plantilla + base de datos + URL + token de Cosmo generado), crea las tablas y el
   administrador y, sin datos de ejemplo, quita los módulos de ejemplo— y se borra junto con el paquete. Si algo
   falla, deshace lo descomprimido: se puede repetir sobre la carpeta limpia.
4. Da de alta la instalación en el panel, la comprueba y hace la primera copia (guardada también en Cosmo).

La contraseña del administrador la genera Cosmo y se enseña **una sola vez** al terminar. La de la base de datos y la
clave de la IA van a la instalación; Cosmo no las guarda. Solo para pruebas en local se admite `http://` en
`localhost` / `127.0.0.1`.

## Campañas

*Campañas → Nueva campaña*: título, texto, botón con su enlace, «hasta» (opcional) y a qué webs Neutron va (todas,
también las que se den de alta después, o las marcadas). Se escriben en el idioma de los clientes: el panel no los
traduce.

**Guardar y enviar** (y *Eliminar*) la manda en el momento: cada web recibe la lista entera de sus campañas con la
acción remota `announcements-set` de Neutron, así que quitar, cambiar o caducar una es volver a enviar. Las caducadas
no se envían. La respuesta trae las **vistas** (una por sesión del panel de la web) y los **clics** del botón de cada
campaña, que salen en la lista con el porcentaje. **Enviar ahora** vuelve a enviar y actualiza las cifras; si una web
no responde, se conservan sus últimas cifras y la campaña lo marca.

Las webs con una versión anterior a Neutron 1.14.0, o de las que no hay estado, no se tocan y salen en la lista para
actualizarlas. Datos en `storage/data/campaigns.json`. Crear y editar requiere el permiso `manage`; enviar, `operate`.

## Sincronizaciones

Panel para supervisar las sincronizaciones que corren en las webs de AFI. **Cosmo no ejecuta la sincronización**: cada web
sigue sincronizando como hasta ahora e **informa** a Cosmo con un cliente ligero. Sin base de datos, como el resto: todo
el acceso a los datos está en `Services/Sync/SyncStore` (ficheros en `storage/data/sync/`), así que pasar a MySQL un día
sería cambiar esa clase.

**Pantallas** (*Sincronizaciones*): resumen (semáforo por web e integración, ejecuciones y % de correctas en 24 h,
registros fallidos pendientes, alertas abiertas y ejecuciones por hora de 48 h), ejecuciones (filtros por web,
integración, estado y fechas), detalle de una ejecución (eventos con la petición y la respuesta, **Reintentar** los
reintentables y **Explicar error** con IA), integraciones (frecuencia esperada, margen, canales de aviso, silenciar),
webs (token, secreto HMAC, **Probar conexión**), buscador por referencia (`1234`, `A-2026-0099`: todo su historial) y
alertas. Ver: todos los roles; relanzar, reintentar, explicar, silenciar y resolver: `operator`; webs e integraciones:
`admin`. Todo queda en la actividad.

### En cada web

1. *Webs → Nueva web*: Cosmo genera el **token de ingesta** y el **secreto HMAC** y los enseña **una sola vez** (guarda
   solo el sha256 del token y el secreto cifrado). Se pueden renovar.
2. Copia `client/SyncLogger.php` (PHP 8.1+, un fichero, solo cURL; también se descarga desde la ficha de la web) y úsalo
   en el script de la sincronización:

   ```php
   require_once __DIR__ . '/SyncLogger.php';
   $log = SyncLogger::start('factusol_pedidos', ['endpoint' => 'https://cosmo.aficat.com/index.php/api/v1', 'token' => '…', 'trigger' => 'cron']);
   foreach ($pedidos as $p) {
       try {
           $res = $factusol->crearFactura($p);
           $log->item(true, "Pedido {$p->id} sincronizado", ['local_ref' => $p->id, 'remote_ref' => $res->codigo]);
       } catch (Throwable $e) {
           $log->item(false, $e->getMessage(), ['local_ref' => $p->id, 'request' => $payload, 'response' => $respuesta, 'retryable' => true]);
       }
   }
   $log->finish();     // ok, o warning si algún registro ha fallado; $log->fail($e) para un error que la aborta
   ```

   Nunca rompe la sincronización: no lanza excepciones, espera como mucho 3 s y, si Cosmo no responde, lo guarda en una
   cola local que reenvía la siguiente ejecución (lo que Cosmo rechaza con 4xx no se repite). Enmascara emails,
   teléfonos, NIF, IBAN, tarjetas, contraseñas y tokens antes de enviar (y Cosmo lo vuelve a hacer). Si el script acaba
   sin `finish()` (un `exit`, un error fatal), la ejecución se cierra con error. Los registros correctos sin referencia
   solo cuentan; los que la tienen van al índice del buscador (sin detalle). También `SyncLogger::heartbeat()` para
   procesos largos y `SyncLogger::ping()`. `php client/test-sync.php --endpoint=… --token=…` simula una sincronización.
3. La integración aparece sola la primera vez que la web informa. En *Integraciones*, ponle nombre y, si corre con un
   cron, **cada cuántos minutos** y el margen: así Cosmo avisa si deja de ejecutarse.
4. Opcional, para **relanzar y reintentar** desde el panel: un endpoint en la web con `client/SyncPanelResync.php`
   (`SyncPanelResync::handle($secreto, fn ($integracion, $refs) => …, ['factusol_pedidos'])`), y su URL en la ficha.
   Cosmo firma cada petición (`X-SP-Timestamp`, `X-SP-Signature` = HMAC-SHA256 de timestamp + cuerpo, ±5 min); la web
   responde 202 y la lanza con `trigger => 'panel'` (solo los `local_refs` si es un reintento). En Joomla, una tarea de un
   componente o plugin; en el framework de AFI, una vista que llama al modelo de la sincronización.

### API de ingesta

`index.php/api/v1/…` (también `/api/v1/…` con el `.htaccess` de `public/`, o `index.php?r=sync-api&p=…`), solo por HTTPS,
con `Authorization: Bearer <token>`: `GET ping`, `POST runs/start`, `POST runs/events` (máx. 500), `POST runs/finish` y
`POST heartbeat`. JSON `{"ok": true}` o `{"ok": false, "error": "…"}`. Idempotente por `run_uuid`; un `finish` (o unos
eventos) de una ejecución cuyo `start` se perdió la crea igualmente. Límites: 120 peticiones por minuto y web
(`sync.rate_limit`, 429) y 1 MB por petición (413).

### Avisos

`bin/cron.php --sync` (cada 5 minutos) marca como **caída** la integración que pasa «cada» + margen sin ejecución ni
heartbeat, da por **colgada** (error) la ejecución abierta más de 2 h, manda el **resumen** de las alertas abiertas cada
6 h y aplica la retención de noche. Además hay alerta por **error** de una ejecución y por **umbral** (más del 50 % de las
últimas 10 con fallos, o una que tarda más de 3 veces la media: `sync.threshold`). Una alerta no se repite mientras
sigue abierta (cuenta las veces); una ejecución correcta la resuelve y avisa de que se ha recuperado. Se puede
silenciar una integración unas horas.

Canales por integración, configurados en `sync` de `config.local.php`: **webhook** (el de `notify`), **email**
(`sync.email`: SMTP con STARTTLS/SSL, o `mail()`), **Telegram** (`sync.telegram`: bot, chat y, en un grupo con temas, `thread_id` del topic) e **incidencia en SAT**
(`sync.helpdesk`: la API de Asteroid con un token personal; el proyecto, el de la ficha de la web o el de por defecto).
Para que los avisos lleven enlace a la ejecución, `sync.public_url`.

**Explicar error (IA)** manda el mensaje y los extractos (ya enmascarados) del evento a la API de Claude
(`sync.ai`: `api_key` o `ANTHROPIC_API_KEY`; por defecto `claude-opus-5-5` con esfuerzo bajo) y guarda la explicación.

### Datos y retención

Eventos con extractos, detalle de las ejecuciones e índice de referencias: 30 días (`sync.events_days`). Resumen de las
ejecuciones: 180 días (`sync.runs_days`); antes de borrarlo pasa a totales diarios (`stats.json`). Alertas resueltas:
90 días.

## Software

*Software* enseña tarjetas con los accesos directos a las herramientas internas de AFI. Se definen en `software`
(`config/config.php`: nombre, URL, descripción e icono de `templates/icons.php`); en `config.local.php` se sustituye
la lista entera.

## AFI Login

*AFI Login* gestiona el login único de AFI (proyecto `afi-login`, en `login.aficat.com`) con su API de administración:

- **Cuentas**: del personal de AFI (entran con su email y la verificación en dos pasos es obligatoria) y de los clientes
  (entran con `nom@clients.afi.cat`, sin buzón: si se escribe sin @ se añade el dominio). El **email de contacto** es el
  real, el que reciben las aplicaciones para los avisos. Al crearla o restablecerla se enseña una sola vez la contraseña
  provisional, que se cambia al entrar. Quitar el 2FA, desbloquear, cerrar sesiones, desactivar y eliminar; registro de
  lo que ha hecho cada cuenta.
- **Accesos**: a una instalación concreta, a todas las de una aplicación o a todo (estos dos, solo el personal), con un
  rol (`admin`, `editor`, `viewer` u otro que entienda la aplicación).
- **Aplicaciones**: en la ficha de una instalación, *Activar AFI Login* la da de alta con la URL de vuelta propuesta
  según la aplicación (`afi_login.callbacks`) y enseña una sola vez el fragmento para su `config.local.php`. Secreto
  nuevo, desactivar y quitar, desde la ficha o desde la pestaña *Aplicaciones*.

Configuración, en `config.local.php` (el token lo genera `php bin/api-token.php` en AFI Login, que enseña también la línea
para el `config.local.php` de allí):

```php
'afi_login' => ['url' => 'https://login.aficat.com', 'token' => '…'],
```

Consultar, cualquier rol; cambiar, solo `admin`. Lo que se hace queda en la actividad de Cosmo y, con el usuario de Cosmo,
en el registro de AFI Login.

### Entrar en Cosmo con AFI

Cosmo es también una aplicación de AFI Login: con `client_id` y `client_secret` en `afi_login` la página de entrada
ofrece *Entrar con AFI* además del usuario y la contraseña de siempre. Cada usuario se vincula con su cuenta de AFI
(el email con que entra allí) y el rol sigue siendo el de la configuración de Cosmo:

```php
'users' => ['kim' => ['name' => 'Kim', 'password' => '$2y$…', 'afi' => 'kim@aficat.com', 'role' => 'admin']],
'afi_login' => ['url' => 'https://login.aficat.com', 'token' => '…', 'client_id' => 'cosmo', 'client_secret' => '…'],
```

En AFI Login, el cliente de Cosmo tiene como URL de vuelta `<URL de Cosmo>/index.php?r=afi-callback` y como URL
después de salir `<URL de Cosmo>/index.php?r=login`; la cuenta necesita acceso a ese cliente (el personal con acceso a
todo ya lo tiene). Por defecto solo deja entrar si se ha entrado en AFI con la verificación en dos pasos
(`afi_login.require_2fa`). Un usuario con `afi` y sin `password` solo puede entrar con AFI. Al salir de Cosmo se ofrece
salir también de AFI Login (si no, en ese navegador se vuelve a entrar sin contraseña mientras dure su sesión).

## Cómo es una actualización

Desde la ficha (o varias a la vez desde el panel), Cosmo:

1. Pide el estado y comprueba que la versión destino tiene sentido (no es la misma, no es anterior salvo que
   se permita, no baja de su `min_version`, la instalación es de la aplicación dada de alta, el paquete cabe
   en el `upload_max_filesize` del hosting).
2. Descarga de GitHub el ZIP de la etiqueta del repositorio de su aplicación y comprueba que su `VERSION` coincide.
3. Lo sube a la instalación, que hace la copia previa, entra en mantenimiento, copia solo los ficheros del
   núcleo (su `core.json`), se autoprueba y, si la versión nueva no arranca, lo deshace todo.
4. Pide la migración (BD en Quasar; carpetas de datos en Neutron) y la instalación sale del mantenimiento.
5. Vuelve a comprobar el estado y confirma la versión.

Si la migración falla, la instalación se queda en mantenimiento y la ficha ofrece **Reintentar migración**.
Si alguien cambió a mano ficheros del núcleo, la actualización se detiene y los enumera; se puede forzar.

## MCP para Claude Code

`bin/mcp.php` es un servidor MCP local (stdio, sin dependencias, como el de Asteroid) para que Claude Code, desde
VS Code y en cualquier proyecto, vea las instalaciones y las **actualice cuando se lo pidas**: p. ej. después de
etiquetar y subir una versión de Neutron, «actualiza las webs Neutron a la 1.27.0». Antes de actualizar enseña cuáles y
a qué versión y espera tu confirmación. Solo hay versiones etiquetadas y subidas a GitHub (`vX.Y.Z`): un commit sin
etiqueta no basta.

| Herramienta | Hace |
|---|---|
| `cosmo_instalaciones` | instalaciones (de una aplicación o todas) con su versión, la última publicada y si responden; `comprobar` pide el estado ahora |
| `cosmo_versiones` | versiones publicadas de una aplicación, su CHANGELOG y qué instalaciones hay en cada una |
| `cosmo_actualiza` | actualiza unas instalaciones concretas, o todas las desactualizadas de una aplicación, de una en una (la misma actualización del panel) |
| `cosmo_guia` | regenera la guía de edición (PDF) de una web Neutron 1.29.0+ con su contenido de ahora y la pone en su panel (ver abajo) |

Habla con la API de Cosmo (`?r=api`) con un **token personal** que tiene los permisos de tu rol (para actualizar,
`operator` o `admin`). Las etiquetas se consultan a GitHub en el momento (sin la caché de 10 minutos) y cada acción
queda en la actividad con tu usuario.

**Una vez**, en el servidor de Cosmo:

```bash
php bin/api-token.php kim     # enseña el token y la línea a pegar en el usuario de config.local.php
```

```php
'kim' => [ …, 'api_token' => '…sha256 del token…' ],
```

Cosmo solo guarda el sha256; para revocarlo, quita o cambia esa línea. En tu ordenador:

```bash
mkdir -p ~/.config/cosmo-mcp && (umask 077; echo 'cs_…' > ~/.config/cosmo-mcp/token)
claude mcp add cosmo --scope user -e COSMO_URL=https://cosmo.ejemplo.com -- php /ruta/a/cosmo/bin/mcp.php
```

(O el token en `COSMO_TOKEN`, o en otro fichero con `COSMO_TOKEN_FILE`.) Una actualización puede tardar minutos:
si el servidor web de Cosmo corta antes las peticiones largas, sube su tiempo límite (como para el panel).

### Guía de edición de las webs Neutron

Las webs Neutron (1.28.0+) enlazan su guía de edición en el panel (`site/guia-edicio.pdf`) y desde la 1.29.0 dicen si se ha
quedado vieja: si ha cambiado la estructura de la web desde que se hizo (plantilla, páginas, parciales, colecciones,
idiomas) o cuántos campos se han editado después. Cosmo lo enseña en la ficha (**Guía**) y en los avisos: sin guía (info),
guía de una edición anterior del editor y el panel o estructura cambiada (aviso) o 30 campos editados o más (info, `Health::GUIDE_STALE_EDITS`). `cosmo_instalaciones` lo dice en
cada web Neutron.

La guía se hace con Chromium, que el servidor de Cosmo no tiene: la regenera `cosmo_guia`, en el ordenador donde corre el
MCP. Pide a la web una copia de `site/` (por la API de Cosmo: `site-backup`, `backup-file`), la monta con el núcleo de la
versión que tiene instalada (la etiqueta del repositorio de Neutron, `NEUTRON_REPO`, por defecto `~/Projects/neutron`),
ejecuta `docs/guia-edicio/generar.py` y sube el PDF (`guide-upload` → acción remota `guide-set`). Después borra la copia.
El nombre y la dirección de la portada salen de la guía anterior o de la ficha; con `carpeta` deja también la guía en la
carpeta local de la web. Hace falta lo mismo que para `generar.py` (Python con PIL, Node 22, Chromium y `pdfunite`).

## Estructura

```
config/            config.php (+ config.local.php: clave, usuarios, token de GitHub; no versionar)
bin/               setup.php · hash-password.php · cron.php · api-token.php · mcp.php (MCP para Claude Code)
client/            SyncLogger.php · SyncPanelResync.php · test-sync.php (para las webs con sincronizaciones)
public/index.php   único punto de entrada
src/Core/          App (rutas), Auth, Session, View, Store (JSON), Crypto, Log
src/Services/      Apps, Installations, QuasarClient, GitHub, Monitor, Health, Operations, LocalBackups, Activity, Notifier
src/Services/Sync/ SyncStore (datos), SyncIngest (API), SyncAlerts, Channels, SmtpMailer, SyncMonitor (cron), Resync, Explainer, Mask
src/Controllers/   una clase por pantalla
templates/         plantillas PHP, assets/ (CSS y JS sin dependencias) e icons.php (Lucide)
storage/data/      installations.json (tokens cifrados), status/, history/, activity.jsonl, schedule.json, campaigns.json,
                   sync/ (webs, integraciones, ejecuciones por día, índice de referencias, alertas)
storage/backups/   copias guardadas en Cosmo, por instalación
storage/packages/  ZIP de cada versión ({aplicación}-X.Y.Z.zip)
storage/cache/     etiquetas y CHANGELOG de GitHub, por aplicación
storage/logs/      log de Cosmo
```

## Configuración

Ver `config/config.php`. Lo más habitual en `config.local.php`:

```php
return [
    'key' => '…',                                    // la genera bin/setup.php
    'users' => [ … ],
    'github' => ['token' => 'github_pat_…'],
    'notify' => ['webhook' => 'https://hooks.slack.com/services/…', 'format' => 'slack'],
    'monitor' => ['stale_backup_days' => 3],
    'backups' => ['local_keep' => 14],
];
```

## Seguridad

- Los tokens de las instalaciones se guardan cifrados (libsodium, o AES-256-GCM de OpenSSL si no está) con la clave de `config.local.php`.
- Todas las acciones exigen sesión, el rol adecuado y token CSRF; cada una queda en la actividad. La API del MCP
  (`?r=api`) exige en su lugar el token personal del usuario (`Authorization: Bearer`), con los permisos de su rol.
- Las peticiones a las instalaciones verifican el certificado SSL (se puede desactivar por instalación) y no
  siguen redirecciones.
- Cabeceras de seguridad y CSP estricta (sin scripts en línea).
- Restringe la API de cada instalación a la IP de Cosmo con `remote.allow_ips`.
- Las contraseñas del FTP de los servidores y del SMTP de las plantillas se guardan cifradas con la misma clave.
  Quien tenga acceso de administrador a Cosmo puede instalar en esos servidores: protege bien ese acceso.
- Sincronizaciones: token de ingesta por web (solo su sha256, revocable y renovable), secreto HMAC cifrado, API solo por
  HTTPS con límite por minuto y tamaño, enmascarado en la web y otra vez en Cosmo, retención limitada y acciones
  remotas firmadas con caducidad de 5 minutos.
- El instalador de las instalaciones nuevas es de un solo uso: clave aleatoria de 256 bits (solo su sha256 en el
  servidor), 15 minutos de vida, se borra al terminar (también si falla) y no sobrescribe una instalación existente.
