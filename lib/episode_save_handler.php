<?php

declare(strict_types=1);

require_once __DIR__ . '/episode_helpers.php';
require_once __DIR__ . '/upload_service.php';
require_once __DIR__ . '/cache_service.php';
require_once __DIR__ . '/../feed_builder.php';
require_once __DIR__ . '/sitemap_builder.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/transcript_service.php';
require_once __DIR__ . '/chapter_service.php';

/**
 * Convierte bytes a MB para mostrarlos en el formulario sin perder precisión
 * al volver a guardar un episodio que no se ha modificado.
 */
function audioBytesToMegabytesForInput(string $bytes): string
{
    if ($bytes === '' || !ctype_digit($bytes)) {
        return '';
    }

    return number_format((int) $bytes / 1048576, 2, '.', '');
}

/**
 * Convierte los MB introducidos en el formulario al entero de bytes requerido
 * por el enclosure RSS. Si el formato no es válido conserva el valor para que
 * la validación habitual muestre el error.
 */
function audioMegabytesToBytes(string $megabytes): string
{
    $normalized = str_replace(',', '.', trim($megabytes));
    if ($normalized === '') {
        return '';
    }
    if (!preg_match('/^\d+(?:\.\d+)?$/', $normalized)) {
        return $megabytes;
    }

    $bytes = (float) $normalized * 1048576;
    if (!is_finite($bytes) || $bytes > PHP_INT_MAX) {
        return $megabytes;
    }

    return (string) ((int) round($bytes));
}

/**
 * Valida el formulario de episodio. Función pura: sin acceso a BD ni efectos laterales.
 *
 * Al no tener dependencias externas es directamente testeable sin base de datos ni ficheros.
 *
 * @param array $form
 * @return ?string null si válido, string de error si no
 */
function validateEpisodeForm(array $form): ?string
{
    $status = (string) ($form['status'] ?? '');

    // explicit admite tres estados: heredar del podcast (''), no ('0') o sí ('1').
    if (!in_array($form['explicit'] ?? '', ['', '0', '1'], true)) {
        return __('El valor de explícito no es válido.');
    }

    if (!in_array($status, ['draft', 'published', 'scheduled'], true)) {
        return __('El estado debe ser draft, published o scheduled.');
    }

    if ($status === 'scheduled' && trim($form['pub_date'] ?? '') === '') {
        return __('La fecha de publicación es obligatoria para programar un capítulo.');
    }

    // episode_type es opcional; si se informa debe ser uno de los valores del estándar iTunes.
    if (($form['episode_type'] ?? '') !== '' && !in_array($form['episode_type'], ['full', 'trailer', 'bonus'], true)) {
        return __('El tipo de episodio debe ser full, trailer o bonus.');
    }

    if (($form['title'] ?? '') === '') {
        return __('El título es obligatorio.');
    }

    if ($status !== 'draft' && ($form['content'] ?? '') === '') {
        return __('Título y descripción son obligatorios.');
    }

    // Valida el formato solo si pub_date viene informado (puede llegar vacío cuando
    // saveEpisode aún no lo ha auto-completado, o en tests que pasen un valor explícito).
    if (($form['pub_date'] ?? '') !== '' && normalizeDateTime($form['pub_date']) === null) {
        return __('La fecha de publicación no es válida.');
    }

    // Los tres campos numéricos son opcionales (cadena vacía permitida).
    // Si se informan deben ser enteros no negativos representados como string.
    foreach (['audio_size_bytes', 'season_number', 'episode_number'] as $field) {
        $value = $form[$field] ?? '';
        if ($value === '') {
            continue;
        }
        if (!ctype_digit($value) || (int) $value < 0) {
            return __('Revisa los campos numéricos: deben ser enteros positivos.');
        }
    }

    return null;
}

/**
 * Devuelve el array inicial del formulario con defaults de podcast aplicados.
 *
 * Se usa al mostrar el formulario vacío (crear) y al limpiarlo tras un guardado exitoso.
 *
 * @param array $podcastDefaults
 * @return array
 */
