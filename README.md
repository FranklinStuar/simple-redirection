# Redirect Manager — residential.miweb.com

Panel de administración de redirecciones 301 para la transición del dominio antiguo al nuevo. Sin base de datos. PHP 8.3. Hosting compartido cPanel.

---

## Estructura del proyecto

```
/
├── .htaccess                ← Routing Apache + hardening PHP
├── index.php                ← Router público (301 por regla o fallback)
├── connection/
│   ├── index.php            ← Panel de administración
│   └── .htaccess
├── _app_data_/              ← BLOQUEADO a HTTP — solo PHP puede leerlo
│   ├── auth.php             ← Login, sesión, CSRF, rate limiting
│   ├── router.php           ← Lógica de matching de URLs
│   ├── rules.php            ← CRUD + validación de reglas
│   ├── config.php           ← ⚠️ Editar antes de subir (fallback URL + hash)
│   └── redirects.php        ← Reglas guardadas (auto-generado por el panel)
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

- Docker (PHP 8.3 se descarga automáticamente la primera vez)

### Correr los tests

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.3-cli php tests/run.php
```

Resultado esperado:

```
Total: 40  |  Passed: 40  |  Failed: 0
```

### Generar un hash de contraseña manualmente

Si necesitas generar un hash bcrypt sin entrar al servidor:

```bash
docker run --rm php:8.3-cli php -r "echo password_hash('TU_CONTRASEÑA', PASSWORD_BCRYPT) . PHP_EOL;"
```

Pega el resultado en `_app_data_/config.php` en el campo `password_hash`.

---

## Antes de subir al servidor

### 1. Editar `_app_data_/config.php`

Abre el archivo y cambia la URL de fallback al home del nuevo dominio:

```php
return [
    'password_hash' => '',                        // dejar vacío → usar /connection/setup
    'fallback_url'  => 'https://nuevodomain.com', // ← CAMBIAR ESTO
    'fallback_code' => 301,
];
```

> Si dejas `password_hash` vacío, el panel te pedirá crear la contraseña en el primer acceso.  
> Si prefieres ponerla antes de subir, genera el hash con el comando de arriba y pégalo aquí.

### 2. Verificar que `_app_data_/` tiene permisos correctos

En cPanel → File Manager, el directorio `_app_data_/` debe tener permisos **755**.  
Si PHP no puede escribir (al guardar reglas), cambia a **775**.

---

## Producción — primer acceso

### Pasos en orden

**1. Sube los archivos** via FTP/cPanel File Manager al directorio del subdominio.  
**Excluye la carpeta `tests/`** — no es necesaria en producción.

**2. Verifica que Apache puede reescribir URLs**  
Visita cualquier URL del subdominio. Si ves un error 500, el hosting no tiene `mod_rewrite` activo. Contacta al soporte para activarlo o revisa la configuración en cPanel → Apache Handlers.

**3. Crea tu contraseña de acceso**  
Visita: `https://residential.miweb.com/connection`

- Si `password_hash` está vacío en config.php, serás redirigido automáticamente a `/connection/setup`.
- Elige una contraseña de **mínimo 10 caracteres**.
- Al guardar, el hash queda almacenado en `_app_data_/config.php` y el panel se abre.

**4. Configura el fallback (si no lo hiciste antes de subir)**  
Panel → Settings → Fallback Redirect → pon la URL del nuevo dominio → Save.

**5. Agrega tus reglas de redirección**  
Panel → Add Rule → pon las rutas antiguas (una por línea) y la URL destino.

---

## Uso del panel

### Acceso

```
https://residential.miweb.com/connection
```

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
| Visita a `/connection/*` | Panel de administración |

### Seguridad del panel

- Contraseña hasheada con bcrypt (PHP `password_hash`)
- Sesión expira tras **30 minutos** de inactividad
- **5 intentos fallidos** → bloqueo de **15 minutos**
- Protección CSRF en todas las acciones de escritura
- Directorio `_app_data_/` bloqueado a HTTP (Apache 2.2 y 2.4)
- Los archivos de datos usan extensión `.php` — si Apache falla el bloqueo, PHP los ejecuta en lugar de servirlos

---

## Solución de problemas

### Error 500 al acceder al sitio

El `.htaccess` tiene directivas PHP (`php_flag`, `php_value`). Algunos hostings no permiten estas directivas en `.htaccess` desde cuentas compartidas.

**Solución:** Comenta o elimina las líneas `php_flag` y `php_value` en el `.htaccess` raíz:

```apache
# php_flag  display_errors      off   ← comentar si da error 500
# php_flag  log_errors          on
# php_value expose_php          off
```

### PHP no puede escribir en `_app_data_/`

Al guardar reglas o ajustes, verás un error en pantalla o nada se guarda.

**Solución en cPanel → File Manager:**
1. Clic derecho en `_app_data_/` → Change Permissions
2. Establece permisos en `775`
3. Intenta guardar de nuevo

### El panel muestra pantalla en blanco

PHP tiene `display_errors off` por seguridad. Para depurar temporalmente:

1. Agrega al inicio de `connection/index.php`:
   ```php
   ini_set('display_errors', '1');
   error_reporting(E_ALL);
   ```
2. Recarga la página, anota el error.
3. **Quita esas líneas antes de dejar el sitio activo.**

### Las redirecciones no funcionan

Verifica que `.htaccess` está siendo leído:
- Crea un `.htaccess` de prueba con solo `Options -Indexes` y confirma que el listado de directorio desaparece.
- Si sigue apareciendo, `AllowOverride` no está activo — contacta al hosting.

---

## Cuándo eliminar el proyecto

El proyecto puede eliminarse cuando Google deje de indexar las URLs del dominio antiguo. Para comprobarlo:

```
site:dominio-antiguo.com
```

Cuando el resultado sea 0 páginas indexadas, el redirector ya no es necesario.
