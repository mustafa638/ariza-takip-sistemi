<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'personel') {
    header("Location: login.php?rol=personel");
    exit;
}

$aktif_u = aktifKullaniciGetir($db);
$uid = (int) ($aktif_u['id'] ?? 0);
$kadi = $_SESSION['kullanici_adi'];
$gosterilen_ad = ($aktif_u['ad_soyad'] ?? '') ?: $kadi;
$avatar_url = kullaniciAvatarUrl($aktif_u, $gosterilen_ad);

function personelTarihFormatla(): string {
    $aylar = [1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'];
    return date('j') . ' ' . $aylar[(int) date('n')] . ' ' . date('Y');
}

$islem_mesaji = '';
$islem_hatasi = '';

// PERSONEL POST İŞLEMLERİ (Müdahale Raporu, Durum Güncelleme, Yedek Parça Talebi, Ek Not/Fotoğraf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['personel_aksiyon'])) {
    $aksiyon = $_POST['personel_aksiyon'];
    $ticket_id = (int) ($_POST['ticket_id'] ?? 0);

    // Arızanın bu personele ait olduğunu doğrula
    $kontrol_s = $db->prepare("SELECT * FROM arizalar WHERE id = :tid AND assigned_staff_id = :uid LIMIT 1");
    $kontrol_s->execute([':tid' => $ticket_id, ':uid' => $uid]);
    $ariza_satir = $kontrol_s->fetch(PDO::FETCH_ASSOC);

    if (!$ariza_satir) {
        $islem_hatasi = "Bu arıza kaydı üzerinde işlem yetkiniz bulunmuyor.";
    } elseif ($aksiyon === 'kronometre_baslat') {
        if (($ariza_satir['durum'] ?? '') !== 'Çözüldü' && empty($ariza_satir['work_started_at'])) {
            $simdi_k = date('Y-m-d H:i:s');
            $yeni_d = in_array($ariza_satir['durum'] ?? '', ['Beklemede', 'Atandı'], true) ? 'İşlemde' : ($ariza_satir['durum'] ?? 'İşlemde');
            $db->prepare("
                UPDATE arizalar
                SET work_started_at = :ws,
                    started_at = COALESCE(started_at, :st),
                    durum = :d
                WHERE id = :tid
            ")->execute([':ws' => $simdi_k, ':st' => $simdi_k, ':d' => $yeni_d, ':tid' => $ticket_id]);
            sistemLogla($db, 'İşçilik Kronometresi', 'Müdahale Başlatıldı', "Arıza #{$ticket_id} için canlı işçilik sayacı başlatıldı.");
            $islem_mesaji = "Arıza #{$ticket_id} için işçilik kronometresi başlatıldı.";
        }
    } elseif ($aksiyon === 'kronometre_duraklat') {
        if (!empty($ariza_satir['work_started_at'])) {
            $bas_ts = strtotime((string) $ariza_satir['work_started_at']);
            $ek_sn = ($bas_ts && $bas_ts <= time()) ? (time() - $bas_ts) : 0;
            $toplam_sn = max(0, (int) ($ariza_satir['work_seconds'] ?? 0)) + $ek_sn;
            $db->prepare("UPDATE arizalar SET work_started_at = NULL, work_seconds = :sec WHERE id = :tid")
               ->execute([':sec' => $toplam_sn, ':tid' => $ticket_id]);
            sistemLogla($db, 'İşçilik Kronometresi', 'Müdahale Duraklatıldı', "Arıza #{$ticket_id} işçilik süresi kaydedildi: " . iscilikSuresiFormatla($toplam_sn));
            $islem_mesaji = "Arıza #{$ticket_id} kronometresi duraklatıldı (Toplam İşçilik: " . iscilikSuresiFormatla($toplam_sn) . ").";
        }
    } elseif ($aksiyon === 'mudahale_kaydet') {
        $yeni_durum = $_POST['yeni_durum'] ?? 'İşlemde';
        $rapor = trim($_POST['action_taken_report'] ?? '');
        $parcalar = trim($_POST['used_parts_materials'] ?? '');

        $onarim_foto = null;
        if (isset($_FILES['repair_photo']) && $_FILES['repair_photo']['error'] === 0) {
            $klasor = "uploads/";
            if (!is_dir($klasor)) mkdir($klasor, 0777, true);
            $uz = strtolower(pathinfo($_FILES['repair_photo']['name'], PATHINFO_EXTENSION));
            if (in_array($uz, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ad = uniqid('onarim_') . '.' . $uz;
                if (move_uploaded_file($_FILES['repair_photo']['tmp_name'], $klasor . $ad)) {
                    $onarim_foto = $klasor . $ad;
                }
            }
        }

        $tamam_tarihi = ($yeni_durum === 'Çözüldü') ? date('Y-m-d H:i:s') : null;

        // Mevcut müdahale kaydı var mı kontrol et
        $mevcut_i = $db->prepare("SELECT intervention_id, repair_photo FROM technical_interventions WHERE ticket_id = :tid AND staff_id = :uid ORDER BY intervention_id DESC LIMIT 1");
        $mevcut_i->execute([':tid' => $ticket_id, ':uid' => $uid]);
        $int_row = $mevcut_i->fetch(PDO::FETCH_ASSOC);

        if ($int_row) {
            $son_foto = $onarim_foto ?: $int_row['repair_photo'];
            $db->prepare("UPDATE technical_interventions SET action_taken_report = :r, used_parts_materials = :p, repair_photo = :f, completed_at = COALESCE(:c, completed_at) WHERE intervention_id = :id")
               ->execute([':r' => $rapor, ':p' => $parcalar, ':f' => $son_foto, ':c' => $tamam_tarihi, ':id' => $int_row['intervention_id']]);
        } else {
            $db->prepare("INSERT INTO technical_interventions (ticket_id, staff_id, action_taken_report, used_parts_materials, repair_photo, completed_at) VALUES (:tid, :uid, :r, :p, :f, :c)")
               ->execute([':tid' => $ticket_id, ':uid' => $uid, ':r' => $rapor, ':p' => $parcalar, ':f' => $onarim_foto, ':c' => $tamam_tarihi]);
        }

        $simdi_m = date('Y-m-d H:i:s');
        $yeni_started = in_array($yeni_durum, ['İşlemde', 'Parça Bekleniyor', 'Çözüldü'], true)
            ? (($ariza_satir['started_at'] ?? null) ?: $simdi_m)
            : ($ariza_satir['started_at'] ?? null);
        $yeni_resolved = ($yeni_durum === 'Çözüldü')
            ? (($ariza_satir['resolved_at'] ?? null) ?: $simdi_m)
            : null;
        $yeni_ws = $ariza_satir['work_started_at'] ?? null;
        $yeni_wsec = max(0, (int) ($ariza_satir['work_seconds'] ?? 0));
        if ($yeni_durum === 'Çözüldü' && !empty($yeni_ws)) {
            $bas_ts = strtotime((string) $yeni_ws);
            if ($bas_ts && $bas_ts <= time()) {
                $yeni_wsec += (time() - $bas_ts);
            }
            $yeni_ws = null;
        }

        $db->prepare("
            UPDATE arizalar
            SET durum = :d,
                started_at = :st,
                resolved_at = :rs,
                work_started_at = :ws,
                work_seconds = :wsec
            WHERE id = :tid
        ")->execute([
            ':d'    => $yeni_durum,
            ':st'   => $yeni_started,
            ':rs'   => $yeni_resolved,
            ':ws'   => $yeni_ws,
            ':wsec' => $yeni_wsec,
            ':tid'  => $ticket_id
        ]);

        // Müşteriye ve (çözüldüyse) yöneticilere canlı bildirim gönder
        $mb_hedef = musteriBilgisiGetir($db, $ariza_satir);
        if (!empty($mb_hedef['id'])) {
            bildirimGonder($db, (int) $mb_hedef['id'], "Arıza #{$ticket_id} Güncellendi", "Teknik müdahale durumu: {$yeni_durum}", 'durum', 'kayitlarim', $ticket_id);
        }
        if ($yeni_durum === 'Çözüldü') {
            adminlereBildirimGonder($db, "Arıza #{$ticket_id} Çözüldü", ($ariza_satir['title'] ?? 'Arıza') . " onarımı tamamlandı.", 'durum', 'ariza_kayitlari', $ticket_id);
        }

        sistemLogla($db, 'Teknik Müdahale', "Durum: {$yeni_durum}", "Arıza #{$ticket_id} müdahale raporu ve durumu güncellendi.");
        $islem_mesaji = "Arıza #{$ticket_id} durumu \"{$yeni_durum}\" olarak güncellendi ve müdahale raporu kaydedildi.";
    } elseif ($aksiyon === 'parca_talep_et') {
        $stok_id = !empty($_POST['stok_id']) ? (int) $_POST['stok_id'] : null;
        $istenen_adet = max(1, (int) ($_POST['istenen_adet'] ?? 1));
        $detay = trim($_POST['part_request_details'] ?? '');
        $miktar = trim($_POST['part_quantity'] ?? ($istenen_adet . ' Adet'));
        $ek_sure = max(0, (int) ($_POST['extra_time_hours'] ?? 0));

        if ($stok_id) {
            $st_s = $db->prepare("SELECT parca_kodu, parca_adi, birim FROM depo_stok WHERE stok_id = :id LIMIT 1");
            $st_s->execute([':id' => $stok_id]);
            $st_row = $st_s->fetch(PDO::FETCH_ASSOC);
            if ($st_row) {
                $miktar = $istenen_adet . ' ' . ($st_row['birim'] ?: 'Adet');
                $detay = $detay !== '' ? "{$st_row['parca_adi']} ({$st_row['parca_kodu']}) — {$detay}" : "{$st_row['parca_adi']} ({$st_row['parca_kodu']})";
            }
        }

        if ($detay !== '') {
            $db->prepare("INSERT INTO technical_interventions (ticket_id, staff_id, stok_id, istenen_adet, part_request_details, part_quantity, extra_time_hours, part_request_status) VALUES (:tid, :uid, :sid, :iadet, :det, :mik, :ek, 'Beklemede')")
               ->execute([':tid' => $ticket_id, ':uid' => $uid, ':sid' => $stok_id, ':iadet' => $istenen_adet, ':det' => $detay, ':mik' => $miktar, ':ek' => $ek_sure]);

            $db->prepare("UPDATE arizalar SET durum = 'Parça Bekleniyor' WHERE id = :tid")->execute([':tid' => $ticket_id]);
            adminlereBildirimGonder($db, "Yeni Malzeme Talebi (#{$ticket_id})", "{$detay} ({$miktar})", 'malzeme', 'malzeme_talepleri', $ticket_id);
            sistemLogla($db, 'Malzeme Talebi', 'Yedek Parça / Ek Süre İstendi', "Arıza #{$ticket_id}: {$detay} ({$miktar})");
            $islem_mesaji = "Yedek parça / ek süre talebiniz yönetici onayına iletildi.";
        }
    } elseif ($aksiyon === 'ek_not_foto_ekle') {
        $not = trim($_POST['note_text'] ?? '');
        $ek_foto = null;
        if (isset($_FILES['kanit_foto']) && $_FILES['kanit_foto']['error'] === 0) {
            $klasor = "uploads/";
            if (!is_dir($klasor)) mkdir($klasor, 0777, true);
            $uz = strtolower(pathinfo($_FILES['kanit_foto']['name'], PATHINFO_EXTENSION));
            if (in_array($uz, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ad = uniqid('kanit_') . '.' . $uz;
                if (move_uploaded_file($_FILES['kanit_foto']['tmp_name'], $klasor . $ad)) {
                    $ek_foto = $klasor . $ad;
                }
            }
        }
        if ($not !== '' || $ek_foto) {
            $db->prepare("INSERT INTO fault_attachments (ticket_id, uploaded_by_user_id, yukleyen_adi, yukleyen_rol, note_text, photo_file_path, photo_type) VALUES (:tid, :uid, :ad, 'Personel', :not, :foto, 'Onarim_Sonrasi')")
               ->execute([':tid' => $ticket_id, ':uid' => $uid, ':ad' => $gosterilen_ad, ':not' => $not, ':foto' => $ek_foto]);
            sistemLogla($db, 'Arıza Dosyası', 'Kanıt / Not Eklendi', "Arıza #{$ticket_id} kaydına personel notu/fotoğrafı eklendi.");
            $islem_mesaji = "Teknik not / kanıt fotoğrafı arıza dosyasına eklendi.";
        }
    }
}

// EK NOT / FOTOĞRAF SİLME (Tablo 9)
if (isset($_GET['sil_ek'])) {
    $att_id = (int) $_GET['sil_ek'];
    $db->prepare("DELETE FROM fault_attachments WHERE attachment_id = :id AND uploaded_by_user_id = :uid")->execute([':id' => $att_id, ':uid' => $uid]);
    sistemLogla($db, 'Arıza Dosyası', 'Not / Fotoğraf Çıkarıldı', "Ek #{$att_id} personel tarafından kaldırıldı.");
    $islem_mesaji = "Seçilen not/fotoğraf kayıttan çıkarıldı.";
}

function personelOzetOlustur(PDO $db, int $uid, string $gosterilen_ad): string {
    $sorgu = $db->prepare("SELECT * FROM arizalar WHERE assigned_staff_id = :uid ORDER BY FIELD(priority, 'Acil', 'Kritik', 'Yüksek', 'Normal', 'Düşük'), id DESC");
    $sorgu->execute([':uid' => $uid]);
    $gorevler = $sorgu->fetchAll(PDO::FETCH_ASSOC);

    $toplam = count($gorevler);
    $aktif = 0;
    $parca = 0;
    $cozulen = 0;
    $aktif_liste = [];

    foreach ($gorevler as $g) {
        $d = $g['durum'] ?? 'Atandı';
        if ($d === 'Çözüldü') $cozulen++;
        elseif ($d === 'Parça Bekleniyor') { $parca++; $aktif++; $aktif_liste[] = $g; }
        elseif ($d !== 'İptal Edildi') { $aktif++; $aktif_liste[] = $g; }
    }

    $ts = $db->prepare("SELECT * FROM technical_staff WHERE user_id = :uid LIMIT 1");
    $ts->execute([':uid' => $uid]);
    $p_bilgi = $ts->fetch(PDO::FETCH_ASSOC) ?: [];

    $duyurular = $db->query("SELECT * FROM duyurular WHERE aktif = 1 AND hedef_rol IN ('Tümü', 'Personel') ORDER BY duyuru_id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);

    $stok_kalemleri = $db->query("SELECT * FROM depo_stok ORDER BY parca_adi ASC")->fetchAll(PDO::FETCH_ASSOC);

    $mevcut_p_u = aktifKullaniciGetir($db);

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="dashboard" data-count-total="<?= $toplam ?>" data-count-pending="<?= $aktif ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> TEKNİK SERVİS GÖREV MERKEZİ · <?= htmlspecialchars(mb_strtoupper(personelTarihFormatla(), 'UTF-8')) ?></p>
                <h1>Hoş Geldin, <?= htmlspecialchars($gosterilen_ad) ?></h1>
                <p>Uzmanlık: <strong><?= htmlspecialchars($p_bilgi['expertise_area'] ?? 'Genel Teknik Servis') ?></strong> · Vardiya: <strong><?= htmlspecialchars($p_bilgi['shift_hours'] ?? '08:30 - 17:30') ?></strong></p>
            </div>
            <div class="page-header-actions">
                <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-soft">📱 QR Kod Merkezi</a>
                <a href="personel_paneli.php?sayfa=gorevlerim" data-page="gorevlerim" class="btn btn-primary">🛠️ Görevlere Müdahale Et (<?= $aktif ?>)</a>
            </div>
        </div>

        <?php if (hesapIletisimEksikMi($mevcut_p_u)): ?>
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
                <div class="stat-top"><span class="stat-label">Atanan Toplam Görev</span><span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></span></div>
                <div class="stat-value"><?= $toplam ?></div>
                <div class="stat-foot"><span>Üzerinize tanımlanan tüm işler</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Aktif / Müdahalede</span><span class="stat-icon icon-violet"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span></div>
                <div class="stat-value"><?= $aktif ?></div>
                <div class="stat-foot"><span class="badge badge-violet">Açık</span><span>çözüm bekleyen görevler</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Parça / Onay Bekleyen</span><span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg></span></div>
                <div class="stat-value"><?= $parca ?></div>
                <div class="stat-foot"><span class="badge badge-amber">Malzeme</span><span>yönetici onayında</span></div>
            </article>
            <article class="stat-card">
                <div class="stat-top"><span class="stat-label">Tamamlanan Onarımlar</span><span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span></div>
                <div class="stat-value"><?= $cozulen ?></div>
                <div class="stat-foot"><span class="badge badge-emerald">Çözüldü</span><span>kapatılan iş emirleri</span></div>
            </article>
        </section>

        <section class="surface-card table-card">
            <div class="table-card-head">
                <div class="card-title-group">
                    <h2>Öncelik Sırasına Göre Aktif Görevlerim</h2>
                    <span class="count-pill"><?= count($aktif_liste) ?> aktif iş</span>
                </div>
                <a href="personel_paneli.php?sayfa=gorevlerim" data-page="gorevlerim" class="btn btn-soft btn-sm">Tüm Detaylar & Rapor Girişi →</a>
            </div>

            <div class="table-responsive">
                <?php if (count($aktif_liste) > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ARIZA KAYDI</th>
                                <th>MÜŞTERİ & KONUM</th>
                                <th>RANDEVU / HEDEF</th>
                                <th>ÖNCELİK</th>
                                <th>DURUM</th>
                                <th style="text-align: right;">HIZLI İŞLEM</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($aktif_liste as $ag):
                                $onc = $ag['priority'] ?? 'Normal';
                                $p_cls = ($onc === 'Acil' || $onc === 'Kritik') ? 'prio-kritik' : ($onc === 'Yüksek' ? 'prio-yuksek' : ($onc === 'Düşük' ? 'prio-dusuk' : 'prio-normal'));
                                $dur = $ag['durum'] ?? 'Atandı';
                                $b_cls = $dur === 'İşlemde' ? 'badge-violet' : ($dur === 'Parça Bekleniyor' ? 'badge-rose' : 'badge-blue');
                            ?>
                                <tr>
                                    <td>
                                        <div class="ticket-cell-main">
                                            <span class="ticket-id">#<?= (int) $ag['id'] ?> · <?= htmlspecialchars($ag['category'] ?? '-') ?></span>
                                            <span class="ticket-title"><?= htmlspecialchars($ag['title'] ?? 'Arıza') ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($ag['requester'] ?? '-') ?></div>
                                        <div class="ticket-sub">📍 <?= htmlspecialchars(($ag['location'] ?? '') ?: '-') ?></div>
                                    </td>
                                    <td class="ticket-sub">
                                        <?php $sla_ozet = slaEtiketiGetir($ag['due_date'] ?? null, $dur); ?>
                                        <div><span class="badge <?= $sla_ozet['sinif'] ?>"><?= htmlspecialchars($sla_ozet['etiket']) ?></span></div>
                                        <?php if (!empty($ag['available_date'])): ?>
                                            <div style="margin-top:4px;">🗓️ <?= date('d.m.Y', strtotime($ag['available_date'])) ?> <?= htmlspecialchars($ag['available_time_slot'] ?? '') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="priority-tag <?= $p_cls ?>"><span class="priority-dot"></span><?= htmlspecialchars($onc) ?></span></td>
                                    <td><span class="badge <?= $b_cls ?>"><?= htmlspecialchars($dur) ?></span></td>
                                    <td style="text-align: right;">
                                        <a href="personel_paneli.php?sayfa=gorevlerim" data-page="gorevlerim" class="btn btn-primary btn-sm">Müdahale Et</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">✓</div>
                        <strong>Üzerinizde bekleyen açık görev bulunmuyor</strong>
                        <p>Yönetici tarafından yeni bir arıza atandığında burada görüntülenecektir.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <footer class="workspace-footer">
            <span>© <?= date('Y') ?> ServisMasası — Teknik Personel Paneli</span>
            <span>Vardiya ve uzmanlık bilgilerinizi Profil sekmesinden güncelleyebilirsiniz.</span>
        </footer>
    </div>
    <?php
    return ob_get_clean();
}

function personelGorevYonetimiOlustur(PDO $db, int $uid, string $mesaj, string $hata): string {
    $sorgu = $db->prepare("
        SELECT a.*, m.ad_soyad AS musteri_ad, m.telefon AS musteri_tel,
               c.cihaz_kodu, c.cihaz_adi, c.marka_model, c.seri_no, c.garanti_bitis
        FROM arizalar a
        LEFT JOIN kullanicilar m ON m.id = a.customer_id
        LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
        WHERE a.assigned_staff_id = :uid AND a.durum != 'İptal Edildi'
        ORDER BY FIELD(a.durum, 'Atandı', 'İşlemde', 'Parça Bekleniyor', 'Beklemede', 'Çözüldü'),
                 FIELD(a.priority, 'Acil', 'Kritik', 'Yüksek', 'Normal', 'Düşük'),
                 a.id DESC
    ");
    $sorgu->execute([':uid' => $uid]);
    $gorevler = $sorgu->fetchAll(PDO::FETCH_ASSOC);

    foreach ($gorevler as &$gv_ref) {
        if (empty($gv_ref['musteri_ad']) && !empty($gv_ref['requester'])) {
            $mb = musteriBilgisiGetir($db, $gv_ref);
            if (!empty($mb)) {
                $gv_ref['musteri_ad'] = $mb['ad_soyad'] ?: $mb['kullanici_adi'];
                $gv_ref['musteri_tel'] = $mb['telefon'] ?? '';
            }
        }
    }
    unset($gv_ref);

    $aktif_say = 0;
    foreach ($gorevler as $gv) {
        if (($gv['durum'] ?? '') !== 'Çözüldü') $aktif_say++;
    }

    $stok_kalemleri = $db->query("SELECT * FROM depo_stok ORDER BY parca_adi ASC")->fetchAll(PDO::FETCH_ASSOC);

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="gorevlerim" data-count-total="<?= count($gorevler) ?>" data-count-pending="<?= $aktif_say ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> SAHA MÜDAHALE & PARÇA TALEPLERİ</p>
                <h1>Atanan Arızalar ve Teknik Müdahale</h1>
                <p>Atanan arızaların konum ve fotoğraflarını inceleyin, müdahale raporu girin, yedek parça talep edin veya PDF servis formu oluşturun.</p>
            </div>
        </div>

        <?php if ($mesaj !== ''): ?><div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div><?php endif; ?>
        <?php if ($hata !== ''): ?><div class="alert error">! <?= htmlspecialchars($hata) ?></div><?php endif; ?>

        <?php if (count($gorevler) > 0): ?>
            <?php foreach ($gorevler as $g):
                $tid = (int) $g['id'];
                $durum = $g['durum'] ?? 'Atandı';
                $rozet = $durum === 'Çözüldü' ? 'badge-emerald' : ($durum === 'İşlemde' ? 'badge-violet' : ($durum === 'Parça Bekleniyor' ? 'badge-rose' : 'badge-blue'));

                $int_s = $db->prepare("SELECT * FROM technical_interventions WHERE ticket_id = :tid ORDER BY intervention_id DESC LIMIT 1");
                $int_s->execute([':tid' => $tid]);
                $son_int = $int_s->fetch(PDO::FETCH_ASSOC) ?: [];

                $ek_s = $db->prepare("SELECT * FROM fault_attachments WHERE ticket_id = :tid ORDER BY attachment_id DESC");
                $ek_s->execute([':tid' => $tid]);
                $ekler = $ek_s->fetchAll(PDO::FETCH_ASSOC);

                $sf_s = $db->prepare("SELECT user_rating, staff_approved, customer_signature, staff_signature FROM service_forms WHERE ticket_id = :tid LIMIT 1");
                $sf_s->execute([':tid' => $tid]);
                $sf_row = $sf_s->fetch(PDO::FETCH_ASSOC) ?: null;

                $krono_calisiyor = !empty($g['work_started_at']);
                $toplam_iscilik_sn = canliIscilikSaniyesiHesapla($g);
            ?>
                <section class="surface-card">
                    <div class="card-header card-header-bordered">
                        <div>
                            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:4px;">
                                <span class="ticket-id">#<?= $tid ?> · <?= htmlspecialchars($g['category'] ?? '-') ?></span>
                                <span class="badge <?= $rozet ?>"><?= htmlspecialchars($durum) ?></span>
                                <span class="category-chip">Öncelik: <?= htmlspecialchars($g['priority'] ?? 'Normal') ?></span>
                                <?php $sla_g = slaEtiketiGetir($g['due_date'] ?? null, $durum); ?>
                                <span class="badge <?= $sla_g['sinif'] ?>"><?= htmlspecialchars($sla_g['etiket']) ?></span>
                                <?php if (!empty($g['cihaz_kodu'])):
                                    $gar_g = garantiDurumuGetir($g['garanti_bitis'] ?? null);
                                ?>
                                    <span class="badge <?= $gar_g['sinif'] ?>"><?= htmlspecialchars($gar_g['etiket']) ?></span>
                                <?php endif; ?>
                            </div>
                            <h2><?= htmlspecialchars($g['title'] ?? 'Arıza Kaydı') ?></h2>
                            <p>
                                👤 Müşteri: <strong><?= htmlspecialchars(($g['musteri_ad'] ?: $g['requester']) ?: '-') ?></strong>
                                <?= !empty($g['musteri_tel']) ? ' (' . htmlspecialchars($g['musteri_tel']) . ')' : '' ?>
                                · 📍 Konum: <strong><?= htmlspecialchars(($g['location'] ?? '') ?: 'Belirtilmedi') ?></strong>
                                <?php if (!empty($g['cihaz_kodu'])): ?>
                                    · 🖥️ Cihaz: <strong><?= htmlspecialchars($g['cihaz_kodu'] . ' — ' . $g['cihaz_adi'] . (!empty($g['seri_no']) ? ' (S/N: ' . $g['seri_no'] . ')' : '')) ?></strong>
                                <?php endif; ?>
                                <?php if (!empty($g['available_date'])): ?>
                                    · 🗓️ Randevu: <strong><?= date('d.m.Y', strtotime($g['available_date'])) ?> <?= htmlspecialchars($g['available_time_slot'] ?? '') ?></strong>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <?php if (!empty($g['asset_id'])): ?>
                                <a href="cihaz_envanteri.php?detay_id=<?= (int) $g['asset_id'] ?>" data-page="cihaz_envanteri" class="btn btn-soft btn-sm">📊 Cihaz Sicili</a>
                            <?php endif; ?>
                            <a href="mesajlasma.php?ticket_id=<?= $tid ?>" data-page="mesajlasma" class="btn btn-secondary btn-sm">💬 Müşteriyle Mesajlaş</a>
                            <a href="servis_formu.php?id=<?= $tid ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📄 Servis Formu / PDF</a>
                        </div>
                    </div>

                    <!-- MADDE 5: GÖRSEL ARIZA YAŞAM DÖNGÜSÜ (TIMELINE) -->
                    <?= arizaYasamDongusuOlustur($g, $son_int, $sf_row) ?>

                    <!-- MADDE 5: CANLI İŞÇİLİK KRONOMETRESİ -->
                    <div class="labor-timer-bar<?= $krono_calisiyor ? ' is-running' : '' ?>" data-labor-timer data-running="<?= $krono_calisiyor ? '1' : '0' ?>" data-base-seconds="<?= $toplam_iscilik_sn ?>">
                        <div class="labor-timer-info">
                            <span class="labor-timer-dot"></span>
                            <div>
                                <strong>⏱️ Gerçek İşçilik & Müdahale Süresi:</strong>
                                <code class="labor-timer-clock" data-labor-clock><?= iscilikSuresiFormatla($toplam_iscilik_sn) ?></code>
                            </div>
                        </div>
                        <?php if ($durum !== 'Çözüldü'): ?>
                            <form action="personel_paneli.php?sayfa=gorevlerim" method="POST" data-spa-form style="margin:0;">
                                <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                                <?php if ($krono_calisiyor): ?>
                                    <input type="hidden" name="personel_aksiyon" value="kronometre_duraklat">
                                    <button type="submit" class="btn btn-danger btn-sm">⏸️ Müdahaleyi Duraklat</button>
                                <?php else: ?>
                                    <input type="hidden" name="personel_aksiyon" value="kronometre_baslat">
                                    <button type="submit" class="btn btn-emerald btn-sm">▶️ Müdahaleyi Başlat</button>
                                <?php endif; ?>
                            </form>
                        <?php else: ?>
                            <span class="badge badge-emerald">✓ İşçilik Kaydedildi</span>
                        <?php endif; ?>
                    </div>

                    <div class="detail-desc-box">
                        <strong>Arıza Açıklaması:</strong> <?= nl2br(htmlspecialchars(($g['description'] ?? '') ?: 'Ek açıklama yok.')) ?>
                        <?php if (!empty($g['photo_path'])): ?>
                            <div style="margin-top:8px;">
                                <a href="<?= htmlspecialchars($g['photo_path']) ?>" target="_blank" data-no-spa="true" style="color:#60a5fa; font-weight:600; text-decoration:none;">📷 Müşterinin Yüklediği Arıza Fotoğrafını Görüntüle ↗</a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($son_int['part_request_details'])): ?>
                        <div class="alert <?= ($son_int['part_request_status'] ?? '') === 'Onaylandı' ? 'success' : 'error' ?>" style="margin-bottom: 18px;">
                            📦 Son Malzeme/Süre Talebi: <strong><?= htmlspecialchars($son_int['part_request_details']) ?></strong> — Yönetici Durumu: <strong><?= htmlspecialchars($son_int['part_request_status'] ?? 'Beklemede') ?></strong>
                            <?= !empty($son_int['admin_decision_note']) ? ' (' . htmlspecialchars($son_int['admin_decision_note']) . ')' : '' ?>
                        </div>
                    <?php endif; ?>

                    <div class="split-grid-2">
                        <!-- Sol: Teknik Müdahale Raporu & Durum Güncelleme -->
                        <form action="personel_paneli.php?sayfa=gorevlerim" method="POST" enctype="multipart/form-data" data-spa-form class="sub-surface-box">
                            <input type="hidden" name="personel_aksiyon" value="mudahale_kaydet">
                            <input type="hidden" name="ticket_id" value="<?= $tid ?>">

                            <h3 style="margin:0 0 12px; font-size:15px;">🛠️ Teknik Müdahale Raporu ve Durum</h3>

                            <div class="form-grid-2">
                                <div class="form-group">
                                    <label class="form-label">Arıza Durumu</label>
                                    <select class="form-control" name="yeni_durum">
                                        <option value="Atandı" <?= $durum === 'Atandı' ? 'selected' : '' ?>>Personel Atandı</option>
                                        <option value="İşlemde" <?= $durum === 'İşlemde' ? 'selected' : '' ?>>İşlemde / Onarımda</option>
                                        <option value="Parça Bekleniyor" <?= $durum === 'Parça Bekleniyor' ? 'selected' : '' ?>>Parça Bekleniyor</option>
                                        <option value="Çözüldü" <?= $durum === 'Çözüldü' ? 'selected' : '' ?>>Çözüldü (Onarım Tamamlandı)</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Onarım Sonrası Kanıt Fotoğrafı</label>
                                    <input type="file" class="form-control" name="repair_photo" accept="image/*" style="padding:8px;">
                                </div>
                            </div>

                            <div class="form-group">
                                <label class="form-label">Yapılan Teknik İşlemler</label>
                                <textarea class="form-control" name="action_taken_report" rows="2" placeholder="Uygulanan onarım ve kontrolleri yazın..."><?= htmlspecialchars($son_int['action_taken_report'] ?? '') ?></textarea>
                            </div>

                            <div class="form-group">
                                <label class="form-label">Kullanılan Yedek Parçalar / Malzemeler</label>
                                <input type="text" class="form-control" name="used_parts_materials" value="<?= htmlspecialchars($son_int['used_parts_materials'] ?? '') ?>" placeholder="Örn: 1x Sigorta Şalteri, 3m CAT6 Kablo">
                            </div>

                            <div class="form-actions-end">
                                <button type="submit" class="btn btn-primary btn-sm">Müdahaleyi ve Durumu Kaydet</button>
                            </div>
                        </form>

                        <!-- Sağ: Yedek Parça / Ek Süre Talebi + Ek Notlar -->
                        <div style="display:flex; flex-direction:column; gap:14px;">
                            <form action="personel_paneli.php?sayfa=gorevlerim" method="POST" data-spa-form class="sub-surface-box">
                                <input type="hidden" name="personel_aksiyon" value="parca_talep_et">
                                <input type="hidden" name="ticket_id" value="<?= $tid ?>">

                                <h3 style="margin:0 0 12px; font-size:15px;">📦 Yedek Parça / Ek Süre Talebi (Admin Onaylı)</h3>

                                <div class="form-group" style="margin-bottom:12px;">
                                    <label class="form-label">Depodan Yedek Parça Seç (İsteğe Bağlı)</label>
                                    <select class="form-control" name="stok_id">
                                        <option value="">— Depo dışı özel malzeme / manuel giriş —</option>
                                        <?php foreach ($stok_kalemleri as $sk): ?>
                                            <option value="<?= (int) $sk['stok_id'] ?>">
                                                <?= htmlspecialchars("{$sk['parca_kodu']} · {$sk['parca_adi']} (Stok: {$sk['miktar']} {$sk['birim']})") ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group" style="margin-bottom:12px;">
                                    <label class="form-label">Talep Nedeni / Açıklama</label>
                                    <input type="text" class="form-control" name="part_request_details" placeholder="Örn: Ana kart güç modülü değişimi gerekiyor">
                                </div>

                                <div class="form-grid-2">
                                    <div class="form-group" style="margin-bottom:12px;">
                                        <label class="form-label">Adet</label>
                                        <input type="number" class="form-control" name="istenen_adet" value="1" min="1">
                                    </div>
                                    <div class="form-group" style="margin-bottom:12px;">
                                        <label class="form-label">Ek Süre (Saat)</label>
                                        <input type="number" class="form-control" name="extra_time_hours" value="0" min="0">
                                    </div>
                                </div>

                                <div class="form-actions-end">
                                    <button type="submit" class="btn btn-soft btn-sm">Admin Onayına Gönder</button>
                                </div>
                            </form>

                            <!-- Ek Notlar & Kanıtlar -->
                            <form action="personel_paneli.php?sayfa=gorevlerim" method="POST" enctype="multipart/form-data" data-spa-form class="sub-surface-box">
                                <input type="hidden" name="personel_aksiyon" value="ek_not_foto_ekle">
                                <input type="hidden" name="ticket_id" value="<?= $tid ?>">
                                <h3 style="margin:0 0 10px; font-size:14px;">📎 Dosyaya Ek Not / Fotoğraf Ekle</h3>
                                <div class="inline-action-row">
                                    <input type="text" class="form-control" name="note_text" placeholder="Ek açıklama notu...">
                                    <input type="file" class="form-control" name="kanit_foto" accept="image/*" style="max-width:210px;">
                                    <button type="submit" class="btn btn-secondary btn-sm">Ekle</button>
                                </div>
                                <?php if (count($ekler) > 0): ?>
                                    <div style="margin-top:10px; display:flex; flex-direction:column; gap:6px;">
                                        <?php foreach ($ekler as $ek): ?>
                                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:12.5px; padding-top:6px; border-top:1px solid var(--border-subtle);">
                                                <span>
                                                    <b><?= htmlspecialchars($ek['yukleyen_adi'] ?: 'Kayıt') ?>:</b>
                                                    <?= htmlspecialchars($ek['note_text'] ?: 'Fotoğraf eklendi') ?>
                                                    <?php if (!empty($ek['photo_file_path'])): ?>
                                                        · <a href="<?= htmlspecialchars($ek['photo_file_path']) ?>" target="_blank" data-no-spa="true" style="color:#60a5fa;">Fotoğraf ↗</a>
                                                    <?php endif; ?>
                                                </span>
                                                <?php if ((int) $ek['uploaded_by_user_id'] === $uid): ?>
                                                    <a href="personel_paneli.php?sayfa=gorevlerim&sil_ek=<?= (int) $ek['attachment_id'] ?>&partial=1" data-spa-link data-confirm="Bu notu/fotoğrafı kaldırmak istiyor musunuz?" style="color:var(--rose); text-decoration:none; font-weight:700;">Kaldır</a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </form>
                        </div>
                    </div>
                </section>
            <?php endforeach; ?>
        <?php else: ?>
            <section class="surface-card">
                <div class="empty-state">
                    <div class="empty-state-icon">🛠️</div>
                    <strong>Henüz size atanmış bir arıza kaydı bulunmuyor</strong>
                    <p>Sistem yöneticisi size bir arıza atadığında tüm detaylarıyla burada listelenecektir.</p>
                </div>
            </section>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function personelHariciGetir(string $dosya, PDO $db): string {
    if (!defined('SERVIS_PANEL_ICINDE')) define('SERVIS_PANEL_ICINDE', true);
    $stok_kalemleri = $db->query("SELECT * FROM depo_stok ORDER BY parca_adi ASC")->fetchAll(PDO::FETCH_ASSOC);

    ob_start();
    include __DIR__ . '/' . $dosya;
    return ob_get_clean();
}

$sayfa_haritasi = [
    'dashboard'          => ['baslik' => dilCevir('Görev Özeti'),                    'url' => 'personel_paneli.php?sayfa=dashboard&partial=1',  'dosya' => null],
    'gorevlerim'         => ['baslik' => dilCevir('Atanan Arızalar & Müdahale'),     'url' => 'personel_paneli.php?sayfa=gorevlerim&partial=1', 'dosya' => null],
    'cihaz_envanteri'    => ['baslik' => dilCevir('Cihaz & Garanti Envanteri'),      'url' => 'cihaz_envanteri.php?partial=1',                  'dosya' => 'cihaz_envanteri.php'],
    'bakim_takvimi'      => ['baslik' => dilCevir('Periyodik Bakım & Saha Takvimi'), 'url' => 'bakim_takvimi.php?partial=1',                    'dosya' => 'bakim_takvimi.php'],
    'qr_merkezi'         => ['baslik' => dilCevir('QR Kod Merkezi'),                 'url' => 'qr_merkezi.php?partial=1',                       'dosya' => 'qr_merkezi.php'],
    'mesajlasma'         => ['baslik' => dilCevir('1\'e 1 Mesajlaşma'),              'url' => 'personel_paneli.php?sayfa=mesajlasma&partial=1', 'dosya' => 'mesajlasma.php'],
    'profil'             => ['baslik' => dilCevir('Vardiya & Profilim'),             'url' => 'profil.php?partial=1',                           'dosya' => 'profil.php'],
    'bildirimler'        => ['baslik' => dilCevir('Bildirim Tercihleri'),            'url' => 'bildirimler.php?partial=1',                      'dosya' => 'bildirimler.php'],
    'destek'             => ['baslik' => dilCevir('Destek Merkezi'),                 'url' => 'destek.php?partial=1',                           'dosya' => 'destek.php'],
];

$aktif_sayfa = isset($_GET['sayfa'], $sayfa_haritasi[$_GET['sayfa']]) ? $_GET['sayfa'] : 'dashboard';
$aktif_bilgi = $sayfa_haritasi[$aktif_sayfa];

$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1');
if ($is_partial) {
    if ($aktif_sayfa === 'gorevlerim') {
        echo personelGorevYonetimiOlustur($db, $uid, $islem_mesaji, $islem_hatasi);
    } elseif ($aktif_bilgi['dosya']) {
        echo personelHariciGetir($aktif_bilgi['dosya'], $db);
    } else {
        echo personelOzetOlustur($db, $uid, $gosterilen_ad);
    }
    exit;
}

$s_aktif = $db->prepare("SELECT COUNT(*) FROM arizalar WHERE assigned_staff_id = :uid AND durum NOT IN ('Çözüldü', 'İptal Edildi')");
$s_aktif->execute([':uid' => $uid]);
$nav_aktif_gorev = (int) $s_aktif->fetchColumn();

if ($aktif_sayfa === 'gorevlerim') {
    $ilk_html = personelGorevYonetimiOlustur($db, $uid, $islem_mesaji, $islem_hatasi);
} elseif ($aktif_bilgi['dosya']) {
    $ilk_html = personelHariciGetir($aktif_bilgi['dosya'], $db);
} else {
    $ilk_html = personelOzetOlustur($db, $uid, $gosterilen_ad);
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
  <title><?= htmlspecialchars($aktif_bilgi['baslik']) ?> — Personel Paneli</title>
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
      panelDosyasi: 'personel_paneli.php',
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
      <a class="brand" href="personel_paneli.php" data-page="dashboard">
        <span class="brand-mark"><svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg></span>
        <span class="brand-copy"><strong>servis<span>masası</span></strong><small>PERSONEL PANELİ</small></span>
      </a>

      <div class="workspace-label">TEKNİK OPERASYON</div>
      <nav class="main-nav">
        <a class="nav-link<?= $aktif_sayfa === 'dashboard' ? ' active' : '' ?>" href="personel_paneli.php" data-page="dashboard">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
          <span>Görev Özeti</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'gorevlerim' ? ' active' : '' ?>" href="personel_paneli.php?sayfa=gorevlerim" data-page="gorevlerim">
          <svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/></svg>
          <span>Atanan Arızalarım</span>
          <span class="nav-badge badge-warn" id="nav-count-pending"><?= $nav_aktif_gorev ?></span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'mesajlasma' ? ' active' : '' ?>" href="mesajlasma.php" data-page="mesajlasma">
          <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          <span>1'e 1 Mesajlaşma</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'cihaz_envanteri' ? ' active' : '' ?>" href="cihaz_envanteri.php" data-page="cihaz_envanteri">
          <svg viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
          <span>Cihaz & Garanti</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'bakim_takvimi' ? ' active' : '' ?>" href="bakim_takvimi.php" data-page="bakim_takvimi">
          <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          <span>Bakım & Saha Takvimi</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'qr_merkezi' ? ' active' : '' ?>" href="qr_merkezi.php" data-page="qr_merkezi">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 19h2v2h-2zM19 14h2v2h-2z"/></svg>
          <span>QR Kod Merkezi</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'profil' ? ' active' : '' ?>" href="profil.php" data-page="profil">
          <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          <span>Vardiya & Uzmanlık</span>
        </a>
      </nav>

      <div class="sidebar-bottom">
        <div class="sidebar-help">
          <div class="sidebar-help-top"><div class="help-icon">?</div><strong>Yönetici Desteği</strong></div>
          <p>Saha operasyonlarında destek almak için ulaşın.</p>
          <a href="destek.php" data-page="destek">Destek ekibine ulaş <span>→</span></a>
        </div>

        <button class="profile-button" id="profile-menu-btn" type="button">
          <img id="sidebar-avatar" src="<?= htmlspecialchars($avatar_url) ?>" alt="Profil">
          <span class="profile-copy">
            <strong id="sidebar-user-name"><?= htmlspecialchars($gosterilen_ad) ?></strong>
            <small>Teknik Servis Personeli</small>
          </span>
          <span class="profile-more">···</span>
        </button>

        <div class="profile-dropdown" id="profile-dropdown">
          <a href="profil.php" data-page="profil">👤 Vardiya & Profilim</a>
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
            <span>Personel Paneli</span>
            <span class="crumb-divider">/</span>
            <strong id="breadcrumb-current"><?= htmlspecialchars($aktif_bilgi['baslik']) ?></strong>
          </div>
        </div>

        <div class="topbar-actions">
          <button class="btn btn-soft btn-sm pwa-topbar-btn" id="pwa-install-btn" data-pwa-install-btn type="button" hidden title="Uygulamayı Cihaza Kur">
            📲 <span>Uygulamayı Kur</span>
          </button>
          <div class="date-pill"><span><?= htmlspecialchars(personelTarihFormatla()) ?></span></div>
          <a class="icon-btn" href="personel_paneli.php?sayfa=<?= urlencode($aktif_sayfa) ?>&dil_degistir=<?= aktifDil() === 'en' ? 'tr' : 'en' ?>" data-no-spa="true" title="Dili değiştir (TR / EN)" aria-label="Dili değiştir (TR / EN)" style="font-size:11.5px; font-weight:800; text-decoration:none;">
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
