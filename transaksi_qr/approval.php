<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/qr_helper.php';

syncMissingKemasanQr($pdo);

$isApprover = isApproverAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi_approval'], $_POST['id_keluar'])) {
    if (!$isApprover) {
        header('Location: /transaksi_qr/approval.php?err=' . urlencode('Akses ditolak: hanya akun Approver Admin (Ismail Sahid, Taufan Kusuma Negara, atau Akun Demo) yang berwenang menyetujui / menolak transaksi.'));
        exit;
    }

    $idKeluar  = trim($_POST['id_keluar']);
    $aksi      = $_POST['aksi_approval'];
    $validator = $_SESSION['id_staf'] ?? '';

    if ($idKeluar === '' || !in_array($aksi, ['approve', 'reject'], true) || !isApproverStaffId($validator)) {
        header('Location: /transaksi_qr/approval.php?err=' . urlencode('Permintaan validasi approval tidak valid.'));
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Kunci header barang_keluar agar tidak bisa di-approve dua kali (anti double-deduction)
        $stmtLock = $pdo->prepare("
            SELECT id_keluar, status_approval
            FROM barang_keluar
            WHERE id_keluar = :id
            FOR UPDATE
        ");
        $stmtLock->execute([':id' => $idKeluar]);
        $bkRow = $stmtLock->fetch();

        if (!$bkRow) {
            $pdo->rollBack();
            header('Location: /transaksi_qr/approval.php?err=' . urlencode("Transaksi $idKeluar tidak ditemukan."));
            exit;
        }

        if ($bkRow['status_approval'] !== 'Pending Approval') {
            $pdo->rollBack();
            header('Location: /transaksi_qr/approval.php?err=' . urlencode("Transaksi $idKeluar sudah divalidasi sebelumnya ({$bkRow['status_approval']})."));
            exit;
        }

        if ($aksi === 'approve') {
            $stmtDetails = $pdo->prepare("
                SELECT id_detail_keluar, kode_qr, qty_keluar
                FROM detail_keluar
                WHERE id_keluar = :id
                ORDER BY id_detail_keluar ASC
            ");
            $stmtDetails->execute([':id' => $idKeluar]);
            $details = $stmtDetails->fetchAll();

            $stmtCheckQr = $pdo->prepare("
                SELECT k.kode_qr, k.qty_sisa, k.id_material, m.nama_material, m.total_stok, m.satuan
                FROM kemasan_qr k
                JOIN material m ON k.id_material = m.id_material
                WHERE k.kode_qr = :qr
                FOR UPDATE
            ");
            $stmtUpdQr = $pdo->prepare("
                UPDATE kemasan_qr
                SET qty_sisa = :sisa,
                    status_kemasan = :status
                WHERE kode_qr = :qr
            ");
            $stmtUpdMat = $pdo->prepare("
                UPDATE material
                SET total_stok = total_stok - :qty
                WHERE id_material = :id_mat
            ");

            foreach ($details as $d) {
                $qty = (int)$d['qty_keluar'];
                $stmtCheckQr->execute([':qr' => $d['kode_qr']]);
                $qrRow = $stmtCheckQr->fetch();

                if (!$qrRow) {
                    $pdo->rollBack();
                    header('Location: /transaksi_qr/approval.php?err=' . urlencode("Approval gagal: kemasan QR {$d['kode_qr']} tidak ditemukan."));
                    exit;
                }
                if ($qty > (int)$qrRow['qty_sisa']) {
                    $pdo->rollBack();
                    header('Location: /transaksi_qr/approval.php?err=' . urlencode("Approval gagal: sisa kemasan {$d['kode_qr']} ({$qrRow['qty_sisa']} {$qrRow['satuan']}) tidak mencukupi untuk {$qty} {$qrRow['satuan']}."));
                    exit;
                }
                if ($qty > (int)$qrRow['total_stok']) {
                    $pdo->rollBack();
                    header('Location: /transaksi_qr/approval.php?err=' . urlencode("Approval gagal: total stok {$qrRow['nama_material']} ({$qrRow['total_stok']} {$qrRow['satuan']}) tidak mencukupi."));
                    exit;
                }

                $sisaBaru      = (int)$qrRow['qty_sisa'] - $qty;
                $statusKemasan = $sisaBaru <= 0 ? 'Habis' : 'Sebagian Terpakai';

                $stmtUpdQr->execute([
                    ':sisa'   => $sisaBaru,
                    ':status' => $statusKemasan,
                    ':qr'     => $d['kode_qr'],
                ]);
                $stmtUpdMat->execute([
                    ':qty'    => $qty,
                    ':id_mat' => $qrRow['id_material'],
                ]);
            }

            $upd = $pdo->prepare("
                UPDATE barang_keluar
                SET status_approval = 'Approved',
                    id_staf_validator = :val
                WHERE id_keluar = :id
            ");
            $upd->execute([':val' => $validator, ':id' => $idKeluar]);
            $pdo->commit();

            header('Location: /transaksi_qr/approval.php?msg=' . urlencode("Transaksi $idKeluar disetujui (Approved) & stok gudang telah diperbarui."));
            exit;
        } else {
            $upd = $pdo->prepare("
                UPDATE barang_keluar
                SET status_approval = 'Rejected',
                    id_staf_validator = :val
                WHERE id_keluar = :id
            ");
            $upd->execute([':val' => $validator, ':id' => $idKeluar]);
            $pdo->commit();

            header('Location: /transaksi_qr/approval.php?msg=' . urlencode("Transaksi $idKeluar ditolak (Rejected). Stok gudang tidak berubah."));
            exit;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        header('Location: /transaksi_qr/approval.php?err=' . urlencode('Gagal memproses validasi approval: ' . $e->getMessage()));
        exit;
    }
}

$filterStatus = trim((string)($_GET['status'] ?? ''));

$transaksiList = $pdo->query("
    SELECT bk.id_keluar, bk.tgl_keluar, bk.status_approval, bk.tujuan_keperluan,
           p.no_kontrak, p.nama_proyek,
           sp.nama AS nama_pemohon,
           sv.nama AS nama_validator,
           COALESCE(SUM(dk.qty_keluar), 0) AS total_qty,
           COUNT(dk.id_detail_keluar) AS jumlah_item_qr
    FROM barang_keluar bk
    JOIN proyek p ON bk.id_proyek = p.id_proyek
    JOIN staf sp ON bk.id_staf_pemohon = sp.id_staf
    LEFT JOIN staf sv ON bk.id_staf_validator = sv.id_staf
    LEFT JOIN detail_keluar dk ON bk.id_keluar = dk.id_keluar
    GROUP BY bk.id_keluar, bk.tgl_keluar, bk.status_approval, bk.tujuan_keperluan,
             p.no_kontrak, p.nama_proyek, sp.nama, sv.nama
    ORDER BY
        CASE WHEN bk.status_approval = 'Pending Approval' THEN 0 ELSE 1 END ASC,
        bk.tgl_keluar DESC,
        bk.id_keluar DESC
")->fetchAll();

$cntAll      = count($transaksiList);
$cntPending  = 0;
$cntApproved = 0;
$cntRejected = 0;
foreach ($transaksiList as $row) {
    if ($row['status_approval'] === 'Pending Approval') {
        $cntPending++;
    } elseif ($row['status_approval'] === 'Approved') {
        $cntApproved++;
    } else {
        $cntRejected++;
    }
}

$filteredTransaksi = $transaksiList;
if (in_array($filterStatus, ['Pending Approval', 'Approved', 'Rejected'], true)) {
    $filteredTransaksi = array_values(array_filter($transaksiList, static fn ($r) => $r['status_approval'] === $filterStatus));
}

include __DIR__ . '/../layout/header.php';
?>

<style>
    .appr-kpi-card {
        border-radius: 16px;
        padding: 1.15rem 1.25rem;
        height: 100%;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .appr-kpi-val {
        font-size: 1.45rem;
        font-weight: 800;
        color: var(--ta-navy);
        line-height: 1.15;
        margin-top: 0.35rem;
    }
    .appr-filter-bar {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .appr-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 999px;
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        color: var(--ta-navy);
        background: rgba(255, 255, 255, 0.85);
        border: 1px solid rgba(13, 85, 155, 0.18);
        transition: all 0.14s ease;
    }
    .appr-chip.active {
        background: var(--ta-navy);
        color: #FFFFFF;
        border-color: var(--ta-navy);
    }
    @media (max-width: 900px) {
        .appr-kpi-card {
            padding: 0.85rem 0.9rem;
        }
        .appr-kpi-val {
            font-size: 1.2rem;
        }
    }
</style>

<header class="saas-topbar">
    <div>
        <h1 class="saas-title">Approval Barang Keluar</h1>
        <div class="text-muted" style="font-size: 14px;">Antrean validasi persetujuan (Pending QR) &amp; riwayat transaksi pengeluaran material gudang</div>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="/transaksi_qr/index.php" class="btn-toolbar-white">
            <i class="bi bi-qr-code-scan"></i> Buka Scanner QR
        </a>
        <a href="/transaksi_qr/create.php" class="btn-toolbar-orange">
            <i class="bi bi-plus-lg"></i> Input Barang Keluar
        </a>
    </div>
</header>

<main class="p-4">
    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
            <span><?= htmlspecialchars($_GET['msg']) ?></span>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['err'])): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 mb-3" role="alert">
            <span><?= htmlspecialchars($_GET['err']) ?></span>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- 4 Kartu Ringkasan Approval -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3">
            <div class="card appr-kpi-card">
                <div class="stat-lbl mb-0">Pending Approval</div>
                <div class="appr-kpi-val" style="color: <?= $cntPending > 0 ? '#DC2626' : 'var(--ta-green)' ?>;">
                    <?= $cntPending ?> <small class="fw-semibold" style="font-size: 0.82rem;">Antrean</small>
                </div>
                <div class="col-micro-lbl mt-2 mb-0">Menunggu validasi Approver</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card appr-kpi-card">
                <div class="stat-lbl mb-0">Disetujui (Approved)</div>
                <div class="appr-kpi-val" style="color: var(--ta-green);"><?= $cntApproved ?></div>
                <div class="col-micro-lbl mt-2 mb-0">Stok gudang telah terpotong</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card appr-kpi-card">
                <div class="stat-lbl mb-0">Ditolak (Rejected)</div>
                <div class="appr-kpi-val" style="color: #E11D48;"><?= $cntRejected ?></div>
                <div class="col-micro-lbl mt-2 mb-0">Stok gudang tetap aman</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card appr-kpi-card">
                <div class="stat-lbl mb-0">Total Transaksi QR</div>
                <div class="appr-kpi-val" style="color: var(--ta-blue);"><?= $cntAll ?></div>
                <div class="col-micro-lbl mt-2 mb-0">Seluruh riwayat pengeluaran</div>
            </div>
        </div>
    </div>

    <!-- Filter Status & Info Jumlah -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div class="appr-filter-bar">
            <a href="/transaksi_qr/approval.php" class="appr-chip <?= $filterStatus === '' ? 'active' : '' ?>">
                Semua (<?= $cntAll ?>)
            </a>
            <a href="/transaksi_qr/approval.php?status=<?= urlencode('Pending Approval') ?>" class="appr-chip <?= $filterStatus === 'Pending Approval' ? 'active' : '' ?>">
                Pending (<?= $cntPending ?>)
            </a>
            <a href="/transaksi_qr/approval.php?status=Approved" class="appr-chip <?= $filterStatus === 'Approved' ? 'active' : '' ?>">
                Approved (<?= $cntApproved ?>)
            </a>
            <a href="/transaksi_qr/approval.php?status=Rejected" class="appr-chip <?= $filterStatus === 'Rejected' ? 'active' : '' ?>">
                Rejected (<?= $cntRejected ?>)
            </a>
        </div>
        <span class="text-muted" style="font-size: 13.5px;"><?= count($filteredTransaksi) ?> Transaksi ditampilkan</span>
    </div>

    <!-- TAMPILAN TABEL DESKTOP (> 900px) -->
    <div class="dribbble-list desktop-table-view">
        <div class="table-responsive">
            <table class="dribbble-table">
                <thead>
                    <tr style="background: rgba(223, 234, 246, 0.58); border-bottom: 1px solid rgba(13, 85, 155, 0.14); color: var(--text-muted); text-transform: uppercase;">
                        <th class="py-2 px-3">ID &amp; Tanggal</th>
                        <th class="py-2 px-3">Proyek Tujuan</th>
                        <th class="py-2 px-3">Pemohon &amp; Keperluan</th>
                        <th class="py-2 px-3">Total Scan QR</th>
                        <th class="py-2 px-3">Status Approval</th>
                        <th class="py-2 px-3 text-end">Validasi Gudang</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($filteredTransaksi) === 0): ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">Belum ada data transaksi barang keluar pada filter ini.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filteredTransaksi as $t):
                            $isApproved = $t['status_approval'] === 'Approved';
                            $isPending  = $t['status_approval'] === 'Pending Approval';
                            $badgeStyle = $isApproved
                                ? 'background: #ECFDF5; color: #135E38;'
                                : ($isPending ? 'background: #FFF7ED; color: #F38218;' : 'background: #FEF2F2; color: #DC2626;');
                        ?>
                        <tr>
                            <td>
                                <div class="col-main-val" style="color: var(--ta-navy);"><?= htmlspecialchars($t['id_keluar']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($t['tgl_keluar']) ?></div>
                            </td>
                            <td>
                                <div class="col-main-val"><?= htmlspecialchars($t['nama_proyek']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($t['no_kontrak']) ?></div>
                            </td>
                            <td>
                                <div class="col-main-val"><?= htmlspecialchars($t['nama_pemohon']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($t['tujuan_keperluan']) ?></div>
                            </td>
                            <td>
                                <span class="badge-pill-soft" style="background: #EFF6FF; color: var(--ta-blue);">
                                    <?= (int)$t['jumlah_item_qr'] ?> QR (<?= (int)$t['total_qty'] ?> unit)
                                </span>
                            </td>
                            <td>
                                <span class="badge-pill-soft" style="<?= $badgeStyle ?>">
                                    <?= htmlspecialchars($t['status_approval']) ?>
                                </span>
                                <?php if ($t['nama_validator']): ?>
                                    <div class="col-micro-lbl mt-1 mb-0">Oleh: <?= htmlspecialchars($t['nama_validator']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if ($isPending && $isApprover): ?>
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="id_keluar" value="<?= htmlspecialchars($t['id_keluar']) ?>">
                                        <button type="submit" name="aksi_approval" value="approve" class="btn btn-sm text-white" style="background: var(--ta-green); font-size: 13px;">
                                            <i class="bi bi-check-lg"></i> Approve
                                        </button>
                                        <button type="submit" name="aksi_approval" value="reject" class="btn btn-sm btn-outline-danger" style="font-size: 13px;">
                                            Reject
                                        </button>
                                    </form>
                                <?php elseif ($isPending): ?>
                                    <span class="badge-pill-soft" style="background: #FFF7ED; color: #F38218;">Menunggu Approval</span>
                                <?php else: ?>
                                    <span class="col-micro-lbl mb-0">Tervalidasi</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- TAMPILAN MOBILE CARD LIST (<= 900px) -->
    <div class="mobile-card-list" aria-label="Daftar Transaksi &amp; Approval Barang Keluar">
        <?php if (count($filteredTransaksi) === 0): ?>
            <div class="mcard text-center py-4 text-muted" style="font-size: 13.5px;">
                Belum ada data transaksi barang keluar pada filter ini.
            </div>
        <?php else: ?>
            <?php foreach ($filteredTransaksi as $t):
                $isApproved = $t['status_approval'] === 'Approved';
                $isPending  = $t['status_approval'] === 'Pending Approval';
                $badgeStyle = $isApproved
                    ? 'background: #ECFDF5; color: #135E38; border: 1px solid rgba(19, 94, 56, 0.25);'
                    : ($isPending
                        ? 'background: #FFF7ED; color: #C2410C; border: 1px solid rgba(243, 130, 24, 0.32);'
                        : 'background: #FEF2F2; color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.28);');
            ?>
            <div class="mcard">
                <div class="mcard-head">
                    <div class="min-w-0 flex-grow-1">
                        <div class="mcard-title"><?= htmlspecialchars($t['nama_proyek']) ?></div>
                        <div class="mcard-sub">
                            <strong><?= htmlspecialchars($t['id_keluar']) ?></strong> &bull; <?= htmlspecialchars($t['no_kontrak']) ?> &bull; <?= htmlspecialchars($t['tgl_keluar']) ?>
                        </div>
                    </div>
                </div>

                <div class="mcard-badges">
                    <span class="mcard-badge" style="<?= $badgeStyle ?>">
                        <i class="bi <?= $isApproved ? 'bi-check-circle-fill' : ($isPending ? 'bi-hourglass-split' : 'bi-x-circle-fill') ?>"></i>
                        <?= htmlspecialchars($t['status_approval']) ?>
                    </span>
                    <span class="mcard-badge" style="background: #EFF6FF; color: var(--ta-blue); border: 1px solid rgba(13, 85, 155, 0.2);">
                        <i class="bi bi-qr-code"></i> <?= (int)$t['jumlah_item_qr'] ?> QR (<?= (int)$t['total_qty'] ?> unit)
                    </span>
                </div>

                <div class="mcard-grid">
                    <div class="mcard-kv">
                        <div class="mcard-kv-lbl">Staf Pemohon</div>
                        <div class="mcard-kv-val"><?= htmlspecialchars($t['nama_pemohon']) ?></div>
                    </div>
                    <div class="mcard-kv">
                        <div class="mcard-kv-lbl">Validator</div>
                        <div class="mcard-kv-val"><?= htmlspecialchars($t['nama_validator'] ?: 'Menunggu Validasi') ?></div>
                    </div>
                </div>

                <div class="mcard-reason">
                    <div class="mcard-kv-lbl mb-1">Keperluan Lapangan</div>
                    <div><?= htmlspecialchars($t['tujuan_keperluan']) ?></div>
                </div>

                <?php if ($isPending && $isApprover): ?>
                    <form method="POST" class="mcard-actions">
                        <input type="hidden" name="id_keluar" value="<?= htmlspecialchars($t['id_keluar']) ?>">
                        <button type="submit" name="aksi_approval" value="approve" class="btn btn-sm text-white fw-semibold flex-grow-1" style="background: var(--ta-green); min-height: 42px; border-radius: 10px;">
                            <i class="bi bi-check-lg me-1"></i> Approve
                        </button>
                        <button type="submit" name="aksi_approval" value="reject" class="btn btn-sm btn-outline-danger fw-semibold flex-grow-1" style="min-height: 42px; border-radius: 10px;">
                            <i class="bi bi-x-lg me-1"></i> Reject
                        </button>
                    </form>
                <?php elseif ($isPending): ?>
                    <div class="mt-2 pt-2 border-top d-flex align-items-center justify-content-between" style="border-color: rgba(13, 85, 155, 0.12) !important; font-size: 12px; color: #C2410C;">
                        <span><i class="bi bi-shield-lock me-1"></i>Menunggu validasi Approver</span>
                    </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>

