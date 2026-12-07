<?php

namespace App\Services;

final class ArticleImageProcessor
{
    public const MAX_SOURCE_BYTES = 8 * 1024 * 1024;
    private const MAX_PIXELS = 20_000_000;
    private const MAX_WIDTH = 1800;
    private const MAX_HEIGHT = 1200;
    private const MAX_WEBP_BYTES = 2 * 1024 * 1024;

    public static function toWebp(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
            throw new \InvalidArgumentException('Gambar Header terlalu besar. Ukuran maksimum adalah 8 MB.');
        }

        $info = @getimagesizefromstring($bytes);
        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (!is_array($info) || !in_array($info['mime'] ?? '', $allowed, true)) {
            throw new \InvalidArgumentException('Format Gambar Header belum sesuai. Pilih file JPG, PNG, atau WebP.');
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw new \InvalidArgumentException('Ukuran gambar terlalu besar untuk diproses. Pilih gambar dengan resolusi lebih kecil.');
        }
        if (!function_exists('imagewebp')) {
            throw new \RuntimeException('Konversi WebP tidak tersedia pada server.');
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \InvalidArgumentException('File Gambar Header rusak atau tidak dapat dibaca. Pilih gambar lain.');
        }

        $scale = min(1, self::MAX_WIDTH / $width, self::MAX_HEIGHT / $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($target === false) {
            imagedestroy($source);
            throw new \RuntimeException('Memori gambar tidak mencukupi untuk memproses file.');
        }

        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        $webp = false;
        foreach ([82, 72, 62, 52] as $quality) {
            ob_start();
            $encoded = imagewebp($target, null, $quality);
            $candidate = ob_get_clean();
            if ($encoded && is_string($candidate) && $candidate !== '') {
                $webp = $candidate;
                if (strlen($webp) <= self::MAX_WEBP_BYTES) break;
            }
        }

        imagedestroy($source);
        imagedestroy($target);

        if (!is_string($webp) || $webp === '' || strlen($webp) > self::MAX_WEBP_BYTES) {
            throw new \RuntimeException('Gambar Header belum dapat diperkecil sesuai batas ukuran.');
        }

        return $webp;
    }
}
