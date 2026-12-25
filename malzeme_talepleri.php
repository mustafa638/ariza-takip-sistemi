<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_duyuru']) && !isset($_GET['sil_talep']) && !isset($_GET['sil_stok'])) {
    header("Location: admin.php?sayfa=malzeme_talepleri");
    exit;
}

$mesaj = '';
$hata = '';

// DEPO STOKTAN OTOMATİK DÜŞÜM YARDIMCISI
function stoktanOtomatikDus(PDO $db, int $stok_id, int $adet): float {
    if ($stok_id <= 0 || $adet <= 0) return 0.0;
    $s = $db->prepare("SELECT miktar, birim_fiyat FROM depo_stok WHERE stok_id = :id LIMIT 1");
    $s->execute([':id' => $stok_id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 0.0;

    $yeni_miktar = max(0, (int) $row['miktar'] - $adet);
    $db->prepare("UPDATE depo_stok SET miktar = :m WHERE stok_id = :id")
       ->execute([':m' => $yeni_miktar, ':id' => $stok_id]);

    return round(((float) $row['birim_fiyat']) * $adet, 2);
}

// 0. DEPO YENİ STOK KALEMİ EKLEME VEYA STOK MİKTARI GÜNCELLEME
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['yeni_stok_ekle'])) {
    $kod = strtoupper(trim($_POST['parca_kodu'] ?? ''));
    $ad = trim($_POST['parca_adi'] ?? '');
    $kat = trim($_POST['kategori'] ?? 'Genel Donanım');
    $mik = max(0, (int) ($_POST['miktar'] ?? 0));
    $esik = max(1, (int) ($_POST['kritik_esik'] ?? 5));
    $birim = trim($_POST['birim'] ?? 'Adet') ?: 'Adet';
    $fiyat = max(0, (float) ($_POST['birim_fiyat'] ?? 0));

    if ($kod === '' || $ad === '') {
        $hata = "Parça kodu ve parça adı zorunludur.";
    } else {
        $stmt = $db->prepare("
            INSERT INTO depo_stok (parca_kodu, parca_adi, kategori, miktar, kritik_esik, birim, birim_fiyat)
            VALUES (:kod, :ad, :kat, :mik, :esik, :birim, :fiyat)
            ON DUPLICATE KEY UPDATE parca_adi = :ad, kategori = :kat, miktar = miktar + :mik, kritik_esik = :esik, birim = :birim, birim_fiyat = :fiyat
        ");
        $stmt->execute([
            ':kod' => $kod, ':ad' => $ad, ':kat' => $kat,
            ':mik' => $mik, ':esik' => $esik, ':birim' => $birim, ':fiyat' => $fiyat
        ]);
        sistemLogla($db, 'Depo & Stok', 'Stok Kalemi Eklendi', "{$kod} - {$ad} ({$mik} {$birim})");
        $mesaj = "Depo stok kalemi ({$kod} - {$ad}) başarıyla kaydedildi.";
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stok_hizli_guncelle'])) {
    $sid = (int) ($_POST['stok_id'] ?? 0);
    $yeni_mik = max(0, (int) ($_POST['yeni_miktar'] ?? 0));
    if ($sid > 0) {
        $db->prepare("UPDATE depo_stok SET miktar = :m WHERE stok_id = :id")->execute([':m' => $yeni_mik, ':id' => $sid]);
        sistemLogla($db, 'Depo & Stok', 'Stok Miktarı Güncellendi', "Stok #{$sid} yeni miktar: {$yeni_mik}");
        $mesaj = "Depo stok adedi güncellendi.";
    }
}

if (isset($_GET['sil_stok'])) {
    $sid_sil = (int) $_GET['sil_stok'];
    $db->prepare("UPDATE technical_interventions SET stok_id = NULL WHERE stok_id = :id")->execute([':id' => $sid_sil]);
    $db->prepare("DELETE FROM depo_stok WHERE stok_id = :id")->execute([':id' => $sid_sil]);
    sistemLogla($db, 'Depo & Stok', 'Stok Kalemi Silindi', "Stok #{$sid_sil} silindi.");
    $mesaj = "Stok kalemi envanterden kaldırıldı.";
    if (!$is_partial) {
        header("Location: admin.php?sayfa=malzeme_talepleri");
        exit;
    }
}

// 1. ADMİN PANELİNDEN YENİ MALZEME / YEDEK PARÇA VE EK SÜRE TALEBİ OLUŞTURMA
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['yeni_malzeme_talebi_ekle'])) {
    $ticket_id = (int) ($_POST['ticket_id'] ?? 0);
    $staff_id = (int) ($_POST['staff_id'] ?? 0);
    $stok_id = !empty($_POST['stok_id']) ? (int) $_POST['stok_id'] : null;
    $istenen_adet = max(1, (int) ($_POST['istenen_adet'] ?? 1));
    $detay = trim($_POST['part_request_details'] ?? '');
    $miktar = $istenen_adet . ' Adet';
    $ek_sure = max(0, (int) ($_POST['extra_time_hours'] ?? 0));
    $baslangic_durumu = ($_POST['initial_status'] ?? 'Beklemede') === 'Onaylandı' ? 'Onaylandı' : 'Beklemede';
    $admin_notu = trim($_POST['admin_decision_note'] ?? '');

    if ($stok_id) {
        $st_s = $db->prepare("SELECT parca_kodu, parca_adi, birim FROM depo_stok WHERE stok_id = :id LIMIT 1");
        $st_s->execute([':id' => $stok_id]);
        $st_row = $st_s->fetch(PDO::FETCH_ASSOC);
        if ($st_row) {
            $miktar = $istenen_adet . ' ' . ($st_row['birim'] ?: 'Adet');
            $detay = $detay !== '' ? "{$st_row['parca_adi']} ({$st_row['parca_kodu']}) — {$detay}" : "{$st_row['parca_adi']} ({$st_row['parca_kodu']})";
        }
    }

    if ($ticket_id <= 0 || $detay === '') {
        $hata = "Lütfen ilgili arıza kaydını seçin ve depodan parça seçin veya malzeme bilgisini yazın.";
    } else {
        if ($staff_id <= 0) {
            $staff_id = (int) ($_SESSION['user_id'] ?? 1);
        }

        $maliyet = 0.00;
        $stok_dusuldu = 0;
        if ($baslangic_durumu === 'Onaylandı' && $stok_id) {
            $maliyet = stoktanOtomatikDus($db, $stok_id, $istenen_adet);
            $stok_dusuldu = 1;
        }

        $db->prepare("
            INSERT INTO technical_interventions (
                ticket_id, staff_id, stok_id, istenen_adet, parca_maliyeti, stoktan_dusuldu,
                part_request_details, part_quantity, extra_time_hours, part_request_status, admin_decision_note
            ) VALUES (
                :tid, :sid, :stkid, :iadet, :mal, :sdus,
                :det, :mik, :ek, :st, :not
            )
        ")->execute([
            ':tid'   => $ticket_id,
            ':sid'   => $staff_id,
            ':stkid' => $stok_id,
            ':iadet' => $istenen_adet,
            ':mal'   => $maliyet,
            ':sdus'  => $stok_dusuldu,
            ':det'   => $detay,
            ':mik'   => $miktar,
            ':ek'    => $ek_sure,
            ':st'    => $baslangic_durumu,
            ':not'   => $admin_notu
        ]);

        if ($baslangic_durumu === 'Beklemede') {
            $db->prepare("UPDATE arizalar SET durum = 'Parça Bekleniyor', assigned_staff_id = COALESCE(assigned_staff_id, :sid) WHERE id = :tid")
               ->execute([':sid' => $staff_id, ':tid' => $ticket_id]);
        } else {
            if ($ek_sure > 0) {
                $db->prepare("UPDATE arizalar SET due_date = DATE_ADD(COALESCE(due_date, NOW()), INTERVAL :saat HOUR), durum = 'İşlemde', assigned_staff_id = COALESCE(assigned_staff_id, :sid) WHERE id = :tid")
                   ->execute([':saat' => $ek_sure, ':sid' => $staff_id, ':tid' => $ticket_id]);
            } else {
                $db->prepare("UPDATE arizalar SET durum = 'İşlemde', assigned_staff_id = COALESCE(assigned_staff_id, :sid) WHERE id = :tid AND durum IN ('Beklemede', 'Parça Bekleniyor')")
                   ->execute([':sid' => $staff_id, ':tid' => $ticket_id]);
            }
        }

        bildirimGonder($db, $staff_id, "Malzeme Kaydı (#{$ticket_id})", "{$detay} ({$miktar}) — {$baslangic_durumu}", 'malzeme', 'gorevlerim', $ticket_id);
        sistemLogla($db, 'Malzeme & Ek Süre', 'Malzeme Talebi Oluşturuldu', "Arıza #{$ticket_id}: {$detay} ({$miktar}) - Durum: {$baslangic_durumu}");
        $mesaj = "Arıza #{$ticket_id} için malzeme / yedek parça talebi başarıyla oluşturuldu.";
    }
}

