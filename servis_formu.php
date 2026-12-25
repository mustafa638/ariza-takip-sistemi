<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

$ticket_id = (int) ($_GET['id'] ?? ($_POST['ticket_id'] ?? 0));
if ($ticket_id <= 0) {
    die("Geçersiz arıza numarası.");
}

$aktif_u = aktifKullaniciGetir($db);
$uid = (int) ($aktif_u['id'] ?? 0);
$norm_rol = rolNormalizeEt($_SESSION['rol'] ?? 'kullanici');

// Arıza, Müşteri, Personel ve Cihaz bilgilerini çek
$sorgu = $db->prepare("
    SELECT a.*,
           p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi, p.telefon AS personel_tel,
           ts.staff_title, ts.expertise_area,
           m.ad_soyad AS musteri_ad, m.email AS musteri_email, m.telefon AS musteri_tel, m.adres_birim AS musteri_adres,
           c.cihaz_kodu, c.cihaz_adi, c.marka_model AS cihaz_marka_model, c.seri_no AS cihaz_seri_no, c.garanti_bitis AS cihaz_garanti_bitis
    FROM arizalar a
    LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
    LEFT JOIN technical_staff ts ON ts.user_id = a.assigned_staff_id
    LEFT JOIN kullanicilar m ON m.id = a.customer_id
    LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
    WHERE a.id = :id
    LIMIT 1
");
$sorgu->execute([':id' => $ticket_id]);
$ariza = $sorgu->fetch(PDO::FETCH_ASSOC);

if ($ariza && empty($ariza['musteri_ad']) && !empty($ariza['requester'])) {
    $mb = musteriBilgisiGetir($db, $ariza);
    if (!empty($mb)) {
        $ariza['musteri_ad'] = $mb['ad_soyad'] ?: $mb['kullanici_adi'];
        $ariza['musteri_email'] = $mb['email'] ?? '';
        $ariza['musteri_tel'] = $mb['telefon'] ?? '';
        $ariza['musteri_adres'] = $mb['adres_birim'] ?? '';
    }
}

if (!$ariza) {
    die("Arıza kaydı bulunamadı.");
}

if ($norm_rol === 'kullanici' && (int) ($ariza['customer_id'] ?? 0) !== $uid && ($ariza['requester'] ?? '') !== $_SESSION['kullanici_adi']) {
    die("Bu teknik servis formunu görüntüleme yetkiniz bulunmuyor.");
}

$mesaj = '';

// MÜŞTERİ PUANLAMA, PERSONEL FORM ONAYI VEYA DİJİTAL İMZA KAYDETME
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['degerlendirme_kaydet'])) {
        $puan = max(1, min(5, (int) ($_POST['user_rating'] ?? 5)));
        $yorum = trim($_POST['user_feedback'] ?? '');
        $db->prepare("
            INSERT INTO service_forms (ticket_id, customer_id, staff_id, user_rating, user_feedback, form_status)
            VALUES (:tid, :cid, :sid, :r, :f, 'Müşteri Onayladı')
            ON DUPLICATE KEY UPDATE user_rating = :r, user_feedback = :f, form_status = 'Müşteri Onayladı'
        ")->execute([
            ':tid' => $ticket_id,
            ':cid' => $ariza['customer_id'] ?: $uid,
            ':sid' => $ariza['assigned_staff_id'] ?: null,
            ':r'   => $puan,
            ':f'   => $yorum
        ]);
        sistemLogla($db, 'Teknik Servis Formu', 'Hizmet Değerlendirildi', "Arıza #{$ticket_id} için {$puan}/5 yıldız değerlendirme kaydedildi.");
        $mesaj = "Değerlendirmeniz servis formuna işlendi.";
    } elseif (isset($_POST['personel_form_onayla'])) {
        $db->prepare("
            INSERT INTO service_forms (ticket_id, customer_id, staff_id, staff_approved, form_status)
            VALUES (:tid, :cid, :sid, 1, 'Personel Onayladı')
            ON DUPLICATE KEY UPDATE staff_approved = 1, form_status = 'Onaylandı'
        ")->execute([
            ':tid' => $ticket_id,
            ':cid' => $ariza['customer_id'] ?: null,
            ':sid' => $ariza['assigned_staff_id'] ?: $uid
        ]);
        sistemLogla($db, 'Teknik Servis Formu', 'Personel Formu Onayladı', "Arıza #{$ticket_id} Teknik Servis Formu onaylandı.");
        $mesaj = "Teknik servis formu resmi olarak onaylandı.";
    } elseif (isset($_POST['dijital_imza_kaydet'])) {
        $imza_veri = trim((string) ($_POST['signature_data'] ?? ''));
        $imza_turu = $_POST['imza_rolu'] ?? (($norm_rol === 'personel') ? 'personel' : 'musteri');

        if (str_starts_with($imza_veri, 'data:image/png;base64,')) {
            if ($imza_turu === 'personel' && in_array($norm_rol, ['personel', 'admin'], true)) {
                $db->prepare("
                    INSERT INTO service_forms (ticket_id, customer_id, staff_id, staff_approved, staff_signature, form_status)
                    VALUES (:tid, :cid, :sid, 1, :sig, 'Personel İmzalı')
                    ON DUPLICATE KEY UPDATE staff_approved = 1, staff_signature = :sig, form_status = 'İmzalandı'
                ")->execute([
                    ':tid' => $ticket_id,
                    ':cid' => $ariza['customer_id'] ?: null,
                    ':sid' => $ariza['assigned_staff_id'] ?: $uid,
                    ':sig' => $imza_veri
                ]);
                sistemLogla($db, 'Teknik Servis Formu', 'Teknisyen E-İmza Attı', "Arıza #{$ticket_id} formuna teknisyen dijital imzası eklendi.");
                $mesaj = "Teknisyen dijital e-imzası servis formuna başarıyla işlendi.";
            } else {
                $db->prepare("
                    INSERT INTO service_forms (ticket_id, customer_id, staff_id, customer_signature, form_status)
                    VALUES (:tid, :cid, :sid, :sig, 'Müşteri İmzalı')
                    ON DUPLICATE KEY UPDATE customer_signature = :sig, form_status = 'İmzalandı'
                ")->execute([
                    ':tid' => $ticket_id,
                    ':cid' => $ariza['customer_id'] ?: $uid,
                    ':sid' => $ariza['assigned_staff_id'] ?: null,
                    ':sig' => $imza_veri
                ]);
                sistemLogla($db, 'Teknik Servis Formu', 'Müşteri E-İmza Attı', "Arıza #{$ticket_id} formuna müşteri dijital imzası eklendi.");
                $mesaj = "Müşteri teslim dijital e-imzası servis formuna başarıyla işlendi.";
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    sistemLogla($db, 'PDF Servis Formu', 'Servis Formu Görüntülendi', "Arıza #{$ticket_id} için Teknik Servis Formu oluşturuldu.");
}

