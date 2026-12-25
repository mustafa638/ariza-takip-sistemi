<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'kullanici') {
    if (!empty($_GET['qr_asset'])) {
        $_SESSION['qr_bekleyen_asset'] = (int) $_GET['qr_asset'];
    }
    if (!empty($_GET['qr_loc'])) {
        $_SESSION['qr_bekleyen_loc'] = (int) $_GET['qr_loc'];
    }
    header("Location: login.php?rol=kullanici");
    exit;
}

if (bakimModuAktifMi($db)) {
    $_SESSION = [];
    session_destroy();
    header("Location: login.php?rol=kullanici&bakim=1");
    exit;
}

$aktif_u = aktifKullaniciGetir($db);
$uid = (int) ($aktif_u['id'] ?? 0);
$kullanici_adi = $_SESSION['kullanici_adi'];
$gosterilen_ad = ($aktif_u['ad_soyad'] ?? '') ?: $kullanici_adi;
$avatar_url = kullaniciAvatarUrl($aktif_u, $gosterilen_ad);

function musteriTarihFormatla(): string {
    $aylar = [1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'];
    return date('j') . ' ' . $aylar[(int) date('n')] . ' ' . date('Y');
}

$islem_mesaji = '';
$islem_hatasi = '';

// KULLANICI POST İŞLEMLERİ (İptal Et, Randevu Ertele, Ek Not/Fotoğraf Ekle, Hizmet Puanla)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['musteri_aksiyon'])) {
    $aksiyon = $_POST['musteri_aksiyon'];
    $ticket_id = (int) ($_POST['ticket_id'] ?? 0);

    // Arızanın bu kullanıcıya ait olduğunu doğrula
    $ks = $db->prepare("SELECT * FROM arizalar WHERE id = :tid AND (customer_id = :uid OR requester = :kadi) LIMIT 1");
    $ks->execute([':tid' => $ticket_id, ':uid' => $uid, ':kadi' => $kullanici_adi]);
    $ariza_satir = $ks->fetch(PDO::FETCH_ASSOC);

    if (!$ariza_satir) {
        $islem_hatasi = "Bu arıza kaydı üzerinde işlem yetkiniz bulunmuyor.";
    } elseif ($aksiyon === 'ariza_iptal') {
        // Tablo 5: Henüz işleme alınmamış ('Beklemede' veya 'Atandı') kaydı iptal et
        $mevcut_durum = $ariza_satir['durum'] ?? 'Beklemede';
        if (in_array($mevcut_durum, ['Beklemede', 'Atandı'], true)) {
            $neden = trim($_POST['cancel_reason'] ?? '') ?: 'Kullanıcı talebiyle iptal edildi';
            $db->prepare("UPDATE arizalar SET durum = 'İptal Edildi', cancel_reason = :n WHERE id = :tid")
               ->execute([':n' => $neden, ':tid' => $ticket_id]);
            sistemLogla($db, 'Kullanıcı İşlemleri', 'Arıza İptal Edildi', "Arıza #{$ticket_id} iptal edildi. Neden: {$neden}");
            $islem_mesaji = "#{$ticket_id} numaralı arıza kaydınız iptal edildi.";
        } else {
            $islem_hatasi = "Teknik müdahalesi başlamış veya tamamlanmış kayıtlar iptal edilemez.";
        }
    } elseif ($aksiyon === 'randevu_ertele') {
        // Tablo 6: Randevu tarih ve saatini ertele / güncelle
        $yeni_tarih = !empty($_POST['available_date']) ? $_POST['available_date'] : null;
        $yeni_saat = trim($_POST['available_time_slot'] ?? '');
        if ($yeni_tarih) {
            $db->prepare("UPDATE arizalar SET available_date = :t, available_time_slot = :s WHERE id = :tid")
               ->execute([':t' => $yeni_tarih, ':s' => $yeni_saat, ':tid' => $ticket_id]);
            sistemLogla($db, 'Kullanıcı İşlemleri', 'Randevu Ertelendi', "Arıza #{$ticket_id} yeni randevu: {$yeni_tarih} {$yeni_saat}");
            $islem_mesaji = "#{$ticket_id} numaralı arıza kaydınızın randevu zamanı güncellendi.";
        } else {
            $islem_hatasi = "Lütfen geçerli bir randevu tarihi seçin.";
        }
    } elseif ($aksiyon === 'ek_not_foto_ekle') {
        // Tablo 8: Arıza kaydına ek açıklama notu ve kanıt fotoğrafı ekle
        $not = trim($_POST['note_text'] ?? '');
        $ek_foto = null;
        if (isset($_FILES['kanit_foto']) && $_FILES['kanit_foto']['error'] === 0) {
            $klasor = "uploads/";
            if (!is_dir($klasor)) mkdir($klasor, 0777, true);
            $uz = strtolower(pathinfo($_FILES['kanit_foto']['name'], PATHINFO_EXTENSION));
            if (in_array($uz, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ad = uniqid('musteri_ek_') . '.' . $uz;
                if (move_uploaded_file($_FILES['kanit_foto']['tmp_name'], $klasor . $ad)) {
                    $ek_foto = $klasor . $ad;
                }
            }
        }
        if ($not !== '' || $ek_foto) {
            $db->prepare("INSERT INTO fault_attachments (ticket_id, uploaded_by_user_id, yukleyen_adi, yukleyen_rol, note_text, photo_file_path, photo_type) VALUES (:tid, :uid, :ad, 'Kullanıcı', :not, :foto, 'Ariza_Oncesi')")
               ->execute([':tid' => $ticket_id, ':uid' => $uid, ':ad' => $gosterilen_ad, ':not' => $not, ':foto' => $ek_foto]);
            sistemLogla($db, 'Arıza Dosyası', 'Müşteri Notu / Fotoğraf Eklendi', "Arıza #{$ticket_id} kaydına ek bilgi eklendi.");
            $islem_mesaji = "Ek açıklama notu / fotoğraf kaydınıza eklendi.";
        }
    } elseif ($aksiyon === 'hizmet_puanla') {
        // Tablo 19: Çözülen arızayı 1-5 yıldız puanla ve yorumla
        $puan = max(1, min(5, (int) ($_POST['user_rating'] ?? 5)));
        $yorum = trim($_POST['user_feedback'] ?? '');
        $db->prepare("
            INSERT INTO service_forms (ticket_id, customer_id, staff_id, user_rating, user_feedback, form_status)
            VALUES (:tid, :cid, :sid, :r, :f, 'Müşteri Onayladı')
            ON DUPLICATE KEY UPDATE user_rating = :r, user_feedback = :f, form_status = 'Müşteri Onayladı'
        ")->execute([
            ':tid' => $ticket_id,
            ':cid' => $uid,
            ':sid' => $ariza_satir['assigned_staff_id'] ?: null,
            ':r'   => $puan,
            ':f'   => $yorum
        ]);
        sistemLogla($db, 'Hizmet Değerlendirme', 'Arıza Puanlandı', "Arıza #{$ticket_id} için {$puan}/5 yıldız verildi.");
        $islem_mesaji = "Değerlendirmeniz kaydedildi! Teknik Servis Formunu PDF olarak indirebilirsiniz.";
    }
}