// 2. YEDEK PARÇA / EK SÜRE TALEBİNİ ONAYLA VEYA REDDET (Otomatik Stok Düşümlü)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['talep_karar'])) {
    $int_id = (int) ($_POST['intervention_id'] ?? 0);
    $karar = ($_POST['karar'] ?? '') === 'Onaylandı' ? 'Onaylandı' : 'Reddedildi';
    $admin_notu = trim($_POST['admin_decision_note'] ?? '');

    $bul = $db->prepare("SELECT * FROM technical_interventions WHERE intervention_id = :id LIMIT 1");
    $bul->execute([':id' => $int_id]);
    $kayit = $bul->fetch(PDO::FETCH_ASSOC);

    if ($kayit) {
        $maliyet = (float) ($kayit['parca_maliyeti'] ?? 0);
        $stok_dusuldu = (int) ($kayit['stoktan_dusuldu'] ?? 0);

        if ($karar === 'Onaylandı' && !empty($kayit['stok_id']) && $stok_dusuldu === 0) {
            $adet_dus = max(1, (int) ($kayit['istenen_adet'] ?? 1));
            $maliyet = stoktanOtomatikDus($db, (int) $kayit['stok_id'], $adet_dus);
            $stok_dusuldu = 1;
        }

        $db->prepare("UPDATE technical_interventions SET part_request_status = :k, admin_decision_note = :n, parca_maliyeti = :m, stoktan_dusuldu = :sd WHERE intervention_id = :id")
           ->execute([':k' => $karar, ':n' => $admin_notu, ':m' => $maliyet, ':sd' => $stok_dusuldu, ':id' => $int_id]);

        if ($karar === 'Onaylandı') {
            $ek_saat = (int) ($kayit['extra_time_hours'] ?? 0);
            if ($ek_saat > 0) {
                $db->prepare("UPDATE arizalar SET due_date = DATE_ADD(COALESCE(due_date, NOW()), INTERVAL :saat HOUR), durum = 'İşlemde' WHERE id = :tid")
                   ->execute([':saat' => $ek_saat, ':tid' => $kayit['ticket_id']]);
            } else {
                $db->prepare("UPDATE arizalar SET durum = 'İşlemde' WHERE id = :tid AND durum = 'Parça Bekleniyor'")
                   ->execute([':tid' => $kayit['ticket_id']]);
            }
        }

        if (!empty($kayit['staff_id'])) {
            bildirimGonder(
                $db,
                (int) $kayit['staff_id'],
                "Malzeme Talebi {$karar} (#{$kayit['ticket_id']})",
                ($kayit['part_request_details'] ?? 'Talep') . ($admin_notu !== '' ? " — Not: {$admin_notu}" : ''),
                'malzeme',
                'gorevlerim',
                (int) $kayit['ticket_id']
            );
        }

        sistemLogla($db, 'Malzeme & Ek Süre', "Talep {$karar}", "Arıza #{$kayit['ticket_id']} için yedek parça/süre talebi {$karar} olarak işaretlendi.");
        $mesaj = "Arıza #{$kayit['ticket_id']} için talep durumu \"{$karar}\" olarak güncellendi.";
    }
}

