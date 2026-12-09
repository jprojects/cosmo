# Cambios

Formato: una sección por versión, la más reciente arriba. Cada versión se etiqueta en git como `vX.Y.Z`.

## 0.10.3 — 2026-12-09

- AfiLoginClient 0.1.2: espera al menos 30 s la respuesta de AFI Login (antes 10: con el hosting lento daba «AFI Login
  no responde») y reintenta una vez si no ha podido conectar. `afi_login.timeout` por defecto, 30.

## 0.10.2 — 2026-11-30

- AFI Login: la URL de vuelta que se propone para una tienda Nebula es la de su gestión (`/admin/index.php?r=afi-callback`;
  antes, la de la tienda, que no la atiende). Pulsar (`/afi-callback.php`) y Stellar (`/index.php?r=afi-callback`) en la
  lista de aplicaciones de los clientes de AFI Login.

## 0.10.1 — 2026-11-25

- `AfiLoginClient.php` 0.1.1 (de AFI Login 0.2.2): sin el aviso de obsoleto de PHP 8.5 al entrar con AFI.

## 0.10.0 — 2026-11-25

- **Entrar con AFI**: con `afi_login.client_id` y `client_secret`, la entrada ofrece el login único de AFI junto al usuario
  y la contraseña de siempre. Cada usuario se vincula con `afi` (el email de su cuenta de AFI); el rol sigue saliendo de la
  configuración. Exige haber entrado con verificación en dos pasos (`afi_login.require_2fa`). Usuarios solo con `afi`,
  sin contraseña. Al salir, enlace para salir también de AFI Login.

## 0.9.0 — 2026-11-25

- **AFI Login**: gestión del login único de AFI (`login.aficat.com`, AFI Login 0.2.0+) con su API de administración.
  Cuentas del personal y de los clientes (email de entrada `@clients.afi.cat` y email de contacto aparte), contraseña
  provisional que se enseña una sola vez, quitar el 2FA, desbloquear, cerrar sesiones, desactivar y eliminar; accesos
  por instalación, por aplicación o a todo, con rol; registro de cada cuenta. En la ficha de cada instalación, recuadro
  *AFI Login*: activarlo (con la URL de vuelta propuesta según la aplicación y el fragmento para su `config.local.php`),
  quién puede entrar, secreto nuevo, desactivar y quitar. Configuración en `afi_login`.

## 0.8.0 — 2026-11-18

- **Sincronizaciones** de las webs de AFI (ecommerce ↔ FactuSOL, usuarios ↔ Campaign Monitor…): las webs informan con
  `client/SyncLogger.php` (PHP 8.1+, sin dependencias, con cola local si Cosmo no responde y enmascarado de datos
  personales) a una API de ingesta nueva (`index.php/api/v1/…`, token por web, idempotente, auto-registro de las
  integraciones). Resumen con semáforo, KPI y ejecuciones por hora; ejecuciones con filtros y su detalle con la petición
  y la respuesta de cada registro fallido; buscador por referencia; alertas por error, caída (heartbeat), ejecución
  colgada y umbral, sin repetirse y con resumen periódico, por webhook, email (SMTP), Telegram o incidencia en SAT;
  silenciar; relanzar y reintentar registros con una petición firmada (HMAC) a la web (`client/SyncPanelResync.php`);
  «Explicar error» con la API de Claude. Retención: 30 días de eventos, 180 de ejecuciones (luego totales diarios).
- `bin/cron.php --sync` (cada 5 minutos), con su propio bloqueo.
- **Software**: accesos directos a las herramientas internas (Pulsar, SAT, Stellar), en `software` de la configuración.

## 0.7.1 — 2026-11-16

- Guía de edición: aviso cuando la de una web es de una edición anterior del editor y el panel (Neutron 1.30.0+,
  `site.guide.outdated`), en la ficha, en los avisos y en `cosmo_instalaciones`. `cosmo_guia` le pasa a `generar.py` si la
  web tiene SEO e IA (lo dice su estado), para que la guía los explique.

## 0.7.0 — 2026-11-16

- **Guía de edición de las webs Neutron** (1.28.0+): la ficha dice si la web tiene guía, cuándo se hizo y si se ha quedado
  vieja (Neutron 1.29.0+: ha cambiado la estructura de la web o se han editado muchos campos después), con su aviso.
- MCP: herramienta nueva **`cosmo_guia`**, que regenera la guía de una web en el ordenador donde corre el MCP (copia de
  `site/`, `generar.py` del repositorio de Neutron) y la sube a su panel. `cosmo_instalaciones` dice el estado de la guía.
- API del MCP: acciones `site-backup`, `backup-file`, `backup-delete` y `guide-upload` (rol de operador).

## 0.6.0 — 2026-11-12

