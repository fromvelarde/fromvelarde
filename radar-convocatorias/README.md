# 📡 Radar de Convocatorias

Aplicación web personal para seguir convocatorias (grants, aceleradoras, premios, becas). Pegas un link y la IA rellena título, organización, fecha límite, requisitos y documentos. Un **semáforo** te avisa de lo que cierra pronto.

- **Stack:** PHP 8.1+ y SQLite. Sin Composer, sin build y sin dependencias externas: funciona en hosting compartido (cPanel) y en un VPS (con Docker).
- **IA:** API de Anthropic (Claude) con salida JSON estructurada. Si no hay API key, se usa una extracción básica sin IA.

## Funciones

| | |
|---|---|
| **Pegar link** | Descarga la página y el PDF de bases si lo enlaza. Guarda la imagen principal (og:image o la primera imagen relevante) y extrae los datos con Claude. Antes de guardar muestra una **vista previa editable**. |
| **Sin acceso a la página** | Si la página pide login o bloquea el acceso, puedes pegar el texto o rellenar los datos a mano. |
| **Bookmarklet** | «Guardar en Radar» desde cualquier página (envía también el texto que tengas seleccionado). |
| **PWA** | Se instala en el móvil. En Android puedes usar **Compartir → Radar**. |
| **Semáforo** | 🟢 más de 7 días · 🟡 7 días o menos · 🔴 1 día o menos · ⚫ fecha pasada. Se recalcula en cada carga, con cuenta atrás del tipo «faltan 5 días» o «cierra hoy a las 14:00». |
| **Estados** | Por revisar, En proceso, Enviada, Se me pasó, Descartada. Las enviadas y descartadas se ven atenuadas. Si una convocatoria vence estando pendiente, la app sugiere marcarla como «Se me pasó». |
| **Vistas** | Calendario (mes y semana), tablero Kanban con arrastrar y soltar, lista filtrable y ordenable, resumen por colores y las 5 más urgentes. |
| **Detalle** | Requisitos y documentos como checklist, notas con autoguardado, link original y link de aplicación. |
| **Extras** | Recordatorios por email al pasar a amarillo y a rojo, feed `.ics` para Google Calendar, login seguro y modo oscuro. |

## Estructura

```
radar-convocatorias/
├── public/            ← raíz web: lo único que debe ser accesible
│   ├── index.php        panel (resumen + calendario/tablero/lista)
│   ├── agregar.php      pegar link → vista previa → guardar
│   ├── convocatoria.php detalle / edición
│   ├── ajustes.php      bookmarklet, calendario, emails, contraseña
│   ├── api.php          acciones AJAX (estado, checklist, notas)
│   ├── ics.php          feed de calendario (token secreto)
│   ├── login.php logout.php manifest.webmanifest sw.js
│   ├── assets/          CSS, JS e iconos
│   └── uploads/         imágenes descargadas
├── src/               lógica (BD, semáforo, extractor, Claude, correo…)
├── data/              base de datos SQLite y sesiones (protegido)
├── cron/recordatorios.php
├── bin/instalar.php   instalación por línea de comandos (opcional)
├── tests/             pruebas
├── .env.example       configuración
└── Dockerfile, docker-compose.yml
```

---

## Instalación A · Hosting compartido (cPanel)

**Requisitos:** PHP 8.1 o superior con las extensiones `pdo_sqlite`, `curl`, `mbstring` y `dom` (vienen activadas casi siempre). `gd` es opcional y sirve para reducir las imágenes grandes.

1. **Elige la versión de PHP.** En cPanel ve a *Select PHP Version* (o *MultiPHP Manager*) y elige **PHP 8.1 o superior**.
2. **Sube los archivos.** Hay dos maneras:
   - **Recomendada:** sube la carpeta `radar-convocatorias/` **fuera** de `public_html`, por ejemplo a `/home/usuario/radar-convocatorias`. Después crea un subdominio, como `radar.tudominio.com`, y en *Dominios → Subdominios* apunta su **raíz del documento** a `/home/usuario/radar-convocatorias/public`.
   - **Si no puedes cambiar la raíz:** sube la carpeta entera dentro de `public_html/radar/`. El `.htaccess` de la raíz sirve la app desde `public/` y bloquea `src/`, `data/` y `.env`. La URL será `https://tudominio.com/radar/`.
3. **Configura el `.env`.** Copia `.env.example` como `.env` (en el *Administrador de archivos*: copiar y renombrar) y rellena al menos estos valores:
   ```ini
   APP_URL=https://radar.tudominio.com   # o https://tudominio.com/radar si usas la opción 2
   ANTHROPIC_API_KEY=sk-ant-...
   ```
