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

if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_bolge'])) {
    header("Location: {$ana_panel_url}?sayfa=qr_merkezi");
    exit;
}

$mesaj = '';
$hata = '';

// YÖNETİCİ: YENİ QR KONUMU / HİZMET BÖLGESİ EKLEME
if ($norm_rol === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['qr_yeni_bolge_ekle'])) {
    $bina = trim($_POST['region_or_building'] ?? '');
    $kat_bolum = trim($_POST['floor_and_section'] ?? '');
    $adres = trim($_POST['address_details'] ?? '');
    $tel = trim($_POST['contact_phone'] ?? '');

    if ($bina === '') {
        $hata = "Lütfen bina, birim veya QR noktası adını girin.";
    } else {
        $db->prepare("INSERT INTO locations_units (region_or_building, floor_and_section, address_details, contact_phone, status) VALUES (:b, :k, :a, :t, 'Aktif')")
           ->execute([':b' => $bina, ':k' => $kat_bolum, ':a' => $adres, ':t' => $tel]);
        sistemLogla($db, 'QR Kod Merkezi', 'Yeni QR Noktası Eklendi', "{$bina} ({$kat_bolum}) için QR etiket noktası oluşturuldu.");
        $mesaj = "'{$bina}' için yeni QR bildirim noktası başarıyla oluşturuldu.";
    }
}

// YÖNETİCİ: QR KONUMU SİLME
if ($norm_rol === 'admin' && isset($_GET['sil_bolge'])) {
    $lid = (int) $_GET['sil_bolge'];
    if ($lid > 0) {
        $db->prepare("UPDATE arizalar SET location_id = NULL WHERE location_id = :id")->execute([':id' => $lid]);
        $db->prepare("UPDATE cihazlar SET location_id = NULL WHERE location_id = :id")->execute([':id' => $lid]);
        $db->prepare("DELETE FROM locations_units WHERE location_id = :id")->execute([':id' => $lid]);
        sistemLogla($db, 'QR Kod Merkezi', 'QR Noktası Silindi', "QR Bölge ID #{$lid} silindi.");
        $mesaj = "QR bildirim noktası sistemden kaldırıldı.";
    }
    if (!$is_partial) {
        header("Location: admin.php?sayfa=qr_merkezi");
        exit;
    }
}