- **MCP para Claude Code** (`bin/mcp.php`): desde VS Code, Claude ve las instalaciones y las versiones publicadas y,
  cuando se lo pides, actualiza unas instalaciones o todas las desactualizadas de una aplicación, con tu confirmación.
- **API con token** (`?r=api`) para el MCP: token personal por usuario (`api_token`, `php bin/api-token.php`), con los
  permisos de su rol. Las etiquetas recién subidas se ven al momento.

## 0.5.1 — 2026-11-10

- Las webs Neutron (1.16.0+) mandan el gasto de su IA del editor igual que Quasar: sale en el panel, en la ficha (como
  «IA en el editor») y en los avisos del límite mensual.

## 0.5.0 — 2026-11-10

- **Campañas**: avisos de AFI en el inicio del panel de las webs Neutron (1.14.0+), para todas o para unas concretas
  y con caducidad. Se envían al guardar y se pueden volver a enviar; cada campaña muestra sus vistas y clics.

## 0.4.0 — 2026-11-05

- **Nebula** (la tienda online, `jprojects/nebula`, 0.1.0 o superior) en `apps`: se da de alta, se actualiza desde
  sus etiquetas y se hacen copias (completa, BD o ficheros) igual que Quasar. No se instala desde Cosmo.

## 0.3.2 — 2026-10-28

- Nueva instalación: se admite la carpeta `/` para un FTP propio del dominio, que entra directamente en su carpeta
  (las comprobaciones de carpeta vacía y de que la URL la sirve siguen protegiendo).

## 0.3.1 — 2026-10-28

Nueva instalación: la carpeta del dominio.

- El FTP ya no crea carpetas: una ruta mal escrita daba una carpeta nueva que el dominio no servía y el instalador
  no se encontraba. Ahora avisa de que la carpeta no existe.
- Antes de subir el paquete, Cosmo sube el instalador y lo pide por la URL para confirmar que la carpeta es la
  raíz del dominio y que ejecuta PHP.
- Borrar por FTP no funcionaba (el `DELE` se enviaba desde la raíz del FTP): lo subido se queda limpio si falla.

## 0.3.0 — 2026-10-28

Instalaciones nuevas desde Cosmo, por FTP.

- **Servidores**: el FTP de cada cuenta de hosting (contraseña cifrada, FTPS), con prueba de conexión.
- **Plantilla de configuración** de Quasar para las instalaciones nuevas: idioma, con qué se entra, verificación en
  dos pasos, SMTP, límite de la IA y tablas de informes.
- **Nueva instalación**: con el dominio y la base de datos ya creados en el hosting, Cosmo comprueba la carpeta y el
  HTTPS, sube el paquete y un instalador de un solo uso, instala (configuración, tablas, administrador con
  contraseña generada), da de alta la instalación, la comprueba y hace la primera copia. Vuelta atrás si falla.
  Explorador de carpetas del FTP. Requiere Quasar 0.10.0 o superior.
- Confirmación genérica `data-confirm` en formularios y botones; copiar al portapapeles.

## 0.2.1 — 2026-10-28

Compatibilidad con PHP 8.5.

- Fuera las llamadas a `curl_close()` (sin efecto desde PHP 8.0 y obsoleta en 8.5): con PHP 8.5 la página de
  versiones, las comprobaciones de las instalaciones y los avisos daban error 500.
- Los avisos de obsolescencia de PHP se anotan en el log como `WARNING` y ya no interrumpen la página; el resto de
  avisos y errores sigue igual.

## 0.2.0 — 2026-10-26

Varias aplicaciones: Quasar y Neutron (y las que repliquen su API remota).

- Config `apps` (nombre, repositorio de GitHub, primera versión con API remota y tipos de copia de cada una), con
  Quasar y Neutron de serie. `github.repo` de las configuraciones anteriores sigue valiendo como repositorio de Quasar.
- Cada instalación tiene su aplicación (las ya dadas de alta pasan a Quasar). Al probar la conexión se detecta por el
  `app` del estado; si una instalación responde como otra aplicación, se avisa y no se actualiza.
- Panel: aplicación y versión de cada instalación, última versión por aplicación, filtro por aplicación y
  «Actualizar a la última» lleva cada una a la última de la suya. Página de versiones por aplicación.
- Copias con los tipos de cada aplicación (Neutron: completa o solo el contenido de `site/`).
- Avisos de Neutron: formulario sin reCAPTCHA, sin contraseña del editor y `site/` sin permiso de escritura.
- Caché de GitHub y paquetes descargados por aplicación (`github-{app}-…`, `{app}-X.Y.Z.zip`).

## 0.1.0 — 2026-10-23

Primera versión: panel central de instalaciones de Quasar (estado, avisos de salud, actualizaciones desde GitHub con
copia previa, autoprueba y vuelta atrás, copias de seguridad locales y en Cosmo, copias programadas, log,
integridad, mantenimiento, disponibilidad, actividad, avisos por webhook y usuarios con roles).
