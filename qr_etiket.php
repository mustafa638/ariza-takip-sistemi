<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

varsayilanLokasyonlariHazirla($db);
varsayilanCihazlariHazirla($db);

$norm_rol = rolNormalizeEt($_SESSION['rol'] ?? 'kullanici');
$cihaz_modu = isset($_GET['asset_id']) || (isset($_GET['all_assets']) && $_GET['all_assets'] === '1');
$geri_url = panelSayfasiGetir($norm_rol) . '?sayfa=' . ($cihaz_modu ? 'cihaz_envanteri' : 'qr_merkezi');

$protokol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$dizin = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
$temel_url = "{$protokol}://{$host}{$dizin}";

$tum_lokasyonlar = [];
$tum_cihazlar = [];
$gosterilecek_liste = [];
$tumu_mu = false;
$secili_id = 0;

if ($cihaz_modu) {
    $tum_cihazlar = $db->query("
        SELECT c.*, l.region_or_building
        FROM cihazlar c
        LEFT JOIN locations_units l ON l.location_id = c.location_id
        ORDER BY c.cihaz_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $tumu_mu = isset($_GET['all_assets']) && $_GET['all_assets'] === '1';
    $secili_id = (int) ($_GET['asset_id'] ?? 0);

    if ($tumu_mu) {
        $gosterilecek_liste = $tum_cihazlar;
    } else {
        foreach ($tum_cihazlar as $ch) {
            if ($secili_id > 0 && (int) $ch['cihaz_id'] === $secili_id) {
                $gosterilecek_liste = [$ch];
                break;
            }
        }
        if (empty($gosterilecek_liste) && !empty($tum_cihazlar)) {
            $gosterilecek_liste = [$tum_cihazlar[0]];
            $secili_id = (int) $tum_cihazlar[0]['cihaz_id'];
        }
    }
} else {
    $tum_lokasyonlar = $db->query("SELECT * FROM locations_units ORDER BY location_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $tumu_mu = isset($_GET['all']) && $_GET['all'] === '1';
    $secili_id = (int) ($_GET['location_id'] ?? 0);

    if ($tumu_mu) {
        $gosterilecek_liste = $tum_lokasyonlar;
    } else {
        foreach ($tum_lokasyonlar as $lk) {
            if ($secili_id > 0 && (int) $lk['location_id'] === $secili_id) {
                $gosterilecek_liste = [$lk];
                break;
            }
        }
        if (empty($gosterilecek_liste) && !empty($tum_lokasyonlar)) {
            $gosterilecek_liste = [$tum_lokasyonlar[0]];
            $secili_id = (int) $tum_lokasyonlar[0]['location_id'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Kod Etiketi — ServisMasası</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 30px 16px 50px;
            font-family: 'DM Sans', sans-serif;
            background: radial-gradient(circle at 50% 0%, #101b33 0%, #070d19 100%);
            color: #0f172a;
            min-height: 100vh;
            display: flex; flex-direction: column; align-items: center; gap: 22px;
        }
        .toolbar {
            width: min(100%, 760px);
            display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
            background: #0f182b; border: 1px solid #1c2a44; border-radius: 16px; padding: 14px 18px; color: #f8fafc;
            box-shadow: 0 18px 40px rgba(0,0,0,0.4);
        }
        .toolbar-group {
            display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
        }
        .loc-select {
            background: #081020; color: #f8fafc; border: 1px solid #293d61;
            border-radius: 10px; padding: 9px 12px; font-family: inherit; font-size: 13.5px; font-weight: 600;
            outline: none; max-width: 300px;
        }
        .btn-act {
            padding: 9px 16px; border-radius: 10px; border: 0; font-family: inherit;
            font-size: 13.5px; font-weight: 700; cursor: pointer; text-decoration: none;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        }
        .btn-back { background: #172540; color: #cbd5e1; border: 1px solid #293d61; }
        .btn-back:hover { background: #1f3154; color: #ffffff; }
        .btn-print { background: linear-gradient(135deg, #3b82f6, #2563eb); color: #ffffff; }
        .posters-wrap {
            width: min(100%, 760px);
            display: flex; flex-direction: column; align-items: center; gap: 28px;
        }
        .qr-poster {
            width: min(100%, 480px);
            background: #ffffff; border-radius: 22px; padding: 36px 32px;
            text-align: center; box-shadow: 0 24px 60px rgba(0,0,0,0.55);
            border: 2px solid #e2e8f0;
        }
        .poster-brand {
            font-family: 'Manrope', sans-serif; font-size: 24px; font-weight: 800; color: #0f172a; margin-bottom: 4px;
        }
        .poster-brand span { color: #2563eb; }
        .poster-tag {
            display: inline-block; background: #eff6ff; color: #1d4ed8; font-size: 11.5px; font-weight: 800;
            letter-spacing: 0.08em; text-transform: uppercase; padding: 5px 12px; border-radius: 999px; margin-bottom: 18px;
        }
        .qr-frame {
            width: 248px; height: 248px; margin: 0 auto 20px;
            padding: 12px; border: 3px solid #2563eb; border-radius: 20px;
            display: grid; place-items: center; background: #ffffff;
        }
        .qr-frame img, .qr-frame canvas { width: 100%; height: 100%; object-fit: contain; display: block; }
        .loc-title { font-family: 'Manrope', sans-serif; font-size: 21px; font-weight: 800; margin: 0 0 6px; color: #0f172a; }
        .loc-sub { font-size: 14px; color: #475569; margin: 0 0 16px; font-weight: 500; line-height: 1.45; }
        .how-to {
            background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 12px;
            padding: 12px 14px; font-size: 12.5px; color: #334155; line-height: 1.55;
        }
        .direct-link {
            margin-top: 12px; font-size: 11px; color: #64748b; word-break: break-all;
        }
        @media (max-width: 560px) {
            .toolbar { flex-direction: column; align-items: stretch; }
            .toolbar-group { width: 100%; justify-content: space-between; }
            .loc-select { max-width: 100%; width: 100%; }
            .qr-poster { padding: 26px 18px; }
            .qr-frame { width: 210px; height: 210px; }
        }
        @media print {
            body { background: #ffffff; padding: 0; gap: 0; }
            .no-print { display: none !important; }
            .posters-wrap { width: 100%; gap: 0; }
            .qr-poster {
                box-shadow: none; border: 2px solid #0f172a;
                width: 100%; max-width: 460px; margin: 12px auto;
                page-break-inside: avoid;
                page-break-after: always;
            }
            .qr-poster:last-child { page-break-after: auto; }
        }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <div class="toolbar-group">
            <a href="<?= htmlspecialchars($geri_url) ?>" class="btn-act btn-back">
                <?= $cihaz_modu ? '← Envantere Dön' : '← QR Merkezine Dön' ?>
            </a>
            <?php if ($cihaz_modu && !empty($tum_cihazlar)): ?>
                <select class="loc-select" aria-label="Cihaz seçin" onchange="if(this.value==='all'){window.location.href='qr_etiket.php?all_assets=1';}else{window.location.href='qr_etiket.php?asset_id='+this.value;}">
                    <option value="all" <?= $tumu_mu ? 'selected' : '' ?>>🖥️ Tüm Cihazlar (<?= count($tum_cihazlar) ?> Etiket)</option>
                    <?php foreach ($tum_cihazlar as $tc): ?>
                        <option value="<?= (int) $tc['cihaz_id'] ?>" <?= (!$tumu_mu && (int) $tc['cihaz_id'] === $secili_id) ? 'selected' : '' ?>>
                            🖥️ <?= htmlspecialchars($tc['cihaz_kodu'] . ' — ' . $tc['cihaz_adi']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php elseif (!$cihaz_modu && !empty($tum_lokasyonlar)): ?>
                <select class="loc-select" aria-label="QR konumu seçin" onchange="if(this.value==='all'){window.location.href='qr_etiket.php?all=1';}else{window.location.href='qr_etiket.php?location_id='+this.value;}">
                    <option value="all" <?= $tumu_mu ? 'selected' : '' ?>>📋 Tüm Bölgeler (<?= count($tum_lokasyonlar) ?> Etiket)</option>
                    <?php foreach ($tum_lokasyonlar as $tl): ?>
                        <option value="<?= (int) $tl['location_id'] ?>" <?= (!$tumu_mu && (int) $tl['location_id'] === $secili_id) ? 'selected' : '' ?>>
                            📍 <?= htmlspecialchars($tl['region_or_building']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </div>
        <button type="button" onclick="window.print()" class="btn-act btn-print">🖨️ QR Etiketi Yazdır</button>
    </div>

    <div class="posters-wrap">
        <?php if ($cihaz_modu): ?>
            <?php foreach ($gosterilecek_liste as $cihaz):
                $aid = (int) $cihaz['cihaz_id'];
                $qr_hedef_url = "{$temel_url}/kullanici_paneli.php?sayfa=yeni_ariza&qr_asset={$aid}";
                $qr_img_src = "https://api.qrserver.com/v1/create-qr-code/?size=280x280&margin=8&data=" . urlencode($qr_hedef_url);
                $konum_satir = trim(($cihaz['region_or_building'] ?? '') . (!empty($cihaz['detay_konum']) ? ' · ' . $cihaz['detay_konum'] : ''));
            ?>
                <article class="qr-poster">
                    <div class="poster-brand">servis<span>masası</span></div>
                    <div class="poster-tag">🖥️ CİHAZ QR ETİKETİ · <?= htmlspecialchars($cihaz['cihaz_kodu']) ?></div>

                    <div class="qr-frame">
                        <img class="qr-poster-img" src="<?= htmlspecialchars($qr_img_src) ?>" data-seed="<?= htmlspecialchars($qr_hedef_url) ?>" alt="Cihaz QR Kod">
                    </div>

                    <h1 class="loc-title"><?= htmlspecialchars($cihaz['cihaz_adi']) ?></h1>
                    <p class="loc-sub">
                        <?= htmlspecialchars(($cihaz['marka_model'] ?: $cihaz['kategori']) . (!empty($cihaz['seri_no']) ? ' · S/N: ' . $cihaz['seri_no'] : '')) ?>
                        <?= $konum_satir !== '' ? '<br>📍 ' . htmlspecialchars($konum_satir) : '' ?>
                    </p>

                    <div class="how-to">
                        <strong>Cihaz Arıza Bildirimi</strong><br>
                        Bu cihazda arıza oluştuğunda QR kodu kameranızla okutun. Cihaz kimliği, kategori ve konum bilgileri otomatik seçili açılacaktır.
                    </div>

                    <div class="direct-link"><?= htmlspecialchars($qr_hedef_url) ?></div>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <?php foreach ($gosterilecek_liste as $lokasyon):
                $lid = (int) $lokasyon['location_id'];
                $qr_hedef_url = "{$temel_url}/kullanici_paneli.php?sayfa=yeni_ariza&qr_loc={$lid}";
                $qr_img_src = "https://api.qrserver.com/v1/create-qr-code/?size=280x280&margin=8&data=" . urlencode($qr_hedef_url);
            ?>
                <article class="qr-poster">
                    <div class="poster-brand">servis<span>masası</span></div>
                    <div class="poster-tag">📱 HIZLI ARIZA BİLDİRİM NOKTASI · #<?= $lid ?></div>

                    <div class="qr-frame">
                        <img class="qr-poster-img" src="<?= htmlspecialchars($qr_img_src) ?>" data-seed="<?= htmlspecialchars($qr_hedef_url) ?>" alt="QR Kod">
                    </div>

                    <h1 class="loc-title"><?= htmlspecialchars($lokasyon['region_or_building']) ?></h1>
                    <p class="loc-sub">
                        <?= htmlspecialchars($lokasyon['floor_and_section'] ?: 'Genel Bölüm') ?>
                        <?= !empty($lokasyon['contact_phone']) ? ' · ☎️ ' . htmlspecialchars($lokasyon['contact_phone']) : '' ?>
                    </p>

                    <div class="how-to">
                        <strong>Nasıl Kullanılır?</strong><br>
                        Telefonunuzun kamerasıyla bu QR kodu okutun. Bina ve birim bilginiz otomatik seçili olarak arıza bildirim ekranı açılacaktır.
                    </div>

                    <div class="direct-link"><?= htmlspecialchars($qr_hedef_url) ?></div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <script>
        (function() {
            const drawFallback = (img) => {
                const seed = img.getAttribute('data-seed') || 'servismasasi';
                const canvas = document.createElement('canvas');
                canvas.width = 220;
                canvas.height = 220;
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, 220, 220);
                ctx.fillStyle = '#0f172a';
                let h = 2166136261;
                for (let i = 0; i < seed.length; i++) {
                    h ^= seed.charCodeAt(i);
                    h = Math.imul(h, 16777619);
                }
                const drawFinder = (ox, oy) => {
                    ctx.fillRect(ox, oy, 56, 56);
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(ox + 8, oy + 8, 40, 40);
                    ctx.fillStyle = '#2563eb';
                    ctx.fillRect(ox + 16, oy + 16, 24, 24);
                    ctx.fillStyle = '#0f172a';
                };
                drawFinder(10, 10);
                drawFinder(154, 10);
                drawFinder(10, 154);
                for (let r = 0; r < 21; r++) {
                    for (let c = 0; c < 21; c++) {
                        if ((r < 8 && c < 8) || (r < 8 && c > 12) || (r > 12 && c < 8)) continue;
                        h ^= (r * 31 + c * 17);
                        h = Math.imul(h, 16777619);
                        if ((h & 3) === 0 || (h & 5) === 1) {
                            ctx.fillRect(10 + c * 9.5, 10 + r * 9.5, 7.5, 7.5);
                        }
                    }
                }
                img.replaceWith(canvas);
            };

            document.querySelectorAll('.qr-poster-img').forEach((img) => {
                img.addEventListener('error', () => drawFallback(img));
            });
        })();
    </script>
</body>
</html>
