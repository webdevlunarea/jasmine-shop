<?php

use App\Models\ArtikelModel;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class ArticlePublicationTimeTest extends CIUnitTestCase
{
    public function testNormalizesBrowserLocalDateTimeAsJakartaWallTime(): void
    {
        $this->assertSame(
            '2026-12-01 09:15:00',
            ArtikelModel::normalizePublicationTime('2026-12-01T09:15')
        );
    }

    public function testRejectsInvalidOrMissingPublicationDateTime(): void
    {
        $this->assertNull(ArtikelModel::normalizePublicationTime('2026-02-30T09:15'));
        $this->assertNull(ArtikelModel::normalizePublicationTime(''));
    }

    public function testNewArticleSlugsRemoveCharactersDisallowedByRouter(): void
    {
        $this->assertSame(
            'jangan-tergiur-modelnya-5-hal-yang-wajib-dicek-sebelum-membeli-furniture',
            ArtikelModel::slugifyTitle('Jangan Tergiur Modelnya! 5 Hal yang Wajib Dicek Sebelum Membeli Furniture')
        );
    }

    public function testScheduledArticlesStayHiddenUntilTheirPublicationTime(): void
    {
        $db = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        try {
            $db->query('CREATE TABLE artikel (id TEXT PRIMARY KEY, id_count INTEGER, path TEXT, waktu TEXT, kategori TEXT)');
            $cutoff = new DateTimeImmutable(ArtikelModel::publicationCutoff(), new DateTimeZone('Asia/Jakarta'));
            $db->table('artikel')->insertBatch([
                ['id' => 'PAST', 'id_count' => 1, 'path' => 'already-live', 'waktu' => $cutoff->modify('-1 minute')->format('Y-m-d H:i:s'), 'kategori' => 'tips'],
                ['id' => 'FUTURE', 'id_count' => 2, 'path' => 'not-yet-live', 'waktu' => $cutoff->modify('+1 hour')->format('Y-m-d H:i:s'), 'kategori' => 'tips'],
            ]);

            $publicModel = new ArtikelModel($db);
            $publicRows = $publicModel->getArtikel(false, true);
            $this->assertSame(['PAST'], array_column($publicRows, 'id'));
            $this->assertNull((new ArtikelModel($db))->getArtikelJudul('not-yet-live', true));
            $this->assertSame('FUTURE', (new ArtikelModel($db))->getArtikelJudul('not-yet-live')['cur']['id']);
            $this->assertCount(1, (new ArtikelModel($db))->getArtikelKategori('tips', true));
        } finally {
            $db->close();
        }
    }
}
