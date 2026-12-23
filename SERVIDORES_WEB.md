# Servidores web para EasyPodcast

EasyPodcast incluye sus rutas y protecciones para Apache en `.htaccess`. La imagen Docker oficial también usa Apache y es la opción más sencilla cuando el servidor frontal es Nginx, OpenResty o Caddy.

## Compatibilidad

| Configuración | Recomendación |
|---|---|
| Apache con `mod_rewrite` | Compatible de forma nativa mediante `.htaccess`. |
| Imagen Docker oficial | Recomendada; encapsula Apache y todas las reglas del proyecto. |
| Nginx u OpenResty con PHP-FPM | Requiere trasladar manualmente las rutas y protecciones de esta guía. |
| Caddy | Recomendado como proxy inverso de la imagen Docker oficial. |

Configura `PODCAST_DB_PATH` y `PODCAST_BACKUP_DIR` con rutas absolutas fuera de la raíz pública, accesibles por el usuario de PHP. Protege también las ubicaciones antiguas `podcast.sqlite`, sus ficheros WAL/SHM, `data/` y `backups/`. Con Apache y `AllowOverride None`, incorpora las reglas de acceso y enrutamiento al virtual host. Sirve las rutas de audio mediante `audio.php` para comprobar el estado de publicación y los permisos de vista previa.

Al actualizar Docker Compose, el mismo directorio del host `./data/db` se monta en `/var/lib/easypodcast`. El cambio de montaje conserva la base existente. Las copias ya guardadas en otras rutas deben conservarse.

## Alta inicial y proxies de confianza

Antes de abrir una instalación nueva al público, configura `PODCAST_SETUP_TOKEN` en el entorno de PHP con un valor aleatorio, por ejemplo el resultado de `openssl rand -hex 32`. Introduce ese valor en la página de alta de `admin.php` y retíralo al terminar. Las instalaciones existentes acceden con su contraseña y, si está activado, su segundo factor.

EasyPodcast usa `REMOTE_ADDR` para limitar intentos y Apache usa esa misma dirección para su lista de acceso. Si Cloudflare conecta directamente con Apache, configura `mod_remoteip` en el virtual host, con las redes de confianza de Cloudflare:

```apache
RemoteIPHeader CF-Connecting-IP
RemoteIPTrustedProxyList /etc/apache2/cloudflare-proxies.conf
```

