# Hoja de ruta de EasyPodcast

Este documento conserva ideas pendientes de evaluación. No implica un compromiso de fecha ni sustituye a `CHANGELOG.md`: cuando una mejora se implemente, deberá documentarse bajo `## Siguiente release`.

## Prioridades propuestas

| Prioridad | Mejora | Objetivo | Estado |
|---:|---|---|---|
| 1 | Transcripciones Podcasting 2.0 | Mejorar accesibilidad, búsqueda y distribución | Implementada |
| 2 | Capítulos interactivos | Facilitar la navegación dentro de episodios | Fase 1 implementada |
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

### Fase 1: versión funcional

- Guardar capítulos estructurados por episodio mediante una migración segura.
- Incorporar un editor sencillo para añadir y eliminar filas con tiempo de inicio y título.
- Validar títulos obligatorios, tiempos ordenados, valores duplicados y duración del episodio.
- Generar el JSON compatible mediante un endpoint público estable y enlazarlo en el RSS con `<podcast:chapters>` y el MIME `application/json+chapters`.
- Mostrar una lista accesible en la página del episodio que permita saltar a cada punto del reproductor.
- Incluir creación, consulta, actualización y eliminación en la API, además de su documentación.
- Mantener aislamiento Multipodcast, borrado de caché, traducciones completas y pruebas de regresión.

### Fase 2: experiencia avanzada

- Añadir enlaces e imágenes opcionales a los capítulos, validando URLs seguras y pertenencia de los recursos locales al podcast.
- Permitir reordenar visualmente los capítulos sin editar manualmente sus filas.
- Resaltar automáticamente el capítulo activo mientras avanza la reproducción.
- Mostrar miniaturas y enlaces en la lista pública sin perjudicar la accesibilidad.
- Valorar la importación de capítulos existentes desde formatos compatibles.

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
