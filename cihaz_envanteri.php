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
$ana_panel_url = panelSayfasiGetir($norm_rol);
$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');

if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_cihaz']) && !isset($_GET['detay_id']) && !isset($_GET['duzenle_id'])) {
    header("Location: {$ana_panel_url}?sayfa=cihaz_envanteri");
    exit;
}

$mesaj = '';
$hata = '';

// 1. YÖNETİCİ: YENİ CİHAZ EKLEME VEYA DÜZENLEME
if ($norm_rol === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cihaz_kaydet'])) {
    $duzenle_id    = (int) ($_POST['cihaz_id'] ?? 0);
    $kod           = strtoupper(trim($_POST['cihaz_kodu'] ?? ''));
    $cihaz_adi     = trim($_POST['cihaz_adi'] ?? '');
    $kategori      = trim($_POST['kategori'] ?? 'Bilgisayar');
    $marka_model   = trim($_POST['marka_model'] ?? '');
    $seri_no       = trim($_POST['seri_no'] ?? '');
    $location_id   = !empty($_POST['location_id']) ? (int) $_POST['location_id'] : null;
    $detay_konum   = trim($_POST['detay_konum'] ?? '');
    $zimmet_kisi   = trim($_POST['zimmet_kisi'] ?? '');
    $alim_tarihi   = !empty($_POST['alim_tarihi']) ? $_POST['alim_tarihi'] : null;
    $garanti_bitis = !empty($_POST['garanti_bitis']) ? $_POST['garanti_bitis'] : null;
    $durum         = $_POST['durum'] ?? 'Aktif';
    $notlar        = trim($_POST['notlar'] ?? '');

    if (!in_array($durum, ['Aktif', 'Bakımda', 'Kullanım Dışı'], true)) {
        $durum = 'Aktif';
    }

    if ($kod === '' || $cihaz_adi === '') {
        $hata = "Cihaz kodu ve cihaz adı zorunludur.";
    } else {
        $cakisma = $db->prepare("SELECT cihaz_id FROM cihazlar WHERE cihaz_kodu = :k AND cihaz_id != :id LIMIT 1");
        $cakisma->execute([':k' => $kod, ':id' => $duzenle_id]);
        if ($cakisma->fetchColumn()) {
            $hata = "'{$kod}' cihaz kodu sistemde başka bir cihaza tanımlı.";
        } elseif ($duzenle_id > 0) {
            $guncelle = $db->prepare("
                UPDATE cihazlar SET
                    cihaz_kodu = :kod, cihaz_adi = :ad, kategori = :kat, marka_model = :mm,
                    seri_no = :sn, location_id = :loc, detay_konum = :dkon, zimmet_kisi = :zim,
                    alim_tarihi = :alim, garanti_bitis = :gar, durum = :dur, notlar = :notlar
                WHERE cihaz_id = :id
            ");
            $guncelle->execute([
                ':kod'    => $kod,
                ':ad'     => $cihaz_adi,
                ':kat'    => $kategori,
                ':mm'     => $marka_model,
                ':sn'     => $seri_no,
                ':loc'    => $location_id,
                ':dkon'   => $detay_konum,
                ':zim'    => $zimmet_kisi,
                ':alim'   => $alim_tarihi,
                ':gar'    => $garanti_bitis,
                ':dur'    => $durum,
                ':notlar' => $notlar,
                ':id'     => $duzenle_id
            ]);
            sistemLogla($db, 'Cihaz Envanteri', 'Cihaz Güncellendi', "{$kod} — {$cihaz_adi} bilgileri güncellendi.");
            $mesaj = "{$kod} ({$cihaz_adi}) cihaz kaydı güncellendi.";
        } else {
            $ekle = $db->prepare("
                INSERT INTO cihazlar (
                    cihaz_kodu, cihaz_adi, kategori, marka_model, seri_no,
                    location_id, detay_konum, zimmet_kisi, alim_tarihi, garanti_bitis, durum, notlar
                ) VALUES (
                    :kod, :ad, :kat, :mm, :sn, :loc, :dkon, :zim, :alim, :gar, :dur, :notlar
                )
            ");
            $ekle->execute([
                ':kod'    => $kod,
                ':ad'     => $cihaz_adi,
                ':kat'    => $kategori,
                ':mm'     => $marka_model,
                ':sn'     => $seri_no,
                ':loc'    => $location_id,
                ':dkon'   => $detay_konum,
                ':zim'    => $zimmet_kisi,
                ':alim'   => $alim_tarihi,
                ':gar'    => $garanti_bitis,
                ':dur'    => $durum,
                ':notlar' => $notlar
            ]);
            sistemLogla($db, 'Cihaz Envanteri', 'Yeni Cihaz Eklendi', "{$kod} — {$cihaz_adi} ({$marka_model}) envantere eklendi.");
            $mesaj = "{$kod} ({$cihaz_adi}) kurumsal envantere başarıyla eklendi.";
        }
    }
}

// 2. YÖNETİCİ & PERSONEL: CİHAZ DURUMU HIZLI GÜNCELLEME
if (in_array($norm_rol, ['admin', 'personel'], true) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cihaz_durum_guncelle'])) {
    $hedef_id = (int) ($_POST['cihaz_id'] ?? 0);
    $yeni_durum = $_POST['yeni_durum'] ?? 'Aktif';
    if ($hedef_id > 0 && in_array($yeni_durum, ['Aktif', 'Bakımda', 'Kullanım Dışı'], true)) {
        $db->prepare("UPDATE cihazlar SET durum = :d WHERE cihaz_id = :id")
           ->execute([':d' => $yeni_durum, ':id' => $hedef_id]);
        sistemLogla($db, 'Cihaz Envanteri', 'Cihaz Durumu Güncellendi', "Cihaz #{$hedef_id} durumu '{$yeni_durum}' yapıldı.");
        $mesaj = "Cihaz durumu '{$yeni_durum}' olarak güncellendi.";
    }
}

// 3. YÖNETİCİ: CİHAZ SİLME (İlişkisel Bütünlük Korumalı)
if ($norm_rol === 'admin' && isset($_GET['sil_cihaz'])) {
    $sil_id = (int) $_GET['sil_cihaz'];
    if ($sil_id > 0) {
        $bul = $db->prepare("SELECT cihaz_kodu, cihaz_adi FROM cihazlar WHERE cihaz_id = :id LIMIT 1");
        $bul->execute([':id' => $sil_id]);
        $sil_row = $bul->fetch(PDO::FETCH_ASSOC);
        if ($sil_row) {
            $db->prepare("UPDATE arizalar SET asset_id = NULL WHERE asset_id = :id")->execute([':id' => $sil_id]);
            $db->prepare("UPDATE periyodik_bakimlar SET asset_id = NULL WHERE asset_id = :id")->execute([':id' => $sil_id]);
            $db->prepare("DELETE FROM cihazlar WHERE cihaz_id = :id")->execute([':id' => $sil_id]);
            sistemLogla($db, 'Cihaz Envanteri', 'Cihaz Silindi', "{$sil_row['cihaz_kodu']} — {$sil_row['cihaz_adi']} silindi.");
            $mesaj = "{$sil_row['cihaz_kodu']} cihaz kaydı envanterden kaldırıldı.";
        }
    }
    if (!$is_partial) {
        header("Location: {$ana_panel_url}?sayfa=cihaz_envanteri");
        exit;
    }
}

// Tüm cihazları, bağlı konum bilgisini, toplam arıza sayısını ve onaylanan parça maliyetini çek
$envanter_sql = "
    SELECT c.*,
           l.region_or_building, l.floor_and_section,
           (SELECT COUNT(*) FROM arizalar a WHERE a.asset_id = c.cihaz_id) AS ariza_sayisi,
           (SELECT COUNT(*) FROM arizalar a2 WHERE a2.asset_id = c.cihaz_id AND a2.durum NOT IN ('Çözüldü', 'İptal Edildi')) AS acik_ariza_sayisi,
           COALESCE((
               SELECT SUM(ti.parca_maliyeti)
               FROM technical_interventions ti
               INNER JOIN arizalar a3 ON a3.id = ti.ticket_id
               WHERE a3.asset_id = c.cihaz_id AND ti.part_request_status = 'Onaylandı'
           ), 0) AS toplam_masraf
    FROM cihazlar c
    LEFT JOIN locations_units l ON l.location_id = c.location_id
    ORDER BY c.cihaz_id DESC
";
$cihazlar = $db->query($envanter_sql)->fetchAll(PDO::FETCH_ASSOC);

$toplam_cihaz = count($cihazlar);
$garantili_sayi = 0;
$garanti_uyari_sayi = 0;
$genel_cihaz_masrafi = 0.0;

foreach ($cihazlar as $ch) {
    $gd = garantiDurumuGetir($ch['garanti_bitis'] ?? null);
    if ($gd['durum_kodu'] === 'aktif') {
        $garantili_sayi++;
    } elseif ($gd['durum_kodu'] === 'doldu' || $gd['durum_kodu'] === 'yaklasiyor') {
        $garanti_uyari_sayi++;
    }
    $genel_cihaz_masrafi += (float) ($ch['toplam_masraf'] ?? 0);
}

// Seçili cihazın detaylı arıza geçmişi (detay_id)
$detay_id = (int) ($_GET['detay_id'] ?? 0);
$secili_detay = null;
$secili_arizalar = [];
if ($detay_id > 0) {
    foreach ($cihazlar as $ch) {
        if ((int) $ch['cihaz_id'] === $detay_id) {
            $secili_detay = $ch;
            break;
        }
    }
    if ($secili_detay) {
        $gecmis_s = $db->prepare("
            SELECT a.*,
                   p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi,
                   (SELECT ti.action_taken_report FROM technical_interventions ti WHERE ti.ticket_id = a.id ORDER BY ti.intervention_id DESC LIMIT 1) AS son_rapor,
                   COALESCE((SELECT SUM(ti2.parca_maliyeti) FROM technical_interventions ti2 WHERE ti2.ticket_id = a.id AND ti2.part_request_status = 'Onaylandı'), 0) AS bu_ariza_masraf
            FROM arizalar a
            LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
            WHERE a.asset_id = :aid
            ORDER BY a.id DESC
        ");
        $gecmis_s->execute([':aid' => $detay_id]);
        $secili_arizalar = $gecmis_s->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Düzenlenecek cihaz (duzenle_id)
$duzenle_id = ($norm_rol === 'admin') ? (int) ($_GET['duzenle_id'] ?? 0) : 0;
$duzenlenen_cihaz = null;
if ($duzenle_id > 0) {
    foreach ($cihazlar as $ch) {
        if ((int) $ch['cihaz_id'] === $duzenle_id) {
            $duzenlenen_cihaz = $ch;
            break;
        }
    }
}

$son_id = (int) $db->query("SELECT COALESCE(MAX(cihaz_id), 0) FROM cihazlar")->fetchColumn();
$onerilen_kod = 'CHZ-' . date('Y') . '-' . str_pad((string) ($son_id + 1), 3, '0', STR_PAD_LEFT);

$kategoriler = $db->query("SELECT kategori_adi FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC")->fetchAll(PDO::FETCH_COLUMN);
$lokasyonlar = $db->query("SELECT * FROM locations_units ORDER BY location_id ASC")->fetchAll(PDO::FETCH_ASSOC);

$protokol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$dizin = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
$temel_url = "{$protokol}://{$host}{$dizin}";
?>
<div class="view-wrapper" data-page-key="cihaz_envanteri">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> KURUMSAL CİHAZ & GARANTİ TAKİBİ</p>
            <h1>Cihaz Envanteri</h1>
            <p>Cihazların seri numarası, zimmet, garanti bitiş süresi, cihaza özel QR etiketi ve geçmiş arıza/maliyet sicilini tek ekrandan yönetin.</p>
        </div>
        <div class="page-header-actions">
            <a href="qr_etiket.php?all_assets=1" target="_blank" data-no-spa="true" class="btn btn-soft">
                🖨️ Tüm Cihaz QR Etiketleri (<?= $toplam_cihaz ?>)
            </a>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>
    <?php if ($hata !== ''): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>

    <!-- 4 EŞİT KPI ÖZET KARTI -->
    <section class="stats-grid" aria-label="Cihaz envanter özeti">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Kayıtlı Cihaz</span>
                <span class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $toplam_cihaz ?></div>
            <div class="stat-foot"><span class="badge badge-blue">Envanter</span><span>takip edilen cihaz</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Garantisi Devam Eden</span>
                <span class="stat-icon icon-emerald">
                    <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $garantili_sayi ?></div>
            <div class="stat-foot"><span class="badge badge-emerald">Güvende</span><span>aktif garanti kapsamında</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Garanti Uyarı / Dolan</span>
                <span class="stat-icon icon-amber">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $garanti_uyari_sayi ?></div>
            <div class="stat-foot"><span class="badge badge-amber">İzlenmeli</span><span>dolmuş veya &lt;60 gün</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Toplam Onarım Maliyeti</span>
                <span class="stat-icon icon-violet">
                    <svg viewBox="0 0 24 24"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                </span>
            </div>
            <div class="stat-value" style="font-size: 25px;">₺<?= number_format($genel_cihaz_masrafi, 2, ',', '.') ?></div>
            <div class="stat-foot"><span class="badge badge-violet">Parça Gideri</span><span>cihaz bazlı toplam</span></div>
        </article>
    </section>

    <?php if ($secili_detay):
        $detay_garanti = garantiDurumuGetir($secili_detay['garanti_bitis'] ?? null);
        $detay_aid = (int) $secili_detay['cihaz_id'];
        $cihaz_qr_url = "{$temel_url}/kullanici_paneli.php?sayfa=yeni_ariza&qr_asset={$detay_aid}";
        $cihaz_qr_img = "https://api.qrserver.com/v1/create-qr-code/?size=180x180&margin=6&data=" . urlencode($cihaz_qr_url);
        $konum_tam = trim(($secili_detay['region_or_building'] ?? '') . (!empty($secili_detay['detay_konum']) ? ' · ' . $secili_detay['detay_konum'] : ''));
    ?>
        <!-- SEÇİLİ CİHAZ TEKNİK SİCİL & ARIZA GEÇMİŞİ KARTI -->
        <section class="surface-card asset-history-card">
            <div class="card-header card-header-bordered">
                <div>
                    <span class="eyebrow" style="margin-bottom:4px;">CİHAZ TEKNİK SİCİL KARTI · <?= htmlspecialchars($secili_detay['cihaz_kodu']) ?></span>
                    <h2>🖥️ <?= htmlspecialchars($secili_detay['cihaz_adi']) ?></h2>
                    <p><?= htmlspecialchars(($secili_detay['marka_model'] ?: 'Marka/Model belirtilmedi') . (!empty($secili_detay['seri_no']) ? ' · Seri No: ' . $secili_detay['seri_no'] : '')) ?></p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="qr_etiket.php?asset_id=<?= $detay_aid ?>" target="_blank" data-no-spa="true" class="btn btn-primary btn-sm">🖨️ Cihaz QR Etiketi</a>
                    <a href="cihaz_envanteri.php" data-spa-link class="btn btn-secondary btn-sm">✕ Kapat</a>
                </div>
            </div>

            <div class="asset-detail-grid">
                <div class="asset-specs-grid">
                    <div class="asset-spec-box">
                        <span>Konum / Birim</span>
                        <strong>📍 <?= htmlspecialchars($konum_tam ?: 'Genel Konum') ?></strong>
                    </div>
                    <div class="asset-spec-box">
                        <span>Zimmetli Birim / Kişi</span>
                        <strong>👤 <?= htmlspecialchars(($secili_detay['zimmet_kisi'] ?? '') ?: 'Ortak Kullanım') ?></strong>
                    </div>
                    <div class="asset-spec-box">
                        <span>Alım Tarihi & Garanti</span>
                        <strong>
                            <?= !empty($secili_detay['alim_tarihi']) ? date('d.m.Y', strtotime($secili_detay['alim_tarihi'])) : '-' ?>
                            · <span class="badge <?= $detay_garanti['sinif'] ?>"><?= htmlspecialchars($detay_garanti['etiket']) ?></span>
                        </strong>
                    </div>
                    <div class="asset-spec-box">
                        <span>Arıza & Toplam Parça Gideri</span>
                        <strong>
                            <?= (int) $secili_detay['ariza_sayisi'] ?> Arıza Kaydı ·
                            <span style="color:var(--emerald);">₺<?= number_format((float) $secili_detay['toplam_masraf'], 2, ',', '.') ?></span>
                        </strong>
                    </div>
                </div>

                <div class="asset-qr-mini">
                    <div class="qr-preview-box" style="width:128px; height:128px; margin-bottom:8px;">
                        <img src="<?= htmlspecialchars($cihaz_qr_img) ?>" alt="Cihaz QR" data-qr-img data-qr-seed="<?= htmlspecialchars($cihaz_qr_url) ?>">
                    </div>
                    <button type="button" class="btn btn-soft btn-sm" data-copy-qr-url="<?= htmlspecialchars($cihaz_qr_url) ?>" style="width:100%;">🔗 Bildirim Linki</button>
                </div>
            </div>

            <?php if (!empty($secili_detay['notlar'])): ?>
                <div class="sub-surface-box" style="margin-top:14px; padding:12px 16px;">
                    <strong>📝 Teknik Not:</strong> <?= htmlspecialchars($secili_detay['notlar']) ?>
                </div>
            <?php endif; ?>

            <div style="margin-top: 18px;">
                <h3 style="margin: 0 0 10px; font-size: 15px;">📋 Bu Cihaza Ait Geçmiş ve Aktif Arıza Kayıtları (<?= count($secili_arizalar) ?>)</h3>
                <?php if (count($secili_arizalar) > 0): ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>KAYIT & BAŞLIK</th>
                                    <th>TARİH</th>
                                    <th>TEKNİSYEN & MÜDAHALE ÖZETİ</th>
                                    <th>PARÇA MALİYETİ</th>
                                    <th>DURUM</th>
                                    <th style="text-align:right;">FORM</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($secili_arizalar as $sa):
                                    $sdur = $sa['durum'] ?? 'Beklemede';
                                    $sb_cls = $sdur === 'Çözüldü' ? 'badge-emerald' : ($sdur === 'İşlemde' ? 'badge-violet' : ($sdur === 'Atandı' ? 'badge-blue' : 'badge-amber'));
                                ?>
                                    <tr>
                                        <td>
                                            <div class="ticket-cell-main">
                                                <span class="ticket-id">#<?= (int) $sa['id'] ?></span>
                                                <span class="ticket-title"><?= htmlspecialchars($sa['title'] ?? 'Arıza') ?></span>
                                            </div>
                                        </td>
                                        <td class="ticket-sub"><?= !empty($sa['created_at']) ? date('d.m.Y H:i', strtotime($sa['created_at'])) : '-' ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars((($sa['personel_ad'] ?? '') ?: ($sa['personel_kadi'] ?? '')) ?: 'Atanmadı') ?></strong>
                                            <?php if (!empty($sa['son_rapor'])): ?>
                                                <div class="ticket-sub"><?= htmlspecialchars(mb_substr($sa['son_rapor'], 0, 90, 'UTF-8')) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong>₺<?= number_format((float) ($sa['bu_ariza_masraf'] ?? 0), 2, ',', '.') ?></strong></td>
                                        <td><span class="badge <?= $sb_cls ?>"><?= htmlspecialchars($sdur) ?></span></td>
                                        <td style="text-align:right;">
                                            <a href="servis_formu.php?id=<?= (int) $sa['id'] ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📄 PDF</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state" style="padding: 22px 12px;">
                        <p style="margin:0;">Bu cihaz için henüz açılmış bir arıza kaydı bulunmuyor.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($norm_rol === 'admin'): ?>
        <!-- YÖNETİCİ: YENİ CİHAZ EKLEME / DÜZENLEME FORMU -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2><?= $duzenlenen_cihaz ? ('✏️ Cihaz Düzenle: ' . htmlspecialchars($duzenlenen_cihaz['cihaz_kodu'])) : '➕ Yeni Cihaz Ekle' ?></h2>
                    <p>Kaydedilen her cihaz için otomatik QR etiket üretilir ve arıza formlarında seçilebilir hale gelir.</p>
                </div>
                <?php if ($duzenlenen_cihaz): ?>
                    <a href="cihaz_envanteri.php" data-spa-link class="btn btn-secondary btn-sm">Yeni Ekleme Moduna Dön</a>
                <?php endif; ?>
            </div>

            <form action="cihaz_envanteri.php" method="POST" data-spa-form>
                <input type="hidden" name="cihaz_kaydet" value="1">
                <input type="hidden" name="cihaz_id" value="<?= (int) ($duzenlenen_cihaz['cihaz_id'] ?? 0) ?>">

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label">Cihaz Kodu <span class="req">*</span></label>
                        <input type="text" class="form-control" name="cihaz_kodu" value="<?= htmlspecialchars($duzenlenen_cihaz['cihaz_kodu'] ?? $onerilen_kod) ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Cihaz Adı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="cihaz_adi" value="<?= htmlspecialchars($duzenlenen_cihaz['cihaz_adi'] ?? '') ?>" placeholder="Örn: Laboratuvar Masaüstü PC" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kategori <span class="req">*</span></label>
                        <select class="form-control" name="kategori" required>
                            <?php foreach ($kategoriler as $kat_ad): ?>
                                <option value="<?= htmlspecialchars($kat_ad) ?>" <?= (($duzenlenen_cihaz['kategori'] ?? '') === $kat_ad) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($kat_ad) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label">Marka ve Model</label>
                        <input type="text" class="form-control" name="marka_model" value="<?= htmlspecialchars($duzenlenen_cihaz['marka_model'] ?? '') ?>" placeholder="Örn: Lenovo ThinkCentre M90">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Seri Numarası (S/N)</label>
                        <input type="text" class="form-control" name="seri_no" value="<?= htmlspecialchars($duzenlenen_cihaz['seri_no'] ?? '') ?>" placeholder="Örn: SN-LNV90-2045">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Zimmetli Birim / Kişi</label>
                        <input type="text" class="form-control" name="zimmet_kisi" value="<?= htmlspecialchars($duzenlenen_cihaz['zimmet_kisi'] ?? '') ?>" placeholder="Örn: Mühendislik Lab. / Ayşe Kaya">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Bulunduğu Bina / Hizmet Bölgesi</label>
                        <select class="form-control" name="location_id">
                            <option value="">Bina / Bölge seçin...</option>
                            <?php foreach ($lokasyonlar as $lk): ?>
                                <option value="<?= (int) $lk['location_id'] ?>" <?= ((int) ($duzenlenen_cihaz['location_id'] ?? 0) === (int) $lk['location_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($lk['region_or_building'] . (!empty($lk['floor_and_section']) ? ' — ' . $lk['floor_and_section'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kat / Oda / Detay Nokta</label>
                        <input type="text" class="form-control" name="detay_konum" value="<?= htmlspecialchars($duzenlenen_cihaz['detay_konum'] ?? '') ?>" placeholder="Örn: Kat 2 · Oda 210">
                    </div>
                </div>

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label">Satın Alma / Kurulum Tarihi</label>
                        <input type="date" class="form-control" name="alim_tarihi" value="<?= htmlspecialchars($duzenlenen_cihaz['alim_tarihi'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Garanti Bitiş Tarihi</label>
                        <input type="date" class="form-control" name="garanti_bitis" value="<?= htmlspecialchars($duzenlenen_cihaz['garanti_bitis'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Cihaz Durumu</label>
                        <select class="form-control" name="durum">
                            <?php foreach (['Aktif', 'Bakımda', 'Kullanım Dışı'] as $dr): ?>
                                <option value="<?= $dr ?>" <?= (($duzenlenen_cihaz['durum'] ?? 'Aktif') === $dr) ? 'selected' : '' ?>><?= $dr ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Teknik Notlar / Donanım Özellikleri</label>
                    <input type="text" class="form-control" name="notlar" value="<?= htmlspecialchars($duzenlenen_cihaz['notlar'] ?? '') ?>" placeholder="Örn: Periyodik filtre değişimi 6 ayda bir yapılır / Yetkili servis bilgisi...">
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn <?= $duzenlenen_cihaz ? 'btn-emerald' : 'btn-primary' ?>">
                        <?= $duzenlenen_cihaz ? '✓ Değişiklikleri Kaydet' : '＋ Cihazı Envantere Ekle' ?>
                    </button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <!-- FİLTRELENEBİLİR CİHAZ LİSTESİ TABLOSU -->
    <section class="surface-card table-card" data-filterable-table>
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>🖥️ Kayıtlı Cihaz Listesi</h2>
                <span class="count-pill" data-table-count><?= $toplam_cihaz ?> kayıt</span>
            </div>
        </div>

        <div class="table-toolbar">
            <label class="search-input-wrap">
                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" data-table-search placeholder="Cihaz kodu, cihaz adı, marka/model, seri no veya zimmet ara..." aria-label="Cihaz ara">
            </label>
            <div class="filter-group">
                <label class="filter-pill">
                    <span>Durum:</span>
                    <select data-table-status aria-label="Duruma göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <option value="Aktif">Aktif</option>
                        <option value="Bakımda">Bakımda</option>
                        <option value="Kullanım Dışı">Kullanım Dışı</option>
                    </select>
                </label>
                <label class="filter-pill">
                    <span>Kategori:</span>
                    <select data-table-category aria-label="Kategoriye göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <?php foreach ($kategoriler as $kat_f): ?>
                            <option value="<?= htmlspecialchars($kat_f) ?>"><?= htmlspecialchars($kat_f) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="button" class="btn btn-secondary btn-sm" data-table-reset>Sıfırla</button>
            </div>
        </div>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>CİHAZ & SERİ NO</th>
                        <th>KATEGORİ & KONUM</th>
                        <th>GARANTİ DURUMU</th>
                        <th>ARIZA & MALİYET</th>
                        <th>DURUM</th>
                        <th style="text-align: right;">İŞLEMLER</th>
                    </tr>
                </thead>
                <tbody data-table-body>
                    <?php foreach ($cihazlar as $c):
                        $cid = (int) $c['cihaz_id'];
                        $dur = $c['durum'] ?? 'Aktif';
                        $kat = $c['kategori'] ?? 'Diğer';
                        $gar = garantiDurumuGetir($c['garanti_bitis'] ?? null);
                        $d_cls = $dur === 'Aktif' ? 'badge-emerald' : ($dur === 'Bakımda' ? 'badge-amber' : 'badge-rose');
                        $bina_metin = ($c['region_or_building'] ?? '') ?: 'Genel Merkez';
                        $oda_metin = ($c['detay_konum'] ?? '') ?: ($c['floor_and_section'] ?? '');
                    ?>
                        <tr data-row-status="<?= htmlspecialchars($dur) ?>" data-row-category="<?= htmlspecialchars($kat) ?>">
                            <td>
                                <div class="ticket-cell-main">
                                    <span class="ticket-id"><?= htmlspecialchars($c['cihaz_kodu']) ?><?= !empty($c['seri_no']) ? ' · ' . htmlspecialchars($c['seri_no']) : '' ?></span>
                                    <span class="ticket-title"><?= htmlspecialchars($c['cihaz_adi']) ?></span>
                                    <?php if (!empty($c['marka_model'])): ?>
                                        <span class="ticket-sub"><?= htmlspecialchars($c['marka_model']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <span class="category-chip"><?= htmlspecialchars($kat) ?></span>
                                <div class="ticket-sub" style="margin-top:4px;">📍 <?= htmlspecialchars($bina_metin . ($oda_metin ? ' · ' . $oda_metin : '')) ?></div>
                                <?php if (!empty($c['zimmet_kisi'])): ?>
                                    <div class="ticket-sub">👤 <?= htmlspecialchars($c['zimmet_kisi']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $gar['sinif'] ?>"><?= htmlspecialchars($gar['etiket']) ?></span>
                            </td>
                            <td>
                                <div>
                                    <strong><?= (int) $c['ariza_sayisi'] ?></strong> arıza
                                    <?php if ((int) $c['acik_ariza_sayisi'] > 0): ?>
                                        <span class="badge badge-amber" style="margin-left:4px;"><?= (int) $c['acik_ariza_sayisi'] ?> açık</span>
                                    <?php endif; ?>
                                </div>
                                <div class="ticket-sub" style="margin-top:3px;">
                                    Masraf: <strong>₺<?= number_format((float) $c['toplam_masraf'], 2, ',', '.') ?></strong>
                                </div>
                            </td>
                            <td>
                                <?php if (in_array($norm_rol, ['admin', 'personel'], true)): ?>
                                    <form action="cihaz_envanteri.php" method="POST" data-spa-form class="inline-status-form">
                                        <input type="hidden" name="cihaz_durum_guncelle" value="1">
                                        <input type="hidden" name="cihaz_id" value="<?= $cid ?>">
                                        <select name="yeni_durum" class="form-control" style="height:34px; padding:0 8px; font-size:12.5px; width:auto;" onchange="this.form.requestSubmit()">
                                            <option value="Aktif" <?= $dur === 'Aktif' ? 'selected' : '' ?>>🟢 Aktif</option>
                                            <option value="Bakımda" <?= $dur === 'Bakımda' ? 'selected' : '' ?>>🟠 Bakımda</option>
                                            <option value="Kullanım Dışı" <?= $dur === 'Kullanım Dışı' ? 'selected' : '' ?>>🔴 Kullanım Dışı</option>
                                        </select>
                                    </form>
                                <?php else: ?>
                                    <span class="badge <?= $d_cls ?>"><?= htmlspecialchars($dur) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right;">
                                <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                    <a href="cihaz_envanteri.php?detay_id=<?= $cid ?>" data-spa-link class="btn btn-soft btn-sm">📊 Geçmiş</a>
                                    <a href="qr_etiket.php?asset_id=<?= $cid ?>" target="_blank" data-no-spa="true" class="btn btn-secondary btn-sm" title="Cihaza özel QR etiketi yazdır">📱 QR</a>
                                    <?php if ($norm_rol === 'admin'): ?>
                                        <a href="cihaz_envanteri.php?duzenle_id=<?= $cid ?>" data-spa-link class="btn btn-secondary btn-sm">✏️</a>
                                        <a href="cihaz_envanteri.php?sil_cihaz=<?= $cid ?>" data-spa-link data-confirm="<?= htmlspecialchars($c['cihaz_kodu']) ?> cihaz kaydını silmek istediğinize emin misiniz?" class="btn btn-danger btn-sm">Sil</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="empty-state" data-table-empty <?= $toplam_cihaz > 0 ? 'hidden' : '' ?>>
                <div class="empty-state-icon">🖥️</div>
                <strong>Eşleşen cihaz bulunamadı</strong>
                <p>Arama filtresini sıfırlayabilir veya yeni cihaz ekleyebilirsiniz.</p>
            </div>
        </div>

        <div class="table-footer">
            <span data-table-summary><?= $toplam_cihaz ?> kayıttan <?= $toplam_cihaz ?> tanesi gösteriliyor</span>
            <span>Cihaz bazlı QR kodlar okutulduğunda arıza formu otomatik cihaz seçili açılır</span>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Kurumsal Cihaz ve Garanti Yönetimi</span>
        <span>Tüm cihaz geçmişi ve yedek parça maliyetleri gerçek zamanlı hesaplanır.</span>
    </footer>
</div>
