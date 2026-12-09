# Seguridad del Proyecto — Libro Contable

Documento con las directrices y medidas de seguridad implementadas.

## Modelo de seguridad
- **Autenticación**: Sesiones PHP estándar. Uso de `session_regenerate_id()` en el login para prevenir fijación de sesión.
- **Autorización**: Cada recurso verifica la existencia de `$_SESSION['usuario_id']`.
- **Protección**: Todas las páginas internas incluyen `includes/auth.php`.
- **Instalador**: El archivo `install.php` se bloquea automáticamente al detectar el archivo `config/.installed`.

## Archivos sensibles
- **`config/database.php`**: Contiene credenciales y la `SECRET_KEY`. Debe tener permisos `600`.
- **`config/.installed`**: Indica que la app ya fue configurada. Permisos `600`.
- **`.htaccess`**: Bloquea el acceso web a la carpeta `config/` y otros archivos críticos (`.sql`, `.md`, `.log`).
- **`.gitignore`**: Asegura que las credenciales locales y el lock file no se suban al repositorio.

## Inputs y outputs
- **Sanitización**: Todos los inputs pasan por `trim()` y cast de tipo (ej. `(int)`).
- **Escapado**: El output HTML se procesa con `htmlspecialchars()` a través del helper `e()`.
- **Consultas**: Uso estricto de PDO *Prepared Statements*.
- **Archivos**: Las subidas se limitan a PDF/JPG/PNG, con límite de tamaño y MIME real validado con `finfo`. En el escaneo con IA el archivo **no se guarda**: se lee del temporal de PHP y se descarta al terminar la petición.

## Headers de seguridad
Configurados vía `.htaccess`:
- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: SAMEORIGIN`
- `X-XSS-Protection: 1; mode=block`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Content-Security-Policy`: Restringe recursos a dominios confiables (CDNs oficiales)
- `Permissions-Policy`: Deshabilita características innecesarias (geolocation, camera, etc.)
- `Cache-Control`: Previene caching de páginas PHP sensibles

## Recursos externos (CDNs)
Todos los CDNs usan `crossorigin="anonymous"` para carga segura:
- Bootstrap 5.3.3 (CSS + JS)
- Bootstrap Icons 1.11.3
- Chart.js 4.4.1
- Tom Select 2.3.1
- PDF.js 3.11.174 **local** en `vendor/pdfjs/` (sin CDN)
- Google Fonts (Inter)

## Escaneo de facturas con IA
- **API key**: se guarda cifrada con **AES-256-GCM**; la clave de cifrado se deriva de `SECRET_KEY` con `hash_hkdf`. Nunca se envía al navegador: la UI solo muestra una máscara (`••••••••abcd`).
- **Endpoint**: `compras/analizar_ia.php` exige sesión, CSRF y un límite de 30 análisis/hora por usuario. Valida MIME real (`finfo`), tamaño máximo (10 MB) y devuelve errores legibles sin trazas.
- **Documentos**: la imagen o PDF **no se almacena** en el servidor. Se lee del temporal de PHP, se comprime/reencodea y se descarta.
- **Terceros**: la imagen se envía a Ollama Cloud con la cuenta/API key del cliente. Se avisa en la interfaz de ajustes y en el panel de escaneo.
- **Logs**: `ia_uso` guarda modelo, latencia, tokens y estado; nunca imagen, base64 ni respuesta cruda del modelo.
- **Proveedor**: si la IA no identifica al proveedor, se abre el modal pre-rellenado; el usuario confirma antes de crearlo.
- **Duplicados**: se avisa de posibles duplicados por proveedor + número (y respaldo por número + fecha + total) sin bloquear la revisión.

## Checklist antes de cada deploy
- [ ] `config/database.php` **NO** está incluido en el repositorio.
- [ ] No existen funciones de depuración (`var_dump`, `print_r`) en el código.
- [ ] No existen credenciales fuera de los archivos de configuración.
- [ ] El instalador está bloqueado (existe `config/.installed`).
- [ ] HTTPS está configurado y activo.
- [ ] Permisos: `755` para directorios, `644` para archivos, `600` para configuraciones.
- [ ] No hay archivos `debug_*.php` o logs expuestos en producción.
- [ ] La API key de IA está cifrada y no aparece en HTML, logs ni respuestas AJAX (solo máscara).
- [ ] No hay documentos de escaneo almacenados en el servidor.
- [ ] Los CDNs tienen atributo `crossorigin="anonymous"`.
- [ ] El CSP del `.htaccess` incluye todos los dominios necesarios.

## Lo que NUNCA debes hacer
- **No subir** configuraciones sensibles a Git.
- **No mostrar** trazas de error (stack traces) en producción.
- **No usar** algoritmos débiles como MD5 o SHA1 para contraseñas.
- **No confiar** en IDs de usuario recibidos sin validación: `(int)get('id')`.
- **No incluir** archivos dinámicamente basados en inputs directos.
- **No usar** la función `eval()`.
- **No ejecutar** comandos de sistema (`shell_exec`, etc.) con datos del usuario.
