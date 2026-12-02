<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/qr_helper.php';
require_once __DIR__ . '/../config/app_helpers.php';

ensureSchemaMigrationsOnce($pdo);

// Sinkronisasi otomatis material berstok > 0 yang belum memiliki entri kemasan_qr
syncMissingKemasanQr($pdo);

$isApprover = isApproverAdmin();

include __DIR__ . '/../layout/header.php';

// Katalog Material Aktif + Lokasi Rak QR dari PostgreSQL untuk lookup cepat hasil scan
$catalogRows = $pdo->query("
    SELECT m.id_material, m.nama_material, m.kategori, m.merek, m.spesifikasi_teknis,
           m.total_stok, m.batas_minimum, m.satuan, m.gambar, m.foto_data,
           (
               SELECT k.section_gudang
               FROM kemasan_qr k
               WHERE k.id_material = m.id_material
               ORDER BY k.qty_sisa DESC, k.tgl_masuk DESC
               LIMIT 1
           ) AS lokasi_rak,
           (
               SELECT k.kode_qr
               FROM kemasan_qr k
               WHERE k.id_material = m.id_material AND k.qty_sisa > 0
               ORDER BY k.qty_sisa DESC, k.tgl_masuk DESC
               LIMIT 1
           ) AS kode_qr_aktif
    FROM material m
    WHERE COALESCE(m.is_active, TRUE) = TRUE
    ORDER BY m.id_material ASC
")->fetchAll();

// Peta tambahan berdasarkan kode_qr kemasan aktif agar scan kode QR rak (QR-SEC-...) juga langsung cocok
$qrBatchRows = $pdo->query("
    SELECT k.kode_qr, k.section_gudang, k.qty_sisa, k.status_kemasan,
           m.id_material, m.nama_material, m.kategori, m.merek, m.spesifikasi_teknis,
           m.total_stok, m.batas_minimum, m.satuan, m.gambar, m.foto_data
    FROM kemasan_qr k
    JOIN material m ON k.id_material = m.id_material
    WHERE COALESCE(m.is_active, TRUE) = TRUE
    ORDER BY k.kode_qr ASC
")->fetchAll();

$resolveMaterialImage = function (?string $rawPath, ?string $fotoData = null): string {
    return resolveMaterialImageSrc($rawPath, $fotoData, __DIR__ . '/..');
};

$scanLookup = [];
foreach ($catalogRows as $c) {
    $key = strtoupper($c['id_material']);
    $scanLookup[$key] = [
        'id_material'        => $c['id_material'],
        'nama_material'      => $c['nama_material'],
        'kategori'           => $c['kategori'],
        'merek'              => $c['merek'] ?: 'Standard',
        'spesifikasi_teknis' => $c['spesifikasi_teknis'] ?: 'Material konstruksi terverifikasi gudang',
        'total_stok'         => (int)$c['total_stok'],
        'batas_minimum'      => (int)$c['batas_minimum'],
        'satuan'             => $c['satuan'],
        'lokasi_rak'         => $c['lokasi_rak'] ?: 'Gudang Utama',
        'kode_qr'            => $c['kode_qr_aktif'] ?: '',
        'gambar'             => $resolveMaterialImage($c['gambar'] ?? null, $c['foto_data'] ?? null),
    ];
}
foreach ($qrBatchRows as $qb) {
    $qrKey = strtoupper($qb['kode_qr']);
    $scanLookup[$qrKey] = [
        'id_material'        => $qb['id_material'],
        'nama_material'      => $qb['nama_material'],
        'kategori'           => $qb['kategori'],
        'merek'              => $qb['merek'] ?: 'Standard',
        'spesifikasi_teknis' => $qb['spesifikasi_teknis'] ?: 'Material konstruksi terverifikasi gudang',
        'total_stok'         => (int)$qb['total_stok'],
        'batas_minimum'      => (int)$qb['batas_minimum'],
        'satuan'             => $qb['satuan'],
        'lokasi_rak'         => $qb['section_gudang'] ?: 'Gudang Utama',
        'kode_qr'            => $qb['kode_qr'],
        'gambar'             => $resolveMaterialImage($qb['gambar'] ?? null, $qb['foto_data'] ?? null),
    ];
}

$placeholderLogo = file_exists(__DIR__ . '/../assets/logo-tri-arta.png')
    ? '/assets/logo-tri-arta.png'
    : (file_exists(__DIR__ . '/../assets/logo-tri-arta.jpg') ? '/assets/logo-tri-arta.jpg' : '');

// Ringkasan 5 transaksi barang keluar terbaru untuk panel aktivitas desktop (> 900px)
$recentTransaksi = $pdo->query("
    SELECT bk.id_keluar, bk.tgl_keluar, bk.status_approval, bk.tujuan_keperluan,
           p.no_kontrak, p.nama_proyek,
           sp.nama AS nama_pemohon,
           COALESCE(SUM(dk.qty_keluar), 0) AS total_qty,
           COUNT(dk.id_detail_keluar) AS jumlah_item_qr
    FROM barang_keluar bk
    JOIN proyek p ON bk.id_proyek = p.id_proyek
    JOIN staf sp ON bk.id_staf_pemohon = sp.id_staf
    LEFT JOIN detail_keluar dk ON bk.id_keluar = dk.id_keluar
    GROUP BY bk.id_keluar, bk.tgl_keluar, bk.status_approval, bk.tujuan_keperluan,
             p.no_kontrak, p.nama_proyek, sp.nama
    ORDER BY
        CASE WHEN bk.status_approval = 'Pending Approval' THEN 0 ELSE 1 END ASC,
        bk.tgl_keluar DESC,
        bk.id_keluar DESC
    LIMIT 5
")->fetchAll();
?>

<style>
    /* Area Aksi Scanner QR Desktop (> 900px — Tetap Presisi & Simetris) */
    .scanner-stage-card {
        border-radius: 20px;
        padding: 1.55rem 1.7rem;
    }
    .qr-center-stage {
        flex: 1;
        min-height: 290px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 34px 28px;
        margin-top: 16px;
        border-radius: 18px;
        background: linear-gradient(145deg, rgba(255, 255, 255, 0.68) 0%, rgba(232, 241, 252, 0.58) 100%);
        border: 1.5px solid rgba(13, 85, 155, 0.16);
    }
    .recent-activity-card {
        border-radius: 20px;
        overflow: hidden;
    }
    .recent-activity-head {
        padding: 1.05rem 1.45rem;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        flex-wrap: wrap;
        border-bottom: 1px solid rgba(13, 85, 155, 0.14);
        background: linear-gradient(90deg, rgba(228, 238, 250, 0.72) 0%, rgba(253, 244, 234, 0.72) 100%);
    }
    .qr-center-icon {
        width: 54px;
        height: 54px;
        border-radius: 15px;
        background: linear-gradient(135deg, rgba(6, 42, 78, 0.1) 0%, rgba(243, 130, 24, 0.14) 100%);
        border: 1px solid rgba(13, 85, 155, 0.18);
        color: var(--ta-navy);
        font-size: 1.65rem;
        display: flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 12px;
        box-shadow: 0 6px 16px rgba(6, 42, 78, 0.08);
    }
    .qr-action-stack {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 14px;
        width: 100%;
        max-width: 310px;
    }
    .btn-qr-camera-primary {
        width: 100%;
        background: linear-gradient(135deg, #062A4E, #0D559B);
        color: #FFFFFF;
        border: none;
        border-radius: 14px;
        padding: 15px 28px;
        font-size: 15.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.6rem;
        cursor: pointer;
        box-shadow: 0 8px 18px rgba(13, 85, 155, 0.22);
        transition: transform 0.16s ease, box-shadow 0.16s ease, filter 0.16s ease;
    }
    .btn-qr-camera-primary:hover {
        color: #FFFFFF;
        transform: translateY(-1px);
        box-shadow: 0 12px 24px rgba(13, 85, 155, 0.28);
        filter: brightness(1.06);
    }
    .btn-qr-file-glass {
        width: 100%;
        border: 1.5px solid #0D559B;
        color: #062A4E;
        background: rgba(255, 255, 255, 0.88);
        backdrop-filter: blur(6px);
        border-radius: 14px;
        padding: 15px 28px;
        font-size: 15.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.6rem;
        cursor: pointer;
        transition: all 0.16s ease;
    }
    .btn-qr-file-glass:hover {
        background: rgba(232, 242, 253, 0.96);
        border-color: #062A4E;
        color: #062A4E;
        transform: translateY(-1px);
        box-shadow: 0 8px 18px rgba(6, 42, 78, 0.1);
    }
    .sim-chip-btn {
        border: 1px solid rgba(13, 85, 155, 0.16);
        background: linear-gradient(145deg, rgba(242, 247, 253, 0.88) 0%, rgba(253, 246, 238, 0.88) 100%);
        border-radius: 11px;
        padding: 0.52rem 0.8rem;
        text-align: left;
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.6rem;
        transition: all 0.15s ease;
        cursor: pointer;
    }
    .sim-chip-btn:hover {
        border-color: var(--ta-orange);
        background: linear-gradient(145deg, rgba(235, 244, 253, 0.96) 0%, rgba(254, 240, 224, 0.96) 100%);
        transform: translateY(-1px);
    }

    /* ============================================================
       POP-UP MODAL KAMERA SCANNER DESKTOP (#cameraScannerModal)
       ============================================================ */
    .cam-modal-content {
        border-radius: 22px !important;
        overflow: hidden;
    }
    .cam-viewport-shell {
        width: 100%;
        min-height: 300px;
        border-radius: 16px;
        overflow: hidden;
        background: #07192D;
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    #qr-reader-popup video {
        width: 100% !important;
        border-radius: 16px;
        object-fit: cover;
        display: block;
    }
    .cam-overlay-state {
        position: absolute;
        inset: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 1.5rem;
        text-align: center;
        color: #E2E8F0;
        background: rgba(7, 25, 45, 0.86);
        z-index: 4;
    }
    .cam-engine-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.45rem;
        font-size: 12.5px;
        font-weight: 600;
        color: var(--ta-navy);
        background: linear-gradient(90deg, rgba(223, 234, 246, 0.85), rgba(252, 238, 224, 0.85));
        border: 1px solid rgba(13, 85, 155, 0.16);
        border-radius: 999px;
        padding: 6px 14px;
    }

    /* ============================================================
       FULL-SCREEN GOPAY/QRIS MOBILE CAMERA SCANNER (<= 900px)
       ============================================================ */
    .mobile-qris-scanner {
        display: none;
    }
    @media (max-width: 900px) {
        /* Sembunyikan chrome standar pada halaman scanner mobile agar full-screen 100dvh */
        #mobileTopAppBar,
        #mobileBottomNav,
        .scanner-desktop-header,
        .scanner-desktop-main,
        .content-area > footer {
            display: none !important;
        }
        .content-area {
            padding-bottom: 0 !important;
            background: #051120 !important;
        }

        .mobile-qris-scanner {
            display: flex;
            flex-direction: column;
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100vh;
            height: 100dvh;
            z-index: 1050;
            background: #051120;
            overflow: hidden;
            color: #FFFFFF;
        }
        .qris-video-layer {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            overflow: hidden;
            background: radial-gradient(circle at center, #0C2542 0%, #040E1B 100%);
        }
        #qr-reader-mobile-full {
            width: 100% !important;
            height: 100% !important;
            border: none !important;
        }
        #qr-reader-mobile-full video {
            width: 100% !important;
            height: 100% !important;
            object-fit: cover !important;
            display: block;
        }
        /* Sembunyikan elemen shaded default bawaan html5-qrcode agar pakai bingkai QRIS kustom kita */
        #qr-reader-mobile-full #qr-shaded-region {
            display: none !important;
        }

        /* Top Bar Mengambang (Safe-Area Notch) */
        .qris-top-bar {
            position: relative;
            z-index: 6;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-top: calc(14px + env(safe-area-inset-top));
            padding-bottom: 12px;
            padding-left: calc(16px + env(safe-area-inset-left));
            padding-right: calc(16px + env(safe-area-inset-right));
            background: linear-gradient(180deg, rgba(4, 14, 27, 0.78) 0%, rgba(4, 14, 27, 0) 100%);
        }
        .qris-round-btn {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, 0.25);
            background: rgba(6, 22, 42, 0.62);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            color: #FFFFFF;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            cursor: pointer;
            flex-shrink: 0;
            transition: background-color 0.15s ease, transform 0.12s ease;
        }
        .qris-round-btn:active {
            transform: scale(0.94);
        }
        .qris-round-btn.torch-on {
            background: #F38218;
            border-color: #FDBA74;
            color: #FFFFFF;
            box-shadow: 0 0 16px rgba(243, 130, 24, 0.55);
        }
        .qris-top-title {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 7px 14px;
            border-radius: 999px;
            background: rgba(6, 22, 42, 0.58);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.18);
            font-size: 13.5px;
            font-weight: 700;
            letter-spacing: 0.01em;
            color: #FFFFFF;
            max-width: 64vw;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .qris-top-title img {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: #FFFFFF;
            padding: 1px;
        }

        /* Area Viewfinder Tengah dengan Scrim Gelap & 4 Siku QRIS */
        .qris-stage-center {
            position: relative;
            z-index: 4;
            flex: 1 1 auto;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 12px 20px;
            pointer-events: none;
        }
        .qris-frame-box {
            position: relative;
            width: min(70vw, 258px);
            height: min(70vw, 258px);
            border-radius: 22px;
            box-shadow: 0 0 0 9999px rgba(4, 15, 29, 0.62);
            border: 1px solid rgba(255, 255, 255, 0.14);
            overflow: visible;
        }
        .qris-corner {
            position: absolute;
            width: 34px;
            height: 34px;
            border-color: #FFFFFF;
            border-style: solid;
            pointer-events: none;
        }
        .qris-corner.tl { top: -3px; left: -3px; border-width: 4px 0 0 4px; border-top-left-radius: 22px; border-color: #38BDF8; }
        .qris-corner.tr { top: -3px; right: -3px; border-width: 4px 4px 0 0; border-top-right-radius: 22px; border-color: #F38218; }
        .qris-corner.bl { bottom: -3px; left: -3px; border-width: 0 0 4px 4px; border-bottom-left-radius: 22px; border-color: #F38218; }
        .qris-corner.br { bottom: -3px; right: -3px; border-width: 0 4px 4px 0; border-bottom-right-radius: 22px; border-color: #38BDF8; }

        .qris-laser-line {
            position: absolute;
            left: 14px;
            right: 14px;
            height: 2.5px;
            border-radius: 999px;
            background: linear-gradient(90deg, rgba(56, 189, 248, 0) 0%, #38BDF8 30%, #F38218 70%, rgba(243, 130, 24, 0) 100%);
            box-shadow: 0 0 12px rgba(56, 189, 248, 0.85), 0 0 16px rgba(243, 130, 24, 0.6);
            animation: qrisLaserSweep 2.2s ease-in-out infinite;
        }
        @keyframes qrisLaserSweep {
            0%   { top: 14px; opacity: 0.35; }
            15%  { opacity: 1; }
            50%  { top: calc(100% - 16px); opacity: 1; }
            85%  { opacity: 1; }
            100% { top: 14px; opacity: 0.35; }
        }
        .qris-hint-pill {
            margin-top: 18px;
            padding: 6px 14px;
            border-radius: 999px;
            background: rgba(6, 22, 42, 0.72);
            border: 1px solid rgba(255, 255, 255, 0.16);
            color: #E2E8F0;
            font-size: 12.5px;
            font-weight: 500;
            text-align: center;
            max-width: 88vw;
        }

        /* Overlay Status Kamera Loading / Error di Mobile */
        .qris-cam-state {
            position: absolute;
            inset: 0;
            z-index: 5;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px;
            text-align: center;
            background: rgba(5, 17, 32, 0.86);
            color: #F1F5F9;
        }
        .qris-cam-state.d-none {
            display: none !important;
        }

        /* Floating Toast Feedback Mobile */
        .qris-toast {
            position: fixed;
            left: 50%;
            top: calc(70px + env(safe-area-inset-top));
            transform: translateX(-50%);
            z-index: 1058;
            padding: 8px 15px;
            border-radius: 999px;
            background: rgba(6, 42, 78, 0.94);
            border: 1px solid rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
            font-size: 12.5px;
            font-weight: 600;
            max-width: calc(100vw - 28px);
            text-align: center;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
        }

        /* Widget Bawah Mengambang ala GoPay QRIS */
        .qris-bottom-dock {
            position: relative;
            z-index: 6;
            padding: 14px calc(16px + env(safe-area-inset-right)) calc(18px + env(safe-area-inset-bottom)) calc(16px + env(safe-area-inset-left));
            background: linear-gradient(0deg, rgba(4, 14, 27, 0.94) 0%, rgba(4, 14, 27, 0.72) 72%, rgba(4, 14, 27, 0) 100%);
        }
        .qris-dock-card {
            max-width: 440px;
            margin: 0 auto;
            background: rgba(15, 35, 62, 0.86);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border: 1px solid rgba(255, 255, 255, 0.16);
            border-radius: 20px;
            padding: 12px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.35);
        }
        .qris-dock-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }
        .qris-dock-btn {
            min-height: 48px;
            padding: 10px 12px;
            border-radius: 14px;
            border: 1px solid rgba(255, 255, 255, 0.18);
            background: rgba(255, 255, 255, 0.12);
            color: #FFFFFF;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            cursor: pointer;
            text-decoration: none;
            transition: background-color 0.15s ease, transform 0.12s ease;
        }
        .qris-dock-btn:active {
            transform: scale(0.97);
            background: rgba(255, 255, 255, 0.22);
        }
        .qris-dock-btn.primary-orange {
            background: linear-gradient(135deg, #F38218 0%, #D96B0B 100%);
            border-color: rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
        }
        .qris-dock-btn i {
            font-size: 1.05rem;
            flex-shrink: 0;
        }
    }

    @media (max-width: 340px) {
        .qris-dock-btn {
            font-size: 11.5px;
            padding: 9px 8px;
            gap: 5px;
        }
    }

    /* ============================================================
       PREMIUM POP-UP CARD DETAIL MODAL (#scanResultModal)
       ============================================================ */
    .scan-premium-modal {
        border-radius: 26px !important;
        box-shadow: 0 28px 70px rgba(6, 42, 78, 0.25), 0 6px 20px rgba(6, 42, 78, 0.08) !important;
        overflow: hidden;
        position: relative;
    }
    .scan-modal-close {
        position: absolute;
        top: 14px;
        right: 14px;
        z-index: 10;
        width: 34px;
        height: 34px;
        border-radius: 999px;
        border: 1px solid rgba(6, 42, 78, 0.08);
        background: rgba(255, 255, 255, 0.92);
        backdrop-filter: blur(6px);
        color: var(--ta-navy);
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 0.15s ease;
        box-shadow: 0 4px 12px rgba(6, 42, 78, 0.08);
    }
    .scan-modal-close:hover {
        background: var(--ta-navy);
        color: #FFFFFF;
        transform: rotate(90deg);
    }
    .scan-hero-stage {
        height: 235px;
        background:
            radial-gradient(circle at 85% 20%, rgba(243, 130, 24, 0.12) 0%, transparent 45%),
            linear-gradient(155deg, #E8F0FA 0%, #F7E8D8 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 1.5rem;
        position: relative;
        overflow: hidden;
    }
    .scan-hero-stage.has-photo {
        padding: 0;
        background: #0F172A;
    }
    .scan-hero-photo {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }
    .scan-hero-visual {
        width: 162px;
        height: 152px;
        border-radius: 24px;
        background: linear-gradient(145deg, rgba(240, 246, 253, 0.9) 0%, rgba(253, 245, 237, 0.9) 100%);
        border: 1px solid rgba(13, 85, 155, 0.14);
        box-shadow: 0 16px 32px rgba(6, 42, 78, 0.1);
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 1.15rem;
        position: relative;
    }
    .scan-hero-visual img {
        max-width: 100%;
        max-height: 82px;
        object-fit: contain;
    }
    .scan-hero-verified {
        position: absolute;
        bottom: 14px;
        left: 16px;
        background: rgba(244, 248, 253, 0.94);
        backdrop-filter: blur(6px);
        border: 1px solid rgba(19, 94, 56, 0.18);
        color: var(--ta-green);
        font-size: 12px;
        font-weight: 700;
        padding: 4px 11px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        box-shadow: 0 4px 12px rgba(6, 42, 78, 0.08);
    }
    .scan-detail-body {
        padding: 1.45rem 1.65rem 1.2rem;
    }
    .scan-brand-eyebrow {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: var(--ta-blue);
        margin-bottom: 0.25rem;
    }
    .scan-product-title {
        font-size: 1.38rem;
        font-weight: 700;
        color: var(--ta-navy);
        line-height: 1.25;
        letter-spacing: -0.02em;
        margin: 0;
    }
    .scan-product-spec {
        font-size: 13.5px;
        color: var(--text-muted);
        margin-top: 0.35rem;
        line-height: 1.45;
    }
    .scan-detail-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.65rem;
        margin-top: 1.15rem;
    }
    .scan-spec-tile {
        background: linear-gradient(145deg, rgba(228, 238, 249, 0.65) 0%, rgba(252, 241, 229, 0.65) 100%);
        border: 1px solid rgba(13, 85, 155, 0.14);
        border-radius: 14px;
        padding: 0.72rem 0.85rem;
    }
    .scan-spec-lbl {
        font-size: 11.5px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #475569;
        margin-bottom: 4px;
        display: flex;
        align-items: center;
        gap: 5px;
    }
    .scan-spec-val {
        font-size: 14px;
        font-weight: 700;
        color: var(--ta-navy);
        line-height: 1.3;
        word-break: break-word;
    }
    .scan-action-footer {
        padding: 0.2rem 1.65rem 1.65rem;
        display: flex;
        flex-direction: column;
        gap: 0.6rem;
    }
    .btn-scan-navy {
        width: 100%;
        border: none;
        border-radius: 14px;
        padding: 0.8rem 1.15rem;
        background: var(--ta-navy);
        color: #FFFFFF;
        font-size: 14.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        text-decoration: none;
        transition: all 0.16s ease;
        box-shadow: 0 8px 20px rgba(6, 42, 78, 0.18);
    }
    .btn-scan-navy:hover {
        background: var(--ta-blue);
        color: #FFFFFF;
        transform: translateY(-1px);
    }
    .btn-scan-orange {
        width: 100%;
        border: none;
        border-radius: 14px;
        padding: 0.8rem 1.15rem;
        background: var(--ta-orange);
        color: #FFFFFF;
        font-size: 14.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        text-decoration: none;
        transition: all 0.16s ease;
        box-shadow: 0 8px 20px rgba(243, 130, 24, 0.22);
    }
    .btn-scan-orange:hover {
        background: #DD700C;
        color: #FFFFFF;
        transform: translateY(-1px);
    }
</style>

<!-- =================================================================
     1. FULL-SCREEN GOPAY/QRIS MOBILE CAMERA VIEW (Aktif pada <= 900px)
     ================================================================= -->
<section id="mobileQrisScanner" class="mobile-qris-scanner" aria-label="Full-Screen Kamera Scan QR">
    <div class="qris-video-layer">
        <div id="qr-reader-mobile-full"></div>
    </div>

    <!-- Loading / Error State Overlay -->
    <div id="qrisCamStateOverlay" class="qris-cam-state">
        <div class="spinner-border text-light mb-3" role="status" style="width: 2.3rem; height: 2.3rem;"></div>
        <div class="fw-bold mb-1" style="font-size: 15px;">Mengaktifkan Kamera Belakang...</div>
        <div style="font-size: 13px; opacity: 0.82; max-width: 300px;">Izinkan akses kamera pada browser untuk memindai label QR material</div>
    </div>

    <!-- Toast Notifikasi Ringkas -->
    <div id="qrisMobileToast" class="qris-toast d-none"></div>

    <!-- Top Floating Bar (Safe-Area Notch) -->
    <div class="qris-top-bar">
        <button type="button" id="btnQrisClose" class="qris-round-btn" aria-label="Tutup scanner">
            <i class="bi bi-x-lg"></i>
        </button>
        <div class="qris-top-title">
            <img src="/favicon.png" alt="TA">
            <span>Tri Arta Scan QR</span>
        </div>
        <button type="button" id="btnQrisTorch" class="qris-round-btn" aria-label="Nyalakan / matikan flash kamera">
            <i class="bi bi-lightning-charge-fill"></i>
        </button>
    </div>

    <!-- Center QRIS Square Viewfinder -->
    <div class="qris-stage-center">
        <div class="qris-frame-box">
            <span class="qris-corner tl"></span>
            <span class="qris-corner tr"></span>
            <span class="qris-corner bl"></span>
            <span class="qris-corner br"></span>
            <span class="qris-laser-line"></span>
        </div>
        <div class="qris-hint-pill">Arahkan kamera ke stiker QR material gudang</div>
    </div>

    <!-- Floating Bottom Action Widget -->
    <div class="qris-bottom-dock">
        <div class="qris-dock-card">
            <div class="qris-dock-grid">
                <button type="button" id="btnQrisGallery" class="qris-dock-btn">
                    <i class="bi bi-images"></i>
                    <span>Scan Galeri</span>
                </button>
                <button type="button" id="btnQrisManual" class="qris-dock-btn primary-orange">
                    <i class="bi bi-keyboard-fill"></i>
                    <span>Input Manual</span>
                </button>
            </div>
        </div>
    </div>
</section>

<!-- =================================================================
     2. TAMPILAN DESKTOP (> 900px — Tri Arta Smart QR Scanner Utuh)
     ================================================================= -->
<header class="saas-topbar scanner-desktop-header">
    <div>
        <h1 class="saas-title">Scan &amp; Barang Keluar</h1>
        <div class="text-muted" style="font-size: 14px;">Pindai label QR material melalui kamera atau gambar untuk cek stok cepat, update gudang, &amp; catat barang keluar</div>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="/transaksi_qr/approval.php" class="btn-toolbar-white">
            <i class="bi bi-clipboard2-check"></i> Approval Barang Keluar
            <?php if (!empty($countPending) && (int)$countPending > 0): ?>
                <span class="badge-pill-red ms-1"><?= (int)$countPending ?></span>
            <?php endif; ?>
        </a>
        <a href="/barang/index.php" class="btn-toolbar-white">
            <i class="bi bi-qr-code"></i> Cetak QR Material
        </a>
        <a href="/transaksi_qr/create.php" class="btn-toolbar-orange">
            <i class="bi bi-plus-lg"></i> Input Barang Keluar
        </a>
    </div>
</header>

<main class="p-4 scanner-desktop-main">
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

    <!-- AREA AKSI SCANNER QR BERSIH (SIMETRIS, TANPA KOTAK PUTUS-PUTUS) -->
    <div class="row g-4 mb-4 align-items-stretch">
        <div class="col-lg-7 d-flex">
            <div class="scanner-stage-card w-100 h-100 d-flex flex-column">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-3">
                        <div class="prod-thumb" style="width: 44px; height: 44px; font-size: 1.25rem; color: var(--ta-blue);">
                            <i class="bi bi-qr-code-scan"></i>
                        </div>
                        <div>
                            <h2 class="mb-0 fw-bold" style="font-size: 1.12rem; color: var(--ta-navy);">Tri Arta Smart QR Scanner</h2>
                            <div class="col-micro-lbl mb-0">Identifikasi material instan melalui kamera live atau unggah foto QR</div>
                        </div>
                    </div>
                    <span class="badge-pill-soft" style="background: #ECFDF5; color: var(--ta-green);">
                        &#9679; Siap Memindai
                    </span>
                </div>

                <!-- Kotak Aksi Simetris di Tengah Card -->
                <div class="qr-center-stage">
                    <div class="qr-center-icon">
                        <i class="bi bi-qr-code-scan"></i>
                    </div>
                    <p class="mb-4 fw-medium" style="font-size: 14px; color: var(--text-muted); max-width: 380px;">
                        Pilih metode pemindaian untuk melihat detail stok dan aksi cepat gudang
                    </p>

                    <div class="qr-action-stack">
                        <button type="button" id="btnOpenCameraModal" class="btn-qr-camera-primary">
                            <i class="bi bi-camera-video-fill"></i>
                            <span>Scan Kamera QR</span>
                        </button>

                        <button type="button" id="btnScanImageFile" class="btn-qr-file-glass">
                            <i class="bi bi-image"></i>
                            <span>Scan dari File Gambar</span>
                        </button>
                    </div>

                    <!-- Feedback error/proses scan file gambar -->
                    <div id="qrScanFeedback" class="alert py-2 px-3 mt-3 mb-0 d-none w-100" style="max-width: 360px; border-radius: 12px; font-size: 13.5px;"></div>
                </div>
            </div>
        </div>

        <!-- Panel Pendamping: Cek Cepat SKU / Simulasi -->
        <div class="col-lg-5 d-flex">
            <div class="scanner-stage-card w-100 h-100 d-flex flex-column">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <div class="prod-thumb" style="width: 40px; height: 40px; font-size: 1.05rem; background: rgba(255, 243, 230, 0.9); color: var(--ta-orange); border-color: rgba(243, 130, 24, 0.32);">
                        <i class="bi bi-lightning-charge-fill"></i>
                    </div>
                    <div>
                        <div class="col-main-val" style="color: var(--ta-navy);">Lookup Cepat &amp; Simulasi QR</div>
                        <div class="col-micro-lbl mb-0">Ketik ID/Kode QR manual atau klik material untuk pratinjau cepat</div>
                    </div>
                </div>

                <form id="manualQrForm" class="d-flex gap-2 mb-3">
                    <input type="text" id="manualQrInput" class="form-control" style="font-size: 14px; border-radius: 10px;" placeholder="Ketik ID (MAT-001) atau Kode QR...">
                    <button type="submit" class="btn-toolbar-primary flex-shrink-0" style="border-radius: 10px;">
                        <i class="bi bi-search"></i> Cek
                    </button>
                </form>

                <div class="d-flex flex-column gap-2 flex-grow-1" style="max-height: 290px; overflow-y: auto; padding-right: 4px;">
                    <?php foreach (array_reverse($catalogRows) as $item):
                        $isLow = (int)$item['total_stok'] < (int)$item['batas_minimum'];
                        $simImg = $resolveMaterialImage($item['gambar'] ?? null, $item['foto_data'] ?? null);
                    ?>
                        <button type="button" class="sim-chip-btn" data-sim-qr="<?= htmlspecialchars($item['id_material']) ?>">
                            <div class="d-flex align-items-center gap-2 min-w-0">
                                <?php if ($simImg !== ''): ?>
                                    <img src="<?= htmlspecialchars($simImg) ?>" alt="<?= htmlspecialchars($item['nama_material']) ?>" style="width: 38px; height: 38px; object-fit: cover; border-radius: 8px; border: 1px solid #D8E2EC; flex-shrink: 0;">
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <div class="col-main-val text-truncate" style="font-size: 14px; color: var(--ta-navy);">
                                        <?= htmlspecialchars($item['nama_material']) ?>
                                    </div>
                                    <div class="col-micro-lbl mb-0">
                                        <strong style="color: var(--ta-blue);"><?= htmlspecialchars($item['id_material']) ?></strong>
                                        <?php if (!empty($item['kode_qr_aktif'])): ?>
                                            &bull; <span><?= htmlspecialchars($item['kode_qr_aktif']) ?></span>
                                        <?php endif; ?>
                                        &bull; <?= htmlspecialchars($item['lokasi_rak'] ?: 'Gudang Utama') ?>
                                    </div>
                                </div>
                            </div>
                            <span class="badge-pill-soft flex-shrink-0" style="<?= $isLow ? 'background: #FFF7ED; color: var(--ta-orange);' : 'background: #ECFDF5; color: var(--ta-green);' ?>">
                                <?= (int)$item['total_stok'] . ' ' . htmlspecialchars($item['satuan']) ?>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- PANEL RINGKAS AKTIVITAS TERAKHIR KHUSUS DESKTOP (> 900px) -->
    <section class="dribbble-list recent-activity-card" aria-label="Aktivitas Barang Keluar dan Pemindaian Terakhir">
        <div class="recent-activity-head">
            <div class="d-flex align-items-center gap-3">
                <div class="prod-thumb" style="width: 40px; height: 40px; font-size: 1.08rem; background: rgba(255, 247, 237, 0.92); color: var(--ta-orange); border-color: rgba(243, 130, 24, 0.3);">
                    <i class="bi bi-clock-history"></i>
                </div>
                <div>
                    <h2 class="mb-0 fw-bold" style="font-size: 1.02rem; color: var(--ta-navy);">Aktivitas Barang Keluar &amp; Pemindaian Terakhir</h2>
                    <div class="col-micro-lbl mb-0">5 transaksi barang keluar terbaru beserta status persetujuan gudang</div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if (!empty($countPending) && (int)$countPending > 0): ?>
                    <span class="badge-pill-red py-1 px-2">
                        <?= (int)$countPending ?> Pending Approval
                    </span>
                <?php endif; ?>
                <a href="/transaksi_qr/approval.php" class="btn-toolbar-primary" style="font-size: 13px; padding: 0.42rem 0.9rem;">
                    <i class="bi bi-clipboard2-check"></i> Kelola Approval &rarr;
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <table class="dribbble-table">
                <thead>
                    <tr style="background: rgba(223, 234, 246, 0.48); border-bottom: 1px solid rgba(13, 85, 155, 0.12); color: var(--text-muted); text-transform: uppercase;">
                        <th class="py-2 px-3">No. Transaksi &amp; Tanggal</th>
                        <th class="py-2 px-3">Proyek Tujuan</th>
                        <th class="py-2 px-3">Pemohon &amp; Keperluan</th>
                        <th class="py-2 px-3">Jumlah Item</th>
                        <th class="py-2 px-3">Status Approval</th>
                        <th class="py-2 px-3 text-end">Tindakan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($recentTransaksi) === 0): ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">Belum ada aktivitas barang keluar yang tercatat.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($recentTransaksi as $rt):
                            $rtApproved = $rt['status_approval'] === 'Approved';
                            $rtPending  = $rt['status_approval'] === 'Pending Approval';
                            $rtBadge    = $rtApproved
                                ? 'background: #ECFDF5; color: #135E38;'
                                : ($rtPending ? 'background: #FFF7ED; color: #F38218;' : 'background: #FEF2F2; color: #DC2626;');
                        ?>
                        <tr>
                            <td style="white-space: nowrap;">
                                <div class="col-main-val" style="color: var(--ta-navy);"><?= htmlspecialchars($rt['id_keluar']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($rt['tgl_keluar']) ?></div>
                            </td>
                            <td>
                                <div class="col-main-val"><?= htmlspecialchars($rt['nama_proyek']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($rt['no_kontrak']) ?></div>
                            </td>
                            <td>
                                <div class="col-main-val"><?= htmlspecialchars($rt['nama_pemohon']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($rt['tujuan_keperluan']) ?></div>
                            </td>
                            <td style="white-space: nowrap;">
                                <span class="badge-pill-soft" style="background: #EFF6FF; color: var(--ta-blue);">
                                    <?= (int)$rt['jumlah_item_qr'] ?> QR (<?= (int)$rt['total_qty'] ?> unit)
                                </span>
                            </td>
                            <td style="white-space: nowrap;">
                                <span class="badge-pill-soft" style="<?= $rtBadge ?>">
                                    <?= htmlspecialchars($rt['status_approval']) ?>
                                </span>
                            </td>
                            <td class="text-end" style="white-space: nowrap;">
                                <a href="/transaksi_qr/approval.php<?= $rtPending ? '?status=' . urlencode('Pending Approval') : '' ?>" class="btn-toolbar-white" style="font-size: 12.5px; padding: 0.34rem 0.72rem;">
                                    <?= $rtPending ? 'Validasi' : 'Lihat Detail' ?> <i class="bi bi-arrow-right"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- Shared File Input & Hidden Decoder (Dipakai baik Desktop maupun Mobile Full-Screen QRIS) -->
<input type="file" id="qr-input-file" accept="image/*" hidden>
<div id="qr-file-decoder" style="display: none;"></div>

<!-- MODAL INPUT KODE MANUAL MOBILE (#mobileManualQrModal) -->
<div class="modal fade" id="mobileManualQrModal" tabindex="-1" aria-labelledby="mobileManualQrLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 440px;">
        <div class="modal-content rounded-4 overflow-hidden">
            <div class="px-4 pt-3 pb-2 d-flex align-items-center justify-content-between gap-2 border-bottom" style="border-color: rgba(13, 85, 155, 0.14) !important;">
                <div class="d-flex align-items-center gap-2">
                    <div class="prod-thumb" style="width: 36px; height: 36px; font-size: 1rem; color: var(--ta-orange); background: #FFF7ED; border-color: rgba(243, 130, 24, 0.3);">
                        <i class="bi bi-keyboard-fill"></i>
                    </div>
                    <div>
                        <h5 class="mb-0 fw-bold" id="mobileManualQrLabel" style="color: var(--ta-navy); font-size: 1rem;">Input Kode QR Manual</h5>
                        <div class="col-micro-lbl mb-0">Ketik ID Material (MAT-001) atau Kode QR</div>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body px-4 py-3">
                <form id="mobileManualQrForm" class="d-flex flex-column gap-2 mb-3">
                    <input type="text" id="mobileManualQrInput" class="form-control" placeholder="Contoh: MAT-001 atau QR-SEC-..." autocomplete="off" required>
                    <button type="submit" class="btn-toolbar-primary justify-content-center w-100">
                        <i class="bi bi-search"></i> Cari Material
                    </button>
                </form>

                <div class="col-micro-lbl fw-bold mb-2">Atau pilih cepat material gudang:</div>
                <div class="d-flex flex-column gap-2" style="max-height: 220px; overflow-y: auto;">
                    <?php foreach (array_slice(array_reverse($catalogRows), 0, 8) as $item): ?>
                        <button type="button" class="sim-chip-btn" data-sim-qr="<?= htmlspecialchars($item['id_material']) ?>">
                            <div class="min-w-0">
                                <div class="fw-bold text-truncate" style="font-size: 13.5px; color: var(--ta-navy);"><?= htmlspecialchars($item['nama_material']) ?></div>
                                <div class="col-micro-lbl mb-0"><?= htmlspecialchars($item['id_material']) ?> &bull; <?= htmlspecialchars($item['lokasi_rak'] ?: 'Gudang Utama') ?></div>
                            </div>
                            <span class="badge-pill-soft flex-shrink-0" style="background: #EFF6FF; color: var(--ta-blue);">
                                <?= (int)$item['total_stok'] . ' ' . htmlspecialchars($item['satuan']) ?>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- POP-UP MODAL KAMERA SCANNER LIVE DESKTOP (#cameraScannerModal) -->
<div class="modal fade" id="cameraScannerModal" tabindex="-1" aria-labelledby="cameraScannerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 520px;">
        <div class="modal-content rounded-4 cam-modal-content">
            <div class="px-4 pt-4 pb-2 d-flex align-items-center justify-content-between gap-2">
                <div class="d-flex align-items-center gap-2">
                    <div class="prod-thumb" style="width: 38px; height: 38px; font-size: 1.1rem; color: var(--ta-blue);">
                        <i class="bi bi-camera-video-fill"></i>
                    </div>
                    <div>
                        <h5 class="mb-0 fw-bold" id="cameraScannerModalLabel" style="color: var(--ta-navy); font-size: 1.08rem;">Scan Kamera QR</h5>
                        <div id="camModalSubStatus" class="col-micro-lbl mb-0">Mengaktifkan kamera perangkat...</div>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body px-4 pt-2 pb-4">
                <!-- Dropdown Pemilih Kamera (tampil otomatis bila device punya > 1 kamera) -->
                <div id="camSelectWrap" class="mb-3 d-none">
                    <label for="camDeviceSelect" class="form-label fw-semibold mb-1" style="font-size: 13px; color: var(--ta-navy);">
                        <i class="bi bi-camera me-1"></i>Pilih Kamera
                    </label>
                    <select id="camDeviceSelect" class="form-select form-select-sm" style="font-size: 13.5px; border-radius: 10px;"></select>
                </div>

                <!-- Viewfinder Kamera Live -->
                <div class="cam-viewport-shell mb-3">
                    <div id="qr-reader-popup" style="width: 100%; border-radius: 16px; overflow: hidden;"></div>
                    <div id="camOverlayState" class="cam-overlay-state">
                        <div class="spinner-border text-light mb-2" role="status" style="width: 2rem; height: 2rem;"></div>
                        <div class="fw-semibold" style="font-size: 14px;">Meminta izin kamera...</div>
                        <div style="font-size: 12.5px; opacity: 0.8;">Pastikan browser diizinkan mengakses kamera perangkat Anda</div>
                    </div>
                </div>

                <div class="text-center">
                    <span class="cam-engine-badge">
                        <i class="bi bi-shield-check" style="color: var(--ta-orange);"></i>
                        <span>Tri Arta Smart QR Engine &bull; Arahkan kamera ke stiker QR material</span>
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- POP-UP CARD DETAIL MATERIAL PREMIUM (#scanResultModal) -->
<div class="modal fade" id="scanResultModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 440px;">
        <div class="modal-content scan-premium-modal">
            <button type="button" class="scan-modal-close" data-bs-dismiss="modal" aria-label="Tutup">
                <i class="bi bi-x-lg" style="font-size: 0.85rem;"></i>
            </button>

            <div class="scan-hero-stage" id="scanHeroStage">
                <img id="scanHeroPhoto" class="scan-hero-photo d-none" src="" alt="Foto Material">
                <div class="scan-hero-visual" id="scanHeroFallback">
                    <?php if ($placeholderLogo !== ''): ?>
                        <img src="<?= htmlspecialchars($placeholderLogo) ?>" alt="Material PT Tri Arta Konstruksi">
                    <?php else: ?>
                        <i class="bi bi-box-seam" style="font-size: 3.4rem; color: var(--ta-navy);"></i>
                    <?php endif; ?>
                    <span class="badge-pill-soft mt-2" id="scanHeroTag" style="background: #EFF6FF; color: var(--ta-blue); font-size: 11.5px;">
                        QR MATERIAL
                    </span>
                </div>
                <span class="scan-hero-verified" id="scanVerifiedBadge">
                    <i class="bi bi-patch-check-fill"></i> Terverifikasi Gudang
                </span>
            </div>

            <div class="scan-detail-body">
                <div class="scan-brand-eyebrow" id="scanBrandEyebrow">Merek Material</div>
                <h3 class="scan-product-title" id="scanMaterialName">Sprinkler Rotor</h3>
                <div class="scan-product-spec" id="scanMaterialSpec">Spesifikasi teknis material konstruksi</div>

                <div class="scan-detail-grid">
                    <div class="scan-spec-tile">
                        <div class="scan-spec-lbl"><i class="bi bi-upc-scan"></i> SKU / ID</div>
                        <div class="scan-spec-val" id="scanSku">MAT-001</div>
                    </div>
                    <div class="scan-spec-tile">
                        <div class="scan-spec-lbl"><i class="bi bi-tag"></i> Kategori</div>
                        <div class="scan-spec-val" id="scanCategory">Irigasi</div>
                    </div>
                    <div class="scan-spec-tile">
                        <div class="scan-spec-lbl"><i class="bi bi-boxes"></i> Total Stok</div>
                        <div class="scan-spec-val d-flex align-items-center gap-1 flex-wrap" id="scanStockWrap">
                            <span id="scanStockVal">0 Unit</span>
                            <span id="scanStockBadge" class="badge-pill-soft">Aman</span>
                        </div>
                    </div>
                    <div class="scan-spec-tile">
                        <div class="scan-spec-lbl"><i class="bi bi-geo-alt"></i> Lokasi Rak</div>
                        <div class="scan-spec-val" id="scanRack">Section A1</div>
                    </div>
                </div>
            </div>

            <div class="scan-action-footer">
                <?php if ($isApprover): ?>
                    <a href="/barang/index.php" id="scanBtnUpdate" class="btn-scan-navy">
                        <i class="bi bi-pencil-square"></i> Update Stok Gudang
                    </a>
                <?php endif; ?>
                <a href="/transaksi_qr/create.php" id="scanBtnOut" class="btn-scan-orange">
                    <i class="bi bi-box-arrow-up-right"></i> Catat Keluar
                </a>
            </div>
        </div>
    </div>
</div>

<script>
window.addEventListener('DOMContentLoaded', function () {
    const scanCatalog     = <?= json_encode($scanLookup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const resultModalEl   = document.getElementById('scanResultModal');
    const camModalEl      = document.getElementById('cameraScannerModal');
    const mobileManEl     = document.getElementById('mobileManualQrModal');
    const btnOpenCam      = document.getElementById('btnOpenCameraModal');
    const btnScanFile     = document.getElementById('btnScanImageFile');
    const fileInput       = document.getElementById('qr-input-file');
    const feedbackBox     = document.getElementById('qrScanFeedback');
    const camOverlay      = document.getElementById('camOverlayState');
    const camSubStatus    = document.getElementById('camModalSubStatus');
    const camSelectWrap   = document.getElementById('camSelectWrap');
    const camSelect       = document.getElementById('camDeviceSelect');

    // Elemen Mobile Full-Screen QRIS
    const qrisOverlay     = document.getElementById('qrisCamStateOverlay');
    const qrisToast       = document.getElementById('qrisMobileToast');
    const btnQrisClose    = document.getElementById('btnQrisClose');
    const btnQrisTorch    = document.getElementById('btnQrisTorch');
    const btnQrisGallery  = document.getElementById('btnQrisGallery');
    const btnQrisManual   = document.getElementById('btnQrisManual');

    if (!resultModalEl || !camModalEl || typeof bootstrap === 'undefined') return;

    const resultModal     = new bootstrap.Modal(resultModalEl);
    const cameraModal     = new bootstrap.Modal(camModalEl);
    const mobileManModal  = mobileManEl ? new bootstrap.Modal(mobileManEl) : null;

    let desktopQrCode     = null;
    let mobileQrCode      = null;
    let isStoppingDesktop = false;
    let isStoppingMobile  = false;
    let scanLock          = false;
    let activeCameraId    = null;
    let torchEnabled      = false;
    let toastTimer        = null;

    function isMobileScannerMode() {
        return window.innerWidth <= 900;
    }

    function showMobileToast(msg, ms) {
        if (!qrisToast) return;
        if (toastTimer) clearTimeout(toastTimer);
        qrisToast.textContent = msg;
        qrisToast.classList.remove('d-none');
        toastTimer = setTimeout(function () {
            qrisToast.classList.add('d-none');
        }, ms || 2600);
    }

    function showFeedback(type, message) {
        if (isMobileScannerMode()) {
            const plain = String(message || '').replace(/<[^>]+>/g, '');
            showMobileToast(plain, 3200);
            return;
        }
        if (!feedbackBox) return;
        feedbackBox.className = 'alert py-2 px-3 mt-3 mb-0 alert-' + type;
        feedbackBox.innerHTML = message;
        feedbackBox.classList.remove('d-none');
    }

    function hideFeedback() {
        if (feedbackBox) feedbackBox.classList.add('d-none');
    }

    function openDetailModal(rawCode) {
        const cleanCode = String(rawCode || '').trim();
        if (!cleanCode) return;

        const item = scanCatalog[cleanCode.toUpperCase()] || null;

        const elHeroStage = document.getElementById('scanHeroStage');
        const elHeroPhoto = document.getElementById('scanHeroPhoto');
        const elHeroFallb = document.getElementById('scanHeroFallback');
        const elEyebrow   = document.getElementById('scanBrandEyebrow');
        const elName      = document.getElementById('scanMaterialName');
        const elSpec      = document.getElementById('scanMaterialSpec');
        const elSku       = document.getElementById('scanSku');
        const elCat       = document.getElementById('scanCategory');
        const elStockVal  = document.getElementById('scanStockVal');
        const elStockBdg  = document.getElementById('scanStockBadge');
        const elRack      = document.getElementById('scanRack');
        const elHeroTag   = document.getElementById('scanHeroTag');
        const elVerified  = document.getElementById('scanVerifiedBadge');
        const btnUpdate   = document.getElementById('scanBtnUpdate');
        const btnOut      = document.getElementById('scanBtnOut');

        if (item) {
            if (item.gambar && elHeroPhoto && elHeroFallb && elHeroStage) {
                elHeroPhoto.src = item.gambar;
                elHeroPhoto.alt = item.nama_material;
                elHeroPhoto.classList.remove('d-none');
                elHeroFallb.classList.add('d-none');
                elHeroStage.classList.add('has-photo');
            } else if (elHeroPhoto && elHeroFallb && elHeroStage) {
                elHeroPhoto.src = '';
                elHeroPhoto.classList.add('d-none');
                elHeroFallb.classList.remove('d-none');
                elHeroStage.classList.remove('has-photo');
            }

            elEyebrow.textContent  = item.merek;
            elName.textContent     = item.nama_material;
            elSpec.textContent     = item.spesifikasi_teknis;
            elSku.textContent      = item.id_material;
            elCat.textContent      = item.kategori;
            elStockVal.textContent = `${item.total_stok} ${item.satuan}`;
            elRack.textContent     = item.lokasi_rak;
            elHeroTag.textContent  = item.kode_qr ? item.kode_qr : item.id_material;

            elVerified.innerHTML = '<i class="bi bi-patch-check-fill"></i> Terverifikasi Gudang';
            elVerified.style.color = '#135E38';

            if (item.total_stok <= 0) {
                elStockBdg.textContent = 'Habis';
                elStockBdg.style.background = '#FEF2F2';
                elStockBdg.style.color = '#DC2626';
            } else if (item.total_stok < item.batas_minimum) {
                elStockBdg.textContent = 'Low Stock';
                elStockBdg.style.background = '#FFF7ED';
                elStockBdg.style.color = '#F38218';
            } else {
                elStockBdg.textContent = 'Stok Aman';
                elStockBdg.style.background = '#ECFDF5';
                elStockBdg.style.color = '#135E38';
            }

            if (btnUpdate) {
                btnUpdate.href = '/barang/edit.php?id=' + encodeURIComponent(item.id_material);
            }
            if (btnOut) {
                btnOut.href = item.kode_qr
                    ? '/transaksi_qr/create.php?kode_qr=' + encodeURIComponent(item.kode_qr)
                    : '/transaksi_qr/create.php';
            }
        } else {
            if (elHeroPhoto && elHeroFallb && elHeroStage) {
                elHeroPhoto.src = '';
                elHeroPhoto.classList.add('d-none');
                elHeroFallb.classList.remove('d-none');
                elHeroStage.classList.remove('has-photo');
            }

            elEyebrow.textContent  = 'Hasil Pemindaian QR';
            elName.textContent     = cleanCode;
            elSpec.textContent     = 'Kode belum terdaftar di master material atau kemasan QR gudang.';
            elSku.textContent      = cleanCode;
            elCat.textContent      = 'Tidak Terdaftar';
            elStockVal.textContent = '0 Unit';
            elRack.textContent     = '-';
            elHeroTag.textContent  = 'QR UNKNOWN';

            elVerified.innerHTML = '<i class="bi bi-exclamation-circle-fill"></i> Kode Belum Terdaftar';
            elVerified.style.color = '#F38218';

            elStockBdg.textContent = 'Cek Master';
            elStockBdg.style.background = '#F1F5F9';
            elStockBdg.style.color = '#475569';

            if (btnUpdate) btnUpdate.href = '/barang/create.php';
            if (btnOut) btnOut.href = '/transaksi_qr/create.php';
        }

        resultModal.show();
    }

    // ==============================================================
    // DESKTOP MODAL CAMERA HANDLERS (> 900px)
    // ==============================================================
    async function stopDesktopCamera() {
        if (!desktopQrCode || isStoppingDesktop) return;
        isStoppingDesktop = true;
        try {
            if (desktopQrCode.isScanning) {
                await desktopQrCode.stop();
            }
            desktopQrCode.clear();
        } catch (err) {
        } finally {
            isStoppingDesktop = false;
        }
    }

    function setCamOverlayLoading(msg) {
        if (!camOverlay) return;
        camOverlay.classList.remove('d-none');
        camOverlay.innerHTML = `
            <div class="spinner-border text-light mb-2" role="status" style="width: 2rem; height: 2rem;"></div>
            <div class="fw-semibold" style="font-size: 14px;">${msg}</div>
            <div style="font-size: 12.5px; opacity: 0.8;">Pastikan browser diizinkan mengakses kamera perangkat Anda</div>
        `;
    }

    function setCamOverlayError(msg) {
        if (!camOverlay) return;
        camOverlay.classList.remove('d-none');
        camOverlay.innerHTML = `
            <i class="bi bi-camera-video-off mb-2" style="font-size: 2rem; color: #F38218;"></i>
            <div class="fw-semibold mb-1" style="font-size: 14.5px;">Kamera Tidak Dapat Diakses</div>
            <div style="font-size: 12.5px; opacity: 0.85; max-width: 320px;">${msg}</div>
            <button type="button" id="btnFallbackFileFromModal" class="btn btn-sm mt-3 text-white fw-semibold px-3 rounded-pill" style="background: var(--ta-orange);">
                <i class="bi bi-image me-1"></i> Gunakan Scan dari File Gambar
            </button>
        `;
        const fallbackBtn = document.getElementById('btnFallbackFileFromModal');
        if (fallbackBtn) {
            fallbackBtn.addEventListener('click', function () {
                cameraModal.hide();
                if (fileInput) fileInput.click();
            });
        }
    }

    async function startDesktopCameraWithConfig(cameraIdOrConfig) {
        if (typeof Html5Qrcode === 'undefined') {
            setCamOverlayError('Library Html5Qrcode belum termuat.');
            return;
        }

        await stopDesktopCamera();
        if (!desktopQrCode) {
            desktopQrCode = new Html5Qrcode('qr-reader-popup');
        }

        scanLock = false;
        setCamOverlayLoading('Menghubungkan ke kamera...');
        if (camSubStatus) camSubStatus.textContent = 'Meminta akses kamera...';

        try {
            await desktopQrCode.start(
                cameraIdOrConfig,
                { fps: 10, qrbox: { width: 240, height: 240 }, aspectRatio: 1.0 },
                async function onScanSuccess(decodedText) {
                    if (scanLock) return;
                    scanLock = true;
                    await stopDesktopCamera();
                    cameraModal.hide();
                    openDetailModal(decodedText);
                },
                function () {}
            );
            if (camOverlay) camOverlay.classList.add('d-none');
            if (camSubStatus) camSubStatus.textContent = 'Kamera aktif — arahkan ke kode QR';
        } catch (err) {
            if (camSubStatus) camSubStatus.textContent = 'Gagal mengaktifkan kamera';
            setCamOverlayError('Izin kamera ditolak atau tidak ada kamera terdeteksi pada perangkat ini.');
        }
    }

    async function initDesktopCameraModal() {
        if (typeof Html5Qrcode === 'undefined') {
            setCamOverlayError('Library Html5Qrcode belum termuat.');
            return;
        }
        setCamOverlayLoading('Mendeteksi kamera perangkat...');
        try {
            const cameras = await Html5Qrcode.getCameras();
            if (cameras && cameras.length > 1 && camSelect && camSelectWrap) {
                camSelect.innerHTML = '';
                let preferredId = cameras[0].id;
                cameras.forEach(function (cam, idx) {
                    const opt = document.createElement('option');
                    opt.value = cam.id;
                    opt.textContent = cam.label || ('Kamera ' + (idx + 1));
                    if (/back|rear|environment/i.test(cam.label || '')) preferredId = cam.id;
                    camSelect.appendChild(opt);
                });
                activeCameraId = preferredId;
                camSelect.value = preferredId;
                camSelectWrap.classList.remove('d-none');
                await startDesktopCameraWithConfig(activeCameraId);
            } else {
                if (camSelectWrap) camSelectWrap.classList.add('d-none');
                await startDesktopCameraWithConfig({ facingMode: 'environment' });
            }
        } catch (err) {
            if (camSelectWrap) camSelectWrap.classList.add('d-none');
            await startDesktopCameraWithConfig({ facingMode: 'environment' });
        }
    }

    // ==============================================================
    // MOBILE FULL-SCREEN GOPAY/QRIS CAMERA HANDLERS (<= 900px)
    // ==============================================================
    function setMobileOverlayError(msg) {
        if (!qrisOverlay) return;
        qrisOverlay.classList.remove('d-none');
        qrisOverlay.innerHTML = `
            <i class="bi bi-camera-video-off mb-2" style="font-size: 2.3rem; color: #F38218;"></i>
            <div class="fw-bold mb-1" style="font-size: 15.5px;">Kamera Tidak Dapat Diakses</div>
            <div style="font-size: 13px; opacity: 0.85; max-width: 300px;">${msg}</div>
            <div class="d-flex gap-2 mt-3 flex-wrap justify-content-center">
                <button type="button" id="btnRetryMobileCam" class="btn btn-sm btn-outline-light rounded-pill px-3 fw-semibold">
                    <i class="bi bi-arrow-clockwise me-1"></i> Coba Lagi
                </button>
                <button type="button" id="btnFallbackMobileGal" class="btn btn-sm text-white rounded-pill px-3 fw-semibold" style="background: #F38218;">
                    <i class="bi bi-images me-1"></i> Scan Galeri
                </button>
            </div>
        `;
        const retryBtn = document.getElementById('btnRetryMobileCam');
        if (retryBtn) {
            retryBtn.addEventListener('click', function () {
                startMobileFullCamera();
            });
        }
        const galBtn = document.getElementById('btnFallbackMobileGal');
        if (galBtn) {
            galBtn.addEventListener('click', function () {
                if (fileInput) fileInput.click();
            });
        }
    }

    async function stopMobileFullCamera() {
        if (!mobileQrCode || isStoppingMobile) return;
        isStoppingMobile = true;
        torchEnabled = false;
        if (btnQrisTorch) btnQrisTorch.classList.remove('torch-on');
        try {
            if (mobileQrCode.isScanning) {
                await mobileQrCode.stop();
            }
            mobileQrCode.clear();
        } catch (err) {
        } finally {
            isStoppingMobile = false;
        }
    }

    async function startMobileFullCamera() {
        if (!isMobileScannerMode()) return;
        if (typeof Html5Qrcode === 'undefined') {
            setMobileOverlayError('Library pemindai QR belum termuat.');
            return;
        }

        if (qrisOverlay) {
            qrisOverlay.classList.remove('d-none');
            qrisOverlay.innerHTML = `
                <div class="spinner-border text-light mb-3" role="status" style="width: 2.3rem; height: 2.3rem;"></div>
                <div class="fw-bold mb-1" style="font-size: 15px;">Mengaktifkan Kamera Belakang...</div>
                <div style="font-size: 13px; opacity: 0.82; max-width: 300px;">Izinkan akses kamera pada browser untuk memindai label QR material</div>
            `;
        }

        await stopMobileFullCamera();
        if (!mobileQrCode) {
            mobileQrCode = new Html5Qrcode('qr-reader-mobile-full');
        }

        scanLock = false;
        const boxEdge = Math.max(180, Math.min(260, Math.floor(window.innerWidth * 0.68)));

        try {
            await mobileQrCode.start(
                { facingMode: 'environment' },
                { fps: 12, qrbox: { width: boxEdge, height: boxEdge } },
                async function onScanSuccess(decodedText) {
                    if (scanLock) return;
                    scanLock = true;
                    if (navigator.vibrate) {
                        try { navigator.vibrate(60); } catch (e) {}
                    }
                    await stopMobileFullCamera();
                    openDetailModal(decodedText);
                },
                function () {}
            );
            if (qrisOverlay) qrisOverlay.classList.add('d-none');
        } catch (err) {
            setMobileOverlayError('Izin kamera ditolak atau kamera belakang tidak tersedia. Anda tetap dapat menggunakan Scan Galeri atau Input Manual.');
        }
    }

    // Tombol Close (✕) pada Mobile Full-Screen Scanner
    if (btnQrisClose) {
        btnQrisClose.addEventListener('click', async function () {
            await stopMobileFullCamera();
            try {
                const ref = document.referrer || '';
                if (ref && ref.indexOf(window.location.origin) === 0 && ref.indexOf('/transaksi_qr/index.php') === -1) {
                    window.history.back();
                    return;
                }
            } catch (e) {}
            window.location.href = '/index.php';
        });
    }

    // Tombol Flash / Torch Toggle
    if (btnQrisTorch) {
        btnQrisTorch.addEventListener('click', async function () {
            if (!mobileQrCode || !mobileQrCode.isScanning) {
                showMobileToast('Kamera belum aktif.');
                return;
            }
            const nextState = !torchEnabled;
            try {
                if (typeof mobileQrCode.applyVideoConstraints === 'function') {
                    await mobileQrCode.applyVideoConstraints({
                        advanced: [{ torch: nextState }]
                    });
                    torchEnabled = nextState;
                    btnQrisTorch.classList.toggle('torch-on', torchEnabled);
                    showMobileToast(torchEnabled ? 'Flash dinyalakan' : 'Flash dimatikan', 1500);
                    return;
                }
                const videoEl = document.querySelector('#qr-reader-mobile-full video');
                const track = videoEl && videoEl.srcObject ? videoEl.srcObject.getVideoTracks()[0] : null;
                if (track && track.applyConstraints) {
                    await track.applyConstraints({ advanced: [{ torch: nextState }] });
                    torchEnabled = nextState;
                    btnQrisTorch.classList.toggle('torch-on', torchEnabled);
                    showMobileToast(torchEnabled ? 'Flash dinyalakan' : 'Flash dimatikan', 1500);
                } else {
                    showMobileToast('Perangkat ini tidak mendukung kontrol flash di browser.');
                }
            } catch (err) {
                showMobileToast('Flash tidak didukung pada kamera atau browser ini.');
            }
        });
    }

    // Tombol Mobile Galeri & Input Manual
    if (btnQrisGallery && fileInput) {
        btnQrisGallery.addEventListener('click', function () {
            fileInput.click();
        });
    }
    if (btnQrisManual && mobileManModal) {
        btnQrisManual.addEventListener('click', async function () {
            await stopMobileFullCamera();
            mobileManModal.show();
        });
    }

    // Resume kamera otomatis saat modal hasil scan / input manual ditutup di mobile
    resultModalEl.addEventListener('hidden.bs.modal', function () {
        if (isMobileScannerMode() && (!mobileManEl || !mobileManEl.classList.contains('show'))) {
            startMobileFullCamera();
        }
    });
    if (mobileManEl) {
        mobileManEl.addEventListener('hidden.bs.modal', function () {
            if (isMobileScannerMode() && !resultModalEl.classList.contains('show')) {
                startMobileFullCamera();
            }
        });
    }

    // ==============================================================
    // DESKTOP EVENTS & SHARED FILE / MANUAL LOOKUP
    // ==============================================================
    if (btnOpenCam) {
        btnOpenCam.addEventListener('click', function () {
            hideFeedback();
            cameraModal.show();
        });
    }
    camModalEl.addEventListener('shown.bs.modal', function () {
        initDesktopCameraModal();
    });
    camModalEl.addEventListener('hidden.bs.modal', function () {
        stopDesktopCamera();
        if (camSubStatus) camSubStatus.textContent = 'Kamera dinonaktifkan';
    });
    if (camSelect) {
        camSelect.addEventListener('change', function () {
            activeCameraId = camSelect.value;
            startDesktopCameraWithConfig(activeCameraId);
        });
    }

    if (btnScanFile && fileInput) {
        btnScanFile.addEventListener('click', function () {
            hideFeedback();
            fileInput.click();
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', async function () {
            const file = fileInput.files && fileInput.files[0];
            if (!file) return;

            if (typeof Html5Qrcode === 'undefined') {
                showFeedback('danger', '<i class="bi bi-exclamation-circle me-1"></i>Library QR belum termuat.');
                fileInput.value = '';
                return;
            }

            showFeedback('info', '<i class="bi bi-hourglass-split me-1"></i>Membaca kode QR dari gambar...');
            const fileQrDecoder = new Html5Qrcode('qr-file-decoder');
            try {
                const decodedText = await fileQrDecoder.scanFile(file, true);
                hideFeedback();
                if (camModalEl.classList.contains('show')) {
                    await stopDesktopCamera();
                    cameraModal.hide();
                }
                if (isMobileScannerMode()) {
                    await stopMobileFullCamera();
                }
                openDetailModal(decodedText);
            } catch (err) {
                showFeedback('warning', '<i class="bi bi-exclamation-triangle me-1"></i>Kode QR tidak ditemukan pada gambar tersebut. Pastikan gambar QR terlihat jelas.');
            } finally {
                try { fileQrDecoder.clear(); } catch (e) {}
                fileInput.value = '';
            }
        });
    }

    // Handler Simulasi & Lookup Manual (Desktop + Mobile Modal)
    document.querySelectorAll('[data-sim-qr]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            hideFeedback();
            const code = btn.getAttribute('data-sim-qr');
            if (mobileManEl && mobileManEl.classList.contains('show') && mobileManModal) {
                mobileManModal.hide();
            }
            openDetailModal(code);
        });
    });

    const manualForm  = document.getElementById('manualQrForm');
    const manualInput = document.getElementById('manualQrInput');
    if (manualForm && manualInput) {
        manualForm.addEventListener('submit', function (e) {
            e.preventDefault();
            hideFeedback();
            if (manualInput.value.trim() !== '') {
                openDetailModal(manualInput.value.trim());
            }
        });
    }

    const mobManualForm  = document.getElementById('mobileManualQrForm');
    const mobManualInput = document.getElementById('mobileManualQrInput');
    if (mobManualForm && mobManualInput) {
        mobManualForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const val = mobManualInput.value.trim();
            if (val !== '') {
                if (mobileManModal) mobileManModal.hide();
                mobManualInput.value = '';
                openDetailModal(val);
            }
        });
    }

    // Auto-start Full-Screen Kamera jika dibuka pada viewport Mobile/Tablet (<= 900px)
    if (isMobileScannerMode()) {
        startMobileFullCamera();
    }

    // Tangani perubahan ukuran layar (mis. HP lipat dibuka dari 360px ke > 900px)
    let wasMobile = isMobileScannerMode();
    window.addEventListener('resize', function () {
        const nowMobile = isMobileScannerMode();
        if (nowMobile !== wasMobile) {
            wasMobile = nowMobile;
            if (nowMobile) {
                stopDesktopCamera();
                if (!resultModalEl.classList.contains('show')) {
                    startMobileFullCamera();
                }
            } else {
                stopMobileFullCamera();
            }
        }
    });

    window.addEventListener('pagehide', function () {
        stopDesktopCamera();
        stopMobileFullCamera();
    });
});
</script>

<?php include __DIR__ . '/../layout/footer.php'; ?>
