<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
requireApproverAdmin('/barang/index.php');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app_helpers.php';

ensureSchemaMigrationsOnce($pdo);

$id = trim((string)($_GET['id'] ?? ''));
if ($id === '') {
    header('Location: /barang/index.php');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmtMat = $pdo->prepare("
        SELECT id_material, nama_material, gambar
        FROM material
        WHERE id_material = :id
        FOR UPDATE
    ");
    $stmtMat->execute([':id' => $id]);
    $mat = $stmtMat->fetch();

    if (!$mat) {
        $pdo->rollBack();
        header('Location: /barang/index.php?err=' . urlencode("Material $id tidak ditemukan."));
        exit;
    }

    // 1. Cek apakah material sudah pernah keluar ke proyek melalui detail_keluar
    $stmtOut = $pdo->prepare("
        SELECT COUNT(*)
        FROM detail_keluar dk
        JOIN kemasan_qr k ON dk.kode_qr = k.kode_qr
        WHERE k.id_material = :id
    ");
    $stmtOut->execute([':id' => $id]);
    $outCount = (int)$stmtOut->fetchColumn();

    // 2. Cek apakah ada kemasan_qr yang sudah berkurang (qty_sisa != qty_awal)
    $stmtUsedQr = $pdo->prepare("
        SELECT COUNT(*)
        FROM kemasan_qr
        WHERE id_material = :id
          AND qty_sisa <> qty_awal
    ");
    $stmtUsedQr->execute([':id' => $id]);
    $usedQrCount = (int)$stmtUsedQr->fetchColumn();

    // 3. Cek referensi historis di detail_masuk (jika tabel ada di skema database)
    $inCount = 0;
    $hasDetailMasuk = (bool)$pdo->query("SELECT to_regclass('public.detail_masuk') IS NOT NULL")->fetchColumn();
    if ($hasDetailMasuk) {
        $stmtIn = $pdo->prepare("
            SELECT COUNT(*)
            FROM detail_masuk dm
            WHERE dm.id_material = :id
               OR dm.kode_qr IN (SELECT k.kode_qr FROM kemasan_qr k WHERE k.id_material = :id2)
        ");
        $stmtIn->execute([':id' => $id, ':id2' => $id]);
        $inCount = (int)$stmtIn->fetchColumn();
    }

    if ($outCount > 0 || $usedQrCount > 0 || $inCount > 0) {
        $pdo->rollBack();
        $warnMsg = "Material {$mat['id_material']} ({$mat['nama_material']}) sudah memiliki riwayat transaksi gudang/proyek sehingga tidak dapat dihapus. Silakan matikan toggle Availability untuk menonaktifkannya.";
        header('Location: /barang/index.php?err=' . urlencode($warnMsg));
        exit;
    }

    // Material belum pernah dipakai transaksi keluar proyek & seluruh kemasan_qr masih utuh (qty_sisa == qty_awal):
    // Hapus otomatis kemasan_qr terkait lalu hapus materialnya.
    $stmtDelQr = $pdo->prepare("DELETE FROM kemasan_qr WHERE id_material = :id");
    $stmtDelQr->execute([':id' => $id]);
    $deletedQrCount = $stmtDelQr->rowCount();

    $stmtDelMat = $pdo->prepare("DELETE FROM material WHERE id_material = :id");
    $stmtDelMat->execute([':id' => $id]);

    $pdo->commit();

    // Bersihkan file foto lokal di disk bila ada
    $gambarRel = trim(ltrim((string)($mat['gambar'] ?? ''), '/'));
    if ($gambarRel !== '' && str_starts_with($gambarRel, 'assets/uploads/material/')) {
        $fullPath = __DIR__ . '/../' . $gambarRel;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    $okMsg = $deletedQrCount > 0
        ? "Material {$mat['id_material']} ({$mat['nama_material']}) beserta {$deletedQrCount} kemasan QR yang belum terpakai berhasil dihapus."
        : "Material {$mat['id_material']} ({$mat['nama_material']}) berhasil dihapus.";
    header('Location: /barang/index.php?msg=' . urlencode($okMsg));
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header('Location: /barang/index.php?err=' . urlencode("Gagal menghapus material $id: " . $e->getMessage()));
    exit;
}