4. **Revisa los permisos.** Las carpetas `data/` y `public/uploads/` deben tener permiso de escritura para PHP (755, o 775 si tu hosting lo pide).
5. **Activa HTTPS.** Usa *SSL/TLS Status → AutoSSL* y después descomenta en `public/.htaccess` las líneas que fuerzan HTTPS.
6. **Crea tu cuenta.** Abre la URL en el navegador: la primera vez verás **«Crear cuenta»**, que crea el usuario administrador (con datos de ejemplo opcionales). Este formulario solo aparece mientras no exista ninguna cuenta.
7. **Programa el cron de recordatorios** (ver más abajo).

> **Comprobación de seguridad (opción 2):** abre `https://tudominio.com/radar/.env` y `https://tudominio.com/radar/data/radar.sqlite`: ambas deben dar **403**. Con la opción 1 esos archivos ni siquiera están dentro de la raíz web.

## Instalación B · VPS con Docker

```bash
git clone <tu-repo> && cd radar-convocatorias
```

```bash
cp .env.example .env
```

```bash
nano .env
```

En `.env` rellena `APP_URL`, `ANTHROPIC_API_KEY` y la configuración SMTP. Después arranca el contenedor:

```bash
docker compose up -d --build
```

La app queda en `127.0.0.1:8080`. Ponla detrás de un proxy con HTTPS; por ejemplo, con **Caddy** (`/etc/caddy/Caddyfile`):

```
radar.tudominio.com {
    reverse_proxy 127.0.0.1:8080
}
```

La imagen ya incluye `pdftotext`, GD y **un cron interno que revisa los recordatorios cada hora**. Los datos se guardan en `./data` y `./public/uploads`, así que haz copia de seguridad de esas dos carpetas.

**VPS sin Docker:** instala Apache o Nginx con PHP 8.1+ (`php-sqlite3 php-curl php-mbstring php-xml php-gd poppler-utils`), apunta la raíz del documento a `public/` y sigue los pasos 3 a 7 de la instalación A.

### Crear la cuenta desde la terminal (opcional)

```bash
php bin/instalar.php --usuario=ana --clave='una-clave-larga' --ejemplos
```

Si olvidas la contraseña:

```bash
php bin/instalar.php --reset-clave --usuario=ana --clave='nueva-clave-larga'
```

---

## Configurar la API key de Anthropic

1. Entra en <https://platform.claude.com>, ve a **Settings → API keys** y pulsa **Create key**. Necesitas tener saldo o un método de pago.
2. Pega la key en `.env`:
   ```ini
   ANTHROPIC_API_KEY=sk-ant-api03-...
   ANTHROPIC_MODEL=claude-opus-5-5   # opcional
   ANTHROPIC_EFFORT=low              # low = rápido y barato; sube a medium si falla con bases complejas
   ```
3. En **Ajustes → Inteligencia artificial** debe aparecer «API de Anthropic configurada».

El `.env` no es accesible desde la web (lo bloquean `.htaccess` y la estructura de carpetas) y **nunca debe subirse a git**, porque ya está en `.gitignore`. La llamada a la API se hace con cURL directo, sin Composer: se envía el texto de la página y el PDF de bases como documento, y se pide un JSON con un esquema fijo. Si el modelo principal rechaza una petición, la API reintenta automáticamente con otro modelo (`fallbacks`).

Si no hay API key, la app sigue funcionando: toma el título y la imagen de los metadatos de la página y busca la fecha límite junto a palabras como «plazo» o «deadline». Es menos precisa, así que revisa siempre la vista previa.

## Recordatorios por email (cron)

1. Configura el envío en `.env`:
   ```ini
   MAIL_DRIVER=smtp            # smtp | mail | log
   MAIL_FROM=radar@tudominio.com
   SMTP_HOST=mail.tudominio.com
   SMTP_PORT=587               # 465 con SMTP_SECURE=ssl
   SMTP_SECURE=tls
   SMTP_USER=radar@tudominio.com
   SMTP_PASS=********
   ```
   En cPanel, crea la cuenta de correo en *Cuentas de correo electrónico*: en *Connect Devices* verás el servidor y el puerto SMTP. Si tu hosting no permite SMTP, usa `MAIL_DRIVER=mail`.
