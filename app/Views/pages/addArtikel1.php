<?= $this->extend('layout/template'); ?>
<?= $this->section('content'); ?>
<style>
    #container-isi>div:nth-child(odd) {
        background-color: var(--hijaumuda2);
    }
</style>
<script src="https://cdn.tiny.cloud/1/<?= $tinymce; ?>/tinymce/7/tinymce.min.js" referrerpolicy="origin"></script>
<div class="konten admin-module-page admin-module-add-artikel1">
    <form method="post" action="/addarticle" enctype="multipart/form-data">
        <div class="container">
            <?= view('partials/admin_page_heading', ['adminHeadingTitle'=>'Tambah artikel', 'adminHeadingGroup'=>'Promosi & konten', 'adminHeadingDescription'=>'Tulis judul, isi, dan gambar artikel website.', 'adminHeadingActions'=>[['label'=>'Kembali', 'href'=>'/article', 'icon'=>'arrow_back', 'primary'=>false, 'external'=>false]]], ['saveData'=>false]); ?>

            <?php if ($message = session()->getFlashdata('msg')): ?>
                <div class="alert alert-warning" role="alert"><?= esc($message); ?></div>
            <?php endif; ?>


            <?= csrf_field(); ?>
            <div>
                <table class="table-input w-100">
                    <tbody>
                        <tr>
                            <td>Judul</td>
                            <td>
                                <div class="baris"><input type="text" class="form-control" name="judul" required value="<?= esc(old('judul', ''), 'attr'); ?>">
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td>Penulis</td>
                            <td>
                                <div class="baris"><input type="text" class="form-control" name="penulis" required value="<?= esc(old('penulis', ''), 'attr'); ?>">
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td>Kategori</td>
                            <td>
                                <div class="baris d-flex gap-1">
                                    <select name="kategori-barang" class="form-select">
                                        <?php $oldProductCategory = old('kategori-barang', 'lemari dewasa'); ?>
                                        <option value="lemari dewasa" <?= $oldProductCategory === 'lemari dewasa' ? 'selected' : ''; ?>>Lemari Dewasa</option>
                                        <option value="lemari anak" <?= $oldProductCategory === 'lemari anak' ? 'selected' : ''; ?>>Lemari Anak</option>
                                        <option value="lemari hias" <?= $oldProductCategory === 'lemari hias' ? 'selected' : ''; ?>>Lemari Hias</option>
                                        <option value="meja rias" <?= $oldProductCategory === 'meja rias' ? 'selected' : ''; ?>>Meja Rias</option>
                                        <option value="meja belajar" <?= $oldProductCategory === 'meja belajar' ? 'selected' : ''; ?>>Meja Belajar</option>
                                        <option value="meja tv" <?= $oldProductCategory === 'meja tv' ? 'selected' : ''; ?>>Meja TV</option>
                                        <option value="meja tulis" <?= $oldProductCategory === 'meja tulis' ? 'selected' : ''; ?>>Meja Tulis</option>
                                        <option value="meja komputer" <?= $oldProductCategory === 'meja komputer' ? 'selected' : ''; ?>>Meja Komputer</option>
                                        <option value="rak sepatu" <?= $oldProductCategory === 'rak sepatu' ? 'selected' : ''; ?>>Rak Sepatu</option>
                                        <option value="rak besi" <?= $oldProductCategory === 'rak besi' ? 'selected' : ''; ?>>Rak Besi</option>
                                        <option value="rak serbaguna" <?= $oldProductCategory === 'rak serbaguna' ? 'selected' : ''; ?>>Rak Serbaguna</option>
                                        <option value="kursi" <?= $oldProductCategory === 'kursi' ? 'selected' : ''; ?>>Kursi</option>
                                    </select>
                                    <select name="kategori" class="form-select">
                                        <?php $oldArticleCategory = old('kategori', 'edukasi'); ?>
                                        <option value="edukasi" <?= $oldArticleCategory === 'edukasi' ? 'selected' : ''; ?>>Edukasi</option>
                                        <option value="tips & trik" <?= $oldArticleCategory === 'tips & trik' ? 'selected' : ''; ?>>Tips & Trik</option>
                                        <option value="rekomendasi" <?= $oldArticleCategory === 'rekomendasi' ? 'selected' : ''; ?>>Rekomendasi</option>
                                        <option value="plus minus" <?= $oldArticleCategory === 'plus minus' ? 'selected' : ''; ?>>Plus & Minus</option>
                                    </select>
                                </div>
                            </td>
                        <tr>
                            <td>Jadwal Publikasi</td>
                            <td>
                                <div class="baris"><input type="datetime-local" class="form-control" name="waktu" required value="<?= esc(old('waktu', $waktu), 'attr'); ?>">
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td>Gambar Header</td>
                            <td>
                                <div class="baris"><input type="file" class="form-control" name="header" accept="image/jpeg,image/png,image/webp" required>
                                    <small class="form-text">JPG, PNG, atau WebP. Batas saat ini <?= esc((string) ($maxHeaderUploadMb ?? 2)); ?> MB; gambar akan dikonversi dan dioptimalkan otomatis.</small>
                                </div>
                            </td>
                        </tr>
                        </tr>
                    </tbody>
                </table>
            </div>
            <h5 class="mt-2">Isi Artikel</h5>
            <textarea name="isi" id="content"><?= esc(old('isi', ''), 'html'); ?></textarea>
            <button class="btn btn-primary1 mt-2 w-100" type="submit">Simpan</button>
        </div>
    </form>
</div>
<script>
    tinymce.init({
        selector: "#content",
        plugins: [
            "image",
            "link",
            "lists",
            "media",
            "table",
        ],
        toolbar: "undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | link image media table mergetags | addcomment showcomments | spellcheckdialog a11ycheck typography | align lineheight | checklist numlist bullist indent outdent | emoticons charmap | removeformat",
    });
</script>
<?= $this->endSection(); ?>
