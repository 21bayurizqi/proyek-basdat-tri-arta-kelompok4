<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/qr_helper.php';
require_once __DIR__ . '/../config/app_helpers.php';

ensureSchemaMigrationsOnce($pdo);

// Sinkronisasi otomatis material berstok > 0 yang belum memiliki entri kemasan_qr & migrasi nomor kontrak lama
syncMissingKemasanQr($pdo);
migrateLegacyWinContracts($pdo);

function generateNextIdKeluar(PDO $pdo): string
{
    $tahunIni = date('Y');
    $stmtMax = $pdo->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING(id_keluar FROM '([0-9]+)$') AS INTEGER)), 0)
        FROM barang_keluar
        WHERE id_keluar ~ :pattern
    ");
    $stmtMax->execute([':pattern' => '^OUT-' . $tahunIni . '-[0-9]+$']);
    $nextNum = ((int)$stmtMax->fetchColumn()) + 1;
    return sprintf('OUT-%s-%03d', $tahunIni, $nextNum);
}

$loggedInUser = getAuthUser();
$sessionStaffId = trim((string)($_SESSION['id_staf'] ?? ''));
$sessionStaffDisplay = trim((string)($loggedInUser['nama'] ?? 'Staf Aktif'));
if (!empty($loggedInUser['nama_jabatan'])) {
    $sessionStaffDisplay .= ' (' . trim((string)$loggedInUser['nama_jabatan']) . ')';
}

