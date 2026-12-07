<?php

use App\Services\ArticleImageProcessor;
use CodeIgniter\Test\CIUnitTestCase;

final class ArticleImageProcessorTest extends CIUnitTestCase
{
    public function testConvertsAndResizesJpegToWebp(): void
    {
        $source = imagecreatetruecolor(2400, 1200);
        ob_start();
        imagejpeg($source, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($source);

        $webp = ArticleImageProcessor::toWebp($jpeg);
        $info = getimagesizefromstring($webp);

        $this->assertSame('image/webp', $info['mime']);
        $this->assertSame(1800, $info[0]);
        $this->assertSame(900, $info[1]);
        $this->assertLessThanOrEqual(2 * 1024 * 1024, strlen($webp));
    }

    public function testRejectsInvalidImageAndOversizedInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Format Gambar Header belum sesuai. Pilih file JPG, PNG, atau WebP.');
        ArticleImageProcessor::toWebp('not-an-image');
    }

    public function testRejectsInputOverEightMegabytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Gambar Header terlalu besar. Ukuran maksimum adalah 8 MB.');
        ArticleImageProcessor::toWebp(str_repeat('x', ArticleImageProcessor::MAX_SOURCE_BYTES + 1));
    }
}