// 3. MALZEME TALEBİ SİLME
if (isset($_GET['sil_talep'])) {
    $tid_sil = (int) $_GET['sil_talep'];
    $db->prepare("DELETE FROM technical_interventions WHERE intervention_id = :id")->execute([':id' => $tid_sil]);
    sistemLogla($db, 'Malzeme & Ek Süre', 'Malzeme Talebi Silindi', "Talep #{$tid_sil} kaldırıldı.");
    $mesaj = "Malzeme talebi kaydı silindi.";
    if (!$is_partial) {
        header("Location: admin.php?sayfa=malzeme_talepleri");
        exit;
    }
}

// 4. PLANLI BAKIM / SİSTEM DUYURUSU OLUŞTUR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['yeni_duyuru_ekle'])) {
    $baslik = trim($_POST['baslik'] ?? '');
    $icerik = trim($_POST['icerik'] ?? '');
    $tur = $_POST['tur'] ?? 'Bilgi';
    $hedef = $_POST['hedef_rol'] ?? 'Tümü';

    if ($baslik !== '' && $icerik !== '') {
        $db->prepare("INSERT INTO duyurular (baslik, icerik, tur, hedef_rol, olusturan_admin) VALUES (:b, :i, :t, :h, :adm)")
           ->execute([
               ':b' => $baslik,
               ':i' => $icerik,
               ':t' => $tur,
               ':h' => $hedef,
               ':adm' => $_SESSION['kullanici_adi']
           ]);
        sistemLogla($db, 'Duyuru Yönetimi', 'Duyuru Yayınlandı', "Başlık: {$baslik} ({$hedef})");
        $mesaj = "Sistem duyurusu başarıyla yayınlandı.";
    }
}