// Son teknik müdahale kaydı
$int_sorgu = $db->prepare("SELECT * FROM technical_interventions WHERE ticket_id = :tid ORDER BY intervention_id DESC LIMIT 1");
$int_sorgu->execute([':tid' => $ticket_id]);
$mudahale = $int_sorgu->fetch(PDO::FETCH_ASSOC);

// Onaylanan yedek parça maliyet toplamı
$mal_sorgu = $db->prepare("SELECT COALESCE(SUM(parca_maliyeti), 0) FROM technical_interventions WHERE ticket_id = :tid AND part_request_status = 'Onaylandı'");
$mal_sorgu->execute([':tid' => $ticket_id]);
$toplam_parca_tutari = (float) $mal_sorgu->fetchColumn();

// Servis formu değerlendirme & imza kaydı
$sf_sorgu = $db->prepare("SELECT * FROM service_forms WHERE ticket_id = :tid LIMIT 1");
$sf_sorgu->execute([':tid' => $ticket_id]);
$servis_formu = $sf_sorgu->fetch(PDO::FETCH_ASSOC);

// Ek kanıt fotoğrafları
$ek_sorgu = $db->prepare("SELECT * FROM fault_attachments WHERE ticket_id = :tid ORDER BY attachment_id ASC");
$ek_sorgu->execute([':tid' => $ticket_id]);
$ekler = $ek_sorgu->fetchAll(PDO::FETCH_ASSOC);

