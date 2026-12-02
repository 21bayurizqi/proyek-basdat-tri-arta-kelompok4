<?php
/**
 * Helper sinkronisasi otomatis tabel `material` <-> `kemasan_qr` (PostgreSQL).
 */

function getDefaultSectionGudang(string $kategori): string
{
    return match (trim($kategori)) {
        'Perpipaan'         => 'Section B1 - Zona Pipa',
        'Irigasi'           => 'Section A1 - Rak Irigasi',
        'Elektrikal'        => 'Section D1 - Rak Elektrikal',
        'Kontrol & Otomasi' => 'Section C1 - Lemari Kontrol',
        default             => 'Section G1 - Gudang Utama',
    };
}

function createInitialKemasanQr(
    PDO $pdo,
    string $idMaterial,
    string $kategori,
    int $qtyStok,
    ?string $sectionGudang = null
): ?string {
    if ($qtyStok <= 0 || trim($idMaterial) === '') {
        return null;
    }

    $idMaterial = strtoupper(trim($idMaterial));
    $section    = trim((string)$sectionGudang) !== ''
        ? substr(trim((string)$sectionGudang), 0, 50)
        : getDefaultSectionGudang($kategori);

    // Cari nomor urut berikutnya untuk kode QR format QR-MAT-XXX-01
    $stmtSeq = $pdo->prepare("
        SELECT COUNT(*)
        FROM kemasan_qr
        WHERE id_material = :id_mat
    ");
    $stmtSeq->execute([':id_mat' => $idMaterial]);
    $seq = (int)$stmtSeq->fetchColumn() + 1;

    $stmtExists = $pdo->prepare("SELECT 1 FROM kemasan_qr WHERE kode_qr = :qr LIMIT 1");
    do {
        $kodeQr = sprintf('QR-%s-%02d', $idMaterial, $seq);
        $stmtExists->execute([':qr' => $kodeQr]);
        $exists = (bool)$stmtExists->fetchColumn();
        if ($exists) {
            $seq++;
        }
    } while ($exists);

    $noBatch = sprintf('BATCH-%s-AUTO', date('Y'));

    $stmtIns = $pdo->prepare("
        INSERT INTO kemasan_qr (kode_qr, id_material, section_gudang, no_batch, qty_awal, qty_sisa, tgl_masuk, status_kemasan)
        VALUES (:qr, :id_mat, :section, :batch, :awal, :sisa, CURRENT_DATE, 'Tersedia')
        ON CONFLICT (kode_qr) DO NOTHING
    ");
    $stmtIns->execute([
        ':qr'      => $kodeQr,
        ':id_mat'  => $idMaterial,
        ':section' => $section,
        ':batch'   => $noBatch,
        ':awal'    => $qtyStok,
        ':sisa'    => $qtyStok,
    ]);

    return $kodeQr;
}

/**
 * Sinkronisasi otomatis:
 * 1) Buatkan 1 entri `kemasan_qr` awal untuk setiap material aktif (`total_stok > 0`)
 *    yang belum memiliki baris `kemasan_qr` aktif (`qty_sisa > 0`).
 * 2) Jika admin melakukan restock pada `material.total_stok` lewat halaman Edit Material
 *    sehingga `total_stok` melebihi total `qty_sisa` kemasan QR aktifnya, tambahkan selisihnya
 *    ke kemasan QR terbaru agar stok yang baru ditambah langsung tersedia untuk Barang Keluar.
 */
function syncMissingKemasanQr(PDO $pdo): int
{
    $activeMats = $pdo->query("
        SELECT m.id_material, m.kategori, m.total_stok,
               COALESCE(SUM(k.qty_sisa), 0) AS total_qr_sisa
        FROM material m
        LEFT JOIN kemasan_qr k ON m.id_material = k.id_material
        WHERE m.total_stok > 0
          AND COALESCE(m.is_active, TRUE) = TRUE
        GROUP BY m.id_material, m.kategori, m.total_stok
        HAVING COALESCE(SUM(k.qty_sisa), 0) < m.total_stok
        ORDER BY m.id_material ASC
    ")->fetchAll();

    if (count($activeMats) === 0) {
        return 0;
    }

    $synced = 0;
    $manageTx = !$pdo->inTransaction();
    try {
        if ($manageTx) {
            $pdo->beginTransaction();
        }
        $stmtLatestQr = $pdo->prepare("
            SELECT kode_qr, qty_awal, qty_sisa
            FROM kemasan_qr
            WHERE id_material = :id_mat
            ORDER BY qty_sisa DESC, tgl_masuk DESC, kode_qr DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmtUpdQr = $pdo->prepare("
            UPDATE kemasan_qr
            SET qty_awal = :awal,
                qty_sisa = :sisa,
                status_kemasan = 'Tersedia'
            WHERE kode_qr = :qr
        ");

        foreach ($activeMats as $row) {
            $diff = (int)$row['total_stok'] - (int)$row['total_qr_sisa'];
            if ($diff <= 0) {
                continue;
            }
            $stmtLatestQr->execute([':id_mat' => $row['id_material']]);
            $existingQr = $stmtLatestQr->fetch();

            if ($existingQr) {
                $newSisa = (int)$existingQr['qty_sisa'] + $diff;
                $newAwal = max((int)$existingQr['qty_awal'], $newSisa);
                $stmtUpdQr->execute([
                    ':awal' => $newAwal,
                    ':sisa' => $newSisa,
                    ':qr'   => $existingQr['kode_qr'],
                ]);
                $synced++;
            } else {
                $qr = createInitialKemasanQr(
                    $pdo,
                    $row['id_material'],
                    $row['kategori'],
                    (int)$row['total_stok']
                );
                if ($qr !== null) {
                    $synced++;
                }
            }
        }
        if ($manageTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($manageTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        } else {
            throw $e;
        }
    }

    return $synced;
}

