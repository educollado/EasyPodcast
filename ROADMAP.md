# Hoja de ruta de EasyPodcast

Este documento registra mejoras completadas y propuestas pendientes de evaluación. No implica un compromiso de fecha ni sustituye a `CHANGELOG.md`: las funcionalidades ya implementadas se documentan bajo `## Siguiente release` hasta su publicación.

## Prioridades propuestas

| Prioridad | Mejora | Objetivo | Estado |
|---:|---|---|---|
| 1 | Transcripciones Podcasting 2.0 | Mejorar accesibilidad, búsqueda y distribución | Implementada |
| 2 | Capítulos interactivos | Facilitar la navegación dentro de episodios | Implementada |
| 3 | Publicación programada exacta | Publicar a la hora prevista aunque no haya visitas | Implementada |
| 4 | Enlaces de apoyo | Mostrar donaciones o membresías en web y RSS | Implementada |
| 5 | Diagnóstico del sistema | Detectar problemas de instalación y permisos | Implementada |

## 1. Transcripciones Podcasting 2.0

- [x] Permitir adjuntar una transcripción WebVTT a cada episodio.
- [x] Validar tipo, tamaño y estructura antes de guardarla.
- [x] Mostrarla de forma accesible en la página pública del episodio.
- [x] Publicarla en el RSS mediante `<podcast:transcript>` y el namespace `https://podcastindex.org/namespace/1.0`.
- [x] Incluir su texto en la búsqueda sin duplicar contenido ni permitir HTML inseguro.
- [x] Mantener aislamiento por podcast, borrado seguro y soporte en backups.

Referencia: [especificación de transcripciones de Podcasting 2.0](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/examples/transcripts/transcripts.md).

## 2. Capítulos interactivos

### Fase 1: versión funcional — implementada

- [x] Guardar capítulos estructurados por episodio mediante una migración segura.
- [x] Incorporar un editor sencillo para añadir y eliminar filas con tiempo de inicio y título.
- [x] Validar títulos obligatorios, tiempos ordenados, valores duplicados y duración del episodio.
- [x] Generar el JSON compatible mediante un endpoint público estable y enlazarlo en el RSS con `<podcast:chapters>` y el MIME `application/json+chapters`.
- [x] Mostrar una lista accesible en la página del episodio que permita saltar a cada punto del reproductor.
- [x] Incluir creación, consulta, actualización y eliminación en la API, además de su documentación.
- [x] Mantener aislamiento Multipodcast, borrado de caché, traducciones completas y pruebas de regresión.

### Fase 2: experiencia avanzada — implementada

- [x] Añadir enlaces e imágenes opcionales a los capítulos, validando URLs seguras y pertenencia de los recursos locales al podcast.
- [x] Permitir reordenar visualmente los capítulos sin editar manualmente sus filas.
- [x] Resaltar automáticamente el capítulo activo mientras avanza la reproducción.
- [x] Mostrar miniaturas y enlaces en la lista pública sin perjudicar la accesibilidad.
- [x] Importar capítulos existentes desde archivos JSON Chapters compatibles.

Referencia: [namespace oficial de Podcasting 2.0](https://github.com/Podcastindex-org/podcast-namespace/blob/main/README.md).

## 3. Publicación programada exacta

- [x] Añadir un comando CLI idempotente para publicar episodios programados vencidos.
- [x] Documentar su ejecución mediante cron o temporizador equivalente.
- [x] Conservar la publicación actual activada por visitas como mecanismo de respaldo.
- [x] Regenerar feed, sitemap y caché únicamente cuando cambie algún episodio.
- [x] Evitar ejecuciones simultáneas mediante un bloqueo seguro.

## 4. Enlaces de apoyo

- [x] Permitir uno o varios enlaces configurables para donaciones o membresías.
- [x] Mostrar una llamada a la acción opcional en la web pública.
- [x] Publicarlos en el feed mediante `<podcast:funding>`.
- [x] Consultarlos y actualizarlos mediante `funding_links` en la API REST.
- [x] Validar HTTPS, limitar longitud y escapar siempre el texto mostrado.

## 5. Diagnóstico del sistema

- [x] Añadir una pantalla reservada al administrador global.
- [x] Comprobar versión y extensiones PHP, escritura en SQLite y directorios, espacio disponible y generación de feed/sitemap.
- [x] Mostrar el estado del planificador cuando se configure la publicación por cron.
- [x] No exponer rutas, credenciales ni detalles sensibles a usuarios sin permisos.
- [x] Ofrecer resultados accionables sin modificar automáticamente producción.

## Criterio para iniciar una mejora

Antes de implementarla se debe concretar su alcance, migración de base de datos, impacto en Multipodcast, API, backups, traducciones, seguridad, caché y pruebas de regresión.