// Tablo 9: Hatalı eklenen notu / fotoğrafı çıkar
if (isset($_GET['sil_ek'])) {
    $att_id = (int) $_GET['sil_ek'];
    $db->prepare("DELETE FROM fault_attachments WHERE attachment_id = :id AND uploaded_by_user_id = :uid")
       ->execute([':id' => $att_id, ':uid' => $uid]);
    sistemLogla($db, 'Arıza Dosyası', 'Müşteri Notu / Fotoğraf Çıkarıldı', "Ek #{$att_id} kullanıcı tarafından silindi.");
    $islem_mesaji = "Seçilen not / fotoğraf arıza kaydından kaldırıldı.";
}

function musteriGenelBakisOlustur(PDO $db, int $uid, string $kadi, string $gosterilen_ad): string {
    $sorgu = $db->prepare("
        SELECT a.*, p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi, ts.expertise_area,
               c.cihaz_kodu, c.cihaz_adi
        FROM arizalar a
        LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
        LEFT JOIN technical_staff ts ON ts.user_id = a.assigned_staff_id
        LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
        WHERE a.customer_id = :uid OR a.requester = :kadi
        ORDER BY a.id DESC
    ");
    $sorgu->execute([':uid' => $uid, ':kadi' => $kadi]);
    $kayitlar = $sorgu->fetchAll(PDO::FETCH_ASSOC);

    $toplam = count($kayitlar);
    $bekleyen = 0;
    $islemde = 0;
    $cozulen = 0;

    foreach ($kayitlar as $k) {
        $d = $k['durum'] ?? 'Beklemede';
        if ($d === 'Çözüldü') $cozulen++;
        elseif (in_array($d, ['İşlemde', 'Parça Bekleniyor'], true)) $islemde++;
        elseif ($d !== 'İptal Edildi') $bekleyen++;
    }

    $aktif_hepsi = $bekleyen + $islemde;
    $duyurular = $db->query("SELECT * FROM duyurular WHERE aktif = 1 AND hedef_rol IN ('Tümü', 'Kullanici') ORDER BY duyuru_id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);

    $mevcut_m_u = aktifKullaniciGetir($db);

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="dashboard" data-count-total="<?= $toplam ?>" data-count-pending="<?= $aktif_hepsi ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> MÜŞTERİ HİZMET MERKEZİ · <?= htmlspecialchars(mb_strtoupper(musteriTarihFormatla(), 'UTF-8')) ?></p>
                <h1>Merhaba, <?= htmlspecialchars($gosterilen_ad) ?></h1>
                <p>Arıza bildirimlerinizi oluşturun, atanan teknik personeli görün, birebir mesajlaşın ve PDF servis fişlerinizi indirin.</p>
            </div>
            <div class="page-header-actions">
                <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-soft">📱 QR ile Hızlı Bildir</a>
                <a href="kullanici_paneli.php?sayfa=yeni_ariza" data-page="yeni_ariza" class="btn btn-primary">
                    <svg viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Yeni Arıza Kaydı Oluştur
                </a>
            </div>
        </div>

        <?php if (hesapIletisimEksikMi($mevcut_m_u)): ?>
            <div class="alert error" style="justify-content: space-between; flex-wrap: wrap;">
                <span>⚠️ Hesabınızda zorunlu e-posta adresi veya telefon numarası eksik. Lütfen profil bilgilerinizi tamamlayın.</span>
                <a href="profil.php" data-page="profil" class="btn btn-secondary btn-sm">Profilimi Güncelle →</a>
            </div>
        <?php endif; ?>

        <?php foreach ($duyurular as $dy): ?>
            <div class="alert <?= $dy['tur'] === 'Acil' ? 'error' : 'success' ?>" style="margin-bottom: 14px;">
                <span>📢 <strong><?= htmlspecialchars($dy['baslik']) ?>:</strong> <?= htmlspecialchars($dy['icerik']) ?></span>
            </div>
        <?php endforeach; ?>

        <section class="stats-grid">
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Toplam Bildirimim</span><span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></span></div>
                <div class="stat-value"><?= $toplam ?></div>
                <div class="stat-foot"><span>Oluşturduğunuz tüm kayıtlar</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Bekleyen / Atanan</span><span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span></div>
                <div class="stat-value"><?= $bekleyen ?></div>
                <div class="stat-foot"><span class="badge badge-amber">Sırada</span><span>müdahale aşamasında</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Onarımda Olanlar</span><span class="stat-icon icon-violet"><svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/></svg></span></div>
                <div class="stat-value"><?= $islemde ?></div>
                <div class="stat-foot"><span class="badge badge-violet">İşlemde</span><span>teknisyen çalışıyor</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Çözülen Arızalarım</span><span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span></div>
                <div class="stat-value"><?= $cozulen ?></div>
                <div class="stat-foot"><span class="badge badge-emerald">Tamamlandı</span><span>PDF servise hazır</span></div>
            </article>
        </section>

        <section class="surface-card table-card">
            <div class="table-card-head">
                <div class="card-title-group">
                    <h2>Son Arıza Bildirimlerim</h2>
                    <span class="count-pill"><?= min(8, $toplam) ?> kayıt</span>
                </div>
                <a href="kullanici_paneli.php?sayfa=kayitlarim" data-page="kayitlarim" class="btn btn-soft btn-sm">Tümünü Yönet / İptal / Ertele →</a>
            </div>

            <div class="table-responsive">
                <?php if ($toplam > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>KAYIT & BAŞLIK</th>
                                <th>KATEGORİ & KONUM</th>
                                <th>ATANAN TEKNİK PERSONEL</th>
                                <th>TAHMİNİ ÇÖZÜM / RANDEVU</th>
                                <th>DURUM</th>
                                <th style="text-align: right;">İŞLEM</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($kayitlar, 0, 8) as $ar):
                                $dur = $ar['durum'] ?? 'Beklemede';
                                $b_cls = 'badge-amber';
                                if ($dur === 'Çözüldü') $b_cls = 'badge-emerald';
                                elseif ($dur === 'Atandı') $b_cls = 'badge-blue';
                                elseif ($dur === 'İşlemde') $b_cls = 'badge-violet';
                                elseif ($dur === 'İptal Edildi' || $dur === 'Parça Bekleniyor') $b_cls = 'badge-rose';

                                $pers = ($ar['personel_ad'] ?: $ar['personel_kadi']) ?: 'Atama Bekleniyor';
                            ?>
                                <tr>
                                    <td>
                                        <div class="ticket-cell-main">
                                            <span class="ticket-id">#<?= (int) $ar['id'] ?></span>
                                            <span class="ticket-title"><?= htmlspecialchars($ar['title'] ?? 'Arıza') ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="category-chip"><?= htmlspecialchars($ar['category'] ?? '-') ?></span>
                                        <div class="ticket-sub" style="margin-top:4px;">📍 <?= htmlspecialchars(($ar['location'] ?? '') ?: '-') ?></div>
                                        <?php if (!empty($ar['cihaz_kodu'])): ?>
                                            <div class="ticket-sub" style="margin-top:2px;">🖥️ <?= htmlspecialchars($ar['cihaz_kodu'] . ' · ' . $ar['cihaz_adi']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?= htmlspecialchars($pers) ?></strong>
                                        <?php if (!empty($ar['expertise_area'])): ?>
                                            <div class="ticket-sub"><?= htmlspecialchars($ar['expertise_area']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="ticket-sub">
                                        <?php $sla_m = slaEtiketiGetir($ar['due_date'] ?? null, $dur); ?>
                                        <div><span class="badge <?= $sla_m['sinif'] ?>"><?= htmlspecialchars($sla_m['etiket']) ?></span></div>
                                        <?php if (!empty($ar['available_date'])): ?>
                                            <div style="margin-top:4px;">🗓️ <?= date('d.m.Y', strtotime($ar['available_date'])) ?> <?= htmlspecialchars($ar['available_time_slot'] ?? '') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $b_cls ?>"><?= htmlspecialchars($dur) ?></span></td>
                                    <td style="text-align: right;">
                                        <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                            <?php if (!empty($ar['assigned_staff_id']) && $dur !== 'İptal Edildi'): ?>
                                                <a href="mesajlasma.php?ticket_id=<?= (int) $ar['id'] ?>" data-page="mesajlasma" class="btn btn-secondary btn-sm">💬</a>
                                            <?php endif; ?>
                                            <a href="servis_formu.php?id=<?= (int) $ar['id'] ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📄 PDF</a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📋</div>
                        <strong>Henüz oluşturduğunuz bir arıza kaydı yok</strong>
                        <p>Yeni Arıza Bildir sekmesinden fotoğraflı ve randevulu talep açabilirsiniz.</p>
                        <a href="kullanici_paneli.php?sayfa=yeni_ariza" data-page="yeni_ariza" class="btn btn-primary btn-sm">İlk Arıza Kaydını Oluştur</a>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <footer class="workspace-footer">
            <span>© <?= date('Y') ?> ServisMasası — Müşteri Hizmet Portalı</span>
            <span>7/24 online arıza bildirimi ve canlı takip.</span>
        </footer>
    </div>
    <?php
    return ob_get_clean();
}

function musteriYeniArizaFormuOlustur(PDO $db, array $aktif_u, string $kadi): string {
    varsayilanLokasyonlariHazirla($db);
    varsayilanCihazlariHazirla($db);
    $kategoriler = $db->query("SELECT * FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC")->fetchAll(PDO::FETCH_ASSOC);
    $lokasyonlar = $db->query("SELECT * FROM locations_units WHERE status = 'Aktif' ORDER BY location_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $cihazlar = $db->query("
        SELECT c.*, l.region_or_building
        FROM cihazlar c
        LEFT JOIN locations_units l ON l.location_id = c.location_id
        WHERE c.durum != 'Kullanım Dışı'
        ORDER BY c.cihaz_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $qr_asset_id = (int) ($_GET['qr_asset'] ?? ($_SESSION['qr_bekleyen_asset'] ?? 0));
    if (isset($_SESSION['qr_bekleyen_asset'])) {
        unset($_SESSION['qr_bekleyen_asset']);
    }
    $qr_cihaz_bilgi = null;
    if ($qr_asset_id > 0) {
        foreach ($cihazlar as $ch) {
            if ((int) $ch['cihaz_id'] === $qr_asset_id) {
                $qr_cihaz_bilgi = $ch;
                break;
            }
        }
    }

    $qr_loc_id = (int) ($_GET['qr_loc'] ?? ($_SESSION['qr_bekleyen_loc'] ?? 0));
    if (isset($_SESSION['qr_bekleyen_loc'])) {
        unset($_SESSION['qr_bekleyen_loc']);
    }
    if ($qr_cihaz_bilgi && $qr_loc_id <= 0 && !empty($qr_cihaz_bilgi['location_id'])) {
        $qr_loc_id = (int) $qr_cihaz_bilgi['location_id'];
    }

    $qr_lokasyon_bilgi = null;
    if ($qr_loc_id > 0) {
        foreach ($lokasyonlar as $lk) {
            if ((int) $lk['location_id'] === $qr_loc_id) {
                $qr_lokasyon_bilgi = $lk;
                break;
            }
        }
    }

    $secili_kategori = $qr_cihaz_bilgi['kategori'] ?? '';
    $varsayilan_detay_konum = $qr_cihaz_bilgi && !empty($qr_cihaz_bilgi['detay_konum'])
        ? $qr_cihaz_bilgi['detay_konum']
        : ($qr_lokasyon_bilgi
            ? ($qr_lokasyon_bilgi['floor_and_section'] ?: ($aktif_u['adres_birim'] ?? ''))
            : ($aktif_u['adres_birim'] ?? ''));

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="yeni_ariza">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> YENİ SERVİS TALEBİ (FOTOĞRAFLI & RANDEVULU)</p>
                <h1>Yeni Arıza Bildirimi Oluştur</h1>
                <p>Arıza kategorisini, varsa ilgili cihazı, hizmet bölgesini ve müsait olduğunuz randevu saatini ekleyin.</p>
            </div>
            <div class="page-header-actions">
                <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-soft">📷 QR Kod Okut / Hızlı Konum Seç</a>
            </div>
        </div>

        <?php if ($qr_cihaz_bilgi): ?>
            <div class="alert success">
                🖥️ Cihaz QR Kod Okutuldu: <strong><?= htmlspecialchars($qr_cihaz_bilgi['cihaz_kodu'] . ' — ' . $qr_cihaz_bilgi['cihaz_adi']) ?></strong> cihazı, kategorisi ve konumu otomatik olarak dolduruldu.
            </div>
        <?php elseif ($qr_lokasyon_bilgi): ?>
            <div class="alert success">
                📱 QR Kod Okutuldu: <strong><?= htmlspecialchars($qr_lokasyon_bilgi['region_or_building']) ?></strong> lokasyonu otomatik olarak seçildi.
            </div>
        <?php endif; ?>

        <div class="support-grid">
            <section class="surface-card" style="margin-bottom: 0;">
                <form action="api/kaydet.php" method="POST" enctype="multipart/form-data" data-customer-ticket-form>
                    <input type="hidden" name="requester" value="<?= htmlspecialchars($kadi) ?>">

                    <div class="form-group">
                        <label class="form-label">İlgili Cihaz Seçimi (İsteğe Bağlı)</label>
                        <select class="form-control" name="asset_id" data-asset-picker>
                            <option value="">— Genel Tesisat / Bina Arızası (Cihaz Seçilmedi) —</option>
                            <?php foreach ($cihazlar as $ch):
                                $ch_id = (int) $ch['cihaz_id'];
                                $ch_etiket = $ch['cihaz_kodu'] . ' — ' . $ch['cihaz_adi'] . (!empty($ch['marka_model']) ? ' (' . $ch['marka_model'] . ')' : '') . (!empty($ch['region_or_building']) ? ' · ' . $ch['region_or_building'] : '');
                            ?>
                                <option
                                    value="<?= $ch_id ?>"
                                    data-category="<?= htmlspecialchars($ch['kategori'] ?? '') ?>"
                                    data-loc-id="<?= (int) ($ch['location_id'] ?? 0) ?>"
                                    data-detay-konum="<?= htmlspecialchars($ch['detay_konum'] ?? '') ?>"
                                    <?= ($qr_asset_id === $ch_id) ? 'selected' : '' ?>
                                >
                                    <?= htmlspecialchars($ch_etiket) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Arıza Başlığı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="title" required maxlength="120" placeholder="Örn: Toplantı odası kliması su akıtıyor / Elektrik prizi arızalı">
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Arıza Kategorisi <span class="req">*</span></label>
                            <select class="form-control" name="category" required>
                                <option value="">Kategori seçin...</option>
                                <?php foreach ($kategoriler as $kat): ?>
                                    <option value="<?= htmlspecialchars($kat['kategori_adi']) ?>" <?= ($secili_kategori === $kat['kategori_adi']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($kat['kategori_adi']) ?> (Hedef SLA: <?= (int) $kat['sla_saat'] ?> Saat)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Aciliyet Düzeyi <span class="req">*</span></label>
                            <select class="form-control" name="priority" required>
                                <option value="Normal">Normal</option>
                                <option value="Düşük">Düşük</option>
                                <option value="Yüksek">Yüksek</option>
                                <option value="Acil">Acil</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Hizmet Bölgesi / Bina Seçimi</label>
                            <select class="form-control" name="location_id">
                                <option value="">Bina / Birim seçin...</option>
                                <?php foreach ($lokasyonlar as $lok): ?>
                                    <option value="<?= (int) $lok['location_id'] ?>" <?= ($qr_loc_id === (int) $lok['location_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($lok['region_or_building'] . (!empty($lok['floor_and_section']) ? ' — ' . $lok['floor_and_section'] : '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Kat / Kapı / Detay Konum</label>
                            <input type="text" class="form-control" name="location" value="<?= htmlspecialchars($varsayilan_detay_konum) ?>" placeholder="Örn: Kat 2, Oda 208">
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Uygun Randevu Tarihi</label>
                            <input type="date" class="form-control" name="available_date" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>">
                        </div>

                        <div class="form-group">
                            <label class="form-label">Müsaitlik Saat Aralığı</label>
                            <select class="form-control" name="available_time_slot">
                                <option value="09:00 - 11:00">09:00 - 11:00 (Sabah)</option>
                                <option value="11:00 - 13:00">11:00 - 13:00 (Öğle Öncesi)</option>
                                <option value="13:30 - 15:30">13:30 - 15:30 (Öğleden Sonra)</option>
                                <option value="15:30 - 17:30">15:30 - 17:30 (Akşamüstü)</option>
                                <option value="Tüm Gün Müsait">Tüm Gün Müsait</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Detaylı Arıza Açıklaması <span class="req">*</span></label>
                        <textarea class="form-control" name="description" rows="4" required placeholder="Yaşadığınız sorunu, varsa hata kodunu veya belirtileri detaylıca yazın..."></textarea>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Arıza Fotoğrafı Yükle (JPG / PNG — Canlı Önizlemeli)</label>
                        <input type="file" class="form-control" name="ariza_foto" accept="image/png, image/jpeg, image/jpg, image/webp" data-fault-photo-input style="padding: 9px;">
                        <div id="ariza-foto-onizleme-kutu" hidden style="margin-top: 12px; padding: 10px; border: 1px dashed var(--border-strong); border-radius: 12px; display: inline-block;">
                            <img id="ariza-foto-onizleme" src="" alt="Önizleme" style="max-height: 150px; border-radius: 8px; display: block;">
                        </div>
                    </div>

                    <div class="form-actions-end">
                        <button type="submit" class="btn btn-primary">
                            Arıza Bildirimini Gönder →
                        </button>
                    </div>
                </form>
            </section>

            <aside class="info-stack">
                <div class="info-tile">
                    <strong>📷 Fotoğraflı Bildirim Avantajı</strong>
                    <p>Arızalı cihazın veya tesisatın fotoğrafını yüklemeniz, teknisyenin doğru yedek parçayla gelmesini sağlayarak çözüm süresini hızlandırır.</p>
                </div>
                <div class="info-tile">
                    <strong>🗓️ Esnek Randevu ve Erteleme</strong>
                    <p>Oluşturduğunuz talepler işleme alınmadan önce istediğiniz zaman randevu saatini erteleyebilir veya kaydı iptal edebilirsiniz.</p>
                </div>
                <div class="info-tile">
                    <strong>💬 Doğrudan Teknisyen İletişimi</strong>
                    <p>Kaydınıza teknik personel atandığı anda <b>1'e 1 Mesajlaşma</b> ekranından teknisyenle birebir konuşabilirsiniz.</p>
                </div>
            </aside>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

function musteriKayitYonetimiOlustur(PDO $db, int $uid, string $kadi, string $mesaj, string $hata): string {
    $sorgu = $db->prepare("
        SELECT a.*, p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi, ts.expertise_area,
               sf.user_rating, sf.user_feedback, sf.staff_approved, sf.customer_signature, sf.staff_signature,
               c.cihaz_kodu, c.cihaz_adi, c.marka_model
        FROM arizalar a
        LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
        LEFT JOIN technical_staff ts ON ts.user_id = a.assigned_staff_id
        LEFT JOIN service_forms sf ON sf.ticket_id = a.id
        LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
        WHERE a.customer_id = :uid OR a.requester = :kadi
        ORDER BY a.id DESC
    ");
    $sorgu->execute([':uid' => $uid, ':kadi' => $kadi]);
    $kayitlar = $sorgu->fetchAll(PDO::FETCH_ASSOC);

    $aktif_say = 0;
    foreach ($kayitlar as $k) {
        if (!in_array($k['durum'] ?? '', ['Çözüldü', 'İptal Edildi'], true)) $aktif_say++;
    }

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="kayitlarim" data-count-total="<?= count($kayitlar) ?>" data-count-pending="<?= $aktif_say ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> TALEP TAKİBİ · RANDEVU · DEĞERLENDİRME</p>
                <h1>Arıza Kayıtlarım ve İşlemler</h1>
                <p>Aktif kayıtlarınızın randevusunu erteleyin, ek not/fotoğraf ekleyin, çözülen işleri puanlayın ve PDF servis formu alın.</p>
            </div>
            <div class="page-header-actions">
                <a href="kullanici_paneli.php?sayfa=yeni_ariza" data-page="yeni_ariza" class="btn btn-primary">＋ Yeni Arıza Bildir</a>
            </div>
        </div>

        <?php if ($mesaj !== ''): ?><div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div><?php endif; ?>
        <?php if ($hata !== ''): ?><div class="alert error">! <?= htmlspecialchars($hata) ?></div><?php endif; ?>

        <?php if (count($kayitlar) > 0): ?>
            <?php foreach ($kayitlar as $ar):
                $tid = (int) $ar['id'];
                $durum = $ar['durum'] ?? 'Beklemede';
                $rozet = 'badge-amber';
                if ($durum === 'Çözüldü') $rozet = 'badge-emerald';
                elseif ($durum === 'Atandı') $rozet = 'badge-blue';
                elseif ($durum === 'İşlemde') $rozet = 'badge-violet';
                elseif ($durum === 'İptal Edildi' || $durum === 'Parça Bekleniyor') $rozet = 'badge-rose';

                $pers_ad = ($ar['personel_ad'] ?: $ar['personel_kadi']) ?: 'Henüz Atanmadı';

                $ek_s = $db->prepare("SELECT * FROM fault_attachments WHERE ticket_id = :tid ORDER BY attachment_id DESC");
                $ek_s->execute([':tid' => $tid]);
                $ekler = $ek_s->fetchAll(PDO::FETCH_ASSOC);

                $mi_s = $db->prepare("SELECT action_taken_report, part_request_details, part_request_status, completed_at FROM technical_interventions WHERE ticket_id = :tid ORDER BY intervention_id DESC LIMIT 1");
                $mi_s->execute([':tid' => $tid]);
                $son_mudahale = $mi_s->fetch(PDO::FETCH_ASSOC) ?: null;
            ?>
                <section class="surface-card">
                    <div class="card-header card-header-bordered">
                        <div>
                            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:4px;">
                                <span class="ticket-id">#<?= $tid ?> · <?= htmlspecialchars($ar['category'] ?? '-') ?></span>
                                <span class="badge <?= $rozet ?>"><?= htmlspecialchars($durum) ?></span>
                                <span class="category-chip">Aciliyet: <?= htmlspecialchars($ar['priority'] ?? 'Normal') ?></span>
                                <?php $sla_k = slaEtiketiGetir($ar['due_date'] ?? null, $durum); ?>
                                <span class="badge <?= $sla_k['sinif'] ?>"><?= htmlspecialchars($sla_k['etiket']) ?></span>
                            </div>
                            <h2><?= htmlspecialchars($ar['title'] ?? 'Arıza Kaydı') ?></h2>
                            <p>
                                🛠️ Atanan Personel: <strong><?= htmlspecialchars($pers_ad) ?></strong>
                                <?= !empty($ar['expertise_area']) ? ' (' . htmlspecialchars($ar['expertise_area']) . ')' : '' ?>
                                · 📍 Konum: <strong><?= htmlspecialchars(($ar['location'] ?? '') ?: '-') ?></strong>
                                <?php if (!empty($ar['cihaz_kodu'])): ?>
                                    · 🖥️ Cihaz: <strong><?= htmlspecialchars($ar['cihaz_kodu'] . ' — ' . $ar['cihaz_adi']) ?></strong>
                                <?php endif; ?>
                                <?php if (!empty($ar['due_date'])): ?>
                                    · ⏱️ Tahmini Çözüm: <strong><?= date('d.m.Y H:i', strtotime($ar['due_date'])) ?></strong>
                                <?php endif; ?>
                            </p>
                        </div>

                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <?php if (!empty($ar['assigned_staff_id']) && $durum !== 'İptal Edildi'): ?>
                                <a href="mesajlasma.php?ticket_id=<?= $tid ?>" data-page="mesajlasma" class="btn btn-secondary btn-sm">💬 Teknisyenle Konuş</a>
                            <?php endif; ?>
                            <a href="servis_formu.php?id=<?= $tid ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📄 Servis Formu (PDF)</a>
                        </div>
                    </div>

                    <!-- MADDE 5: GÖRSEL ARIZA YAŞAM DÖNGÜSÜ (TIMELINE) -->
                    <?= arizaYasamDongusuOlustur($ar, $son_mudahale, $ar) ?>

                    <div class="detail-desc-box">
                        <?= nl2br(htmlspecialchars(($ar['description'] ?? '') ?: 'Açıklama yok.')) ?>
                        <?php if (!empty($ar['photo_path'])): ?>
                            <div style="margin-top:6px;">
                                <a href="<?= htmlspecialchars($ar['photo_path']) ?>" target="_blank" data-no-spa="true" style="color:#60a5fa; font-weight:600; text-decoration:none;">📷 Yüklenen Arıza Fotoğrafı ↗</a>
                            </div>
                        <?php endif; ?>
                        <?php if ($durum === 'İptal Edildi' && !empty($ar['cancel_reason'])): ?>
                            <div style="margin-top:6px; color:var(--rose);"><strong>İptal Nedeni:</strong> <?= htmlspecialchars($ar['cancel_reason']) ?></div>
                        <?php endif; ?>
                    </div>

                    <?php if ($durum === 'Çözüldü'): ?>
                        <!-- Çözülen Arızayı Puanlama Kartı (Tablo 19) -->
                        <form action="kullanici_paneli.php?sayfa=kayitlarim" method="POST" data-spa-form style="background:var(--bg-surface-2); padding:16px 18px; border-radius:14px; border:1px solid var(--emerald-border);">
                            <input type="hidden" name="musteri_aksiyon" value="hizmet_puanla">
                            <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                            <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                                <strong style="font-size:14px;">⭐ Hizmeti Değerlendirin:</strong>
                                <select class="form-control" name="user_rating" style="width:165px;">
                                    <?php for ($s = 5; $s >= 1; $s--): ?>
                                        <option value="<?= $s ?>" <?= ((int) ($ar['user_rating'] ?? 5) === $s) ? 'selected' : '' ?>><?= $s ?> Yıldız (<?= str_repeat('★', $s) ?>)</option>
                                    <?php endfor; ?>
                                </select>
                                <input type="text" class="form-control" name="user_feedback" value="<?= htmlspecialchars($ar['user_feedback'] ?? '') ?>" placeholder="Onarım hakkındaki görüşünüzü yazın..." style="flex:1; min-width:200px;">
                                <button type="submit" class="btn btn-emerald btn-sm">Değerlendirmeyi Kaydet</button>
                            </div>
                        </form>
                    <?php elseif ($durum !== 'İptal Edildi'): ?>
                        <div class="equal-grid-2" style="margin-bottom: 0;">
                            <!-- Randevu Saatini Ertele & İptal Et (Tablo 5 & Tablo 6) -->
                            <div class="sub-surface-box" style="gap:12px;">
                                <form action="kullanici_paneli.php?sayfa=kayitlarim" method="POST" data-spa-form>
                                    <input type="hidden" name="musteri_aksiyon" value="randevu_ertele">
                                    <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                                    <h3 style="margin:0 0 10px; font-size:14px;">🗓️ Randevu Tarih / Saatini Ertele</h3>
                                    <div class="inline-action-row">
                                        <input type="date" class="form-control" name="available_date" min="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($ar['available_date'] ?? date('Y-m-d')) ?>">
                                        <select class="form-control" name="available_time_slot">
                                            <?php foreach (['09:00 - 11:00', '11:00 - 13:00', '13:30 - 15:30', '15:30 - 17:30', 'Tüm Gün Müsait'] as $sl): ?>
                                                <option value="<?= $sl ?>" <?= ($ar['available_time_slot'] ?? '') === $sl ? 'selected' : '' ?>><?= $sl ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-primary btn-sm">Güncelle</button>
                                    </div>
                                </form>

                                <?php if (in_array($durum, ['Beklemede', 'Atandı'], true)): ?>
                                    <form action="kullanici_paneli.php?sayfa=kayitlarim" method="POST" data-spa-form class="inline-action-row" style="padding-top:10px; border-top:1px solid var(--border-subtle);">
                                        <input type="hidden" name="musteri_aksiyon" value="ariza_iptal">
                                        <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                                        <input type="text" class="form-control" name="cancel_reason" placeholder="İptal nedeni (Örn: Sorun kendiliğinden düzeldi)" required>
                                        <button type="submit" class="btn btn-danger btn-sm" data-confirm="#<?= $tid ?> numaralı arıza kaydını iptal etmek istediğinize emin misiniz?">Kaydı İptal Et</button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <!-- Ek Not ve Kanıt Fotoğrafı Ekle / Çıkar (Tablo 8 & Tablo 9) -->
                            <div class="sub-surface-box">
                                <form action="kullanici_paneli.php?sayfa=kayitlarim" method="POST" enctype="multipart/form-data" data-spa-form>
                                    <input type="hidden" name="musteri_aksiyon" value="ek_not_foto_ekle">
                                    <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                                    <h3 style="margin:0 0 10px; font-size:14px;">📎 Ek Açıklama Notu / Fotoğraf Ekle</h3>
                                    <div class="inline-action-row">
                                        <input type="text" class="form-control" name="note_text" placeholder="Ek bilgi yazın...">
                                        <input type="file" class="form-control" name="kanit_foto" accept="image/*" style="max-width:205px;">
                                        <button type="submit" class="btn btn-secondary btn-sm">Kayda Ekle</button>
                                    </div>
                                </form>

                                <?php if (count($ekler) > 0): ?>
                                    <div style="margin-top:10px; display:flex; flex-direction:column; gap:6px;">
                                        <?php foreach ($ekler as $ek): ?>
                                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:12.5px; padding-top:6px; border-top:1px solid var(--border-subtle);">
                                                <span>
                                                    <b><?= htmlspecialchars($ek['yukleyen_adi'] ?: 'Not') ?>:</b>
                                                    <?= htmlspecialchars($ek['note_text'] ?: 'Fotoğraf') ?>
                                                    <?php if (!empty($ek['photo_file_path'])): ?>
                                                        · <a href="<?= htmlspecialchars($ek['photo_file_path']) ?>" target="_blank" data-no-spa="true" style="color:#60a5fa;">Görsel ↗</a>
                                                    <?php endif; ?>
                                                </span>
                                                <?php if ((int) $ek['uploaded_by_user_id'] === $uid): ?>
                                                    <a href="kullanici_paneli.php?sayfa=kayitlarim&sil_ek=<?= (int) $ek['attachment_id'] ?>&partial=1" data-spa-link data-confirm="Bu notu/fotoğrafı kaldırmak istiyor musunuz?" style="color:var(--rose); text-decoration:none; font-weight:700;">Çıkar</a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        <?php else: ?>
            <section class="surface-card">
                <div class="empty-state">
                    <div class="empty-state-icon">📋</div>
                    <strong>Henüz arıza kaydınız bulunmuyor</strong>
                    <p>Yeni bir arıza kaydı oluşturarak süreci buradan yönetebilirsiniz.</p>
                </div>
            </section>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function musteriHariciGetir(string $dosya, PDO $db): string {
    if (!defined('SERVIS_PANEL_ICINDE')) define('SERVIS_PANEL_ICINDE', true);
    ob_start();
    include __DIR__ . '/' . $dosya;
    return ob_get_clean();
}

$sayfa_haritasi = [
    'dashboard'     => ['baslik' => dilCevir('Genel Durum'),                'url' => 'kullanici_paneli.php?sayfa=dashboard&partial=1',  'dosya' => null],
    'yeni_ariza'    => ['baslik' => dilCevir('Yeni Arıza Bildir'),          'url' => 'kullanici_paneli.php?sayfa=yeni_ariza&partial=1', 'dosya' => null],
    'qr_merkezi'    => ['baslik' => dilCevir('QR ile Hızlı Bildir'),        'url' => 'qr_merkezi.php?partial=1',                        'dosya' => 'qr_merkezi.php'],
    'kayitlarim'    => ['baslik' => dilCevir('Arıza Kayıtlarım'),           'url' => 'kullanici_paneli.php?sayfa=kayitlarim&partial=1', 'dosya' => null],
    'mesajlasma'    => ['baslik' => dilCevir('1\'e 1 Mesajlaşma'),          'url' => 'kullanici_paneli.php?sayfa=mesajlasma&partial=1', 'dosya' => 'mesajlasma.php'],
    'profil'        => ['baslik' => dilCevir('Profil & Adres Bilgilerim'),  'url' => 'profil.php?partial=1',                            'dosya' => 'profil.php'],
    'bildirimler'   => ['baslik' => dilCevir('Bildirim Tercihleri'),        'url' => 'bildirimler.php?partial=1',                       'dosya' => 'bildirimler.php'],
    'destek'        => ['baslik' => dilCevir('Destek Ekibine Ulaş'),        'url' => 'destek.php?partial=1',                            'dosya' => 'destek.php'],
];

$aktif_sayfa = isset($_GET['sayfa'], $sayfa_haritasi[$_GET['sayfa']]) ? $_GET['sayfa'] : 'dashboard';
$aktif_bilgi = $sayfa_haritasi[$aktif_sayfa];

$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1');
if ($is_partial) {
    if ($aktif_sayfa === 'yeni_ariza') {
        echo musteriYeniArizaFormuOlustur($db, $aktif_u ?: [], $kullanici_adi);
    } elseif ($aktif_sayfa === 'kayitlarim') {
        echo musteriKayitYonetimiOlustur($db, $uid, $kullanici_adi, $islem_mesaji, $islem_hatasi);
    } elseif ($aktif_bilgi['dosya']) {
        echo musteriHariciGetir($aktif_bilgi['dosya'], $db);
    } else {
        echo musteriGenelBakisOlustur($db, $uid, $kullanici_adi, $gosterilen_ad);
    }
    exit;
}

$s_top = $db->prepare("SELECT COUNT(*) FROM arizalar WHERE customer_id = :uid OR requester = :kadi");
$s_top->execute([':uid' => $uid, ':kadi' => $kullanici_adi]);
$nav_toplam = (int) $s_top->fetchColumn();

$s_akt = $db->prepare("SELECT COUNT(*) FROM arizalar WHERE (customer_id = :uid OR requester = :kadi) AND durum NOT IN ('Çözüldü', 'İptal Edildi')");
$s_akt->execute([':uid' => $uid, ':kadi' => $kullanici_adi]);
$nav_aktif = (int) $s_akt->fetchColumn();

if ($aktif_sayfa === 'yeni_ariza') {
    $ilk_html = musteriYeniArizaFormuOlustur($db, $aktif_u ?: [], $kullanici_adi);
} elseif ($aktif_sayfa === 'kayitlarim') {
    $ilk_html = musteriKayitYonetimiOlustur($db, $uid, $kullanici_adi, $islem_mesaji, $islem_hatasi);
} elseif ($aktif_bilgi['dosya']) {
    $ilk_html = musteriHariciGetir($aktif_bilgi['dosya'], $db);
} else {
    $ilk_html = musteriGenelBakisOlustur($db, $uid, $kullanici_adi, $gosterilen_ad);
}
?>
<!doctype html>
<html lang="tr" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#091020">
  <link rel="manifest" href="manifest.json">
  <link rel="icon" type="image/svg+xml" href="assets/img/pwa-icon.svg">
  <title><?= htmlspecialchars($aktif_bilgi['baslik']) ?> — Kullanıcı Paneli</title>
  <script>
    (function() {
      var t = localStorage.getItem('temaPref');
      if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t);
    })();
  </script>
  <link rel="stylesheet" href="assets/css/panel.css?v=<?= filemtime(__DIR__ . '/assets/css/panel.css') ?>">
  <script>
    window.SERVIS_CONFIG = {
      dil: <?= json_encode(aktifDil()) ?>,
      panelDosyasi: 'kullanici_paneli.php',
      aktifSayfa: <?= json_encode($aktif_sayfa) ?>,
      sayfaHaritasi: <?= json_encode($sayfa_haritasi, JSON_UNESCAPED_UNICODE) ?>
    };
  </script>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>" defer></script>
</head>
<body>
  <div class="sidebar-backdrop" id="sidebar-backdrop"></div>

  <div class="app-shell">
    <aside class="sidebar" id="sidebar">
      <a class="brand" href="kullanici_paneli.php" data-page="dashboard">
        <span class="brand-mark"><svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg></span>
        <span class="brand-copy"><strong>servis<span>masası</span></strong><small>MÜŞTERİ PANELİ</small></span>
      </a>

      <div class="workspace-label">HİZMET ALANI</div>
      <nav class="main-nav">
        <a class="nav-link<?= $aktif_sayfa === 'dashboard' ? ' active' : '' ?>" href="kullanici_paneli.php" data-page="dashboard">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
          <span>Genel Durum</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'yeni_ariza' ? ' active' : '' ?>" href="kullanici_paneli.php?sayfa=yeni_ariza" data-page="yeni_ariza">
          <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
          <span>Yeni Arıza Bildir</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'qr_merkezi' ? ' active' : '' ?>" href="qr_merkezi.php" data-page="qr_merkezi">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 19h2v2h-2zM19 14h2v2h-2z"/></svg>
          <span>QR ile Hızlı Bildir</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'kayitlarim' ? ' active' : '' ?>" href="kullanici_paneli.php?sayfa=kayitlarim" data-page="kayitlarim">
          <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
          <span>Arıza Kayıtlarım</span>
          <span class="nav-badge badge-warn" id="nav-count-pending"><?= $nav_aktif ?></span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'mesajlasma' ? ' active' : '' ?>" href="mesajlasma.php" data-page="mesajlasma">
          <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          <span>1'e 1 Mesajlaşma</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'profil' ? ' active' : '' ?>" href="profil.php" data-page="profil">
          <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          <span>Profil & Adresim</span>
        </a>
      </nav>

      <div class="sidebar-bottom">
        <div class="sidebar-help">
          <div class="sidebar-help-top"><div class="help-icon">?</div><strong>Yardım Masası</strong></div>
          <p>Genel sorularınız için destek ekibimize yazın.</p>
          <a href="destek.php" data-page="destek">Destek ekibine ulaş <span>→</span></a>
        </div>

        <button class="profile-button" id="profile-menu-btn" type="button">
          <img id="sidebar-avatar" src="<?= htmlspecialchars($avatar_url) ?>" alt="Profil">
          <span class="profile-copy">
            <strong id="sidebar-user-name"><?= htmlspecialchars($gosterilen_ad) ?></strong>
            <small>Müşteri Hesabı</small>
          </span>
          <span class="profile-more">···</span>
        </button>

        <div class="profile-dropdown" id="profile-dropdown">
          <a href="profil.php" data-page="profil">👤 Profil & Adres Bilgilerim</a>
          <a href="bildirimler.php" data-page="bildirimler">🔔 Bildirim Tercihleri</a>
          <div class="divider"></div>
          <a href="cikis.php" class="logout">🚪 Çıkış Yap</a>
        </div>
      </div>
    </aside>

    <main class="main-content">
      <header class="topbar">
        <div class="topbar-left">
          <button class="mobile-menu-btn" id="mobile-menu-btn" type="button" aria-label="Menüyü aç">
            <svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
          </button>
          <div class="breadcrumbs">
            <span>Müşteri Paneli</span>
            <span class="crumb-divider">/</span>
            <strong id="breadcrumb-current"><?= htmlspecialchars($aktif_bilgi['baslik']) ?></strong>
          </div>
        </div>

        <div class="topbar-actions">
          <button class="btn btn-soft btn-sm pwa-topbar-btn" id="pwa-install-btn" data-pwa-install-btn type="button" hidden title="Uygulamayı Cihaza Kur">
            📲 <span>Uygulamayı Kur</span>
          </button>
          <div class="date-pill"><span><?= htmlspecialchars(musteriTarihFormatla()) ?></span></div>
          <a class="icon-btn" href="kullanici_paneli.php?sayfa=<?= urlencode($aktif_sayfa) ?>&dil_degistir=<?= aktifDil() === 'en' ? 'tr' : 'en' ?>" data-no-spa="true" title="Dili değiştir (TR / EN)" aria-label="Dili değiştir (TR / EN)" style="font-size:11.5px; font-weight:800; text-decoration:none;">
            <?= strtoupper(aktifDil()) ?>
          </a>
          <button class="icon-btn" id="theme-toggle-btn" type="button" title="Temayı değiştir">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/></svg>
          </button>

          <div class="notif-wrap" id="notif-wrap">
            <button class="icon-btn" id="notif-bell-btn" type="button" title="Canlı Bildirimler" aria-label="Canlı Bildirimler">
              <svg viewBox="0 0 24 24"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
              <span class="notif-count-badge" id="notif-unread-badge" hidden>0</span>
            </button>
            <div class="notif-dropdown" id="notif-dropdown">
              <div class="notif-head">
                <strong>🔔 Canlı Bildirimler</strong>
                <button type="button" class="notif-mark-btn" id="notif-mark-all-btn">Tümünü Okundu Yap</button>
              </div>
              <div class="notif-list" id="notif-list">
                <div class="empty-state" style="padding:24px 14px;"><p style="margin:0;">Bildirimler yükleniyor...</p></div>
              </div>
              <div class="notif-foot">
                <a href="bildirimler.php" data-page="bildirimler">⚙️ Bildirim Tercihleri →</a>
              </div>
            </div>
          </div>

          <img class="topbar-avatar" id="topbar-avatar" src="<?= htmlspecialchars($avatar_url) ?>" data-page="profil" alt="Profil">
        </div>
      </header>

      <div class="workspace-content" id="workspace-content">
        <?= $ilk_html ?>
      </div>
    </main>
  </div>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>
</body>
</html>