El fichero debe contener los [rangos oficiales IPv4 e IPv6 de Cloudflare](https://www.cloudflare.com/ips/), uno por línea. Si Nginx recibe la petición primero, usa `real_ip_header CF-Connecting-IP;` y `set_real_ip_from` para esos rangos. Si hay otro proxy intermedio, configura la cadena completa para que cada salto confíe únicamente en su proxy inmediato. Comprueba la IP en los registros del servidor antes de activar la lista del panel. [Guía de Cloudflare](https://developers.cloudflare.com/support/troubleshooting/restoring-visitor-ips/restoring-original-visitor-ips/)

En Apache, vuelve a guardar el bloqueo desde **Multipodcast → Seguridad** para sustituir los bloques antiguos por reglas Apache 2.4 que cubren el panel y la API. Si usas Cloudflare Access, protege también las rutas administrativas y `/api/`, incluidas las variantes de API con el prefijo del podcast. Conserva el acceso de tus clientes API autorizados y evita el acceso directo al origen si dependes de esas reglas.

## Nginx u OpenResty con PHP-FPM

Este ejemplo reproduce las rutas principales de `.htaccess`, incluido Multipodcast. Cambia el dominio, la raíz y el socket de PHP-FPM según el servidor.

```nginx
server {
    listen 80;
    server_name podcast.example.com;

    root /var/www/easypodcast;
    index index.php;
    client_max_body_size 128M;

    # Base de datos, backups, pruebas y archivos internos.
    location ~* ^/(?:podcast\.sqlite.*|schema\.sql|CHANGELOG\.md|AGENTS\.md|\.htaccess(?:\.default)?|\.git(?:/|$)|(?:tests|backups|data|lib|docker|tools|cache)(?:/|$)) {
        return 404;
    }

    # Conserva /.well-known para la validación de certificados TLS.
    location ~ /\.(?!well-known(?:/|$)) {
        return 404;
    }

    # Nunca ejecutar código subido como audio o imagen.
    location ~* ^/(?:[a-z0-9-]+/)?(?:audios|images)(?:/|$).*\.(?:php(?:[0-9]+|s)?|pht(?:ml)?|phar)(?:/|$) {
        return 404;
    }

    # Mantiene REQUEST_URI para que PHP identifique la URL original del audio.
    location ~* ^/(?:[a-z0-9-]+/)?audios(?:/|$) {
        rewrite ^ /audio.php last;
    }

    location = /robots.txt   { rewrite ^ /robots.php last; }
    location = /feed.xml     { rewrite ^ /feed.php last; }
    location = /sitemap.xml  { rewrite ^ /sitemap.php last; }
    location = /podcasts.php { return 301 /multipodcast.php; }
    location ~ ^/search/?$   { rewrite ^ /search.php last; }
    location ~ ^/track/?$    { rewrite ^ /track.php last; }
    location ~ ^/transcript/?$ { rewrite ^ /transcript.php last; }
    location ~ ^/chapters/?$ { rewrite ^ /chapters.php last; }

    location / {
        try_files $uri $uri/ @easypodcast;
    }

    location @easypodcast {
        # API REST global y por podcast.
        rewrite ^/([a-z0-9-]+)/api/v1/(.*)$ /api/index.php?podcast_slug=$1 last;
        rewrite ^/api/v1/(.*)$ /api/index.php last;

        # Medios y páginas públicas de Multipodcast.
        rewrite ^/([a-z0-9-]+)/images/(.+)$ /images/$1/$2 last;
        rewrite ^/([a-z0-9-]+)/feed\.xml$ /feed.php?podcast_slug=$1 last;
        rewrite ^/([a-z0-9-]+)/sitemap\.xml$ /sitemap.php?podcast_slug=$1 last;
        rewrite ^/([a-z0-9-]+)/search/?$ /search.php?podcast_slug=$1 last;
        rewrite ^/([a-z0-9-]+)/track/?$ /track.php?podcast_slug=$1 last;

        # Episodios y páginas amigables.
        rewrite "^/([a-z0-9-]+)/([0-9]{4})/([0-9]{2})/([a-z0-9-]+)/?$" /episode.php?podcast_slug=$1&year=$2&month=$3&slug=$4 last;
        rewrite "^/([0-9]{4})/([0-9]{2})/([a-z0-9-]+)/?$" /episode.php?year=$1&month=$2&slug=$3 last;
        rewrite ^/([a-z0-9-]+)/([a-z0-9-]+)/([a-z0-9-]+)/?$ /route.php?first=$1&second=$2&third=$3 last;
        rewrite ^/([a-z0-9-]+)/([a-z0-9-]+)/?$ /route.php?first=$1&second=$2 last;
        rewrite ^/([a-z0-9-]+)/?$ /route.php?first=$1 last;

        return 404;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
}
```

Valida y recarga la configuración con las herramientas de tu sistema. En una instalación habitual de Nginx:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

Comprueba especialmente que el tracking devuelve una redirección y no la portada HTML:

```bash
curl -I -L 'https://podcast.example.com/track?episode_id=1&action=feed'
```

La cadena esperada contiene primero un `302` y termina en el audio con un tipo como `audio/mpeg`. Repite la comprobación con un ID de episodio publicado que exista.

Las URLs bajo `audios/` se conservan. Si varios podcasts compartían un mismo archivo, queda privado mientras alguno de los podcasts que lo usa carezca de un episodio publicado con ese audio. Los archivos alojados en servicios externos se rigen por los permisos de esos servicios.

## Nginx u OpenResty como proxy de Docker

Si EasyPodcast escucha en `127.0.0.1:8080`, el servidor frontal solo necesita actuar como proxy. La imagen conserva internamente las reglas Apache:

```nginx
location / {
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_pass http://127.0.0.1:8080;
}
```

No publiques el puerto `8080` en todas las interfaces si solo debe recibir tráfico del proxy. En `docker-compose.yml`, usa `127.0.0.1:8080:80`. Para un dominio HTTPS real, elimina `DISABLE_HTTPS_REDIRECT: "true"` o establécelo en `false`; Apache reconoce `X-Forwarded-Proto` y evita bucles de redirección.

## Caddy como proxy de Docker

Caddy puede gestionar automáticamente HTTPS y reenviar las peticiones a la imagen oficial:

```caddyfile
podcast.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

Aplica las mismas precauciones sobre la publicación local del puerto y `DISABLE_HTTPS_REDIRECT`. No se recomienda servir EasyPodcast directamente con `php_fastcgi` sin reproducir también todas las protecciones y rutas de `.htaccess`; usar Docker detrás de Caddy reduce ese riesgo.

## Verificación posterior

Comprueba al menos:

- `/`, `/feed.php`, `/feed.xml`, `/sitemap.xml` y `/robots.txt` responden correctamente.
- Una URL de episodio `/YYYY/MM/slug` carga y reproduce el audio.
- `/track?episode_id=ID&action=feed` responde con `302` hacia el audio.
- `podcast.sqlite`, `podcast.sqlite-wal`, `data/`, `backups/` y `.git/` quedan protegidos frente al acceso HTTP.
- Un archivo con extensión PHP dentro de `audios/` o `images/` no puede ejecutarse.
- Las páginas de administración redirigen al login sin una sesión activa.

Referencias: [FastCGI en Nginx](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html) y [proxy FastCGI para PHP en Caddy](https://caddyserver.com/docs/caddyfile/directives/php_fastcgi).
