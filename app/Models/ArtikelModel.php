<?php

namespace App\Models;

use CodeIgniter\Model;

class ArtikelModel extends Model
{
    public const PUBLIC_ARTICLE_FIELDS = 'id,id_count,judul,path,penulis,waktu,isi,kategori,suka,komen,bagikan,keywords';

    protected $table = 'artikel';
    protected $allowedFields = [
        'id',
        'judul',
        'path',
        'penulis',
        'waktu',
        'isi',
        'kategori',
        'header',
        'suka',
        'komen',
        'bagikan',
        'keywords',
    ];

    public static function publicationCutoff(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
    }

    public static function normalizePublicationTime(string $value): ?string
    {
        $value = trim($value);
        $timezone = new \DateTimeZone('Asia/Jakarta');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $value, $timezone);
        $errors = \DateTimeImmutable::getLastErrors();

        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format('Y-m-d H:i:s');
    }

    public static function slugifyTitle(string $title): string
    {
        $asciiTitle = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($title));
        $source = $asciiTitle === false ? trim($title) : $asciiTitle;
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $source));

        return trim($slug, '-');
    }

    private function onlyPublished(bool $publishedOnly): void
    {
        if ($publishedOnly) {
            $this->where('waktu <=', self::publicationCutoff());
        }
    }

    public function getArtikel($id = false, bool $publishedOnly = false)
    {
        $this->onlyPublished($publishedOnly);
        $this->select(self::PUBLIC_ARTICLE_FIELDS);
        if ($id == false) {
            return $this->orderBy('id', 'asc')->findAll();
        }
        return $this->where(['id' => $id])->first();
    }
    public function getArtikelJudul($judul = false, bool $publishedOnly = false)
    {
        $this->select(self::PUBLIC_ARTICLE_FIELDS);
        if ($judul == false) {
            $this->onlyPublished($publishedOnly);
            return $this->orderBy('id', 'desc')->findAll();
        }
        $this->onlyPublished($publishedOnly);
        $cur = $this->where(['path' => $judul])->first();
        if (!$cur) {
            return null;
        }
        $prevModel = new self($this->db);
        $prevModel->select(self::PUBLIC_ARTICLE_FIELDS);
        $prevModel->onlyPublished($publishedOnly);
        $prev = $prevModel->where('id_count <', $cur['id_count'])->orderBy('id_count', 'desc')->first();
        $nextModel = new self($this->db);
        $nextModel->select(self::PUBLIC_ARTICLE_FIELDS);
        $nextModel->onlyPublished($publishedOnly);
        $next = $nextModel->where('id_count >', $cur['id_count'])->orderBy('id_count', 'asc')->first();
        return [
            'cur' => $cur,
            'prev' => $prev,
            'next' => $next,
        ];
    }
    public function getArtikelKategori($kategori = false, bool $publishedOnly = false)
    {
        $this->select(self::PUBLIC_ARTICLE_FIELDS);
        $this->onlyPublished($publishedOnly);
        if ($kategori == false) {
            return $this->orderBy('id', 'asc')->findAll();
        }
        return $this->like("kategori", $kategori, 'both')->orderBy('id', 'asc')->findAll();
    }
}