function episodeFormDefaults(array $podcastDefaults): array
{
    return [
        'guid'             => '',
        'title'            => '',
        'content'          => '',
        'short_description' => '',
        'link'             => '',
        // pub_date se gestiona automáticamente: no se muestra en el formulario.
        // Se asigna en saveEpisode según el estado del episodio.
        'pub_date'         => '',
        'audio_url'        => '',
        'audio_mime_type'  => 'audio/mpeg',
        'audio_size_bytes' => '',
        'duration'         => '',
        'explicit'         => '',
        'season_number'    => '',
        'episode_number'   => '',
        'episode_type'     => '',
        // imagen y autor se prefijan con los valores del podcast para no tener que
        // rellenarlos manualmente en cada episodio cuando son siempre los mismos.
        'image_url'        => $podcastDefaults['image_url'] ?? '',
        'author'           => $podcastDefaults['author'] ?? '',
        'transcript_language' => $podcastDefaults['language'] ?? 'es-ES',
        'transcript_available' => '',
        // El editor dinámico serializa únicamente tiempo y título en este campo.
        'chapters_json' => '[]',
        'status'           => 'draft',
    ];
}

/**
 * Carga los valores por defecto del podcast desde la BD, incluyendo migración si es necesario.
 *
 * @param PDO $pdo
 * @return array{title: string, image_url: string, author: string, language: string, write_audio_metadata: int}
 */
function loadPodcastDefaults(PDO $pdo): array
{
    $defaults = ['title' => '', 'image_url' => '', 'author' => '', 'language' => 'es-ES', 'write_audio_metadata' => 0];

    // La tabla podcast puede no existir en instalaciones nuevas; devolvemos defaults vacíos.
    $podcastTableExists = (bool) $pdo
        ->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'podcast' LIMIT 1")
        ->fetchColumn();

    if (!$podcastTableExists) {
        return $defaults;
    }

    $podcast = activePodcast($pdo);
    $podcastData = $podcast !== null ? [
        'title' => $podcast['title'] ?? '',
        'image_url' => $podcast['image_url'] ?? '',
        'owner_name' => $podcast['owner_name'] ?? '',
        'language' => $podcast['language'] ?? 'es-ES',
        'write_audio_metadata' => $podcast['write_audio_metadata'] ?? 0,
    ] : null;
    if ($podcastData) {
        $defaults['title']                = trim((string) ($podcastData['title'] ?? ''));
        $defaults['image_url']            = trim((string) ($podcastData['image_url'] ?? ''));
        // El campo del podcast se llama owner_name; lo exponemos como 'author' para el episodio.
        $defaults['author']               = trim((string) ($podcastData['owner_name'] ?? ''));
        $defaults['language']             = trim((string) ($podcastData['language'] ?? 'es-ES'));
        $defaults['write_audio_metadata'] = (int) ($podcastData['write_audio_metadata'] ?? 0);
    }

    return $defaults;
}

/**
 * Orquesta la creación/actualización completa de un episodio.
 *
 * Secuencia: validación → subida imagen → subida audio → reescritura ID3
 *            → fallbacks defaults → persistencia BD → feed/sitemap/caché.
 *
 * @param PDO    $pdo
 * @param array  $form                 Datos del formulario (ya trimados)
 * @param bool   $isEditing
 * @param ?int   $episodeId
 * @param array  $podcastDefaults
 * @param array  $files                $_FILES
 * @param bool   $rewriteAudioMetadata Reescritura manual de ID3 en edición
 * @return array{error: string, notice: string, form: array, episode_id?: int}
 */
