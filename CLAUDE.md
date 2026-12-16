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

## Pendiente (S3–S5)
Envío de comunicados, baja y retención, privacidad (exportar/borrar), admin del listado. Página de privacidad EN (hoy el enlace cae a la ES si no hay traducción).
