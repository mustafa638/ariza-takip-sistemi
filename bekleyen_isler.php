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
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: admin.php?sayfa=bekleyen_isler");
    exit;
}

$mesaj = '';

// PERSONEL ATAMA, ÖNCELİK BELİRLEME VE DURUM / İPTAL GÜNCELLEME (Tablo 5 & Tablo 15)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['atama_ve_durum_kaydet'])) {
    $ariza_id = (int) ($_POST['ariza_id'] ?? 0);

    // Mevcut kaydı çek (Formda gönderilmeyen alanların üzerine NULL yazılmasını önle)
    $mevcut_s = $db->prepare("SELECT customer_id, requester, title, category, location, assigned_staff_id, priority, durum, assigned_at, started_at, resolved_at, work_started_at, work_seconds FROM arizalar WHERE id = :id LIMIT 1");
    $mevcut_s->execute([':id' => $ariza_id]);
    $mevcut_row = $mevcut_s->fetch(PDO::FETCH_ASSOC) ?: [];

    if (array_key_exists('assigned_staff_id', $_POST)) {
        $staff_uid = !empty($_POST['assigned_staff_id']) ? (int) $_POST['assigned_staff_id'] : null;
    } else {
        $staff_uid = !empty($mevcut_row['assigned_staff_id']) ? (int) $mevcut_row['assigned_staff_id'] : null;
    }
    $oncelik = $_POST['priority'] ?? ($mevcut_row['priority'] ?? 'Normal');
    $yeni_durum = $_POST['yeni_durum'] ?? ($mevcut_row['durum'] ?? 'Beklemede');
    $hedef_tarih = !empty($_POST['due_date']) ? $_POST['due_date'] . ' 17:30:00' : null;
    $admin_notu = trim($_POST['admin_note'] ?? '');

    // Personel seçildiyse ve durum hala 'Beklemede' ise otomatik 'Atandı' yap
    if ($staff_uid && $yeni_durum === 'Beklemede') {
        $yeni_durum = 'Atandı';
    }

    $simdi_dt = date('Y-m-d H:i:s');
    $yeni_assigned_at = ($staff_uid && empty($mevcut_row['assigned_at'])) ? $simdi_dt : ($mevcut_row['assigned_at'] ?? null);
    if ($staff_uid && $staff_uid !== (int) ($mevcut_row['assigned_staff_id'] ?? 0)) {
        $yeni_assigned_at = $simdi_dt;
    }
    $yeni_started_at = (in_array($yeni_durum, ['İşlemde', 'Parça Bekleniyor'], true) && empty($mevcut_row['started_at']))
        ? $simdi_dt
        : ($mevcut_row['started_at'] ?? null);
    $yeni_resolved_at = ($yeni_durum === 'Çözüldü')
        ? (($mevcut_row['resolved_at'] ?? null) ?: $simdi_dt)
        : null;

    // Kayıt kapatılıyorsa açık kalmış kronometreyi durdurup işçilik süresine ekle
    $yeni_work_started = $mevcut_row['work_started_at'] ?? null;
    $yeni_work_seconds = (int) ($mevcut_row['work_seconds'] ?? 0);
    if (in_array($yeni_durum, ['Çözüldü', 'İptal Edildi'], true) && !empty($yeni_work_started)) {
        $bas_ts = strtotime((string) $yeni_work_started);
        if ($bas_ts && $bas_ts <= time()) {
            $yeni_work_seconds += (time() - $bas_ts);
        }
        $yeni_work_started = null;
    }

    $iptal_nedeni = ($yeni_durum === 'İptal Edildi') ? ($admin_notu ?: 'Yönetici tarafından iptal edildi') : null;

    $guncelle = $db->prepare("
        UPDATE arizalar
        SET assigned_staff_id = :sid,
            priority = :onc,
            durum = :durum,
            due_date = COALESCE(:due, due_date),
            cancel_reason = COALESCE(:iptal, cancel_reason),
            assigned_at = :as_at,
            started_at = :st_at,
            resolved_at = :rs_at,
            work_started_at = :wk_st,
            work_seconds = :wk_sec
        WHERE id = :id
    ");
    $guncelle->execute([
        ':sid'    => $staff_uid,
        ':onc'    => $oncelik,
        ':durum'  => $yeni_durum,
        ':due'    => $hedef_tarih,
        ':iptal'  => $iptal_nedeni,
        ':as_at'  => $yeni_assigned_at,
        ':st_at'  => $yeni_started_at,
        ':rs_at'  => $yeni_resolved_at,
        ':wk_st'  => $yeni_work_started,
        ':wk_sec' => $yeni_work_seconds,
        ':id'     => $ariza_id
    ]);

    if (in_array($oncelik, ['Acil', 'Kritik'], true) && $oncelik !== ($mevcut_row['priority'] ?? '')) {
        webhookBildirimiGonder(
            $db,
            "Öncelik {$oncelik} Seviyesine Yükseltildi",
            ($mevcut_row['title'] ?? 'Arıza') . ' · Konum: ' . (($mevcut_row['location'] ?? '') ?: '-'),
            $oncelik,
            $ariza_id
        );
    }

    if ($staff_uid) {
        $db->prepare("INSERT INTO fault_assignments (ticket_id, staff_id, assigned_by_admin_id, priority_level, admin_note, due_date) VALUES (:tid, :sid, :aid, :onc, :not, :due)")
           ->execute([
               ':tid' => $ariza_id,
               ':sid' => $staff_uid,
               ':aid' => $_SESSION['user_id'] ?? null,
               ':onc' => $oncelik,
               ':not' => $admin_notu,
               ':due' => $hedef_tarih
           ]);
        sohbetKanaliniHazirla($db, $ariza_id);
        if ($staff_uid !== (int) ($mevcut_row['assigned_staff_id'] ?? 0)) {
            bildirimGonder(
                $db,
                $staff_uid,
                "Size Yeni Arıza Atandı (#{$ariza_id})",
                ($mevcut_row['title'] ?? 'Arıza Kaydı') . " — Öncelik: {$oncelik}",
                'atama',
                'gorevlerim',
                $ariza_id
            );
        }
    }

    // Müşteriye durum / atama bildirimi gönder
    $musteri_bilgi = musteriBilgisiGetir($db, array_merge($mevcut_row, ['id' => $ariza_id]));
    if (!empty($musteri_bilgi['id'])) {
        bildirimGonder(
            $db,
            (int) $musteri_bilgi['id'],
            "Arıza #{$ariza_id} Güncellendi",
            "Kaydınızın durumu \"{$yeni_durum}\" olarak güncellendi.",
            'durum',
            'kayitlarim',
            $ariza_id
        );
    }

    sistemLogla($db, 'Atama & İş Emirleri', 'Atama / Durum Güncellendi', "Arıza #{$ariza_id} -> Durum: {$yeni_durum}, Öncelik: {$oncelik}" . ($staff_uid ? ", Personel ID: {$staff_uid}" : ''));

    if (!$is_partial) {
        header("Location: admin.php?sayfa=bekleyen_isler");
        exit;
    }

    $mesaj = "Arıza #{$ariza_id} kaydı başarıyla güncellendi (Durum: {$yeni_durum}).";
}

