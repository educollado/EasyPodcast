<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/upload_service.php';

test('mediaPublicBaseUrl elimina el directorio del podcast de las URLs multimedia', function () {
    assert_eq('https://example.com', mediaPublicBaseUrl('https://example.com/aratos'));
    assert_eq('https://example.com:8443', mediaPublicBaseUrl('https://example.com:8443/otro/feed.xml'));
});

test('handleHeroImageUpload: no seleccionar hero no produce error', function () {
    $result = handleHeroImageUpload(
        ['error' => UPLOAD_ERR_NO_FILE],
        'https://example.com',
        sys_get_temp_dir()
    );

    assert_null($result['url']);
    assert_null($result['error']);
});

test('calculateHeroImageCrop: recorta una imagen horizontal desde el centro', function () {
    $crop = calculateHeroImageCrop(4000, 2000);
    assert_eq(4000, $crop['source_width']);
    assert_eq(1674, $crop['source_height']);
    assert_eq(163, $crop['source_y']);
    assert_eq(1720, $crop['target_width']);
    assert_eq(720, $crop['target_height']);
});

test('calculateHeroImageCrop: recorta una imagen vertical desde el centro', function () {
    $crop = calculateHeroImageCrop(1200, 2000);
    assert_eq(1200, $crop['source_width']);
    assert_eq(502, $crop['source_height']);
    assert_eq(749, $crop['source_y']);
    assert_eq(1200, $crop['target_width']);
    assert_eq(502, $crop['target_height']);
});

test('calculateHeroImageCrop: no amplía imágenes pequeñas', function () {
    $crop = calculateHeroImageCrop(860, 360);
    assert_eq(860, $crop['target_width']);
    assert_eq(360, $crop['target_height']);
});

test('calculateHeroImageCrop: rechaza dimensiones inválidas', function () {
    $thrown = false;
    try {
        calculateHeroImageCrop(0, 720);
    } catch (InvalidArgumentException) {
        $thrown = true;
    }
    assert_true($thrown, 'Se esperaba InvalidArgumentException para dimensiones inválidas.');
});

test('getExifOrientationTransform: orientación normal no transforma', function () {
    assert_eq(['angle' => 0, 'flip' => null], getExifOrientationTransform(1));
});

test('getExifOrientationTransform: orientación 6 corrige giro a la izquierda', function () {
    assert_eq(['angle' => -90, 'flip' => null], getExifOrientationTransform(6));
});

test('getExifOrientationTransform: orientación 8 corrige giro a la derecha', function () {
    assert_eq(['angle' => 90, 'flip' => null], getExifOrientationTransform(8));
});

test('getExifOrientationTransform: soporta orientaciones reflejadas', function () {
    assert_eq(['angle' => 0, 'flip' => 'horizontal'], getExifOrientationTransform(2));
    assert_eq(['angle' => 0, 'flip' => 'vertical'], getExifOrientationTransform(4));
    assert_eq(['angle' => -90, 'flip' => 'horizontal'], getExifOrientationTransform(5));
    assert_eq(['angle' => 90, 'flip' => 'horizontal'], getExifOrientationTransform(7));
});

test('getExifOrientationTransform: orientación 3 gira 180 grados', function () {
    assert_eq(['angle' => 180, 'flip' => null], getExifOrientationTransform(3));
});

test('getExifOrientationTransform: valor desconocido no transforma', function () {
    assert_eq(['angle' => 0, 'flip' => null], getExifOrientationTransform(99));
});

test('optimizeUploadedHeroImage genera WebP con el tamaño de hero esperado', function () {
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagewebp')) {
        return;
    }

    $sourcePath = tempnam(sys_get_temp_dir(), 'ep-hero-source-');
    assert_true(is_string($sourcePath));
    $image = imagecreatetruecolor(1200, 800);
    assert_true($image instanceof GdImage);
    $color = imagecolorallocate($image, 20, 80, 140);
    imagefilledrectangle($image, 0, 0, 1199, 799, $color);
    assert_true(imagejpeg($image, $sourcePath, 90));
    unset($image);

    $optimizedPath = $sourcePath;
    try {
        $optimizedPath = optimizeUploadedHeroImage($sourcePath);
        assert_true($optimizedPath !== $sourcePath);
        assert_true(str_ends_with($optimizedPath, '.webp'));
        $size = getimagesize($optimizedPath);
        assert_true(is_array($size));
        assert_eq(1200, $size[0]);
        assert_eq(502, $size[1]);
        assert_eq('image/webp', $size['mime']);
    } finally {
        @unlink($optimizedPath);
        if ($optimizedPath !== $sourcePath) { @unlink($sourcePath); }
    }
});
