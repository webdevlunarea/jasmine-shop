<?php

use CodeIgniter\Test\CIUnitTestCase;
use Config\App;

final class AppUriCharacterConfigTest extends CIUnitTestCase
{
    public function testPaddedBase64RedirectSegmentAllowsEqualsPadding(): void
    {
        $allowed = (new App())->permittedURIChars;

        $this->assertSame(1, preg_match('/\\A[' . $allowed . ']+\\z/iu', 'Lw=='));
    }

    public function testLegacyArticleSlugWithExclamationIsAccepted(): void
    {
        $allowed = (new App())->permittedURIChars;

        $this->assertSame(
            1,
            preg_match('/\\A[' . $allowed . ']+\\z/iu', 'jangan-tergiur-modelnya!-5-hal-yang-wajib-dicek-sebelum-membeli-furniture')
        );
    }
}