$proyekList = $pdo->query("
    SELECT id_proyek, no_kontrak, nama_proyek, status_proyek
    FROM proyek
    ORDER BY
        COALESCE(CAST(SUBSTRING(no_kontrak FROM '([0-9]{3})$') AS INTEGER), 0) DESC,
        no_kontrak DESC,
        id_proyek DESC
")->fetchAll();

// Hanya tampilkan kemasan QR dari material aktif (is_active = TRUE) dengan sisa stok > 0
$qrList = $pdo->query("
    SELECT k.kode_qr, k.qty_sisa, k.qty_awal, k.section_gudang, m.id_material, m.nama_material, m.satuan
    FROM kemasan_qr k
    JOIN material m ON k.id_material = m.id_material
    WHERE k.qty_sisa > 0
      AND COALESCE(m.is_active, TRUE) = TRUE
    ORDER BY k.kode_qr ASC
")->fetchAll();

$suggestedIdKeluar = generateNextIdKeluar($pdo);

$error = '';
$form = [
    'id_proyek'        => '',
    'tujuan_keperluan' => '',
    'kode_qr'          => trim($_GET['kode_qr'] ?? ''),
    'qty_keluar'       => '1',
    'keterangan'       => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ID Transaksi Keluar & Staf Pemohon DIKUNCI di backend (abaikan input $_POST untuk keduanya)
    $id_pemohon = $sessionStaffId;
    $id_proyek  = trim((string)($_POST['id_proyek'] ?? ''));
    $keperluan  = trim((string)($_POST['tujuan_keperluan'] ?? ''));
    $kode_qr    = trim((string)($_POST['kode_qr'] ?? ''));
    $qty_keluar = (int)($_POST['qty_keluar'] ?? 0);
    $keterangan = trim((string)($_POST['keterangan'] ?? ''));

    $form = [
        'id_proyek'        => $id_proyek,
        'tujuan_keperluan' => $keperluan,
        'kode_qr'          => $kode_qr,
        'qty_keluar'       => (string)$qty_keluar,
        'keterangan'       => $keterangan,
    ];

    if ($id_pemohon === '') {
        $error = 'Sesi akun staf tidak valid. Silakan login kembali.';
    } elseif ($id_proyek === '' || $keperluan === '' || $kode_qr === '' || $qty_keluar <= 0) {
        $error = 'Semua field bertanda * wajib diisi dan jumlah keluar harus lebih dari 0.';
    } else {
        try {
            $pdo->beginTransaction();

            // Kunci tabel barang_keluar & generate ulang ID OUT-YYYY-NNN terbaru langsung dari DB (bebas bentrok)
            $pdo->exec("LOCK TABLE barang_keluar IN SHARE ROW EXCLUSIVE MODE");
            $id_keluar = generateNextIdKeluar($pdo);

            // 1. Kunci baris kemasan_qr & material terkait lalu validasi status aktif & kecukupan stok
            $stmtCheckQr = $pdo->prepare("
                SELECT k.qty_sisa, k.id_material, m.nama_material, m.total_stok, m.satuan,
                       COALESCE(m.is_active, TRUE) AS is_active
                FROM kemasan_qr k
                JOIN material m ON k.id_material = m.id_material
                WHERE k.kode_qr = :qr
                FOR UPDATE
            ");
            $stmtCheckQr->execute([':qr' => $kode_qr]);
            $qrRow = $stmtCheckQr->fetch();

            if (!$qrRow) {
                $pdo->rollBack();
                $error = 'Kode QR kemasan tidak ditemukan di database.';
            } elseif (!pgBool($qrRow['is_active'] ?? true)) {
                $pdo->rollBack();
                $error = 'Material "' . $qrRow['nama_material'] . '" saat ini sedang dinonaktifkan (Availability OFF) sehingga tidak dapat diproses keluar.';
            } elseif ($qty_keluar > (int)$qrRow['qty_sisa']) {
                $pdo->rollBack();
                $error = 'Jumlah diambil melebihi sisa kemasan QR (' . (int)$qrRow['qty_sisa'] . ' ' . $qrRow['satuan'] . ').';
            } elseif ($qty_keluar > (int)$qrRow['total_stok']) {
                $pdo->rollBack();
                $error = 'Jumlah diambil melebihi total stok material di gudang (' . (int)$qrRow['total_stok'] . ' ' . $qrRow['satuan'] . ').';
            } else {
                // Auto-Approve jika Staf Pemohon adalah Ismail Sahid (STF-001), Taufan Kusuma Negara (STF-002), atau Akun Demo (STF-004)
                $isAutoApprove = isApproverStaffId($id_pemohon);

                // 2. Insert header barang_keluar sesuai constraint chk_approval_validator
                if ($isAutoApprove) {
                    $stmtBk = $pdo->prepare("
                        INSERT INTO barang_keluar (id_keluar, id_proyek, id_staf_pemohon, id_staf_validator, tgl_keluar, tujuan_keperluan, status_approval)
                        VALUES (:id, :proyek, :pemohon, :validator, CURRENT_DATE, :keperluan, 'Approved')
                    ");
                    $stmtBk->execute([
                        ':id'        => $id_keluar,
                        ':proyek'    => $id_proyek,
                        ':pemohon'   => $id_pemohon,
                        ':validator' => $id_pemohon,
                        ':keperluan' => $keperluan,
                    ]);
                } else {
                    $stmtBk = $pdo->prepare("
                        INSERT INTO barang_keluar (id_keluar, id_proyek, id_staf_pemohon, tgl_keluar, tujuan_keperluan, status_approval)
                        VALUES (:id, :proyek, :pemohon, CURRENT_DATE, :keperluan, 'Pending Approval')
                    ");
                    $stmtBk->execute([
                        ':id'        => $id_keluar,
                        ':proyek'    => $id_proyek,
                        ':pemohon'   => $id_pemohon,
                        ':keperluan' => $keperluan,
                    ]);
                }

                // 3. Insert detail_keluar (scan QR, panjang maksimal VARCHAR(15))
                $id_detail = 'DTL-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
                $stmtDk = $pdo->prepare("
                    INSERT INTO detail_keluar (id_detail_keluar, id_keluar, kode_qr, qty_keluar, keterangan)
                    VALUES (:idd, :idk, :qr, :qty, :ket)
                ");
                $stmtDk->execute([
                    ':idd' => $id_detail,
                    ':idk' => $id_keluar,
                    ':qr'  => $kode_qr,
                    ':qty' => $qty_keluar,
                    ':ket' => $keterangan !== '' ? $keterangan : null,
                ]);

                // 4. Potong stok SEKARANG hanya jika auto-approve; jika Pending Approval, stok dipotong saat di-Approve
                if ($isAutoApprove) {
                    $sisaBaru      = (int)$qrRow['qty_sisa'] - $qty_keluar;
                    $statusKemasan = $sisaBaru <= 0 ? 'Habis' : 'Sebagian Terpakai';

                    $updQr = $pdo->prepare("
                        UPDATE kemasan_qr
                        SET qty_sisa = :sisa,
                            status_kemasan = :status
                        WHERE kode_qr = :qr
                    ");
                    $updQr->execute([
                        ':sisa'   => $sisaBaru,
                        ':status' => $statusKemasan,
                        ':qr'     => $kode_qr,
                    ]);

                    $updMat = $pdo->prepare("
                        UPDATE material
                        SET total_stok = total_stok - :qty
                        WHERE id_material = :id_mat
                    ");
                    $updMat->execute([
                        ':qty'    => $qty_keluar,
                        ':id_mat' => $qrRow['id_material'],
                    ]);
                }

                $pdo->commit();
                $successMsg = $isAutoApprove
                    ? "Transaksi $id_keluar otomatis disetujui (Approved) & stok gudang telah diperbarui!"
                    : "Pengajuan $id_keluar berhasil dicatat (Pending Approval). Stok gudang akan dipotong setelah disetujui.";
                header('Location: /transaksi_qr/approval.php?msg=' . urlencode($successMsg));
                exit;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Gagal mencatat transaksi QR: ' . $e->getMessage();
        }
    }

    // Perbarui preview nomor urut bila terjadi error validasi
    $suggestedIdKeluar = generateNextIdKeluar($pdo);
}

include __DIR__ . '/../layout/header.php';
?>

<style>
    .locked-field-input {
        background: #F1F5F9 !important;
        color: #475569 !important;
        border-color: #CBD5E1 !important;
        cursor: not-allowed !important;
        font-weight: 700;
        user-select: none;
    }
    .locked-field-input:focus {
        box-shadow: none !important;
        border-color: #CBD5E1 !important;
    }
    .locked-field-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11px;
        font-weight: 600;
        color: #475569;
        background: #E2E8F0;
        padding: 2px 8px;
        border-radius: 999px;
    }
</style>

<header class="saas-topbar">
    <div>
        <h1 class="saas-title">Scan &amp; Barang Keluar — Input Transaksi</h1>
        <div class="text-muted" style="font-size: 14px;">Pencatatan pengeluaran material proyek berbasis scan kemasan QR gudang</div>
    </div>
    <a href="/transaksi_qr/index.php" class="btn-toolbar-white">
        <i class="bi bi-arrow-left"></i> Kembali ke Scan &amp; Barang Keluar
    </a>
</header>

<main class="p-4">
    <div class="row g-0">
        <div class="col-12">
            <div class="dribbble-list w-100">
                <div class="px-4 py-3 d-flex align-items-center justify-content-between flex-wrap gap-2" style="background: linear-gradient(90deg, rgba(255, 241, 224, 0.82) 0%, rgba(226, 237, 249, 0.72) 100%); border-bottom: 1px solid rgba(243, 130, 24, 0.25);">
                    <div class="d-flex align-items-center gap-3">
                        <div class="prod-thumb" style="width: 42px; height: 42px; font-size: 1.1rem; background: rgba(255, 248, 240, 0.9); color: var(--ta-orange); border-color: rgba(243, 130, 24, 0.35);">
                            <i class="bi bi-qr-code-scan"></i>
                        </div>
                        <div>
                            <div class="col-main-val" style="color: var(--ta-navy);">Form Scan &amp; Barang Keluar QR</div>
                            <div class="col-micro-lbl mb-0">Pemohon Ismail Sahid / Taufan Kusuma / Akun Demo otomatis Approved &amp; potong stok; staf lain masuk antrean Pending Approval</div>
                        </div>
                    </div>
                    <span class="badge-pill-soft" style="background: rgba(255, 248, 240, 0.92); color: var(--ta-orange); border: 1px solid rgba(243, 130, 24, 0.35);">
                        Auto / Approval Flow
                    </span>
                </div>

                <div class="p-4">
                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger py-2 mb-3" style="font-size: 14px;">
                            <i class="bi bi-exclamation-circle me-1"></i><?= htmlspecialchars($error) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold d-flex align-items-center justify-content-between gap-2" style="font-size: 14px; color: var(--ta-navy);">
                                <span>ID Transaksi Keluar <span style="color: var(--ta-orange);">*</span></span>
                                <span class="locked-field-badge"><i class="bi bi-lock-fill"></i> Otomatis</span>
                            </label>
                            <input type="text"
                                   class="form-control locked-field-input"
                                   style="font-size: 14.5px;"
                                   value="<?= htmlspecialchars($suggestedIdKeluar) ?>"
                                   readonly
                                   tabindex="-1">
                            <div class="col-micro-lbl mt-1 mb-0">Di-generate otomatis berurutan langsung dari database saat disimpan</div>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">
                                Proyek Tujuan <span style="color: var(--ta-orange);">*</span>
                            </label>
                            <select name="id_proyek" class="form-select" style="font-size: 14.5px;" required>
                                <option value="">-- Pilih Proyek --</option>
                                <?php foreach ($proyekList as $p): ?>
                                    <option value="<?= htmlspecialchars($p['id_proyek']) ?>" <?= $form['id_proyek'] === $p['id_proyek'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($p['no_kontrak'] . ' — ' . $p['nama_proyek']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold d-flex align-items-center justify-content-between gap-2" style="font-size: 14px; color: var(--ta-navy);">
                                <span>Staf Pemohon <span style="color: var(--ta-orange);">*</span></span>
                                <span class="locked-field-badge"><i class="bi bi-person-lock"></i> Sesuai Sesi Login</span>
                            </label>
                            <input type="text"
                                   class="form-control locked-field-input"
                                   style="font-size: 14.5px;"
                                   value="<?= htmlspecialchars($sessionStaffDisplay) ?>"
                                   readonly
                                   tabindex="-1">
                            <div class="col-micro-lbl mt-1 mb-0">Terkunci otomatis sesuai akun yang sedang login (<?= htmlspecialchars($sessionStaffId) ?>)</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">
                                Tujuan / Keperluan Lapangan <span style="color: var(--ta-orange);">*</span>
                            </label>
                            <input type="text" name="tujuan_keperluan" class="form-control" style="font-size: 14.5px;" placeholder="Contoh: Instalasi zona sprinkler lapangan utama" value="<?= htmlspecialchars($form['tujuan_keperluan']) ?>" required>
                        </div>

                        <div class="col-md-8">
                            <label class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">
                                Pilih Kemasan / Kode QR Gudang <span style="color: var(--ta-orange);">*</span>
                            </label>
                            <select name="kode_qr" class="form-select" style="font-size: 14.5px;" required>
                                <option value="">-- Scan / Pilih Kode QR Material Aktif --</option>
                                <?php foreach ($qrList as $q): ?>
                                    <option value="<?= htmlspecialchars($q['kode_qr']) ?>" <?= $form['kode_qr'] === $q['kode_qr'] ? 'selected' : '' ?>>
                                        [<?= htmlspecialchars($q['kode_qr']) ?>] <?= htmlspecialchars($q['nama_material']) ?> — Sisa: <?= (int)$q['qty_sisa'] . ' ' . htmlspecialchars($q['satuan']) ?> (<?= htmlspecialchars($q['section_gudang']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">
                                Jumlah Diambil <span style="color: var(--ta-orange);">*</span>
                            </label>
                            <input type="number" name="qty_keluar" class="form-control" style="font-size: 14.5px;" min="1" value="<?= htmlspecialchars($form['qty_keluar']) ?>" required>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">Catatan Scan (Opsional)</label>
                            <input type="text" name="keterangan" class="form-control" style="font-size: 14.5px;" placeholder="Contoh: Scan keluar dari Section A1 untuk pengiriman tahap 1" value="<?= htmlspecialchars($form['keterangan']) ?>">
                        </div>

                        <div class="col-12 pt-3 mt-1 d-flex align-items-center justify-content-end gap-2" style="border-top: 1px solid rgba(13, 85, 155, 0.14);">
                            <a href="/transaksi_qr/index.php" class="btn-toolbar-white">Batal</a>
                            <button type="submit" class="btn-toolbar-orange">
                                <i class="bi bi-qr-code-scan"></i> Proses Barang Keluar
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