function saveEpisode(
    PDO $pdo,
    array $form,
    bool $isEditing,
    ?int $episodeId,
    array $podcastDefaults,
    array $files,
    bool $rewriteAudioMetadata
): array {
    $podcastId = activePodcastId($pdo);
    $podcast = activePodcast($pdo) ?? [];
    $isMulti = multipodcastEnabled($pdo);
    $form['content'] = sanitizeRichHtml((string) ($form['content'] ?? ''));
    $form['short_description'] = trim(
        preg_replace('/\s+/u', ' ', strip_tags((string) ($form['short_description'] ?? ''))) ?? ''
    );

    // 0. Estado previo del episodio (solo en edición).
    // Necesitamos saber si el episodio estaba en draft para detectar la primera publicación
    // y asignar la fecha real de publicación en ese momento.
    $previousStatus  = null;
    $existingPubDate = null;
    $transcriptVtt = null;
    $transcriptText = null;
    $transcriptLanguage = null;
    if ($isEditing && $episodeId !== null) {
        $prevStmt = $pdo->prepare('SELECT status, pub_date, transcript_vtt, transcript_text, transcript_language FROM episodes WHERE id = :id AND podcast_id = :podcast_id LIMIT 1');
        $prevStmt->execute([':id' => $episodeId, ':podcast_id' => $podcastId]);
        $prev = $prevStmt->fetch();
        if ($prev) {
            $previousStatus  = (string) ($prev['status'] ?? '');
            $existingPubDate = (string) ($prev['pub_date'] ?? '');
            $transcriptVtt = is_string($prev['transcript_vtt'] ?? null) ? $prev['transcript_vtt'] : null;
            $transcriptText = is_string($prev['transcript_text'] ?? null) ? $prev['transcript_text'] : null;
            $transcriptLanguage = is_string($prev['transcript_language'] ?? null) ? $prev['transcript_language'] : null;
        }
    }
    $form['transcript_available'] = $transcriptVtt !== null ? '1' : '';

    // Asignación de pub_date:
    // - Si el usuario introdujo una fecha en el formulario, se respeta siempre.
    // - Si el campo viene vacío:
    //     · Draft: sin fecha (NULL en BD).
    //     · Published sin fecha previa: asigna la fecha actual (momento de publicación).
    //     · Published con fecha ya existente: conserva la fecha original.
    $hasPreviousPubDate = ($existingPubDate !== null && $existingPubDate !== '');
    $userProvidedDate   = trim($form['pub_date']) !== '';

    if ($userProvidedDate) {
        // El usuario eligió una fecha explícita: se usa tal cual (ya validada arriba).
    } elseif ($form['status'] === 'published') {
        $form['pub_date'] = $hasPreviousPubDate ? $existingPubDate : date('Y-m-d\\TH:i');
    } elseif ($form['status'] === 'scheduled') {
        // Fecha obligatoria (validada en validateEpisodeForm). Si llega vacía, conservar la existente.
        $form['pub_date'] = $hasPreviousPubDate ? $existingPubDate : '';
    } else {
        $form['pub_date'] = ''; // draft
    }

    // Primera publicación/programación sin fecha previa → generar el link con la fecha programada.
    // Para 'scheduled' el link se genera aquí para que, cuando el scheduler publique por SQL,
    // el episodio ya tenga su URL canónica en BD.
    $isFirstPublish = ($form['status'] === 'published' || $form['status'] === 'scheduled') && !$hasPreviousPubDate;

    // 1. Validación básica del formulario.
    // Se hace antes de cualquier operación de I/O para fallar rápido.
    $validationError = validateEpisodeForm($form);
    if ($validationError !== null) {
        return ['error' => $validationError, 'notice' => '', 'form' => $form];
    }

    // La transcripción se valida antes de procesar el resto de subidas.
    try {
        if (($form['remove_transcript'] ?? '') === '1') {
            $transcriptVtt = null;
            $transcriptText = null;
            $transcriptLanguage = null;
        } else {
            $transcriptUpload = readWebVttUpload(
                is_array($files['transcript_file'] ?? null) ? $files['transcript_file'] : ['error' => UPLOAD_ERR_NO_FILE]
            );
            if ($transcriptUpload !== null) {
                $transcriptVtt = $transcriptUpload['vtt'];
                $transcriptText = $transcriptUpload['text'];
            }
            if ($transcriptVtt !== null) {
                $transcriptLanguage = normalizeTranscriptLanguage((string) ($form['transcript_language'] ?? ''));
            }
        }
    } catch (RuntimeException $e) {
        $form['transcript_available'] = $transcriptVtt !== null ? '1' : '';
        return ['error' => publicAppError($e, basename(__FILE__)), 'notice' => '', 'form' => $form];
    }
    $form['transcript_available'] = $transcriptVtt !== null ? '1' : '';

    // Normalizamos la fecha aquí una vez; la usaremos en el link autogenerado y en la BD.
    $pubDateNormalized = normalizeDateTime($form['pub_date']);
    $baseUrl = resolveBaseUrl($pdo);

    $imagesDir = podcastStorageDirectory(dirname(__DIR__), 'images', $podcast, $isMulti);
    $audiosDir = podcastStorageDirectory(dirname(__DIR__), 'audios', $podcast, $isMulti);

    // 2. Subida imagen.
    // Si no viene el índice 'image_file' en $files, simulamos un array con UPLOAD_ERR_NO_FILE
    // para que handleImageUpload lo trate como "sin subida" en lugar de lanzar un aviso.
    $imageFileData = is_array($files['image_file'] ?? null) ? $files['image_file'] : ['error' => UPLOAD_ERR_NO_FILE];
    $imageResult = handleImageUpload($imageFileData, $baseUrl, $imagesDir);
    if ($imageResult['error'] !== null) {
        return ['error' => $imageResult['error'], 'notice' => '', 'form' => $form];
    }
    if ($imageResult['url'] !== null) {
        // Solo sobreescribimos image_url si se subió imagen nueva; si no, conservamos
        // el valor que el usuario escribió en el campo de texto.
        $form['image_url'] = $imageResult['url'];
    }

    // 3. Subida audio.
    $audioFileData = is_array($files['audio_file'] ?? null) ? $files['audio_file'] : ['error' => UPLOAD_ERR_NO_FILE];
    $audioResult = handleAudioUpload($audioFileData, $form, $podcastDefaults, $baseUrl, $audiosDir);
    if ($audioResult['error'] !== null) {
        return ['error' => $audioResult['error'], 'notice' => '', 'form' => $form];
    }
    $id3Notice = '';
    if ($audioResult['uploaded']) {
        // Si se subió audio nuevo, los campos url/mime/size se actualizan desde el fichero real.
        $form['audio_url']        = (string) $audioResult['url'];
        $form['audio_mime_type']  = (string) $audioResult['mime'];
        $form['audio_size_bytes'] = (string) $audioResult['size'];
        $id3Notice = $audioResult['id3Notice'];
    }

    // Registrar subidas propias antes de asociarlas. En Multipodcast, pegar una
    // URL local de otro canal no puede convertir un audio privado en público.
    $audioKey = localAudioKey($form['audio_url']);
    $localAudioPath = null;
    $isLocalFile = false;
    if ($audioResult['uploaded'] && $audioKey === null) {
        return ['error' => __('El audio local no pertenece al podcast activo.'), 'notice' => '', 'form' => $form];
    }
    if ($audioKey !== null) {
        $isOwned = podcastOwnsLocalAudio($pdo, $audioKey, $podcastId);
        $isLocalFile = localAudioFile($audioKey) !== null;
        if ($isLocalFile && !$isOwned && ($audioResult['uploaded'] || !$isMulti) && $podcastId > 0) {
            $isOwned = claimLocalAudio($pdo, $audioKey, $podcastId);
        }
        if (($isLocalFile || $audioResult['uploaded']) && !$isOwned) {
            return ['error' => __('El audio local no pertenece al podcast activo.'), 'notice' => '', 'form' => $form];
        }
        $localAudioPath = $isOwned ? $audioKey : null;
    }

    // 4. Validación de audio post-subida.
    // Se comprueba aquí (y no en validateEpisodeForm) porque la URL y el tamaño
    // pueden provenir del fichero recién subido y no existir aún en el formulario inicial.
    if ($form['status'] !== 'draft') {
        if ($form['audio_url'] === '') {
            return ['error' => __('Debes indicar la URL de audio o subir un fichero de audio.'), 'notice' => '', 'form' => $form];
        }
        if ($form['audio_mime_type'] === '') {
            return ['error' => __('El MIME del audio es obligatorio.'), 'notice' => '', 'form' => $form];
        }
        if ($form['audio_size_bytes'] === '' || !ctype_digit($form['audio_size_bytes']) || (int) $form['audio_size_bytes'] <= 0) {
            return ['error' => __('El tamaño del audio debe ser un entero mayor que 0.'), 'notice' => '', 'form' => $form];
        }
    }

    $form['duration'] = resolveEpisodeDuration((string) ($form['duration'] ?? ''), $form['audio_url']);

    // Los capítulos se validan cuando ya conocemos la duración efectiva del audio,
    // pero antes de modificar la base de datos.
    try {
        $validatedChapters = decodeEpisodeChapters((string) ($form['chapters_json'] ?? '[]'), $form['duration']);
        validateChapterImageOwnership($pdo, $validatedChapters, $podcast, $isMulti, [(string) ($form['image_url'] ?? '')]);
    } catch (RuntimeException $e) {
        return ['error' => publicAppError($e, basename(__FILE__)), 'notice' => '', 'form' => $form];
    }

    // 5. Fallbacks de defaults del podcast.
    // Si el usuario dejó imagen o autor en blanco, heredamos los del podcast.
    if ($form['image_url'] === '' && ($podcastDefaults['image_url'] ?? '') !== '') {
        $form['image_url'] = $podcastDefaults['image_url'];
    }
    if ($form['author'] === '' && ($podcastDefaults['author'] ?? '') !== '') {
        $form['author'] = $podcastDefaults['author'];
    }

    // 6. Reescritura ID3 en edición (sin subida nueva de audio).
    // Se activa si: estamos editando, no se subió audio nuevo, y además
    // se pulsó el botón manual O la opción global del podcast está activa.
    $shouldRewriteMetadata = $isEditing
        && !$audioResult['uploaded']
        && ($rewriteAudioMetadata || ($podcastDefaults['write_audio_metadata'] ?? 0) === 1);

    if ($shouldRewriteMetadata && $localAudioPath !== null
        && podcastExclusivelyOwnsLocalAudio($pdo, $localAudioPath, $podcastId)) {
        $id3Result = handleId3Rewrite($form['audio_url'], $form, $podcastDefaults);
        $id3Notice = $id3Result['id3Notice'];
        // Si la reescritura cambió el tamaño del fichero, actualizamos audio_size_bytes en BD.
        if ($id3Result['sizeBytes'] !== null) {
            $form['audio_size_bytes'] = (string) $id3Result['sizeBytes'];
        }
    }

    // 7. Link público: se genera al crear o al publicar por primera vez (draft → published).
    // En la primera publicación se regenera con la fecha real de publicación aunque ya
    // hubiera un link provisional basado en la fecha de creación del borrador.
    // En re-edición de episodios publicados se respeta el link existente para no romper URLs indexadas.
    if (!$isEditing || $isFirstPublish) {
        $form['link'] = buildEpisodePublicLink($baseUrl, $pubDateNormalized, $form['title']);
    }

    // 8. GUID autogenerado si está vacío.
    if ($form['guid'] === '') {
        $form['guid'] = generateGuid();
    }

    // 9. Persistencia en BD.
    if ($isEditing && $episodeId !== null) {
        $stmt = $pdo->prepare(
            'UPDATE episodes
             SET guid = :guid,
                 title = :title,
                 content = :content,
                 short_description = :short_description,
                 link = :link,
                 pub_date = :pub_date,
                 audio_url = :audio_url,
                 local_audio_path = :local_audio_path,
                 audio_mime_type = :audio_mime_type,
                 audio_size_bytes = :audio_size_bytes,
                 duration = :duration,
                 explicit = :explicit,
                 season_number = :season_number,
                 episode_number = :episode_number,
                 episode_type = :episode_type,
                 image_url = :image_url,
                 author = :author,
                 transcript_vtt = :transcript_vtt,
                 transcript_text = :transcript_text,
                 transcript_language = :transcript_language,
                 status = :status,
                 updated_at = datetime(\'now\')
             WHERE id = :id AND podcast_id = :podcast_id'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO episodes
             (podcast_id, guid, title, content, short_description, link, pub_date, audio_url, local_audio_path, audio_mime_type, audio_size_bytes,
              duration, explicit, season_number, episode_number, episode_type, image_url, author,
              transcript_vtt, transcript_text, transcript_language, status, updated_at)
             VALUES
             (:podcast_id, :guid, :title, :content, :short_description, :link, :pub_date, :audio_url, :local_audio_path, :audio_mime_type, :audio_size_bytes,
              :duration, :explicit, :season_number, :episode_number, :episode_type, :image_url, :author,
              :transcript_vtt, :transcript_text, :transcript_language, :status, datetime(\'now\'))'
        );
    }

    // Los campos opcionales se guardan como NULL en BD cuando están vacíos,
    // en lugar de cadena vacía, para que los JOINs y filtros funcionen correctamente.
    $params = [
        ':podcast_id'       => $podcastId,
        ':guid'              => $form['guid'],
        ':title'             => $form['title'],
        ':content'           => $form['content'],
        ':short_description' => $form['short_description'] !== '' ? $form['short_description'] : null,
        ':link'              => $form['link'] !== '' ? $form['link'] : null,
        ':pub_date'         => $pubDateNormalized,
        ':audio_url'        => $form['audio_url'],
        ':local_audio_path' => $localAudioPath,
        ':audio_mime_type'  => $form['audio_mime_type'],
        ':audio_size_bytes' => (int) $form['audio_size_bytes'],
        ':duration'         => $form['duration'] !== '' ? $form['duration'] : null,
        ':explicit'         => $form['explicit'] !== '' ? (int) $form['explicit'] : null,
        ':season_number'    => $form['season_number'] !== '' ? (int) $form['season_number'] : null,
        ':episode_number'   => $form['episode_number'] !== '' ? (int) $form['episode_number'] : null,
        ':episode_type'     => $form['episode_type'] !== '' ? $form['episode_type'] : null,
        ':image_url'        => $form['image_url'] !== '' ? $form['image_url'] : null,
        ':author'           => $form['author'] !== '' ? $form['author'] : null,
        ':transcript_vtt'   => $transcriptVtt,
        ':transcript_text'  => $transcriptText,
        ':transcript_language' => $transcriptLanguage,
        ':status'           => $form['status'],
    ];
    if ($isEditing && $episodeId !== null) {
        $params[':id'] = $episodeId;
    }
    // Episodio y capítulos forman una sola unidad: si falla la tabla hija no se
    // deja guardado un episodio con una lista parcial o desactualizada.
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $stmt->execute($params);
        // La limpieza global puede haber actuado antes de adquirir el bloqueo de escritura.
        if ($isLocalFile && localAudioFile($audioKey) === null) {
            throw new UserFacingError(__('El audio local no pertenece al podcast activo.'));
        }
        // En creación lastInsertId identifica el episodio recién insertado; en edición
        // se conserva el ID recibido y siempre se filtra también por podcast.
        $savedEpisodeId = ($isEditing && $episodeId !== null) ? $episodeId : (int) $pdo->lastInsertId();
        replaceEpisodeChapters($pdo, $savedEpisodeId, $podcastId, $validatedChapters);
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // 10. Mensaje y reset del formulario al crear.
    $notice = ($isEditing && $episodeId !== null)
        ? __('Capítulo actualizado correctamente.')
        : __('Capítulo guardado correctamente.');

    // Tras una creación exitosa reseteamos el formulario para que el usuario pueda
    // añadir otro episodio de inmediato. En edición conservamos los datos guardados.
    if (!$isEditing || $episodeId === null) {
        $form = episodeFormDefaults($podcastDefaults);
    }

    // 11. Regenerar feed.xml, sitemap.xml y limpiar caché.
    // El fallo de estos efectos secundarios no debe impedir que el episodio se haya guardado;
    // por eso capturamos Throwable y lo informamos como aviso en lugar de propagar la excepción.
    try {
        writePodcastFeedFile($pdo, dirname(__DIR__) . '/feed.xml', resolveFeedSelfHref($pdo));
        writePodcastSitemapFile($pdo, dirname(__DIR__) . '/sitemap.xml');
    } catch (Throwable $feedError) {
        $notice .= ' ' . __('(Aviso: no se pudo regenerar feed.xml/sitemap.xml)');
    }
    if (!clearWebCache()) {
        $notice .= ' ' . __('(Aviso: no se pudo limpiar completamente la caché)');
    }
    // id3Notice se adjunta al notice para que el usuario lo vea en un único bloque de aviso.
    if ($id3Notice !== '') {
        $notice .= ' (' . $id3Notice . ')';
    }

    return ['error' => '', 'notice' => $notice, 'form' => $form, 'episode_id' => $savedEpisodeId];
}
