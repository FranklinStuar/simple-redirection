# Redirect Manager — residential.miweb.com

Panel de administración de redirecciones 301 para la transición del dominio antiguo al nuevo. Sin base de datos. PHP 8.3. Hosting compartido cPanel.

---

## Estructura del proyecto

```
/
├── .htaccess                ← Routing Apache + hardening PHP
├── .gitignore               ← Excluye .env y archivos de runtime
├── index.php                ← Router principal: despacha al panel o hace el 301
├── connection/
│   ├── index.php            ← Panel de administración (incluido por index.php)
│   └── .htaccess
├── _app_data_/              ← BLOQUEADO a HTTP — solo PHP puede leerlo
│   ├── auth.php             ← Login, sesión, CSRF, rate limiting
│   ├── router.php           ← Lógica de matching de URLs
│   ├── rules.php            ← CRUD + validación de reglas
│   ├── redirects.php        ← Reglas guardadas (auto-generado, en .gitignore)
│   ├── .env                 ← ⚠️ Secretos y configuración — NO subir al repositorio
│   └── .env.example         ← Template del .env (sí se puede commitear)
├── .docker/                 ← Archivos de soporte para desarrollo local
│   ├── htaccess-dev         ← .htaccess adaptado para Docker (sin expose_php)
│   ├── dev.ini              ← PHP con display_errors=On para depuración
│   └── apache-vhost.conf    ← VirtualHost con AllowOverride All
├── docker-compose.yml       ← Levanta el servidor local en el puerto 8088
├── docs/
│   └── ideas/php-redirect-manager.md
└── tests/                   ← Solo local — NO subir al servidor
    ├── run.php
    ├── AuthTest.php
    ├── RouterTest.php
    └── RulesTest.php
```

---

## Local — desarrollo y pruebas

### Requisito

- Docker (la imagen `php:8.3-apache` se descarga automáticamente la primera vez)

### Levantar el servidor completo

```bash
docker-compose up -d
```

El panel queda disponible en **http://localhost:8088/`PANEL_PATH`**  
donde `PANEL_PATH` es el valor configurado en `_app_data_/.env` (ver más abajo).

```bash
docker-compose logs -f   # ver logs en tiempo real
docker-compose down      # apagar
```

> El puerto 8088 está fijado en `docker-compose.yml`. Si está ocupado, cámbialo ahí.

### Correr los tests (sin levantar el servidor)

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.3-cli php tests/run.php
```

Resultado esperado:

```
Total: 40  |  Passed: 40  |  Failed: 0
```

### Generar un hash de contraseña

```bash
docker run --rm php:8.3-cli php -r "echo password_hash('TU_CONTRASEÑA', PASSWORD_BCRYPT) . PHP_EOL;"
```

Pega el resultado en `_app_data_/.env` en el campo `PASSWORD_HASH`.

---

## Configuración — archivo `.env`

Todos los secretos y la configuración variable viven en `_app_data_/.env`.  
Este archivo **no se sube al repositorio** (está en `.gitignore`).

Copia el template para empezar:

```bash
cp _app_data_/.env.example _app_data_/.env
```

### Variables disponibles

```dotenv
# Hash bcrypt de la contraseña del panel.
# Dejar vacío → el panel pedirá crear la contraseña en el primer acceso (/PANEL_PATH/setup).
PASSWORD_HASH=

# Segmento de URL del panel de administración (sin barra inicial).
# Cambiar por algo difícil de adivinar en producción.
PANEL_PATH=connection

# URL de fallback: a donde se envían las visitas que no coinciden con ninguna regla.
FALLBACK_URL=https://tudominio.com

# Código HTTP del fallback: 301 (permanente) o 302 (temporal).
FALLBACK_CODE=301
```

**Ejemplo local** (`PANEL_PATH=connecting`):

```dotenv
PASSWORD_HASH=$2y$10$...hash...
PANEL_PATH=connecting
FALLBACK_URL=https://midominio.com
FALLBACK_CODE=301
```

El panel quedará en `http://localhost:8088/connecting`.

**Ejemplo producción** (`PANEL_PATH=admin-k7x2q`):

```dotenv
PASSWORD_HASH=$2y$10$...hash...
PANEL_PATH=admin-k7x2q
FALLBACK_URL=https://nuevodomain.com
FALLBACK_CODE=301
```

El panel quedará en `https://residential.miweb.com/admin-k7x2q`.

---

## URLs del panel

Todas las URLs del panel usan el valor de `PANEL_PATH`. Con `PANEL_PATH=connection`:

| Función | URL |
|---|---|
| Acceso / Login | `https://dominio.com/connection` |
| Crear contraseña (primer acceso) | `https://dominio.com/connection/setup` |
| Envío del formulario de login | `POST https://dominio.com/connection/login` |
| Dashboard (reglas) | `https://dominio.com/connection` |
| Agregar regla | `https://dominio.com/connection/add` |
| Editar regla | `https://dominio.com/connection/edit/{id}` |
| Ajustes | `https://dominio.com/connection/settings` |
| Cerrar sesión | `https://dominio.com/connection/logout` |

> **Nota:** el formulario de login hace `POST` a `/PANEL_PATH/login` (no a `/PANEL_PATH` directamente).  
> Esto evita que Apache redireccione el POST a `/PANEL_PATH/` perdiendo los datos del formulario,  
> ya que `connection/` es un directorio físico en disco.

---

## Antes de subir al servidor

### 1. Crear `_app_data_/.env` en el servidor

En cPanel → File Manager (o via SSH), copia `.env.example` como `.env` y rellena los valores:

```dotenv
PASSWORD_HASH=
PANEL_PATH=tu-ruta-secreta
FALLBACK_URL=https://nuevodomain.com
FALLBACK_CODE=301
```

