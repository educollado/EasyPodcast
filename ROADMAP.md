# Hoja de ruta de EasyPodcast

Este documento conserva ideas pendientes de evaluación. No implica un compromiso de fecha ni sustituye a `CHANGELOG.md`: cuando una mejora se implemente, deberá documentarse bajo `## Siguiente release`.

## Prioridades propuestas

| Prioridad | Mejora | Objetivo | Estado |
|---:|---|---|---|
| 1 | Transcripciones Podcasting 2.0 | Mejorar accesibilidad, búsqueda y distribución | Implementada |
| 2 | Capítulos interactivos | Facilitar la navegación dentro de episodios | Pendiente |
| 3 | Publicación programada exacta | Publicar a la hora prevista aunque no haya visitas | Pendiente |
| 4 | Enlaces de apoyo | Mostrar donaciones o membresías en web y RSS | Pendiente |
| 5 | Diagnóstico del sistema | Detectar problemas de instalación y permisos | Pendiente |

## 1. Transcripciones Podcasting 2.0

- Permitir adjuntar una transcripción WebVTT a cada episodio.
- Validar tipo, tamaño y estructura antes de guardarla.
- Mostrarla de forma accesible en la página pública del episodio.
- Publicarla en el RSS mediante `<podcast:transcript>` y el namespace `https://podcastindex.org/namespace/1.0`.
- Incluir su texto en la búsqueda sin duplicar contenido ni permitir HTML inseguro.
- Mantener aislamiento por podcast, borrado seguro y soporte en backups.

Referencia: [especificación de transcripciones de Podcasting 2.0](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/examples/transcripts/transcripts.md).

## 2. Capítulos interactivos

- Incorporar un editor de capítulos con tiempo de inicio, título, enlace e imagen opcional.
- Permitir saltar a un capítulo desde el reproductor público.
- Generar el JSON compatible y enlazarlo mediante `<podcast:chapters>`.
- Validar tiempos ordenados, URLs seguras y pertenencia de las imágenes al podcast.

Referencia: [namespace oficial de Podcasting 2.0](https://github.com/Podcastindex-org/podcast-namespace/blob/main/README.md).

## 3. Publicación programada exacta

- Añadir un comando CLI idempotente para publicar episodios programados vencidos.
- Documentar su ejecución mediante cron o temporizador equivalente.
- Conservar la publicación actual activada por visitas como mecanismo de respaldo.
- Regenerar feed, sitemap y caché únicamente cuando cambie algún episodio.
- Evitar ejecuciones simultáneas mediante un bloqueo seguro.

## 4. Enlaces de apoyo

- Permitir uno o varios enlaces configurables para donaciones o membresías.
- Mostrar una llamada a la acción opcional en la web pública.
- Publicarlos en el feed mediante `<podcast:funding>`.
- Validar HTTPS, limitar longitud y escapar siempre el texto mostrado.

## 5. Diagnóstico del sistema

- Añadir una pantalla reservada al administrador global.
- Comprobar versión y extensiones PHP, escritura en SQLite y directorios, espacio disponible y generación de feed/sitemap.
- Mostrar el estado del planificador cuando se configure la publicación por cron.
- No exponer rutas, credenciales ni detalles sensibles a usuarios sin permisos.
- Ofrecer resultados accionables sin modificar automáticamente producción.

## Criterio para iniciar una mejora

Antes de implementarla se debe concretar su alcance, migración de base de datos, impacto en Multipodcast, API, backups, traducciones, seguridad, caché y pruebas de regresión.
