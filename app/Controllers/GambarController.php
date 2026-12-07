<?php

namespace App\Controllers;

use App\Models\GambarArtikelModel;
use App\Models\ArtikelModel;
use App\Models\BarangModel;
use App\Models\GambarUserModel;
use App\Models\VoucherModel;
use App\Models\PemesananModel;
use App\Models\BannerModel;
use App\Models\GambarBarangModel;


class GambarController extends BaseController
{
    protected $artikelModel;
    protected $gambarArtikelModel;
    protected $barangModel;
    protected $voucherModel;
    protected $gambarUserModel;
    protected $pemesananModel;
    protected $bannerModel;
    protected $gambarBarangModel;
    public function __construct()
    {
        $this->artikelModel = new ArtikelModel();
        $this->gambarArtikelModel = new GambarArtikelModel();
        $this->barangModel = new BarangModel();
        $this->voucherModel = new VoucherModel();
        $this->gambarUserModel = new GambarUserModel();
        $this->pemesananModel = new PemesananModel();
        $this->bannerModel = new BannerModel();
        $this->gambarBarangModel = new GambarBarangModel();
    }

    public function tampilGambarBarang($idBarang)
    {
        $product = $this->barangModel->select('gambar')->where('id', $idBarang)->first();
        return \App\Services\PublicCatalogImage::respond(
            $this->response, $product['gambar'] ?? null, $this->request->getHeaderLine('If-None-Match'),
            method_exists($this->request, 'getGet') ? (string)$this->request->getGet('v') : ''
        );
    }

