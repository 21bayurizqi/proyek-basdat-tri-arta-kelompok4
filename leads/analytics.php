<?php
require_once __DIR__ . '/../config/auth.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/app_helpers.php';

ensureLeadsExtraColumns($pdo);

include __DIR__ . '/../layout/header.php';

// 1. Ambil data riil dari tabel leads JOIN staf
$totalLeadsDb = 0;
$stageMap = [
    'New Lead'    => 0,
    'Opportunity' => 0,
    'Quotation'   => 0,
    'Win'         => 0,
    'Loss'        => 0,
];
$channelMap = [
    'WhatsApp'     => 0,
    'Kabar Burung' => 0,
    'Relasi'       => 0,
    'Lainnya'      => 0,
];
$picStats        = [];
$monthlyMap      = [];
$winIndicators   = [];
$lossIndicators  = [];
$channelOutcome  = [
    'WhatsApp'     => ['win' => 0, 'aktif' => 0, 'loss' => 0],
    'Relasi'       => ['win' => 0, 'aktif' => 0, 'loss' => 0],
    'Kabar Burung' => ['win' => 0, 'aktif' => 0, 'loss' => 0],
    'Lainnya'      => ['win' => 0, 'aktif' => 0, 'loss' => 0],
];

try {
    $totalLeadsDb = (int)$pdo->query("SELECT COUNT(*) FROM leads")->fetchColumn();

    if ($totalLeadsDb > 0) {
        // a. Distribusi tahapan funnel
        foreach ($pdo->query("SELECT tahapan_pipeline, COUNT(*) AS jml FROM leads GROUP BY tahapan_pipeline")->fetchAll() as $r) {
            if (array_key_exists($r['tahapan_pipeline'], $stageMap)) {
                $stageMap[$r['tahapan_pipeline']] = (int)$r['jml'];
            }
        }

        // b. Distribusi sumber informasi / channel
        foreach ($pdo->query("SELECT COALESCE(sumber_informasi, 'Lainnya') AS sumber, COUNT(*) AS jml FROM leads GROUP BY COALESCE(sumber_informasi, 'Lainnya')")->fetchAll() as $r) {
            $k = array_key_exists($r['sumber'], $channelMap) ? $r['sumber'] : 'Lainnya';
            $channelMap[$k] += (int)$r['jml'];
        }

        // c. Tren bulanan (6 bulan terakhir)
        $mRows = $pdo->query("
            SELECT TO_CHAR(DATE_TRUNC('month', tanggal_masuk), 'YYYY-MM') AS ym,
                   COUNT(*) AS total_masuk,
                   SUM(CASE WHEN tahapan_pipeline = 'Win' THEN 1 ELSE 0 END) AS total_win
            FROM leads
            WHERE tanggal_masuk >= DATE_TRUNC('month', CURRENT_DATE) - INTERVAL '5 months'
            GROUP BY ym
            ORDER BY ym ASC
        ")->fetchAll();
        foreach ($mRows as $mr) {
            $monthlyMap[$mr['ym']] = [
                'masuk' => (int)$mr['total_masuk'],
                'win'   => (int)$mr['total_win'],
            ];
        }

        // d. Performa & beban kerja PIC Sales
        $picRows = $pdo->query("
            SELECT COALESCE(s.nama, 'Belum Ditentukan') AS nama_pic,
                   SUM(CASE WHEN l.tahapan_pipeline NOT IN ('Win', 'Loss') THEN 1 ELSE 0 END) AS jml_aktif,
                   SUM(CASE WHEN l.tahapan_pipeline = 'Win' THEN 1 ELSE 0 END) AS jml_win,
                   SUM(CASE WHEN l.tahapan_pipeline = 'Loss' THEN 1 ELSE 0 END) AS jml_loss
            FROM leads l
            LEFT JOIN staf s ON l.id_staf_pic = s.id_staf
            GROUP BY COALESCE(s.nama, 'Belum Ditentukan')
            ORDER BY (COUNT(*)) DESC, nama_pic ASC
            LIMIT 8
        ")->fetchAll();
        foreach ($picRows as $pr) {
            $picStats[] = [
                'nama'  => $pr['nama_pic'],
                'aktif' => (int)$pr['jml_aktif'],
                'win'   => (int)$pr['jml_win'],
                'loss'  => (int)$pr['jml_loss'],
            ];
        }

        // e. Efektivitas Sumber Lead (Win vs Aktif vs Loss per Channel)
        $chOutcomeRows = $pdo->query("
            SELECT COALESCE(sumber_informasi, 'Lainnya') AS sumber,
                   SUM(CASE WHEN tahapan_pipeline = 'Win' THEN 1 ELSE 0 END) AS jml_win,
                   SUM(CASE WHEN tahapan_pipeline NOT IN ('Win', 'Loss') THEN 1 ELSE 0 END) AS jml_aktif,
                   SUM(CASE WHEN tahapan_pipeline = 'Loss' THEN 1 ELSE 0 END) AS jml_loss
            FROM leads
            GROUP BY COALESCE(sumber_informasi, 'Lainnya')
        ")->fetchAll();
        foreach ($chOutcomeRows as $cor) {
            $k = array_key_exists($cor['sumber'], $channelOutcome) ? $cor['sumber'] : 'Lainnya';
            $channelOutcome[$k]['win']   += (int)$cor['jml_win'];
            $channelOutcome[$k]['aktif'] += (int)$cor['jml_aktif'];
            $channelOutcome[$k]['loss']  += (int)$cor['jml_loss'];
        }

        // f. Statistik Indikator Kemenangan (Win) - termasuk indikator kustom dari 'Lainnya'
        $winIndRows = $pdo->query("
            SELECT COALESCE(NULLIF(TRIM(indikator_hasil), ''), 'Relasi / Klien Percaya') AS indikator,
                   COUNT(*) AS jml
            FROM leads
            WHERE tahapan_pipeline = 'Win'
            GROUP BY COALESCE(NULLIF(TRIM(indikator_hasil), ''), 'Relasi / Klien Percaya')
            ORDER BY jml DESC, indikator ASC
        ")->fetchAll();
        foreach ($winIndRows as $wr) {
            $winIndicators[$wr['indikator']] = (int)$wr['jml'];
        }

        // g. Statistik Indikator Kekalahan (Loss) - termasuk indikator kustom dari 'Lainnya'
        $lossIndRows = $pdo->query("
            SELECT COALESCE(NULLIF(TRIM(indikator_hasil), ''), NULLIF(TRIM(alasan_loss), ''), 'Harga Kalah Bersaing') AS indikator,
                   COUNT(*) AS jml
            FROM leads
            WHERE tahapan_pipeline = 'Loss'
            GROUP BY COALESCE(NULLIF(TRIM(indikator_hasil), ''), NULLIF(TRIM(alasan_loss), ''), 'Harga Kalah Bersaing')
            ORDER BY jml DESC, indikator ASC
        ")->fetchAll();
        foreach ($lossIndRows as $lir) {
            $lossIndicators[$lir['indikator']] = (int)$lir['jml'];
        }
    }
} catch (PDOException $e) {
    $totalLeadsDb = 0;
}

// Data Live PostgreSQL (tanpa data dummy bila kosong — diganti Empty State estetik)
$isSimulated = false;

// Hitung 4 KPI Utama
$kpiTotalLeads = array_sum($stageMap);
$kpiWin        = $stageMap['Win'];
$kpiLoss       = $stageMap['Loss'];
$kpiClosed     = $kpiWin + $kpiLoss;
$kpiWinRate    = $kpiClosed > 0 ? (int)round(($kpiWin / $kpiClosed) * 100) : 0;
$kpiAktifJalan = $stageMap['New Lead'] + $stageMap['Opportunity'] + $stageMap['Quotation'];

// Data Grafik 1: Sales Funnel Conversion
$funnelLabels   = ['New Lead', 'Opportunity', 'Quotation', 'Win'];
$funnelValues   = [
    $stageMap['New Lead'],
    $stageMap['Opportunity'],
    $stageMap['Quotation'],
    $stageMap['Win'],
];
$hasFunnelData  = (array_sum($funnelValues) > 0);

// Data Grafik 2: Channel Effectiveness
$channelLabels  = array_keys($channelMap);
$channelValues  = array_values($channelMap);
$hasChannelData = (array_sum($channelValues) > 0);

// Data Grafik 3: Tren 6 Bulan Terakhir (Leads Masuk vs Proyek Win)
$monthNames = [
    '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
    '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agu',
    '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des',
];
$trendLabels = [];
$trendMasuk  = [];
$trendWin    = [];

for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("-$i months");
    $ym = date('Y-m', $ts);
    $label = ($monthNames[date('m', $ts)] ?? date('M', $ts)) . ' ' . date('y', $ts);
    $trendLabels[] = $label;
    $trendMasuk[]  = $monthlyMap[$ym]['masuk'] ?? 0;
    $trendWin[]    = $monthlyMap[$ym]['win'] ?? 0;
}
$hasTrendData = ((array_sum($trendMasuk) + array_sum($trendWin)) > 0);

// Data Grafik 4: Performa & Beban Kerja PIC Sales (Stacked Bar)
$picLabels   = array_map(fn($p) => $p['nama'], $picStats);
$picAktif    = array_map(fn($p) => $p['aktif'], $picStats);
$picWin      = array_map(fn($p) => $p['win'], $picStats);
$picLoss     = array_map(fn($p) => $p['loss'], $picStats);
$hasPicData  = ((array_sum($picAktif) + array_sum($picWin) + array_sum($picLoss)) > 0);

// Data Grafik 5 & 6: Statistik Indikator Kemenangan (Win) & Kekalahan (Loss)
$winIndLabels   = array_keys($winIndicators);
$winIndValues   = array_values($winIndicators);
$hasWinIndData  = (array_sum($winIndValues) > 0);

$lossIndLabels  = array_keys($lossIndicators);
$lossIndValues  = array_values($lossIndicators);
$hasLossIndData = (array_sum($lossIndValues) > 0);

// Data Grafik 7: Efektivitas Sumber Lead (Win vs Aktif vs Loss per Channel)
$chOutLabels        = array_keys($channelOutcome);
$chOutWin           = array_map(fn($c) => $c['win'], $channelOutcome);
$chOutAktif         = array_map(fn($c) => $c['aktif'], $channelOutcome);
$chOutLoss          = array_map(fn($c) => $c['loss'], $channelOutcome);
$hasChOutcomeData   = ((array_sum($chOutWin) + array_sum($chOutAktif) + array_sum($chOutLoss)) > 0);

// Hitung channel dengan Win Rate tertinggi
$topChannelName = null;
$topChannelRate = -1;
$topChannelWins = -1;
foreach ($channelOutcome as $chName => $stats) {
    $closedCnt = $stats['win'] + $stats['loss'];
    if ($closedCnt <= 0) {
        continue;
    }
    $rate = (int)round(($stats['win'] / $closedCnt) * 100);
    if ($rate > $topChannelRate || ($rate === $topChannelRate && $stats['win'] > $topChannelWins)) {
        $topChannelRate = $rate;
        $topChannelWins = $stats['win'];
        $topChannelName = $chName;
    }
}
$topChannelBadgeText = $topChannelName !== null
    ? "Win Rate Tertinggi: $topChannelName ($topChannelRate%)"
    : 'Belum Ada Proyek Closed';
?>

<style>
    .crm-kpi-card {
        border-radius: 16px;
        padding: 1.35rem 1.45rem;
        height: 100%;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .crm-kpi-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }
    .crm-kpi-val {
        font-size: 1.85rem;
        font-weight: 800;
        color: var(--ta-navy);
        line-height: 1.15;
        letter-spacing: -0.02em;
        margin-top: 0.5rem;
    }
    .crm-analytics-card {
        border-radius: 16px;
        padding: 1.45rem 1.55rem;
        height: 100%;
        display: flex;
        flex-direction: column;
    }
    .crm-card-title {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--ta-navy);
        margin: 0;
    }
    .crm-card-sub {
        font-size: 13.5px;
        color: var(--text-muted);
        margin-top: 3px;
    }
    .crm-chart-box {
        position: relative;
        width: 100%;
        height: 270px;
        min-height: 270px;
        max-height: 270px;
        margin-top: 1rem;
    }
    .crm-chart-box.tall {
        height: 290px;
        min-height: 290px;
        max-height: 290px;
    }
    .channel-center-kpi {
        position: absolute;
        top: 45%;
        left: 50%;
        transform: translate(-50%, -50%);
        text-align: center;
        pointer-events: none;
    }
    .crm-empty-state {
        width: 100%;
        height: 100%;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 1.25rem 1.5rem;
        border-radius: 14px;
        background: linear-gradient(145deg, rgba(255, 255, 255, 0.56) 0%, rgba(235, 243, 252, 0.45) 100%);
        border: 1px dashed rgba(13, 85, 155, 0.18);
    }
    .crm-empty-icon {
        width: 54px;
        height: 54px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
        margin-bottom: 0.75rem;
        flex-shrink: 0;
    }
    .crm-empty-icon.theme-orange { background: rgba(242, 101, 34, 0.12); color: #F26522; border: 1px solid rgba(242, 101, 34, 0.22); }
    .crm-empty-icon.theme-green  { background: rgba(16, 185, 129, 0.12); color: #059669; border: 1px solid rgba(16, 185, 129, 0.22); }
    .crm-empty-icon.theme-rose   { background: rgba(244, 63, 94, 0.12);  color: #E11D48; border: 1px solid rgba(244, 63, 94, 0.22); }
    .crm-empty-icon.theme-navy   { background: rgba(13, 85, 155, 0.12);  color: var(--ta-blue); border: 1px solid rgba(13, 85, 155, 0.22); }
    .crm-empty-title {
        font-size: 0.96rem;
        font-weight: 700;
        color: var(--ta-navy);
        margin-bottom: 0.3rem;
    }
    .crm-empty-desc {
        font-size: 13px;
        color: var(--text-muted);
        max-width: 340px;
        line-height: 1.45;
        margin-bottom: 0;
    }

    /* Grid KPI & Grafik 2 Kolom Adaptif pada Mobile, Foldable & Tablet (<= 900px) */
    @media (max-width: 900px) {
        .crm-kpi-grid,
        .crm-charts-grid-2x2 {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            gap: 14px !important;
            margin-top: 0 !important;
            margin-bottom: 14px !important;
            margin-left: 0 !important;
            margin-right: 0 !important;
            --bs-gutter-y: 0;
            --bs-gutter-x: 0;
        }
        .crm-kpi-grid > [class*="col-"],
        .crm-charts-grid-2x2 > [class*="col-"] {
            width: 100% !important;
            max-width: 100% !important;
            padding: 0 !important;
            margin-top: 0 !important;
            min-width: 0 !important;
        }
        .crm-kpi-card {
            padding: 0.85rem 0.85rem !important;
            border-radius: 14px !important;
        }
        .crm-kpi-val {
            font-size: 1.35rem !important;
        }
        .crm-kpi-icon {
            width: 34px;
            height: 34px;
            font-size: 1rem;
        }
        .crm-analytics-card {
            padding: 0.72rem 0.75rem !important;
            min-width: 0 !important;
            max-width: 100% !important;
            overflow: visible !important;
            border-radius: 14px !important;
        }
        .crm-card-title {
            font-size: 0.8rem !important;
            line-height: 1.25;
        }
        .crm-charts-grid-2x2 .crm-card-sub {
            display: none;
        }
        .crm-charts-grid-2x2 > .crm-chart-full-mobile {
            grid-column: 1 / -1 !important;
        }
        .crm-charts-grid-2x2 > .crm-chart-full-mobile .crm-card-title {
            font-size: 0.92rem !important;
        }
        .crm-charts-grid-2x2 > .crm-chart-full-mobile .crm-card-sub {
            display: block !important;
            font-size: 11.5px;
        }
        .crm-charts-grid-2x2 .crm-chart-box,
        .crm-charts-grid-2x2 .crm-chart-box.tall {
            height: 132px !important;
            min-height: 132px !important;
            max-height: 132px !important;
            margin-top: 0.5rem !important;
            min-width: 0 !important;
            max-width: 100% !important;
            overflow: visible !important;
        }
        .crm-charts-grid-2x2 > .crm-chart-full-mobile .crm-chart-box.tall {
            height: 205px !important;
            min-height: 205px !important;
            max-height: 230px !important;
            margin-top: 0.65rem !important;
        }
        .crm-trend-card .crm-chart-box.tall {
            height: 165px !important;
            min-height: 165px !important;
            max-height: 165px !important;
            margin-top: 0.65rem !important;
            min-width: 0 !important;
            max-width: 100% !important;
            overflow: visible !important;
        }
        .crm-chart-box canvas {
            max-width: 100% !important;
        }
        .channel-center-kpi {
            top: 40%;
            max-width: 58%;
        }
        .channel-center-kpi > div:first-child {
            font-size: clamp(13px, 3.5vw, 20px) !important;
            line-height: 1.05 !important;
        }
        .channel-center-kpi > div:last-child {
            font-size: clamp(9px, 2.2vw, 11px) !important;
            line-height: 1.1 !important;
            margin-top: 2px;
        }
        .crm-charts-grid-2x2 .crm-empty-state {
            padding: 0.5rem !important;
        }
        .crm-charts-grid-2x2 .crm-empty-icon {
            width: 34px;
            height: 34px;
            font-size: 0.95rem;
            margin-bottom: 0.3rem;
        }
        .crm-charts-grid-2x2 .crm-empty-title {
            font-size: 0.74rem;
        }
        .crm-charts-grid-2x2 .crm-empty-desc {
            display: none;
        }
    }
    @media (max-width: 320px) {
        .crm-kpi-grid,
        .crm-charts-grid-2x2 {
            gap: 8px !important;
        }
        .crm-kpi-card,
        .crm-analytics-card {
            padding: 8px !important;
        }
        .crm-charts-grid-2x2 .crm-chart-box,
        .crm-charts-grid-2x2 .crm-chart-box.tall {
            height: 115px !important;
            min-height: 115px !important;
            max-height: 115px !important;
        }
    }
    @media (max-width: 299px) {
        .crm-kpi-grid,
        .crm-charts-grid-2x2 {
            grid-template-columns: 1fr !important;
        }
    }
</style>

<header class="saas-topbar">
    <div>
        <h1 class="saas-title">Analitik &amp; Rangkuman CRM</h1>
        <div class="text-muted" style="font-size: 14px;">Analisis mendalam konversi sales funnel, efektivitas channel, tren bulanan, beban kerja PIC, &amp; evaluasi proyek gagal</div>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="/leads/index.php" class="btn-toolbar-primary">
            <i class="bi bi-kanban"></i> Kelola Pipeline
        </a>
        <a href="/leads/create.php" class="btn-toolbar-orange">
            <i class="bi bi-plus-lg"></i> Tambah Lead
        </a>
    </div>
</header>

<main class="p-4">
    <?php if ($isSimulated): ?>
        <div class="alert py-2 px-3 mb-4 d-flex align-items-center justify-content-between flex-wrap gap-2" style="background: linear-gradient(90deg, rgba(255, 243, 230, 0.92), rgba(235, 243, 253, 0.92)); border: 1px solid rgba(243, 130, 24, 0.35); border-radius: 12px; font-size: 14px; color: var(--ta-navy);">
            <span>
                <i class="bi bi-info-circle-fill me-2" style="color: var(--ta-orange);"></i>
                Data lead di PostgreSQL saat ini berjumlah <strong><?= $totalLeadsDb ?></strong> — grafik menampilkan <strong>proyeksi simulasi proporsional</strong> dan akan otomatis beralih ke mode <em>Live PostgreSQL</em> setelah tersedia minimal 3 lead.
            </span>
            <a href="/leads/create.php" class="fw-semibold text-decoration-none" style="color: var(--ta-orange);">Input Lead Sekarang &rarr;</a>
        </div>
    <?php endif; ?>

    <!-- 4 KARTU KPI UTAMA -->
    <div class="row g-4 mb-4 crm-kpi-grid">
        <div class="col-sm-6 col-xl-3">
            <div class="card crm-kpi-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <div class="stat-lbl mb-0">Total Leads Masuk</div>
                        <div class="crm-kpi-val"><?= $kpiTotalLeads ?></div>
                    </div>
                    <div class="crm-kpi-icon" style="background: rgba(6, 42, 78, 0.1); color: var(--ta-navy);">
                        <i class="bi bi-people-fill"></i>
                    </div>
                </div>
                <div class="d-flex align-items-center justify-content-between mt-3">
                    <span class="col-micro-lbl mb-0">Seluruh prospek tercatat</span>
                    <span class="badge-pill-soft" style="<?= $isSimulated ? 'background: #FFF7ED; color: var(--ta-orange);' : 'background: #ECFDF5; color: var(--ta-green);' ?>">
                        <?= $isSimulated ? 'Simulasi' : 'Live CRM' ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card crm-kpi-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <div class="stat-lbl mb-0">Win Rate Proyek</div>
                        <div class="crm-kpi-val" style="color: var(--ta-green);"><?= $kpiWinRate ?>%</div>
                    </div>
                    <div class="crm-kpi-icon" style="background: rgba(19, 94, 56, 0.12); color: var(--ta-green);">
                        <i class="bi bi-trophy-fill"></i>
                    </div>
                </div>
                <div class="d-flex align-items-center justify-content-between mt-3">
                    <span class="col-micro-lbl mb-0"><?= $kpiWin ?> Win dari <?= $kpiClosed ?> Closed</span>
                    <span class="badge-pill-soft" style="background: #ECFDF5; color: var(--ta-green);">Konversi</span>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card crm-kpi-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <div class="stat-lbl mb-0">Proyek Aktif Berjalan</div>
                        <div class="crm-kpi-val" style="color: var(--ta-blue);"><?= $kpiAktifJalan ?></div>
                    </div>
                    <div class="crm-kpi-icon" style="background: rgba(13, 85, 155, 0.12); color: var(--ta-blue);">
                        <i class="bi bi-kanban-fill"></i>
                    </div>
                </div>
                <div class="d-flex align-items-center justify-content-between mt-3">
                    <span class="col-micro-lbl mb-0">New Lead &bull; Opportunity &bull; Quotation</span>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card crm-kpi-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <div class="stat-lbl mb-0">Total Proyek Loss</div>
                        <div class="crm-kpi-val" style="color: #DC2626;"><?= $kpiLoss ?></div>
                    </div>
                    <div class="crm-kpi-icon" style="background: rgba(220, 38, 38, 0.1); color: #DC2626;">
                        <i class="bi bi-x-octagon-fill"></i>
                    </div>
                </div>
                <div class="d-flex align-items-center justify-content-between mt-3">
                    <span class="col-micro-lbl mb-0">Bahan evaluasi tender gagal</span>
                    <span class="badge-pill-red"><?= $kpiClosed > 0 ? (100 - $kpiWinRate) : 0 ?>% Loss</span>
                </div>
            </div>
        </div>
    </div>

    <!-- BARIS GRAFIK 1: Sales Funnel Conversion (7 col) + Efektivitas Channel (5 col) -->
    <div class="row g-4 mb-4 crm-charts-grid-2x2">
        <div class="col-lg-7">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <h2 class="crm-card-title">Sales Funnel Conversion</h2>
                        <div class="crm-card-sub">Perbandingan jumlah prospek di tiap tahapan (New Lead &rarr; Win)</div>
                    </div>
                    <span class="badge-pill-soft" style="background: #FFF7ED; color: var(--ta-orange);">Funnel</span>
                </div>
                <div class="crm-chart-box">
                    <?php if ($hasFunnelData): ?>
                        <canvas id="chartFunnelConv"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-orange"><i class="bi bi-funnel-fill"></i></div>
                            <div class="crm-empty-title">Belum Ada Prospek pada Sales Funnel</div>
                            <p class="crm-empty-desc">Tambahkan prospek baru untuk melihat progres konversi dari New Lead hingga Win.</p>
                            <a href="/leads/index.php?open=tambah_lead" class="btn-toolbar-orange mt-3" style="font-size: 12.5px; padding: 0.38rem 0.9rem;">
                                <i class="bi bi-plus-lg"></i> Tambah Lead Baru
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <h2 class="crm-card-title">Efektivitas Sumber Lead (Channel)</h2>
                        <div class="crm-card-sub">Distribusi asal informasi prospek proyek</div>
                    </div>
                    <span class="badge-pill-soft" style="background: #EFF6FF; color: var(--ta-blue);">Channel</span>
                </div>
                <div class="crm-chart-box d-flex align-items-center justify-content-center">
                    <?php if ($hasChannelData): ?>
                        <canvas id="chartLeadChannel"></canvas>
                        <div class="channel-center-kpi">
                            <div style="font-size: 1.55rem; font-weight: 800; color: var(--ta-navy); line-height: 1.1;"><?= array_sum($channelValues) ?></div>
                            <div style="font-size: 11.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Prospek</div>
                        </div>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-navy"><i class="bi bi-pie-chart-fill"></i></div>
                            <div class="crm-empty-title">Belum Ada Data Sumber Lead</div>
                            <p class="crm-empty-desc">Distribusi channel akan tampil otomatis setelah prospek mulai tercatat.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- BARIS GRAFIK 2: Tren Leads Masuk vs Proyek Win Bulanan (Full-Width Multi-Line) -->
    <div class="row g-4 mb-4">
        <div class="col-12">
            <div class="analytics-card crm-analytics-card crm-trend-card">
                <div class="d-flex align-items-start justify-content-between flex-wrap gap-2">
                    <div>
                        <h2 class="crm-card-title">Tren Leads Masuk vs Proyek Win Bulanan</h2>
                        <div class="crm-card-sub">Pergerakan volume prospek masuk dibanding proyek yang berhasil dimenangkan dalam 6 bulan terakhir</div>
                    </div>
                    <span class="badge-pill-soft" style="background: #ECFDF5; color: var(--ta-green);">6 Bulan Terakhir</span>
                </div>
                <div class="crm-chart-box tall">
                    <?php if ($hasTrendData): ?>
                        <canvas id="chartMonthlyTrend"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-navy"><i class="bi bi-graph-up"></i></div>
                            <div class="crm-empty-title">Belum Ada Tren Bulanan Tercatat</div>
                            <p class="crm-empty-desc">Grafik pergerakan leads masuk vs proyek Win 6 bulan terakhir akan tampil setelah ada data prospek.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- BARIS GRAFIK 3: Statistik Indikator Kemenangan (Win) & Kekalahan (Loss) Berdampingan (Full-width 1 kolom di Mobile <= 900px) -->
    <div class="row g-4 mb-4 crm-charts-grid-2x2">
        <div class="col-lg-6 crm-chart-full-mobile">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <h2 class="crm-card-title">Statistik Indikator Kemenangan (Win)</h2>
                        <div class="crm-card-sub">Distribusi faktor utama kemenangan proyek berdasarkan indikator</div>
                    </div>
                    <span class="badge-pill-soft" style="<?= $hasWinIndData ? 'background: #ECFDF5; color: #047857;' : 'background: #F1F5F9; color: #64748B;' ?>">
                        <?= $hasWinIndData ? 'Live Win' : 'Belum Ada Data' ?>
                    </span>
                </div>
                <div class="crm-chart-box tall">
                    <?php if ($hasWinIndData): ?>
                        <canvas id="chartWinIndicators"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-green"><i class="bi bi-trophy-fill"></i></div>
                            <div class="crm-empty-title">Belum Ada Indikator Kemenangan</div>
                            <p class="crm-empty-desc">Statistik faktor kemenangan akan tampil otomatis setelah ada prospek yang ditutup menjadi Win.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6 crm-chart-full-mobile">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <h2 class="crm-card-title">Statistik Indikator Kekalahan (Loss)</h2>
                        <div class="crm-card-sub">Distribusi faktor utama kegagalan penawaran berdasarkan indikator</div>
                    </div>
                    <span class="badge-pill-red" style="<?= $hasLossIndData ? '' : 'background: #F1F5F9; color: #64748B;' ?>">
                        <?= $hasLossIndData ? 'Live Loss' : 'Belum Ada Data' ?>
                    </span>
                </div>
                <div class="crm-chart-box tall">
                    <?php if ($hasLossIndData): ?>
                        <canvas id="chartLossIndicators"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-rose"><i class="bi bi-x-octagon-fill"></i></div>
                            <div class="crm-empty-title">Belum Ada Indikator Kekalahan</div>
                            <p class="crm-empty-desc">Statistik faktor kegagalan akan tampil otomatis setelah ada prospek yang ditutup menjadi Loss.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- BARIS GRAFIK 4: Performa PIC Sales + Efektivitas Sumber Lead (Win vs Loss per Channel) -->
    <div class="row g-4 crm-charts-grid-2x2">
        <div class="col-lg-6">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div>
                        <h2 class="crm-card-title">Performa &amp; Beban Kerja PIC Sales</h2>
                        <div class="crm-card-sub">Komposisi leads aktif, proyek Win, dan Loss per staf penanggung jawab</div>
                    </div>
                    <span class="badge-pill-soft" style="background: #EFF6FF; color: var(--ta-navy);">PIC Sales</span>
                </div>
                <div class="crm-chart-box tall">
                    <?php if ($hasPicData): ?>
                        <canvas id="chartPicWorkload"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-navy"><i class="bi bi-people-fill"></i></div>
                            <div class="crm-empty-title">Belum Ada Data Performa PIC Sales</div>
                            <p class="crm-empty-desc">Komposisi beban kerja PIC akan muncul setelah ada prospek yang ditugaskan kepada staf.</p>
                            <a href="/leads/index.php?open=tambah_lead" class="btn-toolbar-orange mt-3" style="font-size: 12.5px; padding: 0.38rem 0.9rem;">
                                <i class="bi bi-plus-lg"></i> Tambah Lead Baru
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="analytics-card crm-analytics-card">
                <div class="d-flex align-items-start justify-content-between flex-wrap gap-2">
                    <div>
                        <h2 class="crm-card-title">Efektivitas Sumber Lead (Win vs Loss per Channel)</h2>
                        <div class="crm-card-sub">Perbandingan proyek Win, leads aktif, dan proyek Loss dari tiap sumber informasi</div>
                    </div>
                    <span class="badge-pill-soft" style="background: #ECFDF5; color: #047857; border: 1px solid rgba(16, 185, 129, 0.25);">
                        <i class="bi bi-award-fill me-1"></i><?= htmlspecialchars($topChannelBadgeText) ?>
                    </span>
                </div>
                <div class="crm-chart-box tall">
                    <?php if ($hasChOutcomeData): ?>
                        <canvas id="chartChannelOutcome"></canvas>
                    <?php else: ?>
                        <div class="crm-empty-state">
                            <div class="crm-empty-icon theme-orange"><i class="bi bi-bar-chart-steps"></i></div>
                            <div class="crm-empty-title">Belum Ada Data Sumber Lead</div>
                            <p class="crm-empty-desc">Perbandingan proyek Win, Aktif, dan Loss per channel akan tampil setelah ada prospek tercatat.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<script src="/assets/vendor/chart.umd.min.js"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    const isCompactViewport = window.innerWidth <= 900;
    const crmCharts = [];
    Chart.defaults.font.family = "'Inter', -apple-system, BlinkMacSystemFont, sans-serif";
    Chart.defaults.font.size = isCompactViewport ? 10 : 13;
    Chart.defaults.color = '#475569';

    // Custom positioner untuk grafik Donat agar tooltip selalu di luar tepi lingkaran (outerRadius + 12) dan tumbuh keluar menjauhi angka tengah
    if (Chart.Tooltip && Chart.Tooltip.positioners) {
        Chart.Tooltip.positioners.outsideDonut = function (items) {
            if (!items || !items.length) return false;
            const el = items[0].element;
            if (!el || typeof el.startAngle !== 'number' || typeof el.outerRadius !== 'number') {
                return Chart.Tooltip.positioners.average.call(this, items);
            }
            const midAngle = (el.startAngle + el.endAngle) / 2;
            const cos = Math.cos(midAngle);
            const sin = Math.sin(midAngle);
            const r = el.outerRadius + 12;
            const isRightSide = cos >= 0;
            return {
                x: el.x + (Math.abs(cos) < 0.15 ? (isRightSide ? r : -r) : cos * r),
                y: el.y + sin * r,
                xAlign: isRightSide ? 'left' : 'right',
                yAlign: 'center'
            };
        };
    }

    function wrapTooltipLines(text, maxLen) {
        const str = String(text || '').trim();
        const limit = maxLen || (isCompactViewport ? 22 : 28);
        if (!str || str.length <= limit) return str;
        const words = str.split(/\s+/);
        const lines = [];
        let line = '';
        words.forEach(function (w) {
            if (!line) {
                line = w;
            } else if ((line + ' ' + w).length <= limit) {
                line += ' ' + w;
            } else {
                lines.push(line);
                line = w;
            }
        });
        if (line) lines.push(line);
        return lines;
    }

    let crmMobileTipEl = null;
    function getCrmMobileTipEl() {
        if (crmMobileTipEl) return crmMobileTipEl;
        crmMobileTipEl = document.createElement('div');
        crmMobileTipEl.id = 'taCrmFloatingTooltip';
        crmMobileTipEl.style.cssText = [
            'position:fixed',
            'z-index:1065',
            'pointer-events:none',
            'background:rgba(15,23,42,0.94)',
            'color:#F8FAFC',
            'border:1px solid rgba(255,255,255,0.14)',
            'border-radius:10px',
            'padding:10px 12px',
            'font-size:11px',
            'line-height:1.38',
            'max-width:min(230px, calc(100vw - 24px))',
            'box-shadow:0 12px 28px rgba(15,23,42,0.32)',
            'opacity:0',
            'transition:opacity 0.12s ease',
            'word-break:break-word'
        ].join(';');
        document.body.appendChild(crmMobileTipEl);
        return crmMobileTipEl;
    }

    function crmMobileExternalTooltip(context) {
        const { chart, tooltip } = context;
        const el = getCrmMobileTipEl();
        if (tooltip.opacity === 0) {
            el.style.opacity = '0';
            return;
        }
        let html = '';
        if (tooltip.title && tooltip.title.length) {
            html += '<div style="font-weight:700;color:#FFFFFF;margin-bottom:4px;font-size:11.5px;">' +
                tooltip.title.map(function (t) { return String(t).replace(/</g, '&lt;'); }).join('<br>') +
                '</div>';
        }
        if (tooltip.body && tooltip.body.length) {
            tooltip.body.forEach(function (b, i) {
                const colors = tooltip.labelColors && tooltip.labelColors[i];
                const bg = colors ? colors.backgroundColor : '#F38218';
                const lines = (b.lines || []).map(function (l) { return String(l).replace(/</g, '&lt;'); }).join('<br>');
                html += '<div style="display:flex;align-items:flex-start;gap:6px;margin-top:2px;">' +
                    '<span style="width:8px;height:8px;border-radius:2px;margin-top:3px;flex-shrink:0;background:' + bg + ';"></span>' +
                    '<span>' + lines + '</span></div>';
            });
        }
        el.innerHTML = html;
        el.style.opacity = '1';

        const rect = chart.canvas.getBoundingClientRect();
        const tipW = el.offsetWidth || 165;
        const tipH = el.offsetHeight || 52;
        const pad = 12;
        let left = rect.left + tooltip.caretX - (tipW / 2);
        let top  = rect.top + tooltip.caretY - tipH - 14;

        // Untuk donat: selalu posisikan di luar lingkaran agar tidak menutupi angka tengah
        if (chart.config && chart.config.type === 'doughnut' && chart.chartArea) {
            const topAboveRing = rect.top + chart.chartArea.top - tipH - 10;
            const topBelowRing = rect.top + chart.chartArea.bottom + 10;
            top = (topAboveRing >= pad) ? topAboveRing : topBelowRing;
        } else if (top < pad) {
            top = rect.top + tooltip.caretY + 14;
        }

        if (left < pad) left = pad;
        if (left + tipW > window.innerWidth - pad) left = window.innerWidth - tipW - pad;
        if (top + tipH > window.innerHeight - pad) top = window.innerHeight - tipH - pad;
        if (top < pad) top = pad;
        el.style.left = Math.round(left) + 'px';
        el.style.top  = Math.round(top) + 'px';
    }

    if (isCompactViewport) {
        window.addEventListener('scroll', function () {
            if (crmMobileTipEl) crmMobileTipEl.style.opacity = '0';
        }, { passive: true });
    }

    const commonTooltip = isCompactViewport ? {
        enabled: false,
        external: crmMobileExternalTooltip,
        confine: true,
        caretPadding: 14,
        cornerRadius: 10,
        padding: { top: 10, bottom: 10, left: 12, right: 12 },
        displayColors: true,
    } : {
        backgroundColor: 'rgba(15, 23, 42, 0.94)',
        titleColor: '#FFFFFF',
        bodyColor: '#F1F5F9',
        cornerRadius: 10,
        padding: { top: 10, bottom: 10, left: 12, right: 12 },
        caretPadding: 10,
        confine: true,
        displayColors: true,
    };

    const centerChannelOverlayPlugin = {
        id: 'centerChannelOverlay',
        afterLayout: function (chart) {
            const wrap = chart.canvas && chart.canvas.parentElement;
            if (!wrap) return;
            const overlay = wrap.querySelector('.channel-center-kpi');
            if (!overlay || !chart.chartArea) return;
            const cx = (chart.chartArea.left + chart.chartArea.right) / 2;
            const cy = (chart.chartArea.top + chart.chartArea.bottom) / 2;
            overlay.style.left = cx + 'px';
            overlay.style.top  = cy + 'px';
        }
    };

    // a. Sales Funnel Conversion (Horizontal Bar Chart)
    const ctxFunnel = document.getElementById('chartFunnelConv');
    if (ctxFunnel) {
        const funnelData = <?= json_encode($funnelValues) ?>;
        const baseCount = Math.max(1, funnelData[0] || 1);
        new Chart(ctxFunnel, {
            type: 'bar',
            data: {
                labels: <?= json_encode($funnelLabels) ?>,
                datasets: [{
                    label: 'Jumlah Prospek',
                    data: funnelData,
                    backgroundColor: ['#062A4E', '#0D559B', '#F38218', '#135E38'],
                    borderRadius: 9,
                    barThickness: isCompactViewport ? 15 : 26,
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        ...commonTooltip,
                        confine: true,
                        callbacks: {
                            title: function (items) {
                                return items.length ? wrapTooltipLines(items[0].label, 24) : '';
                            },
                            label: function (ctx) {
                                const ratio = Math.round((ctx.parsed.x / baseCount) * 100);
                                return wrapTooltipLines(` ${ctx.parsed.x} Prospek (${ratio}% dari New Lead)`, 24);
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        ticks: { stepSize: 2, precision: 0 },
                        grid: { color: 'rgba(13, 85, 155, 0.08)' },
                        border: { display: false }
                    },
                    y: {
                        ticks: { color: '#062A4E', font: { weight: '600' } },
                        grid: { display: false },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // b. Efektivitas Sumber Lead / Channel (Doughnut Chart)
    const ctxChannel = document.getElementById('chartLeadChannel');
    if (ctxChannel) {
        new Chart(ctxChannel, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode($channelLabels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [{
                    data: <?= json_encode($channelValues) ?>,
                    backgroundColor: ['#135E38', '#F38218', '#0D559B', '#64748B'],
                    borderWidth: isCompactViewport ? 2 : 3,
                    borderColor: 'rgba(244, 248, 253, 0.95)',
                    hoverOffset: 7,
                }]
            },
            plugins: [centerChannelOverlayPlugin],
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '75%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, pointStyle: 'circle', padding: isCompactViewport ? 6 : 14, boxWidth: isCompactViewport ? 7 : 10, color: '#062A4E', font: { size: isCompactViewport ? 9.5 : 12.5, weight: '500' } }
                    },
                    tooltip: {
                        ...commonTooltip,
                        position: 'outsideDonut',
                        caretPadding: 12,
                        confine: true,
                        callbacks: {
                            title: function (items) {
                                return items.length ? wrapTooltipLines(items[0].label, 24) : '';
                            },
                            label: function (ctx) {
                                const tot = ctx.dataset.data.reduce((a, b) => a + b, 0);
                                const pct = tot > 0 ? Math.round((ctx.parsed / tot) * 100) : 0;
                                return ` ${ctx.parsed} Prospek (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });
    }

    // c. Tren Leads Masuk vs Proyek Win Bulanan (Multi-Line Chart)
    const ctxTrend = document.getElementById('chartMonthlyTrend');
    if (ctxTrend) {
        new Chart(ctxTrend, {
            type: 'line',
            data: {
                labels: <?= json_encode($trendLabels) ?>,
                datasets: [
                    {
                        label: 'Leads Masuk',
                        data: <?= json_encode($trendMasuk) ?>,
                        borderColor: '#0D559B',
                        backgroundColor: 'rgba(13, 85, 155, 0.14)',
                        fill: true,
                        tension: 0.35,
                        borderWidth: 3,
                        pointRadius: 5,
                        pointBackgroundColor: '#0D559B',
                        pointBorderColor: '#FFFFFF',
                        pointBorderWidth: 2,
                    },
                    {
                        label: 'Proyek Win',
                        data: <?= json_encode($trendWin) ?>,
                        borderColor: '#F38218',
                        backgroundColor: 'rgba(243, 130, 24, 0.16)',
                        fill: true,
                        tension: 0.35,
                        borderWidth: 3,
                        pointRadius: 5,
                        pointBackgroundColor: '#F38218',
                        pointBorderColor: '#FFFFFF',
                        pointBorderWidth: 2,
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                layout: {
                    padding: { left: 12, right: 16, top: 8 }
                },
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: { usePointStyle: true, pointStyle: 'circle', padding: 16, color: '#062A4E', font: { weight: '600' } }
                    },
                    tooltip: commonTooltip
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 2, precision: 0 },
                        grid: { color: 'rgba(13, 85, 155, 0.08)' },
                        border: { display: false }
                    },
                    x: {
                        ticks: { color: '#062A4E', font: { weight: '600' } },
                        grid: { display: false },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // d. Performa & Beban Kerja PIC Sales (Stacked Bar Chart)
    const ctxPic = document.getElementById('chartPicWorkload');
    if (ctxPic) {
        new Chart(ctxPic, {
            type: 'bar',
            data: {
                labels: <?= json_encode($picLabels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [
                    {
                        label: 'Leads Aktif',
                        data: <?= json_encode($picAktif) ?>,
                        backgroundColor: '#0D559B',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    },
                    {
                        label: 'Win',
                        data: <?= json_encode($picWin) ?>,
                        backgroundColor: '#135E38',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    },
                    {
                        label: 'Loss',
                        data: <?= json_encode($picLoss) ?>,
                        backgroundColor: '#EF4444',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, pointStyle: 'circle', padding: 14, color: '#062A4E', font: { weight: '500' } }
                    },
                    tooltip: commonTooltip
                },
                scales: {
                    x: {
                        stacked: true,
                        ticks: { color: '#062A4E', font: { weight: '600' } },
                        grid: { display: false },
                        border: { display: false }
                    },
                    y: {
                        stacked: true,
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0 },
                        grid: { color: 'rgba(13, 85, 155, 0.08)' },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // e. Efektivitas Sumber Lead (Win vs Aktif vs Loss per Channel - Stacked Bar Chart)
    const ctxChOutcome = document.getElementById('chartChannelOutcome');
    if (ctxChOutcome) {
        new Chart(ctxChOutcome, {
            type: 'bar',
            data: {
                labels: <?= json_encode($chOutLabels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [
                    {
                        label: 'Proyek Win',
                        data: <?= json_encode($chOutWin) ?>,
                        backgroundColor: '#10B981',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    },
                    {
                        label: 'Leads Aktif',
                        data: <?= json_encode($chOutAktif) ?>,
                        backgroundColor: '#0D559B',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    },
                    {
                        label: 'Proyek Loss',
                        data: <?= json_encode($chOutLoss) ?>,
                        backgroundColor: '#F43F5E',
                        borderRadius: 8,
                        maxBarThickness: 54,
                        categoryPercentage: 0.55,
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { usePointStyle: true, pointStyle: 'circle', padding: 14, color: '#062A4E', font: { weight: '500' } }
                    },
                    tooltip: commonTooltip
                },
                scales: {
                    x: {
                        stacked: true,
                        ticks: { color: '#062A4E', font: { weight: '600' } },
                        grid: { display: false },
                        border: { display: false }
                    },
                    y: {
                        stacked: true,
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0 },
                        grid: { color: 'rgba(13, 85, 155, 0.08)' },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // f. Statistik Indikator Kemenangan (Win)
    const ctxWinInd = document.getElementById('chartWinIndicators');
    if (ctxWinInd) {
        new Chart(ctxWinInd, {
            type: 'bar',
            data: {
                labels: <?= json_encode($winIndLabels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [{
                    label: 'Jumlah Deal Win',
                    data: <?= json_encode($winIndValues) ?>,
                    backgroundColor: ['#10B981', '#059669', '#0D559B', '#14B8A6', '#06B6D4', '#84CC16'],
                    borderRadius: 8,
                    maxBarThickness: isCompactViewport ? 22 : 28,
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        ...commonTooltip,
                        confine: true,
                        callbacks: {
                            title: function (items) {
                                return items.length ? wrapTooltipLines(items[0].label, 24) : '';
                            },
                            label: function (ctx) {
                                return ` ${ctx.parsed.x} Deal Menang`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0 },
                        grid: { color: 'rgba(16, 185, 129, 0.1)' },
                        border: { display: false }
                    },
                    y: {
                        ticks: {
                            autoSkip: false,
                            color: '#062A4E',
                            font: { size: isCompactViewport ? 11 : 13, weight: '600' }
                        },
                        grid: { display: false },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // g. Statistik Indikator Kekalahan (Loss)
    const ctxLossInd = document.getElementById('chartLossIndicators');
    if (ctxLossInd) {
        new Chart(ctxLossInd, {
            type: 'bar',
            data: {
                labels: <?= json_encode($lossIndLabels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [{
                    label: 'Jumlah Proyek Loss',
                    data: <?= json_encode($lossIndValues) ?>,
                    backgroundColor: ['#F43F5E', '#DC2626', '#F38218', '#B45309', '#9F1239', '#64748B'],
                    borderRadius: 8,
                    maxBarThickness: isCompactViewport ? 22 : 28,
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        ...commonTooltip,
                        confine: true,
                        callbacks: {
                            title: function (items) {
                                return items.length ? wrapTooltipLines(items[0].label, 24) : '';
                            },
                            label: function (ctx) {
                                return ` ${ctx.parsed.x} Proyek Gagal`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0 },
                        grid: { color: 'rgba(244, 63, 94, 0.1)' },
                        border: { display: false }
                    },
                    y: {
                        ticks: {
                            autoSkip: false,
                            color: '#062A4E',
                            font: { size: isCompactViewport ? 11 : 13, weight: '600' }
                        },
                        grid: { display: false },
                        border: { display: false }
                    }
                }
            }
        });
    }
    // Resize seluruh instance Chart.js secara otomatis saat HP lipat dibuka/ditutup atau orientasi berubah
    function registerAllCanvasResize() {
        let rafId = null;
        function triggerResize() {
            if (rafId) cancelAnimationFrame(rafId);
            rafId = requestAnimationFrame(function () {
                document.querySelectorAll('canvas').forEach(function (cv) {
                    const inst = Chart.getChart(cv);
                    if (inst && typeof inst.resize === 'function') {
                        inst.resize();
                    }
                });
            });
        }
        window.addEventListener('resize', triggerResize);
        window.addEventListener('orientationchange', function () { setTimeout(triggerResize, 120); });
    }
    registerAllCanvasResize();
})();
</script>

<?php include __DIR__ . '/../layout/footer.php'; ?>