Deja `PASSWORD_HASH` vacío para crearlo desde el navegador en el primer acceso.  
O genera el hash localmente y pégalo:

```bash
docker run --rm php:8.3-cli php -r "echo password_hash('TU_CONTRASEÑA', PASSWORD_BCRYPT) . PHP_EOL;"
```

> `config.php` y `redirects.php` están en `.gitignore` — se generan automáticamente en el servidor cuando sea necesario.

### 2. Verificar permisos de `_app_data_/`

En cPanel → File Manager, el directorio `_app_data_/` debe tener permisos **755**.  
Si PHP no puede escribir al guardar reglas o crear el `.env`, cambia a **775**.

---

## Producción — primer acceso

### Pasos en orden

**1. Sube los archivos** via FTP/cPanel File Manager al directorio del subdominio.  
**Excluye:** `tests/`, `docker-compose.yml`, `.docker/` — no son necesarios en producción.

**2. Crea `_app_data_/.env`** en el servidor (ver sección anterior).

**3. Verifica que Apache puede reescribir URLs**  
Visita cualquier URL del subdominio. Si ves error 500, el hosting no tiene `mod_rewrite` activo.  
Contacta al soporte para activarlo o revisa en cPanel → Apache Handlers.

**4. Crea tu contraseña de acceso**  
Visita: `https://residential.miweb.com/TU_PANEL_PATH`

- Si `PASSWORD_HASH` está vacío en `.env`, serás redirigido a `/TU_PANEL_PATH/setup`.
- Elige una contraseña de **mínimo 10 caracteres**.
- Al guardar, el hash queda almacenado en `_app_data_/.env` y el panel se abre.

**5. Configura el fallback (si no lo hiciste antes de subir)**  
Panel → Settings → Fallback Redirect → pon la URL del nuevo dominio → Save.

**6. Agrega tus reglas de redirección**  
Panel → Add Rule → pon las rutas antiguas (una por línea) y la URL destino.

---

## Uso del panel

### Agregar una regla

1. **Add Rule**
2. **Source Paths** — una ruta por línea, todas con `/` al inicio:
   ```
   /old-page
   /also-old
   /another-old-name
   ```
3. **Destination URL** — URL completa del nuevo dominio:
   ```
   https://nuevodomain.com/nueva-pagina
   ```
4. **Forward query string** — actívalo si la URL antigua puede traer parámetros (`?utm=email`, etc.) que quieras pasar al destino.
5. **Save Rule**

### Comportamiento del router

| Caso | Resultado |
|---|---|
| URL coincide con una regla | 301 → destino de la regla |
| URL no coincide con ninguna regla | 301 → fallback URL (nuevo dominio) |
| Visita a `/PANEL_PATH` o `/PANEL_PATH/*` | Panel de administración |

### Seguridad del panel

- Ruta del panel configurable via `PANEL_PATH` en `.env` — no expuesta en el repositorio
- Contraseña hasheada con bcrypt almacenada en `_app_data_/.env` (fuera del repositorio)
- Sesión expira tras **30 minutos** de inactividad
- **5 intentos fallidos** → bloqueo de **15 minutos**
- Protección CSRF en todas las acciones de escritura
- Directorio `_app_data_/` bloqueado a HTTP (Apache 2.2 y 2.4)
- Los archivos de datos usan extensión `.php` — si Apache falla el bloqueo, PHP los ejecuta en lugar de servirlos

---

## Solución de problemas

### Error 500 al acceder al sitio

El `.htaccess` tiene directivas PHP (`php_flag`). Algunos hostings no permiten estas directivas en `.htaccess` desde cuentas compartidas.

**Solución:** Comenta las líneas problemáticas en el `.htaccess` raíz:

```apache
# php_flag  display_errors      off   ← comentar si da error 500
# php_flag  log_errors          on
# php_flag  allow_url_include   off
# php_flag  allow_url_fopen     off
```

> `php_value expose_php off` ya está comentado en el `.htaccess` de producción porque
> `expose_php` es PHP_INI_SYSTEM y no puede cambiarse desde `.htaccess`.

### PHP no puede escribir en `_app_data_/`

Al guardar reglas, ajustes o crear el `.env`, nada se guarda.

**Solución en cPanel → File Manager:**
1. Clic derecho en `_app_data_/` → Change Permissions
2. Establece permisos en `775`
3. Intenta guardar de nuevo

### El panel muestra pantalla en blanco

PHP tiene `display_errors off` por seguridad. Para depurar temporalmente en producción:

1. Agrega al inicio de `connection/index.php`:
   ```php
   ini_set('display_errors', '1');
   error_reporting(E_ALL);
   ```
2. Recarga la página, anota el error.
3. **Quita esas líneas antes de dejar el sitio activo.**

En local, los errores se muestran automáticamente gracias a `.docker/dev.ini`.

### El login redirige al fallback en vez de al panel

Asegúrate de que el formulario hace `POST` a `/PANEL_PATH/login` (con `/login` al final).  
Si accedes directamente a `/PANEL_PATH` sin la barra final, Apache detecta que `connection/` es  
un directorio y hace un 301 que convierte el POST en GET, perdiendo la contraseña.

### Las redirecciones no funcionan

Verifica que `.htaccess` está siendo leído:
- Crea un `.htaccess` de prueba con solo `Options -Indexes` y confirma que el listado de directorio desaparece.
- Si sigue apareciendo, `AllowOverride` no está activo — contacta al hosting.

---

## Cuándo eliminar el proyecto

El proyecto puede eliminarse cuando Google deje de indexar las URLs del dominio antiguo:

```
site:dominio-antiguo.com
```

Cuando el resultado sea 0 páginas indexadas, el redirector ya no es necesario.