    /** JPEG social preview for link unfurlers that do not decode WebP/AVIF reliably. */
    public function tampilGambarShare($idBarang)
    {
        $product = $this->barangModel->select('gambar')->where(['id' => $idBarang, 'active' => '1'])->first();
        $bytes = $product['gambar'] ?? null;
        $info = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $width = (int)($info[0] ?? 0);
        $height = (int)($info[1] ?? 0);
        if (!$info || $width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 25000000) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        $canvas = imagecreatetruecolor(1200, 630);
        if ($canvas === false) {
            imagedestroy($source);
            return $this->response->setStatusCode(503)->setHeader('Cache-Control', 'no-store')->setBody('');
        }

        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 250, 249, 246));
        $scale = min(1160 / $width, 590 / $height);
        $targetWidth = max(1, (int)round($width * $scale));
        $targetHeight = max(1, (int)round($height * $scale));
        $targetX = (1200 - $targetWidth) >> 1;
        $targetY = (630 - $targetHeight) >> 1;
        imagecopyresampled($canvas, $source, $targetX, $targetY, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($source);

        ob_start();
        imagejpeg($canvas, null, 84);
        $jpeg = ob_get_clean();
        imagedestroy($canvas);
        if (!is_string($jpeg) || $jpeg === '') return $this->response->setStatusCode(500)->setHeader('Cache-Control', 'no-store')->setBody('');

        $etag = '"' . hash('sha256', $jpeg) . '"';
        if (trim($this->request->getHeaderLine('If-None-Match')) === $etag) {
            return $this->response->setStatusCode(304)->setHeader('ETag', $etag)
                ->setHeader('Cache-Control', 'public, max-age=2592000, immutable')->setBody('');
        }
        return $this->response->setHeader('Content-Type', 'image/jpeg')
            ->setHeader('Content-Length', (string)strlen($jpeg))
            ->setHeader('Cache-Control', 'public, max-age=2592000, immutable')
            ->setHeader('ETag', $etag)
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody($jpeg);
    }

    public function tampilFotoProduk($idBarang, $slot)
    {
        if (!ctype_digit((string)$slot) || (int)$slot < 1 || (int)$slot > 50) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }
        $key = 'gambar'.(int)$slot;
        $row = $this->gambarBarangModel->select($key)->where('id', $idBarang)->first();
        $bytes = $row[$key] ?? null;
        if (!$bytes && (int)$slot === 1) $bytes = $this->barangModel->select('gambar')->where('id', $idBarang)->first()['gambar'] ?? null;
        return \App\Services\PublicCatalogImage::respond(
            $this->response, $bytes, $this->request->getHeaderLine('If-None-Match'),
            method_exists($this->request, 'getGet') ? (string)$this->request->getGet('v') : ''
        );
    }

    // public function tampilGambarVarian($idBarang, $urutan)
    // {
    //     $gambar = $this->gambarBarangModel->getGambar($idBarang);
    //     $gambarSelected = $gambar['gambar' . $urutan];
    //     $this->response->setHeader('Content-Type', 'image/webp');
    //     echo $gambarSelected;
    // }

    public function tampilGambarBarangSlaah($idBarang)
    {
        // Decode URL dari Base64
        // $imageUrl = base64_decode($encodedUrl);
        // $imageUrl = 'https://ilenafurniture.com/viewpic/' . $idBarang;
        // dd($imageUrl);

        // Mendownload gambar dari URL
        // $imageContent = file_get_contents($imageUrl);
        $imageContent = $this->barangModel->getBarangAdmin($idBarang)['gambar'];
        if ($imageContent === false) {
            return $this->response->setStatusCode(404, 'Image not found.');
        }

        // Buat gambar dari string
        $image = imagecreatefromstring($imageContent);
        if ($image === false) {
            return $this->response->setStatusCode(500, 'Invalid image format.');
        }

        // Mendapatkan watermark PNG
        $watermarkPath = base_url('img/WM Black 300.png'); // Pastikan path watermark yang benar
        // dd($watermarkPath);
        // if (!file_exists($watermarkPath)) {
        //     return $this->response->setStatusCode(404, 'Watermark image not found.');
        // }
        $watermarkContent = file_get_contents($watermarkPath);
        if ($watermarkContent === false) {
            return $this->response->setStatusCode(404, 'Watermark image not found.');
        }

        // $watermark = imagecreatefrompng($watermarkPath);
        $watermark = imagecreatefromstring($watermarkContent);
        if ($watermark === false) {
            return $this->response->setStatusCode(500, 'Invalid watermark format.');
        }

        $this->response->setHeader('Content-Type', 'image/webp');
        echo $watermark;

        // Dapatkan ukuran gambar dan watermark
        $imageWidth = imagesx($image);
        $imageHeight = imagesy($image);
        $watermarkWidth = imagesx($watermark);
        $watermarkHeight = imagesy($watermark);

        // Tentukan posisi watermark di pojok kanan bawah
        $xPos = $imageWidth - $watermarkWidth - 10; // Margin 10px dari kanan
        $yPos = $imageHeight - $watermarkHeight - 10; // Margin 10px dari bawah

        // Tambahkan watermark ke gambar
        imagecopy($image, $watermark, $xPos, $yPos, 0, 0, $watermarkWidth, $watermarkHeight);

        // Set header untuk menampilkan gambar dengan tipe konten yang sesuai
        header('Content-Type: image/jpeg');

        // Output gambar
        imagejpeg($image);

        // Bersihkan memori
        imagedestroy($image);
        imagedestroy($watermark);
    }

    public function tampilGambarArtikel($idArtikel, $urutan = false)
    {
        $articleQuery = new ArtikelModel();
        $articleQuery->select($urutan ? 'id,waktu' : 'id,waktu,header');
        if ((string) session('role') !== '1') {
            $articleQuery->where('waktu <=', ArtikelModel::publicationCutoff());
        }
        $artikel = $articleQuery->where(['id' => $idArtikel])->first();
        if (!$artikel) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }

        if ($urutan) {
            $slot = filter_var($urutan, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
            if ($slot === false) {
                return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
            }
            $gambar = $this->gambarArtikelModel->where(['id' => $idArtikel])->first();
            $gambarSelected = $gambar['gambar' . $slot] ?? null;
        } else {
            $gambarSelected = $artikel['header'];
        }
        if (!is_string($gambarSelected) || $gambarSelected === '') {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }
        $imageInfo = @getimagesizefromstring($gambarSelected);
        $mime = is_array($imageInfo) && in_array($imageInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)
            ? $imageInfo['mime']
            : null;
        if ($mime === null) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }
        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'public, max-age=300')
            ->setBody($gambarSelected);
    }
    public function tampilGambarUser($email_user) //emailnya di base64
    {
        $encoded = strtr((string)$email_user, '-_', '+/');
        $email = base64_decode($encoded, true);
        if (!is_string($email) || $email === '') return $this->response->setStatusCode(404);
        $getGambarUser = $this->gambarUserModel->getGambar($email);
        $bytes = $getGambarUser['gambar'] ?? null;
        if (!is_string($bytes) || $bytes === '') return $this->response->setStatusCode(404);
        $image = @getimagesizefromstring($bytes);
        $mime = is_array($image) && in_array($image['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)
            ? $image['mime']
            : 'application/octet-stream';
        $revision = hash('sha256', $bytes);
        $etag = '"' . $revision . '"';
        $requestedRevision = (string)$this->request->getGet('v');
        $isVersioned = preg_match('/^[a-f0-9]{24}$/i', $requestedRevision)
            && hash_equals(substr($revision, 0, 24), strtolower($requestedRevision));
        $cacheControl = $isVersioned ? 'private, max-age=31536000, immutable' : 'private, max-age=300';
        if (trim($this->request->getHeaderLine('If-None-Match')) === $etag) {
            return $this->response->setStatusCode(304)
                ->setHeader('ETag', $etag)
                ->setHeader('Cache-Control', $cacheControl)
                ->setBody('');
        }
        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Cache-Control', $cacheControl)
            ->setHeader('ETag', $etag)
            ->setBody($bytes);
    }
    public function voucherPoster($idVoucher)
    {
        $gambar = $this->voucherModel->select('poster')->where(['id' => $idVoucher])->first();
        $bytes = $gambar['poster'] ?? null;
        $image = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $mime = $image['mime'] ?? '';
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) {
            return $this->response->setStatusCode(404)->setHeader('Cache-Control', 'no-store')->setBody('');
        }
        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Cache-Control', 'public, max-age=300, must-revalidate')
            ->setHeader('ETag', '"' . hash('sha256', $bytes) . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody($bytes);
    }
    public function voucherPosterEmail($idVoucher)
    {
        $gambar = $this->voucherModel->where(['id' => $idVoucher])->first();
        $gambarSelected = $gambar['poster_email'];
        $this->response->setHeader('Content-Type', 'image/webp');
        echo $gambarSelected;
    }
    public function tampilGambarBanner($idBanner)
    {
        $banner = $this->bannerModel->select('gambar')->where('id', $idBanner)->first();
        return \App\Services\PublicCatalogImage::respond(
            $this->response, $banner['gambar'] ?? null, $this->request->getHeaderLine('If-None-Match')
        );
    }
    public function tampilGambarBuktiBayar($idMidtrans)
    {
        $pemesananCur = $this->pemesananModel->getPemesanan($idMidtrans);
        $gambarSelected = $pemesananCur['bukti_bayar'];
        $this->response->setHeader('Content-Type', 'image/webp');
        echo $gambarSelected;
    }
}
