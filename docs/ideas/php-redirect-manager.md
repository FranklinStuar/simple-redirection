# PHP Redirect Manager — eswindows-redirecter

> Generado: 2026-05-26 | Estado: Esperando verificación de entorno

## Problem Statement

Como redirigir 50-200 URLs de un dominio siendo eliminado al nuevo dominio rediseñado,
de forma segura y sin base de datos, mientras el SEO de transicion se completa.

## Contexto verificado

- **Volumen:** 50-200 URLs
- **Usuarios del panel:** Solo el administrador
- **Tipo de redirect:** 301 Permanente
- **Entorno:** Hosting compartido cPanel — subdominio dentro de `public_html/`
- **PHP:** 8.3
- **URLs sin mapeo:** Redireccion al home del nuevo dominio (configurable en codigo)

---

## Nuevo dominio — campo de configuracion

En `data/config.php` existira esta constante que el admin puede editar directamente:

```php
<?php
// NUEVO DOMINIO — editar antes de subir al servidor
define('FALLBACK_URL', 'https://nuevodomain.com');
define('FALLBACK_CODE', 301); // codigo HTTP para el fallback
```

Todas las URLs que no coincidan con ninguna regla seran redirigidas a `FALLBACK_URL`.

---

## Arquitectura de archivos

```
residential.miweb.com/          <- document root del subdominio
├── .htaccess                   <- Enruta todo a index.php
├── index.php                   <- Router: busca regla -> redirect | fallback
├── connection/
│   └── index.php               <- Panel admin (auth + CRUD de reglas)
└── _app_data_/                 <- Directorio con nombre oscuro (capa extra)
    ├── .htaccess               <- deny from all (Apache 2.2 + 2.4)
    ├── redirects.php           <- Reglas guardadas como PHP (no se sirve raw)
    └── config.php              <- Hash bcrypt + constante FALLBACK_URL
```

### Por que `redirects.php` en lugar de `.json`

En hosting compartido dentro de `public_html`, aunque `.htaccess` deniegue el acceso,
existe el riesgo de mala configuracion del servidor. Guardar los datos en un archivo
`.php` agrega una capa: si Apache lo sirve por error, PHP lo ejecutara (salida vacia)
en lugar de exponer el contenido raw. Los datos se guardan como una variable PHP:

```php
<?php return [
  'rules' => [
    // ...
  ]
];
```

El router los carga con `$data = require '_app_data_/redirects.php';`

### Proteccion del directorio `_app_data_/`

`.htaccess` dentro del directorio cubre ambas versiones de Apache:

```apache
# Apache 2.4
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>

# Apache 2.2
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
```

Capas de seguridad combinadas:
1. Nombre de directorio no obvio (`_app_data_/`)
2. `.htaccess` deny (Apache 2.2 y 2.4)
3. Extension `.php` — ejecuta en lugar de servir contenido
4. El router valida que el archivo exista antes de leerlo

---

## Estructura de una regla

```php
<?php return [
  'rules' => [
    [
      'from'        => ['/old-page-1', '/old-page-2', '/old-page-3'],
      'to'          => 'https://nuevodomain.com/nueva-pagina',
      'pass_params' => true,   // reenviar query string ?foo=bar
      'note'        => 'Consolidadas en landing de producto'
    ],
    [
      'from'        => ['/contacto'],
      'to'          => 'https://nuevodomain.com/contact',
      'pass_params' => false,
      'note'        => ''
    ]
  ]
];
```

---

## Logica del router (`index.php`)

```
request llega
  |
  +--> /connection/*  --> panel admin (connection/index.php)
  |
  +--> buscar PATH en reglas
        |
        +--> coincide --> redirect 301 a 'to' (+ query string si pass_params)
        |
        +--> no coincide --> redirect 301 a FALLBACK_URL
```

---

## Seguridad del panel (`/connection`)

| Capa | Implementacion |
|---|---|
| Autenticacion | Sesion PHP + bcrypt (`password_verify`) |
| Fuerza bruta | Rate limiting: contador de intentos en archivo, lockout 15 min |
| CSRF | Token en sesion validado en cada POST |
| Sesion | Regenerar ID al login, expirar por inactividad (30 min) |
| Headers | `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy` |
| Inputs | Filtrado y validacion de todas las URLs antes de guardar |
| PHP config | `display_errors Off`, `expose_php Off` via `.htaccess` |

---

## Scope del MVP

| Incluido | Fuera del scope |
|---|---|
| Panel con login seguro (bcrypt + sesion) | Multi-usuario / roles |
| CRUD de reglas con agrupacion many-to-one | Analytics / metricas |
| Reenvio de query string al nuevo dominio | Importar CSV masivo |
| Fallback configurable para URLs no mapeadas | A/B testing |
| Rate limiting de login (file-based) | Versionado de reglas |
| CSRF en todas las acciones del panel | Previa de redireccion |
| Compatibilidad Apache 2.2 y 2.4 | — |

## No estamos haciendo (y por que)

- **No base de datos** — proyecto temporal; SQLite/MySQL es over-engineering
- **No framework PHP** — superficie de ataque innecesaria en hosting compartido
- **No generar .htaccess dinamicamente** — un error en generacion puede tirar el sitio
- **No multiples usuarios** — eres el unico admin; YAGNI
- **No 502** — redirigir al nuevo dominio es mejor UX y SEO que una pagina de error

## Supuestos pendientes de verificar

- [ ] `RewriteEngine On` disponible en el hosting (probar con regla simple)
- [ ] PHP puede escribir en `_app_data_/` (verificar permisos en cPanel > File Manager)
- [ ] PHP 8.3 confirmado (`<?php echo phpversion();`)