// 5. DUYURU SİLME
if (isset($_GET['sil_duyuru'])) {
    $did = (int) $_GET['sil_duyuru'];
    $db->prepare("DELETE FROM duyurular WHERE duyuru_id = :id")->execute([':id' => $did]);
    sistemLogla($db, 'Duyuru Yönetimi', 'Duyuru Kaldırıldı', "Duyuru #{$did} silindi.");
    $mesaj = "Duyuru yayından kaldırıldı.";
    if (!$is_partial) {
        header("Location: admin.php?sayfa=malzeme_talepleri");
        exit;
    }
}

$stok_listesi = $db->query("SELECT * FROM depo_stok ORDER BY miktar <= kritik_esik DESC, parca_adi ASC")->fetchAll(PDO::FETCH_ASSOC);
$kritik_stok_sayisi = 0;
foreach ($stok_listesi as $st_it) {
    if ((int) $st_it['miktar'] <= (int) $st_it['kritik_esik']) {
        $kritik_stok_sayisi++;
    }
}

$aktif_arizalar = $db->query("SELECT id, title, category, durum, assigned_staff_id FROM arizalar WHERE durum != 'İptal Edildi' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$personel_secenekleri = $db->query("SELECT id, kullanici_adi, ad_soyad FROM kullanicilar WHERE LOWER(rol) IN ('personel', 'teknisyen', 'admin') ORDER BY rol DESC, ad_soyad ASC")->fetchAll(PDO::FETCH_ASSOC);

$talepler_sql = "
    SELECT ti.*, a.title AS ariza_baslik, a.priority, k.ad_soyad AS personel_ad, k.kullanici_adi AS personel_kadi
    FROM technical_interventions ti
    LEFT JOIN arizalar a ON a.id = ti.ticket_id
    LEFT JOIN kullanicilar k ON k.id = ti.staff_id
    WHERE ti.part_request_status != 'Yok'
    ORDER BY FIELD(ti.part_request_status, 'Beklemede', 'Onaylandı', 'Reddedildi'), ti.intervention_id DESC
";
$talepler = $db->query($talepler_sql)->fetchAll(PDO::FETCH_ASSOC);

$bekleyen_talep_sayisi = 0;
$toplam_parca_maliyeti = 0.0;
foreach ($talepler as $tlp) {
    if (($tlp['part_request_status'] ?? '') === 'Beklemede') $bekleyen_talep_sayisi++;
    if (($tlp['part_request_status'] ?? '') === 'Onaylandı') $toplam_parca_maliyeti += (float) ($tlp['parca_maliyeti'] ?? 0);
}

$duyurular = $db->query("SELECT * FROM duyurular ORDER BY duyuru_id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="view-wrapper" data-page-key="malzeme_talepleri">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> DEPO STOK · MALZEME YÖNETİMİ & DUYURULAR</p>
            <h1>Depo Envanteri, Malzeme Talepleri ve Duyurular</h1>
            <p>Depo yedek parça stoklarını takip edin, onaylanan malzeme taleplerini stoktan otomatik düşün ve sistem duyuruları yayınlayın.</p>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>
    <?php if ($hata !== ''): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>

    <!-- ÖZET İSTATİSTİK KARTLARI -->
    <section class="stats-grid">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Depo Parça Çeşidi</span>
                <span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg></span>
            </div>
            <div class="stat-value"><?= count($stok_listesi) ?></div>
            <div class="stat-foot"><span>Kayıtlı yedek parça kalemi</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Kritik Stok Uyarısı</span>
                <span class="stat-icon icon-rose"><svg viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
            </div>
            <div class="stat-value" style="color: <?= $kritik_stok_sayisi > 0 ? 'var(--rose)' : 'var(--emerald)' ?>;"><?= $kritik_stok_sayisi ?></div>
            <div class="stat-foot"><span>Eşik değerin altındaki parçalar</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Onay Bekleyen Talep</span>
                <span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            </div>
            <div class="stat-value"><?= $bekleyen_talep_sayisi ?></div>
            <div class="stat-foot"><span>Personel malzeme / ek süre isteği</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Onaylı Parça Maliyeti</span>
                <span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span>
            </div>
            <div class="stat-value">₺<?= number_format($toplam_parca_maliyeti, 0, ',', '.') ?></div>
            <div class="stat-foot"><span>Kullanılan yedek parça tutarı</span></div>
        </article>
    </section>

    <!-- ÜST BÖLÜM: YENİ MALZEME TALEBİ OLUŞTURMA & YENİ DUYURU YAYINLAMA -->
    <div class="equal-grid-2">
        <!-- SOL: YENİ MALZEME / YEDEK PARÇA TALEBİ OLUŞTUR -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>📦 Yeni Malzeme / Yedek Parça Talebi Oluştur</h2>
                    <p>Depodan parça seçildiğinde ve onaylandığında stoktan otomatik düşülür.</p>
                </div>
            </div>

            <?php if (count($aktif_arizalar) > 0): ?>
                <form action="malzeme_talepleri.php" method="POST" data-spa-form>
                    <input type="hidden" name="yeni_malzeme_talebi_ekle" value="1">

                    <div class="form-group">
                        <label class="form-label">İlgili Arıza Kaydı <span class="req">*</span></label>
                        <select class="form-control" name="ticket_id" required>
                            <option value="">Arıza kaydı seçin...</option>
                            <?php foreach ($aktif_arizalar as $aa): ?>
                                <option value="<?= (int) $aa['id'] ?>">
                                    #<?= (int) $aa['id'] ?> — <?= htmlspecialchars($aa['title'] ?? 'Arıza') ?> (<?= htmlspecialchars($aa['durum'] ?? 'Beklemede') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Sorumlu Personel</label>
                            <select class="form-control" name="staff_id">
                                <?php foreach ($personel_secenekleri as $ps):
                                    $ps_ad = ($ps['ad_soyad'] ?: $ps['kullanici_adi']);
                                ?>
                                    <option value="<?= (int) $ps['id'] ?>"><?= htmlspecialchars($ps_ad) ?> (@<?= htmlspecialchars($ps['kullanici_adi']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Talep Durumu</label>
                            <select class="form-control" name="initial_status">
                                <option value="Beklemede">Beklemede (Onay Kuyruğu)</option>
                                <option value="Onaylandı">Onaylandı (Stoktan Düş & Tedarik Et)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Depo Envanterinden Parça Seçin (İsteğe Bağlı)</label>
                        <select class="form-control" name="stok_id">
                            <option value="">— Depo dışı özel malzeme / manuel giriş —</option>
                            <?php foreach ($stok_listesi as $st): ?>
                                <option value="<?= (int) $st['stok_id'] ?>">
                                    <?= htmlspecialchars("{$st['parca_kodu']} · {$st['parca_adi']} — Stok: {$st['miktar']} {$st['birim']} (₺" . number_format((float) $st['birim_fiyat'], 2, ',', '.') . ")") ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Malzeme Detayı / Talep Nedeni</label>
                        <input type="text" class="form-control" name="part_request_details" placeholder="Örn: Cihaz güç ünitesi değişimi gerekiyor">
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Adet / Miktar</label>
                            <input type="number" class="form-control" name="istenen_adet" value="1" min="1">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Ek Çözüm Süresi (Saat)</label>
                            <input type="number" class="form-control" name="extra_time_hours" value="0" min="0">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Yönetici / Tedarik Notu (İsteğe Bağlı)</label>
                        <input type="text" class="form-control" name="admin_decision_note" placeholder="Örn: Depodan teslim edilecek">
                    </div>

                    <div class="form-actions-end">
                        <button type="submit" class="btn btn-primary">＋ Malzeme Talebini Oluştur</button>
                    </div>
                </form>
            <?php else: ?>
                <div class="empty-state" style="padding: 24px 0;">
                    <strong>Sistemde henüz kayıtlı arıza bulunmuyor</strong>
                    <p>Malzeme talebi oluşturabilmek için önce bir arıza kaydı açmalısınız.</p>
                    <button type="button" class="btn btn-primary btn-sm" data-open-ticket-modal>＋ Yeni Arıza Kaydı Aç</button>
                </div>
            <?php endif; ?>
        </section>

        <!-- SAĞ: YENİ DUYURU / PLANLI BAKIM BİLDİRİMİ YAYINLA -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>📢 Yeni Duyuru / Bakım Bildirimi Yayınla</h2>
                    <p>Oluşturulan duyurular seçilen hedef kitlenin panelinde anında gösterilir.</p>
                </div>
            </div>

            <form action="malzeme_talepleri.php" method="POST" data-spa-form>
                <input type="hidden" name="yeni_duyuru_ekle" value="1">

                <div class="form-group">
                    <label class="form-label">Duyuru Başlığı <span class="req">*</span></label>
                    <input type="text" class="form-control" name="baslik" placeholder="Örn: Hafta Sonu Planlı Ağ Bakım Çalışması" required>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Duyuru Türü</label>
                        <select class="form-control" name="tur">
                            <option value="Bilgi">Bilgilendirme</option>
                            <option value="Bakım">Planlı Bakım</option>
                            <option value="Acil">Acil Uyarı</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Hedef Kitle</label>
                        <select class="form-control" name="hedef_rol">
                            <option value="Tümü">Tüm Kullanıcılar & Personeller</option>
                            <option value="Kullanici">Sadece Müşteriler / Kullanıcılar</option>
                            <option value="Personel">Sadece Teknik Personeller</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Duyuru Metni <span class="req">*</span></label>
                    <textarea class="form-control" name="icerik" rows="5" placeholder="Duyuru detaylarını yazın..." required></textarea>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-emerald">Duyuruyu Yayınla →</button>
                </div>
            </form>
        </section>
    </div>

    <!-- DEPO & YEDEK PARÇA STOK ENVANTERİ -->
    <div class="split-grid-2">
        <section class="surface-card table-card">
            <div class="table-card-head">
                <div class="card-title-group">
                    <h2>🏭 Depo & Yedek Parça Stok Envanteri</h2>
                    <span class="count-pill"><?= count($stok_listesi) ?> kalem</span>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>PARÇA KODU & ADI</th>
                            <th>MEVCUT STOK</th>
                            <th>BİRİM FİYAT</th>
                            <th style="text-align: right;">STOK GÜNCELLE</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stok_listesi as $st):
                            $kritik_mi = ((int) $st['miktar'] <= (int) $st['kritik_esik']);
                        ?>
                            <tr class="<?= $kritik_mi ? 'sla-breach-row' : '' ?>">
                                <td>
                                    <div class="ticket-cell-main" style="min-width:170px;">
                                        <span class="ticket-id"><?= htmlspecialchars($st['parca_kodu']) ?> · <?= htmlspecialchars($st['kategori']) ?></span>
                                        <span class="ticket-title"><?= htmlspecialchars($st['parca_adi']) ?></span>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge <?= $kritik_mi ? 'badge-rose' : 'badge-emerald' ?>">
                                        <?= (int) $st['miktar'] ?> <?= htmlspecialchars($st['birim']) ?>
                                        <?= $kritik_mi ? ' · Kritik!' : '' ?>
                                    </span>
                                </td>
                                <td><strong>₺<?= number_format((float) $st['birim_fiyat'], 2, ',', '.') ?></strong></td>
                                <td style="text-align: right;">
                                    <form action="malzeme_talepleri.php" method="POST" class="assign-form-row" style="justify-content:flex-end;" data-spa-form>
                                        <input type="hidden" name="stok_hizli_guncelle" value="1">
                                        <input type="hidden" name="stok_id" value="<?= (int) $st['stok_id'] ?>">
                                        <input type="number" name="yeni_miktar" value="<?= (int) $st['miktar'] ?>" min="0" class="form-control" style="width:78px;">
                                        <button type="submit" class="btn btn-soft btn-sm">Kaydet</button>
                                        <a href="malzeme_talepleri.php?sil_stok=<?= (int) $st['stok_id'] ?>" class="btn btn-danger btn-sm" data-spa-link data-confirm="Bu stok kalemini silmek istiyor musunuz?">Sil</a>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>➕ Depoya Yeni Parça Ekle</h2>
                    <p>Yeni yedek parça tanımlayın veya mevcut koda stok ekleyin.</p>
                </div>
            </div>

            <form action="malzeme_talepleri.php" method="POST" data-spa-form>
                <input type="hidden" name="yeni_stok_ekle" value="1">

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Parça Kodu <span class="req">*</span></label>
                        <input type="text" class="form-control" name="parca_kodu" placeholder="Örn: ELK-205" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kategori</label>
                        <input type="text" class="form-control" name="kategori" value="Genel Donanım">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Parça / Malzeme Adı <span class="req">*</span></label>
                    <input type="text" class="form-control" name="parca_adi" placeholder="Örn: 24 Port Gigabit Switch" required>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Başlangıç Stoku</label>
                        <input type="number" class="form-control" name="miktar" value="10" min="0" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kritik Uyarı Eşiği</label>
                        <input type="number" class="form-control" name="kritik_esik" value="5" min="1" required>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Birim</label>
                        <input type="text" class="form-control" name="birim" value="Adet">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Birim Fiyat (₺)</label>
                        <input type="number" step="0.01" class="form-control" name="birim_fiyat" value="0.00" min="0">
                    </div>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-primary">＋ Envantere Kaydet</button>
                </div>
            </form>
        </section>
    </div>

    <!-- YEDEK PARÇA VE EK SÜRE TALEPLERİ LİSTESİ -->
    <section class="surface-card table-card">
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>Kayıtlı Yedek Parça / Malzeme ve Ek Süre Talepleri</h2>
                <span class="count-pill"><?= count($talepler) ?> talep</span>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (count($talepler) > 0): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ARIZA KAYDI</th>
                            <th>SORUMLU PERSONEL</th>
                            <th>MALZEME / PARÇA & AÇIKLAMA</th>
                            <th>MİKTAR / MALİYET</th>
                            <th>DURUM</th>
                            <th style="text-align: right;">YÖNETİCİ KARARI & İŞLEM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($talepler as $t):
                            $durum = $t['part_request_status'] ?? 'Beklemede';
                            $rozet = 'badge-amber';
                            if ($durum === 'Onaylandı') $rozet = 'badge-emerald';
                            elseif ($durum === 'Reddedildi') $rozet = 'badge-rose';
                        ?>
                            <tr>
                                <td>
                                    <div class="ticket-cell-main">
                                        <span class="ticket-id">#<?= (int) $t['ticket_id'] ?></span>
                                        <span class="ticket-title"><?= htmlspecialchars($t['ariza_baslik'] ?: 'Arıza Kaydı') ?></span>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars(($t['personel_ad'] ?: $t['personel_kadi']) ?: 'Teknisyen') ?></td>
                                <td style="max-width: 280px; white-space: normal;">
                                    <div><?= htmlspecialchars(($t['part_request_details'] ?? '') ?: 'Ek Süre / Malzeme Talebi') ?></div>
                                    <?php if (!empty($t['admin_decision_note'])): ?>
                                        <div class="ticket-sub" style="margin-top:4px;">Not: <?= htmlspecialchars($t['admin_decision_note']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="category-chip"><?= htmlspecialchars($t['part_quantity'] ?: '1 Adet') ?></span>
                                    <?php if ((float) ($t['parca_maliyeti'] ?? 0) > 0): ?>
                                        <div class="ticket-sub" style="margin-top:4px; color:var(--emerald); font-weight:700;">₺<?= number_format((float) $t['parca_maliyeti'], 2, ',', '.') ?></div>
                                    <?php endif; ?>
                                    <?php if ((int) $t['extra_time_hours'] > 0): ?>
                                        <div class="ticket-sub" style="margin-top:4px;">+<?= (int) $t['extra_time_hours'] ?> Saat Ek Süre</div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= $rozet ?>"><?= htmlspecialchars($durum) ?></span></td>
                                <td style="text-align: right;">
                                    <div class="assign-form-row" style="justify-content: flex-end;">
                                        <?php if ($durum === 'Beklemede'): ?>
                                            <form action="malzeme_talepleri.php" method="POST" class="assign-form-row" data-spa-form>
                                                <input type="hidden" name="talep_karar" value="1">
                                                <input type="hidden" name="intervention_id" value="<?= (int) $t['intervention_id'] ?>">
                                                <input type="text" name="admin_decision_note" class="form-control" placeholder="Karar notu..." style="width: 130px;">
                                                <button type="submit" name="karar" value="Onaylandı" class="btn btn-emerald btn-sm">Onayla</button>
                                                <button type="submit" name="karar" value="Reddedildi" class="btn btn-danger btn-sm">Reddet</button>
                                            </form>
                                        <?php endif; ?>
                                        <a href="malzeme_talepleri.php?sil_talep=<?= (int) $t['intervention_id'] ?>" class="btn btn-secondary btn-sm" data-spa-link data-confirm="Bu malzeme talebini silmek istiyor musunuz?">Sil</a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">📦</div>
                    <strong>Henüz malzeme veya ek süre talebi bulunmuyor</strong>
                    <p>Yukarıdaki "Yeni Malzeme / Yedek Parça Talebi Oluştur" formundan hemen yeni talep ekleyebilirsiniz.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ALT BÖLÜM: AKTİF DUYURULAR -->
    <section class="surface-card">
        <div class="card-header card-header-bordered">
            <div>
                <h2>📣 Yayındaki Aktif Sistem Duyuruları</h2>
                <p>Kullanıcı ve personel panellerinde gösterilen bilgilendirmeler</p>
            </div>
        </div>

        <?php if (count($duyurular) > 0): ?>
            <div class="schedule-list">
                <?php foreach ($duyurular as $d):
                    $d_badge = 'badge-blue';
                    if ($d['tur'] === 'Bakım') $d_badge = 'badge-amber';
                    elseif ($d['tur'] === 'Acil') $d_badge = 'badge-rose';
                ?>
                    <div style="padding: 13px 0; border-bottom: 1px solid var(--border-subtle); display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; flex-wrap: wrap;">
                        <div style="min-width: 0; flex: 1;">
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                                <span class="badge <?= $d_badge ?>"><?= htmlspecialchars($d['tur']) ?></span>
                                <small class="ticket-sub">Hedef: <?= htmlspecialchars($d['hedef_rol']) ?></small>
                            </div>
                            <strong style="display:block; font-size:14px;"><?= htmlspecialchars($d['baslik']) ?></strong>
                            <p style="margin:4px 0 0; font-size:13px; color:var(--text-secondary);"><?= htmlspecialchars($d['icerik']) ?></p>
                        </div>
                        <a href="malzeme_talepleri.php?sil_duyuru=<?= (int) $d['duyuru_id'] ?>" class="btn btn-danger btn-sm" data-spa-link data-confirm="Bu duyuruyu kaldırmak istiyor musunuz?">Sil</a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state" style="padding: 20px 0;">
                <p style="margin: 0;">Henüz yayında olan bir duyuru bulunmuyor.</p>
            </div>
        <?php endif; ?>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Depo Stok, Malzeme ve Duyuru Yönetimi</span>
        <span>Onaylanan malzeme talepleri depo stoktan otomatik düşülür ve maliyete işlenir.</span>
    </footer>
</div>
