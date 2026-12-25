<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

$norm_rol = rolNormalizeEt($_SESSION['rol'] ?? 'kullanici');
if ($norm_rol === 'kullanici') {
    header("Location: kullanici_paneli.php");
    exit;
}

varsayilanLokasyonlariHazirla($db);
varsayilanCihazlariHazirla($db);
varsayilanPeriyodikBakimlariHazirla($db);

$ana_panel_url = panelSayfasiGetir($norm_rol);
$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');

if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_bakim']) && !isset($_GET['ay'])) {
    header("Location: {$ana_panel_url}?sayfa=bakim_takvimi");
    exit;
}

$aktif_u = aktifKullaniciGetir($db);
$aktif_uid = (int) ($aktif_u['id'] ?? ($_SESSION['user_id'] ?? 0));
$mesaj = '';
$hata = '';

$periyot_haritasi = [
    7   => 'Haftalık (7 Gün)',
    14  => '2 Haftalık (14 Gün)',
    30  => 'Aylık (30 Gün)',
    60  => '2 Aylık (60 Gün)',
    90  => '3 Aylık (90 Gün)',
    180 => '6 Aylık (180 Gün)',
    365 => 'Yıllık (365 Gün)',
];

// 1. YÖNETİCİ: YENİ PERİYODİK BAKIM PLANI EKLEME
if ($norm_rol === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['periyodik_plan_ekle'])) {
    $plan_adi = trim($_POST['plan_adi'] ?? '');
    $kategori = trim($_POST['kategori'] ?? 'Genel Bakım & Onarım');
    $asset_id = !empty($_POST['asset_id']) ? (int) $_POST['asset_id'] : null;
    $location_id = !empty($_POST['location_id']) ? (int) $_POST['location_id'] : null;
    $sorumlu_id = !empty($_POST['sorumlu_personel_id']) ? (int) $_POST['sorumlu_personel_id'] : null;
    $periyot_gun = (int) ($_POST['periyot_gun'] ?? 30);
    if (!isset($periyot_haritasi[$periyot_gun])) {
        $periyot_gun = 30;
    }
    $periyot_etiket = $periyot_haritasi[$periyot_gun];
    $sonraki_tarih = !empty($_POST['sonraki_bakim_tarihi']) ? $_POST['sonraki_bakim_tarihi'] : date('Y-m-d', strtotime("+{$periyot_gun} days"));
    $kontrol_listesi = trim($_POST['kontrol_listesi'] ?? '');

    if ($asset_id && !$location_id) {
        $dl = $db->prepare("SELECT location_id FROM cihazlar WHERE cihaz_id = :id LIMIT 1");
        $dl->execute([':id' => $asset_id]);
        $bul_loc = $dl->fetchColumn();
        if ($bul_loc) {
            $location_id = (int) $bul_loc;
        }
    }

    if ($plan_adi === '') {
        $hata = "Lütfen periyodik bakım planı adını girin.";
    } else {
        $ekle = $db->prepare("
            INSERT INTO periyodik_bakimlar (
                plan_adi, kategori, asset_id, location_id, sorumlu_personel_id,
                periyot_gun, periyot_etiket, sonraki_bakim_tarihi, kontrol_listesi, durum
            ) VALUES (
                :ad, :kat, :aid, :lid, :pid, :pgun, :petiket, :sonraki, :kliste, 'Aktif'
            )
        ");
        $ekle->execute([
            ':ad'      => $plan_adi,
            ':kat'     => $kategori,
            ':aid'     => $asset_id,
            ':lid'     => $location_id,
            ':pid'     => $sorumlu_id,
            ':pgun'    => $periyot_gun,
            ':petiket' => $periyot_etiket,
            ':sonraki' => $sonraki_tarih,
            ':kliste'  => $kontrol_listesi
        ]);
        sistemLogla($db, 'Periyodik Bakım', 'Bakım Planı Oluşturuldu', "{$plan_adi} ({$periyot_etiket}) — İlk Tarih: {$sonraki_tarih}");
        $mesaj = "'{$plan_adi}' periyodik bakım planı başarıyla takvime eklendi.";
    }
}

// 2. TEK TIKLA BAKIM PLANINDAN İŞ EMRİ (ARIZA/GÖREV KAYDI) OLUŞTURMA VE PERSONELE ATAMA
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bakim_is_emri_olustur'])) {
    $bakim_id = (int) ($_POST['bakim_id'] ?? 0);
    $bs = $db->prepare("
        SELECT pb.*, c.cihaz_kodu, c.cihaz_adi, c.detay_konum, l.region_or_building, l.floor_and_section
        FROM periyodik_bakimlar pb
        LEFT JOIN cihazlar c ON c.cihaz_id = pb.asset_id
        LEFT JOIN locations_units l ON l.location_id = pb.location_id
        WHERE pb.bakim_id = :id LIMIT 1
    ");
    $bs->execute([':id' => $bakim_id]);
    $plan = $bs->fetch(PDO::FETCH_ASSOC);

    if ($plan) {
        $hedef_personel = !empty($plan['sorumlu_personel_id']) ? (int) $plan['sorumlu_personel_id'] : null;
        if ($norm_rol === 'personel' && !$hedef_personel) {
            $hedef_personel = $aktif_uid;
        }

        $konum_parcalar = [];
        if (!empty($plan['region_or_building'])) $konum_parcalar[] = $plan['region_or_building'];
        if (!empty($plan['detay_konum'])) $konum_parcalar[] = $plan['detay_konum'];
        elseif (!empty($plan['floor_and_section'])) $konum_parcalar[] = $plan['floor_and_section'];
        $konum_metin = implode(' · ', $konum_parcalar) ?: 'Merkez Yerleşke';

        $kat_id = null;
        $sla_saat = 24;
        $ks = $db->prepare("SELECT id, sla_saat FROM kategoriler WHERE kategori_adi = :ad LIMIT 1");
        $ks->execute([':ad' => $plan['kategori']]);
        $krow = $ks->fetch(PDO::FETCH_ASSOC);
        if ($krow) {
            $kat_id = (int) $krow['id'];
            $sla_saat = max(1, (int) $krow['sla_saat']);
        }

        $gorev_baslik = '[Periyodik Bakım] ' . $plan['plan_adi'];
        $gorev_aciklama = "Periyodik Önleyici Bakım Görevi ({$plan['periyot_etiket']})\n"
            . (!empty($plan['cihaz_kodu']) ? "İlgili Cihaz: {$plan['cihaz_kodu']} — {$plan['cihaz_adi']}\n" : '')
            . "Kontrol Listesi: " . (($plan['kontrol_listesi'] ?? '') ?: 'Standart periyodik bakım ve güvenlik kontrolleri.');
        $simdi = date('Y-m-d H:i:s');
        $due = date('Y-m-d H:i:s', strtotime("+{$sla_saat} hours"));
        $randevu_gunu = (!empty($plan['sonraki_bakim_tarihi']) && $plan['sonraki_bakim_tarihi'] >= date('Y-m-d'))
            ? $plan['sonraki_bakim_tarihi']
            : date('Y-m-d');

        $ins = $db->prepare("
            INSERT INTO arizalar (
                customer_id, category_id, location_id, asset_id, assigned_staff_id,
                title, category, priority, requester, location, description,
                available_date, available_time_slot, due_date, durum, assigned_at
            ) VALUES (
                :cid, :katid, :locid, :aid, :sid,
                :title, :cat, 'Normal', :req, :loc, :desc,
                :rdate, '09:00 - 11:00', :due, :durum, :as_at
            )
        ");
        $ilk_durum = $hedef_personel ? 'Atandı' : 'Beklemede';
        $ins->execute([
            ':cid'   => $aktif_uid ?: null,
            ':katid' => $kat_id,
            ':locid' => !empty($plan['location_id']) ? (int) $plan['location_id'] : null,
            ':aid'   => !empty($plan['asset_id']) ? (int) $plan['asset_id'] : null,
            ':sid'   => $hedef_personel,
            ':title' => $gorev_baslik,
            ':cat'   => $plan['kategori'],
            ':req'   => $_SESSION['kullanici_adi'] ?? 'Sistem Bakım Planı',
            ':loc'   => $konum_metin,
            ':desc'  => $gorev_aciklama,
            ':rdate' => $randevu_gunu,
            ':due'   => $due,
            ':durum' => $ilk_durum,
            ':as_at' => $hedef_personel ? $simdi : null
        ]);
        $yeni_tid = (int) $db->lastInsertId();

        if ($hedef_personel) {
            $db->prepare("INSERT INTO fault_assignments (ticket_id, staff_id, assigned_by_admin_id, priority_level, admin_note, due_date) VALUES (:tid, :sid, :aid, 'Normal', :not, :due)")
               ->execute([
                   ':tid' => $yeni_tid,
                   ':sid' => $hedef_personel,
                   ':aid' => $aktif_uid ?: null,
                   ':not' => 'Periyodik Bakım Takviminden görev emri olarak atandı.',
                   ':due' => $due
               ]);
            sohbetKanaliniHazirla($db, $yeni_tid);
            bildirimGonder($db, $hedef_personel, "🗓️ Periyodik Bakım Görevi (#{$yeni_tid})", $plan['plan_adi'], 'atama', 'gorevlerim', $yeni_tid);
        } else {
            akilliOtomatikPersonelAta($db, $yeni_tid, $plan['kategori'], $kat_id, 'Normal', $due, $gorev_baslik, null);
        }

        // Bir sonraki bakım tarihini periyot kadar ileri taşı
        $pgun = max(1, (int) ($plan['periyot_gun'] ?? 30));
        $yeni_sonraki = date('Y-m-d', strtotime("+{$pgun} days"));
        $db->prepare("UPDATE periyodik_bakimlar SET son_bakim_tarihi = :bugun, sonraki_bakim_tarihi = :sonraki, son_bildirim_tarihi = NULL WHERE bakim_id = :id")
           ->execute([':bugun' => date('Y-m-d'), ':sonraki' => $yeni_sonraki, ':id' => $bakim_id]);

        sistemLogla($db, 'Periyodik Bakım', 'Bakım İş Emri Açıldı', "Bakım #{$bakim_id} -> İş Emri #{$yeni_tid} oluşturuldu. Sonraki bakım: {$yeni_sonraki}");
        $mesaj = "#{$yeni_tid} numaralı periyodik bakım iş emri oluşturuldu ve bir sonraki bakım tarihi " . date('d.m.Y', strtotime($yeni_sonraki)) . " olarak güncellendi.";
    }
}

// 3. BAKIMI TAMAMLANDI İŞARETLE (SONRAKİ PERİYODA İLERLET)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bakim_periyot_tamamla'])) {
    $bakim_id = (int) ($_POST['bakim_id'] ?? 0);
    $bs = $db->prepare("SELECT plan_adi, periyot_gun FROM periyodik_bakimlar WHERE bakim_id = :id LIMIT 1");
    $bs->execute([':id' => $bakim_id]);
    $plan = $bs->fetch(PDO::FETCH_ASSOC);
    if ($plan) {
        $pgun = max(1, (int) $plan['periyot_gun']);
        $yeni_sonraki = date('Y-m-d', strtotime("+{$pgun} days"));
        $db->prepare("UPDATE periyodik_bakimlar SET son_bakim_tarihi = :bugun, sonraki_bakim_tarihi = :sonraki, son_bildirim_tarihi = NULL WHERE bakim_id = :id")
           ->execute([':bugun' => date('Y-m-d'), ':sonraki' => $yeni_sonraki, ':id' => $bakim_id]);
        sistemLogla($db, 'Periyodik Bakım', 'Periyodik Bakım Tamamlandı', "{$plan['plan_adi']} tamamlandı. Sonraki tarih: {$yeni_sonraki}");
        $mesaj = "'{$plan['plan_adi']}' bakımı tamamlandı olarak işlendi. Sonraki planlı tarih: " . date('d.m.Y', strtotime($yeni_sonraki));
    }
}

// 4. YÖNETİCİ: BAKIM PLANI SİLME
if ($norm_rol === 'admin' && isset($_GET['sil_bakim'])) {
    $sil_id = (int) $_GET['sil_bakim'];
    if ($sil_id > 0) {
        $db->prepare("DELETE FROM periyodik_bakimlar WHERE bakim_id = :id")->execute([':id' => $sil_id]);
        sistemLogla($db, 'Periyodik Bakım', 'Bakım Planı Silindi', "Periyodik Bakım Planı #{$sil_id} silindi.");
        $mesaj = "Periyodik bakım planı sistemden kaldırıldı.";
    }
    if (!$is_partial) {
        header("Location: {$ana_panel_url}?sayfa=bakim_takvimi");
        exit;
    }
}

// TAKVİM AY SEÇİMİ (YYYY-MM)
$secili_ay = trim($_GET['ay'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $secili_ay)) {
    $secili_ay = date('Y-m');
}
$ay_ilk_gun = $secili_ay . '-01';
$ay_ts = strtotime($ay_ilk_gun);
$ay_gun_sayisi = (int) date('t', $ay_ts);
$ay_son_gun = $secili_ay . '-' . str_pad((string) $ay_gun_sayisi, 2, '0', STR_PAD_LEFT);
$onceki_ay = date('Y-m', strtotime('-1 month', $ay_ts));
$sonraki_ay = date('Y-m', strtotime('+1 month', $ay_ts));
$ilk_gun_hafta_indeks = (int) date('N', $ay_ts); // 1 = Pazartesi .. 7 = Pazar

$ay_adlari = [1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'];
$secili_ay_baslik = $ay_adlari[(int) date('n', $ay_ts)] . ' ' . date('Y', $ay_ts);

// Tüm periyodik bakım planları
$bakim_planlari = $db->query("
    SELECT pb.*,
           c.cihaz_kodu, c.cihaz_adi,
           l.region_or_building,
           u.ad_soyad AS personel_ad, u.kullanici_adi AS personel_kadi
    FROM periyodik_bakimlar pb
    LEFT JOIN cihazlar c ON c.cihaz_id = pb.asset_id
    LEFT JOIN locations_units l ON l.location_id = pb.location_id
    LEFT JOIN kullanicilar u ON u.id = pb.sorumlu_personel_id
    ORDER BY pb.sonraki_bakim_tarihi ASC, pb.bakim_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Seçili aydaki aktif müşteri randevuları ve saha işleri (Madde 6)
$randevu_sql = "
    SELECT a.id, a.title, a.category, a.priority, a.location, a.durum,
           a.available_date, a.available_time_slot, a.assigned_staff_id,
           p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi
    FROM arizalar a
    LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
    WHERE a.durum != 'İptal Edildi'
      AND a.available_date BETWEEN :bas AND :bit
";
$randevu_params = [':bas' => $ay_ilk_gun, ':bit' => $ay_son_gun];
if ($norm_rol === 'personel') {
    $randevu_sql .= " AND (a.assigned_staff_id = :uid OR a.assigned_staff_id IS NULL)";
    $randevu_params[':uid'] = $aktif_uid;
}
$randevu_sql .= " ORDER BY a.available_date ASC, a.available_time_slot ASC, a.id ASC";
$rs = $db->prepare($randevu_sql);
$rs->execute($randevu_params);
$aylik_randevular = $rs->fetchAll(PDO::FETCH_ASSOC);

// Gün bazlı etkinlik haritası ve SAAT DİLİMİ ÇAKIŞMA ANALİZİ
$gunluk_etkinlikler = [];
$slot_sayaclari = [];
foreach ($aylik_randevular as $rv) {
    $g = $rv['available_date'];
    $slot = trim((string) ($rv['available_time_slot'] ?? '')) ?: 'Belirtilmedi';
    $pers_isim = ($rv['personel_ad'] ?: $rv['personel_kadi']) ?: 'Atanmadı';
    $gunluk_etkinlikler[$g]['randevular'][] = [
        'id'       => (int) $rv['id'],
        'baslik'   => $rv['title'] ?? 'Arıza',
        'saat'     => $slot,
        'personel' => $pers_isim,
        'durum'    => $rv['durum'] ?? 'Beklemede',
        'oncelik'  => $rv['priority'] ?? 'Normal'
    ];

    if (($rv['durum'] ?? '') !== 'Çözüldü' && $slot !== 'Tüm Gün Müsait') {
        // Aynı gün + aynı saat aralığında birden fazla açık randevu (veya aynı teknisyene çifte randevu) çakışması
        $anahtar = $g . '|' . $slot;
        $slot_sayaclari[$anahtar][] = [
            'id'       => (int) $rv['id'],
            'baslik'   => $rv['title'] ?? 'Arıza',
            'tarih'    => $g,
            'saat'     => $slot,
            'personel' => $pers_isim
        ];
    }
}

foreach ($bakim_planlari as $bp) {
    $bt = $bp['sonraki_bakim_tarihi'] ?? '';
    if ($bt >= $ay_ilk_gun && $bt <= $ay_son_gun && ($bp['durum'] ?? 'Aktif') === 'Aktif') {
        $gunluk_etkinlikler[$bt]['bakimlar'][] = [
            'bakim_id' => (int) $bp['bakim_id'],
            'plan_adi' => $bp['plan_adi'],
            'periyot'  => $bp['periyot_etiket']
        ];
    }
}

$cakismalar = [];
$cakisan_gunler = [];
foreach ($slot_sayaclari as $anahtar => $kayit_grubu) {
    if (count($kayit_grubu) >= 2) {
        $cakismalar[] = $kayit_grubu;
        $cakisan_gunler[$kayit_grubu[0]['tarih']] = true;
    }
}

$bugun_str = date('Y-m-d');
$yedi_gun_str = date('Y-m-d', strtotime('+7 days'));
$yaklasan_veya_geciken = 0;
foreach ($bakim_planlari as $bp) {
    if (($bp['durum'] ?? 'Aktif') === 'Aktif' && $bp['sonraki_bakim_tarihi'] <= $yedi_gun_str) {
        $yaklasan_veya_geciken++;
    }
}

$kategoriler = $db->query("SELECT kategori_adi FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC")->fetchAll(PDO::FETCH_COLUMN);
$cihazlar_secim = $db->query("SELECT cihaz_id, cihaz_kodu, cihaz_adi, kategori, location_id FROM cihazlar WHERE durum != 'Kullanım Dışı' ORDER BY cihaz_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$lokasyonlar_secim = $db->query("SELECT location_id, region_or_building, floor_and_section FROM locations_units ORDER BY location_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$personeller_secim = $db->query("SELECT id, kullanici_adi, ad_soyad FROM kullanicilar WHERE LOWER(rol) IN ('personel', 'teknisyen') ORDER BY ad_soyad ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="view-wrapper" data-page-key="bakim_takvimi">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> ÖNLEYİCİ BAKIM & SAHA RANDEVU PLANLAMA</p>
            <h1>Periyodik Bakım ve Saha Randevu Takvimi</h1>
            <p>Düzenli cihaz/tesisat bakımlarını tek tıkla iş emrine dönüştürün ve müşteri randevularındaki saat çakışmalarını aylık takvimde izleyin.</p>
        </div>
        <div class="page-header-actions">
            <a href="cihaz_envanteri.php" data-page="cihaz_envanteri" class="btn btn-soft">🖥️ Cihaz Envanteri</a>
            <?php if ($norm_rol === 'admin'): ?>
                <a href="bekleyen_isler.php" data-page="bekleyen_isler" class="btn btn-secondary">📋 İş Emirleri & Atama</a>
            <?php else: ?>
                <a href="personel_paneli.php?sayfa=gorevlerim" data-page="gorevlerim" class="btn btn-secondary">🛠️ Görevlerime Git</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>
    <?php if ($hata !== ''): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>

    <!-- 4 EŞİT ÖZET KARTI -->
    <section class="stats-grid" aria-label="Bakım ve randevu özeti">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Periyodik Bakım Planı</span>
                <span class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= count($bakim_planlari) ?></div>
            <div class="stat-foot"><span class="badge badge-blue">Aktif Plan</span><span>düzenli kontrol takvimi</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Yaklaşan / Geciken Bakım</span>
                <span class="stat-icon icon-amber">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $yaklasan_veya_geciken ?></div>
            <div class="stat-foot"><span class="badge <?= $yaklasan_veya_geciken > 0 ? 'badge-amber' : 'badge-emerald' ?>">7 Gün İçinde</span><span>müdahale zamanı gelen</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Bu Ayki Saha Randevusu</span>
                <span class="stat-icon icon-violet">
                    <svg viewBox="0 0 24 24"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= count($aylik_randevular) ?></div>
            <div class="stat-foot"><span class="badge badge-violet"><?= htmlspecialchars($secili_ay_baslik) ?></span><span>planlı müşteri randevusu</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Randevu Saat Çakışması</span>
                <span class="stat-icon <?= count($cakismalar) > 0 ? 'icon-rose' : 'icon-emerald' ?>">
                    <svg viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                </span>
            </div>
            <div class="stat-value" style="color: <?= count($cakismalar) > 0 ? 'var(--rose)' : 'var(--emerald)' ?>;"><?= count($cakismalar) ?></div>
            <div class="stat-foot">
                <span class="badge <?= count($cakismalar) > 0 ? 'badge-rose' : 'badge-emerald' ?>">
                    <?= count($cakismalar) > 0 ? 'Çakışma Var' : 'Çakışma Yok' ?>
                </span>
                <span>aynı saat dilimi analizi</span>
            </div>
        </article>
    </section>

    <?php if (!empty($cakismalar)): ?>
        <div class="alert error" style="flex-direction: column; align-items: flex-start; gap: 8px;">
            <strong>⚠️ Tespit Edilen Randevu Saat Çakışmaları (<?= count($cakismalar) ?> Dilim)</strong>
            <?php foreach ($cakismalar as $ck):
                $ilk = $ck[0];
                $etiketler = array_map(fn($x) => '#' . $x['id'] . ' ' . $x['baslik'] . ' (' . $x['personel'] . ')', $ck);
            ?>
                <div style="font-size: 13px; font-weight: 500;">
                    • <strong><?= date('d.m.Y', strtotime($ilk['tarih'])) ?> · <?= htmlspecialchars($ilk['saat']) ?>:</strong>
                    <?= htmlspecialchars(implode(' ⚡ ', $etiketler)) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- MADDE 6: GÖRSEL AYLIK RANDEVU & SAHA PLANLAMA TAKVİMİ -->
    <section class="surface-card">
        <div class="card-header card-header-bordered" style="flex-wrap: wrap; gap: 12px;">
            <div>
                <h2>📆 Saha Randevu ve Bakım Planlama Takvimi — <?= htmlspecialchars($secili_ay_baslik) ?></h2>
                <p>Müşteri randevu saatlerini (🟦), periyodik bakım günlerini (🟧) ve saat çakışmalarını (🟥) tek takvimde inceleyin.</p>
            </div>
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <a href="bakim_takvimi.php?ay=<?= urlencode($onceki_ay) ?>" data-spa-link class="btn btn-secondary btn-sm">← Önceki Ay</a>
                <a href="bakim_takvimi.php?ay=<?= urlencode(date('Y-m')) ?>" data-spa-link class="btn btn-soft btn-sm">Bugün</a>
                <a href="bakim_takvimi.php?ay=<?= urlencode($sonraki_ay) ?>" data-spa-link class="btn btn-secondary btn-sm">Sonraki Ay →</a>
            </div>
        </div>

        <div class="planner-weekdays" aria-hidden="true">
            <span>Pzt</span><span>Sal</span><span>Çar</span><span>Per</span><span>Cum</span><span>Cmt</span><span>Paz</span>
        </div>

        <div class="planner-calendar-grid">
            <?php
            for ($bos = 1; $bos < $ilk_gun_hafta_indeks; $bos++):
            ?>
                <div class="planner-day is-empty" aria-hidden="true"></div>
            <?php endfor; ?>

            <?php
            $gun_kisa_adlar = [1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Paz'];
            for ($gun = 1; $gun <= $ay_gun_sayisi; $gun++):
                $tarih_kodu = $secili_ay . '-' . str_pad((string) $gun, 2, '0', STR_PAD_LEFT);
                $bugun_mu = ($tarih_kodu === $bugun_str);
                $etk = $gunluk_etkinlikler[$tarih_kodu] ?? [];
                $g_randevular = $etk['randevular'] ?? [];
                $g_bakimlar = $etk['bakimlar'] ?? [];
                $cakisiyor_mu = isset($cakisan_gunler[$tarih_kodu]);
                $toplam_etk = count($g_randevular) + count($g_bakimlar);
                $hafta_gunu_ad = $gun_kisa_adlar[(int) date('N', strtotime($tarih_kodu))];
            ?>
                <div class="planner-day<?= $bugun_mu ? ' is-today' : '' ?><?= $cakisiyor_mu ? ' has-conflict' : '' ?><?= $toplam_etk > 0 ? ' has-events' : '' ?>">
                    <div class="planner-day-head">
                        <span class="planner-day-num">
                            <?= $gun ?>
                            <small class="planner-mobile-dow"><?= $hafta_gunu_ad ?></small>
                        </span>
                        <?php if ($cakisiyor_mu): ?>
                            <span class="planner-conflict-tag">⚠️ Çakışma</span>
                        <?php elseif ($bugun_mu): ?>
                            <span class="planner-today-tag">Bugün</span>
                        <?php endif; ?>
                    </div>

                    <div class="planner-events">
                        <?php foreach ($g_bakimlar as $gb): ?>
                            <div class="planner-chip chip-maint" title="<?= htmlspecialchars($gb['plan_adi'] . ' (' . $gb['periyot'] . ')') ?>">
                                🔧 <?= htmlspecialchars(mb_substr($gb['plan_adi'], 0, 26, 'UTF-8')) ?>
                            </div>
                        <?php endforeach; ?>

                        <?php foreach ($g_randevular as $gr):
                            $cozuldu_chip = ($gr['durum'] === 'Çözüldü') ? ' chip-done' : '';
                        ?>
                            <div class="planner-chip chip-appt<?= $cozuldu_chip ?>" title="<?= htmlspecialchars('#' . $gr['id'] . ' ' . $gr['baslik'] . ' · ' . $gr['saat'] . ' · ' . $gr['personel']) ?>">
                                <strong>#<?= $gr['id'] ?></strong> <?= htmlspecialchars($gr['saat']) ?> · <?= htmlspecialchars(mb_substr($gr['baslik'], 0, 18, 'UTF-8')) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endfor; ?>
        </div>
    </section>

    <?php if ($norm_rol === 'admin'): ?>
        <!-- MADDE 2: YÖNETİCİ YENİ PERİYODİK BAKIM PLANI OLUŞTURMA -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>➕ Yeni Periyodik (Önleyici) Bakım Planı Tanımla</h2>
                    <p>Klima, sunucu odası, elektrik panosu, yazıcı veya jeneratör gibi varlıklar için otomatik uyarı üreten bakım takvimi oluşturun.</p>
                </div>
            </div>

            <form action="bakim_takvimi.php" method="POST" data-spa-form>
                <input type="hidden" name="periyodik_plan_ekle" value="1">

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label">Bakım Planı Başlığı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="plan_adi" placeholder="Örn: Jeneratör Yakıt & Otomatik Devreye Girme Testi" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Bakım Kategorisi</label>
                        <select class="form-control" name="kategori">
                            <?php foreach ($kategoriler as $kat_ad): ?>
                                <option value="<?= htmlspecialchars($kat_ad) ?>"><?= htmlspecialchars($kat_ad) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tekrarlama Periyodu <span class="req">*</span></label>
                        <select class="form-control" name="periyot_gun">
                            <?php foreach ($periyot_haritasi as $gun_k => $et_v): ?>
                                <option value="<?= $gun_k ?>" <?= $gun_k === 30 ? 'selected' : '' ?>><?= htmlspecialchars($et_v) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-3">
                    <div class="form-group">
                        <label class="form-label">İlgili Cihaz (İsteğe Bağlı)</label>
                        <select class="form-control" name="asset_id">
                            <option value="">— Genel Bina / Tesisat Bakımı —</option>
                            <?php foreach ($cihazlar_secim as $cs): ?>
                                <option value="<?= (int) $cs['cihaz_id'] ?>">
                                    <?= htmlspecialchars($cs['cihaz_kodu'] . ' — ' . $cs['cihaz_adi']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Hizmet Bölgesi / Bina</label>
                        <select class="form-control" name="location_id">
                            <option value="">— Tüm Yerleşke / Genel —</option>
                            <?php foreach ($lokasyonlar_secim as $ls): ?>
                                <option value="<?= (int) $ls['location_id'] ?>">
                                    <?= htmlspecialchars($ls['region_or_building'] . (!empty($ls['floor_and_section']) ? ' · ' . $ls['floor_and_section'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Varsayılan Sorumlu Teknisyen</label>
                        <select class="form-control" name="sorumlu_personel_id">
                            <option value="">🤖 Otomatik İş Yükü Dengeleme ile Ata</option>
                            <?php foreach ($personeller_secim as $ps): ?>
                                <option value="<?= (int) $ps['id'] ?>"><?= htmlspecialchars(($ps['ad_soyad'] ?: $ps['kullanici_adi'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">İlk Planlanan Bakım Tarihi <span class="req">*</span></label>
                        <input type="date" class="form-control" name="sonraki_bakim_tarihi" value="<?= date('Y-m-d', strtotime('+7 days')) ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Bakım Kontrol Listesi (Checklist)</label>
                        <input type="text" class="form-control" name="kontrol_listesi" placeholder="Örn: Filtre temizliği, voltaj ölçümü, fan rulman ve sensör testi">
                    </div>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-primary">＋ Bakım Planını Takvime Ekle</button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <!-- PERİYODİK BAKIM PLANLARI LİSTESİ & TEK TIKLA GÖREV EMRİ -->
    <section class="surface-card table-card">
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>🗓️ Kayıtlı Periyodik (Önleyici) Bakım Planları</h2>
                <span class="count-pill"><?= count($bakim_planlari) ?> plan</span>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (!empty($bakim_planlari)): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>BAKIM PLANI & KONTROL LİSTESİ</th>
                            <th>CİHAZ / KONUM</th>
                            <th>PERİYOT & SORUMLU</th>
                            <th>PLANLANAN TARİH</th>
                            <th style="text-align: right;">HIZLI İŞLEM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bakim_planlari as $bp):
                            $bid = (int) $bp['bakim_id'];
                            $starih = $bp['sonraki_bakim_tarihi'];
                            $kalan_gun = (int) floor((strtotime($starih . ' 23:59:59') - strtotime($bugun_str . ' 00:00:00')) / 86400);
                            if ($kalan_gun < 0) {
                                $b_sinif = 'badge-rose';
                                $b_etiket = '⚠️ ' . abs($kalan_gun) . ' gün gecikti';
                            } elseif ($kalan_gun === 0) {
                                $b_sinif = 'badge-amber';
                                $b_etiket = '⏳ Bugün Yapılmalı';
                            } elseif ($kalan_gun <= 7) {
                                $b_sinif = 'badge-amber';
                                $b_etiket = '🗓️ ' . $kalan_gun . ' gün kaldı';
                            } else {
                                $b_sinif = 'badge-emerald';
                                $b_etiket = '✓ ' . date('d.m.Y', strtotime($starih));
                            }
                            $sorumlu_ad = (($bp['personel_ad'] ?? '') ?: ($bp['personel_kadi'] ?? '')) ?: '🤖 Oto-Atama';
                        ?>
                            <tr>
                                <td>
                                    <div class="ticket-cell-main" style="max-width: 320px; white-space: normal;">
                                        <span class="ticket-id">BKM-#<?= $bid ?> · <?= htmlspecialchars($bp['kategori']) ?></span>
                                        <span class="ticket-title"><?= htmlspecialchars($bp['plan_adi']) ?></span>
                                        <?php if (!empty($bp['kontrol_listesi'])): ?>
                                            <span class="ticket-sub">📋 <?= htmlspecialchars($bp['kontrol_listesi']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($bp['cihaz_kodu'])): ?>
                                        <div><strong>🖥️ <?= htmlspecialchars($bp['cihaz_kodu']) ?></strong></div>
                                        <div class="ticket-sub"><?= htmlspecialchars($bp['cihaz_adi']) ?></div>
                                    <?php else: ?>
                                        <span class="category-chip">Genel Tesisat</span>
                                    <?php endif; ?>
                                    <?php if (!empty($bp['region_or_building'])): ?>
                                        <div class="ticket-sub" style="margin-top:3px;">📍 <?= htmlspecialchars($bp['region_or_building']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="category-chip"><?= htmlspecialchars($bp['periyot_etiket']) ?></span>
                                    <div class="ticket-sub" style="margin-top:4px;">🛠️ <?= htmlspecialchars($sorumlu_ad) ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $b_sinif ?>"><?= htmlspecialchars($b_etiket) ?></span>
                                    <div class="ticket-sub" style="margin-top:4px;">
                                        Planlı: <?= date('d.m.Y', strtotime($starih)) ?>
                                        <?php if (!empty($bp['son_bakim_tarihi'])): ?>
                                            <br>Son: <?= date('d.m.Y', strtotime($bp['son_bakim_tarihi'])) ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="text-align: right;">
                                    <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                        <form action="bakim_takvimi.php?ay=<?= urlencode($secili_ay) ?>" method="POST" data-spa-form style="margin:0;">
                                            <input type="hidden" name="bakim_is_emri_olustur" value="1">
                                            <input type="hidden" name="bakim_id" value="<?= $bid ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" title="Personele iş emri olarak ata ve sonraki periyoda ilerlet">
                                                ⚡ İş Emri Aç
                                            </button>
                                        </form>
                                        <form action="bakim_takvimi.php?ay=<?= urlencode($secili_ay) ?>" method="POST" data-spa-form style="margin:0;">
                                            <input type="hidden" name="bakim_periyot_tamamla" value="1">
                                            <input type="hidden" name="bakim_id" value="<?= $bid ?>">
                                            <button type="submit" class="btn btn-soft btn-sm" title="Bakımı tamamlandı işaretle">
                                                ✓ Tamamla
                                            </button>
                                        </form>
                                        <?php if ($norm_rol === 'admin'): ?>
                                            <a href="bakim_takvimi.php?sil_bakim=<?= $bid ?>&ay=<?= urlencode($secili_ay) ?>" data-spa-link data-confirm="Bu periyodik bakım planını silmek istediğinize emin misiniz?" class="btn btn-danger btn-sm">Sil</a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🗓️</div>
                    <strong>Henüz periyodik bakım planı tanımlanmadı</strong>
                    <p>Yukarıdaki formdan aylık veya yıllık önleyici bakım planları ekleyebilirsiniz.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Önleyici Bakım ve Saha Planlama</span>
        <span>Yaklaşan bakımlar bildirim kutusuna otomatik hatırlatma düşürür.</span>
    </footer>
</div>
