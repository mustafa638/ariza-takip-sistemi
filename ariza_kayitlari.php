<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: admin.php?sayfa=ariza_kayitlari");
    exit;
}

$sorgu = $db->query("
    SELECT a.*, p.ad_soyad AS personel_ad, p.kullanici_adi AS personel_kadi,
           c.cihaz_kodu, c.cihaz_adi
    FROM arizalar a
    LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
    LEFT JOIN cihazlar c ON c.cihaz_id = a.asset_id
    ORDER BY a.id DESC
");
$kayitlar = $sorgu ? $sorgu->fetchAll(PDO::FETCH_ASSOC) : [];

try {
    $kat_sorgu = $db->query("SELECT * FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC");
    $kategoriler_filtre = $kat_sorgu ? $kat_sorgu->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (PDOException $e) {
    $kategoriler_filtre = [];
}

$toplam_sayi = count($kayitlar);
$bekleyen_sayi = 0;
foreach ($kayitlar as $k) {
    if (!in_array(($k['durum'] ?? 'Beklemede'), ['Çözüldü', 'İptal Edildi'], true)) {
        $bekleyen_sayi++;
    }
}
?>
<div class="view-wrapper" data-page-key="ariza_kayitlari" data-count-total="<?= $toplam_sayi ?>" data-count-pending="<?= $bekleyen_sayi ?>">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> KAYIT ARŞİVİ & SERVİS FORMLARI</p>
            <h1>Tüm Arıza Kayıtları</h1>
            <p>Geçmiş ve aktif tüm arıza bildirimlerini, atanan personelleri ve PDF teknik servis formlarını görüntüleyin.</p>
        </div>
        <div class="page-header-actions">
            <a href="bekleyen_isler.php" data-page="bekleyen_isler" class="btn btn-secondary">Atama Yönetimi (<?= $bekleyen_sayi ?>)</a>
            <button type="button" class="btn btn-primary" data-open-ticket-modal>＋ Yeni Arıza Kaydı</button>
        </div>
    </div>

    <section class="surface-card table-card" data-filterable-table>
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>Servis Kayıt Listesi</h2>
                <span class="count-pill" data-table-count><?= $toplam_sayi ?> kayıt</span>
            </div>
        </div>

        <div class="table-toolbar">
            <label class="search-input-wrap">
                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" data-table-search placeholder="ID, başlık, müşteri, personel veya konum ara..." aria-label="Kayıtlarda ara">
            </label>
            <div class="filter-group">
                <label class="filter-pill">
                    <span>Durum:</span>
                    <select data-table-status aria-label="Duruma göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <option value="Beklemede">Beklemede</option>
                        <option value="Atandı">Atandı</option>
                        <option value="İşlemde">İşlemde</option>
                        <option value="Parça Bekleniyor">Parça Bekleniyor</option>
                        <option value="Çözüldü">Çözüldü</option>
                        <option value="İptal Edildi">İptal Edildi</option>
                    </select>
                </label>
                <label class="filter-pill">
                    <span>Kategori:</span>
                    <select data-table-category aria-label="Kategoriye göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <?php foreach ($kategoriler_filtre as $kat): ?>
                            <option value="<?= htmlspecialchars($kat['kategori_adi']) ?>"><?= htmlspecialchars($kat['kategori_adi']) ?></option>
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
                        <th>ARIZA KAYDI</th>
                        <th>KATEGORİ</th>
                        <th>ÖNCELİK</th>
                        <th>MÜŞTERİ & KONUM</th>
                        <th>ATANAN PERSONEL</th>
                        <th>TARİH</th>
                        <th>DURUM</th>
                        <th style="text-align: right;">SERVİS FORMU</th>
                    </tr>
                </thead>
                <tbody data-table-body>
                    <?php foreach ($kayitlar as $satir):
                        $baslik = $satir['title'] ?? ($satir['baslik'] ?? 'Başlıksız');
                        $kategori = $satir['category'] ?? ($satir['kategori'] ?? '-');
                        $oncelik = $satir['priority'] ?? ($satir['oncelik'] ?? 'Normal');
                        $sahip = $satir['requester'] ?? ($satir['talep_sahibi'] ?? 'Bilinmiyor');
                        $konum = ($satir['location'] ?? '') ?: '-';
                        $durum = $satir['durum'] ?? 'Beklemede';
                        $personel_isim = ($satir['personel_ad'] ?? '') ?: (($satir['personel_kadi'] ?? '') ?: 'Atanmadı');

                        $tarih_ham = $satir['tarih'] ?? ($satir['created_at'] ?? null);
                        $tarih = $tarih_ham ? date('d.m.Y H:i', strtotime($tarih_ham)) : date('d.m.Y');

                        $badge_class = 'badge-amber';
                        if ($durum === 'Çözüldü') $badge_class = 'badge-emerald';
                        elseif ($durum === 'İşlemde') $badge_class = 'badge-violet';
                        elseif ($durum === 'Atandı') $badge_class = 'badge-blue';
                        elseif ($durum === 'Parça Bekleniyor' || $durum === 'İptal Edildi') $badge_class = 'badge-rose';

                        $prio_class = 'prio-normal';
                        if ($oncelik === 'Kritik' || $oncelik === 'Acil') $prio_class = 'prio-kritik';
                        elseif ($oncelik === 'Yüksek') $prio_class = 'prio-yuksek';
                        elseif ($oncelik === 'Düşük') $prio_class = 'prio-dusuk';

                        $sla_bilgi = slaEtiketiGetir($satir['due_date'] ?? null, $durum);
                    ?>
                        <tr class="<?= $sla_bilgi['asildi'] ? 'sla-breach-row' : '' ?>" data-row-status="<?= htmlspecialchars($durum) ?>" data-row-category="<?= htmlspecialchars($kategori) ?>">
                            <td>
                                <div class="ticket-cell-main">
                                    <span class="ticket-id">#<?= (int) $satir['id'] ?></span>
                                    <span class="ticket-title"><?= htmlspecialchars($baslik) ?></span>
                                </div>
                            </td>
                            <td><span class="category-chip"><?= htmlspecialchars($kategori) ?></span></td>
                            <td><span class="priority-tag <?= $prio_class ?>"><span class="priority-dot"></span><?= htmlspecialchars($oncelik) ?></span></td>
                            <td>
                                <div><?= htmlspecialchars($sahip) ?></div>
                                <div class="ticket-sub">📍 <?= htmlspecialchars($konum) ?></div>
                                <?php if (!empty($satir['cihaz_kodu'])): ?>
                                    <div class="ticket-sub" style="margin-top:2px;">
                                        <a href="cihaz_envanteri.php?detay_id=<?= (int) $satir['asset_id'] ?>" data-page="cihaz_envanteri" style="color:inherit; text-decoration:underline;">
                                            🖥️ <?= htmlspecialchars($satir['cihaz_kodu'] . ' · ' . $satir['cihaz_adi']) ?>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($personel_isim) ?></td>
                            <td class="ticket-sub">
                                <div><?= $tarih ?></div>
                                <div style="margin-top:4px;"><span class="badge <?= $sla_bilgi['sinif'] ?>"><?= htmlspecialchars($sla_bilgi['etiket']) ?></span></div>
                            </td>
                            <td><span class="badge <?= $badge_class ?>"><?= htmlspecialchars($durum) ?></span></td>
                            <td style="text-align: right;">
                                <a href="servis_formu.php?id=<?= (int) $satir['id'] ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📄 PDF Form</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="empty-state" data-table-empty <?= $toplam_sayi > 0 ? 'hidden' : '' ?>>
                <div class="empty-state-icon">⌕</div>
                <strong>Eşleşen arıza kaydı bulunamadı</strong>
                <p>Arama terimini değiştirebilir veya yeni bir servis kaydı oluşturabilirsiniz.</p>
            </div>
        </div>

        <div class="table-footer">
            <span data-table-summary><?= $toplam_sayi ?> kayıttan <?= $toplam_sayi ?> tanesi gösteriliyor</span>
            <span>Servis formları yeni sekmede A4 PDF formatında açılır</span>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Kayıt ve Arşiv Yönetimi</span>
        <span>Tüm kayıtlar gerçek zamanlı veritabanı ile senkronizedir.</span>
    </footer>
</div>