// Aktif (çözülmemiş ve iptal edilmemiş) arızaları çek
$sorgu = $db->query("
    SELECT a.*, p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi,
           c.cihaz_kodu, c.cihaz_adi, c.garanti_bitis
    FROM arizalar a
    LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
    LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
    WHERE a.durum NOT IN ('Çözüldü', 'İptal Edildi')
    ORDER BY FIELD(a.priority, 'Acil', 'Kritik', 'Yüksek', 'Normal', 'Düşük'), a.id DESC
");
$bekleyenler = $sorgu->fetchAll(PDO::FETCH_ASSOC);

// Görevlendirilebilecek teknik personeller
$personeller = $db->query("
    SELECT k.id, k.kullanici_adi, k.ad_soyad, ts.expertise_area, ts.is_available
    FROM kullanicilar k
    LEFT JOIN technical_staff ts ON ts.user_id = k.id
    WHERE LOWER(k.rol) IN ('personel', 'teknisyen')
    ORDER BY ts.is_available DESC, k.ad_soyad ASC
")->fetchAll(PDO::FETCH_ASSOC);

$toplam_ariza_sayisi = (int) $db->query("SELECT COUNT(*) FROM arizalar")->fetchColumn();
$atanmamis_sayisi = 0;
$islemde_sayisi = 0;
$sla_asilan_sayisi = 0;
foreach ($bekleyenler as $b) {
    if (empty($b['assigned_staff_id'])) $atanmamis_sayisi++;
    if (in_array($b['durum'] ?? '', ['Atandı', 'İşlemde', 'Parça Bekleniyor'], true)) $islemde_sayisi++;
    $sla_kontrol = slaEtiketiGetir($b['due_date'] ?? null, $b['durum'] ?? 'Beklemede');
    if ($sla_kontrol['asildi']) $sla_asilan_sayisi++;
}
?>
<div class="view-wrapper" data-page-key="bekleyen_isler" data-count-total="<?= $toplam_ariza_sayisi ?>" data-count-pending="<?= count($bekleyenler) ?>">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> ATAMA VE İŞ EMRİ YÖNETİMİ</p>
            <h1>Personel Atama & Bekleyen İşler</h1>
            <p>Açılan arıza kayıtlarını uzmanlık alanına göre teknik personele atayın, öncelik/hedef tarih belirleyin veya durumu güncelleyin.</p>
        </div>
        <div class="page-header-actions">
            <a href="personel_yonetimi.php" data-page="personel_yonetimi" class="btn btn-secondary">👥 Personel Kadrosu</a>
            <button type="button" class="btn btn-primary" data-open-ticket-modal>＋ Yeni Arıza Kaydı</button>
        </div>
    </div>

    <?php if (!empty($mesaj)): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>

    <section class="stats-grid">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Toplam Aktif İş Emri</span>
                <span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            </div>
            <div class="stat-value"><?= count($bekleyenler) ?></div>
            <div class="stat-foot"><span>Açık ve işlem gören tüm talepler</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Personel Ataması Bekleyen</span>
                <span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg></span>
            </div>
            <div class="stat-value"><?= $atanmamis_sayisi ?></div>
            <div class="stat-foot"><span>Henüz teknisyen eşleştirilmemiş</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Atanmış / Müdahalede</span>
                <span class="stat-icon icon-violet"><svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/></svg></span>
            </div>
            <div class="stat-value"><?= $islemde_sayisi ?></div>
            <div class="stat-foot"><span>Sahada işlem gören kayıtlar</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">SLA Süresi Aşılan</span>
                <span class="stat-icon icon-rose"><svg viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
            </div>
            <div class="stat-value" style="color: <?= $sla_asilan_sayisi > 0 ? 'var(--rose)' : 'var(--emerald)' ?>;"><?= $sla_asilan_sayisi ?></div>
            <div class="stat-foot"><span>Hedef süreyi geçen iş emirleri</span></div>
        </article>
    </section>

    <section class="surface-card table-card">
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>Atama ve Durum Kontrol Listesi</h2>
                <span class="count-pill"><?= count($bekleyenler) ?> aktif kayıt</span>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (count($bekleyenler) > 0): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ARIZA & KONUM</th>
                            <th>KATEGORİ & RANDEVU</th>
                            <th>MEVCUT DURUM</th>
                            <th>TEKNİK PERSONEL ATAMA · ÖNCELİK · HEDEF TARİH · DURUM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bekleyenler as $is):
                            $baslik = $is['title'] ?? ($is['baslik'] ?? 'Başlıksız');
                            $kategori = $is['category'] ?? ($is['kategori'] ?? '-');
                            $oncelik = $is['priority'] ?? ($is['oncelik'] ?? 'Normal');
                            $sahip = $is['requester'] ?? ($is['kullanici_adi'] ?? 'Bilinmiyor');
                            $konum = ($is['location'] ?? '') ?: '-';
                            $durum = $is['durum'] ?? 'Beklemede';
                            $atanan_id = (int) ($is['assigned_staff_id'] ?? 0);
                            $due_val = !empty($is['due_date']) ? date('Y-m-d', strtotime($is['due_date'])) : '';

                            $badge_class = 'badge-amber';
                            if ($durum === 'Atandı') $badge_class = 'badge-blue';
                            elseif ($durum === 'İşlemde') $badge_class = 'badge-violet';
                            elseif ($durum === 'Parça Bekleniyor') $badge_class = 'badge-rose';

                            $sla_bilgi = slaEtiketiGetir($is['due_date'] ?? null, $durum);
                        ?>
                            <tr class="<?= $sla_bilgi['asildi'] ? 'sla-breach-row' : '' ?>">
                                <td>
                                    <div class="ticket-cell-main" style="max-width: 260px; white-space: normal;">
                                        <span class="ticket-id">#<?= (int) $is['id'] ?> · <?= htmlspecialchars($sahip) ?></span>
                                        <span class="ticket-title"><?= htmlspecialchars($baslik) ?></span>
                                        <span class="ticket-sub">📍 <?= htmlspecialchars($konum) ?></span>
                                        <?php if (!empty($is['cihaz_kodu'])):
                                            $gar_is = garantiDurumuGetir($is['garanti_bitis'] ?? null);
                                        ?>
                                            <span class="ticket-sub">
                                                <a href="cihaz_envanteri.php?detay_id=<?= (int) $is['asset_id'] ?>" data-page="cihaz_envanteri" style="color:#60a5fa; text-decoration:none; font-weight:600;">
                                                    🖥️ <?= htmlspecialchars($is['cihaz_kodu'] . ' · ' . $is['cihaz_adi']) ?>
                                                </a>
                                            </span>
                                            <span style="margin-top:2px;"><span class="badge <?= $gar_is['sinif'] ?>"><?= htmlspecialchars($gar_is['etiket']) ?></span></span>
                                        <?php endif; ?>
                                        <?php if (!empty($is['photo_path'])): ?>
                                            <a href="<?= htmlspecialchars($is['photo_path']) ?>" target="_blank" data-no-spa="true" style="font-size:12px; color:#60a5fa; text-decoration:none;">📷 Arıza Fotoğrafını Gör</a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="category-chip"><?= htmlspecialchars($kategori) ?></span>
                                    <div style="margin-top:6px;">
                                        <span class="badge <?= $sla_bilgi['sinif'] ?>"><?= htmlspecialchars($sla_bilgi['etiket']) ?></span>
                                    </div>
                                    <?php if (!empty($is['available_date'])): ?>
                                        <div class="ticket-sub" style="margin-top:5px;">
                                            🗓️ <?= date('d.m.Y', strtotime($is['available_date'])) ?>
                                            <?= !empty($is['available_time_slot']) ? ' · ' . htmlspecialchars($is['available_time_slot']) : '' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $badge_class ?>"><?= htmlspecialchars($durum) ?></span>
                                    <?php if (!empty($is['auto_assigned'])): ?>
                                        <div style="margin-top:4px;"><span class="badge badge-blue">🤖 Oto-Atama</span></div>
                                    <?php endif; ?>
                                    <?php if (!empty($is['personel_ad']) || !empty($is['personel_kadi'])): ?>
                                        <div class="ticket-sub" style="margin-top:5px;">🛠️ <?= htmlspecialchars($is['personel_ad'] ?: $is['personel_kadi']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="POST" action="bekleyen_isler.php" class="assign-form-row" data-spa-form>
                                        <input type="hidden" name="atama_ve_durum_kaydet" value="1">
                                        <input type="hidden" name="ariza_id" value="<?= (int) $is['id'] ?>">

                                        <select name="assigned_staff_id" class="form-control" title="Teknik Personel Seçin" style="width: auto; min-width: 170px;">
                                            <option value="">— Personel Ata —</option>
                                            <?php foreach ($personeller as $pr):
                                                $pr_ad = ($pr['ad_soyad'] ?: $pr['kullanici_adi']) . ($pr['expertise_area'] ? " ({$pr['expertise_area']})" : '');
                                            ?>
                                                <option value="<?= (int) $pr['id'] ?>" <?= $atanan_id === (int) $pr['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($pr_ad) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>

                                        <select name="priority" class="form-control" title="Öncelik Seviyesi" style="width: auto;">
                                            <?php foreach (['Düşük', 'Normal', 'Yüksek', 'Acil'] as $op): ?>
                                                <option value="<?= $op ?>" <?= ($oncelik === $op || ($op === 'Acil' && $oncelik === 'Kritik')) ? 'selected' : '' ?>><?= $op ?></option>
                                            <?php endforeach; ?>
                                        </select>

                                        <input type="date" name="due_date" value="<?= htmlspecialchars($due_val) ?>" title="Hedef Çözüm Tarihi" class="form-control" style="width: 142px;">

                                        <select name="yeni_durum" class="form-control" title="Kayıt Durumu" style="width: auto;">
                                            <option value="Beklemede" <?= $durum === 'Beklemede' ? 'selected' : '' ?>>Beklemede</option>
                                            <option value="Atandı" <?= $durum === 'Atandı' ? 'selected' : '' ?>>Personel Atandı</option>
                                            <option value="İşlemde" <?= $durum === 'İşlemde' ? 'selected' : '' ?>>İşlemde</option>
                                            <option value="Parça Bekleniyor" <?= $durum === 'Parça Bekleniyor' ? 'selected' : '' ?>>Parça Bekleniyor</option>
                                            <option value="Çözüldü" <?= $durum === 'Çözüldü' ? 'selected' : '' ?>>Çözüldü (Kapat)</option>
                                            <option value="İptal Edildi">İptal Et</option>
                                        </select>

                                        <input type="text" name="admin_note" class="form-control" placeholder="Atama / iptal notu" style="width: 145px;">

                                        <button type="submit" class="btn btn-primary btn-sm">Kaydet</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🎉</div>
                    <strong>Tebrikler! Bekleyen iş bulunmuyor</strong>
                    <p>Şu anda bekleyen veya işlemde olan tüm arıza kayıtları tamamlandı.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Atama ve Operasyon Merkezi</span>
        <span>Personel atandığında müşteri–teknisyen 1'e 1 sohbet kanalı otomatik açılır.</span>
    </footer>
</div>
