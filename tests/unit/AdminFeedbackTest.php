<?php

use App\Services\AdminFeedback;
use CodeIgniter\Test\CIUnitTestCase;

final class AdminFeedbackTest extends CIUnitTestCase
{
    public function testValidationFeedbackNamesTheFirstProblemFieldInPlainLanguage(): void
    {
        $message = AdminFeedback::firstMissingField(
            ['produk-1-harga' => 'required', 'nama' => 'required'],
            ['produk-1-harga' => 'Harga Produk']
        );

        $this->assertSame('Kolom Harga Produk belum diisi dengan benar. Periksa kolom tersebut lalu simpan kembali.', $message);
    }

    public function testValidationFeedbackHasHelpfulFallbackWhenThereAreNoMappedErrors(): void
    {
        $this->assertNull(AdminFeedback::firstMissingField([], []));
    }
}
