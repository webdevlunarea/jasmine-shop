<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

final class ArticlePostSizeFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $length = (int) $request->getServer('CONTENT_LENGTH');
        $limit = self::iniBytes((string) ini_get('post_max_size'));
        if ($length <= 0 || $limit <= 0 || $length <= $limit) return null;

        $path = '/' . ltrim($request->getUri()->getPath(), '/');
        log_message('warning', 'Artikel ditolak sebelum CSRF: request {length} byte melewati post_max_size {limit} byte.', [
            'length' => $length,
            'limit' => $limit,
        ]);

        return redirect()->to(site_url(ltrim($path, '/')))
            ->with('msg', 'Artikel dan Gambar Header yang dipilih terlalu besar untuk dikirim sekaligus. Kurangi ukuran gambar atau pendekkan Isi Artikel, lalu coba simpan kembali.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0' || $value === '-1') return 0;

        $unit = strtolower(substr($value, -1));
        $factor = match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return (int) ((float) $value * $factor);
    }
}
