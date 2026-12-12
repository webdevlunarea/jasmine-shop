<?php

namespace App\Models;

use CodeIgniter\Model;

class BarangModel extends Model
{
    protected $table = 'barang';
    protected $allowedFields = [
        'id',
        'nama',
        'path',
        'pencarian',
        'gambar',
        'harga',
        'berat',
        'stok',
        'dimensi',
        'deskripsi',
        'deskripsi_nonhtml',
        'kategori',
        'subkategori',
        'diskon',
        'varian',
        'jml_varian',
        'shopee',
        'tokped',
        'tiktok',
        'youtube',
        'tracking_pop',
        'active',
        'kaca',
        'terjual',
        'terjual_custom'
    ];

    public function getBarang($id = false)
    {
        if ($id == false) {
            return $this->where(['active' => '1'])->orderBy('nama', 'asc')->findAll();
        }
        return $this->where(['id' => $id, 'active' => '1'])->first();
    }

    /** Fetch active cart/wishlist products in one query, keyed by their IDs. */
    public function getBarangByIds(array $ids, array $columns): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn($id): string => is_scalar($id) ? trim((string)$id) : '',
            $ids
        ), static fn(string $id): bool => $id !== '')));

        if ($ids === []) return [];

        $columns = array_values(array_intersect($columns, $this->allowedFields));
        if (!in_array('id', $columns, true)) array_unshift($columns, 'id');
        $products = [];
        foreach (array_chunk($ids, 500) as $idChunk) {
            $rows = $this->builder()->select($columns)->where('active', '1')->whereIn('id', $idChunk)->get()->getResultArray();
            foreach ($rows as $row) $products[(string)$row['id']] = $row;
        }
        return $products;
    }

    public function getBarangAdmin($id = false)
    {
        if ($id == false) {
            return $this->orderBy('nama', 'asc')->findAll();
        }
        return $this->where(['id' => $id])->first();
    }
    public function getBarangNama($nama = false)
    {
        if ($nama == false) {
            return $this->orderBy('nama', 'asc')->findAll();
        }
        return $this->where(['path' => $nama])->first();
    }
    public function getBarangLimit()
    {
        return $this->select('id,nama,path,harga,stok,diskon,varian,terjual,terjual_custom')
            ->where(['active' => '1'])->orderBy('nama', 'asc')->findAll(10, 0);
    }
    public function getBarangBaru()
    {
        // Product aliases/duplicate rows may share one public URL. Keep only the
        // newest active row for each path so homepage sections don't repeat it.
        return $this->select('id,nama,path,harga,stok,diskon,varian,terjual,terjual_custom')
            ->where(['active' => '1'])
            ->where("barang.id = (SELECT MAX(terbaru.id) FROM barang AS terbaru WHERE terbaru.path = barang.path AND terbaru.active = '1')", null, false)
            ->orderBy('id', 'desc')
            ->findAll(10, 0);
    }
    public function getBarangPopuler()
    {
        return $this->select('id,nama,path,harga,stok,diskon,varian,terjual,terjual_custom,tracking_pop')
            ->where(['active' => '1'])->orderBy('tracking_pop', 'desc')->findAll(10, 0);
    }
    public function getBarangFlashSale(int $limit = 12, array $productIds = [], bool $manual = false, array $productDiscounts = [], array $productMinimumPrices = [])
    {
        $limit = min(24, max(4, $limit));
        $productIds = array_values(array_unique(array_filter(array_map('trim', $productIds))));

        if ($manual) {
            if (empty($productIds)) {
                return [];
            }

            $limit = min(24, count($productIds));
            $rows = $this->select('id,nama,path,harga,stok,diskon,varian,terjual,terjual_custom')
                ->where(['active' => '1'])
                ->whereIn('id', $productIds)
                ->findAll($limit, 0);

            $positions = array_flip($productIds);
            usort($rows, static function ($a, $b) use ($positions) {
                return ($positions[$a['id']] ?? 9999) <=> ($positions[$b['id']] ?? 9999);
            });

            foreach ($rows as &$row) {
                $requestedDiscount = min(99, max(1, (int)($productDiscounts[(string)$row['id']] ?? $row['diskon'] ?? 0)));
                $price = max(0, (int)($row['harga'] ?? 0));
                $minimumPrice = max(0, (int)($productMinimumPrices[(string)$row['id']] ?? 0));
                $pricing = \App\Services\FlashSalePricing::calculate($price, $requestedDiscount, $minimumPrice, (int)($row['diskon'] ?? 0));
                $row['diskon_flash_sale'] = $requestedDiscount;
                $row['harga_flash_sale'] = $pricing['sale_price'];
                $row['harga_minimum_flash_sale'] = $pricing['minimum_price'];
                $row['diskon'] = $pricing['discount_percent'];
            }
            unset($row);
            $rows = array_values(array_filter($rows, static fn($row) => (int)($row['diskon'] ?? 0) > 0));

            return $rows;
        }

        return $this->select('id,nama,path,harga,stok,diskon,varian,terjual,terjual_custom,tracking_pop')
            ->where(['active' => '1'])
            ->where('diskon >', 0)
            ->orderBy('diskon', 'desc')
            ->orderBy('tracking_pop', 'desc')
            ->findAll($limit, 0);
    }
    public function getBarangFlashSaleCandidates(int $limit = 200)
    {
        return $this->select('id,nama,harga,stok,diskon')
            ->where(['active' => '1'])
            ->orderBy('diskon', 'desc')
            ->orderBy('nama', 'asc')
            ->findAll($limit, 0);
    }
    public function getBarangPage($page)
    {
        // $hitungPag = floor($page / 20);
        $hitungPag = 20 * ($page - 1);
        if ($page > 1) {
            return $this->where(['active' => '1'])->orderBy('nama', 'asc')->findAll(20, $hitungPag);
        } else {
            return $this->where(['active' => '1'])->orderBy('nama', 'asc')->findAll(20, 0);
        }
    }
    public function getBarangPageAdmin($page)
    {
        return $this->orderBy('nama', 'asc')->findAll(20, max(0, ((int)$page - 1) * 20));
    }

    public function getBarangPageAdminSearch(int $page, ?string $search = null): array
    {
        $builder = $this->builder();
        if ($search !== null && trim($search) !== '') {
            $builder->like('nama', str_replace('-', ' ', trim($search)), 'both');
        }
        return $builder->orderBy('nama', 'asc')->get(20, max(0, ($page - 1) * 20))->getResultArray();
    }

    public function countBarangAdmin(?string $search = null): int
    {
        $builder = $this->builder();
        if ($search !== null && trim($search) !== '') {
            $builder->like('nama', str_replace('-', ' ', trim($search)), 'both');
        }
        return (int)$builder->countAllResults();
    }

    public function getBarangAdminExport(): array
    {
        return $this->builder()
            ->select('id, nama, deskripsi_nonhtml, stok, path, harga, varian')
            ->orderBy('nama', 'asc')
            ->get()->getResultArray();
    }
}
