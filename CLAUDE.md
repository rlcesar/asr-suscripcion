# CLAUDE.md

Plugin `asr-suscripcion` (ASR Racing): suscripción por correo a los comunicados con doble opt-in (RGPD), por idioma (ES `/`, EN `/en/`, WPML). Hito S del PLAN (S1, S2 y la parte de idioma de W12). El SMTP no es de este plugin: lo pone `asr-nucleo` (N4); aquí solo `wp_mail()` con remitente configurable.

## Convenciones
- Prefijo `asr_sus_` / `ASR_SUS_`, clases CSS `asr-sus-`, text domain `asr-suscripcion`. Comentarios y textos en castellano; EN en `languages/` (en_GB; regenerar con `wp i18n make-pot/make-mo/make-php`).
- WPCS estricto: `phpcs -n` y `phpcs` desde la raíz. Sin build, sin recursos externos.
- Cada cambio, una línea en `CHANGELOG.txt`.

## Decisiones
- La web se llama **Kumho Motorsport Europe** (lo que ve el suscriptor); el **responsable** es el ajuste `asr_sus_responsable` («ASR Tyres», pendiente de confirmar razón social, NIF y dirección).
- Alta: REST pública `POST /wp-json/asr-sus/v1/alta`. Siempre la misma respuesta exista o no el email; errores solo de formato/casilla. Trampa `web`, tiempo mínimo `ms` (medido por JS, 3 s), 5 altas por hora y hash de IP (HMAC; la IP no se guarda), 10 min entre correos al mismo email. Un activo no recibe nada.
- Token: 48 hex aleatorios, solo se guarda el SHA-256 (`token_hash`), caduca a los 7 días y se borra al confirmar.
- Confirmación: `/suscripcion/confirmar/?t=` (regla de reescritura `asr_sus`, sin páginas en la BD). GET muestra un botón; el POST confirma (así un previsualizador de enlaces no confirma por la persona). Ruta pensada para añadir `baja` en S4.
- Idioma: el de la página del formulario (hidden `data-idioma`, lista blanca es|en); `asr_sus_en_idioma()` cambia locale, gettext y WPML (`en-us`) para correos y página de confirmación.
- Consentimiento: `texto_version` (ajuste `asr_sus_version_texto`), `idioma`, `fecha_alta` y `fecha_confirmacion`.

- Respuesta igual en tiempo: el trabajo (BD y correo) va diferido a `shutdown` tras `fastcgi_finish_request`/`litespeed_finish_request`. Un email activo recibe un aviso «ya estás suscrito» (respeta los 10 min). `ultimo_correo` solo se marca si `wp_mail` tiene éxito; los fallos van a `error_log` sin el email completo.
- IP del límite: solo `REMOTE_ADDR`, salvo que esté en el ajuste `asr_sus_proxies_confianza` (IPs/CIDR, vacío por defecto): entonces se usa `X-Forwarded-For` (último no confiable de derecha a izquierda). **Comprobar en SiteGround/Axarnet** qué IP llega en `REMOTE_ADDR` y si hay proxy; si no, el límite sería global. Tope global de altas por hora: `asr_sus_tope_global` (60).

- **Riesgo conocido (tiempos):** queda ~30 ms de diferencia medida en Local entre «pendiente reciente» y nuevo/activo; inapreciable por red. Mitigación futura: cola con `wp_schedule_single_event` que S3 reutilizará.
- **Despliegue:** con `asr_sus_proxies_confianza` vacío y la web detrás de un proxy, todos los visitantes comparten IP (límite efectivamente global): comprobar `REMOTE_ADDR` en SiteGround/Axarnet. Las entradas con prefijo inválido (`/abc`, `/0`, fuera de rango) se descartan.

## Envío de comunicados (S3)
- **Programación:** al pasar un `post` a `publish` por primera vez (meta `asr_sus_estado_envio` por entrada: `programado|enviando|enviado|cancelado`; la meta existe = ya decidido, actualizar no reenvía; `wpml-config.xml` la marca `ignore` para que no se copie a traducciones) se programa un evento `asr_sus_iniciar_envio` (arg: ID) a los 30 min, o a la hora HH:MM (próxima ocurrencia, zona del sitio) del panel «Sala de prensa» (`metabox-envio.php`: 30 min | hora | no enviar). Solo si lo hace una persona logueada con `publish_post`, o una publicación programada (`future`→`publish`). Borradores, REST/MCP en borrador y publicaciones sin usuario no envían. Cancelar = elegir «No enviar» y Actualizar mientras esté `programado` (también se puede cambiar la hora). En el editor de bloques el panel se guarda tras la publicación y reprograma.
- **Cola:** al iniciar, `INSERT IGNORE` en `asr_sus_envios` (único `comunicado_id+suscriptor_id`) de los suscriptores `activo` del MISMO idioma que la entrada (WPML `wpml_post_language_details`; ES→`es`, EN→`en`). Quien se dé de baja entre medias se marca `omitido`. Esquema 2: `proximo_intento`, `ultimo_error`.
- **Lotes:** evento único `asr_sus_procesar_cola` que se reprograma tras cada lote. Ajustes `asr_sus_lote_tamano` (20) y `asr_sus_lote_pausa` (5 min): **provisionales, se recalcularán con los límites de correo del hosting (T38/T39, hoy sin confirmar)**. 3 intentos con espera creciente (10 min × intento; filtro `asr_sus_espera_reintento`), luego `error`. Fallos a `error_log` sin email (solo IDs). Bloqueo por opción `asr_sus_cola_bloqueo` (10 min). **Recomendado cron real** (`DISABLE_WP_CRON` + tarea cada 5 min a `wp-cron.php`/`wp cron event run --due-now`), para no depender de visitas.
- **Correo:** `correo-comunicado.php` (HTML en tablas + `AltBody` texto plano vía `phpmailer_init`) y `cuerpo-correo.php` (bloques `paragraph|heading|list|quote|pullquote` y contenedores; kses + DOM; enlaces absolutos; sin imágenes del cuerpo). Imágenes de marca en `assets/correo/` (URLs absolutas del plugin) y foto destacada como JPG de 1200 px cacheado en `uploads/asr-suscripcion/` (si no hay, `correo-generica.jpg`, hoy la foto de muestra de la propuesta: sustituir por la imagen de marca definitiva). Cabeceras `List-Unsubscribe` (https + mailto del remitente si hay) y `List-Unsubscribe-Post`. Con el transporte `mail()` de Local PHPMailer codifica la cabecera larga como palabra codificada (inválido): con SMTP de asr-nucleo (N4) no ocurre; comprobarlo al desplegar.
- **Enlace de baja (sin estado):** `/suscripcion/baja/<id>.<hmac>/` (`/en/…` con WPML), `hmac` = primeros 32 hex de `HMAC-SHA256(id|versión, clave)`; clave = `HMAC-SHA256('asr-sus-baja', salt auth + secure_auth)`; versión `ASR_SUS_BAJA_VERSION` (1). `asr_sus_verificar_token_baja()` devuelve el ID o 0. **S4 implementa el endpoint** (GET con botón, POST confirma).
- **WP-CLI:** `wp asr suscripcion enviar-prueba <post_id> <email> [--idioma=]` (un correo, sin cola) y `wp asr suscripcion cola <post_id> [--simular]`. Pruebas en Mailpit de Local (web en el puerto 10030). Ojo: en Local WP-Cron se lanza solo en la siguiente petición.

## Pendiente (S4–S5)
Baja y retención, privacidad (exportar/borrar), admin del listado. Página de privacidad EN (hoy el enlace cae a la ES si no hay traducción).