2. En **Ajustes → Recordatorios**, pon tu email, elige los avisos (amarillo y/o rojo) y pulsa **«Enviar correo de prueba»**.
3. **Programa el cron cada hora.** En cPanel: *Cron Jobs → Add New Cron Job → Once Per Hour*, con este comando:
   ```
   /usr/local/bin/php /home/USUARIO/radar-convocatorias/cron/recordatorios.php >/dev/null 2>&1
   ```
   La ruta de PHP puede variar (`/usr/bin/php`, `/opt/cpanel/ea-php83/root/usr/bin/php`…); cPanel la muestra en *Cron Jobs*. En un VPS sin Docker, ejecuta `crontab -e` y añade:
   ```
   0 * * * * php /ruta/radar-convocatorias/cron/recordatorios.php >> /ruta/radar-convocatorias/data/cron.log 2>&1
   ```

Cada aviso se envía **una sola vez** por convocatoria y color. Si cambias la fecha, los avisos se reinician. No se avisa de las convocatorias Enviadas, Descartadas ni de las marcadas como «Se me pasó».
Si no puedes usar cron, con `AVISOS_EN_VISITA=1` (activado por defecto) los avisos se revisan al abrir el panel, como máximo una vez por hora.

## Instalar el bookmarklet

1. Ve a **Ajustes → Bookmarklet**.
2. **En el ordenador:** arrastra el botón **«📡 Guardar en Radar»** a la barra de marcadores (Ctrl/Cmd+Shift+B para mostrarla).
3. **Si no puedes arrastrar** (Safari o móvil): crea un marcador cualquiera, edítalo y pega como URL el código que aparece bajo «¿En el móvil o no puedes arrastrar?».
4. Uso: estando en la página de una convocatoria, pulsa el marcador. Se abrirá el Radar en otra pestaña y analizará el link automáticamente. Si seleccionas texto antes de pulsarlo, ese texto también se envía, lo que viene bien con páginas que piden login.

## App en el móvil (PWA y compartir)

- **Android (Chrome):** abre el Radar y elige ⋮ → **Instalar app**. Desde ese momento, en cualquier app, **Compartir → Radar** envía el link y lo analiza.
- **iPhone (Safari):** usa Compartir → **Añadir a pantalla de inicio**. iOS no permite «compartir hacia» webs, así que usa el bookmarklet o pega el link en el panel.
- La PWA necesita **HTTPS**.

## Calendario en Google Calendar

En **Ajustes → Calendario (.ics)** copia la URL secreta. En Google Calendar ve a **Otros calendarios → + → Desde URL** y pégala. Cada convocatoria aparece como un evento de 30 minutos que termina a la hora de cierre, con una alarma un día antes. Si la URL se filtra, pulsa **Regenerar URL**.

## Seguridad

- Contraseñas con `password_hash` (bcrypt/argon) y rehash automático.
- Sesión con cookie `HttpOnly`, `SameSite=Lax` y `Secure` (bajo HTTPS); el ID de sesión se regenera al hacer login.
- **CSRF**: token en todos los formularios y en las llamadas AJAX (cabecera `X-CSRF-Token`).
- Bloqueo de 15 minutos tras 5 intentos de login fallidos por IP.
- Cabeceras CSP estrictas (sin JS inline), `X-Frame-Options` y `nosniff`.
- Descargas protegidas contra **SSRF**: no se permiten IPs internas, se valida cada redirección y hay límites de tamaño.
- Las imágenes se validan por su contenido, se renombran con un hash y `uploads/` no ejecuta scripts.
- El feed `.ics` se protege con un token aleatorio de 160 bits.

## Pruebas

```bash
php tests/test_semaforo.php
```

Comprueba el semáforo en sus límites, la cuenta atrás, las fechas y zonas horarias, la detección de fechas sin IA y los recordatorios (37 pruebas).

```bash
php tests/test_extraccion.php https://url-convocatoria-1 https://url-convocatoria-2
```

Prueba la extracción con URLs reales (usa Claude si hay API key).

Para probar en local:

```bash
php -S localhost:8000 -t public
```

## Solución de problemas

| Problema | Solución |
|---|---|
| Error 500 al subir | Comprueba que usas PHP ≥ 8.1. Si tu hosting no admite alguna directiva del `.htaccess`, coméntala. |
| «No se pudo descargar la página: 403» | La web bloquea bots o pide login: pega el texto o usa el bookmarklet con texto seleccionado. |
| La fecha sale mal | Corrígela en la vista previa. La app muestra el «texto original» que leyó la IA para que lo compruebes. |
| No llegan los emails | Usa «Enviar correo de prueba» en Ajustes y revisa la configuración SMTP. Mira también la carpeta de spam. |
| Las imágenes no se ven | Comprueba que `public/uploads/` tiene permiso de escritura. |
