<?php
/**
 * Configuración base de Cosmo. Los valores propios (clave, usuarios, token de GitHub…)
 * van en config/config.local.php, que devuelve solo las claves a sobrescribir.
 * php bin/setup.php lo crea con la clave y el primer usuario.
 */
return [
    'app_name' => 'Cosmo',
    'debug' => false,
    'timezone' => 'Europe/Madrid',

    // Clave para cifrar los tokens de las instalaciones (32 bytes en base64). La genera bin/setup.php.
    // Si se pierde o se cambia, hay que volver a introducir los tokens.
    'key' => null,

    // Usuarios del panel. password = hash de password_hash():  php bin/hash-password.php
    // role: admin (todo, incluido dar de alta instalaciones) | operator (copias, actualizaciones,
    //       mantenimiento) | viewer (solo consulta)
    // api_token (opcional): sha256 del token de la API para el MCP de Claude Code (php bin/api-token.php)
    // afi (opcional): email con que entra en AFI Login, para «Entrar con AFI». Un usuario solo con afi (sin password)
    //       solo puede entrar así.
    'users' => [
        // 'kim' => ['name' => 'Kim', 'email' => 'kim@example.com', 'password' => '$2y$12$…', 'role' => 'admin'],
    ],

    'session_name' => 'COSMOSID',
    'session_lifetime' => 7200,       // segundos de inactividad (0 = sin límite)
    'login_max_attempts' => 5,        // intentos fallidos por usuario o IP antes de bloquear
    'login_lockout' => 900,           // segundos de bloqueo

    // Aplicaciones que se pueden dar de alta. Todas hablan la misma API remota (?r=remote) y dicen cuál son
    // en su estado ('app'); la clave es ese identificador.
    //   repo         repositorio de GitHub con las etiquetas vX.Y.Z
    //   min_version  primera versión con API remota (Cosmo no actualiza a una anterior)
    //   backups      tipos de copia que acepta la acción backup, con su nombre
    'apps' => [
        'quasar' => [
            'name' => 'Quasar',
            'repo' => 'jprojects/quasar',
            'min_version' => '0.2.0',
            'backups' => ['full' => 'Completa', 'db' => 'Base de datos', 'files' => 'Ficheros'],
        ],
        'neutron' => [
            'name' => 'Neutron',
            'repo' => 'jprojects/neutron',
            'min_version' => '1.0.0',
            'backups' => ['full' => 'Completa', 'db' => 'Contenido (site/)'],
        ],
        'nebula' => [
            'name' => 'Nebula',
            'repo' => 'jprojects/nebula',
            'min_version' => '0.1.0',
            'backups' => ['full' => 'Completa', 'db' => 'Base de datos', 'files' => 'Ficheros'],
        ],
    ],

    // Acceso a GitHub. Si los repositorios son privados hace falta un token (fine-grained, con acceso a los
    // repositorios de 'apps' y permiso Contents: read-only)
    'github' => [
        'token' => null,
        'cache_ttl' => 600,           // segundos que se guardan etiquetas y CHANGELOG
    ],

    // Peticiones a las instalaciones
    'http' => [
        'timeout' => 20,              // consultas (estado, log…)
        'long_timeout' => 900,        // copias, actualizaciones y descargas
        'concurrency' => 8,           // comprobaciones en paralelo
    ],

    'monitor' => [
        'history_days' => 30,         // historial de comprobaciones por instalación
        'stale_backup_days' => 7,     // avisa si la última copia es más antigua
        'disk_min_free' => 1073741824, // avisa con menos espacio libre (bytes)
    ],

    // Copias descargadas a Cosmo (storage/backups/{instalación}/)
    'backups' => [
        'local_keep' => 10,           // por instalación
    ],

    // Avisos a un webhook cuando una instalación cae o se recupera, o falla una copia o actualización.
    // format: slack (también Mattermost/Rocket.Chat) | discord | ntfy | json
    'notify' => [
        'webhook' => null,
        'format' => 'slack',
    ],

    // Software de AFI: accesos directos en «Software». icon = nombre de templates/icons.php.
    // En config.local.php se sustituye la lista entera (no se mezcla).
    'software' => [
        ['name' => 'Pulsar', 'url' => 'https://pulsar.aficat.com', 'description' => 'Auditorías SEO y análisis GEO (visibilidad en los buscadores con IA) y textos legales', 'icon' => 'search'],
        ['name' => 'SAT', 'url' => 'https://sat.aficat.com', 'description' => 'Help desk: incidencias, horas y wiki de los proyectos (Asteroid)', 'icon' => 'life-buoy'],
        ['name' => 'Stellar', 'url' => 'https://stellar.aficat.com', 'description' => 'Escáner de vulnerabilidades de webs y código, con informes para resolverlas', 'icon' => 'shield-alert'],
    ],

    // AFI Login (login.aficat.com): cuentas del personal y de los clientes, a qué entran y las aplicaciones que usan el
    // login. token: el de php bin/api-token.php de AFI Login (su sha256 va en 'admin_api.tokens' de allí).
    //   client_domain  lo que se añade a las cuentas de cliente si el email no lleva @
    //   callbacks      ruta de vuelta de cada aplicación, para proponer la redirect_uri al activarlo en una instalación
    'afi_login' => [
        'url' => null,                 // https://login.aficat.com
        'token' => null,
        'client_domain' => 'clients.afi.cat',
        // «Entrar con AFI» en el propio Cosmo: el cliente de Cosmo en AFI Login (sin ellos, solo el login de siempre).
        // redirect_uri y post_logout_uri: por defecto <URL de Cosmo>/index.php?r=afi-callback y ?r=login (tienen que estar
        // registradas así en AFI Login). require_2fa: solo deja entrar si se ha entrado en AFI con verificación en dos pasos.
        'client_id' => null,
        'client_secret' => null,
        'redirect_uri' => null,
        'post_logout_uri' => null,
        'require_2fa' => true,
        'timeout' => 10,
        'callbacks' => [
            'neutron' => '/admin/afi-callback.php',
            'quasar' => '/index.php?r=afi-callback',
            'nebula' => '/admin/index.php?r=afi-callback',     // la gestión de la tienda
            'stellar' => '/index.php?r=afi-callback',
            'pulsar' => '/afi-callback.php',
            'cosmo' => '/index.php?r=afi-callback',
        ],
    ],

    // Sincronizaciones de las webs de AFI (ecommerce ↔ FactuSOL, usuarios ↔ Campaign Monitor…). Cada web informa
    // con client/SyncLogger.php a la API de ingesta (?r=sync-api o /api/v1/…). Datos en storage/data/sync/.
    'sync' => [
        'public_url' => null,          // URL de Cosmo para los enlaces de los avisos (p. ej. https://cosmo.aficat.com)
        'events_days' => 30,           // días que se guardan los eventos (con extractos) y el índice de referencias
        'runs_days' => 180,            // días que se guardan las ejecuciones; después quedan solo los totales diarios
        'alerts_days' => 90,           // días que se guardan las alertas resueltas
        'rate_limit' => 120,           // peticiones por minuto y web
        'max_payload' => 1048576,      // bytes por petición
        'hung_minutes' => 120,         // una ejecución sin cerrar después de esto se da por colgada
        'default_grace' => 15,         // minutos de margen por defecto de las integraciones nuevas
        'default_channels' => ['webhook'],   // webhook (el de 'notify') | email | telegram | helpdesk
        'reminder_hours' => 6,         // resumen de las alertas que siguen abiertas
        // Umbrales: más de failed_pct % de ejecuciones con fallos en las últimas «runs», o una ejecución que tarda
        // más de slow_factor veces la media de las anteriores
        'threshold' => ['runs' => 10, 'failed_pct' => 50, 'slow_factor' => 3],
        'email' => [
            'to' => [],                // destinatarios
            'from' => null,
            // Sin smtp.host se usa mail() de PHP. secure: tls (STARTTLS, puerto 587) | ssl (puerto 465) | none
            'smtp' => ['host' => null, 'port' => 587, 'user' => null, 'pass' => null, 'secure' => 'tls'],
        ],
        // thread_id: el topic del grupo (grupos con temas); sin él, va al general
        'telegram' => ['bot_token' => null, 'chat_id' => null, 'thread_id' => null],
        // Incidencia en Asteroid (SAT) con su API: token personal (Perfil → API) y proyecto por defecto
        // (el de cada web, si lo tiene, manda)
        'helpdesk' => ['url' => 'https://sat.aficat.com', 'token' => null, 'project_id' => null, 'priority' => 'normal'],
        // «Explicar error (IA)»: API de Claude. Sin api_key se usa ANTHROPIC_API_KEY del entorno.
        'ai' => ['api_key' => null, 'model' => 'claude-opus-5-5', 'effort' => 'low'],
    ],

    'storage_dir' => dirname(__DIR__) . '/storage',
];
