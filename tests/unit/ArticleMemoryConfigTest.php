<?php

use CodeIgniter\Test\CIUnitTestCase;
use Config\Toolbar;

final class ArticleMemoryConfigTest extends CIUnitTestCase
{
    public function testDebugToolbarDoesNotRetainDatabaseBlobQueriesOrViewPayloads(): void
    {
        $toolbar = new Toolbar();

        $this->assertNotContains(CodeIgniter\Debug\Toolbar\Collectors\Database::class, $toolbar->collectors);
        $this->assertNotContains(CodeIgniter\Debug\Toolbar\Collectors\Views::class, $toolbar->collectors);
        $this->assertFalse($toolbar->collectVarData);
    }
}
