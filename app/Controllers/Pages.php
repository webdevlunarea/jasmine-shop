<?php

namespace App\Controllers;

use App\Models\BarangModel;
use App\Models\GambarBarangModel;
use App\Models\GambarUserModel;
use App\Models\KabupatenModel;
use App\Models\KecamatanModel;
use App\Models\KelurahanModel;
use App\Models\PembeliModel;
use App\Models\PemesananModel;
use App\Models\ProvinsiModel;
use App\Models\UserModel;
use App\Models\FormModel;
use App\Models\ArtikelModel;
use App\Models\GambarArtikelModel;
use App\Models\SubmitEmailModel;
use App\Models\VoucherModel;
use App\Models\InvoiceModel;
use App\Models\PreorderBarangModel;
use App\Models\PointHistoryModel;
use App\Models\VoucherClaimedModel;
use App\Models\VoucherRedeemModel;
use App\Models\StokModel;
use App\Models\KonstantaModel;
use App\Models\RatingModel;
use App\Models\BannerModel;
use App\Models\TrackingModel;
use App\Libraries\TrafficExcelExporter;
use App\Models\ReturPengajuanModel;
use App\Models\OrderShipmentModel;
use App\Models\ShippingInternalCoverageModel;
use App\Models\ShippingMethodModel;
use App\Models\ShippingQuoteModel;
use App\Services\Shipping\ShippingService;
use App\Services\ArticleImageProcessor;
use App\Services\Payments\PaymentSafety;
use DOMDocument;
use Exception;
use WebSocket\Client;

class Pages extends BaseController
{
    use FacebookLoginTrait;
    protected $barangModel;
    protected $gambarBarangModel;
    protected $gambarUserModel;
    protected $userModel;
    protected $pembeliModel;
    protected $pemesananModel;
    protected $formModel;
    protected $artikelModel;
    protected $gambarArtikelModel;
    protected $submitEmailModel;
    protected $voucherModel;
    protected $invoiceModel;
    protected $preorderBarangModel;
    protected $pointHistoryModel;
    protected $voucherClaimedModel;
    protected $voucherRedeemModel;
    protected $stokModel;
    protected $konstantaModel;
    protected $ratingModel;
    protected $bannerModel;
    protected $trackingModel;
    protected $returPengajuanModel;
    protected $shippingMethodModel;
    protected $shippingInternalCoverageModel;
    protected $shippingQuoteModel;
    protected $orderShipmentModel;

    /** Resolve current manual promo prices from server-side settings, never from form/session prices. */
    private function manualFlashSaleProductsById(): array
    {
        $settings = $this->konstantaModel->getFlashSaleSettings();
        if (empty($settings['enabled']) || ($settings['mode'] ?? '') !== 'manual' || empty($settings['product_ids'])) return [];
        $rows = $this->barangModel->getBarangFlashSale(
            (int)$settings['limit'],
            (array)$settings['product_ids'],
            true,
            (array)($settings['product_discounts'] ?? []),
            (array)($settings['product_minimum_prices'] ?? [])
        );
        $indexed = [];
        foreach ($rows as $row) $indexed[(string)$row['id']] = $row;
        return $indexed;
    }

    protected $emailUjiCoba;

    // ngambil data dari model provinsi,kabupaten, kecamatan, kelurahan
    protected $provinsiModel;
    protected $kabupatenModel;
    protected $kecamatanModel;
    protected $kelurahanModel;
    public function __construct()
    {
        $this->emailUjiCoba = PaymentSafety::testAccountEmails();
        $this->barangModel = new BarangModel();
        $this->gambarBarangModel = new GambarBarangModel();
        $this->gambarUserModel = new GambarUserModel();
        $this->userModel = new UserModel();
        $this->pembeliModel = new PembeliModel();
        $this->pemesananModel = new PemesananModel();
        $this->formModel = new FormModel();
        $this->artikelModel = new ArtikelModel();
        $this->gambarArtikelModel = new GambarArtikelModel();
        $this->submitEmailModel = new SubmitEmailModel();
        $this->voucherModel = new VoucherModel();
        $this->invoiceModel = new InvoiceModel();
        $this->preorderBarangModel = new PreorderBarangModel();
        $this->pointHistoryModel = new PointHistoryModel();
        $this->voucherClaimedModel = new VoucherClaimedModel();
        $this->voucherRedeemModel = new VoucherRedeemModel();
        $this->stokModel = new StokModel();
        $this->konstantaModel = new KonstantaModel();
        $this->ratingModel = new RatingModel();
        $this->bannerModel = new BannerModel();
        $this->trackingModel = new TrackingModel();
        $this->returPengajuanModel = new ReturPengajuanModel();
        $this->shippingMethodModel = new ShippingMethodModel();
        $this->shippingInternalCoverageModel = new ShippingInternalCoverageModel();
        $this->shippingQuoteModel = new ShippingQuoteModel();
        $this->orderShipmentModel = new OrderShipmentModel();

        // ngambil data dari model provinsi,kabupaten, kecamatan, kelurahan
        $this->provinsiModel = new ProvinsiModel();
        $this->kabupatenModel = new KabupatenModel();
        $this->kecamatanModel = new KecamatanModel();
        $this->kelurahanModel = new KelurahanModel();
    }

    protected function normalizeLunaPointBatches($points): array
    {
        if (is_string($points)) {
            $decoded = json_decode($points, true);
            $points = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($points)) return [];

        $normalized = [];
        foreach ($points as $point) {
            if (!is_array($point)) continue;
            $nominal = max(0, (int)($point['nominal'] ?? 0));
            if ($nominal <= 0) continue;

            $expiredAt = $point['kadaluarsa'] ?? null;
            if (empty($expiredAt) || strtotime((string)$expiredAt) === false) {
                $expiredAt = date('Y-m-d', strtotime('+1 year', strtotime(date('Y-m-d', strtotime('+7 Hours')))));
            }

            $normalized[] = [
                'kadaluarsa' => date('Y-m-d', strtotime((string)$expiredAt)),
                'nominal' => $nominal,
                'active' => !empty($point['active']),
            ];
        }

        usort($normalized, static function ($a, $b) {
            return strcmp($a['kadaluarsa'], $b['kadaluarsa']);
        });

        return array_values($normalized);
    }

    protected function syncLunaPointExpiry(?string $email, $points = null, bool $write = true): array
    {
        if ($points === null) {
            $points = session()->get('poin') ?: [];
            if ((!$points || !is_array($points)) && $email && $email !== 'tamu') {
                $pembeli = $this->pembeliModel->getPembeli($email);
                $points = $pembeli ? ($pembeli['poin'] ?? '[]') : [];
            }
        }

        $points = $this->normalizeLunaPointBatches($points);
        $today = strtotime(date('Y-m-d', strtotime('+7 Hours')));
        $todayYmd = date('Y-m-d', $today);
        $activePoints = [];
        $expiredPoints = [];
        $activeBalance = 0;
        $nextExpiry = null;

        foreach ($points as $point) {
            $expires = strtotime($point['kadaluarsa']);
            if (!empty($point['active']) && $expires !== false && $today <= $expires) {
                $activeBalance += (int)$point['nominal'];
                $activePoints[] = $point;
                if ($nextExpiry === null || strtotime($point['kadaluarsa']) < strtotime($nextExpiry)) {
                    $nextExpiry = $point['kadaluarsa'];
                }
                continue;
            }

            if (!empty($point['active']) && $expires !== false && $today > $expires) {
                $expiredPoints[] = $point;
                if ($email && $email !== 'tamu') {
                    $this->pointHistoryModel->insert([
                        'id' => (string)strtotime('+7 Hours') . rand(100, 999),
                        'label' => 'Poin kedaluwarsa',
                        'nominal' => ((int)$point['nominal']) * -1,
                        'keterangan' => 'Masa berlaku poin telah berakhir',
                        'tanggal' => $point['kadaluarsa'],
                        'email_user' => $email,
                    ]);
                }
            }
        }

        if ($write && count($expiredPoints) > 0 && $email && $email !== 'tamu') {
            $this->pembeliModel->where(['email_user' => $email])->set(['poin' => json_encode($activePoints)])->update();
            session()->set('poin', $activePoints);
        }

        return [
            'points' => $activePoints,
            'expired' => $expiredPoints,
            'active_balance' => $activeBalance,
            'next_expiry' => $nextExpiry,
            'today' => $todayYmd,
        ];
    }

    protected function lunaTierMeta($tierLabel): array
    {
        $tiers = [
            'bronze' => ['label' => 'Bronze', 'min' => 0, 'next' => 10000000, 'color' => '#9a5a2f'],
            'silver' => ['label' => 'Silver', 'min' => 10000000, 'next' => 50000000, 'color' => '#8a94a6'],
            'gold' => ['label' => 'Gold', 'min' => 50000000, 'next' => 100000000, 'color' => '#d6a800'],
            'platinum' => ['label' => 'Platinum', 'min' => 100000000, 'next' => null, 'color' => '#2f80ed'],
        ];

        $key = strtolower((string)$tierLabel);
        return $tiers[$key] ?? $tiers['bronze'];
    }

    public function generateRandomCode()
    {
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $characters[rand(0, strlen($characters) - 1)];
            if (($i + 1) % 4 == 0 && $i != 11) {
                $code .= '-';
            }
        }
        return $code;
    }

    protected function normalizeProductDimensions($dimensionText): array
    {
        preg_match_all('/\d+(?:[,.]\d+)?/', (string)$dimensionText, $matches);
        $values = array_map(
            static fn($value) => (float)str_replace(',', '.', $value),
            $matches[0] ?? []
        );
        $values = array_values(array_filter($values, static fn($value) => $value > 0));

        return [
            'length' => $values[0] ?? 1.0,
            'width' => $values[1] ?? 1.0,
            'height' => $values[2] ?? 1.0,
            'values' => $values,
            'is_complete' => count($values) >= 3,
            'raw' => (string)$dimensionText,
        ];
    }

    protected function applyThemeWarnaToEmailHtml($html)
    {
        $theme = $this->konstantaModel->getThemeWarna();
        $primary = $theme['primary'] ?? KonstantaModel::defaultThemeWarna()['primary'];
        $soft = $theme['soft'] ?? KonstantaModel::defaultThemeWarna()['soft'];

        return str_ireplace(
            [
                '{{THEME_PRIMARY}}',
                '{{THEME_SOFT}}',
                '#' . '2dc26b',
                '#' . '1db954',
                '#' . 'e0ffeb',
                '#' . 'ebfff2',
            ],
            [
                $primary,
                $soft,
                $primary,
                $primary,
                $soft,
                $soft,
            ],
            $html
        );
    }

    protected function broadcastOrderUpdate($id_order = '')
    {
        $ws_url = env('WS_URL', '');
        if (!$ws_url || $ws_url === 'DefaultValue') {
            return;
        }

        try {
            $client = new Client($ws_url, ['timeout' => 1]);
            $client->send(json_encode([
                'jenis' => 'order',
                'id_order' => $id_order
            ]));
            $client->close();
        } catch (\Throwable $e) {
            log_message('warning', 'WebSocket order broadcast failed: {message}', ['message' => $e->getMessage()]);
        }
    }
    public function kirimPesanEmail($email_cus, $subject, $isi)
    {
        $email = \Config\Services::email();
        $emailConfig = config('Email');
        $fromEmail = $emailConfig->fromEmail ?: $emailConfig->SMTPUser;

        if (!filter_var($email_cus, FILTER_VALIDATE_EMAIL)) {
            log_message('warning', 'Email tidak valid: {email}', ['email' => $email_cus]);
            return false;
        }

        $email->clear(true);
        $email->setFrom($fromEmail, $emailConfig->fromName ?: 'Lunarea Furniture');
        $email->setReplyTo($fromEmail, 'Customer Care Lunarea Furniture');
        $email->setTo($email_cus);
        $email->setSubject($subject);
        $email->setMailType('html');
        $template = view('emails/layout', [
            'title' => $subject,
            // Avoid exposing OTPs or personal/order details in notification previews.
            'preheader' => $subject,
            'bodyHtml' => '<div style="color:#3f3b34;font-size:15px;line-height:1.75">' . $isi . '</div>',
        ], ['saveData' => false]);
        $email->setMessage($template);
        $email->setAltMessage(trim(preg_replace('/\s+/', ' ', strip_tags($isi))) . "\n\nLunarea furniture, always your choice, always your furniture.\nhttps://lunareafurniture.com");

        if (!$email->send(false)) {
            log_message('error', 'Gagal mengirim email ke {email}. Debug: {debug}', [
                'email' => $email_cus,
                'debug' => $email->printDebugger(['headers'])
            ]);
            return false;
        }

        return true;
    }

    private function kirimEmailStatusPembayaran(array $order, string $status)
    {
        $emailCus = (string)($order['email_cus'] ?? '');
        if (!filter_var($emailCus, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $orderId = (string)($order['id_midtrans'] ?? '');
        $nama = (string)($order['nama_pen'] ?? 'Customer');
        $subjectStatus = $status === 'Proses' ? 'Pembayaran Berhasil' : 'Status Pembayaran ' . $status;

        if ($status === 'Proses') {
            return $this->kirimEmailInvoiceLunasOnce($order);
        }

        if ($status === 'Proses') {
            $pesan = 'Pembayaran kamu sudah berhasil kami terima. Pesanan akan segera kami proses.';
        } elseif ($status === 'Menunggu Pembayaran') {
            $pesan = 'Pesanan kamu sudah dibuat dan sedang menunggu pembayaran.';
        } elseif (in_array($status, ['Kadaluarsa', 'Ditolak', 'Gagal', 'Dibatalkan'], true)) {
            $pesan = 'Pembayaran pesanan kamu berstatus ' . strtolower($status) . '. Silakan cek halaman pesanan untuk detailnya.';
        } else {
            $pesan = 'Status pembayaran pesanan kamu telah berubah menjadi ' . $status . '.';
        }

        return $this->kirimPesanEmail($emailCus, 'Lunarea Store - ' . $subjectStatus . ' #' . $orderId, '
            <div style="font-family:Arial,sans-serif;color:#222;line-height:1.6">
                <h2>Halo ' . esc($nama) . ',</h2>
                <p>' . esc($pesan) . '</p>
                <p><b>Kode Pesanan:</b> ' . esc($orderId) . '</p>
                <p><b>Status:</b> ' . esc($status) . '</p>
                <p><a href="https://lunareafurniture.com/order/' . rawurlencode($orderId) . '">Lihat detail pesanan</a></p>
                <p>Terima kasih sudah berbelanja di Lunarea Furniture.</p>
            </div>
        ');
    }

    private function rupiah($nominal): string
    {
        return 'Rp ' . number_format((float)$nominal, 0, ',', '.');
    }

    private function parseOrderJson($json, $fallback = []): array
    {
        $decoded = json_decode((string)$json, true);
        return is_array($decoded) ? $decoded : $fallback;
    }

    private function buildEmailInvoiceLunas(array $order, array $dataMid): string
    {
        $orderId = (string)($order['id_midtrans'] ?? '');
        $nama = (string)($order['nama_pen'] ?? 'Customer');
        $email = (string)($order['email_cus'] ?? '');
        $hp = (string)($order['hp_pen'] ?? '');
        $alamat = (string)($order['alamat_pen'] ?? '');
        $items = $this->parseOrderJson($order['items'] ?? '[]');
        $paymentType = strtoupper(str_replace('_', ' ', (string)($dataMid['payment_type'] ?? '-')));
        $transactionTime = (string)($dataMid['settlement_time'] ?? $dataMid['transaction_time'] ?? date('Y-m-d H:i:s'));
        $tanggalInvoice = date('d M Y H:i', strtotime($transactionTime)) . ' WIB';
        $invoiceNo = date('dmY', strtotime($transactionTime)) . '/CBM/' . explode('-', $orderId)[0];

        $subtotal = 0;
        $itemRows = '';
        foreach ($items as $item) {
            $name = (string)($item['name'] ?? 'Produk');
            $qty = (int)($item['quantity'] ?? 1);
            $price = (float)($item['value'] ?? $item['price'] ?? 0);
            $lineTotal = $price * max(1, $qty);
            $subtotal += $lineTotal;
            $itemRows .= '
                <tr>
                    <td style="padding:12px;border-bottom:1px solid #e5e7eb;color:#111827;">' . esc($name) . '</td>
                    <td style="padding:12px;border-bottom:1px solid #e5e7eb;text-align:center;color:#111827;">' . esc((string)$qty) . '</td>
                    <td style="padding:12px;border-bottom:1px solid #e5e7eb;text-align:right;color:#111827;">' . esc($this->rupiah($price)) . '</td>
                    <td style="padding:12px;border-bottom:1px solid #e5e7eb;text-align:right;color:#111827;font-weight:600;">' . esc($this->rupiah($lineTotal)) . '</td>
                </tr>';
        }

        $gross = (float)($dataMid['gross_amount'] ?? $subtotal);
        $biayaAdmin = 5000;
        $selisih = $gross - $subtotal - $biayaAdmin;
        $diskon = $selisih < 0 ? abs($selisih) : 0;
        $ongkir = $selisih > 0 ? $selisih : 0;

        $rowsTambahan = '';
        if ($ongkir > 0) {
            $rowsTambahan .= '<tr><td style="padding:6px 0;color:#4b5563;">Ongkir / biaya layanan</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc($this->rupiah($ongkir)) . '</td></tr>';
        }
        if ($diskon > 0) {
            $rowsTambahan .= '<tr><td style="padding:6px 0;color:#4b5563;">Diskon / voucher / poin</td><td style="padding:6px 0;text-align:right;color:#16a34a;">- ' . esc($this->rupiah($diskon)) . '</td></tr>';
        }

        return '
        <div style="font-family:Arial,sans-serif;background:#f6f7f4;padding:24px;color:#111827;">
            <div style="max-width:760px;margin:0 auto;background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #e5e7eb;">
                <div style="background:#24382f;padding:24px;color:#ffffff;">
                    <div style="font-size:22px;font-weight:800;letter-spacing:.3px;">Lunarea Furniture</div>
                    <div style="margin-top:8px;color:#dbe7df;">Invoice Pembayaran</div>
                </div>
                <div style="padding:24px;">
                    <div style="display:inline-block;background:#dcfce7;color:#166534;font-weight:800;padding:8px 14px;border-radius:999px;margin-bottom:16px;">LUNAS</div>
                    <h2 style="margin:0 0 8px;font-size:24px;color:#111827;">Terima kasih, ' . esc($nama) . '</h2>
                    <p style="margin:0 0 20px;color:#4b5563;line-height:1.6;">Pembayaran pesanan kamu sudah berhasil kami terima. Berikut invoice resmi dari Lunarea Furniture.</p>

                    <table style="width:100%;border-collapse:collapse;margin:18px 0;background:#f9fafb;border-radius:12px;overflow:hidden;">
                        <tr><td style="padding:14px;color:#6b7280;">No. Invoice</td><td style="padding:14px;text-align:right;font-weight:700;color:#111827;">' . esc($invoiceNo) . '</td></tr>
                        <tr><td style="padding:14px;color:#6b7280;">Kode Pesanan</td><td style="padding:14px;text-align:right;font-weight:700;color:#111827;">' . esc($orderId) . '</td></tr>
                        <tr><td style="padding:14px;color:#6b7280;">Tanggal Pembayaran</td><td style="padding:14px;text-align:right;color:#111827;">' . esc($tanggalInvoice) . '</td></tr>
                        <tr><td style="padding:14px;color:#6b7280;">Metode Pembayaran</td><td style="padding:14px;text-align:right;color:#111827;">' . esc($paymentType) . '</td></tr>
                    </table>

                    <div style="margin:22px 0;">
                        <h3 style="font-size:16px;margin:0 0 10px;color:#111827;">Penerima</h3>
                        <div style="line-height:1.7;color:#374151;">
                            <b>' . esc($nama) . '</b><br>
                            ' . esc($email) . ($hp ? ' · ' . esc($hp) : '') . '<br>
                            ' . nl2br(esc($alamat)) . '
                        </div>
                    </div>

                    <table style="width:100%;border-collapse:collapse;margin-top:18px;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
                        <thead>
                            <tr style="background:#f3f4f6;">
                                <th style="padding:12px;text-align:left;color:#374151;">Produk</th>
                                <th style="padding:12px;text-align:center;color:#374151;">Qty</th>
                                <th style="padding:12px;text-align:right;color:#374151;">Harga</th>
                                <th style="padding:12px;text-align:right;color:#374151;">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>' . $itemRows . '</tbody>
                    </table>

                    <table style="width:100%;margin-top:18px;border-collapse:collapse;">
                        <tr><td style="padding:6px 0;color:#4b5563;">Subtotal Produk</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc($this->rupiah($subtotal)) . '</td></tr>
                        <tr><td style="padding:6px 0;color:#4b5563;">Biaya Admin</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc($this->rupiah($biayaAdmin)) . '</td></tr>
                        ' . $rowsTambahan . '
                        <tr>
                            <td style="padding:14px 0 4px;border-top:2px solid #111827;font-size:18px;font-weight:800;color:#111827;">Total Lunas</td>
                            <td style="padding:14px 0 4px;border-top:2px solid #111827;text-align:right;font-size:18px;font-weight:800;color:#111827;">' . esc($this->rupiah($gross)) . '</td>
                        </tr>
                    </table>

                    <div style="margin-top:24px;text-align:center;">
                        <a href="https://lunareafurniture.com/order/' . rawurlencode($orderId) . '" style="display:inline-block;background:#24382f;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:700;">Lihat Detail Pesanan</a>
                    </div>
                    <p style="margin-top:22px;color:#6b7280;font-size:13px;line-height:1.6;">Invoice ini dikirim otomatis setelah pembayaran berhasil. Simpan email ini sebagai bukti pembayaran resmi.</p>
                </div>
            </div>
        </div>';
    }

    private function kirimEmailInvoiceLunasOnce(array $order): bool
    {
        $orderId = (string)($order['id_midtrans'] ?? '');
        if ($orderId === '') return false;

        $latestOrder = $this->pemesananModel->getPemesanan($orderId) ?: $order;
        $emailCus = (string)($latestOrder['email_cus'] ?? '');
        if (!filter_var($emailCus, FILTER_VALIDATE_EMAIL)) return false;

        $dataMid = $this->parseOrderJson($latestOrder['data_mid'] ?? '{}');
        if (!empty($dataMid['paid_invoice_sent_at'])) return true;

        $sent = $this->kirimPesanEmail(
            $emailCus,
            'Invoice Lunas Lunarea Furniture #' . $orderId,
            $this->buildEmailInvoiceLunas($latestOrder, $dataMid)
        );

        if ($sent) {
            $dataMid['paid_invoice_sent_at'] = date('Y-m-d H:i:s', strtotime('+7 Hours'));
            $this->pemesananModel->where('id_midtrans', $orderId)->set([
                'data_mid' => json_encode($dataMid),
            ])->update();
        }

        return $sent;
    }

    private function kirimEmailAdminStatusPembayaran(array $order, string $status)
    {
        $adminEmail = (string)env('ORDER_ADMIN_EMAIL', 'info@lunareafurniture.com');
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $orderId = (string)($order['id_midtrans'] ?? '');
        $nama = (string)($order['nama_pen'] ?? '-');
        $emailCus = (string)($order['email_cus'] ?? '-');
        $total = number_format((float)($order['total'] ?? 0), 0, ',', '.');

        return $this->kirimPesanEmail($adminEmail, 'Admin Lunarea - Update Pembayaran #' . $orderId, '
            <div style="font-family:Arial,sans-serif;color:#222;line-height:1.6">
                <h2>Update pembayaran masuk</h2>
                <p>Midtrans mengirim perubahan status pembayaran untuk pesanan berikut:</p>
                <p><b>Kode Pesanan:</b> ' . esc($orderId) . '</p>
                <p><b>Status:</b> ' . esc($status) . '</p>
                <p><b>Customer:</b> ' . esc($nama) . '</p>
                <p><b>Email Customer:</b> ' . esc($emailCus) . '</p>
                <p><b>Total:</b> Rp ' . esc($total) . '</p>
                <p><a href="https://lunareafurniture.com/order/' . rawurlencode($orderId) . '">Buka detail pesanan</a></p>
            </div>
        ');
    }

    private function isSandboxOrder(array $order): bool
    {
        return PaymentSafety::environment($order, $this->emailUjiCoba, 'email_cus') === 'sandbox';
    }

    private function paymentServerKey(bool $sandbox): string
    {
        return $sandbox ? (string)env('MIDTRANS_SANDBOX_KEY', 'SB-Mid-server-3M67g25LgovNPlwdS4WfiMsh') : (string)env('MIDTRANS_PRODUCTION_KEY', '');
    }

    private function syncOrderToLunaSistem(array $order): bool
    {
        try { return $this->performLunaOrderSync($order)['success']; }
        catch (\Throwable $error) {
            log_message('error', 'Sinkron order {order} ke MyLuna gagal menyiapkan snapshot.', ['order'=>(string)($order['id_midtrans'] ?? '')]);
            return false;
        }
    }

    protected function performLunaOrderSync(array $order): array
    {
        $customer = $this->userModel->getUser((string)($order['email_cus'] ?? ''));
        $shipment = $this->invoiceShipment((string)$order['id_midtrans']);
        $order['_shipping_method_code'] = $shipment['shipping_method_code'] ?? 'legacy';
        $order['_shipping_snapshot'] = $shipment;
        $payload = \App\Services\Integrations\LunaOrderSync::payload($order, $this->emailUjiCoba,
            (string)($customer['auth_provider'] ?? 'email'), $this->shippingPricingForLuna($shipment));
        $result = (new \App\Services\Integrations\LunaOrderSync())->send($payload);
        if (!empty($result['success']) && is_array($result['fulfillment'] ?? null)) {
            (new \App\Services\Integrations\LunaFulfillment())->record((string)$order['id_midtrans'], $result['fulfillment'], $this->emailUjiCoba);
        }
        return $result;
    }

    public function syncPaidOrderToLuna($id_midtrans)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        try {
            if ($this->request->getPost('review_confirmed') !== '1') throw new \DomainException('Konfirmasikan pemeriksaan rincian pesanan sebelum meneruskan ke MyLuna.');
            $order = $this->pemesananModel->getPemesanan((string)$id_midtrans);
            if (!$order) throw new \DomainException('Pesanan tidak ditemukan.');
        if (!PaymentSafety::isExplicitProductionOrder($order)) throw new \DomainException('Hanya pesanan produksi bertanda yang dapat dikirim ke MyLuna.');
            if (($order['status'] ?? '') !== 'Proses') throw new \DomainException('Sinkron pesanan hanya tersedia untuk status Proses.');
            $result = $this->performLunaOrderSync($order);
            log_message('info', 'Admin {admin} meminta sinkron order {order}; hasil {result}.', [
                'admin'=>(string)session('email'), 'order'=>(string)$id_midtrans, 'result'=>$result['success'] ? 'diterima' : 'belum terkonfirmasi']);
            $message = $result['message'];
        } catch (\DomainException $error) {
            $message = $error->getMessage();
        } catch (\Throwable $error) {
            log_message('error', 'Admin order sync failed for {order}.', ['order'=>(string)$id_midtrans]);
            $message = 'Sinkronisasi belum terkonfirmasi. Periksa pesanan dan log integrasi; jangan mengubah status pembayaran.';
        }
        return redirect()->to('/listcustomer')->withCookies()->with('msg', $message);
    }

    private function syncReturnToLunaSistem(array $order, array $items, string $reason, string $solution, array $evidencePhotos): array
    {
        $url = (string)env('LUNA_SYSTEM_WEB_RETURN_URL', '');
        if ($url === '') {
            $orderUrl = (string)env('LUNA_SYSTEM_WEB_ORDER_URL', '');
            $url = $orderUrl ? str_replace('/lunarea-web-order', '/lunarea-web-return', $orderUrl) : '';
        }
        $token = (string)env('LUNA_SYSTEM_WEB_ORDER_TOKEN', '');

        if ($url === '' || $token === '') {
            return ['success' => false, 'message' => 'Env integrasi retur Luna Sistem belum lengkap.'];
        }

        $customerUser = $this->userModel->getUser((string)($order['email_cus'] ?? ''));
        $authProvider = (string)($customerUser['auth_provider'] ?? 'email');

        $payload = [
            'order_id' => (string)($order['id_midtrans'] ?? ''),
            'customer_id' => (string)($order['email_cus'] ?? ''),
            'customer_email' => (string)($order['email_cus'] ?? ''),
            'customer_name' => (string)($order['nama_pen'] ?? ''),
            'customer_phone' => (string)($order['hp_pen'] ?? ''),
            'customer_auth_provider' => $authProvider ?: 'email',
            'is_guest' => false,
            'reason' => $reason,
            'solution' => $solution,
            'items' => $items,
            'evidence_photos' => $evidencePhotos,
        ];

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-Luna-Webhook-Token: ' . $token,
            ],
            CURLOPT_TIMEOUT => 20,
        ]);

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $decoded = json_decode((string)$response, true);
        $ok = !$err && $httpCode >= 200 && $httpCode < 300 && is_array($decoded) && !empty($decoded['success']);

        if (!$ok) {
            log_message('error', 'Sinkron retur {order} ke Luna Sistem gagal. HTTP {code}. Error: {err}. Response: {response}', [
                'order' => $payload['order_id'],
                'code' => $httpCode,
                'err' => $err,
                'response' => (string)$response,
            ]);
        }

        return [
            'success' => $ok,
            'http_code' => $httpCode,
            'message' => $decoded['message'] ?? ($err ?: 'Retur belum tersinkron ke Luna Sistem.'),
            'response' => $decoded ?: $response,
        ];
    }

    private function kirimWaRetur($target, $message): void
    {
        $tokenWa = (string)env('TOKEN_FONNTE', '');
        $target = preg_replace('/\D+/', '', (string)$target);
        if ($tokenWa === '' || $target === '') return;
        if (strpos($target, '0') === 0) $target = '62' . substr($target, 1);

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.fonnte.com/send',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'target' => $target,
                'message' => $message,
            ],
            CURLOPT_HTTPHEADER => ['Authorization: ' . $tokenWa],
            CURLOPT_TIMEOUT => 15,
        ]);
        curl_exec($curl);
        curl_close($curl);
    }

    public function updateOrderStatusFromLuna()
    {
        $expected = (string)env('LUNA_SYSTEM_WEB_ORDER_TOKEN', '');
        $token = (string)$this->request->getHeaderLine('X-Luna-Webhook-Token');
        if (strtolower($this->request->getMethod()) !== 'post' || $expected === '' || !hash_equals($expected, $token)) {
            return $this->response->setStatusCode(401)->setJSON(['success'=>false, 'message'=>'Invalid integration token']);
        }
        try {
            $body = json_decode($this->request->getBody(), true);
            if (!is_array($body) || ($body['stage'] ?? '') !== 'processed') throw new \DomainException('Konfirmasi proses tidak valid.');
            $id = (string)($body['order_id'] ?? '');
            (new \App\Services\Integrations\LunaFulfillment())->record($id, $body, $this->emailUjiCoba);
            return $this->response->setJSON(['success'=>true, 'order_id'=>$id, 'stage'=>'processed']);
        } catch (\DomainException $error) {
            return $this->response->setStatusCode(422)->setJSON(['success'=>false, 'message'=>$error->getMessage()]);
        } catch (\Throwable $error) {
            log_message('error', 'MyLuna fulfillment acknowledgement failed: {type}', ['type'=>get_class($error)]);
            return $this->response->setStatusCode(500)->setJSON(['success'=>false, 'message'=>'Konfirmasi proses belum tersimpan.']);
        }
    }

    public function updateReturStatusFromLuna()
    {
        $token = (string)($this->request->getHeaderLine('X-Luna-Webhook-Token') ?: $this->request->getHeaderLine('X-Webhook-Token'));
        $expectedToken = (string)env('LUNA_SYSTEM_WEB_ORDER_TOKEN', '');
        if ($expectedToken === '' || !hash_equals($expectedToken, $token)) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Invalid token']);
        }

        $body = json_decode($this->request->getBody(), true);
        if (!is_array($body)) $body = [];
        $orderId = trim((string)($body['order_id'] ?? ''));
        $returnNumber = trim((string)($body['return_number'] ?? ''));
        $status = trim((string)($body['status'] ?? ''));
        $statusLabel = trim((string)($body['status_label'] ?? $status));
        $note = trim((string)($body['note'] ?? ''));

        if ($orderId === '' || $status === '') {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Payload status retur tidak lengkap']);
        }

        $order = $this->pemesananModel->getPemesanan($orderId);
        $return = $this->returPengajuanModel
            ->where('id_midtrans', $orderId)
            ->orderBy('id', 'desc')
            ->first();

        $alreadyApplied = false;
        if ($return) {
            $previous = json_decode((string)($return['luna_response'] ?? ''), true);
            $alreadyApplied = is_array($previous)
                && (string)($previous['status'] ?? '') === $status
                && (string)($previous['status_label'] ?? '') === $statusLabel
                && (string)($previous['return_number'] ?? '') === $returnNumber
                && (string)($previous['note'] ?? '') === $note;
            $this->returPengajuanModel->update($return['id'], [
                'status' => $statusLabel,
                'luna_response' => json_encode($body),
            ]);
        }

        // MyLuna may retry after a network timeout. Persist the latest payload,
        // but do not send the same customer notification twice.
        if ($order && !$alreadyApplied) {
            $emailBody = '<p>Halo ' . esc($order['nama_pen']) . ',</p>'
                . '<p>Status retur untuk pesanan <b>' . esc($orderId) . '</b> sudah diperbarui.</p>'
                . '<p><b>No Retur:</b> ' . esc($returnNumber ?: '-') . '<br><b>Status:</b> ' . esc($statusLabel) . '</p>'
                . ($note ? '<p><b>Catatan:</b> ' . esc($note) . '</p>' : '')
                . '<p>Silakan cek halaman transaksi untuk memantau prosesnya.</p>';
            $this->kirimPesanEmail((string)$order['email_cus'], 'Lunarea Store - Update Retur #' . $orderId, $emailBody);
            $this->kirimWaRetur($order['hp_pen'] ?? '', "Update retur Lunarea\nPesanan: {$orderId}\nStatus: {$statusLabel}" . ($note ? "\nCatatan: {$note}" : ''));
        }

        return $this->response->setJSON(['success' => true, 'duplicate' => $alreadyApplied, 'message' => 'Status retur website diperbarui']);
    }

    public function index()
    {
        $produk = $this->barangModel->getBarangLimit();
        $produkPopuler = $this->barangModel->getBarangPopuler();
        $produkTerbaru = $this->barangModel->getBarangBaru();
        $flashSaleSettings = $this->konstantaModel->getFlashSaleSettings();
        $flashSaleProducts = [];
        if (!empty($flashSaleSettings['enabled'])) {
            $flashSaleProducts = $this->barangModel->getBarangFlashSale(
                (int)$flashSaleSettings['limit'],
                (array)$flashSaleSettings['product_ids'],
                $flashSaleSettings['mode'] === 'manual',
                (array)($flashSaleSettings['product_discounts'] ?? []),
                (array)($flashSaleSettings['product_minimum_prices'] ?? [])
            );
        }
        $flashSaleEnd = strtotime('today ' . $flashSaleSettings['end_time'] . ':59');
        if ($flashSaleEnd <= time()) {
            $flashSaleEnd = strtotime('tomorrow ' . $flashSaleSettings['end_time'] . ':59');
        }
        $flashSaleRemaining = max(0, $flashSaleEnd - time());
        $banner = $this->getHomeBanner();
        $msgEvent = session()->getFlashdata('msg_event');
        $msgActive = session()->getFlashdata('msg_active');
        $counterEvent = 0;
        if ($msgEvent) {
            $counterEvent += count($msgEvent['voucherClaimed']);
            $counterEvent += count($msgEvent['voucherNoClaimed']);
            $counterEvent += count($msgEvent['codeRedeem']);
        } else {
            if (session()->get('isLogin') && session()->get('email') && session()->get('email') !== 'tamu' && session()->get('role') !== '1') {
                $msgEvent['voucherNoClaimed'] = [];
                $msgEvent['voucherClaimed'] = [];
                $msgEvent['codeRedeem'] = [];
            } else {
            $msgEvent['voucherNoClaimed'] = $this->voucherModel->getVoucher();
            $msgEvent['voucherClaimed'] = [];
            $msgEvent['codeRedeem'] = [];
            $counterEvent += count($msgEvent['voucherNoClaimed']);
            }
        }
        if ($msgActive) $counterEvent++;
        $data = [
            'title' => 'Beranda',
            'produk' => $produk,
            'produkPopuler' => $produkPopuler,
            'produkTerbaru' => $produkTerbaru,
            'flashSaleProducts' => $flashSaleProducts,
            'flashSaleEnd' => $flashSaleEnd,
            'flashSaleRemaining' => $flashSaleRemaining,
            'flashSaleSettings' => $flashSaleSettings,
            'banner' => $banner,
            'metaDeskripsi' => 'Belanja furniture dan perlengkapan rumah dari Lunarea Furniture. Temukan lemari, meja, kursi, dan rak dengan informasi produk serta promo terbaru.',
            'metaKeyword' => 'Lunarea Furniture, furniture rumah, lemari, meja, kursi, rak',
            'msg_active' => $msgActive,
            'msg_event' => session()->get('role') == '1' ? false : $msgEvent,
            'counterEvent' => $counterEvent,
            'categoryImages' => $this->konstantaModel->getCategoryImages()
        ];
        return view('pages/home', $data);
    }
    private function getHomeBanner()
    {
        try {
            return $this->bannerModel->getActiveBanner();
        } catch (\Throwable $e) {
            log_message('warning', 'Banner table unavailable: {message}', ['message' => $e->getMessage()]);
            return [];
        }
    }
    public function sendwa()
    {
        $targetWa = "6281905266517";
        $tokenWa = env('TOKEN_FONNTE', 'DefaultValue');
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://api.fonnte.com/send',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => array(
                'target' => $targetWa,
                'message' => 'halo cokkkk',
            ),
            CURLOPT_HTTPHEADER => array(
                'Authorization: ' . $tokenWa
            ),
        ));

        $response = curl_exec($curl);
        if (curl_errno($curl)) {
            $error_msg = curl_error($curl);
        }
        curl_close($curl);

        if (isset($error_msg)) {
            echo $error_msg;
        }
        echo $response;
    }
    public function kebijakanprivasi()
    {
        $data = [
            'title' => 'Kebijakan Privasi',
        ];
        return view('pages/kebijakanprivasi', $data);
    }

    public function akunDibatasi()
    {
        return view('pages/akunDibatasi', [
            'title' => 'Akun dibatasi | Lunarea Furniture',
            'msg' => session()->getFlashdata('msg'),
        ]);
    }

    public function hapusAkun()
    {
        return view('pages/hapusAkun', ['title' => 'Penghapusan akun | Lunarea Furniture']);
    }
    public function syaratdanketentuan()
    {
        $voucher = $this->voucherModel
            ->where('syarat_ketentuan is NOT NULL')
            ->whereNotIn('nama', [
                'SPESIAL THR BUAT TEMAN LUNA!',
                'PROMO KARTINI',
                'PROMO IDUL ADHA',
            ])
            ->findAll();
        $data = [
            'title' => 'Syarat dan Ketentuan',
            'voucher' => $voucher
        ];
        return view('pages/syaratdanketentuan', $data);
    }
    public function faq()
    {
        $data = [
            'title' => 'FAQ',
        ];
        return view('pages/faq', $data);
    }
    public function article($judul_article = false)
    {
        $isAdmin = (string) session('role') === '1';
        $getArtikel = $this->artikelModel->getArtikelJudul($judul_article, !$isAdmin);
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
        if (!$getArtikel) return redirect()->to('article');
        if ($judul_article) {
            $artikel = $getArtikel['cur'];
            $artikel['publication_at'] = (string) ($artikel['waktu'] ?? '');
            $artikel['publication_scheduled'] = $artikel['publication_at'] > ArtikelModel::publicationCutoff();
            $artikel['header'] = '/imgart/' . $artikel['id'];
            $artikel['kategori'] = explode(",", $artikel['kategori']);
            $artikel['waktu'] = date("d", strtotime($artikel['waktu'])) . " " . $bulan[date("m", strtotime($artikel['waktu'])) - 1] . " " . date("Y", strtotime($artikel['waktu']));

            $artikelTerkaitModel = new ArtikelModel();
            $artikelTerkaitModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS);
            if (!$isAdmin) $artikelTerkaitModel->where('waktu <=', ArtikelModel::publicationCutoff());
            $artikelTerkait = $artikelTerkaitModel->like('kategori', $artikel['kategori'][0], 'both')->findAll();
            foreach ($artikelTerkait as $ind_a => $a) {
                $artikelTerkait[$ind_a]['header'] = '/imgart/' . $a['id'];
                if (preg_match('/<p>(.*?)<\/p>/', $a['isi'], $matches)) {
                    $artikelTerkait[$ind_a]['isi'] = $matches[1];
                } else {
                    $artikelTerkait[$ind_a]['isi'] = '';
                }
                $artikelTerkait[$ind_a]['kategori'] = explode(",", $a['kategori']);
                $artikelTerkait[$ind_a]['waktu'] = date("d", strtotime($a['waktu'])) . " " . $bulan[date("m", strtotime($a['waktu'])) - 1] . " " . date("Y", strtotime($a['waktu']));
            }
            $produkTerkait = $this->barangModel->where(['subkategori' => str_replace(" ", "-", $artikel['kategori'][0])])->orderBy('tracking_pop', 'desc')->findAll(10, 0);
            $data = [
                'title' => 'Artikel ' . $artikel['judul'],
                'artikel' => $artikel,
                'prevArtikel' => $getArtikel['prev'],
                'nextArtikel' => $getArtikel['next'],
                'artikelTerkait' => $artikelTerkait,
                'produkTerkait' => $produkTerkait,
                'komen' => json_decode($artikel['komen'], true),
                'komenJson' => $artikel['komen'],
                'metaDeskripsi' => $this->seoExcerpt((string) ($artikel['isi'] ?? ''), (string) $artikel['judul']),
                'metaKeyword' => $artikel['keywords']
            ];
            return view('pages/artikel', $data);
        } else {
            // Ambil semua artikel seperti biasa dari model custom-mu
            $artikelAll = $getArtikel;

            // ===== Pagination manual (tanpa ubah model) =====
            $perPage = 9; // jumlah kartu per halaman (atur sesukamu)
            $page = (int) ($this->request->getGet('page') ?? 1);
            $page = max(1, $page);

            $total = is_array($artikelAll) ? count($artikelAll) : 0;
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min($page, $totalPages);

            $offset = ($page - 1) * $perPage;
            $artikel = array_slice($artikelAll, $offset, $perPage);

            // Siapkan query string selain ?page= agar tetap terbawa (misal ?cari= & ?kategori=)
            $qs = $this->request->getGet();
            unset($qs['page']);
            $queryKeep = http_build_query($qs);
            $baseUrl = current_url();
            $buildUrl = function($p) use ($baseUrl, $queryKeep) {
                $q = $queryKeep ? ($queryKeep . '&') : '';
                return $baseUrl . '?' . $q . 'page=' . max(1, (int)$p);
            };

            // ===== Format field artikel seperti sebelumnya =====
            $bulan = ["Jan","Feb","Mar","Apr","Mei","Jun","Jul","Agu","Sep","Okt","Nov","Des"];
            foreach ($artikel as $ind_a => $a) {
                $artikel[$ind_a]['header'] = '/imgart/' . $a['id'];

                if (preg_match('/<p>(.*?)<\/p>/', $a['isi'], $matches)) {
                    $artikel[$ind_a]['isi'] = $matches[1];
                } else {
                    $artikel[$ind_a]['isi'] = '';
                }

                $artikel[$ind_a]['kategori'] = explode(",", $a['kategori']);
                $artikel[$ind_a]['waktu']   = date("d", strtotime($a['waktu'])) . " " .
                                            $bulan[date("m", strtotime($a['waktu'])) - 1] . " " .
                                            date("Y", strtotime($a['waktu']));
            }

            // Paket data pagination untuk view
            $pagination = [
                'current'     => $page,
                'perPage'     => $perPage,
                'total'       => $total,
                'totalPages'  => $totalPages,
                'firstUrl'    => $buildUrl(1),
                'prevUrl'     => $buildUrl(max(1, $page - 1)),
                'nextUrl'     => $buildUrl(min($totalPages, $page + 1)),
                'lastUrl'     => $buildUrl($totalPages),
                // range nomor sekitar halaman aktif (mirip surroundCount = 1)
                'numbers'     => (function() use ($page, $totalPages) {
                    $from = max(1, $page - 1);
                    $to   = min($totalPages, $page + 1);
                    return range($from, $to);
                })(),
                'numberUrl'   => $buildUrl, // kirim closure biar view bisa panggil
            ];

            $data = [
                'title'      => 'Artikel',
                'artikel'    => $artikel,
                'pagination' => $pagination,
            ];

            return view('pages/artikelAll', $data);
        }
    }
    public function actionSearchArticle()
    {
        $cari = $this->request->getVar('cari');
        return redirect()->to('/article/find/' . str_replace(' ', '-', $cari));
    }
    public function findArticle($cari)
    {
        $articleQuery = new ArtikelModel();
        $articleQuery->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS);
        if ((string) session('role') !== '1') $articleQuery->where('waktu <=', ArtikelModel::publicationCutoff());
        $artikel = $articleQuery->like('judul', str_replace("-", " ", $cari), 'both')->orderBy('id', 'desc')->findAll();
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
        foreach ($artikel as $ind_a => $a) {
            $artikel[$ind_a]['header'] = '/imgart/' . $a['id'];
            if (preg_match('/<p>(.*?)<\/p>/', $a['isi'], $matches)) {
                $artikel[$ind_a]['isi'] = $matches[1];
            } else {
                $artikel[$ind_a]['isi'] = '';
            }
            $artikel[$ind_a]['kategori'] = explode(",", $a['kategori']);
            $artikel[$ind_a]['waktu'] = date("d", strtotime($a['waktu'])) . " " . $bulan[date("m", strtotime($a['waktu'])) - 1] . " " . date("Y", strtotime($a['waktu']));
        }
        $data = [
            'title' => 'Artikel',
            'artikel' => $artikel,
            'find' => str_replace('-', ' ', $cari)
        ];
        return view('pages/artikelAll', $data);
    }
    public function articleCategory($kategori)
    {
        $artikel = $this->artikelModel->getArtikelKategori($kategori, (string) session('role') !== '1');
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
        if (!$artikel) return redirect()->to('article');
        foreach ($artikel as $ind_a => $a) {
            $artikel[$ind_a]['header'] = '/imgart/' . $a['id'];
            $artikel[$ind_a]['isi'] = json_decode($a['isi'], true);
            $artikel[$ind_a]['kategori'] = explode(",", $a['kategori']);
            $artikel[$ind_a]['waktu'] = date("d", strtotime($a['waktu'])) . " " . $bulan[date("m", strtotime($a['waktu'])) - 1] . " " . date("Y", strtotime($a['waktu']));
        }
        $data = [
            'title' => 'Artikel',
            'artikel' => $artikel,
            'category' => $kategori
        ];
        return view('pages/artikelAll', $data);
    }
    public function addArticle()
    {
        $tinymce_key = env('TINYMCE_KEY', 'DefaultValue');
        $data = [
            'title' => 'Tambah Artikel',
            'tinymce' => $tinymce_key,
            'waktu' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d\\TH:i'),
            'maxHeaderUploadMb' => round($this->articleHeaderUploadLimitBytes() / 1048576, 1),
        ];
        return view('pages/addArtikel1', $data);
    }
    public function actionAddArticle()
    {
        if ($this->articleRequestExceedsPostLimit()) {
            session()->setFlashdata('msg', 'Artikel dan Gambar Header yang dipilih terlalu besar untuk dikirim sekaligus. Kurangi ukuran gambar atau pendekkan Isi Artikel, lalu coba simpan kembali.');
            return redirect()->back()->withInput();
        }

        $judul = $this->request->getVar('judul');
        $penulis = $this->request->getVar('penulis');
        $jenisArtikel = $this->request->getVar('kategori');
        $kategoriBarang = $this->request->getVar('kategori-barang');
        $rawWaktu = $this->request->getVar('waktu');
        $waktu = ArtikelModel::normalizePublicationTime(is_scalar($rawWaktu) ? (string) $rawWaktu : '');
        $headerFile = $this->request->getFile('header');
        $isi = $this->request->getVar('isi');

        $missingField = $this->articleMissingFieldMessage($judul, $penulis, $kategoriBarang, $jenisArtikel, $isi);
        if ($missingField !== null) {
            session()->setFlashdata('msg', $missingField);
            return redirect()->back()->withInput();
        }
        $kategori = (string) $kategoriBarang . ',' . (string) $jenisArtikel;

        if ($waktu === null) {
            session()->setFlashdata('msg', 'Jadwal Publikasi belum benar. Pilih kembali tanggal dan jam publikasi.');
            return redirect()->back()->withInput();
        }

        try {
            $header = $this->articleHeaderWebp($headerFile);
        } catch (\InvalidArgumentException $e) {
            session()->setFlashdata('msg', $e->getMessage());
            return redirect()->back()->withInput();
        } catch (\Throwable $e) {
            $reference = $this->articleFeedbackReference();
            log_message('error', 'Pemrosesan header artikel gagal [{reference}]: {message}', ['reference' => $reference, 'message' => $e->getMessage()]);
            session()->setFlashdata('msg', 'Gambar Header belum bisa disiapkan. Coba pilih gambar JPG, PNG, atau WebP yang lebih kecil. Jika masih gagal, sampaikan Kode Bantuan ' . $reference . ' kepada tim teknis.');
            return redirect()->back()->withInput();
        }

        // $counter = explode(",", $this->request->getVar('arrCounter'));

        $d = strtotime("+7 Hours");
        $id = "A" . date("YmdHis", $d);

        // $isi = [];
        // $counterGambar = 0;
        // foreach ($counter as $c) {
        //     $itemIsi = [];
        //     $tag = $this->request->getVar('tag' . $c);
        //     $itemIsi['tag'] = $tag;
        //     if ($tag == 'h2' || $tag == 'h4' || $tag == 'p') {
        //         $itemIsi['teks'] = $this->request->getVar('teks' . $c);
        //         $itemIsi['style'] = $this->request->getVar('style' . $c);
        //     } else if ($tag == 'a') {
        //         $itemIsi['link'] = $this->request->getVar('link' . $c);
        //         $itemIsi['teks'] = $this->request->getVar('teks' . $c);
        //         $itemIsi['style'] = $this->request->getVar('style' . $c);
        //     } else if ($tag == 'img') {
        //         $counterGambar++;
        //         $insertGambarArtikel["gambar" . $counterGambar] = file_get_contents($this->request->getFile('file' . $c));
        //         $itemIsi['src'] = "/imgart/" . $id . "/" . $counterGambar;
        //         $itemIsi['style'] = $this->request->getVar('style' . $c);
        //     }
        //     array_push($isi, $itemIsi);
        // }

        $path = ArtikelModel::slugifyTitle((string) $judul);
        $db = db_connect();
        $db->transBegin();
        try {
            $this->artikelModel->insert([
                'id' => $id,
                'judul' => $judul,
                'path' => $path,
                'penulis' => $penulis,
                'kategori' => $kategori,
                'waktu' => $waktu,
                'isi' => $isi,
                'header' => $header,
                'suka' => 0,
                'bagikan' => 0,
                'komen' => json_encode([]),
            ]);

            // gambar1 is NOT NULL in the legacy article-image schema; keep an empty slot for articles without inline images.
            $this->gambarArtikelModel->insert(['id' => $id, 'gambar1' => '']);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Database rejected one or more article records.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            $reference = $this->articleFeedbackReference();
            log_message('error', 'Tambah artikel gagal [{reference}] ({id}): {message}', [
                'reference' => $reference,
                'id' => $id,
                'message' => $e->getMessage(),
            ]);
            session()->setFlashdata('msg', 'Data artikel sudah diterima, tetapi belum berhasil disimpan. Coba simpan kembali. Jika masih gagal, sampaikan Kode Bantuan ' . $reference . ' kepada tim teknis.');
            return redirect()->back()->withInput();
        }

        $isScheduled = $waktu > ArtikelModel::publicationCutoff();
        session()->setFlashdata('msg', $isScheduled
            ? 'Artikel berhasil dijadwalkan untuk ' . (new \DateTimeImmutable($waktu, new \DateTimeZone('Asia/Jakarta')))->format('d-m-Y H:i') . ' WIB.'
            : 'Artikel berhasil dipublikasikan.');
        cache()->delete('public_sitemap_xml_v2');
        return redirect()->to('/article/' . $path);
    }
    public function editArticle($id)
    {
        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->where(['id' => $id])->first();
        if (!$artikel) return redirect()->to('/article')->with('msg', 'Artikel tidak ditemukan.');
        // $artikel['isi'] = json_decode($artikel['isi'], true);
        // $counterIsi = count($artikel['isi']);
        // $arrCounterIsi = [];
        // for ($i = 1; $i <= $counterIsi; $i++) {
        //     array_push($arrCounterIsi, $i);
        // }
        $waktu = substr(str_replace(' ', 'T', (string) ($artikel['waktu'] ?? '')), 0, 16);
        $tinymce_key = env('TINYMCE_KEY', 'DefaultValue');
        $data = [
            'title' => 'Edit Artikel',
            'artikel' => $artikel,
            // 'isi' => $artikel['isi'],
            // 'isiJson' => json_encode($artikel['isi']),
            // 'counterIsi' => $counterIsi,
            // 'arrCounterIsi' => json_encode($arrCounterIsi),
            // 'arrCounter' => implode(",", $arrCounterIsi),
            'waktu' => $waktu,
            'tinymce' => $tinymce_key,
            'maxHeaderUploadMb' => round($this->articleHeaderUploadLimitBytes() / 1048576, 1)

        ];
        return view('pages/editArtikel', $data);
    }
    public function actionEditArticle($id)
    {
        if ($this->articleRequestExceedsPostLimit()) {
            session()->setFlashdata('msg', 'Artikel dan Gambar Header yang dipilih terlalu besar untuk dikirim sekaligus. Kurangi ukuran gambar atau pendekkan Isi Artikel, lalu coba simpan kembali.');
            return redirect()->back()->withInput();
        }

        $judul = $this->request->getVar('judul');
        $penulis = $this->request->getVar('penulis');
        $jenisArtikel = $this->request->getVar('kategori');
        $kategoriBarang = $this->request->getVar('kategori-barang');
        $rawWaktu = $this->request->getVar('waktu');
        $waktu = ArtikelModel::normalizePublicationTime(is_scalar($rawWaktu) ? (string) $rawWaktu : '');
        $isi = $this->request->getVar('isi');
        $header = $this->request->getFile('header');

        $missingField = $this->articleMissingFieldMessage($judul, $penulis, $kategoriBarang, $jenisArtikel, $isi);
        if ($missingField !== null) {
            session()->setFlashdata('msg', $missingField);
            return redirect()->back()->withInput();
        }
        $kategori = (string) $kategoriBarang . ',' . (string) $jenisArtikel;

        if ($waktu === null) {
            session()->setFlashdata('msg', 'Jadwal Publikasi belum benar. Pilih kembali tanggal dan jam publikasi.');
            return redirect()->back()->withInput();
        }

        $path = ArtikelModel::slugifyTitle((string) $judul);

        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->find($id);
        if (!$artikel) return redirect()->to('/article')->with('msg', 'Artikel tidak ditemukan.');

        $payload = [
            'judul' => $judul,
            'path' => $path,
            'penulis' => $penulis,
            'kategori' => $kategori,
            'waktu' => $waktu,
            'isi' => $isi,
        ];
        $hasHeaderUpload = $header && $header->getError() !== UPLOAD_ERR_NO_FILE;
        if ($hasHeaderUpload) {
            try {
                $payload['header'] = $this->articleHeaderWebp($header);
            } catch (\InvalidArgumentException $e) {
                session()->setFlashdata('msg', $e->getMessage());
                return redirect()->back()->withInput();
            } catch (\Throwable $e) {
                $reference = $this->articleFeedbackReference();
                log_message('error', 'Pemrosesan header edit artikel gagal [{reference}] ({id}): {message}', ['reference' => $reference, 'id' => $id, 'message' => $e->getMessage()]);
                session()->setFlashdata('msg', 'Gambar Header belum bisa disiapkan. Coba pilih gambar JPG, PNG, atau WebP yang lebih kecil. Jika masih gagal, sampaikan Kode Bantuan ' . $reference . ' kepada tim teknis.');
                return redirect()->back()->withInput();
            }
        }

        try {
            if (!$this->artikelModel->update($id, $payload)) {
                throw new \RuntimeException('Database rejected the article update.');
            }
        } catch (\Throwable $e) {
            $reference = $this->articleFeedbackReference();
            log_message('error', 'Edit artikel gagal [{reference}] ({id}): {message}', ['reference' => $reference, 'id' => $id, 'message' => $e->getMessage()]);
            session()->setFlashdata('msg', 'Perubahan artikel sudah diterima, tetapi belum berhasil disimpan. Coba simpan kembali. Jika masih gagal, sampaikan Kode Bantuan ' . $reference . ' kepada tim teknis.');
            return redirect()->back()->withInput();
        }

        $isScheduled = $waktu > ArtikelModel::publicationCutoff();
        session()->setFlashdata('msg', $isScheduled
            ? 'Jadwal publikasi artikel diperbarui ke ' . (new \DateTimeImmutable($waktu, new \DateTimeZone('Asia/Jakarta')))->format('d-m-Y H:i') . ' WIB.'
            : 'Artikel berhasil dipublikasikan.');
        cache()->delete('public_sitemap_xml_v2');
        return redirect()->to('/article/' . $path);
    }

    private function articleHeaderWebp($file): string
    {
        if (!$file) {
            throw new \InvalidArgumentException('Pilih gambar header sebelum menyimpan artikel.');
        }

        $error = $file->getError();
        if ($error !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => 'Gambar Header terlalu besar. Pilih gambar yang lebih kecil (maksimum ' . round($this->articleHeaderUploadLimitBytes() / 1048576, 1) . ' MB).',
                UPLOAD_ERR_FORM_SIZE => 'Gambar Header terlalu besar. Pilih gambar yang lebih kecil.',
                UPLOAD_ERR_PARTIAL => 'Gambar Header belum terkirim utuh. Pilih ulang gambarnya lalu coba simpan kembali.',
                UPLOAD_ERR_NO_TMP_DIR => 'Gambar Header belum dapat disimpan. Coba lagi beberapa saat; jika masih gagal, hubungi tim teknis.',
                UPLOAD_ERR_CANT_WRITE => 'Gambar Header belum dapat disimpan. Coba lagi beberapa saat; jika masih gagal, hubungi tim teknis.',
                UPLOAD_ERR_EXTENSION => 'Gambar Header belum dapat diproses. Coba pilih JPG, PNG, atau WebP.',
                UPLOAD_ERR_NO_FILE => 'Kolom Gambar Header belum dipilih. Pilih gambar lalu simpan kembali.',
            ];
            log_message('error', 'Upload header artikel gagal dengan kode PHP {code}', ['code' => $error]);
            throw new \InvalidArgumentException($messages[$error] ?? 'Upload gambar gagal. Pilih file lalu coba kembali.');
        }
        if (!$file->isValid() || $file->hasMoved()) {
            throw new \InvalidArgumentException('File Gambar Header rusak atau tidak terbaca. Pilih ulang dalam format JPG, PNG, atau WebP.');
        }
        if ($file->getSize() > $this->articleHeaderUploadLimitBytes()) {
            throw new \InvalidArgumentException('Gambar Header terlalu besar. Ukuran maksimum yang bisa dipilih adalah ' . round($this->articleHeaderUploadLimitBytes() / 1048576, 1) . ' MB.');
        }

        $bytes = @file_get_contents($file->getTempName());
        if (!is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Temporary article image could not be read.');
        }

        return ArticleImageProcessor::toWebp($bytes);
    }

    private function articleMissingFieldMessage($judul, $penulis, $kategoriBarang, $kategori, $isi): ?string
    {
        $titleValue = is_scalar($judul) ? (string) $judul : '';
        if (ArtikelModel::slugifyTitle($titleValue) === '') {
            return 'Kolom Judul perlu memuat setidaknya satu huruf atau angka agar artikel punya alamat yang bisa dibuka.';
        }

        foreach ([
            'Judul' => $judul,
            'Penulis' => $penulis,
            'Kategori Produk' => $kategoriBarang,
            'Jenis Artikel' => $kategori,
            'Isi Artikel' => $isi,
        ] as $label => $value) {
            if (!is_scalar($value) || trim((string) $value) === '') {
                return 'Kolom ' . $label . ' belum diisi. Lengkapi kolom tersebut lalu simpan kembali.';
            }
        }

        if (!in_array($kategoriBarang, ['lemari dewasa', 'lemari anak', 'lemari hias', 'meja rias', 'meja belajar', 'meja tv', 'meja tulis', 'meja komputer', 'rak sepatu', 'rak besi', 'rak serbaguna', 'kursi'], true)) {
            return 'Pilih Kategori Produk dari daftar yang tersedia.';
        }
        if (!in_array($kategori, ['edukasi', 'tips & trik', 'rekomendasi', 'plus minus'], true)) {
            return 'Pilih Jenis Artikel dari daftar yang tersedia.';
        }

        return null;
    }

    private function articleFeedbackReference(): string
    {
        return strtoupper(bin2hex(random_bytes(3)));
    }

    private function articleHeaderUploadLimitBytes(): int
    {
        $value = trim((string) ini_get('upload_max_filesize'));
        $unit = strtolower(substr($value, -1));
        $factor = match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        $phpLimit = $value === '' || $value === '-1' ? PHP_INT_MAX : (int) ((float) $value * $factor);

        return max(1, min(ArticleImageProcessor::MAX_SOURCE_BYTES, $phpLimit));
    }

    private function articleRequestExceedsPostLimit(): bool
    {
        $length = (int) $this->request->getServer('CONTENT_LENGTH');
        $value = trim((string) ini_get('post_max_size'));
        if ($length <= 0 || $value === '' || $value === '0') return false;

        $unit = strtolower(substr($value, -1));
        $factor = match ($unit) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        $limit = (float) $value * $factor;

        return $limit > 0 && $length > $limit;
    }

    public function actionDeleteArticle($id)
    {
        $artikel = $this->artikelModel->getArtikel($id);
        if (!$artikel) {
            session()->setFlashdata('msg', 'Artikel tidak ditemukan');
            return redirect()->to('/article');
        }
        $this->artikelModel->where(['id' => $id])->delete();
        cache()->delete('public_sitemap_xml_v2');
        session()->setFlashdata('msg', 'Artikel ' . $artikel['judul'] . ' berhasil dihapus');
        return redirect()->to('/article');
    }
    private function isiGambarArtikel()
    {
        $artikel = $this->artikelModel->select('id')->findAll();
        foreach ($artikel as $a) {
            $this->gambarArtikelModel->insert(['id' => $a['id']]);
        }
        return $this->response->setJSON(['success' => true], false);
    }
    public function addKomen($judul_article)
    {
        if (!service('throttler')->check('lunarea-article-comment-ip-' . hash('sha256', (string) $this->request->getIPAddress()), 5, 600)) {
            return redirect()->to('/article/' . rawurlencode((string) $judul_article))->with('msg', 'Komentar terlalu sering dikirim. Coba lagi beberapa saat.');
        }
        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->where(['path' => $judul_article])->first();
        if (!$artikel || ((string) session('role') !== '1' && (string) $artikel['waktu'] > ArtikelModel::publicationCutoff())) {
            return redirect()->to('/article')->with('msg', 'Artikel tidak ditemukan.');
        }
        $nama = trim((string)$this->request->getPost('nama'));
        $isi = trim((string)$this->request->getPost('isi'));
        if ($nama === '' || mb_strlen($nama) > 80 || $isi === '' || mb_strlen($isi) > 1500) {
            return redirect()->to('/article/' . rawurlencode((string)$judul_article))->with('msg', 'Nama maksimal 80 karakter dan komentar maksimal 1.500 karakter.');
        }
        $komenCurr = json_decode((string)($artikel['komen'] ?? '[]'), true);
        $komenCurr = is_array($komenCurr) ? $komenCurr : [];
        $komenCurr[] = ['nama' => $nama, 'isi' => $isi];
        $this->artikelModel->where(['path' => $judul_article])->set(['komen' => json_encode($komenCurr, JSON_UNESCAPED_UNICODE)])->update();
        return redirect()->to('/article/' . rawurlencode((string)$judul_article));
    }
    public function delKomen($ind_komen, $judul_artikel)
    {
        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->where(['path' => $judul_artikel])->first();
        $komenCurr = json_decode((string)($artikel['komen'] ?? '[]'), true);
        if (!$artikel || !is_array($komenCurr) || !ctype_digit((string)$ind_komen) || !array_key_exists((int)$ind_komen, $komenCurr)) {
            return redirect()->to('/article/' . rawurlencode((string)$judul_artikel))->with('msg', 'Komentar tidak ditemukan.');
        }
        unset($komenCurr[(int)$ind_komen]);
        $this->artikelModel->where(['path' => $judul_artikel])->set(['komen' => json_encode(array_values($komenCurr), JSON_UNESCAPED_UNICODE)])->update();
        return redirect()->to('/article/' . rawurlencode((string)$judul_artikel));
    }
    public function editKomen($ind_komen, $judul_article)
    {
        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->where(['path' => $judul_article])->first();
        $komenCurr = json_decode((string)($artikel['komen'] ?? '[]'), true);
        $nama = trim((string)$this->request->getPost('nama_edit'));
        $isi = trim((string)$this->request->getPost('isi_edit'));
        if (!$artikel || !is_array($komenCurr) || !ctype_digit((string)$ind_komen) || !array_key_exists((int)$ind_komen, $komenCurr)) {
            return redirect()->to('/article/' . rawurlencode((string)$judul_article))->with('msg', 'Komentar tidak ditemukan.');
        }
        if ($nama === '' || mb_strlen($nama) > 80 || $isi === '' || mb_strlen($isi) > 1500) {
            return redirect()->to('/article/' . rawurlencode((string)$judul_article))->with('msg', 'Nama maksimal 80 karakter dan komentar maksimal 1.500 karakter.');
        }
        $komenCurr[(int)$ind_komen] = ['nama' => $nama, 'isi' => $isi];
        $this->artikelModel->where(['path' => $judul_article])->set(['komen' => json_encode(array_values($komenCurr), JSON_UNESCAPED_UNICODE)])->update();
        return redirect()->to('/article/' . rawurlencode((string)$judul_article));
    }
    public function submitEmail($judul_article)
    {
        $email = strtolower(trim((string) $this->request->getPost('email')));
        $redirect = '/article/' . rawurlencode((string) $judul_article);
        $artikel = $this->artikelModel->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)->where(['path' => $judul_article])->first();
        if (!$artikel || ((string) session('role') !== '1' && (string) $artikel['waktu'] > ArtikelModel::publicationCutoff())) {
            return redirect()->to('/article')->with('msg', 'Artikel tidak ditemukan.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            return redirect()->to($redirect)->with('msg', 'Masukkan alamat email yang valid.');
        }
        $throttler = service('throttler');
        $ipKey = 'lunarea-article-subscribe-ip-' . hash('sha256', (string) $this->request->getIPAddress());
        $emailKey = 'lunarea-article-subscribe-email-' . hash('sha256', $email);
        if (!$throttler->check($ipKey, 5, 3600) || !$throttler->check($emailKey, 1, 86400)) {
            return redirect()->to($redirect)->with('msg', 'Permintaan terlalu sering. Coba lagi nanti.');
        }
        if (!$this->submitEmailModel->getEmail($email)) $this->submitEmailModel->insert(['email' => $email]);
        session()->set('submitEmail', true);
        return redirect()->to($redirect);
    }
    public function addLikeArticle($id_artikel)
    {
        $artikelCurr = $this->artikelModel->getArtikel($id_artikel);
        if (!$artikelCurr || ((string) session('role') !== '1' && (string) $artikelCurr['waktu'] > ArtikelModel::publicationCutoff())) {
            return redirect()->to('/article');
        }
        $this->artikelModel->where(['id' => $id_artikel])->set(['suka' => $artikelCurr['suka'] + 1])->update();
        return redirect()->to('/article/' . $artikelCurr['path']);
    }
    public function addShareArticle($id_artikel)
    {
        $artikelCurr = $this->artikelModel->getArtikel($id_artikel);
        if (!$artikelCurr || ((string) session('role') !== '1' && (string) $artikelCurr['waktu'] > ArtikelModel::publicationCutoff())) {
            return redirect()->to('/article');
        }
        $this->artikelModel->where(['id' => $id_artikel])->set(['bagikan' => $artikelCurr['bagikan'] + 1])->update();
        return redirect()->to('/article/' . $artikelCurr['path']);
    }
    public function form()
    {
        $data = [
            'title' => 'Kontak Kami',
            'val' => [
                'msg' => session()->getFlashdata('val-msg')
            ]
        ];
        return view('pages/form', $data);
    }

    /** Apply backend-only abuse limits to public website forms. */
    private function allowPublicFormAttempt(string $scope, string $identity, int $ipLimit, int $identityLimit, int $window): bool
    {
        $throttler = service('throttler');
        $ip = hash('sha256', (string) $this->request->getIPAddress());
        $identity = mb_strtolower(trim($identity));
        $identityKey = hash('sha256', $identity);

        return $throttler->check('lunarea-web-' . $scope . '-ip-' . $ip, $ipLimit, $window)
            && ($identity === '' || $throttler->check('lunarea-web-' . $scope . '-identity-' . $identityKey, $identityLimit, $window));
    }

    public function actionForm()
    {
        $nama = trim((string) $this->request->getPost('nama'));
        $nohp = trim((string) $this->request->getPost('nohp'));
        $alamat = trim((string) $this->request->getPost('alamat'));
        $pesan = trim((string) $this->request->getPost('pesan'));

        // Hidden honeypot: normal visitors never fill this field.
        if (trim((string) $this->request->getPost('website')) !== '') {
            session()->setFlashdata('form-thanks', true);
            return redirect()->to('/formthanks');
        }
        if (!$this->allowPublicFormAttempt('contact', preg_replace('/\D+/', '', $nohp) ?: '', 5, 2, 600)) {
            session()->setFlashdata('val-msg', 'Pesan terlalu sering dikirim. Silakan coba lagi beberapa saat.');
            return redirect()->to('/form');
        }
        if ($nama === '' || mb_strlen($nama) > 120 || $nohp === '' || mb_strlen($nohp) > 30
            || mb_strlen($alamat) > 500 || mb_strlen($pesan) > 5000) {
            session()->setFlashdata('val-msg', 'Periksa kembali nama, nomor HP, dan panjang pesan Anda.');
            return redirect()->to('/form')->withInput();
        }

        $this->kirimPesanEmail('info@lunareafurniture.com', 'Lunarea Store - Formulir', "<div>
            <h1>Pengisian Formulir</h1
            <p>Pesan :</p>
            <p>" . esc($pesan) . "</p>
        </div>");

        $d = strtotime("+7 hours");
        $this->formModel->insert([
            'nama' => $nama,
            'nohp' => $nohp,
            'alamat' => $alamat,
            'pesan' => $pesan,
            'waktu' => date("Y-m-d H:i:s", $d)
        ]);
        session()->setFlashdata('form-thanks', true);
        return redirect()->to('/formthanks');
    }
    public function formThanks()
    {
        if (!session()->getFlashdata('form-thanks')) return redirect()->to('/form');
        $data = [
            'title' => 'Terima kasih atas pengisian Formulir',
        ];
        return view('pages/formThanks', $data);
    }
    public function all($subkategori = '')
    {
        $sort = $this->catalogSortKey((string) $this->request->getGet('sort'));
        if ($subkategori == 'diskon') {
            $produkQuery = $this->barangModel
                ->where(['active' => '1'])
                ->where('diskon >', 0);
            $produk = $this->applyCatalogSort($produkQuery->select('id,nama,path,harga,diskon,varian,terjual,terjual_custom'), $sort)->findAll(20, 0);
            $semuaproduk = $this->barangModel->where(['active' => '1'])->where('diskon >', 0)->countAllResults();
        } else {
            $produkQuery = $this->barangModel->where(['active' => '1'])->like('subkategori', $subkategori, 'both');
            $produk = $this->applyCatalogSort($produkQuery->select('id,nama,path,harga,diskon,varian,terjual,terjual_custom'), $sort)->findAll(20, 0);
            $semuaproduk = $this->barangModel->where(['active' => '1'])->like('subkategori', $subkategori, 'both')->countAllResults();
        }
        if (count($produk) <= 0) return redirect()->to('/all');
        $meta = [
            'diskon' => [
                'deskripsi' => 'Dapatkan diskon menarik untuk produk furniture Lunarea. Temukan berbagai penawaran menarik untuk mempercantik rumah Anda dengan harga terjangkau.',
                'keywords' => ['diskon', 'diskon furniture', 'diskon lunarea', 'diskon lunarea furniture', 'diskon lunarea furniture semarang'],
            ],
            'lemari-dewasa' => [
                'deskripsi' => 'Kenapa Harus Punya Lemari Pakaian? Sebagai salah satu furniture penting yang ada di rumah, lemari memegang peran penting untuk memastikan barang di dalamnya tertata rapi. Lemari bisa ditempatkan pada bagian rumah di mana saja tergantung dari jenis penyimpanannya. Sesuai dengan namanya, lemari pakaian biasanya di tempat tidur sebagai tempat penyimpanan pakaian. Tapi tidak menutup kemungkinan juga lemari digunakan untuk menyimpan keperluan lain dan bisa ditempatkan secara fleksibel di ruangan lainnya.',
                'keywords' => ['lemari pakaian minimalis', 'lemari baju minimalis', 'Lemari pakaian minimalis modern minimalis terbaru', 'lemari pakaian 2 pintu', 'lemari pakaian 3 pintu', 'Harga Lemari Pakaian Minimalis Modern', 'Harga lemari baju', 'jual lemari pakaian', 'harga lemari pakaian minimalis modern', 'lemari dewasa lunarea'],
            ],
            'meja-rias' => [
                'deskripsi' => 'Alasan Kenapa Meja Rias Harus Ada Di Kamar Salah satu perabotan rumah tangga yang penting walaupun bukan termasuk yang utama adalah meja rias. Sama seperti namanya,  furniture satu ini punya fungsi yang vital terlebih buat perempuan. Dengan meja rias atau tolet inilah yang membuatmu tidak perlu worry lagi bakalan nggak stunning setiap harinya. Karena diperuntukkan secara spesial buat perempuan, tentunya kamu juga bisa dengan mudah menemukan berbagai jenis desain yang cantik dan menarik.',
                'keywords' => ['meja rias', 'meja rias minimalis modern', 'meja rias minimalis', 'meja rias minimalis kecil', 'meja rias simple', 'harga meja rias', 'meja rias multifungsi', 'meja rias lunarea'],
            ],
            'meja-belajar' => [
                'deskripsi' => 'Apa Itu Meja Belajar? Meja belajar merupakan salah satu furniture penting yang diupayakan dapat menciptakan lingkungan belajar yang nyaman dan produktif di rumah. Ada beberapa hal yang perlu jadi pertimbangan saat memilih meja belajar mana yang akan dibeli, sebut saja meja belajar minimalis, meja belajar aesthetic, meja belajar multifungsi, meja belajar simple, dan masih banyak lagi ragamnya. Nah, pada dasarnya yang perlu dipilih adalah sesuai dengan kebutuhan dan mengesampingkan keinginan. Tapi kalau bisa keduanya, kenapa tidak? meja belajar minimalis unik mungkin bisa jadi pilihan yang pas untukmu yang tidak suka sesuatu monoton.',
                'keywords' => ['meja belajar', 'meja belajar minimalis', 'meja belajar aesthetic', 'meja belajar simple', 'meja belajar minimalis modern', 'meja belajar minimalis unik', 'meja belajar lunarea'],
            ],
            'meja-tv' => [
                'deskripsi' => 'Ini Alasannya Perlu Meja TV di Rumah! Televisi sudah jadi barang elektronik yang dirasa wajib ada di setiap rumah. Kegunaannya sebagai media mencari hiburan baik itu saat sendiri atau bersama orang-orang tersayang menjadikan barang elektronik selalu eksis hingga sekarang. Maka dari itu, untuk melengkapi momen menonton TV jadi lebih asyik, diperlukan space khusus berupa Meja TV tentunya. Tak hanya itu saja, furniture meja yang satu ini juga punya fungsi lain sebagai tempat penyimpanan peralatan pendukung nonton TV seperti DVD player, PS player, WiFi, dan masih banyak lagi. Karena saking multifungsinya, furniture meja tempat TV ini punya sebutan lain di masyarakat seperti rak TV, buffet TV, credenza TV, dan sebutan lain yang sebenarnya jika dilihat dari fungsi tetap sama.',
                'keywords' => ['meja tv', 'meja tv minimalis', 'rak tv minimalis', 'harga rak tv minimalis modern', 'meja tv minimalis modern termurah', 'meja tv minimalis modern', 'meja tv lunarea'],
            ],
            'meja-tulis' => [
                'deskripsi' => 'Meja tulis merupakan salah satu furniture wajib yang ada di rumah atau kantor. Sama seperti namanya, meja jenis ini dibuat secara khusus untuk meningkatkan produktivitas dan kenyamanan. Faktor inilah yang diharapkan dapat membuat seseorang bisa menyelesaikan pekerjaannya lebih efektif dan efisien. Desain meja kerja kantor ini juga ditentukan oleh kebutuhan. Keberagaman desain ini merupakan jawaban atas beragamnya kebutuhan setiap orang masing-masing.',
                'keywords' => ["meja kantor", "meja kerja kantor", "meja kantor minimalis", "harga meja kantor", "meja rapat kantor", "jual meja kantor", "meja meeting kantor", "harga meja kerja kantor", "meja kantor kayu", "jual meja kantor terdekat", 'meja tulis lunarea'],
            ],
            'meja-komputer' => [
                'deskripsi' => 'Kenapa Harus Beli Meja Kerja? Meja tulis merupakan salah satu furniture wajib yang ada di rumah atau kantor. Sama seperti namanya, meja jenis ini dibuat secara khusus untuk meningkatkan produktivitas dan kenyamanan. Faktor inilah yang diharapkan dapat membuat seseorang bisa menyelesaikan pekerjaannya lebih efektif dan efisien. Desain meja kerja kantor ini juga ditentukan oleh kebutuhan. Ada meja tulis dengan top table lurus tanpa ada ambalan tambahan, ada jenis meja kantor yang terkadang diberikan fitur tambahan seperti laci dan space kabinet tertutup di sisi kiri dan atau kanan bawah. Keberagaman desain ini merupakan jawaban atas beragamnya kebutuhan setiap orang masing-masing.',
                'keywords' => ['beli meja kerja', 'meja tulis', 'meja kerja kantor', 'meja kantor', 'meja kerja kayu', 'meja kerja minimalis', 'meja komputer lunarea'],
            ],
            'rak-sepatu' => [
                'deskripsi' => 'Apa itu Rak Sepatu? Furniture yang satu ini menjadi perabotan rumah tangga yang penting dan harus ada di rumah. Terlebih jika memiliki banyak koleksi sneaker yang cukup banyak dan berharga. Pada umumnya, lemari rak sepatu dibuat dari bahan kayu, besi atau logam, plastik, hingga bahan lainnya. Ukuran dan desainnya pun beragam, bergantung pada kebutuhan dan penempatannya. Semisal saja, untuk penempatan di area yang rentan dengan debu akan lebih baik jika memilih rak sepatu tertutup.',
                'keywords' => ['Rak Sepatu', 'lemari rak sepatu', 'rak sepatu tertutup', 'rak sepatu minimalis', 'rak sepatu minimalis tertutup', 'beli rak sepatu tertutup', 'Rak sepatu dari kayu', 'Beli Rak Sepatu', 'rak sepatu lunarea'],
            ],
            'rak-besi' => [
                'deskripsi' => 'Rak besi serbaguna merupakan salah satu solusi penyimpanan dengan kegunaan yang beragam. Material besi yang digunakan membuat jenis furniture ini mampu menahan beban berat lebih baik jika dibandingkan dengan material jenis lainnya. Selain itu, rak besi juga lebih mudah dipasang dan disesuaikan sesuai dengan kebutuhan. Material besi yang kokoh ini membuat umur penggunaan rak besi lebih lama sehingga cocok digunakan sebagai investasi jangka panjang. Rak besi hadir dengan berbagai model dengan ukuran dan desain berbeda yang memungkinkan bagi Kamu untuk memilih rak besi susun sesuai dengan kebutuhan dan preferensi masing-masing.',
                'keywords' => ['rak besi serbaguna', 'rak besi', 'rak besi susun', 'rak susun besi', 'rak besi susun', 'rak besi bertingkat', 'rak besi minimalis', 'harga rak besi', 'harga rak besi 4 susun', 'rak besi lunarea'],
            ],
            'rak-serbaguna' => [
                'deskripsi' => 'Apa Itu Rak Serbaguna? Dari sekian banyaknya peralatan rumah tangga, rak susun serbaguna jadi furniture yang harus ada untuk membuat barang-barang tersimpan dengan lebih terorganisir. Nah, karena fungsi utama inilah, Kamu akan menemukan berbagai model rak modern dan minimalis dengan spesifikasi yang berbeda pula tergantung dari kebutuhan masing-masing.',
                'keywords' => ['rak serbaguna', 'rak susun serbaguna', 'rak penyimpanan serbaguna', 'rak portable serbaguna', 'harga rak serbaguna', 'rak kayu serbaguna minimalis', 'rak bertingkat baru', 'rak serbaguna lunarea'],
            ],
            'kursi' => [
                'deskripsi' => 'Apa Itu Kursi Stainless? Kursi susun stainless merupakan salah satu pilihan favorit bagi banyak orang. Tidak hanya digunakan di kafe dan restoran, tetapi juga semakin bisa pula untuk di rumah-rumah pribadi. Desain yang sederhana membuat kursi ini cocok dalam berbagai kebutuhan yang membutuhkan banyak kursi di sebuah pertemuan besar. Maka dari itu, tak jarang pulang kursi kondangan ini bisa ditemui di acara pernikahan, rapat, pesta, dan lain sebagainya.',
                'keywords' => ['kursi stainless', 'kursi susun', 'kursi kondangan', 'kursi besi', 'kursi tumpuk', 'kursi pesta', 'kursi kantor', 'kursi kerja', 'kursi hajatan', 'kursi lunarea']
            ],
            'lemari-anak' => [
                'deskripsi' => 'Kenapa Harus Punya Lemari Kecil Buat Si Buah Hati? Moms, udah punya lemari buat buah hati belum? Nah kalau belum, yuk simak dulu alasannya kenapa Moms harus punya lemari kecil yang dikhususkan buat menyimpan baju-baju si buah hati. Seperti lemari pakaian pada umumnya, lemari pakaian kecil ini juga memiliki fungsi yang sama, hanya saja ukurannya yang lebih kecil menyesuaikan kebutuhan si kecil. Memisahkan pakaian anak di lemari pakaian kecil juga membuat Moms lebih mudah saat mencari dan menata baju-baju si buah hati loh! Apalagi kalau si kesayangan lagi aktif-aktifnya. Pasti akan repot kalau baju-baju si kecil bercampur dengan baju-baju yang bukan miliknya bukan? Dengan lemari pakaian kecil ini juga secara tidak langsung membuat anak bertanggung jawab dengan pakaiannya sendiri. Inilah saat yang tepat untuk membuat anak merasa memiliki dan merawat barang-barang miliknya dengan baik yang disimpan dengan baik pula di lemari baju kecil miliknya.',
                'keywords' => ['lemari kecil', 'lemari pakaian kecil', 'lemari baju kecil', 'lemari minimalis kecil', 'lemari baju minimalis kecil', 'lemari kayu kecil', 'lemari anak', 'lemari kecil kayu', 'harga lemari kayu 2 pintu kecil', 'lemari anak lunarea']
            ]
        ];

        $namaKategoriSeo = $subkategori ? ucwords(str_replace('-', ' ', (string) $subkategori)) : 'Semua Produk';
        $data = [
            'title' => $namaKategoriSeo,
            'produk' => $produk,
            'kategori' => $subkategori,
            'sort' => $sort,
            'page' => 1,
            'nama' => false,
            'semuaProduk' => $semuaproduk,
            'categoryImages' => $this->konstantaModel->getCategoryImages(),
        ];
        if ($subkategori) {
            $metaKategori = $meta[$subkategori] ?? null;
            if ($metaKategori) {
                $data['metaDeskripsi'] = $metaKategori['deskripsi'];
                $data['metaKeyword'] = implode(",", $metaKategori['keywords']);
            } else {
                $namaKategori = ucwords(str_replace('-', ' ', (string)$subkategori));
                $data['metaDeskripsi'] = 'Temukan pilihan produk ' . $namaKategori . ' terbaik dari Lunarea Furniture.';
                $data['metaKeyword'] = $namaKategori . ', furniture lunarea, lunarea furniture';
            }
        }
        return view('pages/all', $data);
    }
    public function allPage($page, $subkategori = false)
    {
        $pagination = (int)$page;
        $sort = $this->catalogSortKey((string) $this->request->getGet('sort'));
        $produkQuery = (new BarangModel())->where(['active' => '1']);
        $semuaProdukQuery = (new BarangModel())->where(['active' => '1']);
        if ($subkategori === 'diskon') {
            $produkQuery->where('diskon >', 0);
            $semuaProdukQuery->where('diskon >', 0);
        } elseif ($subkategori) {
            $produkQuery->where('subkategori', $subkategori);
            $semuaProdukQuery->where('subkategori', $subkategori);
        }
        $produkQuery = $this->applyCatalogSort($produkQuery, $sort);
        $produkQuery->select('id,nama,path,harga,diskon,varian,terjual,terjual_custom');
        if ($pagination > 1) {
            $hitungOffset = 20 * ($pagination - 1);
            $produk = $produkQuery->findAll(20, $hitungOffset);
        } else {
            $produk = $produkQuery->findAll(20, 0);
        }
        $semuaproduk = $semuaProdukQuery->countAllResults();
        $namaKategoriSeo = $subkategori ? ucwords(str_replace('-', ' ', (string) $subkategori)) : 'Semua Produk';
        $data = [
            'title' => $namaKategoriSeo . ((int) $page > 1 ? ' - Halaman ' . (int) $page : ''),
            'produk' => $produk,
            'kategori' => $subkategori,
            'sort' => $sort,
            'page' => $page,
            'nama' => false,
            'semuaProduk' => $semuaproduk,
            'categoryImages' => $this->konstantaModel->getCategoryImages()
        ];
        if ($subkategori) {
            $data['metaDeskripsi'] = 'Jelajahi koleksi ' . $namaKategoriSeo . ' dari Lunarea Furniture. Lihat pilihan produk dan informasi selengkapnya.';
        }
        return view('pages/all', $data);
    }
    private function catalogSortKey(string $sort): string
    {
        return in_array($sort, ['name_asc', 'price_desc', 'price_asc', 'newest'], true) ? $sort : '';
    }

    private function applyCatalogSort($query, string $sort)
    {
        switch ($sort) {
            case 'price_desc':
                return $query->orderBy('(harga * (100 - COALESCE(diskon, 0)) / 100)', 'DESC', false)->orderBy('nama', 'ASC');
            case 'price_asc':
                return $query->orderBy('(harga * (100 - COALESCE(diskon, 0)) / 100)', 'ASC', false)->orderBy('nama', 'ASC');
            case 'newest':
                return $query->orderBy('id', 'DESC');
            case 'name_asc':
            default:
                return $query->orderBy('nama', 'ASC');
        }
    }
    public function signup()
    {
        $redirect = $this->cleanRedirectTarget($this->request->getGet('redirect') ?: session()->getFlashdata('redirect'));
        $data = [
            'title' => 'Daftar',
            'redirect' => $redirect,
            'val' => [
                'val_nama' => session()->getFlashdata('val-nama'),
                'val_email' => session()->getFlashdata('val-email'),
                'val_sandi' => session()->getFlashdata('val-sandi'),
                'val_nohp' => session()->getFlashdata('val-nohp'),
                'val_kebijakan' => session()->getFlashdata('val-kebijakan'),
                'msg' => session()->getFlashdata('msg'),
                // 'val_alamat' => session()->getFlashdata('val-alamat'),
            ]
        ];
        return view('pages/signup', $data);
    }
    private function cleanRedirectTarget($target): string
    {
        $target = trim((string)$target);
        if ($target === '' || $target[0] !== '/' || strpos($target, '//') === 0 || preg_match('/^https?:\\/\\//i', $target)) {
            return '';
        }
        return $target;
    }
    public function kirimEmail()
    {
        $otp_number = [rand(0, 9), rand(0, 9), rand(0, 9), rand(0, 9), rand(0, 9), rand(0, 9)];
        $d = strtotime("+425 minutes");
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
        $waktu_otp_tanggal = date("d", $d) . " " . $bulan[date("m", $d) - 1] . " " . date("Y H:i:s", $d);

        $isinya = '
        <div style="width: 100%">
            <img
                src="https://lunareafurniture.com/imgvoucher/email/2"
                alt="banner"
                style="width: 100%; border-radius: 5px"
            />
        </div>
        <div style="height: 15px"></div>
        <div
            style="
                background-color: white;
                    padding-right: 20px;
                    padding-left: 20px;
                    padding-top: 20px;
                    padding-bottom: 20px;
                    border-radius: 10px;
                "
        >
            <table>
                <tbody>
                    <tr>
                        <td>
                            <span>Klaim Cashback Sebesar</span>
                            <span style="font-weight: 700"
                                >Rp. 25.000,00</span
                            >
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <span
                                >Dengan minimal belanja produk
                                lunarea senilai Rp
                                250.000,00</span
                            >
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <span
                                style="
                                    color: #8292b0;
                                    margin-bottom: 20px;
                                "
                                >**promo terbatas hanya untuk 30
                                pembeli pertama</span
                            >
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <div style="padding-top: 10px">
                                <a
                                    href="https://lunareafurniture.com/"
                                    style="
                                        text-decoration: none;
                                        color: white;
                                        background-color: {{THEME_PRIMARY}};
                                        padding-left: 20px;
                                        padding-right: 20px;
                                        padding-top: 10px;
                                        padding-bottom: 10px;
                                        border-radius: 7px;
                                        line-height: 40px;
                                        font-weight: 700;
                                    "
                                    >Belanja sekarang</a
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        ';
        $isinya = $this->applyThemeWarnaToEmailHtml($isinya);
        $email = session()->get('email');
        $this->kirimPesanEmail($email, 'Lunarea Store - Voucher Ulang Tahun', $isinya);
        return $this->response->setJSON(['succes' => true], false);
    }
    public function kirimOTP()
    {
        $email = strtolower(trim((string) session()->get('email')));
        $ipKey = 'lunarea-web-verification-resend-ip-' . hash('sha256', (string) $this->request->getIPAddress());
        $emailKey = 'lunarea-web-verification-resend-email-' . hash('sha256', $email);
        $throttler = service('throttler');
        if (!$throttler->check($ipKey, 6, 3600) || !$throttler->check($emailKey, 3, 3600)) {
            session()->setFlashdata('msg', 'Permintaan kode terlalu sering. Silakan tunggu sebelum mencoba lagi.');
            return redirect()->to('/verify');
        }
        try {
            $sent = (new \App\Services\Auth\CustomerRegistrationService())->resend($email);
        } catch (\Throwable $error) {
            log_message('error', 'Website verification resend failed: {type}', ['type' => get_class($error)]);
            $sent = false;
        }
        session()->setFlashdata('msg', $sent
            ? 'Kode verifikasi baru telah dikirim dan berlaku selama 10 menit.'
            : 'Kode belum dapat dikirim. Jika baru meminta kode, tunggu sebentar lalu coba lagi.');
        return redirect()->to('/verify');
    }
    public function actionSignupSalah()
    {
        session()->setFlashdata('msg', "Maaf, masih dalam masa perbaikan. Akan aktif kembali ketika pukul 07:30 WIB");
        return redirect()->to('/signup');
    }
    public function actionSignup()
    {
        $emailInput = $this->request->getPost('email');
        $rateIdentity = is_string($emailInput) ? $emailInput : '';
        if (!(new \App\Services\Auth\RegistrationAttemptLimiter())->allow((string) $this->request->getIPAddress(), $rateIdentity)) {
            session()->setFlashdata('msg', 'Terlalu banyak percobaan membuat akun. Coba lagi nanti.');
            return redirect()->to('/signup');
        }
        if ($captchaError = (new \App\Services\Auth\RecaptchaVerifier())->error($this->request->getPost('g-recaptcha-response'))) {
            session()->setFlashdata('msg', $captchaError);
            $target = $this->cleanRedirectTarget($this->request->getPost('redirect'));
            if ($target) session()->setFlashdata('redirect', $target);
            return redirect()->to('/signup');
        }
        $redirect = $this->cleanRedirectTarget($this->request->getPost('redirect'));

        if (!$this->validate([
            'nama' => [
                'rules' => 'required',
                'errors' => [
                    'required' => 'Nama lengkap harus diisi',
                ]
            ],
            'email' => [
                'rules' => 'required|is_unique[user.email]',
                'errors' => [
                    'required' => 'Email harus diisi',
                    'is_unique' => 'Email sudah terdaftar',
                ]
            ],
            'sandi' => [
                'rules' => 'required',
                'errors' => [
                    'required' => 'Sandi harus diisi'
                ]
            ],
            'nohp' => [
                'rules' => 'required',
                'errors' => [
                    'required' => 'Nomor handphone harus diisi'
                ]
            ],
            'persetujuan_kebijakan' => [
                'rules' => 'required|in_list[1]',
                'errors' => [
                    'required' => 'Baca dan setujui Syarat & Ketentuan serta Kebijakan Privasi sebelum membuat akun.',
                    'in_list' => 'Persetujuan kebijakan belum valid. Silakan baca kedua dokumen dan setujui kembali.',
                ]
            ],
        ])) {
            $validation = \Config\Services::validation();
            session()->setFlashdata('val-nama', $validation->getError('nama'));
            session()->setFlashdata('val-nohp', $validation->getError('nohp'));
            session()->setFlashdata('val-kebijakan', $validation->getError('persetujuan_kebijakan'));
            session()->setFlashdata('val-email', $validation->getError('email'));
            session()->setFlashdata('val-sandi', $validation->getError('sandi'));
            session()->setFlashdata('val-nohp', $validation->getError('nohp'));
            // session()->setFlashdata('val-alamat', $validation->getError('alamat'));
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/signup')->withInput();
        }

        $normalizedPhone = (new \App\Services\Auth\IndonesianMobileNumber())->normalize((string) $this->request->getPost('nohp'));
        if ($normalizedPhone === null) {
            session()->setFlashdata('val-nohp', 'Masukkan nomor seluler Indonesia yang valid, contoh 081234567890 atau +6281234567890.');
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/signup')->withInput();
        }

        if ((new \App\Services\Auth\DisposableEmailPolicy())->isBlocked((string) $this->request->getPost('email'))) {
            session()->setFlashdata('val-email', 'Gunakan alamat email permanen yang dapat Anda akses.');
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/signup')->withInput();
        }

        $emailUser = strtolower(trim((string) $this->request->getPost('email')));
        $password = (string) $this->request->getPost('sandi');
        try {
            $registration = (new \App\Services\Auth\CustomerRegistrationService())->register(
                (string) $this->request->getPost('nama'), $emailUser, $password, $password, $normalizedPhone
            );
        } catch (\DomainException $error) {
            session()->setFlashdata('msg', $error->getMessage());
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/signup')->withInput();
        } catch (\Throwable $error) {
            log_message('error', 'Website customer registration failed: {type}', ['type' => get_class($error)]);
            session()->setFlashdata('msg', 'Pendaftaran sedang terganggu. Silakan coba lagi nanti.');
            return redirect()->to('/signup')->withInput();
        }
        session()->regenerate(true);
        session()->set(['email' => $emailUser, 'active' => '0', 'isLogin' => true]);
        if ($redirect) session()->set('redirect_after_verify', $redirect);
        session()->setFlashdata('msg', $registration['email_sent']
            ? 'Kode verifikasi telah dikirim dan berlaku selama 10 menit.'
            : 'Akun menunggu verifikasi. Gunakan kirim ulang kode setelah jeda yang ditentukan.');
        return redirect()->to('/verify');
    }
    public function verify()
    {
        $waktuExpire = $this->userModel->getUser(session()->get('email'))['waktu_otp'];
        $waktuCurr = time();
        $waktuSelisih = $waktuExpire - $waktuCurr;
        $expired = $waktuSelisih <= 0;
        // Keep the resend link unavailable for 60 seconds after a code is issued.
        $resendAvailableAt = max(0, (int) $waktuExpire - 540);
        $waktu = $expired ? '00:00' : date("i:s", $waktuSelisih);
        $data = [
            'title' => 'Verifikasi',
            'val' => [
                'msg' => session()->getFlashdata('msg'),
                'val_verify' => session()->getFlashdata('val_verify')
            ],
            'waktu' => $waktu,
            'expired' => $expired,
            'resendAvailableAt' => $resendAvailableAt,
            'resendWaitSeconds' => max(0, $resendAvailableAt - $waktuCurr),
            // Send an absolute Unix timestamp to the browser; parsing a server-local
            // datetime string in the visitor's timezone can make the timer start expired.
            'waktuExp' => (int) $waktuExpire,
            'waktuCurr' => date("Y-m-d H:i:s", $waktuCurr)
        ];
        return view('pages/verify', $data);
    }
    public function actionVerify()
    {
        $otp1 = $this->request->getVar("otp1");
        $otp2 = $this->request->getVar("otp2");
        $otp3 = $this->request->getVar("otp3");
        $otp4 = $this->request->getVar("otp4");
        $otp5 = $this->request->getVar("otp5");
        $otp6 = $this->request->getVar("otp6");
        $otp = $otp1 . $otp2 . $otp3 . $otp4 . $otp5 . $otp6;
        $email = session()->get("email");
        $getUser = $this->userModel->getUser($email);
        if ($otp != $getUser['otp']) {
            session()->setFlashdata('val_verify', "OTP salah");
            return redirect()->to("/verify");
        }
        $waktu_otp = time();
        if ($waktu_otp > (int)$getUser['waktu_otp']) {
            session()->setFlashdata('msg', "OTP telah berakhir. Minta kirim ulang<br>dibawah untuk mendapatkan kembali");
            return redirect()->to("/verify");
        }

        $getPembeli = $this->pembeliModel->getPembeli($email);
        $ses_data = [
            'active' => '1',
            'email' => $getUser['email'],
            'role' => $getUser['role'],
            'nama' => $getPembeli['nama'],
            'tgl_lahir' => $getPembeli['tgl_lahir'],
            'alamat' => json_decode($getPembeli['alamat'], true),
            'nohp' => $getPembeli['nohp'],
            'wishlist' => json_decode($getPembeli['wishlist'], true),
            'keranjang' => json_decode($getPembeli['keranjang'], true),
            'transaksi' => json_decode($getPembeli['transaksi'], true),
            'tier' => json_decode($getPembeli['tier'], true),
            'isLogin' => true,
            'poin' => json_decode($getPembeli['poin'], true),
            'foto' => $getPembeli['foto']
        ];
        $this->userModel->where('email', $email)->set([
            'active' => '1',
            'otp' => '0',
            'waktu_otp' => '0'
        ])->update();
        session()->set($ses_data);
        $redirectAfterVerify = $this->cleanRedirectTarget(session()->get('redirect_after_verify'));
        if ($redirectAfterVerify) {
            session()->remove('redirect_after_verify');
            return redirect()->to("/hapuslocalstorage/" . base64_encode($redirectAfterVerify));
        }
        return redirect()->to('/verify/url/redirect/success');
    }
    public function verifyUrl($code)
    {
        $email = session()->get('email');
        $getUser = $this->userModel->getUser($email);
        $d = time();

        if (base64_decode($code) != $getUser['otp'] || $d > (int)$getUser['waktu_otp']) {
            return redirect()->to('/verify/url/redirect/fail');
        }
        $getPembeli = $this->pembeliModel->getPembeli($email);
        $ses_data = [
            'active' => '1',
            'email' => $getUser['email'],
            'role' => $getUser['role'],
            'nama' => $getPembeli['nama'],
            'tgl_lahir' => $getPembeli['tgl_lahir'],
            'alamat' => json_decode($getPembeli['alamat'], true),
            'nohp' => $getPembeli['nohp'],
            'wishlist' => json_decode($getPembeli['wishlist'], true),
            'keranjang' => json_decode($getPembeli['keranjang'], true),
            'transaksi' => json_decode($getPembeli['transaksi'], true),
            'tier' => json_decode($getPembeli['tier'], true),
            'isLogin' => true,
            'poin' => json_decode($getPembeli['poin'], true),
            'foto' => $getPembeli['foto']
        ];
        $this->userModel->where('email', $email)->set([
            'active' => '1',
            'otp' => '0',
            'waktu_otp' => '0'
        ])->update();
        session()->set($ses_data);
        $redirectAfterVerify = $this->cleanRedirectTarget(session()->get('redirect_after_verify'));
        if ($redirectAfterVerify) {
            session()->remove('redirect_after_verify');
            return redirect()->to("/hapuslocalstorage/" . base64_encode($redirectAfterVerify));
        }
        return redirect()->to('/verify/url/redirect/success');
    }
    public function verifyUrlRedirect($status)
    {
        switch ($status) {
            case 'success':
                $datanya = [
                    'icon' => 'check',
                    'judul1' => 'Selamat!',
                    'judul2' => 'Akun kamu telah terverifikasi',
                    'isi' => 'Nikmati promo spesial yang dibuat hanya untuk Kamu!'
                ];
                session()->setFlashdata('msg_active', true);
                break;
            case 'fail':
                $datanya = [
                    'icon' => 'close',
                    'judul1' => 'Verifikasi Gagal!',
                    'judul2' => '',
                    'isi' => 'Terjadi kesalahan pada proses verifikasi'
                ];
                break;
            default:
                return redirect()->to('/verify');
                break;
        }
        $data = [
            'title' => 'Verify Redirect',
            'datanya' => $datanya,
            'status' => $status
        ];
        return view('pages/verifyUrl', $data);
    }
    public function login()
    {
        $redirect = $this->cleanRedirectTarget($this->request->getGet('redirect') ?: session()->getFlashdata('redirect'));
        if ($redirect) {
            $existingMsg = session()->getFlashdata('msg');
            session()->setFlashdata('msg', $existingMsg ?: 'Silakan masuk atau daftar akun untuk melanjutkan pembelian.');
        }
        $data = [
            'title' => 'Masuk',
            'redirect' => $redirect,
            'mfaPending' => is_array(session()->get('pending_customer_mfa'))
                && (int)(session()->get('pending_customer_mfa')['expires_at'] ?? 0) >= time(),
            'val' => [
                'msg' => session()->getFlashdata('msg'),
                'val_email' => session()->getFlashdata('val-email'),
                'val_sandi' => session()->getFlashdata('val-sandi'),
                'isiEmail' => session()->getFlashdata('isiEmail'),
            ]
        ];
        return view('pages/login', $data);
    }

    private function googleOAuthConfig(): array
    {
        return [
            'client_id' => trim((string)env('GOOGLE_CLIENT_ID', '')),
            'client_secret' => trim((string)env('GOOGLE_CLIENT_SECRET', '')),
            'redirect_uri' => trim((string)env('GOOGLE_REDIRECT_URI', site_url('auth/google/callback'))),
        ];
    }

    private function httpJsonRequest(string $url, array $options = []): array
    {
        $curl = curl_init();
        curl_setopt_array($curl, $options + [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $response = curl_exec($curl);
        $error = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        $json = json_decode((string)$response, true);
        return [
            'ok' => !$error && $statusCode >= 200 && $statusCode < 300 && is_array($json),
            'status' => $statusCode,
            'error' => $error,
            'body' => is_array($json) ? $json : [],
            'raw' => (string)$response,
        ];
    }

    public function googleLogin()
    {
        $redirect = $this->cleanRedirectTarget($this->request->getGet('redirect'));
        $config = $this->googleOAuthConfig();
        if ($config['client_id'] === '' || $config['client_secret'] === '' || $config['redirect_uri'] === '') {
            session()->setFlashdata('msg', 'Login Google belum dikonfigurasi.');
            return redirect()->to('/login' . ($redirect ? '?redirect=' . rawurlencode($redirect) : ''));
        }

        $state = bin2hex(random_bytes(24));
        session()->set('google_oauth_state', $state);
        session()->set('google_oauth_redirect', $redirect);

        $query = http_build_query([
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'access_type' => 'online',
            'prompt' => 'select_account',
        ]);

        return redirect()->to('https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    }

    private function createGoogleCustomerIfNeeded(array $googleUser): array
    {
        $email = strtolower(trim((string)($googleUser['email'] ?? '')));
        $name = trim((string)($googleUser['name'] ?? 'Customer Lunarea'));
        $googleId = (string)($googleUser['sub'] ?? '');
        $picture = (string)($googleUser['picture'] ?? '/imguser/ZGVmYXVsdA==');

        $user = $this->userModel->getUser($email);
        if ($user && (string)($user['role'] ?? '') === '0'
            && (new \App\Services\Auth\CustomerAccountSuspensions())->isSuspended((string)$user['email'])) {
            return $user;
        }
        if (!$user) {
            $this->userModel->insert([
                'email' => $email,
                'sandi' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'role' => '0',
                'otp' => '0',
                'active' => '1',
                'waktu_otp' => '0',
                'google_id' => $googleId,
                'auth_provider' => 'google',
                'registration_method' => 'google',
                'registered_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pembeliModel->insert([
                'nama' => $name ?: $email,
                'email_user' => $email,
                'nohp' => '',
                'alamat' => json_encode([]),
                'wishlist' => json_encode([]),
                'keranjang' => json_encode([]),
                'transaksi' => json_encode([]),
                'poin' => json_encode([]),
                'tier' => json_encode(['label' => 'bronze', 'data' => []]),
                'foto' => $picture ?: '/imguser/ZGVmYXVsdA==',
            ]);

            $vouchers = $this->voucherModel->where(['active' => true])->findAll();
            $counter = 0;
            $waktuCurrYmd = date("Y-m-d", strtotime("+7 Hours"));
            foreach ($vouchers as $v) {
                $kadaluarsa = null;
                $waktuCurr = (string)strtotime("+7 Hours") + (string)$counter;
                if ($v['durasi']) {
                    $kadaluarsa = date("Y-m-d", strtotime($v['durasi'], strtotime($waktuCurrYmd)));
                }
                if ($v['auto_claimed']) {
                    $this->voucherClaimedModel->insert([
                        'id' => $this->nextVoucherClaimedId($counter),
                        'id_voucher' => $v['id'],
                        'kadaluarsa' => $kadaluarsa,
                        'email_user' => $email,
                        'active' => true
                    ]);
                }
                $counter++;
            }
            $user = $this->userModel->getUser($email);
        } else {
            $this->userModel->where('email', $email)->set([
                'google_id' => $googleId ?: ($user['google_id'] ?? ''),
                'active' => '1',
            ])->update();
            $pembeli = $this->pembeliModel->getPembeli($email);
            if (!$pembeli) {
                $this->pembeliModel->insert([
                    'nama' => $name ?: $email,
                    'email_user' => $email,
                    'nohp' => '',
                    'alamat' => json_encode([]),
                    'wishlist' => json_encode([]),
                    'keranjang' => json_encode([]),
                    'transaksi' => json_encode([]),
                    'poin' => json_encode([]),
                    'tier' => json_encode(['label' => 'bronze', 'data' => []]),
                    'foto' => $picture ?: '/imguser/ZGVmYXVsdA==',
                ]);
            } elseif (!empty($picture) && (($pembeli['foto'] ?? '') === '' || ($pembeli['foto'] ?? '') === '/imguser/ZGVmYXVsdA==')) {
                $this->pembeliModel->where('email_user', $email)->set(['foto' => $picture])->update();
            }
            $user = $this->userModel->getUser($email);
        }

        return $user ?: [];
    }

    private function loginUserSession(array $user): bool
    {
        session()->regenerate(true);
        if (($user['role'] ?? '') === '0') {
            $getPembeli = $this->pembeliModel->getPembeli($user['email']);
            if (!$getPembeli) return false;
            session()->set([
                'active' => '1',
                'email' => $user['email'],
                'role' => $user['role'],
                'nama' => $getPembeli['nama'],
                'tgl_lahir' => $getPembeli['tgl_lahir'],
                'alamat' => json_decode($getPembeli['alamat'], true) ?: [],
                'nohp' => $getPembeli['nohp'],
                'wishlist' => json_decode($getPembeli['wishlist'], true) ?: [],
                'keranjang' => json_decode($getPembeli['keranjang'], true) ?: [],
                'transaksi' => json_decode($getPembeli['transaksi'], true) ?: [],
                'tier' => json_decode($getPembeli['tier'], true) ?: ['label' => 'bronze', 'data' => []],
                'isLogin' => true,
                'poin' => json_decode($getPembeli['poin'], true) ?: [],
                'foto' => $getPembeli['foto']
            ]);
        } else {
            session()->set([
                'active' => '1',
                'email' => $user['email'],
                'role' => $user['role'],
                'isLogin' => true
            ]);
        }
        session()->set('password_session_version', (new \App\Services\Auth\PasswordSessionVersions())->current((string)$user['email']));
        return true;
    }

    /** Require the same account MFA challenge for browser password and federated sign-ins. */
    private function beginWebsiteMfa(array $user, ?string $redirect, string $provider)
    {
        if ((string)($user['role'] ?? '') !== '0' || (string)($user['active'] ?? '') !== '1') return null;
        $challenge = (new \App\Services\Auth\CustomerTotpMfa())->beginLogin((string)$user['email'], $provider);
        if ($challenge === null) return null;

        session()->regenerate(true);
        session()->remove(['isLogin', 'email', 'role', 'active', 'password_session_version']);
        session()->set('pending_customer_mfa', [
            'token' => $challenge['challenge_token'],
            'email' => (string)$user['email'],
            'redirect' => $this->cleanRedirectTarget($redirect),
            'expires_at' => time() + (int)$challenge['expires_in'],
        ]);
        session()->setFlashdata('msg', 'Masukkan kode verifikasi dua langkah untuk melanjutkan.');
        return redirect()->to('/login');
    }

    public function completeWebsiteMfa()
    {
        $pending = session()->get('pending_customer_mfa');
        if (!is_array($pending) || empty($pending['token']) || empty($pending['email'])
            || (int)($pending['expires_at'] ?? 0) < time()) {
            session()->remove('pending_customer_mfa');
            session()->setFlashdata('msg', 'Sesi verifikasi berakhir. Silakan masuk kembali.');
            return redirect()->to('/login');
        }

        $throttler = service('throttler');
        $ipKey = hash('sha256', (string)$this->request->getIPAddress());
        $accountKey = hash('sha256', strtolower((string)$pending['email']));
        if (!$throttler->check('web-mfa-ip-' . $ipKey, 10, 900)
            || !$throttler->check('web-mfa-account-' . $accountKey, 5, 900)) {
            session()->setFlashdata('msg', 'Terlalu banyak percobaan. Silakan coba lagi nanti.');
            return redirect()->to('/login');
        }

        try {
            $result = (new \App\Services\Auth\CustomerTotpMfa())->completeLogin(
                (string)$pending['token'], (string)$this->request->getPost('verification_code')
            );
            if (strcasecmp((string)$result['email'], (string)$pending['email']) !== 0) {
                throw new \DomainException('Verifikasi dua langkah gagal. Silakan masuk kembali.');
            }
            $user = $this->userModel->getUser((string)$result['email']);
            if (!$user || (string)($user['role'] ?? '') !== '0' || (string)($user['active'] ?? '') !== '1') {
                throw new \DomainException('Akun tidak dapat melanjutkan proses masuk.');
            }
            if ((new \App\Services\Auth\CustomerAccountSuspensions())->isSuspended((string)$user['email'])) {
                session()->remove('pending_customer_mfa');
                session()->setFlashdata('msg', 'Akun sedang dibatasi. Hubungi layanan pelanggan.');
                return redirect()->to('/akun-dibatasi');
            }
            $redirect = $this->cleanRedirectTarget($pending['redirect'] ?? null);
            session()->remove('pending_customer_mfa');
            if (!$this->loginUserSession($user)) throw new \RuntimeException('Customer session could not be created.');
            $this->prepareLoginVoucherNotification((string)$user['email']);
            session()->setFlashdata('msg', 'Berhasil masuk.');
            return redirect()->to('/hapuslocalstorage/' . base64_encode($redirect ?: '/'));
        } catch (\DomainException $e) {
            session()->setFlashdata('msg', $e->getMessage());
        } catch (\Throwable $e) {
            log_message('error', 'Website MFA completion failed: ' . get_class($e));
            session()->setFlashdata('msg', 'Verifikasi belum dapat diproses. Coba lagi nanti.');
        }
        return redirect()->to('/login');
    }

    private function nextVoucherClaimedId(int $offset = 0): string
    {
        $id = (int)strtotime('+7 Hours') + $offset;
        while ($this->voucherClaimedModel->find((string)$id)) {
            $id++;
        }
        return (string)$id;
    }

    private function claimMissingAutoVouchersForEmail(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || $email === 'tamu') return;

        $claimedRows = $this->voucherClaimedModel->where(['email_user' => $email])->findAll();
        $claimedVoucherIds = array_map('strval', array_column($claimedRows, 'id_voucher'));
        $autoVouchers = $this->voucherModel->where(['active' => true, 'auto_claimed' => true])->findAll();
        $counter = 0;
        $waktuCurrYmd = date('Y-m-d', strtotime('+7 Hours'));

        foreach ($autoVouchers as $voucher) {
            if (in_array((string)$voucher['id'], $claimedVoucherIds, true)) continue;
            if (!$this->voucherModel->getVoucher($voucher['id'])) continue;

            $kadaluarsa = null;
            if (!empty($voucher['durasi'])) {
                $kadaluarsa = date('Y-m-d', strtotime($voucher['durasi'], strtotime($waktuCurrYmd)));
            }

            $this->voucherClaimedModel->insert([
                'id' => $this->nextVoucherClaimedId($counter),
                'id_voucher' => $voucher['id'],
                'kadaluarsa' => $kadaluarsa,
                'email_user' => $email,
                'active' => true,
            ]);
            $claimedVoucherIds[] = (string)$voucher['id'];
            $counter++;
        }
    }

    private function buildVoucherNotificationForEmail(string $email): array
    {
        $email = strtolower(trim($email));
        $voucherClaimed = $this->getUsableClaimedVouchersForEmail($email);

        $voucherFilter = [];
        foreach ($this->voucherModel->getVoucher() as $voucher) {
            $codes = json_decode($voucher['code'] ?? '[]', true);
            if (!is_array($codes)) $codes = [];
            foreach ($codes as $index => $codeRow) {
                if (($codeRow['email_user'] ?? '') !== $email) continue;
                $dataVoucher = $voucher;
                $dataVoucher['index'] = $index;
                $dataVoucher['code'] = $codes;
                $voucherFilter[] = $dataVoucher;
            }
        }

        return [
            'voucherClaimed' => array_values($voucherClaimed),
            'voucherNoClaimed' => $voucherFilter,
            'codeRedeem' => $this->voucherRedeemModel->getVoucher(),
        ];
    }

    private function prepareLoginVoucherNotification(string $email): void
    {
        $notifVoucher = $this->buildVoucherNotificationForEmail($email);
        session()->setFlashdata('msg_event', $notifVoucher);
        if (count($notifVoucher['voucherClaimed']) > 0) {
            session()->set('voucher', $notifVoucher['voucherClaimed'][0]['id']);
        } else {
            session()->remove('voucher');
        }
    }

    public function googleCallback()
    {
        $state = (string)$this->request->getGet('state');
        $code = (string)$this->request->getGet('code');
        $savedState = (string)session()->get('google_oauth_state');
        $redirect = $this->cleanRedirectTarget(session()->get('google_oauth_redirect'));
        session()->remove(['google_oauth_state', 'google_oauth_redirect']);

        if ($state === '' || $code === '' || !hash_equals($savedState, $state)) {
            session()->setFlashdata('msg', 'Login Google gagal. Silakan coba lagi.');
            return redirect()->to('/login' . ($redirect ? '?redirect=' . rawurlencode($redirect) : ''));
        }

        $config = $this->googleOAuthConfig();
        $tokenResponse = $this->httpJsonRequest('https://oauth2.googleapis.com/token', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect_uri'],
                'grant_type' => 'authorization_code',
            ]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);

        $accessToken = (string)($tokenResponse['body']['access_token'] ?? '');
        if (!$tokenResponse['ok'] || $accessToken === '') {
            log_message('error', 'Google token exchange failed. HTTP {status}. Error: {error}. Body: {body}', [
                'status' => $tokenResponse['status'],
                'error' => $tokenResponse['error'],
                'body' => $tokenResponse['raw'],
            ]);
            session()->setFlashdata('msg', 'Login Google gagal mengambil token.');
            return redirect()->to('/login' . ($redirect ? '?redirect=' . rawurlencode($redirect) : ''));
        }

        $userResponse = $this->httpJsonRequest('https://www.googleapis.com/oauth2/v3/userinfo', [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        ]);
        $googleUser = $userResponse['body'];
        $email = strtolower(trim((string)($googleUser['email'] ?? '')));
        if (!$userResponse['ok'] || $email === '' || empty($googleUser['email_verified'])) {
            session()->setFlashdata('msg', 'Email Google belum valid atau belum terverifikasi.');
            return redirect()->to('/login' . ($redirect ? '?redirect=' . rawurlencode($redirect) : ''));
        }

        $user = $this->createGoogleCustomerIfNeeded($googleUser);
        if ($user && (string)($user['role'] ?? '') === '0') {
            try {
                $suspensions = new \App\Services\Auth\CustomerAccountSuspensions();
                if ($suspensions->isSuspended((string)$user['email'])) {
                    session()->setFlashdata('msg', $suspensions->userMessage((string)$user['email']));
                    return redirect()->to('/akun-dibatasi');
                }
            } catch (\Throwable $e) {
                log_message('error', 'Website Google suspension check failed: ' . get_class($e));
                session()->setFlashdata('msg', 'Status akun belum dapat diperiksa. Coba lagi nanti.');
                return redirect()->to('/login');
            }
        }
        try {
            if ($user && ($mfaResponse = $this->beginWebsiteMfa($user, $redirect, 'Google')) !== null) return $mfaResponse;
        } catch (\Throwable $e) {
            log_message('error', 'Website Google MFA check failed: ' . get_class($e));
            session()->setFlashdata('msg', 'Verifikasi keamanan belum tersedia. Coba lagi nanti.');
            return redirect()->to('/login');
        }
        if (!$user || !$this->loginUserSession($user)) {
            session()->setFlashdata('msg', 'Login Google gagal membuat sesi akun.');
            return redirect()->to('/login' . ($redirect ? '?redirect=' . rawurlencode($redirect) : ''));
        }

        if (($user['role'] ?? '') === '0') {
            $this->prepareLoginVoucherNotification((string)$user['email']);
        }

        session()->setFlashdata('msg', 'Berhasil masuk dengan Google.');
        $defaultRedirect = (string)($user['role'] ?? '0') === '1' ? '/admin/dashboard' : '/';
        return redirect()->to("/hapuslocalstorage/" . base64_encode($redirect ?: $defaultRedirect));
    }
    public function actionLoginSalah()
    {
        session()->setFlashdata('msg', "Maaf, masih dalam masa perbaikan. Akan aktif kembali ketika pukul 07:30 WIB");
        return redirect()->to('/login');
    }
    public function actionLogin()
    {
        $loginInput = $this->request->getPost('email');
        $rateIdentity = is_string($loginInput) ? $loginInput : '';
        if (!$this->allowPublicFormAttempt('login', $rateIdentity, 10, 5, 900)) {
            session()->setFlashdata('msg', 'Terlalu banyak percobaan masuk. Coba lagi beberapa menit.');
            return redirect()->to('/login');
        }
        if ($captchaError = (new \App\Services\Auth\RecaptchaVerifier())->error($this->request->getPost('g-recaptcha-response'))) {
            session()->setFlashdata('msg', $captchaError);
            $target = $this->cleanRedirectTarget($this->request->getPost('redirect'));
            if ($target) session()->setFlashdata('redirect', $target);
            return redirect()->to('/login');
        }
        $redirect = $this->cleanRedirectTarget($this->request->getPost('redirect'));
        $postEmail = $this->request->getPost('email');
        $postPassword = $this->request->getPost('sandi');
        $credentials = [
            'email' => is_string($postEmail) ? trim($postEmail) : '',
            'sandi' => is_string($postPassword) ? $postPassword : '',
        ];
        $isEmail = strpos($credentials['email'], '@') !== false;
        if (!$this->validateData($credentials, [
            'email' => [
                'rules' => $isEmail ? 'required|valid_email|max_length[254]' : 'required|regex_match[/^[A-Za-z][A-Za-z0-9_]{2,29}$/D]',
                'errors' => [
                    'required' => 'Email atau username harus diisi',
                    'valid_email' => 'Format email belum sesuai',
                    'regex_match' => 'Format username belum sesuai',
                    'max_length' => 'Email terlalu panjang'
                ]
            ],
            'sandi' => [
                'rules' => 'required',
                'errors' => [
                    'required' => 'Sandi harus diisi'
                ]
            ]
        ])) {
            $validation = \Config\Services::validation();
            session()->setFlashdata('val-email', $validation->getError('email'));
            session()->setFlashdata('val-sandi', $validation->getError('sandi'));
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            session()->setFlashdata('isiEmail', $credentials['email']);
            return redirect()->to('/login');
        }

        $email = $credentials['email'];
        $sandi = $credentials['sandi'];
        $getUser = $isEmail ? $this->userModel->getUser($email) : $this->userModel->getUserByUsername($email);

        if (!$getUser) {
            session()->setFlashdata('msg', 'Email/username atau sandi tidak sesuai.');
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/login');
        }
        $authSandi = password_verify($sandi, (string)($getUser['sandi'] ?? ''));
        if (!$authSandi) {
            session()->setFlashdata('msg', 'Email/username atau sandi tidak sesuai.');
            session()->setFlashdata('isiEmail', $email);
            if ($redirect) session()->setFlashdata('redirect', $redirect);
            return redirect()->to('/login');
        }
        if ((string)($getUser['role'] ?? '') === '0') {
            try {
                $suspensions = new \App\Services\Auth\CustomerAccountSuspensions();
                if ($suspensions->isSuspended((string)$getUser['email'])) {
                    session()->setFlashdata('msg', $suspensions->userMessage((string)$getUser['email']));
                    return redirect()->to('/akun-dibatasi');
                }
            } catch (\Throwable $e) {
                log_message('error', 'Website password suspension check failed: ' . get_class($e));
                session()->setFlashdata('msg', 'Status akun belum dapat diperiksa. Coba lagi nanti.');
                return redirect()->to('/login');
            }
        }
        // Only verified credentials can establish an authenticated session.
        $email = (string)$getUser['email'];
        session()->regenerate(true);
        session()->set('password_session_version', (new \App\Services\Auth\PasswordSessionVersions())->current($email));
        if ($getUser['active'] == '0') {
            $ses_data = [
                'email' => $getUser['email'],
                'active' => '0',
                'isLogin' => true
            ];
            session()->set($ses_data);
            if ($redirect) session()->set('redirect_after_verify', $redirect);
            session()->setFlashdata('msg', "Email " . $email . " perlu diverifikasi");
            return redirect()->to('/verify');
        }

        try {
            if (($mfaResponse = $this->beginWebsiteMfa($getUser, $redirect, 'Website')) !== null) return $mfaResponse;
        } catch (\Throwable $e) {
            log_message('error', 'Website password MFA check failed: ' . get_class($e));
            session()->setFlashdata('msg', 'Verifikasi keamanan belum tersedia. Coba lagi nanti.');
            return redirect()->to('/login');
        }

        //munculin notif ada voucher/promo
        $voucherClaimedBaru = $this->getUsableClaimedVouchersForEmail($email);
        $voucher = $this->voucherModel->getVoucher();
        $voucherFilter = [];
        foreach ($voucher as  $v) {
            $code = json_decode($v['code'] ?? '[]', true);
            if (!is_array($code)) $code = [];
            foreach ($code as $ind_c => $c) {
                $data_v = $v;
                $data_v['index'] = $ind_c;
                $data_v['code'] = $code;
                if ($c['email_user'] == $email) {
                    array_push($voucherFilter, $data_v);
                }
            }
        }
        $codeRedeem = $this->voucherRedeemModel->getVoucher();
        $notifVoucher = [
            'voucherClaimed' => $voucherClaimedBaru,
            'voucherNoClaimed' => $voucherFilter,
            'codeRedeem' => $codeRedeem
        ];
        // dd($notifVoucher);
        session()->setFlashdata('msg_event', $notifVoucher);
        if (count($voucherClaimedBaru) > 0) session()->set('voucher', $voucherClaimedBaru[0]['id']);

        if ($getUser['role'] == '0') {
            $getPembeli = $this->pembeliModel->getPembeli($email);
            $poin = json_decode($getPembeli['poin'], true);
            if (count($poin) > 0) {
                //dicek apakah ada poin yg kadaluarsa, klo ada maka dihapus dr table pembali dan insert tabel point history
                $waktuCurr = strtotime("+7 Hours");
                $waktuCurrYmd = strtotime(date("Y-m-d", $waktuCurr));
                $apakahAda = false;
                foreach ($poin as $ind_p => $p) {
                    $waktuExpire = strtotime($p['kadaluarsa']);
                    if ($waktuCurrYmd > $waktuExpire) {
                        $this->pointHistoryModel->insert([
                            'id' => $waktuCurr,
                            'label' => 'kadaluarsa',
                            'nominal' => ((int)$p['nominal']) * (-1),
                            'keterangan' => 'Point telah kadaluarsa',
                            'tanggal' => $p['kadaluarsa'],
                            'email_user' => $getUser['email']
                        ]);
                        unset($poin[$ind_p]);
                        $apakahAda = true;
                    }
                }
                if ($apakahAda) {
                    $poin = array_values($poin);
                    $this->pembeliModel->where(['email_user' => $getUser['email']])->set(['poin' => json_encode($poin)])->update();
                }
            }
            $ses_data = [
                'active' => '1',
                'email' => $getUser['email'],
                'role' => $getUser['role'],
                'admin_role' => null,
                'admin_permissions' => [],
                'nama' => $getPembeli['nama'],
                'tgl_lahir' => $getPembeli['tgl_lahir'],
                'alamat' => json_decode($getPembeli['alamat'], true),
                'nohp' => $getPembeli['nohp'],
                'wishlist' => json_decode($getPembeli['wishlist'], true),
                'keranjang' => json_decode($getPembeli['keranjang'], true),
                'transaksi' => json_decode($getPembeli['transaksi'], true),
                'tier' => json_decode($getPembeli['tier'], true),
                'isLogin' => true,
                'poin' => $poin,
                'foto' => $getPembeli['foto']
            ];
            session()->set($ses_data);

            $cekSubmitEmail = $this->submitEmailModel->getEmail($email);
            if ($cekSubmitEmail) session()->set('submitEmail', true);
        } else {
            $adminRole = \App\Services\Auth\AdminPermissions::normalizeRole($getUser['admin_role'] ?? 'ADMIN');
            $staffProfile = $this->pembeliModel->getPembeli($getUser['email']) ?: [];
            $ses_data = [
                'active' => '1',
                'email' => $getUser['email'],
                'role' => $getUser['role'],
                'admin_role' => $adminRole,
                'admin_permissions' => \App\Services\Auth\AdminPermissions::loadCustomPermissions($adminRole),
                'nama' => trim((string)($getUser['display_name'] ?? '')) ?: (string)($staffProfile['nama'] ?? ''),
                'nohp' => trim((string)($getUser['phone'] ?? '')) ?: (string)($staffProfile['nohp'] ?? ''),
                'foto' => (string)($staffProfile['foto'] ?? '/imguser/ZGVmYXVsdA=='),
                'isLogin' => true
            ];
            session()->set($ses_data);
        }
        $defaultRedirect = (string)($getUser['role'] ?? '0') === '1' ? '/admin/dashboard' : '/';
        return redirect()->to("/hapuslocalstorage/" . base64_encode($redirect ?: $defaultRedirect));
    }
    public function actionLoginTamuSalah($id_barang = false, $varian = false, $index_gambar = false)
    {
        session()->setFlashdata('msg', "Maaf, masih dalam masa perbaikan. Akan aktif kembali ketika pukul 07:30 WIB");
        return redirect()->to('/login');
    }
    public function actionLoginTamu($id_barang = false, $varian = false, $index_gambar = false, $redirect = false)
    {
        session()->setFlashdata('msg', 'Checkout sekarang wajib memakai akun. Silakan masuk atau daftar terlebih dahulu.');
        if ($id_barang) {
            $getCurItem = $this->barangModel->getBarang($id_barang);
            if ($getCurItem) session()->setFlashdata('redirect', '/product/' . $getCurItem['path']);
        }
        return redirect()->to('/login');
    }
    public function hapusLocalStorage($tujuan)
    {
        $decodedTarget = base64_decode($tujuan, true);
        $target = $this->cleanRedirectTarget($decodedTarget === false ? '' : $decodedTarget);
        session()->keepFlashdata(['msg', 'msg_event', 'msg_active']);
        $data = ['tujuan' => $target ?: '/'];
        return view('action/hapusLocalStorage', $data);
    }
    public function logout()
    {
        session()->remove(['checkout_address_id', 'checkout_address_owner', 'checkout_recipient', 'facebook_oauth', 'facebook_link_nonce', 'password_session_version', 'password_reset_email']);
        $ses_data = ['email', 'role', 'admin_role', 'admin_permissions', 'alamat', 'wishlist', 'keranjang', 'isLogin', 'active', 'transaksi', 'nama', 'nohp', 'submitEmail', 'voucher', 'tgl_lahir', 'tier', 'poin', 'usepoin', 'foto', 'gantiKaca', 'redirect_after_verify'];
        session()->remove($ses_data);
    }
    public function actionLogout()
    {
        $this->logout();
        session()->setFlashdata('msg', 'Kamu telah keluar');
        return redirect()->to('/login');
    }
    public function actionLogoutRegist()
    {
        $this->logout();
        session()->setFlashdata('msg', 'Kamu telah keluar');
        return redirect()->to('/signup');
    }
    private function normalizeWishlistItem($item): array
    {
        if (is_array($item)) {
            return [
                'id' => (string)($item['id'] ?? ''),
                'varian' => isset($item['varian']) ? (string)$item['varian'] : '',
                'index_gambar' => max(0, (int)($item['index_gambar'] ?? 0)),
            ];
        }

        return [
            'id' => (string)$item,
            'varian' => '',
            'index_gambar' => 0,
        ];
    }

    private function wishlistKey($item): string
    {
        $item = $this->normalizeWishlistItem($item);
        return $item['id'] . '|' . mb_strtolower(trim($item['varian']));
    }

    private function normalizeWishlistItems($wishlist): array
    {
        if (!is_array($wishlist)) $wishlist = [];
        $clean = [];
        $seen = [];
        foreach ($wishlist as $item) {
            $normalized = $this->normalizeWishlistItem($item);
            if ($normalized['id'] === '') continue;
            $key = $this->wishlistKey($normalized);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $clean[] = $normalized;
        }
        return $clean;
    }

    private function defaultProductVariantImageIndex(array $produk, string $variant): int
    {
        $variants = json_decode($produk['varian'] ?? '[]', true);
        if (!is_array($variants) || count($variants) < 1) return 0;
        $variantIndex = array_search($variant, $variants);
        if ($variantIndex === false) $variantIndex = 0;
        if ((int)$variantIndex === 0) return 0;
        return max(0, (int)($produk['jml_varian'] ?? 1) + (int)$variantIndex - 1);
    }

    private function productVariantImageIndex(array $produk, string $variant): int
    {
        $map = $this->konstantaModel->getProductVariantImageMap($produk['id']);
        return $this->resolveProductVariantImageIndex($produk, $variant, $map);
    }

    private function resolveProductVariantImageIndex(array $produk, string $variant, array $map): int
    {
        if (isset($map[$variant])) return max(0, (int)$map[$variant]);
        return $this->defaultProductVariantImageIndex($produk, $variant);
    }

    public function wishlist()
    {
        $wishlist = $this->normalizeWishlistItems(session()->get('wishlist'));
        $produk = [];
        if (count($wishlist) > 0) {
            $ketemuProdukTdkAda = [];
            $productIds = array_values(array_unique(array_column($wishlist, 'id')));
            $productsById = $this->barangModel->getBarangByIds($productIds, [
                'id', 'nama', 'path', 'harga', 'diskon', 'varian', 'jml_varian', 'gambar',
            ]);
            $variantMaps = $this->konstantaModel->getProductVariantImageMaps($productIds);
            $prepared = [];
            $imageColumnsById = [];

            foreach ($wishlist as $w) {
                $productId = (string)$w['id'];
                $produknya = $productsById[$productId] ?? null;
                if ($produknya) {
                    $variants = json_decode($produknya['varian'] ?? '[]', true);
                    if (!is_array($variants) || count($variants) < 1) $variants = ['Default'];
                    if ($w['varian'] === '' || !in_array($w['varian'], $variants, true)) {
                        $w['varian'] = $variants[0];
                    }
                    $w['index_gambar'] = $w['index_gambar'] > 0
                        ? $w['index_gambar']
                        : $this->resolveProductVariantImageIndex($produknya, $w['varian'], $variantMaps[$productId] ?? []);
                    $imageColumn = 'gambar' . ($w['index_gambar'] + 1);
                    if (preg_match('/^gambar(?:[1-9]|[1-4][0-9]|50)$/D', $imageColumn)) {
                        $imageColumnsById[$productId][] = $imageColumn;
                    }
                    $prepared[] = ['product' => $produknya, 'item' => $w, 'image_column' => $imageColumn];
                } else {
                    $ketemuProdukTdkAda[] = $w;
                }
            }

            $imagesById = $this->gambarBarangModel->getSelectedImagesByProduct($imageColumnsById);
            foreach ($prepared as $entry) {
                $produknya = $entry['product'];
                $w = $entry['item'];
                $gambarnya = $imagesById[(string)$w['id']] ?? [];
                $produknya['wishlist_varian'] = $w['varian'];
                $produknya['wishlist_index_gambar'] = $w['index_gambar'];
                $produknya['wishlist_gambar'] = $gambarnya[$entry['image_column']] ?? ($produknya['gambar'] ?? null);
                array_push($produk, $produknya);
            }

            if (count($ketemuProdukTdkAda) > 0) {
                foreach ($ketemuProdukTdkAda as $ketemu) {
                    if (($key = array_search($this->wishlistKey($ketemu), array_map(fn($item) => $this->wishlistKey($item), $wishlist), true)) !== false) {
                        unset($wishlist[$key]);
                    }
                }
                $wishlist = array_values($wishlist);

                session()->set(['wishlist' => $wishlist]);
                $email = session()->get('email');
                if ($email != 'tamu') $this->pembeliModel->where('email_user', $email)->set(['wishlist' => json_encode($wishlist)])->update();
            }
        }
        $data = [
            'title' => 'Wishlist',
            'produk' => $produk,
            'wishlist' => $wishlist
        ];
        return view('pages/wishlist', $data);
    }
    public function addWishlist($id)
    {
        $wishlist = $this->normalizeWishlistItems(session()->get('wishlist'));
        $email = session()->get('email');
        $produknya = $this->barangModel->getBarang($id);
        if (!$produknya) return redirect()->to('/all');
        $variants = json_decode($produknya['varian'] ?? '[]', true);
        if (!is_array($variants) || count($variants) < 1) $variants = ['Default'];
        $varian = trim((string)($this->request->getPost('varian') ?? $variants[0]));
        if (!in_array($varian, $variants, true)) $varian = $variants[0];
        $indexGambar = (int)($this->request->getPost('index_gambar') ?? $this->productVariantImageIndex($produknya, $varian));
        $item = [
            'id' => (string)$id,
            'varian' => $varian,
            'index_gambar' => max(0, $indexGambar),
        ];
        $keys = array_map(fn($w) => $this->wishlistKey($w), $wishlist);
        if (!in_array($this->wishlistKey($item), $keys, true)) {
            array_push($wishlist, $item);
            session()->set(['wishlist' => $wishlist]);

            if ($email != 'tamu')
                $this->pembeliModel->where('email_user', $email)->set(['wishlist' => json_encode($wishlist)])->update();
        }

        session()->setFlashdata('notif-wishlist', "Produk varian " . $varian . " berhasil masuk wishlist");
        return redirect()->to('/product/' . $produknya['path']);
    }
    public function delWishlist($id)
    {
        $wishlist = $this->normalizeWishlistItems(session()->get('wishlist'));
        $email = session()->get('email');
        $varian = trim((string)($this->request->getPost('varian') ?? ''));
        if ($varian !== '') {
            $targetKey = $this->wishlistKey(['id' => $id, 'varian' => $varian]);
            foreach ($wishlist as $key => $item) {
                if ($this->wishlistKey($item) === $targetKey) unset($wishlist[$key]);
            }
        } else {
            foreach ($wishlist as $key => $item) {
                if ((string)$item['id'] === (string)$id) unset($wishlist[$key]);
            }
        }
        $wishlist = array_values($wishlist);
        session()->set(['wishlist' => $wishlist]);

        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set(['wishlist' => json_encode($wishlist)])->update();
        $back = $this->request->getPost('redirect');
        return $back ? redirect()->to($back) : redirect()->to('/wishlist');
    }

    public function wishlistToCart()
    {
        $wishlist = $this->normalizeWishlistItems(session()->get('wishlist'));
        $keranjang = session()->get('keranjang') ?: [];
        $email = session()->get('email');
        $productIds = array_values(array_unique(array_column($wishlist, 'id')));
        $productsById = $this->barangModel->getBarangByIds($productIds, ['id', 'varian', 'jml_varian']);
        $variantMaps = $this->konstantaModel->getProductVariantImageMaps($productIds);

        foreach ($wishlist as $wishlistItem) {
            $id_barang = $wishlistItem['id'];
            $produknya = $productsById[(string)$id_barang] ?? null;
            if (!$produknya) continue;
            $variants = json_decode($produknya['varian'] ?? '[]', true);
            if (!is_array($variants) || count($variants) < 1) $variants = ['Default'];
            $varian = in_array($wishlistItem['varian'], $variants, true) ? $wishlistItem['varian'] : $variants[0];
            $indexGambar = $wishlistItem['index_gambar'] > 0
                ? $wishlistItem['index_gambar']
                : $this->resolveProductVariantImageIndex($produknya, $varian, $variantMaps[(string)$id_barang] ?? []);
            $ketemu = false;
            foreach ($keranjang as $index => $element) {
                if ($element['id'] == $id_barang && $element['varian'] == $varian) {
                    $keranjang[$index]['jumlah'] += 1;
                    $ketemu = true;
                }
            }
            if (!$ketemu) {
                $keranjangBaru = array(
                    'id' => $id_barang,
                    'jumlah' => 1,
                    'varian' => $varian,
                    'index_gambar' => $indexGambar
                );
                array_push($keranjang, $keranjangBaru);
            }
        }
        session()->set(['keranjang' => $keranjang]);

        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjang)])->update();
        session()->setFlashdata('notif-cart', "Produk berhasil masuk keranjang");
        return redirect()->to('/cart');
    }
    public function cart()
    {
        $keranjang = session()->get('keranjang');
        $email = session()->get('email');
        $produk = [];
        $gambar = [];
        $jumlah = [];
        // $itemDetails = [];
        $indElementNotFound = [];
        $indElementStokHabis = [];
        $subtotal = 0;
        $berat = 0;
        $flashSaleProductsById = $this->manualFlashSaleProductsById();
        // dd($keranjang);
        if (!empty($keranjang)) {
            $productIds = array_values(array_unique(array_column($keranjang, 'id')));
            $productsById = $this->barangModel->getBarangByIds($productIds, [
                'id', 'nama', 'path', 'harga', 'berat', 'stok', 'diskon', 'varian', 'gambar',
            ]);
            $imageColumnsById = [];
            foreach ($keranjang as $element) {
                $productId = (string)($element['id'] ?? '');
                if (!isset($productsById[$productId])) continue;
                $column = 'gambar' . ((int)($element['index_gambar'] ?? 0) + 1);
                if (preg_match('/^gambar(?:[1-9]|[1-4][0-9]|50)$/D', $column)) $imageColumnsById[$productId][] = $column;
            }
            $imagesById = $this->gambarBarangModel->getSelectedImagesByProduct($imageColumnsById);

            foreach ($keranjang as $ind => $element) {
                $productId = (string)($element['id'] ?? '');
                $produknya = $productsById[$productId] ?? null;
                if ($produknya) {
                    $flashSale = $flashSaleProductsById[$productId] ?? null;
                    if ($flashSale) {
                        $produknya['harga_flash_sale'] = $flashSale['harga_flash_sale'];
                        $produknya['diskon_flash_sale'] = $flashSale['diskon'];
                    }
                    $gambarnya = $imagesById[$productId] ?? [];
                    array_push($produk, $produknya);
                    $imageColumn = 'gambar' . ((int)($element['index_gambar'] ?? 0) + 1);
                    array_push($gambar, $gambarnya[$imageColumn] ?? ($produknya['gambar'] ?? null));
                    array_push($jumlah, $element['jumlah']);
                    // $item = array(
                    //     'id' => $produknya["id"],
                    //     'price' => $produknya["harga"],
                    //     'quantity' => $element['jumlah'],
                    //     'name' => $produknya["nama"],
                    // );
                    // array_push($itemDetails, $item);

                    $persen = (100 - ($produknya['diskon_flash_sale'] ?? $produknya['diskon'])) / 100;
                    $hasil = isset($produknya['harga_flash_sale']) ? (int)$produknya['harga_flash_sale'] : floor($persen * $produknya['harga']);
                    $subtotal += $hasil * $element['jumlah'];
                    $berat += $produknya['berat'] * $element['jumlah'];

                    //cek stok habis
                    if (count(json_decode($produknya['varian'], true)) > count(explode(",", $produknya['stok'])))
                        $stokSelected = $produknya['stok'];
                    else
                        $stokSelected = explode(",", $produknya['stok'])[array_search($element['varian'], json_decode($produknya['varian'], true))];

                    if ((int)$stokSelected - (int)$element['jumlah'] < 0)
                        array_push($indElementStokHabis, $ind);
                } else {
                    array_push($indElementNotFound, $ind);
                }
            }
            // $item = array(
            //     'id' => 'Biaya Tambahan',
            //     'price' => 10000,
            //     'quantity' => 1,
            //     'name' => 'Biaya Ongkir',
            // );
            // array_push($itemDetails, $item);
            // $total = $subtotal + 10000;
        }

        if (count($indElementNotFound) > 0) {
            session()->setFlashdata('msg', 'Terdapat produk yang dihapus dari keranjang karena produk sudah tidak tersedia');
            foreach ($indElementNotFound as $ind) {
                unset($keranjang[$ind]);
            }
            $keranjangBaru = array_values($keranjang);
            session()->set(['keranjang' => $keranjangBaru]);
            if ($email != 'tamu')
                $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjangBaru)])->update();
            return redirect()->to('/cart');
        }

        $pemesananTungguBayar = $this->pemesananModel->getPemesananPending($email);
        if ($pemesananTungguBayar) {
            $pemesananTungguBayar = $this->reconcilePendingOrder($pemesananTungguBayar);
            if (!in_array($pemesananTungguBayar['status'], ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening'], true)) $pemesananTungguBayar = null;
        }

        $data = [
            'title' => 'Keranjang',
            'produk' => $produk,
            'gambar' => $gambar,
            'jumlah' => $jumlah,
            'keranjang' => $keranjang,
            'tokenMid' => false,
            'berat' => $berat,
            'msg' => session()->getFlashdata('msg'),
            'indStokHabis' => $indElementStokHabis,
            'adaPesananPending' => $pemesananTungguBayar
        ];

        // if (!isset($total)) {
        //     return view('pages/cart', $data);
        // }

        return view('pages/cart', $data);
    }
    public function addCart($id_barang, $varian, $index_gambar, $redirect = false)
    {
        $keranjang = session()->get('keranjang') ?: [];
        $email = session()->get('email');
        $getCurItem = $this->barangModel->getBarang($id_barang);
        if (!$getCurItem) return redirect()->to('/all');
        $ketemu = false;
        foreach ($keranjang as $index => $element) {
            if ($element['id'] == $id_barang && $element['varian'] == $varian) {
                $produknya = $getCurItem;

                if (count(json_decode($produknya['varian'], true)) > count(explode(",", $produknya['stok'])))
                    $stokSelected = $produknya['stok'];
                else
                    $stokSelected = explode(",", $produknya['stok'])[array_search($element['varian'], json_decode($produknya['varian'], true))];

                if ((int)$stokSelected - (int)$keranjang[$index]['jumlah'] - 1 < 0) {
                    session()->setFlashdata('msg', 'Stok kurang');
                    return redirect()->to("/product/" . $produknya['path']);
                }
                $keranjang[$index]['jumlah'] += 1;
                $ketemu = true;
            }
        }
        if (!$ketemu) {
            $keranjangBaru = array(
                'id' => $id_barang,
                'jumlah' => 1,
                'varian' => $varian,
                'index_gambar' => $index_gambar
            );
            array_push($keranjang, $keranjangBaru);
        }
        session()->set(['keranjang' => $keranjang]);
        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjang)])->update();
        session()->setFlashdata('notif-cart', "Produk berhasil masuk keranjang");
        return redirect()->to($redirect ? "/" . $redirect : '/product/' . $getCurItem['path']);
    }
    public function redCart($index_cart)
    {
        $keranjang = session()->get('keranjang');
        $email = session()->get('email');
        $keranjang[$index_cart]['jumlah'] -= 1;
        if ($keranjang[$index_cart]['jumlah'] == 0) {
            unset($keranjang[$index_cart]);
            $keranjangBaru = array_values($keranjang);
            session()->set(['keranjang' => $keranjangBaru]);
            if ($email != 'tamu')
                $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjangBaru)])->update();
            return redirect()->to('/cart');
        }
        session()->set(['keranjang' => $keranjang]);

        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjang)])->update();
        return redirect()->to('/cart');
    }
    public function delCart($index_cart)
    {
        $keranjang = session()->get('keranjang');
        $email = session()->get('email');
        unset($keranjang[$index_cart]);
        $keranjangBaru = array_values($keranjang);
        session()->set(['keranjang' => $keranjangBaru]);

        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjangBaru)])->update();
        return redirect()->to('/cart');
    }
    public function successPay()
    {
        $id_pesanan = session()->getFlashdata('id_pesanan');
        if ($id_pesanan == null) return redirect()->to('/');
        $getPesanan = $this->pemesananModel->like("id_midtrans", $id_pesanan, "both")->first();
        $data = [
            'title' => 'Pembayaran Sukses',
            'id_pesanan' => $getPesanan['id_midtrans']
        ];
        return view('pages/successPay', $data);
    }
    public function progressPay()
    {
        $id_pesanan = session()->getFlashdata('id_pesanan');
        if ($id_pesanan == null) return redirect()->to('/');
        $getPesanan = $this->pemesananModel->like("id_midtrans", $id_pesanan, "both")->first();
        $data = [
            'title' => 'Pembayaran Pending',
            'id_pesanan' => $getPesanan['id_midtrans']
        ];
        return view('pages/progressPay', $data);
    }
    public function errorPay()
    {
        $id_pesanan = session()->getFlashdata('id_pesanan');
        if ($id_pesanan == null) return redirect()->to('/');
        $getPesanan = $this->pemesananModel->like("id_midtrans", $id_pesanan, "both")->first();
        $data = [
            'title' => 'Pembayaran Gagal',
            'id_pesanan' => $getPesanan['id_midtrans']
        ];
        return view('pages/errorPay', $data);
    }

    public function voucher()
    {
        $voucher = $this->voucherModel->getVoucher();
        $targetEmail = session()->get('email');
        $voucherFilter = [];
        foreach ($voucher as  $v) {
            $code = json_decode($v['code'], true);
            foreach ($code as $ind_c => $c) {
                $data_v = $v;
                $data_v['index'] = $ind_c;
                $data_v['code'] = $code;
                if ($c['email_user'] == $targetEmail) {
                    array_push($voucherFilter, $data_v);
                }
            }
        }

        //baca dari voucher yg udah di claim dan masih bisa dipakai
        $voucherClaimed = $this->getUsableClaimedVouchersForEmail((string)session()->get('email'));
        $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
        foreach ($voucherClaimed as $ind_v => $v) {
            if ($v['kadaluarsa']) {
                $voucherClaimed[$ind_v]['kadaluarsa'] = explode('-', $v['kadaluarsa'])[2] . ' ' . $bulan[(int)explode('-', $v['kadaluarsa'])[1] - 1] . ' ' . explode('-', $v['kadaluarsa'])[0];
            } else {
                $voucherClaimed[$ind_v]['kadaluarsa'] = 'Tak terhingga';
            }
        }
        $data = [
            'title' => 'Voucher',
            'voucher' => $voucherFilter,
            'voucherClaimed' => $voucherClaimed,
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/voucher', $data);
    }
    public function voucherClaim()
    {
        try {
            return (new \App\Services\Vouchers\VoucherMutationLock())->run('voucher-mutation-global', fn() => $this->voucherClaimUnlocked());
        } catch (\Throwable $error) {
            log_message('error', 'Voucher mutation lock failed: {type}', ['type' => get_class($error)]);
            return redirect()->to('/voucher')->with('msg', 'Voucher sedang diproses. Coba lagi sebentar.');
        }
    }

    private function voucherClaimUnlocked()
    {
        $email = session()->get('email');
        $id_voucher = $this->request->getVar('id_voucher');
        $ind_user = $this->request->getVar('ind_user');
        $codeVar = $this->request->getVar('code');
        $voucher = $this->voucherModel->getVoucher($id_voucher);
        if (!$voucher) {
            session()->setFlashdata('msg', 'Voucher hanya berlaku sesuai periode promo');
            return redirect()->to('/voucher');
        }

        $alreadyClaimed = $this->voucherClaimedModel
            ->where(['email_user' => $email, 'id_voucher' => $id_voucher, 'active' => true])
            ->first();
        if ($alreadyClaimed) {
            session()->setFlashdata('msg', 'Voucher ini sudah ada di akun Kamu');
            return redirect()->to('/voucher');
        }

        $code = json_decode($voucher['code'] ?? '[]', true);
        if (!is_array($code)) $code = [];
        if (!isset($code[$ind_user])) {
            session()->setFlashdata('msg', 'Voucher tidak tersedia untuk akun Kamu');
            return redirect()->to('/voucher');
        }
        if (($code[$ind_user]['email_user'] ?? '') !== $email) {
            session()->setFlashdata('msg', 'Voucher tidak tersedia untuk akun Kamu');
            return redirect()->to('/voucher');
        }
        if (isset($code[$ind_user]['code'])) {
            if ($codeVar != $code[$ind_user]['code']) {
                session()->setFlashdata('msg', 'Code salah');
                return redirect()->to('/voucher');
            }
        }
        unset($code[$ind_user]);
        $codeNew = array_values($code);

        $waktuCurr = strtotime("+7 Hours");
        $waktuCurrYmd = date("Y-m-d", $waktuCurr);
        $kadaluarsa = null;
        if ($voucher['durasi']) {
            $kadaluarsa = date("Y-m-d", strtotime($voucher['durasi'], strtotime($waktuCurrYmd)));
        }

        $dataYgDiupdate = ['code' => json_encode($codeNew)];
        if ($voucher['kuota'] != -1) {
            $dataYgDiupdate['kuota'] = $voucher['kuota'] - 1;
            if ($dataYgDiupdate['kuota'] == 0) {
                $dataYgDiupdate['active'] = false;
            }
        }
        $this->voucherModel->where(['id' => $id_voucher])->set($dataYgDiupdate)->update();
        $this->voucherClaimedModel->insert([
            'id' => $this->nextVoucherClaimedId(),
            'id_voucher' => $id_voucher,
            'kadaluarsa' => $kadaluarsa,
            'email_user' => $email,
            'active' => true
        ]);
        session()->setFlashdata('msg', 'Voucher ' . $voucher['nama'] . ' berhasil di klaim');
        return redirect()->to('/voucher');
    }
    public function voucherRedeem()
    {
        try {
            return (new \App\Services\Vouchers\VoucherMutationLock())->run('voucher-mutation-global', fn() => $this->voucherRedeemUnlocked());
        } catch (\Throwable $error) {
            log_message('error', 'Voucher mutation lock failed: {type}', ['type' => get_class($error)]);
            return redirect()->to('/voucher')->with('msg', 'Voucher sedang diproses. Coba lagi sebentar.');
        }
    }

    private function voucherRedeemUnlocked()
    {
        $email = session()->get('email');
        if ($email == 'tamu') {
            session()->setFlashdata('msg', 'Login member untuk menggunakan voucher');
            return redirect()->to('/checkout');
        }

        $code = $this->request->getVar('code');
        $redeemData = $this->voucherRedeemModel->where(['code' => $code])->first();
        if (!$redeemData) {
            session()->setFlashdata('msg', 'Code redeem tidak ditemukan');
            return redirect()->to('/voucher');
        }
        $emailUser = json_decode($redeemData['email_user'] ?? '[]', true);
        if (!is_array($emailUser)) {
            $emailUser = [];
        }
        if (in_array($email, $emailUser, true)) {
            session()->setFlashdata('msg', 'Code redeem sudah digunakan');
            return redirect()->to('/voucher');
        }

        $voucherBeneran = $this->voucherModel->getVoucher($redeemData['id_voucher']);
        if (!$voucherBeneran) {
            session()->setFlashdata('msg', 'Voucher hanya berlaku sesuai periode promo');
            return redirect()->to('/voucher');
        }

        $alreadyClaimed = $this->voucherClaimedModel->where([
            'email_user' => $email,
            'id_voucher' => $redeemData['id_voucher'],
            'active' => true
        ])->first();
        if ($alreadyClaimed) {
            session()->setFlashdata('msg', 'Voucher sudah tersedia di akun Kamu');
            return redirect()->to('/voucher');
        }

        $codeVoucherBeneran = json_decode($voucherBeneran['code'] ?? '[]', true);
        if (!is_array($codeVoucherBeneran)) {
            $codeVoucherBeneran = [];
        }
        foreach ($codeVoucherBeneran as $row) {
            if (($row['email_user'] ?? '') === $email) {
                session()->setFlashdata('msg', 'Voucher sudah tersedia di akun Kamu');
                return redirect()->to('/voucher');
            }
        }

        array_push($emailUser, $email);
        $this->voucherRedeemModel->where(['code' => $code])->set(['email_user' => json_encode($emailUser)])->update();

        array_push($codeVoucherBeneran, ['email_user' => $email]);
        $this->voucherModel->where(['id' => $redeemData['id_voucher']])->set(['code' => json_encode($codeVoucherBeneran)])->update();

        session()->setFlashdata('msg', 'Voucher berhasil ditambahkan');
        return redirect()->to('/voucher');
    }
    public function voucherRedeemCheckout()
    {
        try {
            return (new \App\Services\Vouchers\VoucherMutationLock())->run('voucher-mutation-global', fn() => $this->voucherRedeemCheckoutUnlocked());
        } catch (\Throwable $error) {
            log_message('error', 'Voucher mutation lock failed: {type}', ['type' => get_class($error)]);
            return redirect()->to('/checkout')->with('msg', 'Voucher sedang diproses. Coba lagi sebentar.');
        }
    }

    private function voucherRedeemCheckoutUnlocked()
    {
        $email = session()->get('email');
        if ($email == 'tamu') {
            session()->setFlashdata('msg', 'Login member untuk menggunakan voucher');
            return redirect()->to('/checkout');
        }
        $code = $this->request->getVar('code');
        $redeemData = $this->voucherRedeemModel->where(['code' => $code])->first();
        if (!$redeemData) {
            session()->setFlashdata('msg', 'Code redeem tidak ditemukan');
            return redirect()->to('/checkout');
        }
        $emailUser = json_decode($redeemData['email_user'] ?? '[]', true);
        if (!is_array($emailUser)) {
            $emailUser = [];
        }
        if (in_array($email, $emailUser, true)) {
            session()->setFlashdata('msg', 'Code redeem sudah digunakan');
            return redirect()->to('/checkout');
        }

        $voucherBeneran = $this->voucherModel->getVoucher($redeemData['id_voucher']);
        if (!$voucherBeneran) {
            session()->setFlashdata('msg', 'Voucher hanya berlaku sesuai periode promo');
            return redirect()->to('/checkout');
        }

        $alreadyClaimed = $this->voucherClaimedModel->where([
            'email_user' => $email,
            'id_voucher' => $redeemData['id_voucher'],
            'active' => true
        ])->first();
        if ($alreadyClaimed) {
            session()->set('voucher', $alreadyClaimed['id']);
            session()->setFlashdata('msg', 'Voucher sudah tersedia di akun Kamu');
            return redirect()->to('/checkout');
        }

        array_push($emailUser, $email);
        $this->voucherRedeemModel->where(['code' => $code])->set(['email_user' => json_encode($emailUser)])->update();

        $waktuCurr = strtotime("+7 Hours");
        $waktuCurrYmd = date("Y-m-d", $waktuCurr);
        $kadaluarsa = null;
        if ($voucherBeneran['durasi']) {
            $kadaluarsa = date("Y-m-d", strtotime($voucherBeneran['durasi'], strtotime($waktuCurrYmd)));
        }
        $claimedId = $this->nextVoucherClaimedId();
        $this->voucherClaimedModel->insert([
            'id' => $claimedId,
            'id_voucher' => $redeemData['id_voucher'],
            'kadaluarsa' => $kadaluarsa,
            'email_user' => $email,
            'active' => true
        ]);

        session()->set('voucher', $claimedId);
        return redirect()->to('/checkout');
    }
    public function voucherAddCode($email, $id_voucher, $pakai_code = false)
    {
        $voucherClaimedUser = $this->voucherClaimedModel->where(['email_user' => $email])->findAll();
        $checking = array_filter($voucherClaimedUser, function ($var) use ($id_voucher) {
            return ($var['id_voucher'] == $id_voucher);
        });
        if (count($checking) > 0) return false;
        $voucherBeneran = $this->voucherModel->getVoucher($id_voucher);
        $code = json_decode($voucherBeneran['code'], true);
        $checking = array_filter($code, function ($var) use ($email) {
            return ($var['email_user'] == $email);
        });
        if (count($checking) > 0) return false;
        $datanya = ['email_user' => $email];
        if ($pakai_code) $datanya['code'] = $this->generateRandomCode();
        array_push($code, $datanya);
        $this->voucherModel->where(['id' => $id_voucher])->set(['code' => json_encode($code)])->update();
        return true;
    }
    private function autoClaimingVoucher()
    {
        $response = [
            'function' => 'autoClaimingVoucher',
            'status' => 'ok'
        ];
        $pembeli = $this->pembeliModel->findAll();
        $curTime = date('Y-m-d', strtotime('+7 Hours'));
        foreach ($pembeli as $p) {
            $tier = json_decode($p['tier'], true);
            if ($tier['label'] == 'bronze' || $tier['label'] == 'gold') {
                if (date('m-d', strtotime($curTime)) == date('m-d', strtotime($p['tgl_lahir']))) {
                    $cekClaimed = $this->voucherClaimedModel->getVoucherEmail($p['email_user']);
                    $ulangTahun = true;
                    foreach ($cekClaimed as $c) {
                        if ($c['id_voucher'] == 2) {
                            $ulangTahun = false;
                        }
                    }
                    if ($ulangTahun) {
                        $voucherBeneran = $this->voucherModel->getVoucher(2);
                        $waktuCurr = strtotime("+7 Hours");
                        $waktuCurrYmd = date("Y-m-d", $waktuCurr);
                        $kadaluarsa = null;
                        if ($voucherBeneran['durasi']) {
                            $kadaluarsa = date("Y-m-d", strtotime($voucherBeneran['durasi'], strtotime($waktuCurrYmd)));
                        }
                        $this->voucherClaimedModel->insert([
                            'id' => $this->nextVoucherClaimedId(),
                            'id_voucher' => 2,
                            'kadaluarsa' => $kadaluarsa,
                            'email_user' => $p['email_user'],
                            'active' => true
                        ]);
                        $response['ulangTahun'] = 'sukses';
                    } else $response['ulangTahun'] = 'gagal';
                }
            }
        }
        return $this->response->setJSON($response, false);
    }
    public function voucherAddMember()
    {
        $idvoucher = (int)$this->request->getVar('idvoucher');
        $counter = (int)$this->request->getVar('counter');
        $codeArr = [];
        for ($i = 0; $i < $counter; $i++) {
            $email = $this->request->getVar('email' . $i);
            $code = $this->request->getVar('code' . $i);
            $obj = ['email_user' => $email];
            if ($code) $obj['code'] = $code;
            array_push($codeArr, $obj);
        }
        $this->voucherModel->where(['id' => $idvoucher])->set(['code' => json_encode($codeArr)])->update();
        return redirect()->to('/listvoucher');
    }

    public function gantiKaca($value)
    {
        session()->set('gantiKaca', $value  == 'true' ? true : false);
        return redirect()->to('/checkout');
    }

    private function hitungDiskonVoucher($voucherDetail, $total)
    {
        if (!$voucherDetail || $voucherDetail['jenis'] == 'cashback') {
            return 0;
        }

        if ($voucherDetail['satuan'] == 'persen') {
            $diskonVoucher = round($voucherDetail['nominal'] / 100 * ($total - 5000));
            $maxPotongan = (int)($voucherDetail['max_potongan'] ?? 0);

            if ($maxPotongan > 0 && $diskonVoucher > $maxPotongan) {
                $diskonVoucher = $maxPotongan;
            }

            return max(0, (int)$diskonVoucher);
        }

        if ($voucherDetail['satuan'] == 'rupiah') {
            return max(0, (int)$voucherDetail['nominal']);
        }

        return 0;
    }

    private function voucherMasihDalamPeriode($voucherDetail)
    {
        if (!$voucherDetail || empty($voucherDetail['jadwal'])) {
            return true;
        }

        $jadwal = explode('@', $voucherDetail['jadwal']);
        if (count($jadwal) < 2 || !$jadwal[0] || !$jadwal[1]) {
            return true;
        }

        $tanggalHariIni = strtotime(date('Y-m-d', strtotime('+7 Hours')));
        $tanggalMulai = strtotime($jadwal[0]);
        $tanggalSelesai = strtotime($jadwal[1]);

        return $tanggalHariIni >= $tanggalMulai && $tanggalHariIni <= $tanggalSelesai;
    }

    private function voucherClaimedMasihBisaDipakai($voucherDetail, bool $cleanup = true): bool
    {
        if (!$voucherDetail) return false;

        if (isset($voucherDetail['voucher_active']) && (string)$voucherDetail['voucher_active'] !== '1') {
            if ($cleanup && !empty($voucherDetail['id'])) {
                $this->voucherClaimedModel->where(['id' => $voucherDetail['id']])->delete();
            }
            return false;
        }

        if (!$this->voucherMasihDalamPeriode($voucherDetail)) {
            if ($cleanup && !empty($voucherDetail['id'])) {
                $this->voucherClaimedModel->where(['id' => $voucherDetail['id']])->delete();
            }
            return false;
        }

        if (!empty($voucherDetail['kadaluarsa'])) {
            $today = strtotime(date('Y-m-d', strtotime('+7 Hours')));
            if ($today > strtotime($voucherDetail['kadaluarsa'])) {
                if ($cleanup && !empty($voucherDetail['id'])) {
                    $this->voucherClaimedModel->where(['id' => $voucherDetail['id']])->delete();
                }
                return false;
            }
        }

        return true;
    }

    private function getUsableClaimedVouchersForEmail(string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '' || $email === 'tamu') return [];

        $this->claimMissingAutoVouchersForEmail($email);
        $claimed = $this->voucherClaimedModel->getVoucherEmail($email);

        return array_values(array_filter($claimed, fn($voucher) => $this->voucherClaimedMasihBisaDipakai($voucher)));
    }

    public function checkout()
    {
        $keranjang = session()->get('keranjang') ?: [];
        $email = session()->get('email');
        if ((string) session('role') === '0' && $email && $email !== 'tamu') {
            $db = db_connect();
            if (!$db->fieldExists('gender', 'pembeli')) {
                session()->setFlashdata('msg', 'Pengaturan profil sedang disiapkan. Silakan coba kembali nanti.');
                return redirect()->to('/account');
            }
            $buyer = $this->pembeliModel->getPembeli((string) $email) ?: [];
            if (!in_array((string) ($buyer['gender'] ?? ''), ['pria', 'wanita'], true)) {
                session()->setFlashdata('msg', 'Pilih jenis kelamin di profil sebelum melanjutkan pembelian.');
                return redirect()->to('/account');
            }
        }
        $addressBook = [];
        $addressBookAvailable = false;
        try {
            $addressBookAvailable = \Config\Database::connect()->tableExists('customer_addresses');
            if ($addressBookAvailable) {
                $addressBook = (new \App\Models\CustomerAddressModel())->forCustomer((string)$email);
                $selectedAddress = null;
                foreach ($addressBook as $entry) {
                    if (session('checkout_address_owner') === $email && (int)session('checkout_address_id') === (int)$entry['id']) {
                        $selectedAddress = $entry;
                        break;
                    }
                }
                if (!$selectedAddress && $addressBook) $selectedAddress = $addressBook[0];
                if ($selectedAddress) {
                    $savedAddress = json_decode($selectedAddress['address_data'], true);
                    if (is_array($savedAddress)) {
                        session()->set([
                            'alamat' => $savedAddress,
                            'checkout_address_id' => (int)$selectedAddress['id'],
                            'checkout_address_owner' => $email,
                            'checkout_recipient' => ['nama' => $selectedAddress['recipient_name'], 'nohp' => $selectedAddress['recipient_phone']],
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            $addressBookAvailable = false;
            log_message('error', 'Checkout address book unavailable: ' . get_class($e));
        }
        $alamat = session()->get('alamat') ?: [];
        $recipient = session('checkout_address_owner') === $email ? (session('checkout_recipient') ?: []) : [];
        $nama = $recipient['nama'] ?? session()->get('nama');
        $nohp = $recipient['nohp'] ?? session()->get('nohp');
        $produk = [];
        $jumlah = [];
        $produkJson = [];
        $total = 0;
        $subtotal = 0;
        $shippingWeightDetails = [];
        $paket = [];
        $paketFilter = [];
        $indElementNotFound = [];
        $totalkaca = 0;


        $preorder = $this->preorderBarangModel->where(['email_customer' => $email])->findAll();
        $preorderByProductId = [];
        foreach ($preorder as $preorderRow) {
            $preorderByProductId[(string)$preorderRow['id_barang']][] = $preorderRow;
        }
        $potonganPreorder = 0;

        //cek apakah ada pesanan yang masih menunggu pembayaran
        $pemesananTungguBayar = $this->pemesananModel->getPemesananPending($email);
        if ($pemesananTungguBayar) {
            $pemesananTungguBayar = $this->reconcilePendingOrder($pemesananTungguBayar);
            if (!in_array($pemesananTungguBayar['status'], ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening'], true)) $pemesananTungguBayar = null;
        }
        if ($pemesananTungguBayar) return redirect()->to('/order/' . $pemesananTungguBayar['id_midtrans']);

        $flashSaleProductsById = $this->manualFlashSaleProductsById();
        if (!empty($keranjang)) {
            $productsById = $this->barangModel->getBarangByIds(array_column($keranjang, 'id'), [
                'id', 'nama', 'harga', 'berat', 'dimensi', 'stok', 'diskon', 'varian', 'kaca',
            ]);
            foreach ($keranjang as $ind => $element) {
                $produknya = $productsById[(string)($element['id'] ?? '')] ?? null;
                if ($produknya) {
                    $flashSale = $flashSaleProductsById[(string)$produknya['id']] ?? null;
                    if ($flashSale) {
                        $produknya['harga_flash_sale'] = $flashSale['harga_flash_sale'];
                        $produknya['diskon_flash_sale'] = $flashSale['diskon'];
                    }
                    array_push($produk, $produknya);
                    array_push($jumlah, $element['jumlah']);

                    $persen = (100 - ($produknya['diskon_flash_sale'] ?? $produknya['diskon'])) / 100;
                    $hasil = isset($produknya['harga_flash_sale']) ? (int)$produknya['harga_flash_sale'] : round($persen * $produknya['harga']);
                    $subtotal += $hasil * $element['jumlah'];
                    $dimensi = $this->normalizeProductDimensions($produknya['dimensi'] ?? '');
                    $shippingWeightDetails[] = [
                        'name' => $produknya['nama'],
                        'variant' => $element['varian'],
                        'quantity' => (int)$element['jumlah'],
                        'weight_kg' => (float)str_replace(',', '.', (string)($produknya['berat'] ?? 0)),
                        'total_weight_kg' => max(0, (float)str_replace(',', '.', (string)($produknya['berat'] ?? 0))) * (int)$element['jumlah'],
                        'dimension' => $dimensi['raw'],
                    ];

                    array_push($produkJson, array(
                        'name' => $produknya['nama'] . " (" . $element['varian'] . ")",
                        // 'description' => $produknya['deskripsi'],
                        'value' => $hasil,
                        'length' => $dimensi['length'],
                        'width' => $dimensi['width'],
                        'height' => $dimensi['height'],
                        'weight' => (float)$produknya['berat'],
                        'quantity' => (int)$element['jumlah'],
                    ));

                    //cek stok habis
                    if (count(json_decode($produknya['varian'], true)) > count(explode(",", $produknya['stok'])))
                        $stokSelected = $produknya['stok'];
                    else
                        $stokSelected = explode(",", $produknya['stok'])[array_search($element['varian'], json_decode($produknya['varian'], true))];
                    if ((int)$stokSelected - (int)$element['jumlah'] < 0)
                        return redirect()->to('cart');

                        // cek apakah barang ada kaca apa ga
                        if($produknya['kaca'] == true) {
                            $totalkaca += (int)$element['jumlah'] * 25000;
                        }

                    foreach ($preorderByProductId[(string)$element['id']] ?? [] as $preorderRow) {
                        $potonganPreorder += ((int)$produknya['harga'] - (int)$preorderRow['harga']) * (int)$element['jumlah'];
                    }
                } else {
                    array_push($indElementNotFound, $ind);
                }
            }
            $total = $subtotal;
        }

        if (count($indElementNotFound) > 0) {
            foreach ($indElementNotFound as $ind) {
                unset($keranjang[$ind]);
            }
            $keranjangBaru = array_values($keranjang);
            session()->set(['keranjang' => $keranjangBaru]);
            if ($email != 'tamu')
                $this->pembeliModel->where('email_user', $email)->set(['keranjang' => json_encode($keranjangBaru)])->update();
            return redirect()->to('/checkout');
        }

        if (empty($produk)) {
            session()->setFlashdata('msg', 'Keranjang masih kosong. Silakan pilih produk terlebih dahulu sebelum checkout.');
            return redirect()->to('/cart');
        }

        $shippingWeightGrams = $this->calculateCartShippingWeightGrams($keranjang, $productsById ?? []);

       
        // $curl = curl_init();
        // curl_setopt_array($curl, array(
        //     CURLOPT_URL => "https://pro.rajaongkir.com/api/province",
        //     CURLOPT_SSL_VERIFYHOST => 2,
        //     CURLOPT_SSL_VERIFYPEER => true,
        //     CURLOPT_RETURNTRANSFER => true,
        //     CURLOPT_ENCODING => "",
        //     CURLOPT_MAXREDIRS => 10,
        //     CURLOPT_TIMEOUT => 30,
        //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        //     CURLOPT_CUSTOMREQUEST => "GET",
        //     CURLOPT_HTTPHEADER => array(
        //         "key: " . (string) env('RAJAONGKIR_API_KEY', '')
        //     ),
        // ));
        // $response = curl_exec($curl);
        // $err = curl_error($curl);
        // curl_close($curl);
        // if ($err) {
        //     return "cURL Error #:" . $err;
        // }
        // $provinsi = json_decode($response, true);
        
        //Dapatkan data provinsi
        $provinsi = $this->provinsiModel->getProvinsi();


        if (count($alamat) > 0) {
            // $curl = curl_init();
            // curl_setopt_array($curl, array(
            //     CURLOPT_URL => "https://pro.rajaongkir.com/api/city?province=" . $alamat['prov_id'],
            //     CURLOPT_SSL_VERIFYHOST => 2,
            //     CURLOPT_SSL_VERIFYPEER => true,
            //     CURLOPT_RETURNTRANSFER => true,
            //     CURLOPT_ENCODING => "",
            //     CURLOPT_MAXREDIRS => 10,
            //     CURLOPT_TIMEOUT => 30,
            //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            //     CURLOPT_CUSTOMREQUEST => "GET",
            //     CURLOPT_HTTPHEADER => array(
            //         "key: " . (string) env('RAJAONGKIR_API_KEY', '')
            //     ),
            // ));
            // $response = curl_exec($curl);
            // $err = curl_error($curl);
            // curl_close($curl);
            // if ($err) {
            //     return "cURL Error #:" . $err;
            // }
            // $kota = json_decode($response, true);
            $kota = $this->kabupatenModel->getKabupatenByProvinsi($alamat['prov_id']);

            // $curl = curl_init();
            // curl_setopt_array($curl, array(
            //     CURLOPT_URL => "https://pro.rajaongkir.com/api/subdistrict?city=" . $alamat['kab_id'],
            //     CURLOPT_SSL_VERIFYHOST => 2,
            //     CURLOPT_SSL_VERIFYPEER => true,
            //     CURLOPT_RETURNTRANSFER => true,
            //     CURLOPT_ENCODING => "",
            //     CURLOPT_MAXREDIRS => 10,
            //     CURLOPT_TIMEOUT => 30,
            //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            //     CURLOPT_CUSTOMREQUEST => "GET",
            //     CURLOPT_HTTPHEADER => array(
            //         "key: " . (string) env('RAJAONGKIR_API_KEY', '')
            //     ),
            // ));
            // $response = curl_exec($curl);
            // $err = curl_error($curl);
            // curl_close($curl);
            // if ($err) {
            //     return "cURL Error #:" . $err;
            // }
            // $kec = json_decode($response, true);
            $kec = $this->kecamatanModel->getKecamatanByKabupaten($alamat['kab_id']);

            // $curl = curl_init();
            // curl_setopt_array($curl, array(
            //     CURLOPT_URL => "https://dakotacargo.co.id/api/api_glb_M_kodepos.asp?key=[configured-in-env]&id=[configured-in-env]&aKec=" . rawurlencode($alamat['kec']),
            //     CURLOPT_SSL_VERIFYHOST => 2,
            //     CURLOPT_SSL_VERIFYPEER => true,
            //     CURLOPT_RETURNTRANSFER => true,
            //     CURLOPT_ENCODING => "",
            //     CURLOPT_MAXREDIRS => 10,
            //     CURLOPT_TIMEOUT => 30,
            //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            //     CURLOPT_CUSTOMREQUEST => "GET",
            // ));
            // $response = curl_exec($curl);
            // $err = curl_error($curl);
            // curl_close($curl);
            // if ($err) {
            //     return "cURL Error #:" . $err;
            // }
            // $desa = json_decode($response, true);
            $desa = $this->kelurahanModel->getKelurahanByKecamatan($alamat['kec_id']);
        }

        

        $user = [
            'nama' => $email == 'tamu' ? (session()->getFlashdata('namaPen') ? session()->getFlashdata('namaPen') : '') : $nama,
            'alamat' => $alamat,
            'nohp' => $email == 'tamu' ? (session()->getFlashdata('nohpPen') ? session()->getFlashdata('nohpPen') : '') : $nohp,
            'email' => $email,
        ];

        //voucher

        // if ($email != 'tamu' && in_array($email, $this->emailUjiCoba)) {
        //     //voucher member baru
        //     $voucherMemberBaru = $this->voucherModel->getVoucher(1);
        //     if ($voucherMemberBaru) {
        //         if (!in_array($email, json_decode($voucherMemberBaru['list_email'], true))) {
        //             array_push($voucher, $voucherMemberBaru);
        //         }
        //     }
        // }
        $voucher = $email !== 'tamu' ? $this->getUsableClaimedVouchersForEmail((string)$email) : [];
        $diskonVoucher = 0;
        $voucherSelected = false;
        if (session()->get('voucher')) {
            $voucherDetail = $this->voucherClaimedModel->getVoucher(session()->get('voucher'));

            if (!$voucherDetail) {
                session()->remove('voucher');
                return redirect()->to('/checkout');
            }

            if (($voucherDetail['email_user'] ?? '') !== $email) {
                session()->remove('voucher');
                session()->setFlashdata('msg', 'Voucher tidak tersedia untuk akun Kamu');
                return redirect()->to('/checkout');
            }

            if (!$this->voucherClaimedMasihBisaDipakai($voucherDetail)) {
                session()->setFlashdata('msg', 'Voucher sudah tidak tersedia atau sudah melewati periode promo');
                session()->remove('voucher');
                return redirect()->to('/checkout');
            }

            $diskonVoucher = $this->hitungDiskonVoucher($voucherDetail, $total);
            $voucherSelected = $voucherDetail;
        }

        //hitung point
        $pointSummary = $this->syncLunaPointExpiry($email, session()->get("poin"));
        $poin = (int)$pointSummary['active_balance'];
        if ($poin > ($total - $diskonVoucher - $potonganPreorder)) {
            $poin = $total - $diskonVoucher - $potonganPreorder;
        }

        // $voucherSelected = [
        //     'id' => 1,
        //     'nama' => 'Member Baru',
        //     'satuan' => 'persen',
        //     'nominal' => 5,
        //     'berakhir' => '0000-00-00',
        //     'list_email' => [],
        //     'jenis' => 'member'
        // ];

        // $voucher = [
        //     [
        //         'id' => 1,
        //         'nama' => 'Member Baru',
        //         'satuan' => 'persen',
        //         'nominal' => 5,
        //         'berakhir' => '0000-00-00',
        //         'list_email' => [],
        //         'jenis' => 'member'
        //     ]
        // ];

        $ppn = ((float)$this->konstantaModel->getKonstantaById(1)['value']) / 100;
        $biayaAdmin = 4000 + (4000 * $ppn);

        $gantiKaca = \App\Services\Payments\GlassProtectionSelection::resolve(
            null,
            session()->get('gantiKaca'),
            (int)$totalkaca
        );

        $data = [
            'title' => 'Check Out',
            'addressBook' => $addressBook,
            'addressBookAvailable' => $addressBookAvailable,
            'produk' => $produk,
            'produkJson' => json_encode($produkJson),
            'alamatJson' => json_encode($alamat),
            'jumlah' => $jumlah,
            'shippingWeightGrams' => $shippingWeightGrams,
            'shippingWeightDetails' => $shippingWeightDetails,
            'user' => $user,
            'total' => $total,
            'subtotal' => $subtotal,
            'provinsi' => isset($provinsi) ? $provinsi : [],
            'kabupaten' => isset($kota) ? $kota : [],
            'kecamatan' => isset($kec) ? $kec : [],
            'desa' => isset($desa) ? $desa : [],
            'keranjang' => $keranjang,
            'keranjangJson' => json_encode($keranjang),
            'voucher' => $voucher,
            'activeVoucher' => session()->get('voucher'), //session()->get('voucher'), //isinya id voucher,
            'diskonVoucher' => $diskonVoucher,
            'data' => base64_encode(json_encode([
                'keranjang' => $keranjang,
                'diskonVoucher' => $diskonVoucher,
                'voucherSelected' => $voucherSelected
            ])),
            'voucherSelected' => $voucherSelected,
            'msg' => session()->getFlashdata('msg'),
            'emailUji' => $this->emailUjiCoba,
            // 'paket' => $paketFilter,
            // 'paketJson' => json_encode($paketFilter),
            'potonganPreorder' => $potonganPreorder,
            'poin' => $poin,
            'usepoin' => session()->get('usepoin'),
            'biayaAdmin' => $biayaAdmin,
            'totalkaca' => $totalkaca,
            'gantiKaca' => $gantiKaca,
        ];
        // return view('pages/' . (in_array($email, $this->emailUjiCoba) ? 'checkoutcore' : 'checkout'), $data);
        $checkoutKey = (string) session()->get('website_checkout_idempotency_key');
        if (!preg_match('/^[a-f0-9]{64}$/D', $checkoutKey)) {
            $checkoutKey = bin2hex(random_bytes(32));
            session()->set('website_checkout_idempotency_key', $checkoutKey);
        }
        $data['checkoutIdempotencyKey'] = $checkoutKey;
        return view('pages/checkoutcorecc', $data);
    }
    public function getBiayaAdminMidtrans()
    {
        $bodyJson = $this->request->getBody();
        $body = json_decode($bodyJson, true);
        // [
        //     'bank' => 'bri',
        //     'nominal' => 20000 
        // ]

        $biayaAdmin = 0;
        $pembayaran = $body['bank'] ?? '';
        $gross_amount = (float)($body['nominal'] ?? 0);
        $banks = ['bca', 'bri', 'bni', 'mandiri', 'permata', 'cimb'];
        if (in_array($pembayaran, $banks)) {
            $konstantaPpn = $this->konstantaModel->getKonstantaById(1);
            $ppn = ((float)($konstantaPpn['value'] ?? 0)) / 100;
            $biayaAdmin = 4000 + (4000 * $ppn);
        } else if ($pembayaran == 'gopay' || $pembayaran == 'shopeepay') {
            $biayaAdmin = $gross_amount * 0.02;
        } else if ($pembayaran == 'qris') {
            $biayaAdmin = $gross_amount * 0.007;
        } else if ($pembayaran == 'dana') {
            $biayaAdmin = $gross_amount * 0.015;
        } else if ($pembayaran == 'card') {
            $biayaAdmin = $gross_amount * 0.029 + 2000;
        }
        return $this->response->setJSON(['biayaAdmin' => ceil($biayaAdmin)], false);
    }
    private function getAllSelectAlamat()
    {
        $bodyJson = $this->request->getBody();
        $alamat = json_decode($bodyJson, true);
        $rajaOngkirKey = trim((string) env('RAJAONGKIR_API_KEY', ''));
        $dakotaApiKey = trim((string) env('DAKOTA_API_KEY', ''));
        $dakotaClientId = trim((string) env('DAKOTA_CLIENT_ID', ''));
        if ($rajaOngkirKey === '' || $dakotaApiKey === '' || $dakotaClientId === '') {
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false,
                'message' => 'Layanan alamat sementara tidak tersedia.',
            ]);
        }

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://pro.rajaongkir.com/api/province",
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "GET",
            CURLOPT_HTTPHEADER => array(
                "key: " . $rajaOngkirKey
            ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if ($err) {
            return "cURL Error #:" . $err;
        }
        $provinsi = json_decode($response, true);

        if (count($alamat) > 0) {
            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://pro.rajaongkir.com/api/city?province=" . $alamat['prov_id'],
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
                CURLOPT_HTTPHEADER => array(
                    "key: " . $rajaOngkirKey
                ),
            ));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            curl_close($curl);
            if ($err) {
                return "cURL Error #:" . $err;
            }
            $kota = json_decode($response, true);

            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://pro.rajaongkir.com/api/subdistrict?city=" . $alamat['kab_id'],
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
                CURLOPT_HTTPHEADER => array(
                    "key: " . $rajaOngkirKey
                ),
            ));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            curl_close($curl);
            if ($err) {
                return "cURL Error #:" . $err;
            }
            $kec = json_decode($response, true);

            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://dakotacargo.co.id/api/api_glb_M_kodepos.asp?key=" . rawurlencode($dakotaApiKey) . "&id=" . rawurlencode($dakotaClientId) . "&aKec=" . rawurlencode((string) ($alamat['kec'] ?? '')),
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
            ));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            curl_close($curl);
            if ($err) {
                return "cURL Error #:" . $err;
            }
            $desa = json_decode($response, true);
        }

        $data = [
            'provinsi' => $provinsi["rajaongkir"]["results"],
            'kabupaten' => isset($kota) ? $kota["rajaongkir"]["results"] : [],
            'kecamatan' => isset($kec) ? $kec["rajaongkir"]["results"] : [],
            'desa' => isset($desa) ? $desa : [],
            'user' => ['alamat' => $alamat]
        ];
        return view('pages/checkoutAlamat', $data);
    }

    public function useVoucher($id_voucher)
    {
        $email = session()->get('email');
        if ($email == 'tamu') {
            session()->setFlashdata('msg', 'Login member untuk menggunakan voucher');
            return redirect()->to('/checkout');
        }

        $voucherDetail = $this->voucherClaimedModel->getVoucher($id_voucher);
        if (!$voucherDetail) {
            session()->setFlashdata('msg', 'Voucher tidak ditemukan');
            session()->remove('voucher');
            return redirect()->to('/checkout');
        }

        if (($voucherDetail['email_user'] ?? '') !== $email) {
            session()->setFlashdata('msg', 'Voucher tidak tersedia untuk akun Kamu');
            session()->remove('voucher');
            return redirect()->to('/checkout');
        }

        if (!$this->voucherClaimedMasihBisaDipakai($voucherDetail)) {
            session()->setFlashdata('msg', 'Voucher sudah tidak tersedia atau sudah melewati periode promo');
            session()->remove('voucher');
            return redirect()->to('/checkout');
        }

        session()->set('voucher', $id_voucher);
        return redirect()->to('/checkout');
    }
    public function cancelVoucher($id_voucher)
    {
        session()->remove('voucher');
        return redirect()->to('/checkout');
    }
    public function updateAlamat($dataString, $dataLain)
    {
        $email = session()->get("email");
        $a = explode("&", $dataString);
        $arr = [
            "prov_id" => explode("-", $a[0])[0],
            "prov" => explode("-", $a[0])[1],
            "kab_id" => explode("-", $a[1])[0],
            "kab" => explode("-", $a[1])[1],
            "kec_id" => explode("-", $a[2])[0],
            "kec" => explode("-", $a[2])[1],
            "desa" => explode("-", $a[3])[0],
            "kodepos" => explode("-", $a[3])[1],
            "add" => $a[4],
            "alamat" => $a[5],
        ];
        if ($email != 'tamu')
            $this->pembeliModel->where('email_user', $email)->set([
                'alamat' => json_encode($arr),
            ])->update();

        if ($dataLain != '0') {
            $stringDataLain = explode("&", $dataLain);
            session()->setFlashdata('emailPem', $stringDataLain[0]);
            session()->setFlashdata('namaPem', $stringDataLain[1]);
            session()->setFlashdata('nohpPem', $stringDataLain[2]);
            session()->setFlashdata('namaPen', $stringDataLain[3]);
            session()->setFlashdata('nohpPen', $stringDataLain[4]);
        }
        session()->set(['alamat' => $arr]);
        return redirect()->to('/checkout');
    }
    public function getKota($id_prov)
    {
        // $curl = curl_init();
        // curl_setopt_array($curl, array(
        //     CURLOPT_URL => "https://pro.rajaongkir.com/api/city?province=" . $id_prov,
        //     CURLOPT_SSL_VERIFYHOST => 2,
        //     CURLOPT_SSL_VERIFYPEER => true,
        //     CURLOPT_RETURNTRANSFER => true,
        //     CURLOPT_ENCODING => "",
        //     CURLOPT_MAXREDIRS => 10,
        //     CURLOPT_TIMEOUT => 30,
        //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        //     CURLOPT_CUSTOMREQUEST => "GET",
        //     CURLOPT_HTTPHEADER => array(
        //         "key: " . (string) env('RAJAONGKIR_API_KEY', '')
        //     ),
        // ));
        // $response = curl_exec($curl);
        // $err = curl_error($curl);
        // curl_close($curl);
        // if ($err) {
        //     return "cURL Error #:" . $err;
        // }
        // $kota = json_decode($response, true);
        $kota = $this->kabupatenModel->getKabupatenByProvinsi($id_prov);
        
        return $this->response->setJSON($kota, false);
    }
    public function getKec($id_kota)
    {
        // $curl = curl_init();
        // curl_setopt_array($curl, array(
        //     CURLOPT_URL => "https://pro.rajaongkir.com/api/subdistrict?city=" . $id_kota,
        //     CURLOPT_SSL_VERIFYHOST => 2,
        //     CURLOPT_SSL_VERIFYPEER => true,
        //     CURLOPT_RETURNTRANSFER => true,
        //     CURLOPT_ENCODING => "",
        //     CURLOPT_MAXREDIRS => 10,
        //     CURLOPT_TIMEOUT => 30,
        //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        //     CURLOPT_CUSTOMREQUEST => "GET",
        //     CURLOPT_HTTPHEADER => array(
        //         "key: " . (string) env('RAJAONGKIR_API_KEY', '')
        //     ),
        // ));
        // $response = curl_exec($curl);
        // $err = curl_error($curl);
        // curl_close($curl);
        // if ($err) {
        //     return "cURL Error #:" . $err;
        // }
        // $kec = json_decode($response, true);
        $kec = $this->kecamatanModel->getKecamatanByKabupaten($id_kota);
        return $this->response->setJSON($kec, false);
    }
    public function getKode($kec)
    {
        // $curl = curl_init();
        // curl_setopt_array($curl, array(
        //     CURLOPT_URL => "https://dakotacargo.co.id/api/api_glb_M_kodepos.asp?key=[configured-in-env]&id=[configured-in-env]&aKec=" . rawurlencode($kec),
        //     CURLOPT_SSL_VERIFYHOST => 2,
        //     CURLOPT_SSL_VERIFYPEER => true,
        //     CURLOPT_RETURNTRANSFER => true,
        //     CURLOPT_ENCODING => "",
        //     CURLOPT_MAXREDIRS => 10,
        //     CURLOPT_TIMEOUT => 30,
        //     CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        //     CURLOPT_CUSTOMREQUEST => "GET",
        // ));
        // $response = curl_exec($curl);
        // $err = curl_error($curl);
        // curl_close($curl);
        // if ($err) {
        //     return "cURL Error #:" . $err;
        // }
        // $kode = json_decode($response, true);
        $kode = $this->kelurahanModel->getKelurahanByKecamatan($kec);
        return $this->response->setJSON($kode, false);
    }

    public function shippingQuote()
    {
        $email = session()->get('email');
        if (!$email || $email === 'tamu') {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Silakan login terlebih dahulu.',
            ]);
        }

        $throttler = service('throttler');
        $accountKey = hash('sha256', strtolower(trim((string)$email)));
        $ipKey = hash('sha256', (string)$this->request->getIPAddress());
        if (!$throttler->check('lunarea-web-shipping-quote-account-' . $accountKey, 12, 60)
            || !$throttler->check('lunarea-web-shipping-quote-ip-' . $ipKey, 30, 60)
        ) {
            return $this->response->setStatusCode(429)->setJSON([
                'success' => false,
                'message' => 'Terlalu banyak permintaan ongkir. Tunggu sebentar lalu coba lagi.',
            ]);
        }

        $keranjang = session()->get('keranjang') ?: [];
        if (empty($keranjang)) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Keranjang masih kosong.',
            ]);
        }

        $payload = $this->request->getJSON(true) ?: $this->request->getPost();
        $address = $this->normalizeShippingAddressPayload($payload);

        if ((int)$address['provinsi_id'] <= 0 || (int)$address['kabupaten_id'] <= 0 || (int)$address['kecamatan_id'] <= 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Alamat pengiriman belum lengkap.',
            ]);
        }

        $weightGrams = $this->calculateCartShippingWeightGrams($keranjang);
        $service = new ShippingService();
        $quotes = $service->getQuotes($email, $keranjang, $address, $weightGrams);

        return $this->response->setJSON([
            'success' => true,
            'data' => [
                'weight_grams' => $weightGrams,
                'quotes' => $quotes,
                'message' => empty($quotes) ? 'Belum ada pilihan pengiriman otomatis untuk alamat ini. Silakan hubungi admin untuk konfirmasi ongkir.' : null,
            ],
        ]);
    }

    protected function normalizeShippingAddressPayload(array $payload): array
    {
        $provinsiId = (int)($payload['provinsi_id'] ?? $payload['provinsi'] ?? 0);
        $kabupatenId = (int)($payload['kabupaten_id'] ?? $payload['kabupaten'] ?? 0);
        $kecamatanId = (int)($payload['kecamatan_id'] ?? $payload['kecamatan'] ?? 0);
        $kelurahanId = (int)($payload['kelurahan_id'] ?? $payload['kelurahan'] ?? 0);

        $provinsi = $provinsiId > 0 ? $this->provinsiModel->where('id', $provinsiId)->first() : null;
        $kabupaten = $kabupatenId > 0 ? $this->kabupatenModel->where('id', $kabupatenId)->first() : null;
        $kecamatan = $kecamatanId > 0 ? $this->kecamatanModel->where('id', $kecamatanId)->first() : null;
        $kelurahan = $kelurahanId > 0 ? $this->kelurahanModel->where('id', $kelurahanId)->first() : null;

        return [
            'provinsi_id' => $provinsiId,
            'kabupaten_id' => $kabupatenId,
            'kecamatan_id' => $kecamatanId,
            'kelurahan_id' => $kelurahanId,
            'kodepos' => (string)($payload['kodepos'] ?? ($kelurahan['kodepos'] ?? '')),
            'provinsi_label' => (string)($provinsi['label'] ?? ''),
            'kabupaten_label' => (string)($kabupaten['label'] ?? ''),
            'kecamatan_label' => (string)($kecamatan['label'] ?? ''),
            'kelurahan_label' => (string)($kelurahan['label'] ?? ''),
            'rajaongkir_destination_id' => (string)($payload['rajaongkir_destination_id'] ?? ''),
        ];
    }

    protected function calculateCartShippingWeightGrams(array $keranjang, ?array $productsById = null): int
    {
        if ($productsById === null) {
            $productsById = $this->barangModel->getBarangByIds(array_column($keranjang, 'id'), ['id', 'berat']);
        }
        $actualKg = 0.0;

        foreach ($keranjang as $element) {
            $produknya = $productsById[(string)($element['id'] ?? '')] ?? null;
            if (!$produknya) {
                continue;
            }

            $qty = max(1, (int)($element['jumlah'] ?? 1));
            $weightKg = (float)str_replace(',', '.', (string)($produknya['berat'] ?? 0));
            $actualKg += max(0, $weightKg) * $qty;
        }

        return max(1000, (int)ceil($actualKg * 1000));
    }

    private function getPaket($asal, $tujuan, $berat, $kurir)
    {
        $rajaOngkirKey = trim((string) env('RAJAONGKIR_API_KEY', ''));
        if ($rajaOngkirKey === '') {
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false,
                'message' => 'Layanan ongkir sementara tidak tersedia.',
            ]);
        }
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://pro.rajaongkir.com/api/cost",
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POSTFIELDS => "origin=" . $asal . "&originType=subdistrict&destination=" . $tujuan . "&destinationType=subdistrict&weight=" . $berat . "&courier=" . $kurir,
            CURLOPT_HTTPHEADER => array(
                "content-type: application/x-www-form-urlencoded",
                "key: " . $rajaOngkirKey
            ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if ($err) {
            return "cURL Error #:" . $err;
        }
        $paket = json_decode($response, true);
        return $this->response->setJSON($paket, false);
    }
    public function actionPayCore()
    {
        $email = session()->get('email');
        $pembayaran = $this->request->getVar('pembayaran');

        // Server-side enforcement: never trust a checkout form to establish this profile value.
        if ((string) session('role') === '0' && $email && $email !== 'tamu') {
            $db = db_connect();
            if (!$db->fieldExists('gender', 'pembeli')) {
                session()->setFlashdata('msg', 'Pengaturan profil sedang disiapkan. Silakan coba kembali nanti.');
                return redirect()->to('/account');
            }
            $buyer = $this->pembeliModel->getPembeli((string) $email) ?: [];
            if (!in_array((string) ($buyer['gender'] ?? ''), ['pria', 'wanita'], true)) {
                session()->setFlashdata('msg', 'Pilih jenis kelamin di profil sebelum melanjutkan pembelian.');
                return redirect()->to('/account');
            }
        }

        if ($email == 'tamu') {
            if (!$this->validate([
                'emailPem' => ['rules' => 'required'],
                'nama' => ['rules' => 'required'],
                'nohp' => ['rules' => 'required'],
                'provinsi' => ['rules' => 'required'],
                'kota' => ['rules' => 'required'],
                'kecamatan' => ['rules' => 'required'],
                'kodepos' => ['rules' => 'required'],
                'alamat_add' => ['rules' => 'required'],
                'alamat' => ['rules' => 'required'],
            ])) {
                $validation = \Config\Services::validation();
                session()->setFlashdata('msg', 'Terdapat data yang masih kosong');
                return redirect()->to('/checkout')->withInput();
            }
        } else {
            if (!$this->validate([
                'provinsi' => ['rules' => 'required'],
                'kota' => ['rules' => 'required'],
                'kecamatan' => ['rules' => 'required'],
                'kodepos' => ['rules' => 'required'],
                'alamat_add' => ['rules' => 'required'],
                'alamat' => ['rules' => 'required'],
            ])) {
                $validation = \Config\Services::validation();
                session()->setFlashdata('msg', 'Terdapat data yang masih kosong');
                return redirect()->to('/checkout')->withInput();
            }
        }
        if ($pembayaran == 'card') {
            if (!$this->validate([
                'tokencc' => ['rules' => 'required'],
            ])) {
                $validation = \Config\Services::validation();
                session()->setFlashdata('msg', 'Terdapat data yang masih kosong');
                return redirect()->to('/checkout')->withInput();
            }
        }

        $sessionEmail = (string)session()->get('email');
        $email = PaymentSafety::normalizeEmail($sessionEmail === 'tamu' ? (string)$this->request->getVar('emailPem') : $sessionEmail);
        $isSandboxCheckout = session()->get('isLogin') && $sessionEmail !== 'tamu' && PaymentSafety::isTestEmail($sessionEmail, $this->emailUjiCoba);
        $nama = $this->request->getVar('nama') ? $this->request->getVar('nama') : session()->get('nama');
        $nohp = $this->request->getVar('nohp') ? $this->request->getVar('nohp') : session()->get('nohp');
        $prov = $this->request->getVar('provinsi');
        $kab = $this->request->getVar('kota');
        $kec = $this->request->getVar('kecamatan');
        $kode = $this->request->getVar('kodepos');
        $alamatAdd = $this->request->getVar('alamat_add');
        $alamatLengkap = $this->request->getVar('alamat');
        $note = $this->request->getVar('note');
        $keranjang = session()->get('keranjang');
        $checkoutCartFingerprint = \App\Services\Payments\CheckoutIdempotencyLedger::fingerprint(is_array($keranjang) ? $keranjang : []);
        $tokencc = $this->request->getVar('tokencc');
        $shippingQuoteToken = trim((string)$this->request->getVar('shipping_quote_token'));

        // if ($email == 'galih8.4.2001@gmail.com') {
        //     return $this->response->setJSON($this->request->getVar(), false);
        // }

        $alamat = [
            "prov_id" => explode("-", $prov)[0],
            "prov" => explode("-", $prov)[1],
            "kab_id" => explode("-", $kab)[0],
            "kab" => explode("-", $kab)[1],
            "kec_id" => explode("-", $kec)[0],
            "kec" => explode("-", $kec)[1],
            "desa" => explode("-", $kode)[0],
            "kodepos" => explode("-", $kode)[1],
            "add" => $alamatAdd,
            "alamat" => $alamatLengkap,
        ];

        try {
            $shippingSelectionRequired = $this->shippingMethodModel->where('is_active', 1)->countAllResults() > 0;
        } catch (\Throwable $e) {
            $shippingSelectionRequired = false;
        }
        if ($shippingSelectionRequired && $shippingQuoteToken === '') {
            session()->setFlashdata('msg', 'Silakan pilih metode pengiriman terlebih dahulu.');
            return redirect()->to('/checkout')->withInput();
        }

        $cariUser = $this->pembeliModel->getPembeli($email);
        if ($cariUser) {
            $this->pembeliModel->where('email_user', $email)->set([
                'alamat' => json_encode($alamat),
            ])->update();
        }

        $produk = [];
        $subtotal = 0;
        $itemDetails = [];
        $flashSaleProductsById = $this->manualFlashSaleProductsById();
        $preorder = $this->preorderBarangModel->where(['email_customer' => $email])->findAll();
        $preorderByProductId = [];
        foreach ($preorder as $preorderRow) {
            $preorderByProductId[(string)$preorderRow['id_barang']][] = $preorderRow;
        }
        $potonganPreorder = 0;
        $totalkaca = 0;

        if (!empty($keranjang)) {
            $productsById = $this->barangModel->getBarangByIds(array_column($keranjang, 'id'), [
                'id', 'nama', 'harga', 'berat', 'kaca', 'diskon',
            ]);
            $lunaIdentityEnabled = filter_var(env('LUNA_PRODUCT_IDENTITY_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
            try {
                $lunaIdentities = $lunaIdentityEnabled
                    ? $this->konstantaModel->getLunaProductIdentities(array_keys($productsById))
                    : [];
            } catch (\Throwable $error) {
                session()->setFlashdata('msg', 'Produk atau varian perlu diperiksa admin sebelum pesanan dilanjutkan.');
                return redirect()->to('/checkout');
            }

            foreach ($keranjang as $ind => $element) {
                $productId = (string)($element['id'] ?? '');
                $produknya = $productsById[$productId] ?? null;
                if (!$produknya) {
                    session()->setFlashdata('msg', 'Salah satu produk keranjang sudah tidak tersedia. Periksa kembali keranjang Anda.');
                    return redirect()->to('/cart');
                }
                $flashSale = $flashSaleProductsById[$productId] ?? null;
                if ($flashSale) {
                    $produknya['harga_flash_sale'] = $flashSale['harga_flash_sale'];
                    $produknya['diskon_flash_sale'] = $flashSale['diskon'];
                }
                $persen = (100 - ($produknya['diskon_flash_sale'] ?? $produknya['diskon'])) / 100;
                $hasil = isset($produknya['harga_flash_sale']) ? (int)$produknya['harga_flash_sale'] : (int)round($persen * $produknya['harga']);
                $subtotal += $hasil * (int)$element['jumlah'];
                $orderItem = [
                    'id' => $produknya['id'],
                    'name' => $produknya['nama'] . ' (' . $element['varian'] . ')',
                    'value' => $hasil,
                    'quantity' => (int)$element['jumlah'],
                ];
                if ($lunaIdentityEnabled) {
                    try {
                        $identity = $lunaIdentities[(string)$produknya['id']] ?? null;
                        if (!$identity) throw new \DomainException('Produk belum terhubung ke master MyLuna.');
                        $orderItem = \App\Services\Integrations\LunaProductIdentity::enrich($orderItem, $identity, (string)$element['varian']);
                    } catch (\Throwable $error) {
                        session()->setFlashdata('msg', 'Produk atau varian perlu diperiksa admin sebelum pesanan dilanjutkan.');
                        return redirect()->to('/checkout');
                    }
                }
                $produk[] = $orderItem;

                //untuk midtrans
                $item = array(
                    'id' => $produknya["id"],
                    'price' => $hasil,
                    'quantity' => (int)$element['jumlah'],
                    'name' => substr($produknya["nama"] . " (" . ucfirst($element['varian']) . ")", 0, 50),
                );
                array_push($itemDetails, $item);

                //masukin ke arrIdBarang untuk di cek masuk preorder atau tidak
                foreach ($preorderByProductId[$productId] ?? [] as $preorderRow) {
                    $potonganPreorder += ((int)$produknya['harga'] - (int)$preorderRow['harga']) * (int)$element['jumlah'];
                }
                
                //Hitung total kaca nya disini
                if ($produknya['kaca'] ==  true){
                    $totalkaca += (int)$element['jumlah'] * 25000;
                }
            }
        }
        $total = $subtotal;

        //voucher
        $diskonVoucher = 0;
        $voucherSelected = false;
        $cashback = 0;
        if (session()->get('voucher')) {
            $voucherDetail = $this->voucherClaimedModel->getVoucher(session()->get('voucher'));

            if (!$voucherDetail) {
                session()->remove('voucher');
                session()->setFlashdata('msg', 'Voucher tidak ditemukan');
                return redirect()->to('/checkout');
            }

            if (($voucherDetail['email_user'] ?? '') !== $email) {
                session()->remove('voucher');
                session()->setFlashdata('msg', 'Voucher tidak tersedia untuk akun Kamu');
                return redirect()->to('/checkout');
            }

            if (!$this->voucherClaimedMasihBisaDipakai($voucherDetail)) {
                session()->remove('voucher');
                session()->setFlashdata('msg', 'Voucher sudah tidak tersedia atau sudah melewati periode promo');
                return redirect()->to('/checkout');
            }

            if ($voucherDetail['jenis'] == 'cashback') {
                $cashback = (int)$voucherDetail['nominal'];
            } else {
                $diskonVoucher = $this->hitungDiskonVoucher($voucherDetail, $total);
            }
            $voucherSelected = $voucherDetail;
        }
        $data = [
            'keranjang' => $keranjang,
            'diskonVoucher' => $diskonVoucher,
            'voucherSelected' => $voucherSelected
        ];
        $voucher = $data['voucherSelected'];

        if ($data['diskonVoucher'] > 0) {
            array_push($itemDetails, [
                'id' => 'Diskon Voucher',
                'price' => -$data['diskonVoucher'],
                'quantity' => 1,
                'name' => 'Diskon Voucher ' . $voucherSelected['nama'],
            ]);
        }

        if ($potonganPreorder > 0) {
            array_push($itemDetails, [
                'id' => 'Potongan Preorder',
                'price' => -$potonganPreorder,
                'quantity' => 1,
                'name' => 'Potongan Preorder',
            ]);
        }

        //point
        $pointSummary = $this->syncLunaPointExpiry($email, session()->get('poin'), !$isSandboxCheckout);
        $poinSession = $pointSummary['points'];
        $usepoin = session()->get('usepoin');
        $poin = (int)$pointSummary['active_balance'];
        if ($poin > ($total - $diskonVoucher - $potonganPreorder)) {
            $poin = $total - $diskonVoucher - $potonganPreorder;
        }
        $poinDipakai = ($usepoin && $poin > 0) ? $poin : 0;
        if ($poinDipakai > 0) {
            //add poin di itemdetails
            array_push($itemDetails, [
                'id' => 'Luna Point',
                'price' => -$poinDipakai,
                'quantity' => 1,
                'name' => 'Luna Point',
            ]);

            // Production point deduction is deferred to the same locked DB
            // transaction that reserves stock and persists the order.
        }

        // The form submits an explicit boolean; fall back to the server-side choice for legacy clients.
        // Strict parsing prevents the string "false" from being treated as enabled by PHP.
        $gantiKaca = \App\Services\Payments\GlassProtectionSelection::resolve(
            $this->request->getPost('ganti-kaca'),
            session()->get('gantiKaca'),
            (int)$totalkaca
        );
        if ($gantiKaca) {
            array_push($itemDetails, [
                'id' => 'Ganti Kaca',
                'price' => $totalkaca,
                'quantity' => 1,
                'name' => 'Ganti Kaca',
            ]);
        }

        $shippingQuote = null;
        $shippingCost = 0;
        if ($shippingQuoteToken !== '') {
            $shippingAddress = $this->normalizeShippingAddressPayload([
                'provinsi_id' => explode("-", $prov)[0] ?? 0,
                'kabupaten_id' => explode("-", $kab)[0] ?? 0,
                'kecamatan_id' => explode("-", $kec)[0] ?? 0,
                'kelurahan_id' => explode("-", $kode)[0] ?? 0,
                'kodepos' => explode("-", $kode)[1] ?? '',
            ]);
            $shippingWeightGrams = $this->calculateCartShippingWeightGrams($keranjang ?: [], $productsById ?? null);
            $shippingService = new ShippingService();
            $shippingQuote = $shippingService->validateQuoteToken($shippingQuoteToken, $email, $keranjang ?: [], $shippingAddress, $shippingWeightGrams);

            if (!$shippingQuote) {
                session()->setFlashdata('msg', 'Pilihan pengiriman sudah tidak berlaku. Silakan pilih ulang pengiriman.');
                return redirect()->to('/checkout');
            }

            $shippingCost = max(0, (int)($shippingQuote['cost'] ?? 0));
            array_push($itemDetails, [
                'id' => 'Ongkir',
                'price' => $shippingCost,
                'quantity' => 1,
                'name' => substr('Ongkir ' . ($shippingQuote['courier_name'] ?? 'Pengiriman'), 0, 50),
            ]);
        }

        // Globally unique order IDs prevent concurrent web checkout sessions
        // from deriving the same sequence value from the latest row.
        $orderId = 'L' . bin2hex(random_bytes(16));
        // $customField = json_encode([
        //     'e' => $email,
        //     'n' => $nama,
        //     'h' => $nohp,
        //     'a' => $alamatLengkap,
        //     'i' => $produk,
        //     'nt' => $note,
        //     'v' => [
        //         'd' => $data['diskonVoucher'], //ini udah bentuk rupiah
        //         'id' => $voucher ? $voucher['id'] : false,
        //     ],
        //     'c' => $cashback
        // ]);
        $customField = '';

        $gross_amount = $total - $diskonVoucher - $potonganPreorder - $poinDipakai + ($gantiKaca ? $totalkaca : 0) + $shippingCost;
        $ppnPercent = in_array($pembayaran, ['bca', 'bri', 'bni', 'mandiri', 'permata', 'cimb'], true)
            ? (float)($this->konstantaModel->getKonstantaById(1)['value'] ?? 0)
            : 0.0;
        $biayaAdmin = (new \App\Services\Payments\CheckoutAmountCalculator())->adminFee(
            (string)$pembayaran,
            (int)$gross_amount,
            $ppnPercent
        );

        array_push($itemDetails, array(
            'id' => 'Biaya Admin',
            'price' => $biayaAdmin,
            'quantity' => 1,
            'name' => 'Biaya Admin',
        ));

        foreach ($itemDetails as &$item) {
            $item['id'] = substr((string)($item['id'] ?? ''), 0, 64);
            $item['price'] = (int)round((float)($item['price'] ?? 0));
            $item['quantity'] = max(1, (int)($item['quantity'] ?? 1));
            $item['name'] = substr((string)($item['name'] ?? $item['id']), 0, 50);
            unset($item['packed']);
        }
        unset($item);
        $gross_amount = (new \App\Services\Payments\CheckoutAmountCalculator())->totalFromItems($itemDetails);

        $arrPostField = [
            "transaction_details" => [
                "order_id" => $orderId,
                "gross_amount" => (int)$gross_amount,
            ],
            'customer_details' => array(
                'email' => $email,
                'phone' => $nohp,
                'first_name' => $nama,
            ),
            'item_details' => $itemDetails,
            "custom_field1" => substr($customField, 0, 255),
            "custom_field2" => substr($customField, 255, 255),
            "custom_field3" => substr($customField, 510, 255),
        ];

        switch ($pembayaran) {
            case 'bca':
                $arrPostField["payment_type"] = "bank_transfer";
                $arrPostField["bank_transfer"] = ["bank" => "bca"];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'bri':
                $arrPostField["payment_type"] = "bank_transfer";
                $arrPostField["bank_transfer"] = ["bank" => "bri"];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'bni':
                $arrPostField["payment_type"] = "bank_transfer";
                $arrPostField["bank_transfer"] = ["bank" => "bni"];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'cimb':
                $arrPostField["payment_type"] = "bank_transfer";
                $arrPostField["bank_transfer"] = ["bank" => "cimb"];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'permata':
                $arrPostField["payment_type"] = "permata";
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'mandiri':
                $arrPostField["payment_type"] = "echannel";
                $arrPostField["echannel"] = [
                    "bill_info1" => "Payment:",
                    "bill_info2" => "Online purchase"
                ];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 60,
                    "unit" => "minute"
                ];
                break;
            case 'qris':
                $arrPostField["payment_type"] = "qris";
                $arrPostField["qris"] = ["acquirer" => "gopay"];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 15,
                    "unit" => "minute"
                ];
                break;
            case 'gopay':
                $arrPostField["payment_type"] = "gopay";
                $arrPostField["gopay"] = [
                    "enable_callback" => true,
                    "callback_url" => "https://lunareafurniture.com/order/" . $arrPostField['transaction_details']['order_id']
                ];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 15,
                    "unit" => "minute"
                ];
                break;
            case 'shopeepay':
                $arrPostField["payment_type"] = "shopeepay";
                $arrPostField["shopeepay"] = ["callback_url" => "https://lunareafurniture.com/order/" . $arrPostField['transaction_details']['order_id']];
                $arrPostField['custom_expiry'] = [
                    "expiry_duration" => 15,
                    "unit" => "minute"
                ];
                break;
            case 'card':
                $arrPostField["payment_type"] = "credit_card";
                $arrPostField["credit_card"] = [
                    "token_id" => $tokencc
                ];
                break;
            case 'rekening':
                $arrPostField["payment_type"] = "rekening";
                break;
            default:
                session()->setFlashdata('msg', 'Tipe pembayaran tidak ditemukan');
                return redirect()->to('/checkout');
                break;
        }

        // dd($arrPostField);

        // Durable website checkout claim. A repeated POST (including a browser
        // retry after a timeout) must replay the original order, never call
        // Midtrans again with a new transaction ID.
        $checkoutIdempotencyKey = trim((string) $this->request->getPost('checkout_idempotency_key'));
        if (!preg_match('/^[a-f0-9]{64}$/D', $checkoutIdempotencyKey)) {
            session()->setFlashdata('msg', 'Sesi checkout tidak valid. Muat ulang halaman sebelum melanjutkan.');
            return redirect()->to('/checkout')->withInput();
        }
        $idempotencyIntent = $this->request->getPost();
        unset($idempotencyIntent['checkout_idempotency_key'], $idempotencyIntent['tokencc']);
        $csrfTokenName = (string) config('Security')->tokenName;
        if ($csrfTokenName !== '') unset($idempotencyIntent[$csrfTokenName]);
        $checkoutRequestHash = \App\Services\Payments\CheckoutIdempotencyLedger::fingerprint([
            'email' => $email,
            'cart' => $checkoutCartFingerprint,
            'intent' => $idempotencyIntent,
        ]);
        $db = \Config\Database::connect();
        $checkoutLedger = new \App\Services\Payments\CheckoutIdempotencyLedger($db);
        try {
            $claim = $checkoutLedger->claim($email, $checkoutIdempotencyKey, $checkoutRequestHash, $orderId);
        } catch (\Throwable $error) {
            log_message('error', 'Website checkout idempotency claim failed: {type}', ['type' => get_class($error)]);
            session()->setFlashdata('msg', 'Checkout sedang diperiksa. Jangan mengirim pembayaran lagi; periksa Pesanan Saya.');
            return redirect()->to('/checkout')->withInput();
        }
        if (($claim['result'] ?? '') === 'replay') {
            $originalId = (string) ($claim['order_id'] ?? '');
            if (($claim['state'] ?? '') === 'failed') {
                session()->set('website_checkout_idempotency_key', bin2hex(random_bytes(32)));
                session()->setFlashdata('msg', 'Percobaan checkout sebelumnya berhenti sebelum pembayaran dikirim. Periksa keranjang dan buat percobaan baru.');
                return redirect()->to('/checkout');
            }
            if (($claim['state'] ?? '') === 'completed') {
                $original = $this->pemesananModel->where(['id_midtrans' => $originalId, 'email_cus' => $email])->first();
                $originalStatus = (string) ($original['status'] ?? '');
                if (in_array($originalStatus, ['Kadaluarsa', 'Ditolak', 'Gagal', 'Dibatalkan'], true)) {
                    $freshKey = bin2hex(random_bytes(32));
                    session()->set('website_checkout_idempotency_key', $freshKey);
                    session()->setFlashdata('msg', 'Pembayaran sebelumnya sudah berakhir. Periksa status pesanan, lalu buat checkout baru jika diperlukan.');
                    return redirect()->to('/checkout');
                }
            }
            session()->setFlashdata('msg', 'Pesanan sedang dipastikan atau sudah tercatat. Periksa statusnya sebelum mencoba lagi.');
            return redirect()->to('/order/' . rawurlencode($originalId));
        }

        // Persist and reserve stock before contacting the payment provider.
        // Both website and Android use the same locked product rows.
        $initialStatus = $pembayaran === 'rekening' ? 'Menunggu Pembayaran Rekening' : 'Menunggu Pembayaran';
        $affiliateSnapshot = null;
        $affiliateCode = trim((string)session()->get('affiliate_referral_code'));
        if ($affiliateCode !== '' && !$isSandboxCheckout) {
            try {
                $affiliateSnapshot = (new \App\Services\Referrals\AndroidReferralProgram())
                    ->snapshotForOrder($email, $affiliateCode, 'website', max(0, (int)$subtotal - (int)$data['diskonVoucher'] - (int)$potonganPreorder));
            } catch (\Throwable $error) {
                log_message('warning', 'Website affiliate snapshot unavailable: {type}', ['type' => get_class($error)]);
            }
        }
        $initialPayment = [
            'order_id' => $orderId,
            'gross_amount' => (int)$arrPostField['transaction_details']['gross_amount'],
            'payment_type' => (string)$arrPostField['payment_type'],
            'transaction_status' => $pembayaran === 'rekening' ? 'pending-rekening' : 'pending',
            '_app_payment_environment' => $isSandboxCheckout ? 'sandbox' : 'production',
            '_app_checkout_channel' => 'website',
            '_app_eligible_subtotal' => max(0, (int)$subtotal - (int)$data['diskonVoucher'] - (int)$potonganPreorder),
            '_app_inventory_reserved' => !$isSandboxCheckout,
            '_app_payment_effects_applied' => false,
            '_app_glass_service' => ['selected' => $gantiKaca, 'amount' => $gantiKaca ? (int)$totalkaca : 0, 'unit_price' => 25000],
        ];
        if (is_array($affiliateSnapshot)) $initialPayment['_app_referral'] = $affiliateSnapshot;
        $reservedOrder = [
            'email_cus' => $email, 'nama_pen' => $nama, 'hp_pen' => $nohp,
            'alamat_pen' => $alamatLengkap, 'resi' => 'Menunggu pengiriman',
            'items' => json_encode($produk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'kurir' => $shippingQuote
                ? trim(($shippingQuote['courier_name'] ?? 'Pengiriman') . ' - ' . ($shippingQuote['service_name'] ?? $shippingQuote['service_code'] ?? '') . ' - Rp ' . number_format($shippingCost, 0, ',', '.'))
                : 'kosong',
            'id_midtrans' => $orderId, 'status' => $initialStatus,
            'data_mid' => json_encode($initialPayment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'note' => $note, 'diskonVoucher' => $data['diskonVoucher'],
            'idVoucher' => $voucher ? (int)$voucher['id_voucher'] : 0,
            'cashback' => $cashback, 'pakai_poin' => $poinDipakai,
        ];
        $reservationItems = array_map(static fn(array $item) => [
            'product_id' => (string)($item['id'] ?? ''),
            'variant' => (string)($item['varian'] ?? ''),
            'quantity' => (int)($item['jumlah'] ?? 0),
        ], is_array($keranjang) ? $keranjang : []);
        $db = \Config\Database::connect();
        try {
            (new \App\Services\Payments\InventoryOrderReservation($db))->reserveAndPersist(
                $reservationItems,
                function (\CodeIgniter\Database\BaseConnection $db) use (
                    $sessionEmail, $email, $isSandboxCheckout, $voucher, $poinDipakai,
                    $reservedOrder, $shippingQuoteToken, $shippingQuote, $shippingCost,
                    $orderId, $shippingSelectionRequired, $affiliateSnapshot
                ): array {
                    if ($sessionEmail !== 'tamu' && !$isSandboxCheckout) {
                        \App\Services\Payments\CustomerPendingOrderGuard::lockAndAssertNoPending($db, $email);
                        $claimId = $voucher ? (int)$voucher['id'] : 0;
                        $reservation = (new \App\Services\Payments\CustomerCheckoutReservation($db))->reserve(
                            $email, $claimId, $poinDipakai, null, false
                        );
                        $reservedOrder['idVoucher'] = (int)$reservation['voucher_id'];
                    }

                    if ($shippingSelectionRequired && $shippingQuoteToken === '') {
                        throw new \DomainException('Silakan pilih metode pengiriman terlebih dahulu.');
                    }
                    if ($shippingQuoteToken !== '') {
                        if (!$db->tableExists('shipping_quotes') || !$db->tableExists('order_shipments')) {
                            throw new \RuntimeException('Penyimpanan pengiriman belum tersedia.');
                        }
                        $quoteSql = $db->table('shipping_quotes')->where([
                            'token' => $shippingQuoteToken, 'email_user' => $email, 'used_at' => null,
                        ])->getCompiledSelect();
                        $lockedQuote = $db->query($quoteSql . ($db->DBDriver === 'SQLite3' ? '' : ' FOR UPDATE'))->getRowArray();
                        if (!$lockedQuote || strtotime((string)$lockedQuote['expires_at']) < time()
                            || (int)$lockedQuote['cost'] !== (int)$shippingCost) {
                            throw new \DomainException('Pilihan pengiriman berubah atau kedaluwarsa. Pilih ulang pengiriman.');
                        }
                        $marked = $db->table('shipping_quotes')->where(['id' => $lockedQuote['id'], 'used_at' => null])
                            ->update(['used_at' => date('Y-m-d H:i:s')]);
                        if (!$marked || $db->affectedRows() !== 1) {
                            throw new \DomainException('Pilihan pengiriman sudah dipakai. Pilih ulang pengiriman.');
                        }
                        $shipment = [
                            'id_midtrans' => $orderId, 'shipping_quote_token' => $shippingQuoteToken,
                            'shipping_method_code' => (string)$lockedQuote['shipping_method_code'],
                            'provider' => (string)$lockedQuote['provider'],
                            'courier_code' => $lockedQuote['courier_code'], 'courier_name' => $lockedQuote['courier_name'],
                            'service_code' => $lockedQuote['service_code'], 'service_name' => $lockedQuote['service_name'],
                            'shipping_cost' => (int)$lockedQuote['cost'], 'etd' => $lockedQuote['etd'],
                            'tracking_number' => null, 'shipping_status' => 'Menunggu pengiriman',
                        ];
                        if (\App\Services\Shipping\ShippingSubsidyPolicy::storageReady($db)) {
                            $pricing = \App\Services\Shipping\ShippingSubsidyPolicy::snapshot($shippingQuote);
                            if ($pricing) $shipment['shipping_pricing'] = json_encode($pricing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                        if (!$db->table('order_shipments')->insert($shipment)) {
                            throw new \RuntimeException('Informasi pengiriman tidak dapat disimpan.');
                        }
                    }

                    if (is_array($affiliateSnapshot)) {
                        (new \App\Services\Referrals\AndroidReferralProgram($db))->persistOrderAttribution($email, $affiliateSnapshot);
                    }
                    if (!$db->table('pemesanan')->insert($reservedOrder) || $db->transStatus() === false) {
                        throw new \RuntimeException('Pesanan tidak dapat disimpan.');
                    }
                    return $reservedOrder;
                },
                null,
                !$isSandboxCheckout
            );
        } catch (\DomainException $error) {
            $checkoutLedger->failBeforeCharge($email, $checkoutIdempotencyKey, $orderId);
            session()->set('website_checkout_idempotency_key', bin2hex(random_bytes(32)));
            session()->setFlashdata('msg', $error->getMessage());
            return redirect()->to('/checkout')->withInput();
        } catch (\Throwable $error) {
            $checkoutLedger->failBeforeCharge($email, $checkoutIdempotencyKey, $orderId);
            session()->set('website_checkout_idempotency_key', bin2hex(random_bytes(32)));
            log_message('error', 'Website checkout stock reservation failed: {type}', ['type' => get_class($error)]);
            session()->setFlashdata('msg', 'Stok atau status checkout berubah. Perbarui keranjang dan coba kembali.');
            return redirect()->to('/checkout')->withInput();
        }

        if ($pembayaran == 'rekening') {
            // Manual transfer has no remote charge call; the durable order is
            // the final result for this idempotency key.
            if (!$checkoutLedger->complete($email, $checkoutIdempotencyKey, $orderId)) {
                session()->setFlashdata('msg', 'Pesanan tersimpan dan sedang dipastikan. Periksa status pesanan sebelum mencoba lagi.');
                return redirect()->to('/order/' . rawurlencode($orderId));
            }
            session()->set('website_checkout_idempotency_key', bin2hex(random_bytes(32)));
            $manualNow = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta'));
            $transaction_time = $manualNow->format('Y-m-d H:i:s');
            $expiry_time = $manualNow->modify('+1 hour')->format('Y-m-d H:i:s');
            $hasilMidtrans = [
                "va_numbers" => [
                    [
                        "va_number" => "003401001574304",
                        "bank" => "bri"
                    ]
                ],
                "transaction_time" => $transaction_time,
                "transaction_status" => "pending-rekening",
                "transaction_id" => "8e80aa9a-4491-4e6e-946e-741848f91d5c",
                "status_message" => "midtrans payment notification",
                "status_code" => "201",
                "signature_key" => "9701774dc96c5fd29ce1a96df0b3936797ae9cd7d901cacd2a2252bb4807a2d3ed26edacc0bd112923c6f18dfac534e6676ccd4a76ad43d5390e0d6fa3f0a87d",
                "payment_type" => $arrPostField["payment_type"],
                "order_id" => $arrPostField['transaction_details']['order_id'],
                "merchant_id" => "G297047633",
                "gross_amount" => $arrPostField['transaction_details']['gross_amount'],
                "fraud_status" => "accept",
                "expiry_time" => $expiry_time,
                "custom_field1" => substr($customField, 0, 255),
                "custom_field2" => substr($customField, 255, 255),
                "custom_field3" => substr($customField, 510, 255),
                "currency" => "IDR"
            ];
        } else {
            try {
                $hasilMidtrans = (new \App\Services\Payments\MidtransChargeClient(
                    $isSandboxCheckout,
                    $this->paymentServerKey($isSandboxCheckout)
                ))->charge($arrPostField);
            } catch (\Throwable $error) {
                log_message('error', 'Midtrans checkout charge deferred: {type}', ['type' => get_class($error)]);
                session()->setFlashdata('msg', 'Status pembayaran sedang dipastikan. Periksa pesanan ini sebelum mencoba pembayaran lagi.');
                return redirect()->to('/order/' . rawurlencode($orderId));
            }
        }

        //dari update transaction =============================
        switch ($hasilMidtrans['transaction_status']) {
            case 'settlement':
                $status = "Proses";
                break;
            case 'capture':
                $status = "Proses";
                break;
            case 'pending':
                $status = "Menunggu Pembayaran";
                break;
            case 'expire':
                $status = "Kadaluarsa";
                break;
            case 'deny':
                $status = "Ditolak";
                break;
            case 'failure':
                $status = "Gagal";
                break;
            case 'refund':
                $status = "Refund";
                break;
            case 'partial_refund':
                $status = "Partial Refund";
                break;
            case 'cancel':
                $status = "Dibatalkan";
                break;
            case 'pending-rekening':
                $status = "Menunggu Pembayaran Rekening";
                break;
            default:
                $status = "No Status";
                break;
        }
        $hasilMidtrans['_app_payment_environment'] = $isSandboxCheckout ? 'sandbox' : 'production';
        $hasilMidtrans['_app_inventory_reserved'] = !$isSandboxCheckout;
        $hasilMidtrans['_app_payment_effects_applied'] = false;
        $hasilMidtrans['_app_glass_service'] = [
            'selected' => $gantiKaca,
            'amount' => $gantiKaca ? (int)$totalkaca : 0,
            'unit_price' => 25000,
        ];
        $db->transBegin();
        try {
            $lockedOrder = PaymentSafety::lockedOrder($db, $orderId);
            if (!$lockedOrder) throw new \RuntimeException('Order reservation disappeared');
            $storedPayment = json_decode((string)$lockedOrder['data_mid'], true) ?: [];
            $nextStatus = (string)$lockedOrder['status'];
            if ($nextStatus !== 'Proses' && PaymentSafety::canTransition($nextStatus, $status)) $nextStatus = $status;
            $mergedPayment = array_merge($storedPayment, $hasilMidtrans);
            $mergedPayment['_app_payment_environment'] = $isSandboxCheckout ? 'sandbox' : 'production';
            $mergedPayment['_app_inventory_reserved'] = !$isSandboxCheckout;
            if (($storedPayment['_app_payment_effects_applied'] ?? false) === true) $mergedPayment['_app_payment_effects_applied'] = true;
            $updated = $db->table('pemesanan')->where('id_midtrans', $orderId)->update([
                'status' => $nextStatus,
                'data_mid' => json_encode($mergedPayment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if (!$updated || $db->transStatus() === false) {
                throw new \RuntimeException('Provider response persistence deferred');
            }
            if (!$checkoutLedger->complete($email, $checkoutIdempotencyKey, $orderId)) {
                throw new \RuntimeException('Checkout idempotency completion deferred');
            }
            if (!$db->transCommit()) throw new \RuntimeException('Provider response commit deferred');
            session()->set('website_checkout_idempotency_key', bin2hex(random_bytes(32)));
            $status = $nextStatus;
            $hasilMidtrans = $mergedPayment;
        } catch (\Throwable $error) {
            if ((int)$db->transDepth > 0) $db->transRollback();
            log_message('error', 'Website checkout payment response persistence deferred: {type}', ['type' => get_class($error)]);
            session()->setFlashdata('msg', 'Pesanan tersimpan dan status pembayaran sedang dipastikan. Periksa Pesanan Saya sebelum mencoba lagi.');
            return redirect()->to('/order/' . rawurlencode($orderId));
        }

        $insertDataPemesanan = $this->pemesananModel->where('id_midtrans', $orderId)->first();

        if (!$isSandboxCheckout && $insertDataPemesanan['idVoucher'] > 0) {
            session()->remove('voucher');
        }
        session()->remove('usepoin');

        $cekMember = $this->pembeliModel->getPembeli($email);
        if ($cekMember) {
            $storedCartRaw = (string)($cekMember['keranjang'] ?? '[]');
            $storedCart = json_decode($storedCartRaw, true);
            if (is_array($storedCart) && hash_equals(
                $checkoutCartFingerprint,
                \App\Services\Payments\CheckoutIdempotencyLedger::fingerprint($storedCart)
            )) {
                $db->table('pembeli')->where(['email_user' => $email, 'keranjang' => $storedCartRaw])
                    ->update(['keranjang' => json_encode([])]);
                if ($db->affectedRows() === 1) session()->set(['keranjang' => []]);
            }
        } else session()->set(['keranjang' => []]);

        if (!$isSandboxCheckout) {
        $dataTransaksiFulDariDatabase = $this->pemesananModel->where('id_midtrans', $arrPostField['transaction_details']['order_id'])->first();
        if ($dataTransaksiFulDariDatabase && $status === 'Proses') {
            $this->kirimEmailStatusPembayaran($dataTransaksiFulDariDatabase, $status);
        }
        }
        $this->broadcastOrderUpdate();
        return redirect()->to('/order/' . $arrPostField['transaction_details']['order_id']);
    }
    public function payOrder($order_id)
    {
        if (strtolower($this->request->getMethod()) !== 'post') return $this->response->setStatusCode(405)->setBody('Gunakan formulir bukti pembayaran.');
        $order = $this->pemesananModel->getPemesanan($order_id);
        if (!\App\Services\Orders\InvoiceDocument::canRead($order ?: null, session('email'), session('role'), (bool)session('isLogin'))) {
            return $this->response->setStatusCode(404)->setBody('Pesanan tidak ditemukan.');
        }
        $file = $this->request->getFile('buktiBayar');
        $target = '/order/' . rawurlencode((string)$order_id);
        if (!$file || !$file->isValid() || $file->getSize() > 5 * 1024 * 1024) {
            return redirect()->to($target)->with('msg', 'Pilih foto bukti pembayaran JPG, PNG, atau WebP dengan ukuran maksimal 5 MB.');
        }
        try {
            $image = file_get_contents($file->getTempName());
            $saved = is_string($image) && (new \App\Services\Payments\ManualPaymentProof($this->paymentDatabase()))
                ->save((string)$order_id, (string)$order['email_cus'], $image);
        } catch (\Throwable $error) {
            log_message('error', 'Payment proof save deferred: {type}', ['type'=>get_class($error)]);
            $saved = false;
        }
        if ($saved) {
            try { $this->broadcastOrderUpdate((string)$order_id); } catch (\Throwable $error) { log_message('error', 'Payment proof broadcast deferred.'); }
        }
        return redirect()->to($target)->with('msg', $saved ? 'Bukti pembayaran tersimpan dan menunggu pemeriksaan.' : 'Bukti belum tersimpan. Periksa status dan batas waktu pesanan atau hubungi layanan pelanggan.');
    }
    protected function paymentRemoteRequest(array $order, string $operation): array
    {
        $sandbox = $this->isSandboxOrder($order);
        return (new \App\Services\Payments\MidtransOrderClient($sandbox, $this->paymentServerKey($sandbox)))
            ->request((string)$order['id_midtrans'], $operation);
    }

    protected function paymentStatusGate(array $order): bool
    {
        $key = 'payment-status-' . hash('sha256', ($this->isSandboxOrder($order) ? 'sandbox:' : 'production:') . $order['id_midtrans']);
        $cache = \Config\Services::cache();
        if ($cache->get($key) !== null) return false;
        $cache->save($key, time(), 20);
        return true;
    }

    protected function reconcilePendingOrder(array $order, bool $force = false): array
    {
        if (!in_array($order['status'] ?? '', ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening'], true)) return $order;
        $mid = json_decode($order['data_mid'] ?? '', true) ?: [];
        try {
            if (($mid['payment_type'] ?? '') === 'rekening') {
                // A proof of transfer needs admin review, not automatic expiry.
                if (!empty($order['bukti_bayar']) || !\App\Services\Payments\PaymentExpiry::isDue($mid)) return $order;
                $body = $mid;
                $body['transaction_status'] = 'expire';
            } else {
                if (!$force && !$this->paymentStatusGate($order)) return $order;
                $body = $this->paymentRemoteRequest($order, 'status');
                if (!PaymentSafety::validNotification($order, $body, $this->paymentServerKey($this->isSandboxOrder($order)))) {
                    throw new \RuntimeException('Payment status verification failed');
                }
            }
            $result = $this->applyVerifiedPaymentUpdate($order, $body, $this->isSandboxOrder($order));
            if (!$result['success']) throw new \RuntimeException('Payment reconciliation incomplete');
        } catch (\Throwable $error) {
            // Do not expire a gateway order locally on timeout, missing key, 404 or amount mismatch.
            log_message('error', 'Pending payment reconciliation deferred: {type}', ['type'=>get_class($error)]);
        }
        return $this->pemesananModel->getPemesanan($order['id_midtrans']) ?: $order;
    }

    public function cancelOrder($order_id)
    {
        if (strtolower($this->request->getMethod()) !== 'post') {
            return $this->response->setStatusCode(405)->setHeader('Allow', 'POST')->setBody('Gunakan formulir pembatalan pesanan.');
        }
        $order = $this->pemesananModel->getPemesanan($order_id);
        if (!\App\Services\Orders\InvoiceDocument::canRead($order ?: null, session('email'), session('role'), (bool)session('isLogin'))) {
            return $this->response->setStatusCode(404)->setBody('Pesanan tidak ditemukan.');
        }
        $target = '/order/' . rawurlencode((string)$order_id);
        $result = $this->performCustomerOrderCancellation($order);
        return redirect()->to($target)->with('msg', $result['message']);
    }

    /** Native API cancellation uses the same payment verification and transactional effects as web cancellation. */
    public function cancelOrderApi(string $order_id)
    {
        $email = strtolower(trim($this->request->getHeaderLine('X-Lunarea-Authenticated-Customer')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false, 'error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Sesi aplikasi berakhir. Silakan masuk kembali.'],
            ]);
        }
        $throttler = service('throttler');
        $customerKey = 'lunarea-api-cancel-customer-' . hash('sha256', $email);
        $orderKey = 'lunarea-api-cancel-order-' . hash('sha256', $email . '|' . $order_id);
        if (!$throttler->check($customerKey, 8, 60) || !$throttler->check($orderKey, 3, 60)) {
            return $this->response->setStatusCode(429)->setJSON([
                'success' => false, 'error' => ['code' => 'RATE_LIMITED', 'message' => 'Permintaan pembatalan terlalu sering. Coba lagi sebentar.'],
            ]);
        }
        $order = $this->pemesananModel->where(['id_midtrans' => $order_id, 'email_cus' => $email])->first();
        if (!$order) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false, 'error' => ['code' => 'ORDER_NOT_FOUND', 'message' => 'Pesanan tidak ditemukan.'],
            ]);
        }
        $result = $this->performCustomerOrderCancellation($order);
        $status = $result['success'] ? 200 : ($result['code'] === 'CANCELLATION_UNAVAILABLE' ? 503 : 409);
        if ($result['success']) {
            return $this->response->setStatusCode($status)->setJSON([
                'success' => true, 'data' => ['order_id' => (string)$order_id, 'status' => $result['status'], 'message' => $result['message']],
            ]);
        }
        return $this->response->setStatusCode($status)->setJSON([
            'success' => false, 'error' => ['code' => $result['code'], 'message' => $result['message']],
            'data' => ['order_id' => (string)$order_id, 'status' => $result['status']],
        ]);
    }

    /** @return array{success:bool,code:string,message:string,status:string} */
    protected function performCustomerOrderCancellation(array $order): array
    {
        $orderId = (string)($order['id_midtrans'] ?? '');
        $status = (string)($order['status'] ?? '');
        if (!in_array($status, ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening'], true)) {
            return ['success'=>false, 'code'=>'ORDER_NOT_CANCELLABLE', 'message'=>'Status pesanan sudah berubah. Pembatalan hanya tersedia sebelum pembayaran.', 'status'=>$status];
        }
        $mid = json_decode((string)($order['data_mid'] ?? ''), true) ?: [];
        if (($mid['payment_type'] ?? '') === 'rekening') {
            if (!empty($order['bukti_bayar'])) {
                return ['success'=>false, 'code'=>'PAYMENT_REVIEW_PENDING', 'message'=>'Bukti pembayaran sedang diperiksa. Hubungi layanan pelanggan untuk pembatalan.', 'status'=>$status];
            }
            $mid['transaction_status'] = 'cancel';
            $result = $this->applyVerifiedPaymentUpdate($order, $mid, $this->isSandboxOrder($order));
            $fresh = $this->pemesananModel->getPemesanan($orderId) ?: $order;
            $cancelled = ($fresh['status'] ?? '') === 'Dibatalkan';
            return ['success'=>$cancelled, 'code'=>$cancelled ? 'CANCELLED' : 'CANCELLATION_UNAVAILABLE',
                'message'=>$cancelled ? 'Pesanan berhasil dibatalkan.' : 'Pembatalan belum tersimpan. Muat ulang dan periksa status pesanan.',
                'status'=>(string)($fresh['status'] ?? $status)];
        }
        try {
            // Read the provider first: a delayed callback must not allow cancelling a paid order.
            $body = $this->paymentRemoteRequest($order, 'status');
            if (!PaymentSafety::validNotification($order, $body, $this->paymentServerKey($this->isSandboxOrder($order)))) throw new \RuntimeException('Invalid payment status');
            $result = $this->applyVerifiedPaymentUpdate($order, $body, $this->isSandboxOrder($order));
            if (!$result['success']) throw new \RuntimeException('Payment reconciliation failed');
            $order = $this->pemesananModel->getPemesanan($orderId) ?: $order;
            if (($order['status'] ?? '') !== 'Menunggu Pembayaran' || strtolower((string)($body['transaction_status'] ?? '')) !== 'pending') {
                $freshStatus = (string)($order['status'] ?? '');
                if ($freshStatus === 'Dibatalkan') {
                    return ['success'=>true, 'code'=>'CANCELLED', 'message'=>'Pesanan sudah dibatalkan.', 'status'=>$freshStatus];
                }
                return ['success'=>false, 'code'=>'ORDER_NOT_CANCELLABLE', 'message'=>'Status pembayaran sudah diperbarui. Silakan periksa pesanan Anda.', 'status'=>$freshStatus];
            }
            try { $this->paymentRemoteRequest($order, 'cancel'); }
            catch (\Throwable $error) { log_message('error', 'Cancellation result needs status confirmation.'); }
            // Even a successful cancel HTTP response is followed by a verified status read.
            $order = $this->reconcilePendingOrder($order, true);
            $cancelled = ($order['status'] ?? '') === 'Dibatalkan';
            return ['success'=>$cancelled, 'code'=>$cancelled ? 'CANCELLED' : 'CANCELLATION_UNAVAILABLE',
                'message'=>$cancelled ? 'Pesanan berhasil dibatalkan.' : 'Pembatalan belum terkonfirmasi. Periksa status pesanan, lalu coba kembali bila masih menunggu pembayaran.',
                'status'=>(string)($order['status'] ?? '')];
        } catch (\Throwable $error) {
            log_message('error', 'Order cancellation deferred: {type}', ['type'=>get_class($error)]);
            return ['success'=>false, 'code'=>'CANCELLATION_UNAVAILABLE',
                'message'=>'Status pembayaran belum berhasil diperiksa. Pesanan tidak diubah; silakan coba kembali beberapa saat lagi.',
                'status'=>(string)($order['status'] ?? '')];
        }
    }

    public function tracking($tipe, $resi)
    {
        $curl = curl_init();
        if ($tipe == "da") {
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://staging.dakotacargo.co.id/api/trace/?b=" . $resi,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
            ));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            curl_close($curl);
            if ($err) {
                return "cURL Error #:" . $err;
            }
            $hasilnya = json_decode($response, true)['detail'];
        } else {
            switch ($tipe) {
                case 'je':
                    $kurir = 'jne';
                    break;
                case 'jt':
                    $kurir = 'jnt';
                    break;
                case 'wa':
                    $kurir = 'wahana';
                    break;
                case 'in':
                    $kurir = 'indah';
                    break;
            }
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://pro.rajaongkir.com/api/waybill",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "POST",
                CURLOPT_POSTFIELDS => "waybill=SOCAG00183235715&courier=" . $kurir,
                CURLOPT_HTTPHEADER => array(
                    "content-type: application/x-www-form-urlencoded",
                    "key: your-api-key"
                ),
            ));
            $response = curl_exec($curl);
            $err = curl_error($curl);
            curl_close($curl);
            if ($err) {
                return "cURL Error #:" . $err;
            }
            $hasilnya = json_decode($response, true)['rajaongkir']['results']['manifest'];
        }


        $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
        // $hasilnya= [
        //     [
        //     'tanggal' => "9/3/2022 1:15:56 PM",
        //     "keterangan"=> "Barang Diterima Oleh : JAKARTA CABANG Toko Purnama Baru, Jam :01:15",
        //     "posisi"=> "DITERIMA",
        //     "status"=> "Delivered"
        // ],
        //     [
        //     "tanggal"=> "9/3/2022 11:10:05 AM",
        //     "keterangan"=> "Barang  Diloper Oleh Petugas :  JAKARTA CABANG 002000062/09/2022/LA",
        //     "posisi"=> "Jakarta Timur",
        //     "status"=> "shipped"
        //     ],
        //     [
        //     "tanggal"=> "9/3/2022 10:13:05 AM",
        //     "keterangan"=> "Barang Sampai (Transit) di : JAKARTA CABANG ",
        //     "posisi"=> "Jakarta Timur",
        //     "status"=> "shipped"
        //     ],

        // ];

        // $hasilnyaRO = [
        //     [
        //        "manifest_code"=>"1",
        //        "manifest_description"=>"Manifested",
        //        "manifest_date"=>"2015-03-04",
        //        "manifest_time"=>"03:41",
        //        "city_name"=>"SOLO"
        // ],
        //     [
        //        "manifest_code"=>"2",
        //        "manifest_description"=>"On Transit",
        //        "manifest_date"=>"2015-03-04",
        //        "manifest_time"=>"15:44",
        //        "city_name"=>"JAKARTA"
        // ],
        //     [
        //        "manifest_code"=>"3",
        //        "manifest_description"=>"Received On Destination",
        //        "manifest_date"=>"2015-03-05",
        //        "manifest_time"=>"08:57",
        //        "city_name"=>"PALEMBANG"
        // ],
        // ];

        $data = [
            'title' => 'Tracking',
            'hasilnya' => $hasilnya,
            'bulan' => $bulan,
        ];
        return view('pages/tracking', $data);
    }
    public function lacakPengiriman()
    {
        $keyword = trim((string)($this->request->getVar('keyword') ?? ''));
        $manualCourier = trim((string)($this->request->getVar('courier') ?? ''));
        $order = null;
        $shipment = null;
        $tracking = null;
        $error = null;
        $courierCode = $manualCourier;
        $awb = $keyword;

        if ($keyword !== '') {
            $order = $this->pemesananModel->findForPublicTracking($keyword);
            if ($order) {
                $shipment = $this->orderShipmentModel->getByOrderId((string)$order['id_midtrans']);
                if (is_array($shipment)) unset($shipment['shipping_pricing']);
                $awb = trim((string)($shipment['tracking_number'] ?? $order['resi'] ?? ''));
                $courierText = (string)($shipment['courier_name'] ?? $shipment['courier_code'] ?? $order['kurir'] ?? '');
                $courierCode = $manualCourier !== '' ? $manualCourier : $this->resolveCourierCode($courierText);
            } else {
                $parsedTracking = $this->parsePublicTrackingKeyword($keyword);
                $awb = $parsedTracking['awb'];
                $courierCode = $parsedTracking['courier'] !== '' ? $parsedTracking['courier'] : $manualCourier;
            }

            if ($shipment && ($shipment['shipping_method_code'] ?? '') === 'internal_delivery') {
                $tracking = [
                    'success' => true,
                    'provider' => 'Jasa Kirim Toko',
                    'summary' => [
                        'status' => $shipment['shipping_status'] ?? 'Diproses',
                        'desc' => 'Pengiriman ditangani langsung oleh tim Lunarea.',
                        'awb' => \App\Services\Integrations\LunaOrderSync::validTracking($awb) ? $awb : 'Belum tersedia',
                        'courier' => 'Jasa Kirim Toko',
                        'service' => 'Gratis',
                        'date' => $shipment['updated_at'] ?? date('Y-m-d H:i:s'),
                    ],
                    'detail' => [
                        'origin' => 'Lunarea Furniture',
                        'destination' => 'Alamat tujuan pesanan',
                    ],
                    'history' => [[
                        'date' => $shipment['updated_at'] ?? date('Y-m-d H:i:s'),
                        'desc' => $shipment['shipping_status'] ?? 'Diproses',
                        'location' => 'Lunarea Furniture',
                    ]],
                ];
            } elseif ($awb === '' || stripos($awb, 'menunggu') !== false || strtolower($awb) === 'kosong') {
                $error = 'Nomor resi untuk pesanan ini belum tersedia. Silakan cek kembali setelah admin mengirimkan resi.';
            } elseif ($courierCode === '') {
                $error = 'Kurir belum terbaca otomatis. Pilih kurir terlebih dahulu atau tulis dengan format "JNE NOMOR_RESI", contoh: JNE CM123456789.';
            } else {
                $tracking = $this->fetchBinderByteTracking($courierCode, $awb);
                if (!$tracking['success']) {
                    $error = $tracking['message'];
                }
            }
        }

        return view('pages/lacakPengiriman', [
            'title' => 'Lacak Pengiriman',
            'keyword' => $keyword,
            'courier' => $courierCode,
            'order' => $order,
            'shipment' => $shipment,
            'tracking' => $tracking,
            'error' => $error,
            'couriers' => $this->trackingCourierOptions(),
        ]);
    }

    private function parsePublicTrackingKeyword($keyword)
    {
        $raw = trim((string)$keyword);
        $normalized = preg_replace('/\s+/', ' ', $raw);
        $courier = '';
        $awb = $normalized;

        if (preg_match('/^([a-zA-Z0-9&.\- ]{2,20})\s+([a-zA-Z0-9][a-zA-Z0-9\- ]{4,})$/', $normalized, $matches)) {
            $candidateCourier = $this->resolveCourierCode($matches[1]);
            if ($candidateCourier !== '') {
                $courier = $candidateCourier;
                $awb = trim($matches[2]);
            }
        }

        $normalizedAwb = $this->normalizeTrackingAwb($awb);
        if ($courier === '' && preg_match('/^CM[0-9]{8,}$/', $normalizedAwb)) {
            $courier = 'jne';
        }

        return [
            'courier' => $courier,
            'awb' => $normalizedAwb,
        ];
    }

    private function normalizeTrackingAwb($awb)
    {
        return \App\Services\Shipping\BinderByteTrackingProvider::normalizeAwb((string)$awb);
    }

    private function trackingCourierOptions()
    {
        return [
            'jne' => 'JNE',
            'jnt' => 'J&T Express',
            'sicepat' => 'SiCepat',
            'anteraja' => 'AnterAja',
            'tiki' => 'TIKI',
            'pos' => 'POS Indonesia',
            'wahana' => 'Wahana',
            'ninja' => 'Ninja Xpress',
            'lion' => 'Lion Parcel',
            'indah' => 'Indah Cargo',
            'sap' => 'SAP Express',
            'ide' => 'ID Express',
            'spx' => 'Shopee Express',
        ];
    }

    private function resolveCourierCode($courierText)
    {
        return \App\Services\Shipping\BinderByteTrackingProvider::resolveCourierCode((string)$courierText);
    }

    private function fetchBinderByteTracking($courier, $awb)
    {
        return (new \App\Services\Shipping\BinderByteTrackingProvider())->track((string)$courier, (string)$awb);
    }

    public function transaction()
    {
        $email = session()->get("email");
        $detailTransaksi = [];
        if ($email != 'tamu')
            $detailTransaksi = $this->pemesananModel->getPemesananCus($email);
        else {
            $transaksi = session()->get("transaksi");
            foreach ($transaksi as $idMid) {
                array_push($detailTransaksi, $this->pemesananModel->getPemesanan($idMid));
            }
        }
        foreach ($detailTransaksi as &$pendingOrder) {
            $payment = json_decode($pendingOrder['data_mid'] ?? '', true) ?: [];
            if (\App\Services\Payments\PaymentExpiry::isDue($payment)) $pendingOrder = $this->reconcilePendingOrder($pendingOrder);
        }
        unset($pendingOrder);
        $data = [
            'title' => 'Transaksi Pembayaran',
            'transaksi' => $detailTransaksi,
            'returMap' => $this->getReturMapForOrders($detailTransaksi),
            'shipmentMap' => $this->getShipmentMapForOrders($detailTransaksi),
        ];
        return view('pages/transaction', $data);
    }

    private function getShipmentMapForOrders(array $orders, bool $includeAccounting = false): array
    {
        if (!\Config\Database::connect()->tableExists('order_shipments')) return [];
        $ids = [];
        foreach ($orders as $order) {
            if (!empty($order['id_midtrans'])) $ids[] = $order['id_midtrans'];
        }
        if (!$ids) return [];

        $rows = $this->orderShipmentModel
            ->whereIn('id_midtrans', array_unique($ids))
            ->orderBy('id', 'desc')
            ->findAll();

        $map = [];
        foreach ($rows as $row) {
            if (!$includeAccounting) unset($row['shipping_pricing']);
            if (!isset($map[$row['id_midtrans']])) {
                $map[$row['id_midtrans']] = $row;
            }
        }
        return $map;
    }

    private function getReturMapForOrders(array $orders): array
    {
        $ids = [];
        foreach ($orders as $order) {
            if (!empty($order['id_midtrans'])) $ids[] = $order['id_midtrans'];
        }
        if (!$ids) return [];

        $rows = $this->returPengajuanModel
            ->whereIn('id_midtrans', array_unique($ids))
            ->orderBy('id', 'desc')
            ->findAll();

        $map = [];
        foreach ($rows as $row) {
            if (!isset($map[$row['id_midtrans']])) {
                $map[$row['id_midtrans']] = $row;
            }
        }
        return $map;
    }

    public function returOrder($id_midtrans)
    {
        $email = session()->get('email');
        $pemesanan = $this->pemesananModel->getPemesanan($id_midtrans);
        if (!$pemesanan || $pemesanan['email_cus'] !== $email) {
            session()->setFlashdata('msg', 'Pesanan tidak ditemukan.');
            return redirect()->to('/transaction');
        }

        if (!in_array($pemesanan['status'], ['Dikirim', 'Selesai'], true)) {
            session()->setFlashdata('msg', 'Retur bisa diajukan setelah pesanan dikirim atau selesai.');
            return redirect()->to('/transaction');
        }

        $existingReturn = $this->returPengajuanModel
            ->where('id_midtrans', $id_midtrans)
            ->where('email_cus', $email)
            ->orderBy('id', 'desc')
            ->first();

        $items = json_decode($pemesanan['items'] ?? '[]', true);
        if (!is_array($items)) $items = [];

        return view('pages/returOrder', [
            'title' => 'Ajukan Retur',
            'pemesanan' => $pemesanan,
            'items' => $items,
            'existingReturn' => $existingReturn,
            'msg' => session()->getFlashdata('msg'),
        ]);
    }

    public function actionReturOrder($id_midtrans)
    {
        $email = session()->get('email');
        $pemesanan = $this->pemesananModel->getPemesanan($id_midtrans);
        if (!$pemesanan || $pemesanan['email_cus'] !== $email) {
            session()->setFlashdata('msg', 'Pesanan tidak ditemukan.');
            return redirect()->to('/transaction');
        }

        if (!in_array($pemesanan['status'], ['Dikirim', 'Selesai'], true)) {
            session()->setFlashdata('msg', 'Retur bisa diajukan setelah pesanan dikirim atau selesai.');
            return redirect()->to('/transaction');
        }

        $existingReturn = $this->returPengajuanModel
            ->where('id_midtrans', $id_midtrans)
            ->where('email_cus', $email)
            ->where('status !=', 'Menunggu Sinkron Sistem')
            ->orderBy('id', 'desc')
            ->first();
        if ($existingReturn) {
            session()->setFlashdata('msg', 'Pengajuan retur untuk pesanan ini sudah masuk. Status: ' . $existingReturn['status']);
            return redirect()->to('/retur/order/' . $id_midtrans);
        }

        $reason = trim((string)$this->request->getPost('alasan'));
        $solution = trim((string)$this->request->getPost('solusi')) ?: 'review_admin';
        $qtyPost = $this->request->getPost('qty');
        $itemsOrder = json_decode($pemesanan['items'] ?? '[]', true);
        if (!is_array($itemsOrder)) $itemsOrder = [];
        if (!is_array($qtyPost)) $qtyPost = [];

        if (strlen($reason) < 5) {
            session()->setFlashdata('msg', 'Alasan retur minimal 5 karakter.');
            return redirect()->to('/retur/order/' . $id_midtrans);
        }

        $returnItems = [];
        foreach ($itemsOrder as $index => $item) {
            $qtyRequested = isset($qtyPost[$index]) ? (int)$qtyPost[$index] : 0;
            $qtyBought = (int)($item['quantity'] ?? 0);
            if ($qtyRequested <= 0) continue;
            if ($qtyRequested > $qtyBought) {
                session()->setFlashdata('msg', 'Qty retur tidak boleh melebihi qty pembelian.');
                return redirect()->to('/retur/order/' . $id_midtrans);
            }

            $returnItems[] = [
                'id' => (string)($item['id'] ?? ''),
                'name' => (string)($item['name'] ?? ''),
                'qty_requested' => $qtyRequested,
                'quantity' => $qtyRequested,
                'price' => (int)($item['value'] ?? 0),
            ];
        }

        if (count($returnItems) < 1) {
            session()->setFlashdata('msg', 'Pilih minimal 1 produk yang ingin diretur.');
            return redirect()->to('/retur/order/' . $id_midtrans);
        }

        $evidencePhotos = [];
        $files = $this->request->getFiles();
        if (isset($files['bukti']) && is_array($files['bukti'])) {
            $uploadDir = FCPATH . 'uploads/retur';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0775, true);
            }

            foreach ($files['bukti'] as $file) {
                if (!$file->isValid() || $file->hasMoved()) continue;
                if ($file->getSize() > 3 * 1024 * 1024) continue;
                if (!in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true)) continue;

                $newName = $file->getRandomName();
                $file->move($uploadDir, $newName);
                $evidencePhotos[] = rtrim(base_url(), '/') . '/uploads/retur/' . $newName;
                if (count($evidencePhotos) >= 5) break;
            }
        }

        if (count($evidencePhotos) < 1) {
            session()->setFlashdata('msg', 'Upload minimal 1 foto bukti retur.');
            return redirect()->to('/retur/order/' . $id_midtrans);
        }

        $syncResult = $this->syncReturnToLunaSistem($pemesanan, $returnItems, $reason, $solution, $evidencePhotos);
        $localStatus = !empty($syncResult['success']) ? 'Menunggu Review Admin' : 'Menunggu Sinkron Sistem';

        $this->returPengajuanModel->insert([
            'id_midtrans' => $id_midtrans,
            'email_cus' => $email,
            'nama_cus' => $pemesanan['nama_pen'],
            'hp_cus' => $pemesanan['hp_pen'],
            'items' => json_encode($returnItems),
            'alasan' => $reason,
            'solusi' => $solution,
            'bukti' => json_encode($evidencePhotos),
            'status' => $localStatus,
            'luna_response' => json_encode($syncResult),
        ]);

        $this->kirimPesanEmail(
            $email,
            'Lunarea Store - Pengajuan Retur #' . $id_midtrans,
            '<p>Halo ' . esc($pemesanan['nama_pen']) . ',</p><p>Pengajuan retur untuk pesanan <b>' . esc($id_midtrans) . '</b> sudah kami terima dengan status: <b>' . esc($localStatus) . '</b>.</p><p>Tim admin akan melakukan review terlebih dahulu.</p>'
        );
        $this->kirimWaRetur(
            $pemesanan['hp_pen'] ?? '',
            "Pengajuan retur Lunarea sudah diterima.\nPesanan: {$id_midtrans}\nStatus: {$localStatus}\nTim admin akan melakukan review terlebih dahulu."
        );

        session()->setFlashdata('msg', 'Pengajuan retur berhasil dikirim. Status: ' . $localStatus);
        return redirect()->to('/retur/order/' . $id_midtrans);
    }

    public function addTransaction()
    {
        $bodyJson = $this->request->getBody();
        $body = json_decode($bodyJson, true);
        $getPembeli = $this->pembeliModel->getPembeli($body['emailCus']);
        $transaksi = json_decode($getPembeli['transaksi'], true);
        array_push($transaksi, $body['idMid']);

        $d = strtotime("+7 Hours");
        $tanggal = date("d/m/Y", $d);

        $this->pembeliModel->where('email_user', $body['emailCus'])->set(['transaksi' => json_encode($transaksi)])->update();
        $this->pemesananModel->insert([
            'nama_cus' => $body['namaCus'],
            'email_cus' => $body['emailCus'],
            'hp_cus' => $body['hpCus'],
            'nama_pen' => $body['namaPen'],
            'hp_pen' => $body['hpPen'],
            'alamat_pen' => json_encode($body['alamatPen']),
            'resi' => $body['resi'],
            'id_midtrans' => $body['idMid'],
            'items' => json_encode($body['items']),
            'status' => $body['status'],
            'kurir' => $body['kurir'],
            'data_mid' => json_encode($body['dataMid']),
        ]);

        $arr = array(
            'success' => true,
            'transaksi' => implode("-", $transaksi),
            'hasil' => [
                'nama_cus' => $body['namaCus'],
                'email_cus' => $body['emailCus'],
                'hp_cus' => $body['hpCus'],
                'nama_pen' => $body['namaPen'],
                'hp_pen' => $body['hpPen'],
                'alamat_pen' => $body['alamatPen'],
                'resi' => $body['resi'],
                'id_midtrans' => $body['idMid'],
                'items' => $body['items'],
                'status' => $body['status'],
                'kurir' => $body['kurir'],
                'data_mid' => json_encode($body['dataMid']),
            ]
        );
        return $this->response->setJSON($arr, false);
    }
    public function afterAddTransaction($transaksi)
    {
        $hasilnya = explode("-", $transaksi);
        session()->set(['transaksi' => $hasilnya]);
        return redirect()->to('/transaction');
    }
    public function finishUrlMid($code, $status)
    {
        // dd([
        //     'code' => $code,
        //     'status' => $status
        // ]);
        if ($code != "JSM-zWYWObdPEKlHA0PWP6BN") {
            return redirect()->to("/");
        }
        // session()->setFlashdata('id_pesanan', 'JSM0000000');
        switch ($status) {
            case 'success':
                return redirect()->to("/successpay");
                break;
            case 'pending':
                return redirect()->to("/progresspay");
                break;
            case 'error':
                return redirect()->to("/errorpay");
                break;
            default:
                return redirect()->to("/errorpay");
                break;
        }
    }
    public function finishUrl($code, $data = false)
    {
        if ($code != "JSM-zWYWObdPEKlHA0PWP6BN") {
            return redirect()->to("/");
        }
        if ($data) {
            $dataArr = explode("&", $data);
            $email = $dataArr[0];
            $nama = $dataArr[1];
            $nohp = $dataArr[2];
            $namaPen = $dataArr[3];
            $nohpPen = $dataArr[4];
            $alamat = $dataArr[5];
            $orderId = $dataArr[6];
            $kurir = str_replace("@", "&", $dataArr[7]);
            $items = $dataArr[8];

            //pengurangan stok produk
            $itemsArr = json_decode($items, true);
            foreach ($itemsArr as $i) {
                $barangCurr = $this->barangModel->where('nama', rtrim(explode("(", $i['name'])[0]))->first();
                $this->barangModel->where('nama', rtrim(explode("(", $i['name'])[0]))->set([
                    'stok' => (int)$barangCurr['stok'] - $i['quantity']
                ])->update();
            }

            $this->pemesananModel->where('id_midtrans', $orderId)->set([
                'nama_cus' => $nama,
                'email_cus' => $email,
                'hp_cus' => $nohp,
                'nama_pen' => $namaPen,
                'hp_pen' => $nohpPen,
                'alamat_pen' => $alamat,
                'resi' => "Menunggu pengiriman " . $kurir,
                'items' => $items,
                'kurir' => $kurir,
            ])->update();
            $pemesananSelected = $this->pemesananModel->getPemesanan($orderId);
            session()->setFlashdata('id_pesanan', $orderId);

            $transaksi = session()->get('transaksi');
            array_push($transaksi, $orderId);
            session()->set(['transaksi' => $transaksi]);

            switch ($pemesananSelected['status']) {
                case 'Proses':
                    return redirect()->to("/successpay");
                    break;
                case 'Menunggu Pembayaran':
                    return redirect()->to("/progresspay");
                    break;
                case 'Kadaluarsa':
                    return redirect()->to("/expirepay");
                    break;
                case 'Ditolak':
                    return redirect()->to("/denypay");
                    break;
                case 'Gagal':
                    return redirect()->to("/failurepay");
                    break;
                case 'Dibatalkan':
                    return redirect()->to("/cancelpay");
                    break;
                default:
                    return redirect()->to("/errorpay");
                    break;
            }
        } else {
            session()->setFlashdata('id_pesanan', 'JSM0010101010101');
            return redirect()->to("/errorpay");
        }
    }
    public function updateTransaction()
    {
        $body = json_decode($this->request->getBody(), true);
        if (!is_array($body) || !isset($body['order_id']) || !is_string($body['order_id'])) {
            return $this->response->setStatusCode(400)->setJSON(['success'=>false, 'message'=>'Invalid notification']);
        }
        $order_id = $body['order_id'];
        if (str_starts_with(strtoupper($order_id), 'I')) {
            // Shared notification ingress: verification remains mandatory at the receiving shop.
            $curl = curl_init('https://ilenafurniture.com/updatetransaction');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>'POST',
                CURLOPT_POSTFIELDS=>json_encode($body), CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_TIMEOUT=>20, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true]);
            $result = curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            return $this->response->setStatusCode(!$error && $code >= 200 && $code < 300 ? 200 : 502)
                ->setJSON(['success'=>!$error && $code >= 200 && $code < 300]);
        }
        $order = $this->pemesananModel->getPemesanan($order_id);
        if (!$order) return $this->response->setStatusCode(404)->setJSON(['success'=>false, 'message'=>'Order not found']);
        $isSandboxOrder = $this->isSandboxOrder($order);
        if (!PaymentSafety::validNotification($order, $body, $this->paymentServerKey($isSandboxOrder))) {
            return $this->response->setStatusCode(403)->setJSON(['success'=>false, 'message'=>'Invalid notification signature or amount']);
        }
        $result = $this->applyVerifiedPaymentUpdate($order, $body, $isSandboxOrder);
        return $this->response->setStatusCode($result['success'] ? 200 : 500)->setJSON($result);
    }

    /** Only signed notifications or authenticated provider status reads reach this method. */
    protected function applyVerifiedPaymentUpdate(array $order, array $body, bool $isSandboxOrder): array
    {
        $order_id = (string)$order['id_midtrans'];
        $oldStatus = (string)$order['status'];
        $status = PaymentSafety::notificationStatus($body);
        if (!PaymentSafety::canTransition($oldStatus, $status) && !PaymentSafety::needsFirstPaidEffects($order, $status)) {
            // A replay may retry the idempotent integration, but never loyalty or stock mutations.
            // A replay never imports operational orders; admin must prepare the AWB first.
            return ['success'=>true, 'ignored'=>true];
        }
        $db = $this->paymentDatabase();
        $db->transBegin();
        try {
            $order = PaymentSafety::lockedOrder($db, $order_id);
            if (!$order) throw new \RuntimeException('Order disappeared');
            $oldStatus = (string)$order['status'];
            $lockedPayment = json_decode($order['data_mid'], true) ?: [];
            if (($lockedPayment['payment_type'] ?? '') !== 'rekening'
                && !PaymentSafety::validNotification($order, $body, $this->paymentServerKey($this->isSandboxOrder($order)))) {
                throw new \RuntimeException('Locked payment snapshot differs from provider status');
            }
            if (($lockedPayment['payment_type'] ?? '') === 'rekening' && $status === 'Kadaluarsa'
                && !\App\Services\Payments\PaymentExpiry::isDue($lockedPayment)) {
                $db->transRollback();
                return ['success'=>true, 'ignored'=>true];
            }
            if (($lockedPayment['payment_type'] ?? '') === 'rekening' && !empty($order['bukti_bayar'])
                && in_array($status, ['Kadaluarsa','Dibatalkan'], true)) {
                $db->transRollback();
                return ['success'=>false, 'review_required'=>true];
            }
            if (!PaymentSafety::canTransition($oldStatus, $status) && !PaymentSafety::needsFirstPaidEffects($order, $status)) {
                $db->transRollback();
                return ['success'=>true, 'ignored'=>true];
            }
            $dataMid_curr = json_decode($order['data_mid'], true) ?: [];
            $environment = PaymentSafety::environment($order, $this->emailUjiCoba, 'email_cus');
            // Fulfillment metadata is owned by the authenticated MyLuna acknowledgement, not a payment payload.
            $dataMid_curr = array_merge($dataMid_curr, array_diff_key($body, ['_app_luna_fulfillment'=>true]));
            $dataMid_curr['_app_payment_environment'] = $environment;
            if ($status === 'Proses') $dataMid_curr['_app_payment_effects_applied'] = true;
            if (!PaymentSafety::claim($db, $order_id, $oldStatus, $status, $dataMid_curr)) {
                $db->transRollback();
                return ['success'=>true, 'ignored'=>true];
            }
            $dataTransaksiFulDariDatabase = $this->pemesananModel->where('id_midtrans', $order_id)->first();
            if (!$isSandboxOrder) {
                if ($status == 'Proses') {
                    if ($dataTransaksiFulDariDatabase['idVoucher'] != 0) {
                        $this->voucherClaimedModel->where([
                            'id_voucher' => $dataTransaksiFulDariDatabase['idVoucher'],
                            'email_user' => $dataTransaksiFulDariDatabase['email_cus']
                        ])->delete();
                    }
                    //tambah poin
                    $emailCus = $dataTransaksiFulDariDatabase['email_cus'];
                    $pembeli = $this->pembeliModel->getPembeli($emailCus);
                    if ($pembeli) {
                    $waktuCurr = strtotime("+7 Hours");
                    $waktuCurrYmd = date("Y-m-d", $waktuCurr);
                    $poin = json_decode($pembeli['poin'], true);
                    if ($dataTransaksiFulDariDatabase['cashback'] > 0) {
                        $voucherSelected = $this->voucherModel->getVoucher($dataTransaksiFulDariDatabase['idVoucher']);
                        $cashback = (int)$dataTransaksiFulDariDatabase['cashback'];

                        $durasiPoin = $voucherSelected['durasi_poin'] ?: '+1 year';
                        $kadaluarsa = date("Y-m-d", strtotime($durasiPoin, strtotime($waktuCurrYmd)));
                        $dataPoinNew = [
                            'kadaluarsa' => $kadaluarsa,
                            'nominal' => $cashback,
                            'active' => true
                        ];
                        array_push($poin, $dataPoinNew);
                        $this->pointHistoryModel->insert([
                            'id' => $waktuCurr,
                            'label' => $voucherSelected['nama'],
                            'nominal' => $cashback,
                            'keterangan' => 'Cashback voucher ' . strtolower($voucherSelected['nama']),
                            'tanggal' => $waktuCurrYmd,
                            'email_user' => $emailCus
                        ]);
                    }
                    //kalo pakai poin
                    if ($dataTransaksiFulDariDatabase['pakai_poin'] > 0) {
                        //add point history
                        $this->pointHistoryModel->insert([
                            'id' => $waktuCurr,
                            'label' => 'Pembelian',
                            'nominal' => ((int)$dataTransaksiFulDariDatabase['pakai_poin']) * -1,
                            'keterangan' => 'Pembelian dengan id pemesanan ' . $order_id,
                            'tanggal' => $waktuCurrYmd,
                            'email_user' => $emailCus
                        ]);
                        //update poin pembeli
                        $poinArrIndexTerpakai = [];
                        foreach ($poin as $ind_p => $p) {
                            if (!$p['active']) {
                                array_push($poinArrIndexTerpakai, $ind_p);
                            }
                        }
                        foreach ($poinArrIndexTerpakai as $p) {
                            unset($poin[$p]);
                        }
                    }
                    $poinBaru = array_values($poin);
                    $this->pembeliModel->where(['email_user' => $emailCus])->set(['poin' => json_encode($poinBaru)])->update();
                    //tambah tier
                    $tier = json_decode($pembeli['tier'], true);
                    $data = $tier['data'];
                    $kadaluarsa = date("Y-m-d", strtotime("+1 year", strtotime($waktuCurrYmd)));
                    array_push($data, [
                        'kadaluarsa' => $kadaluarsa,
                        'nominal' => (int)$dataMid_curr['gross_amount'],
                        'id_pesanan' => $order_id
                    ]);
                    $dataBaru = [];
                    $jumlah = 0;
                    foreach ($data as $d) {
                        $waktuCurr = strtotime("+7 Hours");
                        $waktuCurrYmd = strtotime(date("Y-m-d", $waktuCurr));
                        if (date("m-d", $waktuCurr) == '01-01') {
                            if ($waktuCurrYmd <= strtotime($d['kadaluarsa'])) {
                                $jumlah += (int)$d['nominal'];
                                array_push($dataBaru, $d);
                            }
                        } else {
                            $jumlah += (int)$d['nominal'];
                            array_push($dataBaru, $d);
                        }
                    }
                    if ($jumlah < 10000000) {
                        $label = 'bronze';
                    } else if ($jumlah < 50000000) {
                        $label = 'silver';
                    } else if ($jumlah < 100000000) {
                        $label = 'gold';
                    } else if ($jumlah >= 100000000) {
                        $label = 'platinum';
                    }
                    $tier['label'] = $label;
                    $tier['data'] = $dataBaru;
                    $this->pembeliModel->where(['email_user' => $emailCus])->set(['tier' => json_encode($tier)])->update();

                    }
                    //input stok admin
                    $itemsNya = json_decode($dataTransaksiFulDariDatabase['items'], true);
                    foreach ($itemsNya as $i) {
                        $variannya = rtrim(explode("(", $i['name'])[1], ")");
                        $lastData = $this->stokModel->orderBy('id', 'desc')->where(['id_barang' => $i['id'], 'varian' => $variannya])->first();
                        if (!$lastData) $currentStok = 0;
                        else $currentStok = $lastData['stok_akhir'];
                        $this->stokModel->insert([
                            'id' => time(),
                            'id_barang' => $i['id'],
                            'nama' => explode(" (", $i['name'])[0],
                            'varian' => $variannya,
                            'jumlah' => '-' . $i['quantity'],
                            'email_admin' => '',
                            'keterangan' => 'Pmebelian WEB',
                            'stok_akhir' => $currentStok,
                            'tanggal' => $dataMid_curr['transaction_time'],
                        ]);
                    }
                }
                //reset jumlah produk
                if ($status == 'Kadaluarsa' || $status == 'Ditolak' || $status == 'Gagal' || $status == "Dibatalkan") {
                    $paymentSnapshot = json_decode((string)($dataTransaksiFulDariDatabase['data_mid'] ?? ''), true) ?: [];
                    if (($paymentSnapshot['_app_inventory_reserved'] ?? false) === true) {
                        \App\Services\Payments\ReservedStockRelease::release($db, $dataTransaksiFulDariDatabase);
                        $paymentSnapshot['_app_inventory_reserved'] = false;
                        $db->table('pemesanan')->where('id_midtrans', $order_id)->update([
                            'data_mid' => json_encode($paymentSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ]);
                    }

                    //aktifkan kemabli voucher claimednya
                    if ($dataTransaksiFulDariDatabase['idVoucher'] != 0) {
                        $this->voucherClaimedModel->where([
                            'id_voucher' => $dataTransaksiFulDariDatabase['idVoucher'],
                            'email_user' => $dataTransaksiFulDariDatabase['email_cus']
                        ])->set(['active' => true])->update();
                    }

                    //aktifkan kembali poinnya
                    if ($dataTransaksiFulDariDatabase['pakai_poin'] > 0) {
                        \App\Services\Payments\ReservedPointsRelease::release($db, $dataTransaksiFulDariDatabase);
                    }
                }

            }
            if ($oldStatus !== $status && !$isSandboxOrder && $db->tableExists('customer_push_notifications')
                && filter_var((string)($dataTransaksiFulDariDatabase['email_cus'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                $queued = (new \App\Services\Notifications\CustomerPushNotifications($db))->enqueue(
                    (string)$dataTransaksiFulDariDatabase['email_cus'], 'payment_status', 'Pembaruan pembayaran',
                    'Status pembayaran pesanan ' . $order_id . ' diperbarui: ' . $status . '.',
                    ['order_id' => $order_id, 'status' => $status], 'payment:' . $order_id . ':' . $status
                );
                if (!$queued) throw new \RuntimeException('Payment status notification was not recorded.');
            }
            if (!$db->transStatus()) throw new \RuntimeException('Payment effects failed');
            if (!$db->transCommit()) throw new \RuntimeException('Payment effects commit failed');
        } catch (\Throwable $error) {
            $db->transRollback();
            log_message('error', 'Payment notification failed for {order}: {message}', ['order'=>$order_id, 'message'=>$error->getMessage()]);
            return ['success'=>false, 'message'=>'Notification will be retried'];
        }
        $this->notifyVerifiedPayment($dataTransaksiFulDariDatabase, $oldStatus, $status, $isSandboxOrder);
        return ['success'=>true];
    }
    protected function paymentDatabase()
    {
        return \Config\Database::connect();
    }

    protected function notifyVerifiedPayment(array $order, string $old, string $status, bool $sandbox): void
    {
        // Payment confirmation does not import orders. Admin submits after saving the AWB.
        try { $this->broadcastOrderUpdate((string)$order['id_midtrans']); }
        catch (\Throwable $error) { log_message('error', 'Order update broadcast failed.'); }
        if ($old !== $status) {
            try { $this->kirimEmailStatusPembayaran($order, $status); }
            catch (\Throwable $error) { log_message('error', 'Customer payment email failed.'); }
            if (!$sandbox) {
                try { $this->kirimEmailAdminStatusPembayaran($order, $status); }
                catch (\Throwable $error) { log_message('error', 'Admin payment email failed.'); }
            }
        }
    }

    public function updateTransactionCoreAPI()
    {
        return $this->updateTransaction();
    }

    public function updateTransactionBackup()
    {
        // $bodyJson = $this->request->getBody();
        // $body = json_decode($bodyJson, true);
        \Midtrans\Config::$serverKey = "";
        \Midtrans\Config::$isProduction = true;

        $notif = new \Midtrans\Notification();
        $transaction = $notif->transaction_status;
        $order_id = $notif->order_id;
        $fraud = $notif->fraud_status;
        $customerDetails = $notif->customer_details;

        if ($fraud == "accept") {
            switch ($transaction) {
                case 'settlement':
                    $status = "Proses";
                    break;
                case 'capture':
                    $status = "Proses";
                    break;
                case 'pending':
                    $status = "Menunggu Pembayaran";
                    break;
                case 'expire':
                    $status = "Kadaluarsa";
                    break;
                case 'deny':
                    $status = "Ditolak";
                    break;
                case 'failure':
                    $status = "Gagal";
                    break;
                case 'refund':
                    $status = "Refund";
                    break;
                case 'partial_refund':
                    $status = "Partial Refund";
                    break;
                case 'cancel':
                    $status = "Dibatalkan";
                    break;
                default:
                    $status = "No Status";
                    break;
            }
            $dataTransaksi_curr = $this->pemesananModel->getPemesanan($order_id);

            if (isset($dataTransaksi_curr)) {
                $this->pembeliModel->where('email_user', 'sahrulcbm@gmail.com')->set(['transaksi' => json_encode($customerDetails)])->update();
            }
            $dataMid_curr = json_decode($dataTransaksi_curr['data_mid'], true);
            $dataMid_curr['transaction_status'] = $transaction;
            $this->pemesananModel->where('id_midtrans', $order_id)->set([
                'status' => $status,
                'data_mid' => json_encode($dataMid_curr),
            ])->update();
        }
        $arr = [
            'success' => true,
        ];
        return $this->response->setJSON($arr, false);
    }
    public function orderLocal()
    {
        $data = [
            'title' => 'Peroses Pembayaran',
            'dataMid' => [
                'gross_amount' => 156000
            ],
            'va_number' => '',
            'biller_code' => '029941234123',
            'bank' => 'mandiri',
            'waktuExpire' => '24 Maret 2024'
        ];
        return view('pages/orderExpire', $data);
    }
    public function order($id_midtrans = false)
    {
        $pemesanan = $this->pemesananModel->getPemesanan($id_midtrans);
        if (!\App\Services\Orders\InvoiceDocument::canRead($pemesanan ?: null, session('email'), session('role'), (bool)session('isLogin'))) {
            return $this->response->setStatusCode(404)->setBody('Pesanan tidak ditemukan.');
        }
        $this->response->removeHeader('Cache-Control');
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0');
        $pemesanan = $this->reconcilePendingOrder($pemesanan);
        $shipment = $this->invoiceShipment((string)$id_midtrans);
        if (is_array($shipment) && (string)session('role') !== '1') unset($shipment['shipping_pricing']);
        $carapembayaran = [
            'bca' => [
                [
                    'nama' => 'myBCA',
                    'isi' => '1. Login ke myBCA<br>
                                2. Pilih Transfer dan pilih Virtual Account<br>
                                3. Pilih Transfer ke tujuan baru<br>
                                4. Masukkan nomor Virtual Account dari e-commerce dan klik Lanjut<br>
                                5. Pilih rekening sumber dana (jika memiliki lebih dari satu), masukkan nominal dan klik Lanjut<br>
                                6. Cek detail transaksi, klik Lanjut<br>
                                7. Masukkan PIN dan transaksi berhasil'
                ],
                [
                    'nama' => 'BCA Mobile',
                    'isi' => '1. Login ke BCA mobile<br>
                                2. Pilih m-Transfer dan pilih BCA Virtual Account<br>
                                3. Masukkan nomor BCA Virtual Account dari e-commerce dan klik Send<br>
                                4. Masukkan nominal<br>
                                5. Cek detail transaksi, klik OK<br>
                                6. Masukkan PIN dan transaksi berhasil'
                ],
                [
                    'nama' => 'KlikBCA',
                    'isi' => '1. Login ke KlikBCA<br>
                                2. Pilih Transfer Dana dan pilih Transfer ke BCA Virtual Account<br>
                                3. Masukkan nomor BCA Virtual Account dari e-commerce dan klik Lanjutkan<br>
                                4. Masukkan nominal dan klik Lanjutkan<br>
                                5. Masukkan Respon KeyBCA Appli 1 dan klik Kirim<br>
                                6. Transaksi berhasil dilakukan'
                ],
                [
                    'nama' => 'ATM BCA',
                    'isi' => '1. Masukkan Kartu ATM dan PIN di ATM BCA<br>
                                2. Pilih Penarikan Tunai/Transaksi Lainnya<br>
                                3. Pilih Transaksi Lainnya<br>
                                4. Pilih Transfer<br>
                                5. Pilih menu Ke Rek BCA Virtual Account<br>
                                6. Masukkan nomor BCA Virtual Account dan klik Benar<br>
                                7. Cek detail transaksi dan pilih Ya<br>
                                8. Transaksi berhasil'
                ]
            ],
            'mandiri' => [
                [
                    'nama' => 'Livin by Mandiri',
                    'isi' => '1. Pilih bayar pada menu utama.<br>
                                2. Pilih Ecommerce.<br>
                                3. Pilih Midtrans di bagian penyedia jasa.<br>
                                4. Masukkan nomor virtual account pada bagian kode bayar.<br>
                                5. Klik lanjutkan untuk konfirmasi.<br>
                                6. Pembayaran selesai.'
                ],
                [
                    'nama' => 'ATM Mandiri',
                    'isi' => '1. Pilih bayar/beli pada menu utama.<br>
                                2. Pilih lainnya.<br>
                                3. Pilih multi payment.<br>
                                4. Masukkan kode perusahaan Midtrans 70012.<br>
                                5. Masukkan kode pembayaran, lalu konfirmasi.<br>
                                6. Pembayaran selesai.'
                ],
                [
                    'nama' => 'Mandiri Internet Banking',
                    'isi' => '1. Pilih bayar pada menu utama.<br>
                                2. Pilih multi payment.<br>
                                3. Pilih dari rekening.<br>
                                4. Pilih Midtrans di bagian penyedia jasa.<br>
                                5. Masukkan kode pembayaran, lalu konfirmasi.<br>
                                6. Pembayaran selesai.'
                ],
            ],
            'bni' => [
                [
                    'nama' => 'ATM BNI',
                    'isi' => '1. Pilih menu lain pada menu utama.<br>
                                2. Pilih transfer.<br>
                                3. Pilih ke rekening BNI.<br>
                                4. Masukkan nomor rekening pembayaran.<br>
                                5. Masukkan jumlah yang akan dibayar, lalu konfirmasi.<br>
                                6. Pembayaran berhasil.<br>
                                7. Internet Banking'
                ],
                [
                    'nama' => 'BNI Internet Banking',
                    'isi' => '1. Pilih transaksi, lalu info & administrasi transfer.<br>
                                2. Pilih atur rekening tujuan.<br>
                                3. Masukkan informasi rekening, lalu konfirmasi.<br>
                                4. Pilih transfer, lalu transfer ke rekening BNI.<br>
                                5. Masukkan detail pembayaran, lalu konfirmasi.<br>
                                6. Pembayaran berhasil.'
                ],
                [
                    'nama' => 'BNI Mobile Banking',
                    'isi' => '1. Pilih transfer.<br>
                                2. Pilih virtual account billing.<br>
                                3. Pilih rekening debit yang akan digunakan.<br>
                                4. Masukkan nomor virtual account, lalu konfirmasi.<br>
                                5. Pembayaran berhasil.'
                ],
            ],
            'bri' => [
                [
                    'nama' => 'ATM BRI',
                    'isi' => '1. Pilih transaksi lainnya pada menu utama.<br>
                                2. Pilih pembayaran.<br>
                                3. Pilih lainnya.<br>
                                4. Pilih BRIVA.<br>
                                5. Masukkan nomor BRIVA, lalu konfirmasi.<br>
                                6. Pembayaran berhasil.'
                ],
                [
                    'nama' => 'IB BRI',
                    'isi' => '1. Pilih pembayaran & pembelian.<br>
                                2. Pilih BRIVA.<br>
                                3. Masukkan nomor BRIVA, lalu konfirmasi.<br>
                                4. Pembayaran berhasil.'
                ],
                [
                    'nama' => 'BRImo',
                    'isi' => '1. Pilih pembayaran.<br>
                                2. Pilih BRIVA.<br>
                                3. Masukkan nomor BRIVA, lalu konfirmasi.<br>
                                4. Pembayaran berhasil.'
                ],
            ],
            'permata' => [
                [
                    'nama' => 'ATM Permata/ALTO',
                    'isi' => '1. Pilih transaksi lainnya pada menu utama.<br>
                                2. Pilih pembayaran.<br>
                                3. Pilih pembayaran lainnya.<br>
                                4. Pilih virtual account.<br>
                                5. Masukkan nomor virtual account Permata, lalu konfirmasi.<br>
                                6. Pembayaran berhasil.'
                ],
            ],
            'cimb' => [
                [
                    'nama' => 'ATM CIMB Niaga',
                    'isi' => '1. Pilih pembayaran pada menu utama.<br>
                                2. Pilih virtual account.<br>
                                3. Masukkan nomor virtual account, lalu konfirmasi.<br>
                                4. Pembayaran selesai.'
                ],
                [
                    'nama' => 'OCTO Clicks',
                    'isi' => '1. Pilih pembayaran tagihan pada menu utama.<br>
                                2. Pilih mobile rekening virtual.<br>
                                3. Masukkan nomor virtual account, lalu klik lanjut untuk verifikasi detail.<br>
                                4. Pilih kirim OTP untuk lanjut.<br>
                                5. Masukkan OTP yang dikirimkan ke nomor HP Anda, lalu konfirmasi.<br>
                                6. Pembayaran selesai.'
                ],
                [
                    'nama' => 'OCTO Mobile',
                    'isi' => '1. Pilih menu transfer.<br>
                                2. Pilih transfer to other CIMB Niaga account.<br>
                                3. Pilih sumber dana: CASA atau rekening ponsel.<br>
                                4. Masukkan nomor virtual account.<br>
                                5. Masukkan jumlah yang akan dibayar.<br>
                                6. Ikuti instruksi untuk menyelesaikan pembayaran.<br>
                                7. Pembayaran selesai.'
                ],
            ],
            'qris' => [
                [
                    'nama' => 'QRIS',
                    'isi' => '1. Buka aplikasi yang mendukung pembayaran dengan QRIS.<br>
                                2. Download atau pindai QRIS pada layar.<br>
                                3. Konfirmasi pembayaran pada aplikasi.<br>
                                4. Pembayaran berhasil.'
                ],
            ],
            'gopay' => [
                [
                    'nama' => 'GoPay',
                    'isi' => '1. Klik Bayar sekarang.<br>
                                2. Aplikasi Gojek atau GoPay akan terbuka.<br>
                                3. Konfirmasi pembayaran di aplikasi Gojek atau GoPay.<br>
                                4. Pembayaran berhasil.'
                ],
            ],
            'shopeepay' => [
                [
                    'nama' => 'ShopeePay',
                    'isi' => '1. Buka aplikasi Shopee atau e-wallet lain Anda.<br>
                                2. Download atau pindai QRIS pada layar.<br>
                                3. Konfirmasi pembayaran pada aplikasi.<br>
                                4. Pembayaran berhasil.'
                ],
            ],
            'card' => 'Always Success'
        ];
        if ($pemesanan) {
            $dataMid = json_decode($pemesanan['data_mid'], true);
            // dd($pemesanan);
            $kurir = $pemesanan['kurir'];
            $items = json_decode($pemesanan['items'], true);
            $ws_url = env('WS_URL', 'DefaultValue');
            switch ($pemesanan['status']) {
                case 'Menunggu Pembayaran':
                    $biller_code = "";
                    $bank = "";
                    switch ($dataMid['payment_type']) {
                        case 'bank_transfer':
                            if (isset($dataMid['permata_va_number'])) {
                                $va_number = $dataMid['permata_va_number'];
                                $bank = "permata";
                            } else {
                                $va_number = $dataMid['va_numbers'][0]['va_number'];
                                $bank = $dataMid['va_numbers'][0]['bank'];
                            }
                            break;
                        case 'echannel':
                            $va_number = $dataMid['bill_key'];
                            $biller_code = $dataMid['biller_code'];
                            $bank = "mandiri";
                            break;
                        case 'qris':
                            $va_number = 'https://api.' . ($this->isSandboxOrder($pemesanan) ? 'sandbox.' : '') . 'midtrans.com/v2/qris/' . $dataMid['transaction_id'] . '/qr-code';
                            $bank = "qris";
                            break;
                        case 'gopay':
                            $va_number = $dataMid['actions'];
                            $bank = "gopay";
                            break;
                        case 'shopeepay':
                            $va_number = $dataMid['actions'];
                            $bank = "shopeepay";
                            break;
                        case 'credit_card':
                            $va_number = '';
                            $bank = "card";
                            break;
                        default:
                            $va_number = "";
                            break;
                    }

                    $waktuExpire = \App\Services\Payments\PaymentExpiry::timestamp($dataMid) ?? time();
                    $waktu = \App\Services\Payments\PaymentExpiry::countdown($dataMid);

                    $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
                    $data = [
                        'title' => 'Peroses Pembayaran',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'bank' => $bank,
                        'items' => $items,
                        'waktu' => $waktu,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'waktuExpire' => \App\Services\Payments\PaymentExpiry::label($dataMid),
                        'shipment' => $shipment,
                        'wsUrl' => $ws_url
                    ];
                    return view('pages/orderProgress', $data);
                    break;
                case 'Menunggu Pembayaran Rekening':
                    $biller_code = "";
                    $va_number = $dataMid['va_numbers'][0]['va_number'];
                    $bank = $dataMid['va_numbers'][0]['bank'];

                    $waktuExpire = \App\Services\Payments\PaymentExpiry::timestamp($dataMid) ?? time();
                    $waktu = \App\Services\Payments\PaymentExpiry::countdown($dataMid);

                    $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
                    $data = [
                        'title' => 'Peroses Pembayaran',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'bank' => $bank,
                        'items' => $items,
                        'waktu' => $waktu,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'waktuExpire' => \App\Services\Payments\PaymentExpiry::label($dataMid),
                        'shipment' => $shipment,
                        'wsUrl' => $ws_url
                    ];
                    return view('pages/orderProgress', $data);
                    break;
                case 'Proses':
                    $biller_code = "";
                    $bank = "";
                    switch ($dataMid['payment_type']) {
                        case 'bank_transfer':
                            if (isset($dataMid['permata_va_number'])) {
                                $va_number = $dataMid['permata_va_number'];
                                $bank = "permata";
                            } else {
                                $va_number = $dataMid['va_numbers'][0]['va_number'];
                                $bank = $dataMid['va_numbers'][0]['bank'];
                            }
                            break;
                        case 'rekening':
                            $va_number = $dataMid['va_numbers'][0]['va_number'];
                            $bank = $dataMid['va_numbers'][0]['bank'];
                            break;
                        case 'echannel':
                            $va_number = $dataMid['bill_key'];
                            $biller_code = $dataMid['biller_code'];
                            $bank = "mandiri";
                            break;
                        case 'qris':
                            $va_number = 'https://api.' . ($this->isSandboxOrder($pemesanan) ? 'sandbox.' : '') . 'midtrans.com/v2/qris/' . $dataMid['transaction_id'] . '/qr-code';
                            $bank = "qris";
                            break;
                        case 'gopay':
                            $va_number = $dataMid['actions'];
                            $bank = "gopay";
                            break;
                        case 'shopeepay':
                            $va_number = $dataMid['actions'];
                            $bank = "shopeepay";
                            break;
                        case 'credit_card':
                            $va_number = '';
                            $bank = "card";
                            break;
                        default:
                            $va_number = "";
                            break;
                    }

                    $data = [
                        'title' => 'Pembayaran Sukes',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'kurir' => $kurir,
                        'items' => $items,
                        'bank' => $bank,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'shipment' => $shipment,
                    ];
                    return view('pages/orderShipping', $data);
                    break;
                case 'Selesai':
                case 'Dikirim':
                    $biller_code = "";
                    $bank = "";
                    switch ($dataMid['payment_type']) {
                        case 'bank_transfer':
                            if (isset($dataMid['permata_va_number'])) {
                                $va_number = $dataMid['permata_va_number'];
                                $bank = "permata";
                            } else {
                                $va_number = $dataMid['va_numbers'][0]['va_number'];
                                $bank = $dataMid['va_numbers'][0]['bank'];
                            }
                            break;
                        case 'rekening':
                            $va_number = $dataMid['va_numbers'][0]['va_number'];
                            $bank = $dataMid['va_numbers'][0]['bank'];
                            break;
                        case 'echannel':
                            $va_number = $dataMid['bill_key'];
                            $biller_code = $dataMid['biller_code'];
                            $bank = "mandiri";
                            break;
                        case 'qris':
                            $va_number = 'https://api.' . ($this->isSandboxOrder($pemesanan) ? 'sandbox.' : '') . 'midtrans.com/v2/qris/' . $dataMid['transaction_id'] . '/qr-code';
                            $bank = "qris";
                            break;
                        case 'gopay':
                            $va_number = $dataMid['actions'];
                            $bank = "gopay";
                            break;
                        case 'shopeepay':
                            $va_number = $dataMid['actions'];
                            $bank = "shopeepay";
                            break;
                        case 'credit_card':
                            $va_number = '';
                            $bank = "card";
                            break;
                        default:
                            $va_number = "";
                            break;
                    }

                    $data = [
                        'title' => 'Pembayaran Sukes',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'kurir' => $kurir,
                        'items' => $items,
                        'bank' => $bank,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'shipment' => $shipment,
                    ];
                    return view('pages/orderShipping', $data);
                    break;
                case 'Kadaluarsa':
                    $biller_code = "";
                    $bank = "";
                    switch ($dataMid['payment_type']) {
                        case 'bank_transfer':
                            if (isset($dataMid['permata_va_number'])) {
                                $va_number = $dataMid['permata_va_number'];
                                $bank = "permata";
                            } else {
                                $va_number = $dataMid['va_numbers'][0]['va_number'];
                                $bank = $dataMid['va_numbers'][0]['bank'];
                            }
                            break;
                        case 'echannel':
                            $va_number = $dataMid['bill_key'];
                            $biller_code = $dataMid['biller_code'];
                            $bank = "mandiri";
                            break;
                        case 'qris':
                            $va_number = 'https://api.' . ($this->isSandboxOrder($pemesanan) ? 'sandbox.' : '') . 'midtrans.com/v2/qris/' . $dataMid['transaction_id'] . '/qr-code';
                            $bank = "qris";
                            break;
                        case 'gopay':
                            $va_number = $dataMid['actions'];
                            $bank = "gopay";
                            break;
                        case 'shopeepay':
                            $va_number = $dataMid['actions'];
                            $bank = "shopeepay";
                            break;
                        case 'credit_card':
                            $va_number = '';
                            $bank = "card";
                            break;
                        default:
                            $va_number = "";
                            break;
                    }

                    $waktuExpire = strtotime($dataMid['expiry_time']);
                    $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
                    $data = [
                        'title' => 'Peroses Pembayaran',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'bank' => $bank,
                        'items' => $items,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'waktuExpire' => \App\Services\Payments\PaymentExpiry::label($dataMid),
                        'shipment' => $shipment,
                    ];
                    return view('pages/orderExpire', $data);
                    break;
                case 'Dibatalkan':
                    $biller_code = "";
                    $bank = "";
                    switch ($dataMid['payment_type']) {
                        case 'bank_transfer':
                            if (isset($dataMid['permata_va_number'])) {
                                $va_number = $dataMid['permata_va_number'];
                                $bank = "permata";
                            } else {
                                $va_number = $dataMid['va_numbers'][0]['va_number'];
                                $bank = $dataMid['va_numbers'][0]['bank'];
                            }
                            break;
                        case 'rekening':
                            $va_number = $dataMid['va_numbers'][0]['va_number'];
                            $bank = $dataMid['va_numbers'][0]['bank'];
                            break;
                        case 'echannel':
                            $va_number = $dataMid['bill_key'];
                            $biller_code = $dataMid['biller_code'];
                            $bank = "mandiri";
                            break;
                        case 'qris':
                            $va_number = 'https://api.' . ($this->isSandboxOrder($pemesanan) ? 'sandbox.' : '') . 'midtrans.com/v2/qris/' . $dataMid['transaction_id'] . '/qr-code';
                            $bank = "qris";
                            break;
                        case 'gopay':
                            $va_number = $dataMid['actions'];
                            $bank = "gopay";
                            break;
                        case 'shopeepay':
                            $va_number = $dataMid['actions'];
                            $bank = "shopeepay";
                            break;
                        case 'credit_card':
                            $va_number = '';
                            $bank = "card";
                            break;
                        default:
                            $va_number = "";
                            break;
                    }

                    $waktuExpire = strtotime($dataMid['expiry_time']);
                    $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
                    $data = [
                        'title' => 'Peroses Pembayaran',
                        'pemesanan' => $pemesanan,
                        'dataMid' => $dataMid,
                        'va_number' => $va_number,
                        'biller_code' => $biller_code,
                        'bank' => $bank,
                        'items' => $items,
                        'caraPembayaran' => $carapembayaran[$bank],
                        'waktuExpire' => \App\Services\Payments\PaymentExpiry::label($dataMid),
                        'shipment' => $shipment,
                    ];
                    return view('pages/orderExpire', $data);
                    break;
                case 'Ditolak':
                    $status = "Ditolak";
                    break;
                case 'Gagal':
                    $status = "Gagal";
                    break;
                case 'Refund':
                    $status = "Refund";
                    break;
                case 'Partial Refund':
                    $status = "Partial Refund";
                    break;
                case 'Dibatalkan':
                    $status = "Dibatalkan";
                    break;
            }
        } else {
            return redirect()->to('/');
        }
    }

    public function point()
    {
        $tgl_lahir = session()->get('tgl_lahir');
        $email = session()->get('email');
        $pointSummary = $this->syncLunaPointExpiry($email, session()->get("poin"));
        $tier = session()->get("tier");
        $poin = (int)$pointSummary['active_balance'];

        $bonus = [
            'bronze' => [
                [
                    'nominal' => '25k',
                    'nama' => 'Bonus Ulang Tahun',
                    'keterangan' => 'Dapatkan 25.000 poin bonus pada bulan ulang tahunmu!'
                ],
                [
                    'nominal' => '5%',
                    'nama' => 'Diskon Produk Private Label',
                    'keterangan' => 'Dapatkan diskon 5% untuk barang-barang private label'
                ],
                [
                    'nominal' => '',
                    'nama' => 'Voucher Bulanan Eksklusif',
                    'keterangan' => 'Dapatkan voucher belanja eksklusif setiap bulan pada program spesial'
                ],
                [
                    'nominal' => '',
                    'nama' => 'Dapatkan & Gunakan Poin',
                    'keterangan' => 'Dapatkan poin yang bisa kamu gunakan untuk bertransaksi'
                ],
            ],
            'silver' => [
                [
                    'nominal' => '10%',
                    'nama' => 'Voucher Diskon',
                    'keterangan' => 'Nikmati diskon hingga 10% untuk barang tertentu tiap bulannya'
                ],
            ],
            'gold' => [
                [
                    'nominal' => '25k',
                    'nama' => 'Voucher Ulang Tahun',
                    'keterangan' => 'Nikmati voucher belanja eksklusif senilai Rp25.000 di hari ulang tahunmu.'
                ],
                [
                    'nominal' => '',
                    'nama' => 'Early Access untuk Promo',
                    'keterangan' => 'Akses ke berbagai produk dan promo lebih awal dari pengguna lainnya.'
                ],
            ],
            'platinum' => [
                [
                    'nominal' => '',
                    'nama' => 'Customer Care Khusus',
                    'keterangan' => 'Jalur customer care khusus yang kamu bisa hubungi langsung dan tersedia 24 jam.'
                ],
                [
                    'nominal' => '50k',
                    'nama' => 'Diskon Khusus',
                    'keterangan' => 'Discount khusus senilai 50rb tiap bulan nya dengan minimum pembelian'
                ],
            ],
        ];
        if (!$tgl_lahir) {
            $bonus['bronze'][0]['ket_nonaktif'] = 'Isi tanggal lahir Kamu pada profile untuk mendapatkan bonus ini!';
            $bonus['gold'][0]['ket_nonaktif'] = 'Isi tanggal lahir Kamu pada profile untuk mendapatkan bonus ini!';
        }
        $data = [
            'title' => 'Luna Reward',
            'poin' => $poin,
            'tier' => $tier,
            'bonus' => $bonus,
            'pointSummary' => $pointSummary,
            'tierMeta' => $this->lunaTierMeta($tier['label'] ?? 'bronze'),
        ];
        return view('pages/point', $data);
    }
    public function pointHistory()
    {
        $email = session()->get('email');
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
        $history  = $this->pointHistoryModel->getHistoryCus($email);
        // $history = [
        //     [
        //         'label' => 'Transaksi Pembelian',
        //         'nominal' => 24000,
        //         'keterangan' => 'Point dari 5% total pembelian',
        //         'tanggal' => '2024-12-05'
        //     ],
        //     [
        //         'label' => 'Bonus Ulang Tahun',
        //         'nominal' => 25000,
        //         'keterangan' => 'Point dari pembelian tahun ulang tahun',
        //         'tanggal' => '2024-12-10'
        //     ],
        //     [
        //         'label' => 'Pembelian',
        //         'nominal' => -10000,
        //         'keterangan' => 'Pengurangan dari pembelian pada transaksi L00002123',
        //         'tanggal' => '2024-12-11'
        //     ],
        // ];
        $data = [
            'title' => 'Luna Point History',
            'history' => $history,
            'bulan' => $bulan
        ];
        return view('pages/pointHistory', $data);
    }
    public function pointUse()
    {
        session()->set('usepoin', true);
        return redirect()->to('/checkout');
    }
    public function pointCancel()
    {
        session()->remove('usepoin');
        return redirect()->to('/checkout');
    }

    public function account()
    {
        $nama = session()->get("nama");
        $nohp = session()->get("nohp");
        $tgl_lahir = session()->get("tgl_lahir");
        $foto = session()->get("foto");
        $email = session()->get("email");
        $getCurPembeli = $this->pembeliModel->getPembeli($email) ?: [];
        $getCurUser = $this->userModel->getUser($email) ?: [];
        $genderSchemaAvailable = db_connect()->fieldExists('gender', 'pembeli')
            && db_connect()->fieldExists('gender_changed_at', 'pembeli');
        $genderAvailableAt = null;
        if ($genderSchemaAvailable && !empty($getCurPembeli['gender_changed_at'])) {
            $lastGenderChange = strtotime((string) $getCurPembeli['gender_changed_at'] . ' UTC');
            $genderAvailableAt = $lastGenderChange === false ? null : strtotime('+6 months', $lastGenderChange);
        }
        $hasStaffProfileFields = db_connect()->fieldExists('display_name', 'user') && db_connect()->fieldExists('phone', 'user');
        $nama = $nama ?: ((string)session()->get('role') === '1'
            ? (trim((string)($getCurUser['display_name'] ?? '')) ?: ($getCurPembeli['nama'] ?? ''))
            : ($getCurPembeli['nama'] ?? ''));
        $nohp = $nohp ?: ((string)session()->get('role') === '1'
            ? (trim((string)($getCurUser['phone'] ?? '')) ?: ($getCurPembeli['nohp'] ?? ''))
            : ($getCurPembeli['nohp'] ?? ''));
        $foto = $foto ?: ($getCurPembeli['foto'] ?? '/imguser/ZGVmYXVsdA==');
        $waktuCurr = strtotime(date('Y-m-d', strtotime('+7 Hours')));
        $waktuBatas = !empty($getCurPembeli['batas_tgl_lahir']) ? strtotime($getCurPembeli['batas_tgl_lahir']) : 0;
        $waktuSelisih = $waktuBatas - $waktuCurr;
        $formatTanggal = function ($tanggal) {
            if (!$tanggal || strpos($tanggal, '-') === false) return null;
            $parts = explode('-', $tanggal);
            if (count($parts) !== 3) return null;
            return $parts[2] . '/' . $parts[1] . '/' . $parts[0];
        };
        $decodeArray = function ($value) {
            if (is_array($value)) return $value;
            $decoded = json_decode((string)$value, true);
            return is_array($decoded) ? $decoded : [];
        };

        $orders = [];
        $returns = [];
        $activeOrders = 0;
        $pendingPayment = null;
        $latestOrders = [];
        $latestReturn = null;
        if ($email && $email !== 'tamu' && session()->get('role') == '0') {
            $orders = $this->pemesananModel
                ->where('email_cus', $email)
                ->orderBy('id', 'desc')
                ->findAll(6);
            $latestOrders = array_slice($orders, 0, 3);
            foreach ($orders as $order) {
                if (in_array($order['status'] ?? '', ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening', 'Proses', 'Dikirim'], true)) {
                    $activeOrders++;
                }
                if (!$pendingPayment && in_array($order['status'] ?? '', ['Menunggu Pembayaran', 'Menunggu Pembayaran Rekening'], true)) {
                    $pendingPayment = $order;
                }
            }
            $returns = $this->returPengajuanModel
                ->where('email_cus', $email)
                ->orderBy('id', 'desc')
                ->findAll(5);
            $latestReturn = $returns[0] ?? null;
        }

        $voucherCount = 0;
        if ($email && $email !== 'tamu') {
            $voucherCount = count($this->getUsableClaimedVouchersForEmail((string)$email));
        }

        $poin = 0;
        $poinSession = session()->get("poin");
        if (is_array($poinSession)) {
            $today = strtotime(date('Y-m-d', strtotime('+7 Hours')));
            foreach ($poinSession as $p) {
                if (!empty($p['active']) && !empty($p['kadaluarsa']) && $today <= strtotime($p['kadaluarsa'])) {
                    $poin += (int)($p['nominal'] ?? 0);
                }
            }
        }

        $wishlistCount = count($decodeArray($getCurPembeli['wishlist'] ?? session()->get('wishlist')));
        $cartCount = count($decodeArray($getCurPembeli['keranjang'] ?? session()->get('keranjang')));
        $profileFields = [
            !empty($nama),
            !empty($email),
            !empty($nohp),
            in_array((string) ($getCurPembeli['gender'] ?? ''), ['pria', 'wanita'], true),
            !empty($tgl_lahir),
            !empty($foto) && $foto !== '/imguser/ZGVmYXVsdA==',
        ];
        $profileCompletion = (int)round((count(array_filter($profileFields)) / count($profileFields)) * 100);

        $usernameSettings = ['available' => false, 'username' => '', 'can_change' => false, 'next_change_label' => null];
        if ((string)session('role') === '0') {
            try {
                $usernameSettings = array_merge(
                    ['available' => true, 'can_change' => true, 'next_change_label' => null],
                    (new \App\Services\Auth\CustomerUsernames())->settings((string)$email)
                );
            } catch (\Throwable $e) {
                // Existing email/social login and account pages remain usable before schema deployment.
            }
        }

        $emailChangeSettings = ['available' => false, 'can_change' => false, 'next_change_label' => null, 'pending_email' => ''];
        if ((string)session('role') === '0') {
            try {
                $emailChangeSettings = (new \App\Services\Auth\CustomerEmailChanges())->settings((string)$email);
            } catch (\Throwable $e) {
                // Account access remains available before the migration is deployed.
            }
        }

        $data = [
            'title' => (string)session()->get('role') === '1' ? 'Akun Staf' : 'Akun Saya',
            'nama' => $nama,
            'nohp' => $nohp,
            'tgl_lahir' => $tgl_lahir,
            'gender' => (string) ($getCurPembeli['gender'] ?? ''),
            'genderSchemaAvailable' => $genderSchemaAvailable,
            'genderChangeAvailableAt' => $genderAvailableAt,
            'foto' => $foto,
            'auth_provider' => $getCurUser['auth_provider'] ?? (!empty($getCurUser['google_id']) ? 'google' : 'email'),
            'is_google_account' => !empty($getCurUser['google_id']) || (($getCurUser['auth_provider'] ?? '') === 'google'),
            'canEditStaffProfile' => (string) session()->get('role') === '1' && ($hasStaffProfileFields || !empty($getCurPembeli)),
            'canEditStaffPhoto' => (string) session()->get('role') === '1' && !empty($getCurPembeli),
            'facebookLinkState' => (string)session('role') === '0' ? $this->facebookAccountLinkState() : 'disabled',
            'usernameSettings' => $usernameSettings,
            'emailChangeSettings' => $emailChangeSettings,
            'marketingPreferences' => ['email_promotions' => true],
            'profileCompletion' => $profileCompletion,
            'activeOrders' => $activeOrders,
            'pendingPayment' => $pendingPayment,
            'latestOrders' => $latestOrders,
            'returnCount' => count($returns),
            'latestReturn' => $latestReturn,
            'voucherCount' => $voucherCount,
            'poinTotal' => $poin,
            'wishlistCount' => $wishlistCount,
            'cartCount' => $cartCount,
            'batas_tgl_lahir' => $formatTanggal($getCurPembeli['batas_tgl_lahir'] ?? null),
            'kurang_dari' => $waktuSelisih >= 0 ? true : false,
            'msg' => session()->get('msg') ? session()->get('msg') : false
        ];
        if ((string)session('role') === '0' && db_connect()->tableExists('customer_marketing_preferences')) {
            try {
                $data['marketingPreferences'] = (new \App\Services\Notifications\CustomerMarketingPreferences())->get((string)$email);
            } catch (\Throwable $e) {
                // Account/profile remains usable before or during preference-storage rollout.
            }
        }
        return view('pages/account', $data);
    }

    public function editAccount()
    {
        $email = (string)session()->get("email");
        $role = session()->get("role");
        $postedPassword = $this->request->getPost('sandi');
        $sandi = is_string($postedPassword) ? $postedPassword : '';
        $nama = (string)$this->request->getVar('nama');
        $nohp = (string)$this->request->getVar('nohp');
        $tgl_lahir = (string)$this->request->getVar('tgl_lahir');
        $currentPassword = (string)$this->request->getPost('current_sandi');
        $getCurPembeli = $this->pembeliModel->getPembeli($email) ?: [];
        if ((string) $role === '0' && $sandi !== '') {
            session()->setFlashdata('msg', 'Gunakan bagian Keamanan akun untuk mengganti sandi.');
            return redirect()->to('/account#account-security');
        }
        if ((string)$role === '1' && ($this->request->getPost('email') !== null || $this->request->getPost('new_email') !== null)) {
            $this->recordStaffPasswordAudit($email, 'EMAIL', 403, '/account/security/email');
            log_message('alert', 'Staff account email change attempt blocked for {email}', ['email' => $email]);
            session()->setFlashdata('msg', 'Email akun staf tidak dapat diubah sendiri. Hubungi DEV jika alamat email perlu diperbarui.');
            return redirect()->to('/account');
        }
        $hasStaffProfileFields = db_connect()->fieldExists('display_name', 'user') && db_connect()->fieldExists('phone', 'user');
        $canEditProfile = (string)$role === '0' || ((string)$role === '1' && ($hasStaffProfileFields || !empty($getCurPembeli)));
        $canEditPhoto = (string)$role === '0' || ((string)$role === '1' && !empty($getCurPembeli));
        if ((string)$role === '1' && $canEditProfile) {
            $nama = trim($nama);
            $nohp = trim($nohp);
            if ($nama === '' || mb_strlen($nama) > 100 || mb_strlen($nohp) > 30) {
                session()->setFlashdata('msg', 'Nama dan nomor kontak belum valid.');
                return redirect()->to('/account');
            }
        }

        $uploadedPhoto = $this->request->getFile('foto');
        $foto = false;
        $photoChangedAt = null;
        $photoTransaction = false;
        if ($uploadedPhoto && $uploadedPhoto->isValid() && !$uploadedPhoto->hasMoved()) {
            $allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
            $mime = (string)$uploadedPhoto->getMimeType();
            if (!in_array($mime, $allowedMime, true)) {
                session()->setFlashdata('msg', 'Foto profil harus berupa JPG, PNG, atau WebP.');
                return redirect()->to('/account');
            }
            if ((int)$uploadedPhoto->getSize() > 2 * 1024 * 1024) {
                session()->setFlashdata('msg', 'Ukuran foto profil maksimal 2MB.');
                return redirect()->to('/account');
            }
            $foto = file_get_contents($uploadedPhoto->getTempName());
        }

        if (($tgl_lahir !== (string)($getCurPembeli['tgl_lahir'] ?? '')) && !empty($getCurPembeli['batas_tgl_lahir'])) {
            $waktuCurr = strtotime(date('Y-m-d', strtotime('+7 Hours')));
            $waktuBatas = strtotime($getCurPembeli['batas_tgl_lahir']);
            $waktuSelisih = $waktuBatas - $waktuCurr;
            if ($waktuSelisih >= 0) {
                session()->setFlashdata('msg', 'Tanggal lahir belum dapat diubah');
                return redirect()->to('/account');
            }
        }

        if (is_string($foto) && $foto !== '' && $canEditPhoto) {
            $db = db_connect();
            $db->transBegin();
            $photoTransaction = true;
            $lockedProfile = $db->query('SELECT foto FROM pembeli WHERE email_user = ? FOR UPDATE', [$email])->getRowArray();
            $lastPhotoChange = null;
            if (preg_match('/(?:\\?|&)at=(\\d{10})(?:&|$)/', (string)($lockedProfile['foto'] ?? ''), $photoTimeMatch)) {
                $lastPhotoChange = (int)$photoTimeMatch[1];
            }
            $now = time();
            if ($lastPhotoChange !== null && $now < $lastPhotoChange + 604800) {
                $db->transRollback();
                $availableAt = $lastPhotoChange + 604800;
                $availableLabel = (new \DateTimeImmutable('@' . $availableAt))
                    ->setTimezone(new \DateTimeZone('Asia/Jakarta'))
                    ->format('d-m-Y H:i') . ' WIB';
                session()->setFlashdata('msg', 'Foto profil hanya dapat diganti setiap 7 hari. Anda dapat menggantinya kembali pada ' . $availableLabel . '.');
                return redirect()->to('/account');
            }
            $photoChangedAt = $now;
        }

        $staffPasswordVersionToActivate = null;
        if ($sandi !== '' && (string)$role === '1') {
            $db = db_connect();
            if (!$db->tableExists('admin_activity_logs') || !$db->tableExists('customer_password_sessions')) {
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                session()->setFlashdata('msg', 'Pengaturan keamanan belum siap. Hubungi DEV sebelum mengganti sandi.');
                return redirect()->to('/account');
            }
            if (strlen($sandi) < 12 || strlen($sandi) > 128) {
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                session()->setFlashdata('msg', 'Sandi baru harus terdiri dari 12 sampai 128 karakter.');
                return redirect()->to('/account');
            }
            $windowStart = gmdate('Y-m-d H:i:s', time() - 900);
            $failedAttempts = $db->table('admin_activity_logs')
                ->where('actor_email', $email)->where('route', '/account/security/password')
                ->where('http_method', 'FAIL')->where('created_at >=', $windowStart)->countAllResults();
            if ($failedAttempts >= 5) {
                $lockAlreadyLogged = $db->table('admin_activity_logs')
                    ->where('actor_email', $email)->where('route', '/account/security/password')
                    ->where('http_method', 'LOCK')->where('created_at >=', $windowStart)->countAllResults();
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                if (!$lockAlreadyLogged) $this->recordStaffPasswordAudit($email, 'LOCK', 429);
                log_message('alert', 'Repeated staff password change attempts detected for {email}', ['email' => $email]);
                session()->setFlashdata('msg', 'Perubahan sandi dikunci sementara karena terlalu banyak percobaan gagal. Coba lagi 15 menit kemudian.');
                return redirect()->to('/account');
            }
            $user = $this->userModel->getUser($email);
            if (!$user || !password_verify($currentPassword, (string)($user['sandi'] ?? ''))) {
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                $this->recordStaffPasswordAudit($email, 'FAIL', 401);
                session()->setFlashdata('msg', 'Sandi saat ini tidak sesuai. Percobaan gagal dicatat untuk keamanan akun.');
                return redirect()->to('/account');
            }

            $newSessionVersion = bin2hex(random_bytes(32));
            $ownsPasswordTransaction = !$photoTransaction;
            if ($ownsPasswordTransaction) $db->transBegin();
            try {
                $this->userModel->where('email', $email)->set(['sandi' => password_hash($sandi, PASSWORD_DEFAULT)])->update();
                $versionRow = $db->table('customer_password_sessions')->where('email_user', $email)->get()->getRowArray();
                if ($versionRow) $db->table('customer_password_sessions')->where('email_user', $email)->update(['version' => $newSessionVersion]);
                else $db->table('customer_password_sessions')->insert(['email_user' => $email, 'version' => $newSessionVersion]);
                if ($db->transStatus() === false) throw new \RuntimeException('Staff password update failed');
                if ($ownsPasswordTransaction) {
                    $db->transCommit();
                    session()->set('password_session_version', $newSessionVersion);
                    $this->recordStaffPasswordAudit($email, 'SUCCESS', 200);
                    session()->regenerate(true);
                } else {
                    $staffPasswordVersionToActivate = $newSessionVersion;
                }
            } catch (\Throwable $error) {
                if ($db->transDepth > 0) $db->transRollback();
                log_message('error', 'Staff password update failed: {type}', ['type' => get_class($error)]);
                session()->setFlashdata('msg', 'Sandi belum berhasil diperbarui. Silakan coba kembali.');
                return redirect()->to('/account');
            }
        }
        $genderTransaction = false;
        $genderChanges = [];
        if ((string) $role === '0' && $this->request->getPost('gender') !== null) {
            $db = db_connect();
            if (!$db->fieldExists('gender', 'pembeli') || !$db->fieldExists('gender_changed_at', 'pembeli')) {
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                session()->setFlashdata('msg', 'Pengaturan jenis kelamin belum siap. Silakan coba kembali nanti.');
                return redirect()->to('/account');
            }
            $newGender = strtolower(trim((string) $this->request->getPost('gender')));
            if (!in_array($newGender, ['pria', 'wanita'], true)) {
                if ($photoTransaction && $db->transDepth > 0) $db->transRollback();
                session()->setFlashdata('msg', 'Pilih jenis kelamin sebelum menyimpan profil.');
                return redirect()->to('/account');
            }
            if (!$photoTransaction) $db->transBegin();
            $genderTransaction = true;
            $lockedGender = $db->query(
                'SELECT gender, gender_changed_at FROM pembeli WHERE email_user = ? FOR UPDATE',
                [$email]
            )->getRowArray();
            if (!$lockedGender) {
                $db->transRollback();
                session()->setFlashdata('msg', 'Profil belum ditemukan. Silakan masuk kembali.');
                return redirect()->to('/account');
            }
            $currentGender = (string) ($lockedGender['gender'] ?? '');
            if ($newGender !== $currentGender) {
                $changedAt = (string) ($lockedGender['gender_changed_at'] ?? '');
                $lastChanged = $changedAt !== '' ? strtotime($changedAt . ' UTC') : false;
                $availableAt = $lastChanged === false ? false : strtotime('+6 months', $lastChanged);
                if ($availableAt !== false && $availableAt > time()) {
                    $db->transRollback();
                    session()->setFlashdata('msg', 'Jenis kelamin hanya dapat diubah setiap 6 bulan. Anda dapat mengubahnya kembali pada ' .
                        (new \DateTimeImmutable('@' . $availableAt))->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('d-m-Y H:i') . ' WIB.');
                    return redirect()->to('/account');
                }
                $genderChanges = ['gender' => $newGender, 'gender_changed_at' => gmdate('Y-m-d H:i:s')];
            }
        }
        if ($role == '0') {
            $currentFoto = (string)(session()->get('foto') ?: ($getCurPembeli['foto'] ?? '/imguser/ZGVmYXVsdA=='));
            $localFotoPath = '/imguser/' . base64_encode($email);
            if (is_string($foto) && $foto !== '' && $photoChangedAt !== null) {
                $localFotoPath .= '?v=' . substr(hash('sha256', $foto), 0, 24) . '&at=' . $photoChangedAt;
            }
            $finalFoto = $foto ? $localFotoPath : $currentFoto;

            $this->pembeliModel->where('email_user', $email)->set(array_merge([
                'nama' => $nama,
                'nohp' => $nohp,
                'tgl_lahir' => $tgl_lahir,
                'batas_tgl_lahir' => date("Y-m-d", strtotime('+1 year')),
                'foto' => $finalFoto
            ], $genderChanges))->update();

            if ($foto) {
                $existingImage = $this->gambarUserModel->getGambar($email);
                if ($existingImage) {
                    $this->gambarUserModel->where(['email_user' => $email])->set(['gambar' => $foto])->update();
                } else {
                    $this->gambarUserModel->insert(['email_user' => $email, 'gambar' => $foto]);
                }
            }

            if ($photoTransaction || $genderTransaction) {
                if ($db->transStatus() === false) {
                    $db->transRollback();
                    session()->setFlashdata('msg', 'Foto profil belum dapat disimpan. Silakan coba kembali.');
                    return redirect()->to('/account');
                }
                $db->transCommit();
            }

            session()->set([
                'nama' => $nama,
                'nohp' => $nohp,
                'tgl_lahir' => $tgl_lahir,
                'foto' => $finalFoto
            ]);
        } elseif ((string)$role === '1' && $canEditProfile) {
            $currentFoto = (string)($getCurPembeli['foto'] ?? '/imguser/ZGVmYXVsdA==');
            $localFotoPath = '/imguser/' . base64_encode($email);
            if (is_string($foto) && $foto !== '' && $photoChangedAt !== null) {
                $localFotoPath .= '?v=' . substr(hash('sha256', $foto), 0, 24) . '&at=' . $photoChangedAt;
            }
            $finalFoto = is_string($foto) && $foto !== '' ? $localFotoPath : $currentFoto;
            if ($hasStaffProfileFields) {
                $this->userModel->where('email', $email)->set(['display_name' => $nama, 'phone' => $nohp])->update();
            }
            if (!empty($getCurPembeli)) {
                $this->pembeliModel->where('email_user', $email)->set(['nama' => $nama, 'nohp' => $nohp, 'foto' => $finalFoto])->update();
                if (is_string($foto) && $foto !== '') {
                    $existingImage = $this->gambarUserModel->getGambar($email);
                    if ($existingImage) $this->gambarUserModel->where(['email_user' => $email])->set(['gambar' => $foto])->update();
                    else $this->gambarUserModel->insert(['email_user' => $email, 'gambar' => $foto]);
                    if ($photoTransaction) {
                        if ($db->transStatus() === false) {
                            $db->transRollback();
                            session()->setFlashdata('msg', 'Foto profil belum dapat disimpan. Silakan coba kembali.');
                            return redirect()->to('/account');
                        }
                        $db->transCommit();
                        if ($staffPasswordVersionToActivate !== null) {
                            session()->set('password_session_version', $staffPasswordVersionToActivate);
                            $this->recordStaffPasswordAudit($email, 'SUCCESS', 200);
                            session()->regenerate(true);
                        }
                    }
                }
            }
            session()->set(['nama' => $nama, 'nohp' => $nohp, 'foto' => $finalFoto]);
        }

        session()->setFlashdata('msg', 'Akun Anda telah diperbarui');
        return redirect()->to('/account');
    }

    private function recordStaffPasswordAudit(string $email, string $event, int $responseCode, string $route = '/account/security/password'): void
    {
        try {
            $db = db_connect();
            if (!$db->tableExists('admin_activity_logs')) return;
            $db->table('admin_activity_logs')->insert([
                'actor_email' => $email,
                'admin_role' => (string)(session('admin_role') ?: 'ADMIN'),
                'http_method' => $event,
                'route' => $route,
                'response_code' => $responseCode,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $error) {
            log_message('error', 'Staff password security audit failed: {type}', ['type' => get_class($error)]);
        }
    }
    public function contact()
    {
        $artikel = (new ArtikelModel())
            ->select(ArtikelModel::PUBLIC_ARTICLE_FIELDS)
            ->where('waktu <=', ArtikelModel::publicationCutoff())
            ->orderBy('rand()')->limit(3)->findAll();
        $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];

        // helper trim sederhana (bisa dipindah ke library kalau mau)
        $trimText = function (string $text, int $limit = 120): string {
            $text = trim(strip_tags($text));
            if (mb_strlen($text) <= $limit) return $text;
            return mb_substr($text, 0, $limit) . '…';
        };

        foreach ($artikel as $ind_a => $a) {
            // header
            $artikel[$ind_a]['header'] = '/imgart/' . $a['id'];

            // isi -> pastikan array
            $decoded = null;
            if (isset($a['isi']) && $a['isi'] !== '' && $a['isi'] !== null) {
                $decoded = json_decode($a['isi'], true);
            }
            $artikel[$ind_a]['isi'] = is_array($decoded) ? $decoded : [];

            // kategori -> array
            $artikel[$ind_a]['kategori'] = isset($a['kategori']) && $a['kategori'] !== ''
                ? explode(",", $a['kategori'])
                : [];

            // waktu -> "dd Mon YYYY"
            $ts = strtotime($a['waktu'] ?? 'now');
            $artikel[$ind_a]['waktu'] = date("d", $ts) . " " . $bulan[(int)date("m", $ts) - 1] . " " . date("Y", $ts);

            // excerpt aman:
            // prioritas: isi[0]['teks'] -> elemen lain yg punya 'teks' -> kalau 'isi' ternyata string -> kosong
            $excerpt = '';
            if (!empty($artikel[$ind_a]['isi'])) {
                // kasus umum: array of blocks
                if (isset($artikel[$ind_a]['isi'][0]['teks']) && is_string($artikel[$ind_a]['isi'][0]['teks'])) {
                    $excerpt = $artikel[$ind_a]['isi'][0]['teks'];
                } else {
                    // cari item pertama yang punya 'teks'
                    foreach ($artikel[$ind_a]['isi'] as $blk) {
                        if (is_array($blk) && isset($blk['teks']) && is_string($blk['teks'])) {
                            $excerpt = $blk['teks'];
                            break;
                        }
                        // jaga-jaga: kalau block string langsung
                        if (is_string($blk) && $blk !== '') {
                            $excerpt = $blk;
                            break;
                        }
                    }
                }
            } elseif (is_string($a['isi'] ?? null) && $a['isi'] !== '') {
                // edge-case: isi bukan JSON tapi string polos
                $excerpt = $a['isi'];
            }

            $artikel[$ind_a]['excerpt'] = $trimText((string)$excerpt);
        }

        $data = [
            'title'   => 'Kontak',
            'artikel' => $artikel,
        ];

        return view('pages/contact', $data);
    }

    public function about()
    {
        $data = [
            'title' => 'Tentang'
        ];
        return view('pages/about', $data);
    }
    public function product($nama = false)
    {
        $affiliateCode = trim((string)$this->request->getGet('ref'));
        if ($affiliateCode !== '') {
            try {
                if ((new \App\Services\Referrals\AndroidReferralProgram())->publicCode($affiliateCode)) {
                    session()->set('affiliate_referral_code', strtoupper($affiliateCode));
                }
            } catch (\Throwable $error) {
                log_message('warning', 'Affiliate link capture deferred: {type}', ['type' => get_class($error)]);
            }
        }
        $produk = $this->barangModel->getBarangNama($nama);
        if (!$produk) return redirect()->to('/all');
        $flashSaleProduct = $this->manualFlashSaleProductsById()[(string)$produk['id']] ?? null;
        $produksekategori = $this->barangModel->where(['active' => '1', 'subkategori' => $produk['subkategori']])->where('id !=', $produk['id'])->orderBy('tracking_pop', 'desc')->findAll(10, 0);
        $gambarnya = $this->gambarBarangModel->getGambar($produk['id']);
        $varian = json_decode($produk['varian'], true);
        $dimensiNormalized = $this->normalizeProductDimensions($produk['dimensi'] ?? '');
        $dimensi = [
            $dimensiNormalized['length'],
            $dimensiNormalized['width'],
            $dimensiNormalized['height'],
        ];

        $this->barangModel->where(['id' => $produk['id']])->set([
            'tracking_pop' => (int)$produk['tracking_pop'] + 1
        ])->update();

        $metakeywords = [str_replace('-', ' ', $produk['subkategori']), str_replace('-', ' ', $produk['subkategori']) . ' lunarea', str_replace('-', ' ', $produk['subkategori']) . ' semarang'];
        foreach ($varian as $v) {
            array_push($metakeywords, str_replace('-', ' ', $produk['subkategori']) . ' ' . $v);
            array_push($metakeywords, str_replace('-', ' ', $produk['subkategori']) . ' ' . $v . ' lunarea');
            array_push($metakeywords, str_replace('-', ' ', $produk['subkategori']) . ' ' . $v . ' semarang');
        }
        $ratingList = $this->ratingModel->getByBarang($produk['id']);
        foreach ($ratingList as &$rRow) {
            $rRow['nama_sensor'] = $this->sensorNama($rRow['nama_pembeli']);
        }
        unset($rRow);
        $ratingStats = $this->ratingModel->getStats($produk['id']);
        $userRating = null;
        $bolehRating = false;
        if (session()->get('isLogin') && session()->get('role') == 0 && session()->get('active') == '1') {
            $emailCus = session()->get('email');
            $userRating = $this->ratingModel->getByUser($produk['id'], $emailCus);
            $bolehRating = $this->cekPembeliProduk($emailCus, $produk['nama']);
        }
        $variantImageMap = $this->konstantaModel->getProductVariantImageMap($produk['id']);
        $wishlistItems = $this->normalizeWishlistItems(session()->get('wishlist'));
        $wishlistKeys = [];
        foreach ($wishlistItems as $wishlistItem) {
            if ((string)$wishlistItem['id'] === (string)$produk['id']) {
                $wishlistKeys[] = $this->wishlistKey($wishlistItem);
            }
        }

        $produkSeoDescription = preg_replace('/\s+/u', ' ', trim(strip_tags((string)($produk['deskripsi_nonhtml'] ?? $produk['deskripsi'] ?? ''))));
        if ($produkSeoDescription === '') {
            $produkSeoDescription = 'Lihat detail, harga, varian, dan ketersediaan ' . (string)$produk['nama'] . ' di Lunarea Furniture.';
        } elseif (mb_strlen($produkSeoDescription, 'UTF-8') > 160) {
            $produkSeoDescription = rtrim(mb_substr($produkSeoDescription, 0, 157, 'UTF-8')) . '...';
        }

        $data = [
            'title' => $produk['nama'],
            'metaDeskripsi' => $produkSeoDescription,
            'produk' => $produk,
            'flashSaleProduct' => $flashSaleProduct,
            'gambar' => $gambarnya,
            'varian' => $varian,
            'dimensi' => $dimensi,
            'produksekategori' => $produksekategori,
            'msg' => session()->getFlashdata('msg'),
            'geser_container_melayang' => true,
            'stok' => $produk['stok'],
            'metaKeyword' => implode(',', $metakeywords),
            'ratingList' => $ratingList,
            'ratingStats' => $ratingStats,
            'userRating' => $userRating,
            'bolehRating' => $bolehRating,
            'variantImageMap' => $variantImageMap,
            'wishlistKeys' => $wishlistKeys
        ];
        return view('pages/product', $data);
    }

    private function cekPembeliProduk($emailCus, $namaProduk)
    {
        $pemesanan = $this->pemesananModel
            ->where('email_cus', $emailCus)
            ->whereIn('status', ['Dikirim', 'Selesai'])
            ->findAll();
        foreach ($pemesanan as $p) {
            $items = json_decode($p['items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $item) {
                $namaItem = isset($item['name']) ? $item['name'] : '';
                $namaBarangItem = trim(explode("(", $namaItem)[0]);
                if ($namaBarangItem == $namaProduk) {
                    return true;
                }
            }
        }
        return false;
    }

    private function sensorNama($nama)
    {
        $nama = trim($nama);
        if ($nama === '') return 'Anonim';
        $parts = preg_split('/\s+/', $nama);
        $hasil = [];
        foreach ($parts as $kata) {
            $len = mb_strlen($kata);
            if ($len <= 2) {
                $hasil[] = $kata;
            } else if ($len <= 4) {
                $hasil[] = mb_substr($kata, 0, 1) . str_repeat('*', $len - 2) . mb_substr($kata, -1);
            } else {
                $hasil[] = mb_substr($kata, 0, 2) . str_repeat('*', $len - 3) . mb_substr($kata, -1);
            }
        }
        return implode(' ', $hasil);
    }

    public function addRating($id_barang)
    {
        if (!session()->get('isLogin') || session()->get('role') != 0 || session()->get('active') != '1') {
            session()->setFlashdata('msg', 'Anda harus login dan verifikasi email untuk memberikan rating.');
            return redirect()->back();
        }
        $produk = $this->barangModel->where('id', $id_barang)->first();
        if (!$produk) {
            session()->setFlashdata('msg', 'Produk tidak ditemukan.');
            return redirect()->back();
        }
        $emailCus = session()->get('email');
        if (!$this->cekPembeliProduk($emailCus, $produk['nama'])) {
            session()->setFlashdata('msg', 'Anda hanya bisa memberikan rating jika sudah membeli produk ini.');
            return redirect()->to('/product/' . $produk['path']);
        }

        $rating = (int)$this->request->getVar('rating');
        if ($rating < 1 || $rating > 5) {
            session()->setFlashdata('msg', 'Rating harus antara 1 sampai 5.');
            return redirect()->to('/product/' . $produk['path']);
        }
        $komentar = trim((string)$this->request->getVar('komentar'));
        if (mb_strlen($komentar) > 1000) {
            $komentar = mb_substr($komentar, 0, 1000);
        }

        $pembeli = $this->pembeliModel->getPembeli($emailCus);
        $namaPembeli = $pembeli && !empty($pembeli['nama']) ? $pembeli['nama'] : explode('@', $emailCus)[0];

        $existing = $this->ratingModel->getByUser($id_barang, $emailCus);
        $now = date('Y-m-d H:i:s');
        if ($existing) {
            $this->ratingModel->where('id', $existing['id'])->set([
                'rating' => $rating,
                'komentar' => $komentar,
                'nama_pembeli' => $namaPembeli,
                'updated_at' => $now
            ])->update();
            session()->setFlashdata('msg', 'Rating berhasil diperbarui.');
        } else {
            $this->ratingModel->insert([
                'id_barang' => $id_barang,
                'email_cus' => $emailCus,
                'nama_pembeli' => $namaPembeli,
                'rating' => $rating,
                'komentar' => $komentar,
                'created_at' => $now,
                'updated_at' => $now
            ]);
            session()->setFlashdata('msg', 'Terima kasih atas rating Anda.');
        }
        return redirect()->to('/product/' . $produk['path'] . '#rating-section');
    }

    public function delRating($id_rating)
    {
        if (!session()->get('isLogin') || session()->get('role') == 0) {
            session()->setFlashdata('msg', 'Tidak diizinkan.');
            return redirect()->back();
        }
        $r = $this->ratingModel->where('id', $id_rating)->first();
        if (!$r) {
            session()->setFlashdata('msg', 'Rating tidak ditemukan.');
            return redirect()->back();
        }
        $produk = $this->barangModel->where('id', $r['id_barang'])->first();
        $this->ratingModel->where('id', $id_rating)->delete();
        session()->setFlashdata('msg', 'Rating berhasil dihapus.');
        $fromAdmin = $this->request->getVar('from_admin');
        if ($fromAdmin) {
            return redirect()->to('/manageratingterjual#tab-rating');
        }
        if ($produk) {
            return redirect()->to('/product/' . $produk['path'] . '#rating-section');
        }
        return redirect()->back();
    }

    public function manageRatingTerjual()
    {
        $cari = trim((string)$this->request->getVar('cari'));
        if ($cari !== '') {
            $produkAll = $this->barangModel->like('pencarian', $cari, 'both')->orderBy('nama', 'asc')->findAll();
        } else {
            $produkAll = $this->barangModel->orderBy('nama', 'asc')->findAll();
        }

        $statsMap = [];
        $allRatings = $this->ratingModel->orderBy('created_at', 'desc')->findAll();
        foreach ($allRatings as $rRow) {
            $bid = $rRow['id_barang'];
            if (!isset($statsMap[$bid])) {
                $statsMap[$bid] = ['count' => 0, 'total' => 0];
            }
            $statsMap[$bid]['count']++;
            $statsMap[$bid]['total'] += (int)$rRow['rating'];
        }

        $produkList = [];
        foreach ($produkAll as $p) {
            $bid = $p['id'];
            $stat = isset($statsMap[$bid]) ? $statsMap[$bid] : ['count' => 0, 'total' => 0];
            $p['rating_count'] = $stat['count'];
            $p['rating_avg'] = $stat['count'] > 0 ? round($stat['total'] / $stat['count'], 1) : 0;
            $produkList[] = $p;
        }

        $namaBarangMap = [];
        foreach ($produkAll as $p) {
            $namaBarangMap[$p['id']] = ['nama' => $p['nama'], 'path' => $p['path']];
        }

        $filterBarang = trim((string)$this->request->getVar('filter_barang'));
        if ($filterBarang !== '' && $filterBarang !== '0') {
            $ratingList = $this->ratingModel->where('id_barang', $filterBarang)->orderBy('created_at', 'desc')->findAll();
        } else {
            $ratingList = $allRatings;
        }
        foreach ($ratingList as &$rRow) {
            $rRow['nama_sensor'] = $this->sensorNama($rRow['nama_pembeli']);
            $rRow['nama_barang'] = isset($namaBarangMap[$rRow['id_barang']]) ? $namaBarangMap[$rRow['id_barang']]['nama'] : '-';
            $rRow['path_barang'] = isset($namaBarangMap[$rRow['id_barang']]) ? $namaBarangMap[$rRow['id_barang']]['path'] : '';
        }
        unset($rRow);

        $data = [
            'title' => 'Kelola Rating & Terjual',
            'produk' => $produkList,
            'ratingList' => $ratingList,
            'cari' => $cari,
            'filterBarang' => $filterBarang,
            'produkOpsi' => $produkAll,
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/manageRatingTerjual', $data);
    }

    public function updateTerjualAdmin($id_barang)
    {
        $produk = $this->barangModel->where('id', $id_barang)->first();
        if (!$produk) {
            session()->setFlashdata('msg', 'Produk tidak ditemukan.');
            return redirect()->to('/manageratingterjual');
        }
        $terjual = (int)$this->request->getVar('terjual');
        $terjualCustom = (int)$this->request->getVar('terjual_custom');
        if ($terjual < 0) $terjual = 0;
        if ($terjualCustom < 0) $terjualCustom = 0;
        $this->barangModel->where('id', $id_barang)->set([
            'terjual' => $terjual,
            'terjual_custom' => $terjualCustom
        ])->update();
        session()->setFlashdata('msg', 'Terjual produk "' . $produk['nama'] . '" berhasil diperbarui.');
        return redirect()->to('/manageratingterjual#tab-terjual');
    }

    public function editRatingAdmin($id_rating)
    {
        $r = $this->ratingModel->where('id', $id_rating)->first();
        if (!$r) {
            session()->setFlashdata('msg', 'Rating tidak ditemukan.');
            return redirect()->to('/manageratingterjual');
        }
        $rating = (int)$this->request->getVar('rating');
        if ($rating < 1) $rating = 1;
        if ($rating > 5) $rating = 5;
        $komentar = trim((string)$this->request->getVar('komentar'));
        if (mb_strlen($komentar) > 1000) {
            $komentar = mb_substr($komentar, 0, 1000);
        }
        $namaPembeli = trim((string)$this->request->getVar('nama_pembeli'));
        if ($namaPembeli === '') $namaPembeli = $r['nama_pembeli'];

        $this->ratingModel->where('id', $id_rating)->set([
            'rating' => $rating,
            'komentar' => $komentar,
            'nama_pembeli' => $namaPembeli,
            'updated_at' => date('Y-m-d H:i:s')
        ])->update();
        session()->setFlashdata('msg', 'Rating berhasil diperbarui.');
        return redirect()->to('/manageratingterjual#tab-rating');
    }

    private function generateKomentar($bintang)
    {
        // Bank frase: tiap kategori berisi banyak fragmen kalimat berbeda
        $opener5 = [
            'Barangnya sangat bagus', 'Mantap banget produknya', 'Suka banget sama barang ini', 'Bagus banget kualitasnya',
            'Wah keren, sesuai ekspektasi', 'Sangat puas dengan pembelian ini', 'Top markotop pokoknya', 'Recommended banget sellernya',
            'Produknya melebihi ekspektasi saya', 'Mantul, mantap betul', 'Barang berkualitas tinggi', 'Pas banget di hati',
            'Cinta banget sama produknya', 'Worth it banget harganya', 'Bagus banget, ga nyangka', 'Beneran puas sama produknya',
            'Pengiriman cepat dan barang bagus', 'Wow, kualitasnya juara', 'Anak-anak suka banget', 'Istri saya seneng banget'
        ];
        $opener4 = [
            'Produknya bagus', 'Kualitas oke', 'Lumayan bagus', 'Cukup memuaskan',
            'Sesuai dengan deskripsi', 'Overall puas', 'Barangnya cukup bagus', 'Recommended',
            'Pelayanan baik', 'Bagus sih', 'Cukup oke kok', 'Mantap walaupun ada minus',
            'Sesuai harga lah ya', 'Lumayan worth it', 'Barangnya bagus kok', 'Sip lah'
        ];
        $opener3 = [
            'Produknya standar saja', 'Cukup oke', 'Lumayan', 'Biasa aja sih',
            'Sesuai dengan harganya', 'Cukup memuaskan', 'Standar', 'Ya gitu lah',
            'Untuk harga segini lumayan', 'Tidak istimewa tapi ya okelah', 'Cukup',
            'Bukan yang terbaik, tapi oke', 'Ada plus minusnya', 'Lumayanlah ya'
        ];

        $bodyPositif = [
            'sesuai deskripsi', 'packingnya rapi banget', 'pengiriman cepat sekali', 'kurirnya ramah',
            'warnanya cantik', 'bahannya kokoh', 'finishingnya halus', 'kualitasnya premium',
            'ukurannya pas', 'modelnya elegan', 'tampilan sangat menarik', 'kemasan aman',
            'bonus stiker keren', 'tidak ada kerusakan', 'detail rapi', 'sangat presisi',
            'bahan kuat', 'tidak goyang', 'pas dipake', 'cocok buat di rumah',
            'desainnya simpel tapi cantik', 'sellernya fast respon', 'admin ramah dan informatif',
            'instruksi perakitan jelas', 'cocok untuk hadiah', 'mudah dirakit', 'beratnya pas'
        ];
        $bodyNetral = [
            'pengiriman agak lama', 'perakitannya lumayan ribet', 'ada sedikit baret kecil', 'warnanya sedikit beda dari foto',
            'ukuran agak beda sedikit', 'finishing kurang rata sedikit', 'instruksi perakitan kurang jelas', 'packing biasa saja',
            'untuk merakit perlu kesabaran', 'ada satu skrup yang kurang', 'baut sedikit longgar', 'sudut agak kasar sedikit',
            'butuh waktu untuk merapikan', 'kurirnya agak telat', 'estimasi sampai bisa lebih cepat',
            'kemasan agak penyok di luar tapi isi aman', 'butuh extra alat untuk merakit', 'agak susah dibersihkan'
        ];

        $closer5 = [
            'Pasti order lagi.', 'Terima kasih seller!', '5 bintang pantas banget!', 'Top!',
            'Mantul pokoknya!', 'Recommended seller!', 'Sukses terus!', 'Pasti repeat order.',
            'Wajib coba!', 'Worth it banget.', 'Puas banget belanja di sini.', 'Sukses selalu.',
            'Terbaik!', 'Salut sama kualitasnya.'
        ];
        $closer4 = [
            'Recommended.', 'Tetap puas kok.', 'Bisa order lagi nanti.', 'Lumayan worth it.',
            'Sukses ya seller.', 'Semoga makin bagus.', 'Tetap mantap.', 'Cukup direkomendasikan.',
            'Overall puas.', 'Lain kali order lagi semoga lebih cepat.'
        ];
        $closer3 = [
            'Semoga makin bagus ke depannya.', 'Mungkin bisa diperbaiki.', 'Cukup lah ya.',
            'Saran: tingkatkan kualitas finishing.', 'Boleh dicoba.', 'Mudah-mudahan awet.',
            'Lumayan untuk pemakaian harian.', 'Saran: perbanyak varian warna.'
        ];

        if ($bintang == 5) {
            $op = $opener5;
            $bd = $bodyPositif;
            $cl = $closer5;
        } else if ($bintang == 4) {
            $op = $opener4;
            $bd = mt_rand(0, 1) ? $bodyPositif : $bodyNetral;
            $cl = $closer4;
        } else {
            $op = $opener3;
            $bd = $bodyNetral;
            $cl = $closer3;
        }

        $opener = $op[array_rand($op)];
        // pilih 1-2 body fragment unik
        $bodyKeys = array_rand($bd, min(count($bd), mt_rand(1, 2)));
        if (!is_array($bodyKeys)) $bodyKeys = [$bodyKeys];
        $bodyParts = [];
        foreach ($bodyKeys as $k) $bodyParts[] = $bd[$k];
        $bodyText = implode(', ', $bodyParts);

        // 30% chance tanpa closer (komentar lebih pendek)
        $tutup = mt_rand(0, 99) < 70 ? ' ' . $cl[array_rand($cl)] : '';
        // 50% chance pakai koma sebelum body, 50% pakai titik
        $pemisah = mt_rand(0, 1) ? ', ' : '. ';

        return $opener . $pemisah . $bodyText . '.' . $tutup;
    }

    private function bankNamaIndonesia()
    {
        $namaDepan = ['Adi', 'Budi', 'Citra', 'Dewi', 'Eko', 'Fitri', 'Gilang', 'Hana', 'Indra', 'Joko', 'Kartika', 'Lina', 'Maya', 'Nadia', 'Oki', 'Putri', 'Rian', 'Sari', 'Tono', 'Umi', 'Vina', 'Wahyu', 'Yuni', 'Zaki', 'Bayu', 'Dian', 'Endah', 'Galih', 'Heni', 'Ilham', 'Jihan', 'Krisna', 'Lukman', 'Maharani', 'Naufal', 'Olivia', 'Prabowo', 'Qori', 'Rangga', 'Siska', 'Tika', 'Ujang', 'Vera', 'Widya', 'Yoga', 'Zahra', 'Anton', 'Bagas', 'Cahya', 'Dimas', 'Hesti', 'Reza', 'Rini', 'Anisa', 'Faisal', 'Gita', 'Hendra', 'Intan', 'Yudi', 'Tari'];
        $namaBelakang = ['Pratama', 'Setiawan', 'Wijaya', 'Permata', 'Nugroho', 'Saputra', 'Hartono', 'Lestari', 'Maulana', 'Anggraini', 'Rahmawati', 'Susanto', 'Kusuma', 'Iskandar', 'Hidayat', 'Firmansyah', 'Santoso', 'Wibowo', 'Prasetyo', 'Mahendra', 'Sulistiyo', 'Hakim', 'Ramadhan', 'Kurniawan', 'Sari', 'Putra', 'Putri', 'Aditya', 'Yulianto', 'Halim', 'Suryadi', 'Cahyono', 'Wardana', 'Pranata', 'Sinaga', 'Manurung', 'Tambunan', 'Simbolon'];
        return ['depan' => $namaDepan, 'belakang' => $namaBelakang];
    }

    public function generateDummyRatingTerjual()
    {
        return $this->_runGenerate(false);
    }

    public function freshGenerateDummyRatingTerjual()
    {
        return $this->_runGenerate(true);
    }

    private function _runGenerate($fresh = false)
    {
        $countDeleted = 0;
        if ($fresh) {
            $countDeleted = $this->ratingModel->like('email_cus', '@dummymail.com', 'before')->countAllResults();
            $this->ratingModel->like('email_cus', '@dummymail.com', 'before')->delete();
        }

        $nama = $this->bankNamaIndonesia();
        $namaDepan = $nama['depan'];
        $namaBelakang = $nama['belakang'];

        $produkAll = $this->barangModel->findAll();
        $countTerjual = 0;
        $countRating = 0;
        $countSkip = 0;

        foreach ($produkAll as $p) {
            $idBarang = $p['id'];

            $randomTerjual = rand(5, 400);
            $this->barangModel->where('id', $idBarang)->set([
                'terjual' => $randomTerjual
            ])->update();
            $countTerjual++;

            $existing = $this->ratingModel->where('id_barang', $idBarang)->countAllResults();
            if ($existing > 0) {
                $countSkip++;
                continue;
            }

            $jmlRating = rand(3, 7);
            $usedEmails = [];
            for ($i = 0; $i < $jmlRating; $i++) {
                $depan = $namaDepan[array_rand($namaDepan)];
                $belakang = $namaBelakang[array_rand($namaBelakang)];
                $namaPembeli = $depan . ' ' . $belakang;

                $emailCus = strtolower($depan . '.' . $belakang) . rand(10, 99999) . '@dummymail.com';
                $tryCount = 0;
                while (in_array($emailCus, $usedEmails) && $tryCount < 10) {
                    $emailCus = strtolower($depan . '.' . $belakang) . rand(10, 999999) . '@dummymail.com';
                    $tryCount++;
                }
                $usedEmails[] = $emailCus;

                $bintang = rand(3, 5);
                $kom = $this->generateKomentar($bintang);

                $hariLalu = rand(1, 180);
                $tgl = date('Y-m-d H:i:s', strtotime("-{$hariLalu} days") + rand(0, 86400));

                $this->ratingModel->insert([
                    'id_barang' => $idBarang,
                    'email_cus' => $emailCus,
                    'nama_pembeli' => $namaPembeli,
                    'rating' => $bintang,
                    'komentar' => $kom,
                    'created_at' => $tgl,
                    'updated_at' => $tgl
                ]);
                $countRating++;
            }
        }

        $pesan = "Berhasil: {$countTerjual} produk terjual di-random, {$countRating} rating dummy ditambahkan";
        if ($fresh) {
            $pesan = "Fresh generate selesai: {$countDeleted} rating dummy lama dihapus, {$countTerjual} terjual di-random, {$countRating} rating baru dibuat.";
        } else {
            $pesan .= " ({$countSkip} produk di-skip karena sudah ada rating).";
        }
        session()->setFlashdata('msg', $pesan);
        return redirect()->to('/manageratingterjual');
    }

    public function hapusDummyRating()
    {
        $count = $this->ratingModel->like('email_cus', '@dummymail.com', 'before')->countAllResults();
        $this->ratingModel->like('email_cus', '@dummymail.com', 'before')->delete();
        session()->setFlashdata('msg', "Berhasil menghapus {$count} rating dummy.");
        return redirect()->to('/manageratingterjual');
    }

    /** Lightweight public autocomplete endpoint for the site-wide product search. */
    public function searchSuggest()
    {
        $query = trim(preg_replace('/\s+/u', ' ', (string)$this->request->getGet('q')) ?? '');
        if (mb_strlen($query) < 2 || mb_strlen($query) > 100) {
            return $this->response->setStatusCode(200)->setJSON(['items' => []]);
        }

        $tokens = array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [],
            static fn($token) => mb_strlen($token) >= 2
        )));
        $tokens = array_slice($tokens, 0, 6);
        if (!$tokens) return $this->response->setJSON(['items' => []]);

        $db = \Config\Database::connect();
        $model = $this->barangModel
            ->select('id,nama,path,harga,diskon,kategori,subkategori,tracking_pop')
            ->where('active', '1');
        foreach ($tokens as $token) {
            $model->groupStart()
                ->like('nama', $token)
                ->orLike('pencarian', $token)
                ->orLike('kategori', $token)
                ->orLike('subkategori', $token)
                ->groupEnd();
        }

        $normalizedQuery = mb_strtolower($query);
        $escapedExact = $db->escape($normalizedQuery);
        $escapedPrefix = $db->escape($normalizedQuery . '%');
        $rows = $model
            ->orderBy("CASE WHEN LOWER(nama) = {$escapedExact} THEN 0 WHEN LOWER(nama) LIKE {$escapedPrefix} THEN 1 ELSE 2 END", 'ASC', false)
            ->orderBy('tracking_pop', 'DESC')
            ->orderBy('nama', 'ASC')
            ->findAll(8);

        $items = array_map(static function (array $row): array {
            $digits = preg_replace('/[^0-9]/', '', (string)($row['harga'] ?? '0'));
            $price = max(0, (int)($digits === '' ? 0 : $digits));
            return [
                'name' => (string)($row['nama'] ?? ''),
                'category' => trim(str_replace('-', ' ', (string)($row['kategori'] ?? ''))),
                'price' => 'Rp ' . number_format($price, 0, ',', '.'),
                'discount' => min(100, max(0, (int)($row['diskon'] ?? 0))),
                'image' => base_url('imgproduct/' . rawurlencode((string)$row['id']) . '/1'),
                'url' => site_url('product/' . rawurlencode((string)($row['path'] ?? ''))),
            ];
        }, $rows);

        return $this->response
            ->setHeader('Cache-Control', 'public, max-age=20, stale-while-revalidate=40')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setJSON(['items' => $items]);
    }

    public function productFilter($namaDash, $page = 1)
    {
        $nama = str_replace("-", " ", $namaDash);
        $pagination = (int)$page;
        if ($pagination > 1) {
            $hitungOffset = 20 * ($pagination - 1);
            $produk = $this->barangModel->select('id,nama,path,harga,diskon,varian,terjual,terjual_custom')->where(['active' => '1'])->like("pencarian", $nama, "both")->orderBy('pencarian', 'asc')->findAll(20, $hitungOffset);
        } else {
            $produk = $this->barangModel->select('id,nama,path,harga,diskon,varian,terjual,terjual_custom')->where(['active' => '1'])->like("pencarian", $nama, "both")->orderBy('pencarian', 'asc')->findAll(20, 0);
        }
        $semuaproduk = $this->barangModel->where(['active' => '1'])->like("pencarian", $nama, "both")->countAllResults();

        $data = [
            'title' => 'Produk',
            'metaRobots' => 'noindex, follow',
            'produk' => $produk,
            'nama' => $nama,
            'kategori' => false,
            'semuaProduk' => $semuaproduk,
            'page' => $page,
            'categoryImages' => $this->konstantaModel->getCategoryImages(),
        ];
        return view('pages/all', $data);
    }

    protected function invoiceShipment(string $orderId): ?array
    {
        return \Config\Database::connect()->tableExists('order_shipments')
            ? ($this->orderShipmentModel->getByOrderId($orderId) ?: null) : null;
    }

    public function invoice($id_mid)
    {
        $order = $this->pemesananModel->getPemesanan($id_mid);
        $this->response->removeHeader('Cache-Control');
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('X-Robots-Tag', 'noindex, nofollow');
        if (!\App\Services\Orders\InvoiceDocument::canRead(
            $order ?: null, session('email'), session('role'), (bool)session('isLogin')
        )) {
            return $this->response->setStatusCode(404)->setBody('Invoice tidak ditemukan.');
        }
        $shipment = \Config\Database::connect()->tableExists('order_shipments')
            ? $this->orderShipmentModel->getByOrderId((string)$order['id_midtrans']) : null;
        $invoice = \App\Services\Orders\InvoiceDocument::build($order, $shipment ?: null);
        if ($this->request->getGet('preview') === '1') {
            return $this->response->setContentType('text/html')->setBody(
                view('pages/invoice', ['invoice'=>$invoice, 'pdf'=>false], ['saveData'=>false])
            );
        }
        try {
            $pdf = (new \App\Services\Orders\InvoicePdf())->render($invoice);
        } catch (\Throwable $e) {
            log_message('error', 'Invoice PDF rendering failed: {type}', ['type'=>get_class($e)]);
            return $this->response->setStatusCode(503)->setHeader('Retry-After', '60')
                ->setBody('Invoice sedang dipersiapkan. Silakan coba kembali beberapa saat lagi.');
        }
        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $invoice['filename'] . '"')
            ->setBody($pdf);
    }
    private function fixIsiArtikel()
    {
        $allArtikel = $this->artikelModel
            ->select('id')
            ->select('isi')
            ->findAll();
        foreach ($allArtikel as $a) {
            $isiFix = '';
            $isi = json_decode($a['isi'], true);
            foreach ($isi as $i) {
                switch ($i['tag']) {
                    case 'h1':
                        $isiFix .= '<h2>' . $i['teks'] . '</h2>';
                        break;
                    case 'h2':
                        $isiFix .= '<h2>' . $i['teks'] . '</h2>';
                        break;
                    case 'h3':
                        $isiFix .= '<h4>' . $i['teks'] . '</h4>';
                        break;
                    case 'h4':
                        $isiFix .= '<h4>' . $i['teks'] . '</h4>';
                        break;
                    case 'p':
                        $isiFix .= '<p>' . $i['teks'] . '</p>';
                        break;
                    case 'a':
                        $isiFix .= '<a href="' . $i['link'] . '">' . $i['teks'] . '</a>';
                        break;
                    default:
                        break;
                }
            }
            $this->artikelModel->where(['id' => $a['id']])->set(['isi' => $isiFix])->update();
        }
        dd('berhasil');
    }
    private function fixKurir()
    {
        $transaksi = $this->pemesananModel->findAll();
        foreach ($transaksi as $t) {
            if ($t['kurir'] != 'kosong') {
                $this->pemesananModel->where(['id' => $t['id']])->set(['kurir' => 'Lunarea - Darat'])->update();
            }
        }
        return $this->response->setJSON(['success' => true], false);
    }
    private function isitier($urutan)
    {
        if ($urutan == '1') {
            $pembeli = $this->pembeliModel->findAll();
            foreach ($pembeli as $p) {
                $this->pembeliModel->where(['email_user' => $p['email_user']])->set(['tier' => json_encode([
                    'label' => 'bronze',
                    'data' => []
                ])])->update();
            }
        } else if ($urutan == '2') {
            $pemesanan = $this->pemesananModel->findAll();
            foreach ($pemesanan as $p) {
                $dataMid = json_decode($p['data_mid'], true);
                $transaction_time = explode(" ", $dataMid['transaction_time'])[0];
                $kadaluarsa = (((int)explode("-", $transaction_time)[0]) + 1) . "-" . explode("-", $transaction_time)[1] . "-" . explode("-", $transaction_time)[2];
                $nominal = (int)$dataMid['gross_amount'];
                $idPesanan = $dataMid['order_id'];
                $datanya = [
                    'kadaluarsa' => $kadaluarsa,
                    'nominal' => $nominal,
                    'id_pesanan' => $idPesanan,
                ];

                $pembeli = $this->pembeliModel->where(['email_user' => $p['email_cus']])->first();
                if ($pembeli) {
                    $getTier = json_decode($pembeli['tier'], true);
                    $waktuCurr = strtotime("+7 Hours");
                    // $waktuCurrYmd = strtotime(date("Y-m-d", $waktuCurr));
                    if ($waktuCurr <= strtotime($kadaluarsa)) {
                        array_push($getTier['data'], $datanya);
                        $this->pembeliModel->where(['email_user' => $p['email_cus']])->set(['tier' => json_encode($getTier)])->update();
                    }
                }
            }
        } else if ($urutan == '3') {
            $pembeli = $this->pembeliModel->findAll();
            foreach ($pembeli as $p) {
                $tier = json_decode($p['tier'], true);
                $data = $tier['data'];
                $jumlah = 0;
                foreach ($data as $d) {
                    $jumlah += (int)$d['nominal'];
                }
                if ($jumlah < 10000000) {
                    $label = 'bronze';
                } else if ($jumlah < 50000000) {
                    $label = 'silver';
                } else if ($jumlah < 100000000) {
                    $label = 'gold';
                } else if ($jumlah >= 100000000) {
                    $label = 'platinum';
                }
                $tier['label'] = $label;
                $this->pembeliModel->where(['email_user' => $p['email_user']])->set(['tier' => json_encode($tier)])->update();
            }
        }
        return $this->response->setJSON(['success' => true], false);
    }
    private function qris($string)
    {
        $auth = base64_encode("" . ":"); //yg kiri midtrans server key
        $order_id = explode("-", $string)[0];
        $amount = (int)explode("-", $string)[1];
        $body = [
            "payment_type" => "qris",
            "transaction_details" => [
                "order_id" => $order_id,
                "gross_amount" => $amount,
            ],
        ];
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://api.midtrans.com/v2/charge",
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array(
                "authorization: Basic " . $auth,
                "content-type: application/json",
                "Accept: application/json"
            ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if ($err) {
            return "cURL Error #:" . $err;
        }
        $qris = json_decode($response, true);
        dd($qris);
    }

    //============ ADMIN ==============//
    public function listForm()
    {
        $form = $this->formModel->getForm();
        $data = [
            'title' => 'List Formulir',
            'form' => $form
        ];
        return view('pages/listForm', $data);
    }
    public function listCustomer($page = 1, $status = 'all')
    {
        if (!session('isLogin') || (string)session('role') !== '1') return redirect()->to('/login');
        $page = max(1, (int)$page);
        $perPage = 20;
        $allowedStatus = [
            'all' => null,
            'Proses' => 'Proses',
            'Menunggu-Pembayaran' => 'Menunggu Pembayaran',
            'Menunggu-Pembayaran-Rekening' => 'Menunggu Pembayaran Rekening',
            'Kadaluarsa' => 'Kadaluarsa',
            'Ditolak' => 'Ditolak',
            'Dibatalkan' => 'Dibatalkan',
            'Dikirim' => 'Dikirim',
            'Selesai' => 'Selesai',
        ];
        if (!array_key_exists((string)$status, $allowedStatus)) $status = 'all';

        $targetStatus = $allowedStatus[(string)$status] ?? null;
        // Keep unmarked legacy orders visible as read-only history; explicit sandbox
        // orders stay out of the production admin queue.
        $totalFiltered = $this->pemesananModel->countAdminOrders($targetStatus);
        $totalAllOrders = $this->pemesananModel->countAdminOrders();
        $maxPage = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $maxPage);
        $transaksiCus = $this->pemesananModel->getAdminOrdersPage($targetStatus, $perPage, ($page - 1) * $perPage);
        $shipmentMap = $this->getShipmentMapForOrders($transaksiCus, true);
        $transaksiCusNoJSON = [];
        foreach ($transaksiCus as $transaksi) {
            $arr = [
                'id' => $transaksi['id'],
                'email_cus' => $transaksi['email_cus'],
                'nama_pen' => $transaksi['nama_pen'],
                'hp_pen' => $transaksi['hp_pen'],
                'alamat_pen' => $transaksi['alamat_pen'],
                'resi' => $transaksi['resi'],
                'id_midtrans' => $transaksi['id_midtrans'],
                'items' => json_decode($transaksi['items'], true) ?: [],
                'status' => $transaksi['status'],
                'is_legacy' => PaymentSafety::storedEnvironment($transaksi) === null,
                'is_production' => PaymentSafety::isExplicitProductionOrder($transaksi),
                'kurir' => $transaksi['kurir'],
                'data_mid' => json_decode($transaksi['data_mid'], true) ?: [],
                'note' => $transaksi['note'],
                'bukti_bayar' => $transaksi['bukti_bayar'] ? '/imgbuktibayar/' . $transaksi['id_midtrans'] : false,
                'shipment' => $shipmentMap[$transaksi['id_midtrans']] ?? null,
            ];
            array_push($transaksiCusNoJSON, $arr);
        }
        $transaksiJson = json_encode($transaksiCusNoJSON);
        $ws_url = env('WS_URL', 'DefaultValue');
        $data = [
            'title' => 'List Customer',
            'transaksiCus' => $transaksiCusNoJSON,
            'semuaTransaksiCus' => [],
            'transaksiJson' => $transaksiJson,
            'page' => $page,
            'status' => $status,
            'perPage' => $perPage,
            'totalFiltered' => $totalFiltered,
            'totalAllOrders' => $totalAllOrders,
            'actionCounts' => $this->pemesananModel->getAdminActionableOrderCounts(),
            'wsUrl' => $ws_url
        ];
        return view('pages/listCustomer', $data);
    }
    public function payOrderConfirm($id_midtrans, $confirm)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $dataTransaksi_curr = $this->pemesananModel->getPemesanan($id_midtrans);
        if (!$dataTransaksi_curr) {
            session()->setFlashdata('msg', 'Pesanan tidak ditemukan');
            return redirect()->to('/listcustomer')->withCookies();
        }
        if (!PaymentSafety::isExplicitProductionOrder($dataTransaksi_curr)) {
            session()->setFlashdata('msg', 'Pesanan lama atau sandbox hanya tersedia sebagai riwayat.');
            return redirect()->to('/listcustomer')->withCookies();
        }
        $oldStatus = (string)($dataTransaksi_curr['status'] ?? '');
        if ($oldStatus !== 'Menunggu Pembayaran Rekening') {
            return redirect()->to('/listcustomer')->withCookies()->with('msg', 'Pesanan ini sudah diproses. Konfirmasi tidak diulang.');
        }
        $dataMid_curr = json_decode($dataTransaksi_curr['data_mid'], true);
        switch ($confirm) {
            case 'cancel':
                $dataMid_curr['transaction_status'] = 'cancel';
                $status = 'Dibatalkan';
                break;
            case 'accept':
                $dataMid_curr['transaction_status'] = 'settlement';
                $status = 'Proses';
                break;
            default:
                session()->setFlashdata('msg', 'Konfirmasi salah');
                return redirect()->to('/listcustomer')->withCookies();
                break;
        }
        $this->pemesananModel->where('id_midtrans', $id_midtrans)->where('status', $oldStatus)->set([
            'status' => $status,
            'data_mid' => json_encode($dataMid_curr),
        ])->update();
        if (\Config\Database::connect()->affectedRows() !== 1) {
            return redirect()->to('/listcustomer')->withCookies()->with('msg', 'Pesanan sudah diperbarui oleh proses lain. Muat ulang daftar pesanan.');
        }

        $dataTransaksiFulDariDatabase = $this->pemesananModel->where('id_midtrans', $id_midtrans)->first();
        if ($dataTransaksiFulDariDatabase && $status !== $oldStatus) {
            $this->kirimEmailStatusPembayaran($dataTransaksiFulDariDatabase, $status);
            $this->kirimEmailAdminStatusPembayaran($dataTransaksiFulDariDatabase, $status);
        }
        if ($status == 'Proses') {
            if ($dataTransaksiFulDariDatabase['idVoucher'] != 0) {
                $this->voucherClaimedModel->where([
                    'id_voucher' => $dataTransaksiFulDariDatabase['idVoucher'],
                    'email_user' => $dataTransaksiFulDariDatabase['email_cus']
                ])->delete();
            }

            //tambah poin
            $emailCus = $dataTransaksiFulDariDatabase['email_cus'];
            $pembeli = $this->pembeliModel->getPembeli($emailCus);
            if ($pembeli) {
                $waktuCurr = strtotime("+7 Hours");
                $waktuCurrYmd = date("Y-m-d", $waktuCurr);
                $poin = json_decode($pembeli['poin'], true);
                if ($dataTransaksiFulDariDatabase['cashback'] > 0) {
                    $voucherSelected = $this->voucherModel->getVoucher($dataTransaksiFulDariDatabase['idVoucher']);
                    $cashback = (int)$dataTransaksiFulDariDatabase['cashback'];

                    $durasiPoin = $voucherSelected['durasi_poin'] ?: '+1 year';
                    $kadaluarsa = date("Y-m-d", strtotime($durasiPoin, strtotime($waktuCurrYmd)));
                    $dataPoinNew = [
                        'kadaluarsa' => $kadaluarsa,
                        'nominal' => $cashback,
                        'active' => true
                    ];
                    array_push($poin, $dataPoinNew);
                    $this->pointHistoryModel->insert([
                        'id' => $waktuCurr,
                        'label' => $voucherSelected['nama'],
                        'nominal' => $cashback,
                        'keterangan' => 'Cashback voucher ' . strtolower($voucherSelected['nama']),
                        'tanggal' => $waktuCurrYmd,
                        'email_user' => $emailCus
                    ]);
                }
                //kalo pakai poin
                if ($dataTransaksiFulDariDatabase['pakai_poin'] > 0) {
                    //add point history
                    $this->pointHistoryModel->insert([
                        'id' => $waktuCurr,
                        'label' => 'Pembelian',
                        'nominal' => ((int)$dataTransaksiFulDariDatabase['pakai_poin']) * -1,
                        'keterangan' => 'Pembelian dengan id pemesanan ' . $id_midtrans,
                        'tanggal' => $waktuCurrYmd,
                        'email_user' => $emailCus
                    ]);
                    //update poin pembeli
                    $poinArrIndexTerpakai = [];
                    foreach ($poin as $ind_p => $p) {
                        if (!$p['active']) {
                            array_push($poinArrIndexTerpakai, $ind_p);
                        }
                    }
                    foreach ($poinArrIndexTerpakai as $p) {
                        unset($poin[$p]);
                    }
                }
                $poinBaru = array_values($poin);
                $this->pembeliModel->where(['email_user' => $emailCus])->set(['poin' => json_encode($poinBaru)])->update();
                //tambah tier
                $tier = json_decode($pembeli['tier'], true);
                $data = $tier['data'];
                $kadaluarsa = date("Y-m-d", strtotime("+1 year", strtotime($waktuCurrYmd)));
                array_push($data, [
                    'kadaluarsa' => $kadaluarsa,
                    'nominal' => (int)$dataMid_curr['gross_amount'],
                    'id_pesanan' => $id_midtrans
                ]);
                $dataBaru = [];
                $jumlah = 0;
                foreach ($data as $d) {
                    $waktuCurr = strtotime("+7 Hours");
                    $waktuCurrYmd = strtotime(date("Y-m-d", $waktuCurr));
                    if (date("m-d", $waktuCurr) == '01-01') {
                        if ($waktuCurrYmd <= strtotime($d['kadaluarsa'])) {
                            $jumlah += (int)$d['nominal'];
                            array_push($dataBaru, $d);
                        }
                    } else {
                        $jumlah += (int)$d['nominal'];
                        array_push($dataBaru, $d);
                    }
                }
                if ($jumlah < 10000000) {
                    $label = 'bronze';
                } else if ($jumlah < 50000000) {
                    $label = 'silver';
                } else if ($jumlah < 100000000) {
                    $label = 'gold';
                } else if ($jumlah >= 100000000) {
                    $label = 'platinum';
                }
                $tier['label'] = $label;
                $tier['data'] = $dataBaru;
                $this->pembeliModel->where(['email_user' => $emailCus])->set(['tier' => json_encode($tier)])->update();
            }
        }
        //reset jumlah produk
        if ($status == 'Kadaluarsa' || $status == 'Ditolak' || $status == 'Gagal' || $status == "Dibatalkan") {
            $dataTransaksiFulDariDatabase_items = json_decode($dataTransaksiFulDariDatabase['items'], true);
            foreach ($dataTransaksiFulDariDatabase_items as $item) {
                //bentuk item
                //     {
                //         "id":"B20240214223820",
                //         "name":"Rak Serbaguna - RSD 80 (Putih)",
                //         "value":517000,
                //         "quantity":1
                //     }

                $barangCurr = $this->barangModel->where('nama', rtrim(explode("(", $item['name'])[0]))->first();
                $varianSelected = rtrim(explode("(", $item['name'])[1], ")");
                if (count(json_decode($barangCurr['varian'], true)) > count(explode(",", $barangCurr['stok']))) {
                    $this->barangModel->where('nama', rtrim(explode("(", $item['name'])[0]))->set([
                        'stok' => (int)$barangCurr['stok'] + $item['quantity']
                    ])->update();
                } else {
                    $stokTerbaru = explode(",", $barangCurr['stok']);
                    $stokSelected = $stokTerbaru[array_search($varianSelected, json_decode($barangCurr['varian'], true))];
                    $stokTerbaru[array_search($varianSelected, json_decode($barangCurr['varian'], true))] = (int)$stokSelected + $item['quantity'];
                    $this->barangModel->where('nama', rtrim(explode("(", $item['name'])[0]))->set([
                        'stok' => implode(",", $stokTerbaru)
                    ])->update();
                }
            }

            //aktifkan kemabli voucher claimednya
            if ($dataTransaksiFulDariDatabase['idVoucher'] != 0) {
                $this->voucherClaimedModel->where([
                    'id_voucher' => $dataTransaksiFulDariDatabase['idVoucher'],
                    'email_user' => $dataTransaksiFulDariDatabase['email_cus']
                ])->set(['active' => true])->update();
            }

            //aktifkan kembali poinnya
            if ($dataTransaksiFulDariDatabase['pakai_poin'] > 0) {
                $pembeliCur = $this->pembeliModel->where(['email_user' => $dataTransaksiFulDariDatabase['email_cus']])->first();
                $poinCur = json_decode($pembeliCur['poin'], true);
                $poinCounter = 0;
                $poinCurFinal = $dataTransaksiFulDariDatabase['pakai_poin'];
                foreach ($poinCur as $ind_p => $p) {
                    if (!$p['active']) {
                        $poinCur[$ind_p]['active'] = true;
                        if ((int)$p['nominal'] == 0) {
                            $sisa = $poinCurFinal - $poinCounter;
                            $poinCur[$ind_p]['nominal'] = $sisa;
                        }
                    } else {
                        if ($poinCurFinal > $poinCounter) {
                            $sisa = $poinCurFinal - $poinCounter;
                            $poinCur[$ind_p]['nominal'] = (int)$p['nominal'] + $sisa;
                        }
                        break;
                    }
                    $poinCounter += (int)$p['nominal'];
                }
                $this->pembeliModel->where(['email_user' => $dataTransaksiFulDariDatabase['email_cus']])->set(['poin' => json_encode($poinCur)])->update();
            }
        }

        if ($status === 'Proses') session()->setFlashdata('msg', 'Pembayaran dikonfirmasi. Tinjau rincian pesanan, lalu teruskan ke MyLuna. Resi diisi setelah proses pusat.');
        $this->broadcastOrderUpdate($id_midtrans);
        return redirect()->to('/listcustomer')->withCookies();
    }
    public function pdf($id_mid)
    {
        $transaksi = $this->pemesananModel->getPemesanan($id_mid);
        $arr = [
            'id' => $transaksi['id'],
            'nama_cus' => $transaksi['nama_pen'],
            'email_cus' => $transaksi['email_cus'],
            'hp_cus' => $transaksi['hp_pen'],
            'nama_pen' => $transaksi['nama_pen'],
            'hp_pen' => $transaksi['hp_pen'],
            'alamat_pen' => $transaksi['alamat_pen'],
            'resi' => $transaksi['resi'],
            'id_midtrans' => $transaksi['id_midtrans'],
            'items' => json_decode($transaksi['items'], true),
            'status' => $transaksi['status'],
            'kurir' => $transaksi['kurir'],
            'data_mid' => json_decode($transaksi['data_mid'], true),
        ];
        $data = [
            'title' => 'Print Preview',
            'transaksi' => $arr,
            'transaksiJson' => json_encode($arr),
        ];
        return view('pages/pdf', $data);
    }
    public function orderDone($id_midtrans)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        try {
            $order = $this->pemesananModel->getPemesanan($id_midtrans);
            if (!$order || !PaymentSafety::isExplicitProductionOrder($order)) throw new \DomainException('Pesanan lama atau sandbox hanya tersedia sebagai riwayat.');
            $result = (new \App\Services\Shipping\OrderShippingManager())->update((string)$id_midtrans, [], true);
            $synced = $this->syncShippingToLunaSistem($result['order'], $result['shipment']);
            $this->broadcastOrderUpdate($id_midtrans);
            return redirect()->to('/listcustomer')->withCookies()->with('msg', $synced ? 'Pesanan selesai dan pengiriman tersinkron.' : 'Pesanan selesai. Sinkronisasi pengiriman ke MyLuna belum berhasil atau belum diaktifkan.');
        } catch (\DomainException $e) {
            return redirect()->to('/listcustomer')->withCookies()->with('msg', $e->getMessage());
        } catch (\Throwable $e) {
            log_message('error', 'Order completion failed: ' . get_class($e));
            return redirect()->to('/listcustomer')->withCookies()->with('msg', 'Status pesanan belum tersimpan. Silakan coba lagi.');
        }
    }
    public function editResi()
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        try {
            $body = $this->request->getJSON(true);
            if (!is_array($body)) throw new \DomainException('Data pengiriman tidak valid.');
            $id = trim((string)($body['idMid'] ?? ''));
            $order = $this->pemesananModel->getPemesanan($id);
            if (!$id || !$order || !PaymentSafety::isExplicitProductionOrder($order)) throw new \DomainException('Pesanan lama atau sandbox hanya tersedia sebagai riwayat.');
            if (($body['retry_sync'] ?? false) === true) {
                if (!in_array($order['status'], ['Proses', 'Dikirim', 'Selesai'], true)) throw new \DomainException('Pesanan belum masuk tahap pengiriman.');
                $shipment = \Config\Database::connect()->tableExists('order_shipments') ? $this->orderShipmentModel->getByOrderId($id) : null;
                $result = ['order' => $order, 'shipment' => $shipment, 'changed' => false];
            } else {
                $result = (new \App\Services\Shipping\OrderShippingManager())->update($id, $body);
            }
            $saved = $result['order'];
            $preparing = $saved['status'] === 'Proses';
            $savedMid = json_decode((string)($saved['data_mid'] ?? ''), true) ?: [];
            $processedByTcp = ($savedMid['_app_luna_fulfillment']['stage'] ?? '') === 'processed';
            $synced = (!$preparing || $processedByTcp) && $this->syncShippingToLunaSistem($saved, $result['shipment']);
            $shippingStatus = (string)($result['shipment']['shipping_status'] ?? ($saved['status'] === 'Dikirim' ? 'Dalam Pengiriman' : ($saved['status'] === 'Selesai' ? 'Terkirim' : 'Disiapkan')));
            $shippingStatusChanged = $result['changed']
                && (string)($result['previous_shipping_status'] ?? '') !== $shippingStatus;
            if ($shippingStatusChanged && $shippingStatus === 'Dalam Pengiriman') {
                try {
                    $this->kirimPesanEmail($saved['email_cus'], 'Lunarea Store - Pembaruan pengiriman pesanan',
                        '<p>Pesanan <b>' . esc($id) . '</b></p><p>Pengiriman: ' . esc($saved['kurir']) . '</p>'
                        . ($saved['resi'] !== '' ? '<p>Nomor resi: ' . esc($saved['resi']) . '</p>' : '<p>Pengiriman ditangani tim Lunarea tanpa resi eksternal.</p>')
                        . '<p>Status: ' . esc($result['shipment']['shipping_status'] ?? $saved['status']) . '</p>');
                } catch (\Throwable $e) { log_message('error', 'Shipping email failed: ' . get_class($e)); }
            }
            $this->broadcastOrderUpdate($id);
            return $this->response->setJSON([
                'success' => true, 'status' => $saved['status'], 'resi' => $saved['resi'], 'luna_synced' => $synced,
                'message' => $preparing ? ('Resi tersimpan. Pesanan belum ditandai dikirim. Pilih Dalam Pengiriman saat barang benar-benar dikirim.' . ($processedByTcp && !$synced ? ' Sinkronisasi resi ke MyLuna tertunda; coba sinkron ulang.' : '')) : ($synced ? 'Pengiriman tersimpan dan tersinkron.' : 'Pengiriman tersimpan. Sinkronisasi ke MyLuna belum berhasil atau belum diaktifkan; simpan ulang untuk mencoba lagi.'),
                'csrf_hash' => csrf_hash(),
            ]);
        } catch (\DomainException $e) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $e->getMessage(), 'csrf_hash' => csrf_hash()]);
        } catch (\Throwable $e) {
            log_message('error', 'Admin shipping update failed: ' . get_class($e));
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Pengiriman belum tersimpan. Muat ulang lalu coba lagi.', 'csrf_hash' => csrf_hash()]);
        }
    }

    protected function guardOrderAdminRequest()
    {
        if (strtolower($this->request->getMethod()) !== 'post' || !session('isLogin') || (string)session('role') !== '1') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Akses admin diperlukan.']);
        }
        // Every caller is reached through an explicit POST route with CSRF filter.
        return null;
    }

    private function syncShippingToLunaSistem(array $order, ?array $shipment): bool
    {
        if ($this->isSandboxOrder($order)) return false;
        if (!filter_var(env('LUNA_SYSTEM_WEB_ORDER_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) return false;
        $url = (string)env('LUNA_SYSTEM_WEB_ORDER_URL', '');
        $token = (string)env('LUNA_SYSTEM_WEB_ORDER_TOKEN', '');
        if (!$url || !$token) return false;
        try {
            $response = \Config\Services::curlrequest()->post($url, [
                'headers' => ['X-Luna-Webhook-Token' => $token, 'Accept' => 'application/json'],
                'json' => [
                    'event_type' => 'shipping_update', 'order_id' => (string)$order['id_midtrans'],
                    'status' => (string)$order['status'], 'courier' => (string)($shipment['courier_name'] ?? $order['kurir']),
                    'service_name' => (string)($shipment['service_name'] ?? $shipment['service_code'] ?? ''),
                    'shipping_revision' => $shipment['updated_at'] ?? null,
                    'tracking_number' => (string)$order['resi'],
                    'shipping_status' => (string)($shipment['shipping_status'] ?? ($order['status'] === 'Selesai' ? 'Terkirim' : ($order['status'] === 'Proses' ? 'Disiapkan' : 'Dalam Pengiriman'))),
                    'shipping_method_code' => (string)($shipment['shipping_method_code'] ?? 'legacy'),
                    'shipping_cost' => $shipment ? (int)$shipment['shipping_cost'] : null,
                    'shipping_pricing' => $this->shippingPricingForLuna($shipment),
                ],
                'timeout' => 8, 'connect_timeout' => 3, 'http_errors' => false,
            ]);
            $body = json_decode((string)$response->getBody(), true);
            $pricing = $this->shippingPricingForLuna($shipment);
            $ok = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && !empty($body['success']) && !empty($body['data']['shipping_updated'])
                && (($pricing['subsidy_amount'] ?? 0) === 0 || !empty($body['data']['shipping_pricing_recorded']));
            if (!$ok) log_message('warning', 'MyLuna shipping sync not acknowledged for order {order}; HTTP {code}', ['order' => $order['id_midtrans'], 'code' => $response->getStatusCode()]);
            return $ok;
        } catch (\Throwable $e) {
            log_message('error', 'MyLuna shipping sync failed: ' . get_class($e));
            return false;
        }
    }
    private function shippingPricingForLuna(?array $shipment): ?array
    {
        $pricing = json_decode((string)($shipment['shipping_pricing'] ?? ''), true);
        if (!is_array($pricing)) return null;
        return array_intersect_key($pricing, array_flip(['original_cost', 'subsidy_amount', 'payable_cost', 'currency']));
    }

    public function listProduct($page = 1)
    {
        $page = max(1, (int)$page);
        $totalProduk = $this->barangModel->countBarangAdmin();
        $page = min($page, max(1, (int)ceil($totalProduk / 20)));
        $produk = $this->barangModel->getBarangPageAdminSearch($page);
        $data = [
            'title' => 'List Produk',
            'produk' => $produk,
            'page' => $page,
            'totalProduk' => $totalProduk,
            'cari' => false
        ];
        return view('pages/listProduct', $data);
    }

    private function categoryImageOptions()
    {
        return [
            'all' => 'Semua Kategori',
            'lemari-dewasa' => 'Lemari Dewasa',
            'lemari-anak' => 'Lemari Anak',
            'meja-rias' => 'Meja Rias',
            'meja-belajar' => 'Meja Belajar',
            'meja-tv' => 'Meja TV',
            'meja-tulis' => 'Meja Tulis',
            'meja-komputer' => 'Meja Komputer',
            'rak-serbaguna' => 'Rak Serbaguna',
            'rak-sepatu' => 'Rak Sepatu',
            'rak-besi' => 'Rak Besi',
            'kursi' => 'Kursi',
        ];
    }

    public function categoryImagesAdmin()
    {
        return view('pages/categoryImagesAdmin', [
            'title' => 'Gambar Kategori',
            'categories' => $this->categoryImageOptions(),
            'images' => $this->konstantaModel->getCategoryImages(),
            'msg' => session()->getFlashdata('msg'),
        ]);
    }

    public function flashSaleAdmin()
    {
        $settings = $this->konstantaModel->getFlashSaleSettings();
        $previewProducts = [];
        if (!empty($settings['enabled'])) {
            $previewProducts = $this->barangModel->getBarangFlashSale(
                (int)$settings['limit'],
                (array)$settings['product_ids'],
                $settings['mode'] === 'manual',
                (array)($settings['product_discounts'] ?? []),
                (array)($settings['product_minimum_prices'] ?? [])
            );
        }

        return view('pages/flashSaleAdmin', [
            'title' => 'Flash Sale',
            'settings' => $settings,
            'products' => $this->barangModel->getBarangFlashSaleCandidates(250),
            'previewProducts' => $previewProducts,
            'msg' => session()->getFlashdata('msg'),
        ]);
    }

    public function actionFlashSaleAdmin()
    {
        $postedRaw = $this->request->getPost('product_ids') ?? [];
        $postedProductIds = is_array($postedRaw)
            ? array_values(array_unique(array_filter(array_map(static function ($id) {
                return is_scalar($id) ? trim((string)$id) : '';
            }, $postedRaw), static fn($id) => $id !== '')))
            : [];
        $orderedProductIds = trim((string)($this->request->getPost('selected_product_ids_order') ?? ''));
        if ($orderedProductIds !== '') {
            $ordered = array_filter(array_map('trim', explode(',', $orderedProductIds)), static fn($id) => $id !== '');
            $checkedLookup = array_flip(array_map('strval', (array)$postedProductIds));
            $postedProductIds = array_values(array_filter($ordered, static fn($id) => isset($checkedLookup[(string)$id])));
        }

        $mode = $this->request->getPost('mode') === 'manual' ? 'manual' : 'auto';
        $enabled = $this->request->getPost('enabled') !== null;
        if ($enabled && $mode === 'manual' && !$postedProductIds) {
            return redirect()->to('/flashsaleadmin')->with('msg', 'Pilih minimal satu produk sebelum mengaktifkan mode manual. Pengaturan sebelumnya tetap digunakan.');
        }

        // Only accept products currently eligible and actually present in the admin selector.
        $eligibleIds = array_fill_keys(array_map('strval', array_column($this->barangModel->getBarangFlashSaleCandidates(250), 'id')), true);
        $invalidSelectionCount = count(array_filter($postedProductIds, static fn($id) => !isset($eligibleIds[(string)$id])));
        $postedProductIds = array_values(array_filter($postedProductIds, static fn($id) => isset($eligibleIds[(string)$id])));
        if ($enabled && $mode === 'manual' && !$postedProductIds) {
            return redirect()->to('/flashsaleadmin')->with('msg', 'Produk yang dipilih sudah tidak aktif atau tidak tersedia. Pilih ulang produk yang tersedia; pengaturan sebelumnya tetap digunakan.');
        }

        $settings = [
            'enabled' => $this->request->getPost('enabled'),
            'mode' => $this->request->getPost('mode'),
            'title' => $this->request->getPost('title'),
            'subtitle' => $this->request->getPost('subtitle'),
            'kicker' => $this->request->getPost('kicker'),
            'end_time' => $this->request->getPost('end_time'),
            'limit' => $this->request->getPost('limit'),
            'product_ids' => $postedProductIds,
            'product_discounts' => (array)($this->request->getPost('product_discounts') ?? []),
            'product_minimum_prices' => (array)($this->request->getPost('product_minimum_prices') ?? []),
        ];

        $saved = $this->konstantaModel->saveFlashSaleSettings($settings);
        $msg = 'Pengaturan Flash Sale berhasil disimpan.';
        if ($saved['mode'] === 'manual' && empty($saved['product_ids'])) {
            $msg .= ' Mode manual aktif, tapi belum ada produk dipilih sehingga section Flash Sale akan kosong.';
        } elseif ($saved['mode'] === 'manual') {
            $msg .= ' Mode manual aktif dengan ' . count($saved['product_ids']) . ' produk pilihan.';
        }
        if ($invalidSelectionCount > 0) $msg .= ' ' . $invalidSelectionCount . ' pilihan yang tidak lagi memenuhi syarat telah dilepas.';
        $msg .= ' Teks aktif: "' . $saved['kicker'] . ' / ' . $saved['title'] . '".';
        session()->setFlashdata('msg', $msg);

        return redirect()->to('/flashsaleadmin');
    }

    public function actionCategoryImagesAdmin()
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $created = []; $db = null;
        try {
            $images = $this->konstantaModel->getCategoryImages(); $uploads = []; $total = 0;
            foreach ($this->categoryImageOptions() as $key=>$label) {
                $bytes = \App\Services\CatalogImageUpload::read($this->request->getFile('category_'.$key), $label, 2097152);
                if ($bytes === null) continue;
                $total += strlen($bytes);
                if ($total > \App\Services\CatalogImageUpload::MAX_BATCH_BYTES) throw new \DomainException('Total gambar baru maksimal 12 MB. Simpan bertahap.');
                $uploads[$key] = $bytes;
            }
            if (!$uploads) return redirect()->to('/categoryimagesadmin')->with('msg', 'Belum ada gambar baru yang dipilih.');
            $dir = WRITEPATH.'uploads/category-images';
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('Category directory unavailable');
            foreach ($uploads as $key=>$bytes) {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                $filename = $key.'-'.bin2hex(random_bytes(12)).($mime === 'image/avif' ? '.avif' : '.webp');
                $path = $dir.DIRECTORY_SEPARATOR.$filename;
                $created[] = $path;
                if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) throw new \RuntimeException('Category image write failed');
                $images[$key] = '/category-image/'.$filename;
            }
            $db = \Config\Database::connect(); $db->transBegin();
            $this->konstantaModel->saveCategoryImages($images);
            if (!$db->transStatus()) throw new \RuntimeException('Category image settings failed');
            $db->transCommit();
            return redirect()->to('/categoryimagesadmin')->with('msg', count($uploads).' gambar kategori berhasil disimpan.');
        } catch (\Throwable $error) {
            if ($db) $db->transRollback();
            // Only new generated paths from this request are cleaned; saved images remain intact.
            foreach ($created as $path) if (is_file($path)) @unlink($path);
            $message = $error instanceof \DomainException
                ? $error->getMessage()
                : \App\Services\AdminFeedback::failure('Penyimpanan gambar kategori', $error, 'Gambar kategori belum tersimpan. Coba pilih ulang gambar lalu simpan kembali.');
            return redirect()->to('/categoryimagesadmin')->with('msg', $message.' Belum ada perubahan disimpan. Pilih ulang file.');
        }
    }

    public function categoryImageFile($fileName)
    {
        $fileName = basename((string)$fileName);
        if (!preg_match('/^[a-z0-9-]+\.(png|webp|avif|jpg|jpeg)$/i', $fileName)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $path = WRITEPATH . 'uploads/category-images/' . $fileName;
        if (!is_file($path)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mimeTypes = [
            'png' => 'image/png',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ];

        return $this->response
            ->setHeader('Cache-Control', 'public, max-age=31536000, immutable')
            ->setContentType($mimeTypes[$extension] ?? 'application/octet-stream')
            ->setBody(file_get_contents($path));
    }
    public function listProductTable()
    {
        // This endpoint is an explicit full-catalog export; the paginated admin list does not use it.
        $produk = $this->barangModel->getBarangAdminExport();
        $data = [
            'title' => 'List Produk Tabel',
            'produk' => $produk
        ];
        return view('pages/listProductTable', $data);
    }
    public function actionFindProductAdmin()
    {
        $cari = $this->request->getVar('cari');
        if ($cari)
            return redirect()->to('/findproductadmin/' . str_replace(" ", "-", $cari));
        else
            return redirect()->to('/listproduct');
    }
    public function findProductAdmin($cari, $pag = 1)
    {
        $pag = max(1, (int)$pag);
        $totalProduk = $this->barangModel->countBarangAdmin((string)$cari);
        $pag = min($pag, max(1, (int)ceil($totalProduk / 20)));
        $produk = $this->barangModel->getBarangPageAdminSearch($pag, (string)$cari);
        $data = [
            'title' => 'List Produk',
            'produk' => $produk,
            'page' => $pag,
            'totalProduk' => $totalProduk,
            'cari' => $cari
        ];
        // dd($data);
        return view('pages/listProduct', $data);
    }
    public function addProduct()
    {
        session()->setFlashdata('msg', 'Tambah produk sekarang wajib lewat Luna Sistem. Admin website hanya untuk mengelola foto produk.');
        return redirect()->to('/listproduct');
    }
    public function actionAddProduct()
    {
        session()->setFlashdata('msg', 'Tambah produk sekarang wajib lewat Luna Sistem. Admin website hanya untuk mengelola foto produk.');
        return redirect()->to('/listproduct');

        $d = strtotime("+7 Hours");
        $tanggal = "B" . date("YmdHis", $d);
        $varian = explode(",", $this->request->getVar('varian'));
        $hasilVarian = count(explode(",", $this->request->getVar('varian'))) + (int)$this->request->getVar('jml_varian') - 1;
        $gambarnya = [];
        $insertGambarBarang = [
            'id' => $tanggal
        ];
        for ($i = 1; $i <= $hasilVarian; $i++) {
            array_push($gambarnya, file_get_contents($this->request->getFile("gambar" . $i)));
            $insertGambarBarang["gambar" . $i] = file_get_contents($this->request->getFile("gambar" . $i));
        }
        // dd([
        //     'varian' => $varian,
        //     'hasilVarian' => $hasilVarian,
        //     'gambar1' => file_get_contents($this->request->getFile("gambar1")),
        //     'gambarnya' => $gambarnya
        // ]);
        $path = str_replace("- ", "", $this->request->getVar('nama'));
        $path = str_replace(".", "", $path);
        $path = str_replace("& ", "", $path);
        $path = str_replace("+ ", "", $path);
        $path = str_replace("| ", "", $path);
        $path = str_replace("[", "", $path);
        $path = str_replace("]", "", $path);
        $path = str_replace(" ", "-", $path);
        $path = strtolower($path);
        $this->barangModel->insert([
            'id'            => $tanggal,
            'nama'          => $this->request->getVar('nama'),
            'path'          => $path,
            'pencarian'     => $this->request->getVar('pencarian'),
            'gambar'        => $gambarnya[0],
            'harga'         => $this->request->getVar('harga'),
            'berat'         => $this->request->getVar('berat'),
            'stok'          => $this->request->getVar('stok'),
            'dimensi'       => $this->request->getVar('dimensi'),
            'deskripsi'     => $this->request->getVar('deskripsi'),
            'kategori'      => $this->request->getVar('kategori'),
            'subkategori'   => $this->request->getVar('subkategori'),
            'diskon'        => $this->request->getVar('diskon'),
            'varian'        => json_encode($varian),
            'jml_varian'    => $this->request->getVar('jml_varian'),
            'shopee'        => $this->request->getVar('shopee'),
            'tokped'        => $this->request->getVar('tokped'),
            'tiktok'        => $this->request->getVar('tiktok'),
            'youtube'       => $this->request->getVar('youtube'),
            'active'        => '1',
            'deskripsi_nonhtml'     => $this->request->getVar('deskripsi_nonhtml'),
        ]);
        $this->gambarBarangModel->insert($insertGambarBarang);

        session()->setFlashdata('msg', 'Produk berhasil ditambahkan');
        // return redirect()->to('/listproduct');
        return redirect()->to('/product/' . urlencode($this->request->getVar('nama')));
    }
    // public function gantiUkuranDisplay() {
    //     $image = \Config\Services::image();
    //     $image->resize()
    // }
    public function editProduct($id)
    {
        $produk = $this->barangModel->getBarangAdmin($id);
        if (!$produk) return redirect()->to('/listproduct')->with('msg', 'Produk tidak ditemukan.');
        $gambar = $this->gambarBarangModel->getGambar($id) ?: [];
        $varian = json_decode($produk['varian'] ?? '[]', true);
        if (!is_array($varian) || !$varian) $varian = ['Default'];
        if ($produk['pencarian'] == null || $produk['pencarian'] == '') {
            $diskon = '';
            $varianJadi = '';
            foreach ($varian as $va) {
                $varianJadi = $varianJadi . $produk['kategori'] . " " . $va . " " . str_replace("-", " ", $produk['subkategori']) . " " . $va . " ";
            }
            if ((int)$produk['diskon'] > 0) {
                $diskon = $produk['kategori'] . " promo " . str_replace("-", " ", $produk['subkategori']) . " promo " . $produk['kategori'] . " diskon " . str_replace("-", " ", $produk['subkategori']) . " diskon ";
            }

            $produk['pencarian'] = $produk['nama'] . " " . $produk['kategori'] . " elegan " . $produk['kategori'] . " simpel " . $produk['kategori'] . " minimalis " . $produk['kategori'] . " estetik " . $produk['kategori'] . " modern " . str_replace("-", " ", $produk['subkategori']) . " elegan " . str_replace("-", " ", $produk['subkategori']) . " simpel " . str_replace("-", " ", $produk['subkategori']) . " minimalis " . str_replace("-", " ", $produk['subkategori']) . " estetik " . str_replace("-", " ", $produk['subkategori']) . " modern " . $varianJadi . $diskon;
        }
        $data = [
            'title'     => 'Edit Produk',
            'produk'    => $produk,
            'gambar'    => $gambar,
            'varian'    => implode(',', $varian),
            'variantImageMap' => $this->konstantaModel->getProductVariantImageMap($id),
            'tinymce'   => env('TINYMCE_KEY', 'DefaultValue')
        ];
        return view('pages/editProduct', $data);
    }

    public function actionEditProduct($id)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $produk = $this->barangModel->where('id', $id)->first();
        if (!$produk) return redirect()->to('/listproduct')->with('msg', 'Produk tidak ditemukan.');
        try {
            $existing = $this->gambarBarangModel->getGambar($id) ?: [];
            $copyLegacyCover = empty($existing['gambar1']) && !empty($produk['gambar']);
            if (empty($existing['gambar1']) && !empty($produk['gambar'])) $existing['gambar1'] = $produk['gambar'];
            $images = ['id'=>$id]; $product = ['id'=>$id]; $batchBytes = 0;
            // Validate every upload before any discount, mapping or image is written.
            for ($i = 1; $i <= 50; $i++) {
                $bytes = \App\Services\CatalogImageUpload::read($this->request->getFile('gambar'.$i), 'Foto '.$i);
                if ($bytes === null) continue;
                $batchBytes += strlen($bytes);
                if ($batchBytes > \App\Services\CatalogImageUpload::MAX_BATCH_BYTES) throw new \DomainException('Total foto baru maksimal 12 MB per penyimpanan. Simpan dalam beberapa tahap.');
                $images['gambar'.$i] = $bytes;
                $existing['gambar'.$i] = $bytes;
                if ($i === 1) $product['gambar'] = $bytes;
            }
            $discount = $this->request->getPost('diskon') ?? ($produk['diskon'] ?? 0);
            if (!is_numeric($discount) || !is_finite((float)$discount) || (float)$discount < 0 || (float)$discount > 100) throw new \DomainException('Diskon harus antara 0 dan 100 persen.');
            $product['diskon'] = (float)$discount;
            $price = $this->request->getPost('harga');
            if ($price !== null) {
                $price = trim((string)$price);
                if (!preg_match('/^[0-9]{1,18}$/D', $price) || (int)$price < 1) throw new \DomainException('Harga website harus berupa angka rupiah lebih dari 0.');
                $product['harga'] = $price;
            }
            foreach (['deskripsi', 'deskripsi_nonhtml', 'pencarian'] as $field) {
                $value = $this->request->getPost($field);
                if ($value === null) continue;
                $value = trim((string)$value);
                if ($field === 'deskripsi') $value = \App\Services\ProductDescriptionSanitizer::sanitize($value);
                $limit = $field === 'pencarian' ? 10000 : 100000;
                if (mb_strlen($value, 'UTF-8') > $limit) throw new \DomainException('Konten '.$field.' terlalu panjang.');
                $product[$field] = $value;
            }
            foreach (['shopee', 'tokped', 'tiktok', 'youtube'] as $field) {
                $value = $this->request->getPost($field);
                if ($value === null) continue;
                $value = trim((string)$value);
                if ($value !== '' && (!filter_var($value, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                    throw new \DomainException('Link '.$field.' harus berupa URL HTTPS atau HTTP yang valid.');
                }
                if (strlen($value) > 255) throw new \DomainException('Link '.$field.' terlalu panjang.');
                $product[$field] = $value;
            }
            $variants = json_decode($produk['varian'] ?? '[]', true);
            if (!is_array($variants) || !$variants) $variants = ['Default'];
            $map = [];
            $hasImages = count(array_filter($existing, static fn($v, $k) => preg_match('/^gambar[1-9][0-9]?$/D', (string)$k) && !empty($v), ARRAY_FILTER_USE_BOTH)) > 0;
            foreach ($variants as $name) {
                $raw = $this->request->getPost('variant_image_'.md5($name));
                if ($raw === null) $raw = (string)$this->defaultProductVariantImageIndex($produk, $name);
                if (!is_scalar($raw) || !ctype_digit((string)$raw) || (int)$raw > 49 || ($hasImages && empty($existing['gambar'.((int)$raw + 1)]))) throw new \DomainException('Pilih foto yang tersedia untuk varian '.$name.'.');
                $map[$name] = (int)$raw;
            }
            if (count($images) > 1 && $copyLegacyCover && !isset($images['gambar1'])) $images['gambar1'] = $produk['gambar'];
            $this->saveProductMedia((string)$id, $product, $images, $map);
            return redirect()->to('/editproduct/'.rawurlencode((string)$id))->with('msg', 'Perubahan konten website, foto, dan promo berhasil disimpan. Data master serta stok tetap mengikuti Luna Sistem.');
        } catch (\DomainException $error) {
            return redirect()->to('/editproduct/'.rawurlencode((string)$id))->with('msg', $error->getMessage().' Perubahan belum disimpan.');
        } catch (\Throwable $error) {
            $message = \App\Services\AdminFeedback::failure('Penyimpanan foto dan konten produk', $error, 'Perubahan foto atau informasi produk belum tersimpan. Periksa pilihan foto, lalu coba simpan kembali.');
            return redirect()->to('/editproduct/'.rawurlencode((string)$id))->with('msg', $message);
        }
    }

    protected function saveProductMedia(string $id, array $product, array $images, array $map): void
    {
        $db = \Config\Database::connect();
        $db->transBegin();
        try {
            if ($this->barangModel->save($product) === false) throw new \RuntimeException('Product media update failed');
            if (count($images) > 1) {
                $saved = $this->gambarBarangModel->getGambar($id)
                    ? $this->gambarBarangModel->save($images) : $this->gambarBarangModel->insert($images);
                if ($saved === false) throw new \RuntimeException('Gallery update failed');
            }
            $this->konstantaModel->saveProductVariantImageMap($id, $map);
            if (!$db->transStatus()) throw new \RuntimeException('Product media transaction failed');
            $db->transCommit();
        } catch (\Throwable $error) { $db->transRollback(); throw $error; }
    }
    public function delProduct($id)
    {
        session()->setFlashdata('msg', 'Hapus produk wajib lewat Luna Sistem agar stok, harga, dan order tetap satu jalur.');
        return redirect()->to('/listproduct');
    }
    public function activeProduct($id)
    {
        session()->setFlashdata('msg', 'Aktif/nonaktif produk wajib lewat Luna Sistem agar website tetap sinkron.');
        return redirect()->to('/listproduct');
    }
    public function invoiceAdmin($id = false)
    {
        if ($id) {
            $invoice = $this->invoiceModel->getInvoice($id);
            $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
            $invoice['tanggalInv'] = date('dmY', strtotime($invoice['tanggal']));
            $invoice['tanggal'] = explode('-', $invoice['tanggal'])[2] . ' ' . $bulan[(int)explode('-', $invoice['tanggal'])[1] - 1] . ' ' . explode('-', $invoice['tanggal'])[0];
            $invoice['items'] = json_decode($invoice['items'], true);
            $data = [
                'title' => 'Invoice ' . $invoice['id'],
                'invoice' => $invoice,
            ];
            return view('pages/invoiceAdmin', $data);
        } else {
            $seluruhinvoice = $this->invoiceModel->getInvoice($id);
            $bulan = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
            foreach ($seluruhinvoice as $ind_inv => $invoice) {
                $seluruhinvoice[$ind_inv]['tanggal'] = explode('-', $invoice['tanggal'])[2] . ' ' . $bulan[(int)explode('-', $invoice['tanggal'])[1] - 1] . ' ' . explode('-', $invoice['tanggal'])[0];
                $seluruhinvoice[$ind_inv]['items'] = json_decode($invoice['items'], true);
            }
            $data = [
                'title' => 'List Invoice',
                'seluruhInvoice' => $seluruhinvoice
            ];
            return view('pages/listInvoiceAdmin', $data);
        }
    }
    public function addInvoiceAdmin()
    {
        $data = [
            'title' => 'Add Invoice',
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/addInvoice', $data);
    }
    public function activeAddInvoiceAdmin()
    {
        if (!$this->validate([
            'tanggal' => ['rules' => 'required'],
            'id' => ['rules' => 'required'],
            'nama' => ['rules' => 'required'],
            'alamat' => ['rules' => 'required'],
            'produk-1-nama' => ['rules' => 'required'],
            'produk-1-kuantitas' => ['rules' => 'required'],
            'produk-1-harga' => ['rules' => 'required'],
        ])) {
            $message = \App\Services\AdminFeedback::firstMissingField(\Config\Services::validation()->getErrors(), [
                'tanggal' => 'Tanggal Invoice', 'id' => 'Nomor Invoice', 'nama' => 'Nama Pelanggan',
                'alamat' => 'Alamat', 'produk-1-nama' => 'Nama Produk',
                'produk-1-kuantitas' => 'Jumlah Produk', 'produk-1-harga' => 'Harga Produk',
            ]) ?? 'Periksa kembali data Invoice sebelum menyimpan.';
            session()->setFlashdata('msg', $message);
            return redirect()->to('/addinvoiceadmin')->withInput();
        }

        $tanggal = $this->request->getVar('tanggal');
        $id = $this->request->getVar('id');
        $nama = $this->request->getVar('nama');
        $alamat = $this->request->getVar('alamat');
        $hitungProduk = $this->request->getVar('hitungProduk');
        $items = [];
        for ($i = 1; $i <= $hitungProduk; $i++) {
            array_push($items, [
                'nama' => $this->request->getVar('produk-' . $i . '-nama'),
                'kuantitas' => $this->request->getVar('produk-' . $i . '-kuantitas'),
                'harga' => $this->request->getVar('produk-' . $i . '-harga'),
            ]);
        }
        $field = [
            'tanggal' => $tanggal,
            'id' => $id,
            'nama' => $nama,
            'alamat' => $alamat,
            'items' => json_encode($items),
        ];
        $this->invoiceModel->insert($field);
        session()->setFlashdata('msg', 'Invoice ' . $id . ' telah dibuat');
        return redirect()->to('/invoiceadmin');
    }
    public function listRedeem()
    {
        $redeem = $this->voucherRedeemModel->getVoucher();
        $voucher = $this->voucherModel->getVoucher();
        foreach ($redeem as $ind_r => $r) {
            $redeem[$ind_r]['email_user'] = json_decode($r['email_user'], true);
        }
        $data = [
            'title' => 'List Voucher',
            'redeem' => $redeem,
            'voucher' => $voucher,
            'msg' => session()->getFlashdata('msg'),
        ];
        return view('pages/listRedeem', $data);
    }
    public function addRedeem()
    {
        $voucher = trim((string)$this->request->getPost('voucher'));
        $code = strtoupper(trim((string)$this->request->getPost('code')));
        if (!$this->voucherModel->find($voucher) || $code === '' || strlen($code) > 80 || $this->voucherRedeemModel->where('code', $code)->countAllResults() > 0) {
            return redirect()->to('/listredeem')->with('msg', 'Pilih voucher yang tersedia dan masukkan kode unik maksimal 80 karakter.');
        }
        $this->voucherRedeemModel->insert([
            'id_voucher' => $voucher,
            'code' => $code,
            'email_user' => json_encode([])
        ]);
        return redirect()->to('/listredeem');
    }

    public function editRedeem($id)
    {
        $id = (int)$id;
        $row = $this->voucherRedeemModel->find($id);
        $voucher = trim((string)$this->request->getPost('voucher'));
        $code = strtoupper(trim((string)$this->request->getPost('code')));
        if (!$row || !$this->voucherModel->find($voucher) || $code === '' || strlen($code) > 80
            || $this->voucherRedeemModel->where('code', $code)->where('id !=', $id)->countAllResults() > 0) {
            return redirect()->to('/listredeem')->with('msg', 'Perubahan kode tidak valid atau kode sudah digunakan.');
        }
        $used = json_decode((string)($row['email_user'] ?? '[]'), true);
        if (!is_array($used) || $used !== []) return redirect()->to('/listredeem')->with('msg', 'Kode yang sudah pernah diklaim atau memiliki catatan tidak valid tidak dapat diubah.');
        $this->voucherRedeemModel->update($id, ['id_voucher' => $voucher, 'code' => $code]);
        return redirect()->to('/listredeem')->with('msg', 'Kode redeem berhasil diperbarui.');
    }

    public function deleteRedeem($id)
    {
        $id = (int)$id;
        $row = $this->voucherRedeemModel->find($id);
        if (!$row) return redirect()->to('/listredeem')->with('msg', 'Kode redeem tidak ditemukan.');
        $used = json_decode((string)($row['email_user'] ?? '[]'), true);
        if (!is_array($used) || $used !== []) return redirect()->to('/listredeem')->with('msg', 'Kode yang sudah pernah diklaim atau memiliki catatan tidak valid tidak dapat dihapus.');
        $this->voucherRedeemModel->delete($id);
        return redirect()->to('/listredeem')->with('msg', 'Kode redeem berhasil dihapus.');
    }
    public function listBanner()
    {
        $banner = $this->bannerModel->orderBy('urutan', 'asc')->orderBy('id', 'asc')->findAll();
        $data = [
            'title' => 'List Banner',
            'banner' => $banner,
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/listBanner', $data);
    }

    private function resolveTrafficDateRange(int $range): array
    {
        $timezone = new \DateTimeZone('Asia/Jakarta');
        $today = new \DateTimeImmutable('today', $timezone);
        $defaultTo = $today->format('Y-m-d');
        $defaultFrom = $today->modify('-' . (max(1, $range) - 1) . ' days')->format('Y-m-d');
        $fromValue = $this->request->getGet('from');
        $toValue = $this->request->getGet('to');
        $fromInput = is_string($fromValue) ? trim($fromValue) : '';
        $toInput = is_string($toValue) ? trim($toValue) : '';
        if ($fromInput === '' && $toInput === '') return [$defaultFrom, $defaultTo, ''];

        $parseDate = static function (string $value) use ($timezone): ?\DateTimeImmutable {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
            $issues = \DateTimeImmutable::getLastErrors();
            return $parsed && ($issues === false || ($issues['warning_count'] === 0 && $issues['error_count'] === 0))
                && $parsed->format('Y-m-d') === $value ? $parsed : null;
        };
        $fromDate = $parseDate($fromInput);
        $toDate = $parseDate($toInput);
        $error = '';
        if (!$fromDate || !$toDate) $error = 'Pilih tanggal awal dan akhir yang valid.';
        elseif ($fromDate > $toDate) $error = 'Tanggal awal tidak boleh melewati tanggal akhir.';
        elseif ($toDate > $today) $error = 'Tanggal akhir tidak boleh melewati hari ini.';
        elseif ($fromDate->diff($toDate)->days > 365) $error = 'Rentang tanggal maksimal 366 hari.';

        return $error === ''
            ? [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d'), '']
            : [$defaultFrom, $defaultTo, $error];
    }

    public function trafficAdmin($range = 30)
    {
        $allowedRanges = [7, 30, 90];
        $range = in_array((int)$range, $allowedRanges, true) ? (int)$range : 30;
        [$fromDate, $toDate, $error] = $this->resolveTrafficDateRange($range);

        try {
            $summary = $this->trackingModel->getTrafficSummaryForRange($fromDate, $toDate);
            $dailyTraffic = $this->trackingModel->getDailyTrafficForRange($fromDate, $toDate);
            $summary['today'] = 0;
            foreach ($dailyTraffic as $day) {
                if (($day['tanggal'] ?? '') === $toDate) $summary['today'] = (int) ($day['pageviews'] ?? 0);
            }
            $topPages = $this->trackingModel->getTopPagesForRange($fromDate, $toDate, 10);
            $recentVisits = $this->trackingModel->getRecentVisitsForRange($fromDate, $toDate, 50);
        } catch (\Throwable $e) {
            log_message('error', 'Traffic admin failed: {message}', ['message' => $e->getMessage()]);
            $summary = [
                'pageviews' => 0,
                'visitors' => 0,
                'avg_duration' => 0,
                'today' => 0,
            ];
            $dailyTraffic = [];
            $topPages = [];
            $recentVisits = [];
            $error = \App\Services\AdminFeedback::failure('Pembacaan laporan kunjungan', $e, 'Laporan kunjungan belum dapat ditampilkan. Coba muat ulang halaman.');
        }

        $range = (new \DateTimeImmutable($fromDate))->diff(new \DateTimeImmutable($toDate))->days + 1;

        $data = [
            'title' => 'Traffic Pengunjung',
            'range' => $range,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'summary' => $summary,
            'dailyTraffic' => $dailyTraffic,
            'topPages' => $topPages,
            'recentVisits' => $recentVisits,
            'error' => $error,
        ];

        return view('pages/trafficAdmin', $data);
    }

    public function trafficAdminExport()
    {
        [$fromDate, $toDate, $error] = $this->resolveTrafficDateRange(30);
        if ($error !== '') return $this->response->setStatusCode(400)->setBody($error);

        try {
            $summary = $this->trackingModel->getTrafficSummaryForRange($fromDate, $toDate);
            $daily = $this->trackingModel->getDailyTrafficForRange($fromDate, $toDate);
            $topPages = $this->trackingModel->getTopPagesForRange($fromDate, $toDate, 100);
            $recent = $this->trackingModel->getRecentVisitsForRange($fromDate, $toDate, 10000);
            $days = (new \DateTimeImmutable($fromDate))->diff(new \DateTimeImmutable($toDate))->days + 1;

            $dailyRows = [
                ['LUNAREA — TRAFFIC HARIAN'],
                ['Periode ' . date('d/m/Y', strtotime($fromDate)) . ' sampai ' . date('d/m/Y', strtotime($toDate)) . ' WIB · ' . $days . ' hari'],
                [],
                ['Tanggal', 'Pageviews', 'Pengunjung unik', 'Rata-rata durasi (detik)'],
            ];
            foreach ($daily as $day) $dailyRows[] = [date('d/m/Y', strtotime($day['tanggal'])), (int)$day['pageviews'], (int)$day['visitors'], round((float)$day['avg_duration'], 1)];

            $summaryRows = [
                ['LUNAREA — RINGKASAN TRAFFIC'],
                ['Periode ' . date('d/m/Y', strtotime($fromDate)) . ' sampai ' . date('d/m/Y', strtotime($toDate)) . ' WIB'],
                [], ['Metrik', 'Nilai'],
                ['Total pageviews', (int)$summary['pageviews']],
                ['Pengunjung unik', (int)$summary['visitors']],
                ['Rata-rata durasi (detik)', round((float)$summary['avg_duration'], 1)],
                ['Lama periode (hari)', $days],
                [], ['Tanggal', 'Pageviews', 'Pengunjung unik', 'Rata-rata durasi (detik)'],
            ];
            foreach ($daily as $day) $summaryRows[] = [date('d/m/Y', strtotime($day['tanggal'])), (int)$day['pageviews'], (int)$day['visitors'], round((float)$day['avg_duration'], 1)];

            $pageRows = [['LUNAREA — HALAMAN TERPOPULER'], ['Periode ' . date('d/m/Y', strtotime($fromDate)) . ' sampai ' . date('d/m/Y', strtotime($toDate)) . ' WIB'], [], ['Path', 'Pageviews', 'Pengunjung unik', 'Rata-rata durasi (detik)']];
            foreach ($topPages as $page) $pageRows[] = [(string)$page['path'], (int)$page['pageviews'], (int)$page['visitors'], round((float)$page['avg_duration'], 1)];

            $visitRows = [['LUNAREA — DETAIL KUNJUNGAN'], ['Periode ' . date('d/m/Y', strtotime($fromDate)) . ' sampai ' . date('d/m/Y', strtotime($toDate)) . ' WIB · Maksimal 10.000 baris'], [], ['Waktu (WIB)', 'Alamat IP', 'Path', 'Durasi (detik)']];
            foreach ($recent as $visit) $visitRows[] = [date('d/m/Y H:i:s', strtotime($visit['waktu'])), (string)$visit['ip'], (string)$visit['path'], round((float)$visit['durasi'], 1)];

            $file = (new TrafficExcelExporter())->generate([
                ['title' => 'Ringkasan', 'rows' => $summaryRows, 'widths' => [34, 20, 22, 26], 'headerRows' => [4, 10], 'numericColumns' => [2, 3, 4], 'filterHeaderRow' => 10],
                ['title' => 'Harian', 'rows' => $dailyRows, 'widths' => [20, 18, 24, 28], 'headerRows' => [4], 'numericColumns' => [2, 3, 4], 'filterHeaderRow' => 4],
                ['title' => 'Top Halaman', 'rows' => $pageRows, 'widths' => [64, 18, 22, 27], 'headerRows' => [4], 'numericColumns' => [2, 3, 4], 'filterHeaderRow' => 4],
                ['title' => 'Kunjungan', 'rows' => $visitRows, 'widths' => [24, 22, 64, 20], 'headerRows' => [4], 'numericColumns' => [4], 'filterHeaderRow' => 4],
            ]);
        } catch (\Throwable $e) {
            $message = \App\Services\AdminFeedback::failure('Pembuatan file laporan kunjungan', $e, 'File laporan belum dapat dibuat. Coba kembali beberapa saat lagi.');
            return $this->response->setStatusCode(500)->setBody(esc($message));
        }

        $filename = 'lunarea-traffic-' . $fromDate . '-sampai-' . $toDate . '.xlsx';
        return $this->response->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setBody($file);
    }

    public function shippingAdmin()
    {
        if (!session('isLogin') || (string)session('role') !== '1') return redirect()->to('/login');
        $internal = $this->shippingMethodModel->getByCode('internal_delivery');
        $rajaongkir = $this->shippingMethodModel->getByCode('rajaongkir_domestic');
        $coverages = [];

        if ($internal) {
            $coverages = $this->shippingInternalCoverageModel
                ->where('shipping_method_id', $internal['id'])
                ->orderBy('is_active', 'DESC')
                ->orderBy('id', 'DESC')
                ->findAll();

            foreach ($coverages as &$coverage) {
                $coverage['provinsi_label'] = $this->provinsiModel->where('id', $coverage['provinsi_id'])->first()['label'] ?? '-';
                $coverage['kabupaten_label'] = $this->kabupatenModel->where('id', $coverage['kabupaten_id'])->first()['label'] ?? '-';
                $coverage['kecamatan_label'] = $this->kecamatanModel->where('id', $coverage['kecamatan_id'])->first()['label'] ?? '-';
            }
            unset($coverage);
        }

        return view('pages/shippingAdmin', [
            'title' => 'Pengiriman',
            'msg' => session()->getFlashdata('msg'),
            'internal' => $internal,
            'rajaongkir' => $rajaongkir,
            'rajaSettings' => json_decode((string)($rajaongkir['settings'] ?? '{}'), true) ?: [],
            'subsidyStorageReady' => \App\Services\Shipping\ShippingSubsidyPolicy::storageReady(\Config\Database::connect()),
            'coverages' => $coverages,
            'provinsi' => $this->provinsiModel->findAll(),
        ]);
    }

    public function actionShippingAdmin()
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $action = (string)$this->request->getVar('action');

        if ($action === 'settings') {
            $internal = $this->shippingMethodModel->getByCode('internal_delivery');
            $rajaongkir = $this->shippingMethodModel->getByCode('rajaongkir_domestic');

            if ($internal) {
                $this->shippingMethodModel->update($internal['id'], [
                    'is_active' => $this->request->getVar('internal_active') ? 1 : 0,
                ]);
            }

            if ($rajaongkir) {
                $couriers = array_values(array_filter(array_map('trim', explode(',', (string)$this->request->getVar('rajaongkir_couriers')))));
                $originId = trim((string)$this->request->getVar('rajaongkir_origin_id'));
                if ($originId !== '' && strlen(preg_replace('/\D+/', '', $originId)) < 4) {
                    $originId = '';
                }

                \App\Services\Shipping\ShippingMethodSettingsStore::merge((int)$rajaongkir['id'], [
                        'origin_id' => $originId,
                        'origin_label' => trim((string)$this->request->getVar('rajaongkir_origin_label')),
                        'origin_provinsi' => trim((string)$this->request->getVar('rajaongkir_origin_provinsi')) ?: 'Jawa Tengah',
                        'origin_kecamatan' => trim((string)$this->request->getVar('rajaongkir_origin_kecamatan')),
                        'origin_kelurahan' => trim((string)$this->request->getVar('rajaongkir_origin_kelurahan')),
                        'origin_postal_code' => trim((string)$this->request->getVar('rajaongkir_origin_postal_code')),
                        'couriers' => $couriers ?: ['jne', 'jnt', 'sicepat', 'tiki', 'pos', 'sentral'],
                        'quote_only' => true,
                ], $this->request->getVar('rajaongkir_active') ? 1 : 0);
            }

            session()->setFlashdata('msg', 'Pengaturan pengiriman berhasil disimpan.');
            return redirect()->to('/shippingadmin')->withCookies();
        }

        if ($action === 'add_coverage') {
            $internal = $this->shippingMethodModel->getByCode('internal_delivery');
            if (!$internal) {
                session()->setFlashdata('msg', 'Metode Jasa Kirim Toko belum tersedia.');
                return redirect()->to('/shippingadmin')->withCookies();
            }

            $provinsiId = (int)$this->request->getVar('provinsi_id');
            $kabupatenId = (int)$this->request->getVar('kabupaten_id');
            $kecamatanId = (int)$this->request->getVar('kecamatan_id');

            if ($provinsiId <= 0 || $kabupatenId <= 0 || $kecamatanId <= 0) {
                session()->setFlashdata('msg', 'Pilih provinsi, kota, dan kecamatan terlebih dahulu.');
                return redirect()->to('/shippingadmin')->withCookies();
            }

            $existing = $this->shippingInternalCoverageModel
                ->where('shipping_method_id', $internal['id'])
                ->where('kecamatan_id', $kecamatanId)
                ->first();

            if ($existing) {
                $this->shippingInternalCoverageModel->update($existing['id'], [
                    'provinsi_id' => $provinsiId,
                    'kabupaten_id' => $kabupatenId,
                    'is_active' => 1,
                    'updated_by' => (int)(session()->get('id') ?? 0) ?: null,
                ]);
            } else {
                $this->shippingInternalCoverageModel->insert([
                    'shipping_method_id' => $internal['id'],
                    'provinsi_id' => $provinsiId,
                    'kabupaten_id' => $kabupatenId,
                    'kecamatan_id' => $kecamatanId,
                    'is_active' => 1,
                    'created_by' => (int)(session()->get('id') ?? 0) ?: null,
                ]);
            }

            session()->setFlashdata('msg', 'Coverage Jasa Kirim Toko berhasil disimpan.');
            return redirect()->to('/shippingadmin')->withCookies();
        }

        session()->setFlashdata('msg', 'Aksi pengiriman tidak dikenal.');
        return redirect()->to('/shippingadmin')->withCookies();
    }

    public function deactivateShippingCoverage($id)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $this->shippingInternalCoverageModel->deactivateCoverage((int)$id, (int)(session()->get('id') ?? 0) ?: null);
        session()->setFlashdata('msg', 'Coverage berhasil dinonaktifkan.');
        return redirect()->to('/shippingadmin')->withCookies();
    }

    public function settingWarna()
    {
        $data = [
            'title' => 'Setting Warna',
            'theme' => $this->konstantaModel->getThemeWarna(),
            'topPromo' => $this->konstantaModel->getTopPromoTexts(),
            'msg' => session()->getFlashdata('msg'),
        ];

        return view('pages/settingWarna', $data);
    }

    public function actionSettingWarna()
    {
        $colors = [
            'primary' => $this->request->getVar('primary'),
            'primaryHover' => $this->request->getVar('primaryHover'),
            'soft' => $this->request->getVar('soft'),
            'soft1' => $this->request->getVar('soft1'),
            'soft2' => $this->request->getVar('soft2'),
            'accent' => $this->request->getVar('accent'),
            'background' => $this->request->getVar('background'),
            'sidebar' => $this->request->getVar('sidebar'),
        ];

        $this->konstantaModel->saveThemeWarna($colors);
        $this->konstantaModel->saveTopPromoTexts([
            'desktop' => $this->request->getVar('topPromoDesktop'),
            'mobile' => $this->request->getVar('topPromoMobile'),
        ]);
        session()->setFlashdata('msg', 'Setting tampilan berhasil disimpan dan sudah aktif untuk semua pengunjung.');

        return redirect()->to('/settingwarna');
    }

    public function addBanner()
    {
        $data = [
            'title' => 'Tambah Banner',
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/addBanner', $data);
    }
    public function actionAddBanner()
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        try {
            if (!trim((string)$this->request->getPost('judul'))) throw new \DomainException('Judul banner wajib diisi.');
            $bytes = \App\Services\CatalogImageUpload::read($this->request->getFile('gambar'), 'Banner', 4194304, true);
            $saved = $this->bannerModel->insert([
                'judul'=>$this->request->getPost('judul'),
                'alt'=>$this->request->getPost('alt') ?: $this->request->getPost('judul'),
                'link'=>$this->normalizeBannerLink($this->request->getPost('link')),
                'gambar'=>$bytes, 'urutan'=>(int)$this->request->getPost('urutan'),
                'active'=>$this->request->getPost('active') ? 1 : 0,
                'visibility'=>BannerModel::normalizeVisibility($this->request->getPost('visibility')),
            ]);
            if ($saved === false) throw new \RuntimeException('Banner insert failed');
            return redirect()->to('/listbanner')->with('msg', 'Banner berhasil ditambahkan.');
        } catch (\Throwable $error) {
            $message = $error instanceof \DomainException
                ? $error->getMessage()
                : \App\Services\AdminFeedback::failure('Penyimpanan banner', $error, 'Banner belum tersimpan. Periksa judul dan gambar, lalu coba lagi.');
            return redirect()->to('/addbanner')->withInput()->with('msg', $message);
        }
    }
    public function editBanner($id)
    {
        $banner = $this->bannerModel->where(['id' => $id])->first();
        if (!$banner) {
            session()->setFlashdata('msg', 'Banner tidak ditemukan');
            return redirect()->to('/listbanner');
        }
        $data = [
            'title' => 'Edit Banner',
            'banner' => $banner,
            'msg' => session()->getFlashdata('msg')
        ];
        return view('pages/editBanner', $data);
    }
    public function actionEditBanner($id)
    {
        if ($denied = $this->guardOrderAdminRequest()) return $denied;
        $banner = $this->bannerModel->where(['id'=>$id])->first();
        if (!$banner) return redirect()->to('/listbanner')->with('msg', 'Banner tidak ditemukan.');
        try {
            if (!trim((string)$this->request->getPost('judul'))) throw new \DomainException('Judul banner wajib diisi.');
            $bytes = \App\Services\CatalogImageUpload::read($this->request->getFile('gambar'), 'Banner');
            $update = [
                'judul'=>$this->request->getPost('judul'), 'alt'=>$this->request->getPost('alt') ?: $this->request->getPost('judul'),
                'link'=>$this->normalizeBannerLink($this->request->getPost('link')), 'urutan'=>(int)$this->request->getPost('urutan'),
                'active'=>$this->request->getPost('active') ? 1 : 0,
                'visibility'=>BannerModel::normalizeVisibility($this->request->getPost('visibility')),
            ];
            if ($bytes !== null) $update['gambar'] = $bytes;
            if ($this->bannerModel->where(['id'=>$id])->set($update)->update() === false) throw new \RuntimeException('Banner update failed');
            return redirect()->to('/listbanner')->with('msg', 'Banner berhasil diperbarui.');
        } catch (\Throwable $error) {
            if (!($error instanceof \DomainException)) log_message('error', 'Admin banner update failed: {type}', ['type'=>get_class($error)]);
            return redirect()->to('/editbanner/'.rawurlencode((string)$id))->with('msg', $error instanceof \DomainException ? $error->getMessage() : 'Penyimpanan banner gagal. Periksa log server.');
        }
    }
    public function activeBanner($id)
    {
        $banner = $this->bannerModel->where(['id' => $id])->first();
        if (!$banner) {
            session()->setFlashdata('msg', 'Banner tidak ditemukan');
            return redirect()->to('/listbanner');
        }
        $this->bannerModel->where(['id' => $id])->set(['active' => $banner['active'] ? 0 : 1])->update();
        return redirect()->to('/listbanner');
    }
    public function deleteBanner($id)
    {
        $this->bannerModel->where(['id' => $id])->delete();
        session()->setFlashdata('msg', 'Banner berhasil dihapus');
        return redirect()->to('/listbanner');
    }
    private function normalizeBannerLink($link)
    {
        $link = trim((string)$link);
        if ($link === '') return null;
        if (strpos($link, '/') === 0) return $link;
        if (filter_var($link, FILTER_VALIDATE_URL)) {
            $scheme = parse_url($link, PHP_URL_SCHEME);
            if (in_array($scheme, ['http', 'https'])) return $link;
            return null;
        }
        return '/' . ltrim($link, '/');
    }
    public function listVoucher()
    {
        $voucher = $this->voucherModel->findAll();
        $voucherEmailCampaigns = [];
        $marketingDb = db_connect();
        if ($marketingDb->tableExists('customer_voucher_email_campaigns') && $marketingDb->tableExists('customer_voucher_email_recipients')) {
            $campaignRows = $marketingDb->table('customer_voucher_email_campaigns c')
                ->select("c.voucher_id,c.status,COUNT(r.id) AS total,SUM(r.status='sent') AS sent,SUM(r.status IN ('pending','processing')) AS pending,SUM(r.status='failed') AS failed", false)
                ->join('customer_voucher_email_recipients r', 'r.campaign_id = c.id', 'left')
                ->groupBy('c.voucher_id,c.status')->get()->getResultArray();
            foreach ($campaignRows as $campaignRow) $voucherEmailCampaigns[(string)$campaignRow['voucher_id']] = $campaignRow;
        }
        foreach ($voucher as $ind_v => $v) {
            $voucher[$ind_v]['code'] = json_decode($v['code'], true);
            $voucher[$ind_v]['poster'] = '';
            $voucher[$ind_v]['poster_email'] = '';
            $voucher[$ind_v]['isi_email'] = '';
            $voucher[$ind_v]['syarat_ketentuan'] = '';
            if ($v['jadwal']) {
                $jadwal1  = date('d M Y', strtotime(explode('@', $v['jadwal'])[0]));
                $jadwal2  = date('d M Y', strtotime(explode('@', $v['jadwal'])[1]));
                $voucher[$ind_v]['jadwal'] = $jadwal1 . ' - ' . $jadwal2;
            }
        }

        $data = [
            'title' => 'List Voucher',
            'voucher' => $voucher,
            'voucherJson' => json_encode($voucher),
            'voucherEmailCampaigns' => $voucherEmailCampaigns,
            'msg' => session()->getFlashdata('msg'),
        ];
        return view('pages/listVoucher', $data);
    }
    public function activeVoucher($id)
    {
        $curActive = $this->voucherModel->where(['id' => $id])->first()['active'];
        $this->voucherModel->where(['id' => $id])->set(['active' => !$curActive])->update();
        return redirect()->to('/listvoucher');
    }
    public function addVoucher()
    {
        $tinymce_key = env('TINYMCE_KEY', 'DefaultValue');
        $data = [
            'title' => 'Add Voucher',
            'msg' => session()->getFlashdata('msg'),
            'tinyMCE' => $tinymce_key
        ];
        return view('pages/addVoucher', $data);
    }
    public function actionAddVoucher()
    {
        if (!$this->validate([
            'nama' => ['rules' => 'required'],
            'nominal' => ['rules' => 'required'],
            'keterangan' => ['rules' => 'required'],
        ])) {
            $message = \App\Services\AdminFeedback::firstMissingField(\Config\Services::validation()->getErrors(), [
                'nama' => 'Nama Voucher', 'nominal' => 'Nilai Voucher', 'keterangan' => 'Keterangan Voucher',
            ]) ?? 'Periksa kembali Nama Voucher, Nilai Voucher, dan Keterangan Voucher.';
            session()->setFlashdata('msg', $message);
            return redirect()->to('/addvoucher')->withInput();
        }

        $nama = $this->request->getVar('nama');
        $nominal = $this->request->getVar('nominal');
        $satuan = $this->request->getVar('satuan');
        $jenis = $this->request->getVar('jenis');
        $durasiVoucher = $this->request->getVar('durasi');
        $durasiPoin = $this->request->getVar('durasi-poin');
        $keterangan = $this->request->getVar('keterangan');
        $email = explode('&', (string) $this->request->getVar('email'));
        $setRedeemCode = $this->request->getVar('set-redeem');
        $allUserVoucher = $this->request->getVar('set-all-user-voucher');
        $autoClaimed = $this->request->getVar('auto-claimed');
        $kuota = $this->request->getVar('kuota');
        $poster = $this->request->getFile('poster')->isValid() ? file_get_contents($this->request->getFile('poster')) : null;
        $posterEmail = $this->request->getFile('poster-email')->isValid() ? file_get_contents($this->request->getFile('poster-email')) : null;
        $isiEmail = $this->request->getVar('isi-email');
        $broadcast = $this->request->getVar('broadcast');
        $jadwal1 = $this->request->getVar('jadwal1');
        $jadwal2 = $this->request->getVar('jadwal2');
        $syaratKetentuan = $this->request->getVar('syarat-ketentuan') ? $this->request->getVar('syarat-ketentuan') : null;
        $maxPotongan = $this->request->getVar('max_potongan') ? (int)$this->request->getVar('max_potongan') : null;
        $tidakGabungVoucherBaru = $this->request->getVar('tidak_gabung_voucher_baru') ? true : false;

        if ($jadwal1) {
            if (!$jadwal2) {
                session()->setFlashdata('msg', 'Jadwal akhir belum dipilih. Pilih tanggal berakhirnya voucher.');
                return redirect()->to('/addvoucher')->withInput();
            }
        }
        if ($jadwal2) {
            if (!$jadwal1) {
                session()->setFlashdata('msg', 'Jadwal awal belum dipilih. Pilih tanggal mulai berlakunya voucher.');
                return redirect()->to('/addvoucher')->withInput();
            }
        }
        if (strtotime($jadwal1) > strtotime($jadwal2)) {
            session()->setFlashdata('msg', 'Tanggal akhir harus sama dengan atau lebih akhir dari tanggal mulai.');
            return redirect()->to('/addvoucher')->withInput();
        }

        if ($broadcast) {
            if (!$posterEmail || !$isiEmail) {
                session()->setFlashdata('msg', 'Kampanye email memerlukan Gambar Email dan Isi Email. Lengkapi keduanya atau matikan pilihan kirim email.');
                return redirect()->to('/addvoucher')->withInput();
            }
        }

        if (!$this->request->getVar('email') && !$allUserVoucher) {
            session()->setFlashdata('msg', 'Pilih penerima voucher atau aktifkan pilihan untuk semua pelanggan.');
            return redirect()->to('/addvoucher')->withInput();
        }

        $code = [];
        if ($allUserVoucher) {
            $getAllPembeli = $this->pembeliModel->findAll();
            foreach ($getAllPembeli as $p) {
                $databarunya = ['email_user' => $p['email_user']];
                if ($setRedeemCode) $databarunya['code'] = $this->generateRandomCode();
                array_push($code, $databarunya);
            }
        } else {
            foreach ($email as $e) {
                $databarunya = ['email_user' => $e];
                if ($setRedeemCode) $databarunya['code'] = $this->generateRandomCode();
                array_push($code, $databarunya);
            }
        }

        $arrlines = explode("\n", $isiEmail);
        $isi_email_fix = '';
        foreach ($arrlines as $line) {
            if (strpos($line, '&nbsp;') !== false) {
                $isi_email_fix .= '
                    <tr>
                        <td>
                            <span style="display: block; height: 20px"></span>
                        </td>
                    </tr>
                ';
            } else if (strpos($line, '</div>') !== false) {
                $dom = new DOMDocument();
                libxml_use_internal_errors(true); // Hindari warning dari HTML tidak valid
                $dom->loadHTML($line);
                libxml_clear_errors();

                $anchor = $dom->getElementsByTagName('a')->item(0);
                if ($anchor) {
                    $href = $anchor->getAttribute('href');
                    $innerHTML = '';
                    foreach ($anchor->childNodes as $child) {
                        $innerHTML .= $dom->saveHTML($child);
                    }
                    $isi_email_fix .= '
                        <tr>
                            <td>
                                <div style="padding-top: 10px">
                                    <a
                                        href="' . htmlspecialchars($href) . '"
                                        style="
                                            text-decoration: none;
                                            color: white;
                                            background-color: {{THEME_PRIMARY}};
                                            padding-left: 20px;
                                            padding-right: 20px;
                                            padding-top: 10px;
                                            padding-bottom: 10px;
                                            border-radius: 7px;
                                            line-height: 40px;
                                            font-weight: 700;
                                        "
                                    >' . $innerHTML . '</a>
                                </div>
                            </td>
                        </tr>
                    ';
                } else {
                    $isi_email_fix .= '
                            <tr>
                                <td>
                                    <span style="display: block; height: 20px"></span>
                                </td>
                            </tr>
                        ';
                }
            } else if (strpos($line, '</h1>') !== false) {
                $text = $this->applyThemeWarnaToEmailHtml(str_replace(['<h1>', '</h1>'], '', $line));
                $isi_email_fix .= '
                    <tr>
                        <td>
                            <span
                                style="
                                    font-weight: 700;
                                    display: block;
                                    font-size: 20px;
                                "
                            >' . $text . '</span>
                        </td>
                    </tr>
                ';
            } else if (strpos($line, '</p>') !== false) {
                $text = $this->applyThemeWarnaToEmailHtml(str_replace(['<p>', '</p>'], '', $line));

                $isi_email_fix .= '
                    <tr>
                        <td>
                            <span>' . $text . '</span>
                        </td>
                    </tr>
                ';
            }
        }
        $isi_email_fix = $this->applyThemeWarnaToEmailHtml($isi_email_fix);

        $insertData = [
            'nama' => $nama,
            'nominal' => $nominal,
            'satuan' => $satuan,
            'jenis' => $jenis,
            'durasi' => $durasiVoucher == 'null' ? null : $durasiVoucher,
            'durasi_poin' => $durasiPoin == 'null' ? null : $durasiPoin,
            'keterangan' => $keterangan,
            'code' => json_encode($code),
            'all_user' => $allUserVoucher ? true : false,
            'active' => $jadwal1 ? ($jadwal1 == date('Y-m-d', strtotime('+7 Hours')) ? true : false) : true,
            'auto_claimed' => $autoClaimed ? true : false,
            'kuota' => $kuota,
            'poster' => $poster,
            'poster_email' => $posterEmail,
            'isi_email' => $isi_email_fix,
            'isi_email_input' => $isiEmail,
            'jadwal' => $jadwal1 ? ($jadwal1 . "@" . $jadwal2) : null,
            'syarat_ketentuan' => $syaratKetentuan,
            'max_potongan' => $maxPotongan,
            'tidak_gabung_voucher_baru' => $tidakGabungVoucherBaru
        ];
        // dd($insertData);
        $this->voucherModel->insert($insertData);
        session()->setFlashdata('msg', 'Voucher berhasil dibuat');
        return redirect()->to('/listvoucher');
    }
    public function editVoucher($id_voucher)
    {
        $voucher = $this->voucherModel->where(['id' => $id_voucher])->first();
        $voucher['code'] = json_decode($voucher['code'], true);
        $tinymce_key = env('TINYMCE_KEY', 'DefaultValue');

        $data = [
            'title' => 'Edit Voucher',
            'msg' => session()->getFlashdata('msg'),
            'voucher' => $voucher,
            'tinyMCE' => $tinymce_key
        ];
        return view('pages/editVoucher', $data);
    }
    public function actionEditVoucher($id_voucher)
    {
        if (!$this->validate([
            'nama' => ['rules' => 'required'],
            'nominal' => ['rules' => 'required'],
            'keterangan' => ['rules' => 'required'],
        ])) {
            $message = \App\Services\AdminFeedback::firstMissingField(\Config\Services::validation()->getErrors(), [
                'nama' => 'Nama Voucher', 'nominal' => 'Nilai Voucher', 'keterangan' => 'Keterangan Voucher',
            ]) ?? 'Periksa kembali Nama Voucher, Nilai Voucher, dan Keterangan Voucher.';
            session()->setFlashdata('msg', $message);
            return redirect()->to('/editvoucher/' . rawurlencode((string) $id_voucher))->withInput();
        }

        $nama = $this->request->getVar('nama');
        $nominal = $this->request->getVar('nominal');
        $satuan = $this->request->getVar('satuan');
        $jenis = $this->request->getVar('jenis');
        $durasiVoucher = $this->request->getVar('durasi');
        $durasiPoin = $this->request->getVar('durasi-poin');
        $keterangan = $this->request->getVar('keterangan');
        $email = explode('&', (string) $this->request->getVar('email'));
        $setRedeemCode = $this->request->getVar('set-redeem');
        $allUserVoucher = $this->request->getVar('set-all-user-voucher');
        $autoClaimed = $this->request->getVar('auto-claimed');
        $kuota = $this->request->getVar('kuota');
        $poster = $this->request->getFile('poster')->isValid() ? file_get_contents($this->request->getFile('poster')) : null;
        $posterEmail = $this->request->getFile('poster-email')->isValid() ? file_get_contents($this->request->getFile('poster-email')) : null;
        $isiEmail = $this->request->getVar('isi-email');
        $broadcast = $this->request->getVar('broadcast');
        $jadwal1 = $this->request->getVar('jadwal1');
        $jadwal2 = $this->request->getVar('jadwal2');
        $syaratKetentuan = $this->request->getVar('syarat-ketentuan') ? $this->request->getVar('syarat-ketentuan') : null;
        $maxPotongan = $this->request->getVar('max_potongan') ? (int)$this->request->getVar('max_potongan') : null;
        $tidakGabungVoucherBaru = $this->request->getVar('tidak_gabung_voucher_baru') ? true : false;

        if ($jadwal1) {
            if (!$jadwal2) {
                session()->setFlashdata('msg', 'Jadwal akhir belum dipilih. Pilih tanggal berakhirnya voucher.');
                return redirect()->to('/editvoucher/' . rawurlencode((string) $id_voucher))->withInput();
            }
        }
        if ($jadwal2) {
            if (!$jadwal1) {
                session()->setFlashdata('msg', 'Jadwal awal belum dipilih. Pilih tanggal mulai berlakunya voucher.');
                return redirect()->to('/editvoucher/' . rawurlencode((string) $id_voucher))->withInput();
            }
        }
        if (strtotime($jadwal1) > strtotime($jadwal2)) {
            session()->setFlashdata('msg', 'Tanggal akhir harus sama dengan atau lebih akhir dari tanggal mulai.');
            return redirect()->to('/editvoucher/' . rawurlencode((string) $id_voucher))->withInput();
        }

        if (!$this->request->getVar('email') && !$allUserVoucher) {
            session()->setFlashdata('msg', 'Pilih penerima voucher atau aktifkan pilihan untuk semua pelanggan.');
            return redirect()->to('/editvoucher/' . rawurlencode((string) $id_voucher))->withInput();
        }

        $code = [];
        if ($allUserVoucher) {
            $getAllPembeli = $this->pembeliModel->findAll();
            foreach ($getAllPembeli as $p) {
                $databarunya = ['email_user' => $p['email_user']];
                if ($setRedeemCode) $databarunya['code'] = $this->generateRandomCode();
                array_push($code, $databarunya);
            }
        } else {
            foreach ($email as $e) {
                $databarunya = ['email_user' => $e];
                if ($setRedeemCode) $databarunya['code'] = $this->generateRandomCode();
                array_push($code, $databarunya);
            }
        }

        $insertData = [
            'nama' => $nama,
            'nominal' => $nominal,
            'satuan' => $satuan,
            'jenis' => $jenis,
            'durasi' => $durasiVoucher == 'null' ? null : $durasiVoucher,
            'durasi_poin' => $durasiPoin == 'null' ? null : $durasiPoin,
            'keterangan' => $keterangan,
            'code' => json_encode($code),
            'all_user' => $allUserVoucher ? true : false,
            'active' => $jadwal1 ? ($jadwal1 == date('Y-m-d', strtotime('+7 Hours')) ? true : false) : true,
            'auto_claimed' => $autoClaimed ? true : false,
            'kuota' => $kuota,
            'jadwal' => $jadwal1 ? ($jadwal1 . "@" . $jadwal2) : null,
            'syarat_ketentuan' => $syaratKetentuan,
            'max_potongan' => $maxPotongan,
            'tidak_gabung_voucher_baru' => $tidakGabungVoucherBaru
        ];

        if ($poster) $insertData['poster'] = $poster;

        if (!$broadcast) {
            $insertData['poster_email'] = null;
            $insertData['isi_email'] = '';
            $insertData['isi_email_input'] = '';
        } else {
            $arrlines = explode("\n", $isiEmail);
            $isi_email_fix = '';
            foreach ($arrlines as $line) {
                if (strpos($line, '&nbsp;') !== false) {
                    $isi_email_fix .= '
                    <tr>
                        <td>
                            <span style="display: block; height: 20px"></span>
                        </td>
                    </tr>
                ';
                } else if (strpos($line, '</div>') !== false) {
                    $dom = new DOMDocument();
                    libxml_use_internal_errors(true); // Hindari warning dari HTML tidak valid
                    $dom->loadHTML($line);
                    libxml_clear_errors();

                    $anchor = $dom->getElementsByTagName('a')->item(0);
                    if ($anchor) {
                        $href = $anchor->getAttribute('href');
                        $innerHTML = '';
                        foreach ($anchor->childNodes as $child) {
                            $innerHTML .= $dom->saveHTML($child);
                        }
                        $isi_email_fix .= '
                        <tr>
                            <td>
                                <div style="padding-top: 10px">
                                    <a
                                        href="' . htmlspecialchars($href) . '"
                                        style="
                                            text-decoration: none;
                                            color: white;
                                            background-color: {{THEME_PRIMARY}};
                                            padding-left: 20px;
                                            padding-right: 20px;
                                            padding-top: 10px;
                                            padding-bottom: 10px;
                                            border-radius: 7px;
                                            line-height: 40px;
                                            font-weight: 700;
                                        "
                                    >' . $innerHTML . '</a>
                                </div>
                            </td>
                        </tr>
                    ';
                    } else {
                        $isi_email_fix .= '
                            <tr>
                                <td>
                                    <span style="display: block; height: 20px"></span>
                                </td>
                            </tr>
                        ';
                    }
                } else if (strpos($line, '</h1>') !== false) {
                    $text = $this->applyThemeWarnaToEmailHtml(str_replace(['<h1>', '</h1>'], '', $line));
                    $isi_email_fix .= '
                    <tr>
                        <td>
                            <span
                                style="
                                    font-weight: 700;
                                    display: block;
                                    font-size: 20px;
                                "
                            >' . $text . '</span>
                        </td>
                    </tr>
                ';
                } else if (strpos($line, '</p>') !== false) {
                    $text = $this->applyThemeWarnaToEmailHtml(str_replace(['<p>', '</p>'], '', $line));

                    $isi_email_fix .= '
                    <tr>
                        <td>
                            <span>' . $text . '</span>
                        </td>
                    </tr>
                ';
                }
            }
            $isi_email_fix = $this->applyThemeWarnaToEmailHtml($isi_email_fix);
            if ($posterEmail) $insertData['poster_email'] = $posterEmail;
            $insertData['isi_email'] = $isi_email_fix;
            $insertData['isi_email_input'] = $isiEmail;
        }
        // dd($insertData);
        $this->voucherModel->where(['id' => $id_voucher])->set($insertData)->update();
        session()->setFlashdata('msg', 'Voucher ' . $nama . ' berhasil diupdate');
        return redirect()->to('/listvoucher');
    }
    public function deleteVoucher($id_voucher)
    {
        $this->voucherModel->where(['id' => $id_voucher])->delete();
        session()->setFlashdata('msg', 'Voucher berhasil dihapus');
        return redirect()->to('/listvoucher');
    }
    public function actionBroadcastVoucher($id_voucher)
    {
        try {
            $queued = (new \App\Services\Notifications\VoucherEmailBroadcastQueue())->queue(
                (int)$id_voucher,
                (string)session('email'),
                (string)$this->request->getPost('audience'),
                (int)$this->request->getPost('recipient_limit')
            );
            $message = $queued > 0
                ? "{$queued} pelanggan aktif yang belum berhenti berlangganan masuk antrean. Email dikirim bertahap, maksimal 25 dalam 24 jam."
                : 'Tidak ada pelanggan aktif yang memenuhi pilihan penerima untuk kampanye ini.';
            return redirect()->to('/listvoucher')->with('msg', $message);
        } catch (\Throwable $error) {
            $isDuplicate = str_contains(strtolower($error->getMessage()), 'duplicate')
                || $error->getMessage() === 'VOUCHER_CAMPAIGN_ALREADY_QUEUED';
            $isCooldown = $error->getMessage() === 'GLOBAL_MARKETING_COOLDOWN';
            $dailyLimit = $error->getMessage() === 'GLOBAL_MARKETING_DAILY_LIMIT';
            $invalidAudience = $error->getMessage() === 'INVALID_MARKETING_AUDIENCE';
            if ($isDuplicate) {
                $message = 'Broadcast voucher ini sudah pernah dijadwalkan; pengiriman ulang dicegah agar tidak terkirim ganda.';
            } elseif ($invalidAudience) {
                $message = 'Pilihan penerima tidak valid. Muat ulang halaman lalu pilih penerima kembali.';
            } elseif ($dailyLimit) {
                $message = 'Batas kampanye promosi hari ini sudah tercapai. Coba lagi besok.';
            } elseif ($isCooldown) {
                $message = 'Tunggu sebentar sebelum menjadwalkan kampanye promosi berikutnya.';
            } else {
                $message = \App\Services\AdminFeedback::failure('Antrean email voucher', $error, 'Email voucher belum dapat dijadwalkan. Periksa pilihan penerima dan coba lagi.');
            }
            return redirect()->to('/listvoucher')->with('msg', $message);
        }
    }
    private function scheduleVoucher()
    {
        $getAllVoucher = $this->voucherModel->where('jadwal is NOT NULL')->findAll();
        foreach ($getAllVoucher as $ind_g => $g) {
            $getAllVoucher[$ind_g]['code'] = json_decode($g['code'], true);
            $getAllVoucher[$ind_g]['poster'] = '';
            $getAllVoucher[$ind_g]['poster_email'] = '';

            $code = [];
            if ($g['all_user']) {
                $getAllPembeli = $this->pembeliModel->findAll();
                foreach ($getAllPembeli as $p) {
                    $databarunya = ['email_user' => $p['email_user']];
                    array_push($code, $databarunya);
                }
            }

            if ($g['jadwal']) {
                $jadwal = explode('@', $g['jadwal']);
                $tglSkrg = date('Y-m-d', strtotime('+7 hours'));
                if ($jadwal[0] == $tglSkrg) {
                    $this->voucherModel->where(['id' => $g['id']])->set(['active' => true, 'code' => json_encode($code)])->update();
                }
                $tglAkhir = date('Y-m-d', strtotime('+1 day', strtotime($jadwal[1])));
                if ($tglAkhir == $tglSkrg) {
                    $this->voucherModel->where(['id' => $g['id']])->set(['active' => false])->update();
                }
            }
        }
        return $this->response->setStatusCode(200)->setJSON([
            'function' => 'scheduleVoucher',
            'success' => true
        ], false);
    }

    private function gantiUkuran($kategori)
    {
        $barangLama = $this->barangModel->where(['subkategori' => $kategori])->findAll();
        if (count($barangLama) <= 0) {
            return $this->response->setJSON(['message' => 'barang nggk nemu'], false);
        }
        function file_get_contents_curl($url)
        {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_HEADER, 0);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_URL, $url);
            $data = curl_exec($ch);
            curl_close($ch);
            return $data;
        }

        foreach ($barangLama as $b) {
            $insertGambarBarang = [];
            $insertGambar300 = false;
            $jumlahGambar = count(json_decode($b['varian'], true)) - 1 + $b['jml_varian'];
            $dataGambar = $this->gambarBarangModel->where(['id' => $b['id']])->first();
            for ($i = 1; $i <= $jumlahGambar; $i++) {
                $gambarSelected = $dataGambar['gambar' . $i];
                $fp = 'imgdum/' . $b['id'] . '-' . $i . '.webp';
                file_put_contents($fp, $gambarSelected);
                \Config\Services::image()
                    ->withFile($fp)
                    ->resize(1000, 1000, true, 'height')->save('imgdum/1' . $b['id'] . '-' . $i . '.webp');
                $insertGambarBarang['gambar' . $i] = file_get_contents('imgdum/1' . $b['id'] . '-' . $i . '.webp');
                unlink('imgdum/1' . $b['id'] . '-' . $i . '.webp');
                if ($i == 1) {
                    \Config\Services::image()
                        ->withFile($fp)
                        ->resize(300, 300, true, 'height')->save('imgdum/1' . $b['id'] . '-' . $i . '300.webp');
                    $insertGambar300 = file_get_contents('imgdum/1' . $b['id'] . '-' . $i . '300.webp');
                    unlink('imgdum/1' . $b['id'] . '-' . $i . '300.webp');
                }
                unlink($fp);
            }
            $this->barangModel->where(['id' => $b['id']])->set(['gambar' => $insertGambar300])->update();
            $this->gambarBarangModel->where(['id' => $b['id']])->set($insertGambarBarang)->update();
        }
        return $this->response->setJSON([
            'success' => true
        ], false);
    }

    private function gantiUkuranArtikel()
    {
        $artikel = $this->artikelModel->findAll();
        if (count($artikel) <= 0) {
            return $this->response->setJSON(['message' => 'barang nggk nemu'], false);
        }
        foreach ($artikel as $a) {
            $insertGambarBarang = [];
            $dataGambar = $this->gambarArtikelModel->where(['id' => $a['id']])->first();
            unset($dataGambar['id']);
            foreach ($dataGambar as $ind_g => $g) {
                if ($g) {
                    $gambarSelected = $dataGambar[$ind_g];
                    $fp = 'imgdum/' . $a['id'] . '-' . $ind_g . '.webp';
                    file_put_contents($fp, $gambarSelected);
                    \Config\Services::image()
                        ->withFile($fp)
                        ->resize(1000, 1000, true, 'height')->save('imgdum/1' . $a['id'] . '-' . $ind_g . '.webp');
                    $insertGambarBarang[$ind_g] = file_get_contents('imgdum/1' . $a['id'] . '-' . $ind_g . '.webp');
                    unlink('imgdum/1' . $a['id'] . '-' . $ind_g . '.webp');
                } else {
                    break;
                }
            }
            $gambarHeader = $a['header'];
            $fp = 'imgdum/' . $a['id'] . '.webp';
            file_put_contents($fp, $gambarHeader);
            \Config\Services::image()
                ->withFile($fp)
                ->resize(1000, 1000, true, 'height')->save('imgdum/1' . $a['id'] . '.webp');
            $insertGambarHeader = file_get_contents('imgdum/1' . $a['id'] . '.webp');
            unlink('imgdum/1' . $a['id'] . '.webp');
            $this->artikelModel->where(['id' => $a['id']])->set(['header' => $insertGambarHeader])->update();
            if ($insertGambarBarang) $this->gambarArtikelModel->where(['id' => $a['id']])->set($insertGambarBarang)->update();
        }
        return $this->response->setJSON([
            'success' => true
        ], false);
    }

    public function cekDouble()
    {
        $cekSession = session()->get('cekdouble');
        if (!$cekSession) {
            $cekSession = 1;
        } else {
            $cekSession++;
        }
        session()->set('cekdouble', $cekSession);
        return redirect()->to('/about');
    }

    public function stokAdmin($idProduk = false, $pag = 1)
    {
        $pag = max(1, (int)$pag);
        $offset = ($pag - 1) * 20;
        if ($idProduk != 'all') {
            $produk = $this->barangModel->getBarangAdmin($idProduk);
        } else {
            $produk = $this->barangModel->first();
        }
        if ($idProduk == 'all') {
            $stok = $this->stokModel
                ->join('pembeli', 'pembeli.email_user = stok.email_admin', 'left')
                ->select('stok.*')
                ->select('pembeli.nama AS nama_admin')
                ->orderBy('id', 'desc')
                ->findAll(20, $offset);
            $countAllStok = $this->stokModel
                ->join('pembeli', 'pembeli.email_user = stok.email_admin', 'left')
                ->select('stok.id')
                ->select('pembeli.nama AS nama_admin')
                ->orderBy('id', 'desc')
                ->countAllResults();
        } else {
            $stok = $this->stokModel
                ->join('pembeli', 'pembeli.email_user = stok.email_admin', 'left')
                ->select('stok.*')
                ->select('pembeli.nama AS nama_admin')
                ->orderBy('id', 'desc')
                ->where(['id_barang' => $produk['id']])
                ->findAll(20, $offset);
            $countAllStok = $this->stokModel
                ->join('pembeli', 'pembeli.email_user = stok.email_admin', 'left')
                ->select('stok.id')
                ->select('pembeli.nama AS nama_admin')
                ->orderBy('id', 'desc')
                ->where(['id_barang' => $produk['id']])
                ->countAllResults();
        }
        $produkAll = $this->barangModel
            ->select('barang.id')
            ->select('barang.nama')
            ->select('barang.stok')
            ->findAll();
        foreach ($stok as $ind_s => $s) {
            $stok[$ind_s]['tanggal'] = date('d/m/Y H:i:s', strtotime($s['tanggal']));
        }
        $produk['varian'] = json_decode($produk['varian'], true);
        if (!is_array($produk['varian'])) $produk['varian'] = [];
        $stokProdukSaatIni = explode(',', (string)($produk['stok'] ?? ''));
        $stokVarian = [];
        foreach ($produk['varian'] as $indexVarian => $v) {
            array_push($stokVarian, [
                'nama' => $v,
                'stok' => (int)($stokProdukSaatIni[$indexVarian] ?? 0)
            ]);
        }
        $data = [
            'title' => 'Stok',
            'produk' => $produk,
            'stok' => $stok,
            'stokJson' => json_encode($stok),
            'produkAll' => $produkAll,
            'produkAllJson' => json_encode($produkAll),
            'url' => base64_encode($idProduk ? '/stokadmin/' . $idProduk . '/' . $pag : '/stokadmin'),
            'msg' => session()->getFlashdata('msg'),
            'stokVarian' => $stokVarian,
            'countAllStok' => $countAllStok,
            'pag' => $pag,
            'idProduk' => $idProduk,
            'emailtambah' => false,
            'stockManagedByLuna' => true,
        ];
        // dd($data);
        return view('pages/stokAdmin', $data);
    }
    public function addStokAdmin($url)
    {
        session()->setFlashdata('msg', 'Stok website wajib diperbarui dari Luna Sistem. Mutasi manual di admin website sudah dikunci agar stok tidak bentrok.');
        return redirect()->to(base64_decode($url));

        $lastData = $this->stokModel->orderBy('id', 'desc')->where(['id_barang' => $this->request->getVar('id_barang'), 'varian' => $this->request->getVar('varian')])->first();
        if (!$lastData) $currentStok = 0;
        else $currentStok = $lastData['stok_akhir'];
        if ($this->request->getVar('jenis') == 'keluar')
            $currentStok -= (int)$this->request->getVar('jumlah');
        else
            $currentStok += (int)$this->request->getVar('jumlah');
        if ($currentStok < 0) {
            session()->setFlashdata('msg', 'Stok tidak mencukupi');
            return redirect()->to(base64_decode($url));
        }
        $produkSelected = $this->barangModel->where(['id' => $this->request->getVar('id_barang')])->first();
        $index_varian = array_search($this->request->getVar('varian'), json_decode($produkSelected['varian'], true));
        $stokCur = explode(',', $produkSelected['stok']);
        $stokCur[$index_varian] = $currentStok;

        $this->barangModel->where(['id' => $produkSelected['id']])->set(['stok' => implode(',', $stokCur)])->update();

        $this->stokModel->insert([
            'id' => time(),
            'id_barang' => $this->request->getVar('id_barang'),
            'nama' => $this->request->getVar('nama'),
            'varian' => $this->request->getVar('varian'),
            'jumlah' => ($this->request->getVar('jenis') == 'keluar' ? '-' : '') . $this->request->getVar('jumlah'),
            'email_admin' => session()->get('email'),
            'keterangan' => $this->request->getVar('keterangan'),
            'stok_akhir' => $currentStok,
            'tanggal' => date('Y-m-d H:i:s', strtotime('+7 Hours'))
        ]);
        return redirect()->to(base64_decode($url));
    }
    public function accStokAdmin($id, $url)
    {
        session()->setFlashdata('msg', 'Konfirmasi mutasi manual dikunci. Perubahan stok sekarang mengikuti sync dari Luna Sistem.');
        return redirect()->to(base64_decode($url));

        $lastData = $this->stokModel->orderBy('id', 'desc')->where(['id_barang' => $this->request->getVar('id_barang'), 'varian' => $this->request->getVar('varian')])->first();
        if (!$lastData) $currentStok = 0;
        else $currentStok = $lastData['stok_akhir'];
        if ($this->request->getVar('jenis') == 'keluar')
            $currentStok -= (int)$this->request->getVar('jumlah');
        else
            $currentStok += (int)$this->request->getVar('jumlah');
        if ($currentStok < 0) {
            session()->setFlashdata('msg', 'Stok tidak mencukupi');
            return redirect()->to(base64_decode($url));
        }
        $produkSelected = $this->barangModel->where(['id' => $this->request->getVar('id_barang')])->first();
        $index_varian = array_search($this->request->getVar('varian'), json_decode($produkSelected['varian'], true));
        $stokCur = explode(',', $produkSelected['stok']);
        $stokCur[$index_varian] = $currentStok;

        $this->barangModel->where(['id' => $produkSelected['id']])->set(['stok' => implode(',', $stokCur)])->update();

        $this->stokModel->where(['id' => $id])->set([
            'id' => time(),
            'email_admin' => session()->get('email'),
            'stok_akhir' => $currentStok,
        ])->update();
        return redirect()->to(base64_decode($url));
    }
    public function benerinStokLuna()
    {
        return $this->response->setJSON([
            'success' => true,
            'message' => 'Stok website sekarang mengikuti data dari Luna Sistem. Jalankan sync dari MyLuna untuk memperbarui stok, harga, dan varian.'
        ], false);
    }
    private function cobaWs()
    {
        $this->broadcastOrderUpdate();
        return $this->response->setJSON([
            'success' => true
        ], false);
    }

    private function seoExcerpt(string $html, string $fallback): string
    {
        $plainText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plainText = preg_replace('/\s+/u', ' ', trim($plainText)) ?? '';
        if ($plainText === '') {
            $plainText = trim($fallback);
        }

        if (mb_strlen($plainText, 'UTF-8') > 160) {
            $plainText = rtrim(mb_substr($plainText, 0, 157, 'UTF-8')) . '...';
        }

        return $plainText;
    }

    public function notFound()
    {
        $data = [
            'title' => '404 Not Found'
        ];
        return view('pages/404', $data);
    }
}