$lokasyonlar = $db->query("SELECT * FROM locations_units ORDER BY location_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$cihaz_qr_listesi = $db->query("
    SELECT c.*, l.region_or_building
    FROM cihazlar c
    LEFT JOIN locations_units l ON l.location_id = c.location_id
    WHERE c.durum != 'Kullanım Dışı'
    ORDER BY c.cihaz_id ASC
")->fetchAll(PDO::FETCH_ASSOC);
$toplam_qr_nokta = count($lokasyonlar);
$toplam_cihaz_qr = count($cihaz_qr_listesi);
$qr_bagli_ariza = 0;
try {
    $qr_bagli_ariza = (int) $db->query("SELECT COUNT(*) FROM arizalar WHERE (location_id IS NOT NULL AND location_id > 0) OR (asset_id IS NOT NULL AND asset_id > 0)")->fetchColumn();
} catch (PDOException $e) {
    $qr_bagli_ariza = 0;
}

$protokol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$dizin = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
$temel_url = "{$protokol}://{$host}{$dizin}";
?>
<div class="view-wrapper" data-page-key="qr_merkezi">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> QR KOD & HIZLI BİLDİRİM MERKEZİ</p>
            <h1>QR Kod Etiket ve Hızlı Bildirim Merkezi</h1>
            <p>
                <?php if ($norm_rol === 'kullanici'): ?>
                    Bulunduğunuz bina veya odadaki QR kodu kamerayla okutun ya da aşağıdaki konum kartlarından tek tıkla hızlı arıza kaydı başlatın.
                <?php else: ?>
                    Bina, kat, laboratuvar ve ortak alanlar için yazdırılabilir QR etiketleri üretin, indirin ve hızlı arıza bildirim noktalarını yönetin.
                <?php endif; ?>
            </p>
        </div>
        <div class="page-header-actions">
            <?php if ($norm_rol !== 'kullanici' && $toplam_qr_nokta > 0): ?>
                <a href="qr_etiket.php?all=1" target="_blank" data-no-spa="true" class="btn btn-primary">
                    🖨️ Tüm QR Etiketleri Yazdır (<?= $toplam_qr_nokta ?>)
                </a>
            <?php elseif ($norm_rol === 'kullanici'): ?>
                <a href="kullanici_paneli.php?sayfa=yeni_ariza" data-page="yeni_ariza" class="btn btn-soft">
                    📝 Standart Form ile Bildir
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>
    <?php if ($hata !== ''): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>

    <!-- ÖZET İSTATİSTİK KARTLARI -->
    <section class="stats-grid-3" aria-label="QR merkezi özeti">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Aktif QR Bildirim Noktası</span>
                <span class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 19h2v2h-2zM19 14h2v2h-2z"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $toplam_qr_nokta ?></div>
            <div class="stat-foot"><span class="badge badge-blue">Hazır</span><span>bina ve birim etiketi</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Konum Eşleşmeli Kayıtlar</span>
                <span class="stat-icon icon-emerald">
                    <svg viewBox="0 0 24 24"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                </span>
            </div>
            <div class="stat-value"><?= $qr_bagli_ariza ?></div>
            <div class="stat-foot"><span class="badge badge-emerald">Otomatik Konum</span><span>hızlı arıza kaydı</span></div>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Mobil Kamera & Etiket Desteği</span>
                <span class="stat-icon icon-violet">
                    <svg viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                </span>
            </div>
            <div class="stat-value">7/24</div>
            <div class="stat-foot"><span class="badge badge-violet">A4 / Etiket</span><span>kamera ile anında tarama</span></div>
        </article>
    </section>

    <!-- KAMERA VE GÖRSEL İLE CANLI QR TARAMA KARTI -->
    <section class="surface-card" data-qr-scanner-root>
        <div class="card-header card-header-bordered" style="flex-wrap: wrap; gap: 12px;">
            <div>
                <h2>📷 Kamera veya Fotoğraf ile QR Kod Okut</h2>
                <p>Duvara veya cihaza yapıştırılmış QR etiketi telefon/bilgisayar kameranızla okutun ya da QR fotoğrafını yükleyin.</p>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <button type="button" class="btn btn-primary btn-sm" data-qr-start-cam>📷 Kamerayla QR Tara</button>
                <button type="button" class="btn btn-danger btn-sm" data-qr-stop-cam hidden>⏹ Kamerayı Kapat</button>
                <label class="btn btn-soft btn-sm" style="cursor: pointer; margin: 0;">
                    🖼️ QR Görseli Yükle
                    <input type="file" accept="image/*" data-qr-image-input style="display: none;">
                </label>
            </div>
        </div>

        <div class="qr-scanner-stage" id="qr-scanner-stage" hidden>
            <video id="qr-scanner-video" playsinline muted></video>
            <div class="qr-scanner-hint">QR etiketi kamera çerçevesine yaklaştırın...</div>
        </div>

        <div id="qr-scanner-status" class="alert success" hidden style="margin-top: 12px; margin-bottom: 0;"></div>
    </section>

    <?php if ($norm_rol === 'admin'): ?>
        <!-- YÖNETİCİ: YENİ QR BİLDİRİM NOKTASI EKLEME FORMU -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>➕ Yeni QR Bildirim Noktası (Bina / Oda / Cihaz) Oluştur</h2>
                    <p>Eklediğiniz her konum için otomatik olarak taranabilir QR kod ve yazdırılabilir duvar afişi üretilir.</p>
                </div>
            </div>

            <form action="qr_merkezi.php" method="POST" data-spa-form>
                <input type="hidden" name="qr_yeni_bolge_ekle" value="1">
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Bina / Bölge / Birim Adı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="region_or_building" placeholder="Örn: E Blok — Mühendislik Laboratuvarı" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kat / Oda / Cihaz Noktası</label>
                        <input type="text" class="form-control" name="floor_and_section" placeholder="Örn: Kat 2 · Oda 204 / Projeksiyon">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Açık Konum / Yerleşke Detayı</label>
                        <input type="text" class="form-control" name="address_details" placeholder="Örn: Merkez Kampüs Kuzey Kanadı">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Dahili / İletişim Telefonu</label>
                        <input type="tel" class="form-control" name="contact_phone" placeholder="Örn: 0212 555 01 09">
                    </div>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-emerald">＋ QR Noktasını Oluştur</button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <!-- TÜM QR ETİKET KARTLARI LİSTESİ -->
    <section class="surface-card">
        <div class="card-header card-header-bordered">
            <div class="card-title-group">
                <h2>📱 Kayıtlı Bina ve Birim QR Etiketleri</h2>
                <span class="count-pill"><?= $toplam_qr_nokta ?> QR Etiket</span>
            </div>
        </div>

        <?php if ($toplam_qr_nokta > 0): ?>
            <div class="qr-cards-grid">
                <?php foreach ($lokasyonlar as $lok):
                    $lid = (int) $lok['location_id'];
                    $qr_hedef = "{$temel_url}/kullanici_paneli.php?sayfa=yeni_ariza&qr_loc={$lid}";
                    $qr_img = "https://api.qrserver.com/v1/create-qr-code/?size=200x200&margin=6&data=" . urlencode($qr_hedef);
                ?>
                    <article class="qr-location-card">
                        <div class="qr-card-top">
                            <span class="badge badge-blue">QR #<?= $lid ?></span>
                            <span class="badge badge-emerald"><?= htmlspecialchars($lok['status'] ?: 'Aktif') ?></span>
                        </div>

                        <div class="qr-preview-box">
                            <img
                                src="<?= htmlspecialchars($qr_img) ?>"
                                alt="QR — <?= htmlspecialchars($lok['region_or_building']) ?>"
                                data-qr-img
                                data-qr-seed="<?= htmlspecialchars($qr_hedef) ?>"
                                loading="lazy"
                            >
                        </div>

                        <div class="qr-card-body">
                            <h3><?= htmlspecialchars($lok['region_or_building']) ?></h3>
                            <p class="qr-card-sub">📍 <?= htmlspecialchars($lok['floor_and_section'] ?: 'Genel Hizmet Noktası') ?></p>
                            <?php if (!empty($lok['contact_phone'])): ?>
                                <p class="qr-card-meta">☎️ <?= htmlspecialchars($lok['contact_phone']) ?></p>
                            <?php endif; ?>
                        </div>

                        <div class="qr-card-actions">
                            <?php if ($norm_rol === 'kullanici'): ?>
                                <a href="kullanici_paneli.php?sayfa=yeni_ariza&qr_loc=<?= $lid ?>" data-page="yeni_ariza" class="btn btn-primary btn-sm" style="flex: 1 1 100%;">
                                    ⚡ Bu Konumda Arıza Bildir →
                                </a>
                                <a href="qr_etiket.php?location_id=<?= $lid ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm" style="flex: 1;">
                                    📱 QR Gör
                                </a>
                                <button type="button" class="btn btn-secondary btn-sm" data-copy-qr-url="<?= htmlspecialchars($qr_hedef) ?>" style="flex: 1;">
                                    🔗 Kopyala
                                </button>
                            <?php else: ?>
                                <a href="qr_etiket.php?location_id=<?= $lid ?>" target="_blank" data-no-spa="true" class="btn btn-primary btn-sm" style="flex: 1 1 100%;">
                                    🖨️ QR Etiketi Aç / Yazdır
                                </a>
                                <button type="button" class="btn btn-soft btn-sm" data-copy-qr-url="<?= htmlspecialchars($qr_hedef) ?>" style="flex: 1;">
                                    🔗 Linki Kopyala
                                </button>
                                <?php if ($norm_rol === 'admin'): ?>
                                    <a href="qr_merkezi.php?sil_bolge=<?= $lid ?>" class="btn btn-danger btn-sm" data-spa-link data-confirm="Bu QR bildirim noktasını silmek istediğinize emin misiniz?">
                                        Sil
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">📱</div>
                <strong>Henüz QR bildirim noktası bulunmuyor</strong>
                <p>Yukarıdaki formu kullanarak ilk bina veya oda QR noktanızı oluşturabilirsiniz.</p>
            </div>
        <?php endif; ?>
    </section>

    <!-- CİHAZ BAZLI QR ETİKET KARTLARI -->
    <section class="surface-card">
        <div class="card-header card-header-bordered">
            <div class="card-title-group">
                <h2>🖥️ Cihaz QR Etiketleri</h2>
                <span class="count-pill"><?= $toplam_cihaz_qr ?> Cihaz QR</span>
            </div>
            <?php if ($norm_rol !== 'kullanici'): ?>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="cihaz_envanteri.php" data-page="cihaz_envanteri" class="btn btn-secondary btn-sm">🖥️ Envanteri Yönet</a>
                    <?php if ($toplam_cihaz_qr > 0): ?>
                        <a href="qr_etiket.php?all_assets=1" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">🖨️ Tüm Cihaz QR Etiketleri (<?= $toplam_cihaz_qr ?>)</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($toplam_cihaz_qr > 0): ?>
            <div class="qr-cards-grid">
                <?php foreach ($cihaz_qr_listesi as $ch_qr):
                    $aid = (int) $ch_qr['cihaz_id'];
                    $cihaz_hedef = "{$temel_url}/kullanici_paneli.php?sayfa=yeni_ariza&qr_asset={$aid}";
                    $cihaz_img = "https://api.qrserver.com/v1/create-qr-code/?size=200x200&margin=6&data=" . urlencode($cihaz_hedef);
                    $gar_qr = garantiDurumuGetir($ch_qr['garanti_bitis'] ?? null);
                ?>
                    <article class="qr-location-card">
                        <div class="qr-card-top">
                            <span class="badge badge-blue"><?= htmlspecialchars($ch_qr['cihaz_kodu']) ?></span>
                            <span class="badge <?= $gar_qr['sinif'] ?>"><?= htmlspecialchars($gar_qr['etiket']) ?></span>
                        </div>

                        <div class="qr-preview-box">
                            <img
                                src="<?= htmlspecialchars($cihaz_img) ?>"
                                alt="QR — <?= htmlspecialchars($ch_qr['cihaz_adi']) ?>"
                                data-qr-img
                                data-qr-seed="<?= htmlspecialchars($cihaz_hedef) ?>"
                                loading="lazy"
                            >
                        </div>

                        <div class="qr-card-body">
                            <h3><?= htmlspecialchars($ch_qr['cihaz_adi']) ?></h3>
                            <p class="qr-card-sub">📍 <?= htmlspecialchars((($ch_qr['region_or_building'] ?? '') ?: 'Genel Merkez') . (!empty($ch_qr['detay_konum']) ? ' · ' . $ch_qr['detay_konum'] : '')) ?></p>
                            <?php if (!empty($ch_qr['marka_model'])): ?>
                                <p class="qr-card-meta">⚙️ <?= htmlspecialchars($ch_qr['marka_model']) ?></p>
                            <?php endif; ?>
                        </div>

                        <div class="qr-card-actions">
                            <?php if ($norm_rol === 'kullanici'): ?>
                                <a href="kullanici_paneli.php?sayfa=yeni_ariza&qr_asset=<?= $aid ?>" data-page="yeni_ariza" class="btn btn-primary btn-sm" style="flex: 1 1 100%;">
                                    ⚡ Bu Cihazda Arıza Bildir →
                                </a>
                                <a href="qr_etiket.php?asset_id=<?= $aid ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm" style="flex: 1;">
                                    📱 QR Gör
                                </a>
                                <button type="button" class="btn btn-secondary btn-sm" data-copy-qr-url="<?= htmlspecialchars($cihaz_hedef) ?>" style="flex: 1;">
                                    🔗 Kopyala
                                </button>
                            <?php else: ?>
                                <a href="qr_etiket.php?asset_id=<?= $aid ?>" target="_blank" data-no-spa="true" class="btn btn-primary btn-sm" style="flex: 1 1 100%;">
                                    🖨️ Cihaz QR Etiketi Aç / Yazdır
                                </a>
                                <a href="cihaz_envanteri.php?detay_id=<?= $aid ?>" data-page="cihaz_envanteri" class="btn btn-soft btn-sm" style="flex: 1;">
                                    📊 Cihaz Sicili
                                </a>
                                <button type="button" class="btn btn-secondary btn-sm" data-copy-qr-url="<?= htmlspecialchars($cihaz_hedef) ?>" style="flex: 1;">
                                    🔗 Kopyala
                                </button>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">🖥️</div>
                <strong>Henüz aktif cihaz bulunmuyor</strong>
                <p>Cihaz Envanteri modülünden yeni cihaz tanımlayabilirsiniz.</p>
            </div>
        <?php endif; ?>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — QR Kod ve Konum Yönetimi</span>
        <span>Etiketler A4 veya termal yazıcılarla doğrudan yazdırılabilir.</span>
    </footer>
</div>