$form_no = 'SRF-' . date('Y') . '-' . str_pad((string) $ticket_id, 5, '0', STR_PAD_LEFT);
$musteri_gorunen = ($ariza['musteri_ad'] ?: $ariza['requester']) ?: 'Belirtilmedi';
$personel_gorunen = ($ariza['personel_ad'] ?: $ariza['personel_kadi']) ?: 'Henüz Atanmadı';
$olusturma_tarihi = !empty($ariza['created_at']) ? date('d.m.Y H:i', strtotime($ariza['created_at'])) : date('d.m.Y H:i');
$tamamlanma_tarihi = !empty($mudahale['completed_at']) ? date('d.m.Y H:i', strtotime($mudahale['completed_at'])) : (($ariza['durum'] === 'Çözüldü') ? date('d.m.Y H:i') : 'Devam Ediyor');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($form_no) ?> — Teknik Servis Formu</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 28px 16px 60px;
            font-family: 'DM Sans', sans-serif;
            background: #091020; color: #0f172a;
        }
        .action-bar {
            max-width: 860px; margin: 0 auto 18px;
            display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
            background: #0f182b; border: 1px solid #1c2a44; border-radius: 14px; padding: 14px 20px; color: #f8fafc;
        }
        .btn-ui {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 10px 18px; border-radius: 10px; border: 1px solid transparent;
            font-family: inherit; font-size: 13.5px; font-weight: 700; cursor: pointer; text-decoration: none;
        }
        .btn-print { background: linear-gradient(135deg, #3b82f6, #2563eb); color: #fff; }
        .btn-back { background: #172540; border-color: #293d61; color: #cbd5e1; }
        .feedback-panel {
            max-width: 860px; margin: 0 auto 18px;
            background: #0f182b; border: 1px solid #1c2a44; border-radius: 14px; padding: 18px 22px; color: #f8fafc;
        }
        .feedback-panel select, .feedback-panel input {
            padding: 9px 12px; border-radius: 9px; border: 1px solid #293d61; background: #080e1c; color: #fff; font-family: inherit;
        }
        .sig-pad-wrap {
            display: flex; align-items: center; justify-content: space-between; gap: 18px; flex-wrap: wrap;
        }
        .sig-canvas-box {
            background: #ffffff; border: 2px dashed #3b82f6; border-radius: 12px;
            width: 300px; max-width: 100%; height: 110px; touch-action: none; cursor: crosshair;
        }
        .paper {
            max-width: 860px; margin: 0 auto;
            background: #ffffff; color: #0f172a;
            border-radius: 16px; padding: 42px 46px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.5);
        }
        .doc-header {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 20px;
            padding-bottom: 20px; border-bottom: 2px solid #0f172a; margin-bottom: 24px;
        }
        .doc-brand h1 { font-family: 'Manrope', sans-serif; font-size: 24px; margin: 0; letter-spacing: -0.5px; }
        .doc-brand h1 span { color: #2563eb; }
        .doc-brand p { margin: 4px 0 0; font-size: 12.5px; color: #475569; font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; }
        .doc-meta { text-align: right; font-size: 12.5px; line-height: 1.6; }
        .doc-meta strong { font-size: 15px; color: #2563eb; display: block; }
        .section-title {
            font-family: 'Manrope', sans-serif; font-size: 13px; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.08em; color: #1e40af;
            background: #eff6ff; border-left: 4px solid #2563eb;
            padding: 8px 12px; margin: 20px 0 12px; border-radius: 0 6px 6px 0;
        }
        .info-grid {
            display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px 24px; font-size: 13.5px;
        }
        .info-row { display: flex; gap: 8px; padding: 6px 0; border-bottom: 1px dashed #e2e8f0; }
        .info-row b { min-width: 135px; color: #475569; font-weight: 600; }
        .text-block {
            border: 1px solid #cbd5e1; background: #f8fafc; border-radius: 8px;
            padding: 12px 14px; font-size: 13.5px; line-height: 1.6; margin-bottom: 10px;
        }
        .photos-row { display: flex; gap: 16px; flex-wrap: wrap; margin-top: 10px; }
        .photo-box { border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px; width: 200px; text-align: center; font-size: 11.5px; color: #475569; }
        .photo-box img { width: 100%; height: 120px; object-fit: cover; border-radius: 5px; margin-bottom: 5px; }
        .rating-stars { color: #f59e0b; font-size: 18px; letter-spacing: 2px; }
        .signatures {
            display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 34px; padding-top: 18px;
        }
        .sig-box {
            border-top: 1px solid #64748b; padding-top: 10px; text-align: center; font-size: 13px; color: #334155;
        }
        .sig-space {
            height: 70px; display: flex; align-items: center; justify-content: center; margin-bottom: 6px;
        }
        .sig-space img { max-height: 66px; max-width: 220px; object-fit: contain; }

        @media (max-width: 680px) {
            .paper { padding: 24px 18px; }
            .doc-header, .info-grid, .signatures { grid-template-columns: 1fr; display: grid; }
            .doc-meta { text-align: left; }
            .sig-canvas-box { width: 100%; }
        }
        @media print {
            @page { size: A4 portrait; margin: 12mm; }
            body { background: #ffffff; padding: 0; }
            .no-print { display: none !important; }
            .paper { box-shadow: none; border-radius: 0; padding: 0; max-width: 100%; }
        }
    </style>
</head>
<body>

    <div class="action-bar no-print">
        <div>
            <strong><?= htmlspecialchars($form_no) ?></strong>
            <span style="color:#94a3b8; font-size:13px; margin-left:8px;">Resmi Teknik Servis ve Onarım Raporu</span>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="<?= htmlspecialchars(panelSayfasiGetir($norm_rol)) ?>" class="btn-ui btn-back">← Panele Dön</a>
            <?php if ($norm_rol === 'personel' && empty($servis_formu['staff_approved'])): ?>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                    <button type="submit" name="personel_form_onayla" value="1" class="btn-ui" style="background:#10b981; color:#fff;">✓ Formu Onayla</button>
                </form>
            <?php endif; ?>
            <button type="button" onclick="window.print()" class="btn-ui btn-print">🖨️ PDF Olarak İndir / Yazdır</button>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="feedback-panel no-print" style="border-color:#10b981; color:#34d399; font-weight:600;">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>

    <!-- DOKUNMATİK / FARE DİJİTAL E-İMZA PANELİ -->
    <div class="feedback-panel no-print">
        <form method="POST" id="signature-form" class="sig-pad-wrap">
            <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
            <input type="hidden" name="dijital_imza_kaydet" value="1">
            <input type="hidden" name="signature_data" id="signature-data-input" value="">

            <div style="flex:1; min-width:220px;">
                <strong style="font-size:15px; display:block; margin-bottom:4px;">✍️ Dijital E-İmza Ekle (Fare veya Dokunmatik)</strong>
                <p style="margin:0 0 10px; font-size:12.5px; color:#94a3b8;">İmzanızı yan taraftaki beyaz alana çizin; kaydedildiğinde doğrudan PDF raporunun imza bölümüne işlenir.</p>
                <?php if ($norm_rol === 'admin'): ?>
                    <select name="imza_rolu" style="margin-bottom:8px;">
                        <option value="personel">Teknisyen İmzası Olarak Kaydet</option>
                        <option value="musteri">Müşteri İmzası Olarak Kaydet</option>
                    </select>
                <?php else: ?>
                    <input type="hidden" name="imza_rolu" value="<?= $norm_rol === 'personel' ? 'personel' : 'musteri' ?>">
                <?php endif; ?>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" id="clear-sig-btn" class="btn-ui btn-back" style="padding:8px 14px; font-size:12.5px;">Temizle</button>
                    <button type="submit" class="btn-ui btn-print" style="padding:8px 16px; font-size:12.5px;">✍️ İmzayı Forma İşle</button>
                </div>
            </div>

            <canvas id="sig-canvas" class="sig-canvas-box" width="300" height="110"></canvas>
        </form>
    </div>

    <?php if ($norm_rol === 'kullanici' && ($ariza['durum'] ?? '') === 'Çözüldü'): ?>
        <div class="feedback-panel no-print">
            <form method="POST" style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <input type="hidden" name="ticket_id" value="<?= $ticket_id ?>">
                <strong style="font-size:14px;">Hizmeti Değerlendirin:</strong>
                <select name="user_rating">
                    <?php for ($s = 5; $s >= 1; $s--): ?>
                        <option value="<?= $s ?>" <?= ((int) ($servis_formu['user_rating'] ?? 5) === $s) ? 'selected' : '' ?>><?= $s ?> Yıldız (<?= str_repeat('★', $s) ?>)</option>
                    <?php endfor; ?>
                </select>
                <input type="text" name="user_feedback" value="<?= htmlspecialchars($servis_formu['user_feedback'] ?? '') ?>" placeholder="Memnuniyet yorumunuz..." style="flex:1; min-width:200px;">
                <button type="submit" name="degerlendirme_kaydet" value="1" class="btn-ui btn-print">Puanı Kaydet</button>
            </form>
        </div>
    <?php endif; ?>

    <article class="paper">
        <header class="doc-header">
            <div class="doc-brand">
                <h1>servis<span>masası</span></h1>
                <p>Teknik Operasyon & Bakım Onarım Servis Formu</p>
            </div>
            <div class="doc-meta">
                <strong><?= htmlspecialchars($form_no) ?></strong>
                <div>Kayıt No: #<?= $ticket_id ?> · Durum: <b><?= htmlspecialchars($ariza['durum'] ?? 'Beklemede') ?></b></div>
                <div>Düzenlenme: <?= date('d.m.Y H:i') ?></div>
            </div>
        </header>

        <div class="section-title">1. Müşteri / Talep Sahibi ve Lokasyon Bilgileri</div>
        <div class="info-grid">
            <div class="info-row"><b>Talep Sahibi:</b><span><?= htmlspecialchars($musteri_gorunen) ?></span></div>
            <div class="info-row"><b>Bina / Konum:</b><span><?= htmlspecialchars(($ariza['location'] ?? '') ?: ($ariza['musteri_adres'] ?? '-')) ?></span></div>
            <div class="info-row"><b>İletişim / E-Posta:</b><span><?= htmlspecialchars(($ariza['musteri_tel'] ?: $ariza['musteri_email']) ?: '-') ?></span></div>
            <div class="info-row"><b>Bildirim Tarihi:</b><span><?= $olusturma_tarihi ?></span></div>
        </div>

        <div class="section-title">2. Arıza Bildirim Detayları</div>
        <div class="info-grid" style="margin-bottom: 10px;">
            <div class="info-row"><b>Kategori:</b><span><?= htmlspecialchars($ariza['category'] ?? '-') ?></span></div>
            <div class="info-row"><b>Öncelik Düzeyi:</b><span><?= htmlspecialchars($ariza['priority'] ?? 'Normal') ?></span></div>
            <div class="info-row"><b>Arıza Başlığı:</b><span><?= htmlspecialchars($ariza['title'] ?? '-') ?></span></div>
            <div class="info-row"><b>Randevu Aralığı:</b><span><?= !empty($ariza['available_date']) ? date('d.m.Y', strtotime($ariza['available_date'])) . ' ' . htmlspecialchars($ariza['available_time_slot'] ?? '') : 'Standart SLA' ?></span></div>
            <?php if (!empty($ariza['cihaz_kodu'])):
                $form_gar = garantiDurumuGetir($ariza['cihaz_garanti_bitis'] ?? null);
            ?>
                <div class="info-row"><b>İlgili Cihaz:</b><span><?= htmlspecialchars($ariza['cihaz_kodu'] . ' — ' . $ariza['cihaz_adi'] . (!empty($ariza['cihaz_marka_model']) ? ' (' . $ariza['cihaz_marka_model'] . ')' : '')) ?></span></div>
                <div class="info-row"><b>Seri No & Garanti:</b><span><?= htmlspecialchars(($ariza['cihaz_seri_no'] ?: '-') . ' · ' . $form_gar['etiket']) ?></span></div>
            <?php endif; ?>
        </div>
        <div class="text-block">
            <strong>Arıza Açıklaması:</strong><br>
            <?= nl2br(htmlspecialchars(($ariza['description'] ?? '') ?: 'Detay belirtilmedi.')) ?>
        </div>

        <div class="section-title">3. Teknik Müdahale ve Kullanılan Malzeme Raporu</div>
        <div class="info-grid" style="margin-bottom: 10px;">
            <div class="info-row"><b>Sorumlu Personel:</b><span><?= htmlspecialchars($personel_gorunen) ?></span></div>
            <div class="info-row"><b>Uzmanlık Alanı:</b><span><?= htmlspecialchars($ariza['expertise_area'] ?? 'Teknik Servis') ?></span></div>
            <div class="info-row"><b>Tamamlanma:</b><span><?= htmlspecialchars($tamamlanma_tarihi) ?></span></div>
            <div class="info-row"><b>Form Onayı:</b><span><?= !empty($servis_formu['staff_approved']) ? '✓ Teknisyen Onaylı' : 'Standart Kayıt' ?></span></div>
            <?php $form_iscilik_sn = canliIscilikSaniyesiHesapla($ariza); ?>
            <?php if ($form_iscilik_sn > 0): ?>
                <div class="info-row"><b>Ölçülen İşçilik Süresi:</b><span><?= htmlspecialchars(iscilikSuresiFormatla($form_iscilik_sn)) ?></span></div>
            <?php endif; ?>
        </div>
        <div class="text-block">
            <strong>Yapılan Teknik İşlemler:</strong><br>
            <?= nl2br(htmlspecialchars(($mudahale['action_taken_report'] ?? '') ?: 'Teknik inceleme ve standart servis prosedürü uygulandı.')) ?>
        </div>
        <div class="text-block">
            <strong>Kullanılan Yedek Parça ve Malzemeler:</strong><br>
            <?= nl2br(htmlspecialchars(($mudahale['used_parts_materials'] ?? '') ?: (($mudahale['part_request_details'] ?? '') ?: 'Ek yedek parça kullanılmadı.'))) ?>
            <?php if ($toplam_parca_tutari > 0): ?>
                <div style="margin-top:6px; font-weight:700; color:#1e40af;">
                    Onaylanan Yedek Parça / Malzeme Tutarı: ₺<?= number_format($toplam_parca_tutari, 2, ',', '.') ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($ariza['photo_path']) || !empty($mudahale['repair_photo']) || count($ekler) > 0): ?>
            <div class="section-title">4. Görsel Kanıt Kayıtları</div>
            <div class="photos-row">
                <?php if (!empty($ariza['photo_path'])): ?>
                    <div class="photo-box">
                        <img src="<?= htmlspecialchars($ariza['photo_path']) ?>" alt="Arıza Öncesi">
                        <div>Arıza Bildirim Fotoğrafı</div>
                    </div>
                <?php endif; ?>
                <?php if (!empty($mudahale['repair_photo'])): ?>
                    <div class="photo-box">
                        <img src="<?= htmlspecialchars($mudahale['repair_photo']) ?>" alt="Onarım Sonrası">
                        <div>Onarım Sonrası Kanıt</div>
                    </div>
                <?php endif; ?>
                <?php foreach ($ekler as $ek):
                    if (empty($ek['photo_file_path'])) continue;
                ?>
                    <div class="photo-box">
                        <img src="<?= htmlspecialchars($ek['photo_file_path']) ?>" alt="Ek Fotoğraf">
                        <div><?= htmlspecialchars($ek['photo_type'] === 'Onarim_Sonrasi' ? 'Onarım Kanıtı' : 'Ek Bildirim Fotoğrafı') ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="section-title">5. Müşteri Memnuniyet Değerlendirmesi</div>
        <div class="text-block">
            <?php if (!empty($servis_formu['user_rating'])):
                $yildiz = (int) $servis_formu['user_rating'];
            ?>
                <div>
                    <strong>Hizmet Puanı:</strong>
                    <span class="rating-stars"><?= str_repeat('★', $yildiz) . str_repeat('☆', 5 - $yildiz) ?></span>
                    (<?= $yildiz ?> / 5)
                </div>
                <div style="margin-top:4px;"><strong>Müşteri Yorumu:</strong> <?= htmlspecialchars(($servis_formu['user_feedback'] ?? '') ?: 'Yorum eklenmedi.') ?></div>
            <?php else: ?>
                <span>Müşteri memnuniyet değerlendirmesi henüz girilmemiştir.</span>
            <?php endif; ?>
        </div>

        <div class="signatures">
            <div class="sig-box">
                <div class="sig-space">
                    <?php if (!empty($servis_formu['staff_signature'])): ?>
                        <img src="<?= htmlspecialchars($servis_formu['staff_signature']) ?>" alt="Teknisyen E-İmza">
                    <?php endif; ?>
                </div>
                <strong>Teknik Servis Personeli</strong><br>
                <span><?= htmlspecialchars($personel_gorunen) ?> — İmza</span>
            </div>
            <div class="sig-box">
                <div class="sig-space">
                    <?php if (!empty($servis_formu['customer_signature'])): ?>
                        <img src="<?= htmlspecialchars($servis_formu['customer_signature']) ?>" alt="Müşteri E-İmza">
                    <?php endif; ?>
                </div>
                <strong>Teslim Alan Müşteri / Birim Yetkilisi</strong><br>
                <span><?= htmlspecialchars($musteri_gorunen) ?> — İmza</span>
            </div>
        </div>
    </article>

    <script>
        (function() {
            const canvas = document.getElementById('sig-canvas');
            const clearBtn = document.getElementById('clear-sig-btn');
            const form = document.getElementById('signature-form');
            const hiddenInput = document.getElementById('signature-data-input');
            if (!canvas || !form || !hiddenInput) return;

            const ctx = canvas.getContext('2d');
            ctx.lineWidth = 2.2;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.strokeStyle = '#0f172a';

            let drawing = false;
            let hasInk = false;

            const getPos = (e) => {
                const rect = canvas.getBoundingClientRect();
                const scaleX = canvas.width / rect.width;
                const scaleY = canvas.height / rect.height;
                const pt = e.touches && e.touches[0] ? e.touches[0] : e;
                return {
                    x: (pt.clientX - rect.left) * scaleX,
                    y: (pt.clientY - rect.top) * scaleY
                };
            };

            const startDraw = (e) => {
                e.preventDefault();
                drawing = true;
                hasInk = true;
                const p = getPos(e);
                ctx.beginPath();
                ctx.moveTo(p.x, p.y);
            };

            const moveDraw = (e) => {
                if (!drawing) return;
                e.preventDefault();
                const p = getPos(e);
                ctx.lineTo(p.x, p.y);
                ctx.stroke();
            };

            const endDraw = () => {
                drawing = false;
            };

            canvas.addEventListener('mousedown', startDraw);
            canvas.addEventListener('mousemove', moveDraw);
            window.addEventListener('mouseup', endDraw);
            canvas.addEventListener('touchstart', startDraw, { passive: false });
            canvas.addEventListener('touchmove', moveDraw, { passive: false });
            window.addEventListener('touchend', endDraw);

            if (clearBtn) {
                clearBtn.addEventListener('click', () => {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    hasInk = false;
                });
            }

            form.addEventListener('submit', (e) => {
                if (!hasInk) {
                    e.preventDefault();
                    alert(<?= json_encode(dilCevir('Lütfen önce beyaz imza alanına imzanızı çizin.')) ?>);
                    return;
                }
                hiddenInput.value = canvas.toDataURL('image/png');
            });
        })();
    </script>
</body>
</html>
