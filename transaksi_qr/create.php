<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/qr_helper.php';
require_once __DIR__ . '/../config/app_helpers.php';

ensureSchemaMigrationsOnce($pdo);

// Sinkronisasi otomatis material aktif berstok > 0 dengan kemasan_qr & migrasi nomor kontrak lama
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

// 1. Ambil SEMUA material aktif (is_active = TRUE) dengan total_stok > 0 beserta kategori, kode QR, & lokasi rak
$materialOptionsRaw = $pdo->query("
    SELECT m.id_material, m.nama_material, m.kategori, m.merek,
           m.total_stok, m.batas_minimum, m.satuan,
           COALESCE(km.id_kategori, 0) AS id_kategori,
           COALESCE(km.warna_dot, '#0D559B') AS warna_dot,
           k_act.kode_qr,
           COALESCE(k_act.qty_sisa, 0) AS qty_sisa_qr,
           COALESCE(k_act.section_gudang, 'Gudang Utama') AS lokasi_rak
    FROM material m
    LEFT JOIN kategori_material km
      ON LOWER(TRIM(km.nama_kategori)) = LOWER(TRIM(m.kategori))
    LEFT JOIN LATERAL (
        SELECT k.kode_qr, k.qty_sisa, k.section_gudang
        FROM kemasan_qr k
        WHERE k.id_material = m.id_material
          AND k.qty_sisa > 0
        ORDER BY k.qty_sisa DESC, k.tgl_masuk DESC, k.kode_qr ASC
        LIMIT 1
    ) k_act ON TRUE
    WHERE COALESCE(m.is_active, TRUE) = TRUE
      AND m.total_stok > 0
      AND k_act.kode_qr IS NOT NULL
    ORDER BY m.id_material ASC
")->fetchAll();

$materialOptions = [];
$catInStockCounts = [];
foreach ($materialOptionsRaw as $row) {
    $stokTersedia = min((int)$row['total_stok'], (int)$row['qty_sisa_qr']);
    if ($stokTersedia <= 0) {
        continue;
    }
    $catKey = mb_strtolower(trim((string)$row['kategori']), 'UTF-8');
    $catInStockCounts[$catKey] = ($catInStockCounts[$catKey] ?? 0) + 1;

    $materialOptions[] = [
        'id_material'   => $row['id_material'],
        'nama_material' => $row['nama_material'],
        'kategori'      => $row['kategori'],
        'id_kategori'   => (int)$row['id_kategori'],
        'warna_dot'     => $row['warna_dot'] ?: '#0D559B',
        'stok'          => $stokTersedia,
        'batas_minimum' => (int)$row['batas_minimum'],
        'satuan'        => $row['satuan'],
        'kode_qr'       => $row['kode_qr'],
        'lokasi_rak'    => $row['lokasi_rak'] ?: 'Gudang Utama',
    ];
}

// 2. Ambil daftar kategori dinamis dari tabel kategori_material beserta jumlah material aktif berstok > 0
$kategoriRows = $pdo->query("
    SELECT id_kategori, nama_kategori, warna_dot
    FROM kategori_material
    ORDER BY nama_kategori ASC
")->fetchAll();

$categoryPills = [];
$seenCatLower  = [];
foreach ($kategoriRows as $kr) {
    $name = trim((string)$kr['nama_kategori']);
    $low  = mb_strtolower($name, 'UTF-8');
    $seenCatLower[$low] = true;
    $categoryPills[] = [
        'id_kategori' => (int)$kr['id_kategori'],
        'nama'        => $name,
        'warna_dot'   => !empty($kr['warna_dot']) ? $kr['warna_dot'] : '#0D559B',
        'count'       => (int)($catInStockCounts[$low] ?? 0),
    ];
}
// Pastikan kategori dari material yang mungkin belum terdaftar di kategori_material tetap tampil
foreach ($materialOptions as $mo) {
    $low = mb_strtolower(trim((string)$mo['kategori']), 'UTF-8');
    if ($low !== '' && empty($seenCatLower[$low])) {
        $seenCatLower[$low] = true;
        $categoryPills[] = [
            'id_kategori' => 0,
            'nama'        => $mo['kategori'],
            'warna_dot'   => '#0D559B',
            'count'       => (int)($catInStockCounts[$low] ?? 0),
        ];
    }
}

$suggestedIdKeluar = generateNextIdKeluar($pdo);

$error = '';
$form = [
    'id_proyek'        => '',
    'tujuan_keperluan' => '',
    'kode_qr'          => trim((string)($_GET['kode_qr'] ?? '')),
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
                $error = 'Material / Kode QR kemasan tidak ditemukan di database.';
            } elseif (!pgBool($qrRow['is_active'] ?? true)) {
                $pdo->rollBack();
                $error = 'Material "' . $qrRow['nama_material'] . '" saat ini sedang dinonaktifkan (Availability OFF) sehingga tidak dapat diproses keluar.';
            } elseif ((int)$qrRow['total_stok'] <= 0 || (int)$qrRow['qty_sisa'] <= 0) {
                $pdo->rollBack();
                $error = 'Stok material "' . $qrRow['nama_material'] . '" saat ini kosong (0 ' . $qrRow['satuan'] . ').';
            } elseif ($qty_keluar > (int)$qrRow['qty_sisa']) {
                $pdo->rollBack();
                $error = 'Jumlah diambil (' . $qty_keluar . ' ' . $qrRow['satuan'] . ') melebihi sisa stok kemasan QR (' . (int)$qrRow['qty_sisa'] . ' ' . $qrRow['satuan'] . ').';
            } elseif ($qty_keluar > (int)$qrRow['total_stok']) {
                $pdo->rollBack();
                $error = 'Jumlah diambil (' . $qty_keluar . ' ' . $qrRow['satuan'] . ') melebihi total stok material di gudang (' . (int)$qrRow['total_stok'] . ' ' . $qrRow['satuan'] . ').';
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

    /* Filter Category Pills Interaktif di Atas Dropdown Material */
    .mat-cat-pills {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 10px;
    }
    .mat-cat-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 999px;
        border: 1px solid rgba(13, 85, 155, 0.2);
        background: rgba(255, 255, 255, 0.88);
        color: var(--ta-navy);
        font-size: 12.5px;
        font-weight: 600;
        line-height: 1.2;
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.16s ease;
    }
    .mat-cat-pill:hover {
        border-color: var(--ta-blue);
        background: #EFF6FF;
        transform: translateY(-1px);
    }
    .mat-cat-pill.active {
        background: linear-gradient(135deg, #062A4E 0%, #0D559B 100%);
        color: #FFFFFF;
        border-color: #062A4E;
        box-shadow: 0 4px 12px rgba(6, 42, 78, 0.2);
    }
    .mat-cat-pill .pill-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        flex-shrink: 0;
    }
    .mat-cat-pill .pill-cnt {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 20px;
        height: 18px;
        padding: 0 5px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        background: rgba(13, 85, 155, 0.1);
        color: var(--ta-blue);
    }
    .mat-cat-pill.active .pill-cnt {
        background: rgba(255, 255, 255, 0.22);
        color: #FFFFFF;
    }
    .mat-cat-pill.is-empty-cat {
        opacity: 0.56;
    }

    .mat-select-wrap {
        transition: opacity 0.15s ease, transform 0.15s ease;
    }
    .mat-select-wrap.is-filtering {
        opacity: 0.55;
        transform: translateY(-1px);
    }

    /* Stock Preview Card Dinamis di Bawah Dropdown Material */
    .stock-preview-card {
        margin-top: 12px;
        padding: 14px 16px;
        border-radius: 14px;
        border: 1px solid rgba(13, 85, 155, 0.18);
        background: linear-gradient(135deg, rgba(242, 248, 255, 0.94) 0%, rgba(255, 249, 242, 0.92) 100%);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        flex-wrap: wrap;
        box-shadow: 0 4px 14px rgba(6, 42, 78, 0.05);
        animation: stockCardFadeIn 0.2s ease;
    }
    @keyframes stockCardFadeIn {
        from { opacity: 0; transform: translateY(-4px); }
        to   { opacity: 1; transform: translateY(0); }
    }
    .stock-preview-meta {
        min-width: 0;
        flex: 1 1 220px;
    }
    .stock-preview-title {
        font-size: 14px;
        font-weight: 700;
        color: var(--ta-navy);
        line-height: 1.3;
        margin-bottom: 5px;
    }
    .stock-preview-sub {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        font-size: 12.5px;
        color: #475569;
    }
    .stock-preview-chip {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 8px;
        background: rgba(255, 255, 255, 0.85);
        border: 1px solid rgba(13, 85, 155, 0.14);
        font-weight: 600;
        color: var(--ta-navy);
    }
    .stock-preview-badge {
        display: inline-flex;
        flex-direction: column;
        align-items: flex-end;
        justify-content: center;
        padding: 9px 15px;
        border-radius: 12px;
        flex-shrink: 0;
        min-width: 142px;
    }
    .stock-preview-badge.is-safe {
        background: #ECFDF5;
        border: 1px solid rgba(19, 94, 56, 0.24);
        color: #135E38;
    }
    .stock-preview-badge.is-low {
        background: #FFF7ED;
        border: 1px solid rgba(243, 130, 24, 0.35);
        color: #C2410C;
    }
    .stock-preview-badge-lbl {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        opacity: 0.85;
    }
    .stock-preview-badge-val {
        font-size: 1.25rem;
        font-weight: 800;
        line-height: 1.15;
        margin-top: 2px;
    }
    .qty-helper-text {
        font-size: 12.5px;
        font-weight: 600;
        margin-top: 6px;
        display: flex;
        align-items: center;
        gap: 5px;
        color: #475569;
    }
    .qty-helper-text.is-active {
        color: var(--ta-blue);
    }
    .qty-helper-text.is-warn {
        color: #DC2626;
    }

    @media (max-width: 900px) {
        .mat-cat-pills {
            flex-wrap: nowrap;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            padding-bottom: 4px;
            scrollbar-width: none;
        }
        .mat-cat-pills::-webkit-scrollbar {
            display: none;
        }
        .stock-preview-card {
            flex-direction: column;
            align-items: stretch;
            padding: 13px 14px;
            gap: 10px;
        }
        .stock-preview-badge {
            align-items: flex-start;
            width: 100%;
        }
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

                    <form method="POST" id="barangKeluarForm" class="row g-4">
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

                        <!-- PEMILIHAN MATERIAL DENGAN FILTER KATEGORI PILLS & STOCK PREVIEW CARD -->
                        <div class="col-md-8">
                            <label for="materialQrSelect" class="form-label fw-semibold d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2" style="font-size: 14px; color: var(--ta-navy);">
                                <span>Pilih Material &amp; Kemasan QR <span style="color: var(--ta-orange);">*</span></span>
                                <span class="col-micro-lbl mb-0" id="materialFilterCounter"><?= count($materialOptions) ?> material aktif siap keluar</span>
                            </label>

                            <!-- Filter Category Pills Interaktif -->
                            <div class="mat-cat-pills" id="materialCategoryPills" role="group" aria-label="Filter Kategori Material">
                                <button type="button" class="mat-cat-pill active" data-cat-filter="all">
                                    <span>Semua</span>
                                    <span class="pill-cnt"><?= count($materialOptions) ?></span>
                                </button>
                                <?php foreach ($categoryPills as $cp): ?>
                                    <button type="button"
                                            class="mat-cat-pill <?= $cp['count'] === 0 ? 'is-empty-cat' : '' ?>"
                                            data-cat-filter="<?= htmlspecialchars($cp['nama']) ?>"
                                            data-cat-id="<?= (int)$cp['id_kategori'] ?>">
                                        <span class="pill-dot" style="background: <?= htmlspecialchars($cp['warna_dot']) ?>;"></span>
                                        <span><?= htmlspecialchars($cp['nama']) ?></span>
                                        <span class="pill-cnt"><?= (int)$cp['count'] ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <!-- Dropdown Material Ringkas (Hanya Kode & Nama Material) -->
                            <div class="mat-select-wrap" id="matSelectWrap">
                                <select id="materialQrSelect" name="kode_qr" class="form-select" style="font-size: 14.5px;" required>
                                    <option value="">-- Pilih Material Aktif (Stok Tersedia) --</option>
                                    <?php foreach ($materialOptions as $m): ?>
                                        <option value="<?= htmlspecialchars($m['kode_qr']) ?>"
                                                data-id-material="<?= htmlspecialchars($m['id_material']) ?>"
                                                data-nama="<?= htmlspecialchars($m['nama_material']) ?>"
                                                data-stok="<?= (int)$m['stok'] ?>"
                                                data-batas-min="<?= (int)$m['batas_minimum'] ?>"
                                                data-satuan="<?= htmlspecialchars($m['satuan']) ?>"
                                                data-kode-qr="<?= htmlspecialchars($m['kode_qr']) ?>"
                                                data-lokasi-rak="<?= htmlspecialchars($m['lokasi_rak']) ?>"
                                                data-id-kategori="<?= (int)$m['id_kategori'] ?>"
                                                data-kategori="<?= htmlspecialchars($m['kategori']) ?>"
                                                data-warna-dot="<?= htmlspecialchars($m['warna_dot']) ?>"
                                                <?= $form['kode_qr'] === $m['kode_qr'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($m['id_material'] . ' — ' . $m['nama_material']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Kotak Info Stok Dinamis (Stock Preview Card) -->
                            <div id="stockPreviewCard" class="stock-preview-card d-none" aria-live="polite">
                                <div class="stock-preview-meta">
                                    <div class="stock-preview-title" id="spMatTitle">-</div>
                                    <div class="stock-preview-sub">
                                        <span class="stock-preview-chip">
                                            <i class="bi bi-qr-code" style="color: var(--ta-blue);"></i>
                                            <span id="spKodeQr">-</span>
                                        </span>
                                        <span class="stock-preview-chip">
                                            <i class="bi bi-geo-alt-fill" style="color: var(--ta-orange);"></i>
                                            <span id="spLokasiRak">-</span>
                                        </span>
                                    </div>
                                </div>
                                <div id="spStockBadge" class="stock-preview-badge is-safe">
                                    <span class="stock-preview-badge-lbl" id="spStockStatusLbl">Sisa Stok Tersedia</span>
                                    <span class="stock-preview-badge-val" id="spStockVal">0 Unit</span>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label for="qtyKeluarInput" class="form-label fw-semibold" style="font-size: 14px; color: var(--ta-navy);">
                                Jumlah Diambil <span style="color: var(--ta-orange);">*</span>
                            </label>
                            <input type="number"
                                   id="qtyKeluarInput"
                                   name="qty_keluar"
                                   class="form-control"
                                   style="font-size: 14.5px;"
                                   min="1"
                                   value="<?= htmlspecialchars($form['qty_keluar']) ?>"
                                   required>
                            <div id="qtyMaxHelper" class="qty-helper-text">
                                <i class="bi bi-info-circle"></i>
                                <span>Pilih material untuk melihat batas maksimal stok</span>
                            </div>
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

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectEl      = document.getElementById('materialQrSelect');
    const selectWrap    = document.getElementById('matSelectWrap');
    const pillsWrap     = document.getElementById('materialCategoryPills');
    const filterCounter = document.getElementById('materialFilterCounter');
    const previewCard   = document.getElementById('stockPreviewCard');
    const spTitle       = document.getElementById('spMatTitle');
    const spKodeQr      = document.getElementById('spKodeQr');
    const spLokasiRak   = document.getElementById('spLokasiRak');
    const spStockBadge  = document.getElementById('spStockBadge');
    const spStatusLbl   = document.getElementById('spStockStatusLbl');
    const spStockVal    = document.getElementById('spStockVal');
    const qtyInput      = document.getElementById('qtyKeluarInput');
    const qtyHelper     = document.getElementById('qtyMaxHelper');

    if (!selectEl || !pillsWrap || !qtyInput) return;

    // Salin seluruh opsi awal dari atribut data-* agar filter 100% kompatibel iOS Safari & Android Chrome
    const masterItems = Array.from(selectEl.options)
        .filter(function (opt) { return opt.value !== ''; })
        .map(function (opt) {
            return {
                value:       opt.value,
                label:       opt.textContent.trim(),
                idMaterial:  opt.getAttribute('data-id-material') || '',
                nama:        opt.getAttribute('data-nama') || '',
                stok:        parseInt(opt.getAttribute('data-stok') || '0', 10) || 0,
                batasMin:    parseInt(opt.getAttribute('data-batas-min') || '0', 10) || 0,
                satuan:      opt.getAttribute('data-satuan') || 'Unit',
                kodeQr:      opt.getAttribute('data-kode-qr') || opt.value,
                lokasiRak:   opt.getAttribute('data-lokasi-rak') || 'Gudang Utama',
                idKategori:  opt.getAttribute('data-id-kategori') || '0',
                kategori:    opt.getAttribute('data-kategori') || '',
                warnaDot:    opt.getAttribute('data-warna-dot') || '#0D559B'
            };
        });

    function getSelectedOptionMeta() {
        const opt = selectEl.options[selectEl.selectedIndex];
        if (!opt || !opt.value) return null;
        return {
            idMaterial: opt.getAttribute('data-id-material') || '',
            nama:       opt.getAttribute('data-nama') || '',
            stok:       parseInt(opt.getAttribute('data-stok') || '0', 10) || 0,
            batasMin:   parseInt(opt.getAttribute('data-batas-min') || '0', 10) || 0,
            satuan:     opt.getAttribute('data-satuan') || 'Unit',
            kodeQr:     opt.getAttribute('data-kode-qr') || opt.value,
            lokasiRak:  opt.getAttribute('data-lokasi-rak') || 'Gudang Utama',
            kategori:   opt.getAttribute('data-kategori') || ''
        };
    }

    function updateQtyValidationFeedback(meta) {
        if (!meta) {
            qtyInput.removeAttribute('max');
            qtyHelper.className = 'qty-helper-text';
            qtyHelper.innerHTML = '<i class="bi bi-info-circle"></i><span>Pilih material untuk melihat batas maksimal stok</span>';
            return;
        }

        qtyInput.max = String(meta.stok);
        const curVal = parseInt(qtyInput.value || '0', 10) || 0;

        if (curVal > meta.stok) {
            qtyHelper.className = 'qty-helper-text is-warn';
            qtyHelper.innerHTML = `<i class="bi bi-exclamation-triangle-fill"></i><span>Melebihi stok! Maks. ${meta.stok.toLocaleString('id-ID')} ${meta.satuan}</span>`;
        } else {
            qtyHelper.className = 'qty-helper-text is-active';
            qtyHelper.innerHTML = `<i class="bi bi-check-circle-fill"></i><span>Maks. ${meta.stok.toLocaleString('id-ID')} ${meta.satuan}</span>`;
        }
    }

    function renderStockPreview() {
        const meta = getSelectedOptionMeta();
        if (!meta) {
            previewCard.classList.add('d-none');
            updateQtyValidationFeedback(null);
            return;
        }

        const isLow = meta.stok < meta.batasMin;
        spTitle.textContent     = `${meta.idMaterial} — ${meta.nama}`;
        spKodeQr.textContent    = meta.kodeQr;
        spLokasiRak.textContent = meta.lokasiRak;
        spStockVal.textContent  = `${meta.stok.toLocaleString('id-ID')} ${meta.satuan}`;
        spStatusLbl.textContent = isLow ? 'Sisa Stok (Low Stock)' : 'Sisa Stok Tersedia';

        spStockBadge.classList.toggle('is-low', isLow);
        spStockBadge.classList.toggle('is-safe', !isLow);
        previewCard.classList.remove('d-none');

        const curVal = parseInt(qtyInput.value || '1', 10) || 1;
        if (curVal > meta.stok) {
            qtyInput.value = String(meta.stok);
        }
        updateQtyValidationFeedback(meta);
    }

    function rebuildDropdownForCategory(catFilter) {
        const prevVal = selectEl.value;
        const filterNorm = String(catFilter || 'all').trim().toLowerCase();

        const filtered = filterNorm === 'all'
            ? masterItems
            : masterItems.filter(function (it) {
                return it.kategori.trim().toLowerCase() === filterNorm;
            });

        if (selectWrap) {
            selectWrap.classList.add('is-filtering');
            setTimeout(function () { selectWrap.classList.remove('is-filtering'); }, 150);
        }

        selectEl.innerHTML = '';
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = filtered.length > 0
            ? (filterNorm === 'all'
                ? '-- Pilih Material Aktif (Stok Tersedia) --'
                : `-- Pilih Material ${catFilter} (${filtered.length} Tersedia) --`)
            : `-- Belum ada material berstok di kategori ${catFilter} --`;
        selectEl.appendChild(placeholder);

        let keepPrev = false;
        filtered.forEach(function (it) {
            const opt = document.createElement('option');
            opt.value = it.value;
            opt.textContent = it.label;
            opt.setAttribute('data-id-material', it.idMaterial);
            opt.setAttribute('data-nama', it.nama);
            opt.setAttribute('data-stok', String(it.stok));
            opt.setAttribute('data-batas-min', String(it.batasMin));
            opt.setAttribute('data-satuan', it.satuan);
            opt.setAttribute('data-kode-qr', it.kodeQr);
            opt.setAttribute('data-lokasi-rak', it.lokasiRak);
            opt.setAttribute('data-id-kategori', it.idKategori);
            opt.setAttribute('data-kategori', it.kategori);
            opt.setAttribute('data-warna-dot', it.warnaDot);
            if (it.value === prevVal) {
                opt.selected = true;
                keepPrev = true;
            }
            selectEl.appendChild(opt);
        });

        if (!keepPrev) {
            selectEl.value = '';
        }

        if (filterCounter) {
            filterCounter.textContent = filterNorm === 'all'
                ? `${filtered.length} material aktif siap keluar`
                : `${filtered.length} material di kategori ${catFilter}`;
        }

        renderStockPreview();
    }

    // Event klik Category Pills
    pillsWrap.addEventListener('click', function (e) {
        const pill = e.target.closest('.mat-cat-pill');
        if (!pill) return;
        pillsWrap.querySelectorAll('.mat-cat-pill').forEach(function (p) {
            p.classList.remove('active');
        });
        pill.classList.add('active');
        rebuildDropdownForCategory(pill.getAttribute('data-cat-filter') || 'all');
    });

    selectEl.addEventListener('change', renderStockPreview);

    qtyInput.addEventListener('input', function () {
        updateQtyValidationFeedback(getSelectedOptionMeta());
    });

    // Inisialisasi langsung jika kode_qr sudah pre-selected dari hasil Scan QR
    renderStockPreview();
});
</script>

<?php include __DIR__ . '/../layout/footer.php'; ?>
