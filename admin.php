<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

// Sadece Admin rolüne sahip yöneticiler erişebilir
if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

// Türkçe tarih formatlayıcı yardımcı
function turkceTarihFormatla(): string {
    $aylar = [
        1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan',
        5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos',
        9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'
    ];
    return date('j') . ' ' . $aylar[(int) date('n')] . ' ' . date('Y');
}

// "Diğer" kategorisi her zaman en sonda, kalanlar alfabetik sıralanır
try {
    $kat_sorgu = $db->query("SELECT * FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC");
    $canli_kategoriler = $kat_sorgu ? $kat_sorgu->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (PDOException $e) {
    $canli_kategoriler = [
        ['kategori_adi' => 'Bilgisayar'],
        ['kategori_adi' => 'Yazıcı'],
        ['kategori_adi' => 'Ağ / İnternet'],
        ['kategori_adi' => 'Klima'],
        ['kategori_adi' => 'Diğer'],
    ];
}
if (empty($canli_kategoriler)) {
    $canli_kategoriler = [
        ['kategori_adi' => 'Bilgisayar'],
        ['kategori_adi' => 'Yazıcı'],
        ['kategori_adi' => 'Ağ / İnternet'],
        ['kategori_adi' => 'Klima'],
        ['kategori_adi' => 'Diğer'],
    ];
}

// GENEL BAKIŞ GÖRÜNÜMÜ OLUŞTURUCU
function genelBakisGorunumuOlustur(PDO $db, array $canli_kategoriler): string {
    $sorgu = $db->query("SELECT * FROM arizalar ORDER BY id DESC");
    $kayitlar = $sorgu ? $sorgu->fetchAll(PDO::FETCH_ASSOC) : [];

    $toplam = count($kayitlar);
    $beklemede = 0;
    $islemde = 0;
    $cozuldu = 0;

    // Son 7 gün grafiği için tarih kovaları
    $gun_isimleri = ['Paz', 'Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt'];
    $gunluk_sayac = [];
    $gunluk_etiket = [];
    for ($i = 6; $i >= 0; $i--) {
        $ts = strtotime("-{$i} days");
        $anahtar = date('Y-m-d', $ts);
        $gunluk_sayac[$anahtar] = 0;
        $gunluk_etiket[$anahtar] = $gun_isimleri[(int) date('w', $ts)];
    }

    $tarih_sutunu_var = false;
    foreach ($kayitlar as $k) {
        $d = $k['durum'] ?? 'Beklemede';
        if ($d === 'Çözüldü') $cozuldu++;
        elseif ($d === 'İşlemde' || $d === 'Parça Bekleniyor') $islemde++;
        elseif ($d !== 'İptal Edildi') $beklemede++;

        $ham_tarih = $k['tarih'] ?? ($k['created_at'] ?? null);
        if ($ham_tarih) {
            $tarih_sutunu_var = true;
            $gun_kodu = date('Y-m-d', strtotime($ham_tarih));
            if (isset($gunluk_sayac[$gun_kodu])) {
                $gunluk_sayac[$gun_kodu]++;
            }
        }
    }

    // Tabloda tarih sütunu yoksa mevcut kayıtları bugünün aktivitesinde göster
    $bugun_kodu = date('Y-m-d');
    if (!$tarih_sutunu_var && $toplam > 0) {
        $gunluk_sayac[$bugun_kodu] = $toplam;
    }

    $haftalik_toplam = array_sum($gunluk_sayac);
    $maks_gunluk = max(4, ...array_values($gunluk_sayac));

    // Donut grafiği açıları
    $donut_payda = $beklemede + $islemde + $cozuldu;
    if ($donut_payda > 0) {
        $deg_beklemede = round(($beklemede / $donut_payda) * 360, 1);
        $deg_islemde = $deg_beklemede + round(($islemde / $donut_payda) * 360, 1);
        $donut_bg = "conic-gradient(#f59e0b 0deg {$deg_beklemede}deg, #8b5cf6 {$deg_beklemede}deg {$deg_islemde}deg, #10b981 {$deg_islemde}deg 360deg)";
    } else {
        $donut_bg = "conic-gradient(var(--border-subtle) 0deg 360deg)";
    }

    $aktif_toplam = $beklemede + $islemde;
    $son_kayitlar = array_slice($kayitlar, 0, 10);

    $mevcut_admin_u = aktifKullaniciGetir($db);

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="dashboard" data-count-total="<?= $toplam ?>" data-count-pending="<?= $aktif_toplam ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> SERVİS MERKEZİ · <?= htmlspecialchars(mb_strtoupper(turkceTarihFormatla(), 'UTF-8')) ?></p>
                <h1>Genel Bakış</h1>
                <p>Servis operasyonlarınızın anlık durumunu, haftalık yoğunluğu ve son arıza kayıtlarını takip edin.</p>
            </div>
            <div class="page-header-actions">
                <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-soft">
                    <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 19h2v2h-2zM19 14h2v2h-2z"/></svg>
                    QR Kod Merkezi
                </a>
                <button type="button" class="btn btn-primary" data-open-ticket-modal>
                    <svg viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Yeni Arıza Kaydı
                </button>
            </div>
        </div>

        <?php if (hesapIletisimEksikMi($mevcut_admin_u)): ?>
            <div class="alert error" style="justify-content: space-between; flex-wrap: wrap;">
                <span>⚠️ Hesabınızda zorunlu e-posta adresi veya telefon numarası eksik. Lütfen profil bilgilerinizi tamamlayın.</span>
                <a href="profil.php" data-page="profil" class="btn btn-secondary btn-sm">Profilimi Güncelle →</a>
            </div>
        <?php endif; ?>

        <section class="stats-grid" aria-label="Arıza özeti">
            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Toplam Kayıt</span>
                    <span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></span>
                </div>
                <div class="stat-value"><?= $toplam ?></div>
                <div class="stat-foot"><span class="badge badge-blue">Tüm Zamanlar</span><span>kayıtlı iş emri</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Bekleyen Kayıtlar</span>
                    <span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
                </div>
                <div class="stat-value"><?= $beklemede ?></div>
                <div class="stat-foot"><span class="badge badge-amber">Takipte</span><span>çözüm bekliyor</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">İşlemde</span>
                    <span class="stat-icon icon-violet"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></span>
                </div>
                <div class="stat-value"><?= $islemde ?></div>
                <div class="stat-foot"><span class="badge badge-violet">Müdahale</span><span>üzerinde çalışılıyor</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Çözülen</span>
                    <span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                </div>
                <div class="stat-value"><?= $cozuldu ?></div>
                <div class="stat-foot"><span class="badge badge-emerald">Tamamlandı</span><span>başarıyla kapatıldı</span></div>
            </article>
        </section>

        <section class="overview-grid">
            <article class="surface-card">
                <div class="card-header">
                    <div>
                        <h2>Arıza Aktivitesi</h2>
                        <p>Son 7 gündeki kayıt yoğunluğu</p>
                    </div>
                    <span class="count-pill">Son 7 Gün</span>
                </div>
                <div class="chart-summary-row">
                    <strong><?= $haftalik_toplam ?></strong>
                    <span>kayıt son 7 gün içinde işlendi</span>
                </div>
                <div class="bar-chart-area" aria-label="Haftalık arıza aktivite grafiği">
                    <?php foreach ($gunluk_sayac as $tarih_kodu => $adet):
                        $yukseklik = max(6, round(($adet / $maks_gunluk) * 100));
                        $bugun_mu = ($tarih_kodu === $bugun_kodu);
                    ?>
                        <div class="bar-col <?= $bugun_mu ? 'is-today' : '' ?>" title="<?= $adet ?> kayıt">
                            <div class="bar-track">
                                <div class="bar-fill" style="height: <?= $yukseklik ?>%;"></div>
                            </div>
                            <span class="bar-label"><?= htmlspecialchars($gunluk_etiket[$tarih_kodu]) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </article>

            <article class="surface-card">
                <div class="card-header">
                    <div>
                        <h2>Kayıt Durum Dağılımı</h2>
                        <p>Canlı operasyon oranları</p>
                    </div>
                </div>
                <div class="donut-wrap">
                    <div class="donut-ring" style="background: <?= $donut_bg ?>;">
                        <div class="donut-center">
                            <strong><?= $toplam ?></strong>
                            <span>Toplam</span>
                        </div>
                    </div>
                    <div class="donut-legend">
                        <div class="legend-item">
                            <span class="legend-label"><i class="legend-dot" style="background: #f59e0b;"></i>Bekleyen</span>
                            <strong><?= $beklemede ?></strong>
                        </div>
                        <div class="legend-item">
                            <span class="legend-label"><i class="legend-dot" style="background: #8b5cf6;"></i>İşlemde</span>
                            <strong><?= $islemde ?></strong>
                        </div>
                        <div class="legend-item">
                            <span class="legend-label"><i class="legend-dot" style="background: #10b981;"></i>Çözüldü</span>
                            <strong><?= $cozuldu ?></strong>
                        </div>
                    </div>
                </div>
            </article>
        </section>

        <section class="surface-card table-card" data-filterable-table>
            <div class="table-card-head">
                <div class="card-title-group">
                    <h2>Son Arıza Kayıtları</h2>
                    <span class="count-pill" data-table-count><?= count($son_kayitlar) ?> kayıt</span>
                </div>
                <a href="ariza_kayitlari.php" data-page="ariza_kayitlari" class="btn btn-soft btn-sm">Tüm Kayıtları Gör →</a>
            </div>

            <div class="table-toolbar">
                <label class="search-input-wrap">
                    <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" data-table-search placeholder="Kayıtlarda hızlı ara..." aria-label="Arıza kayıtlarında ara">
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
                            <?php foreach ($canli_kategoriler as $kat): ?>
                                <option value="<?= htmlspecialchars($kat['kategori_adi']) ?>"><?= htmlspecialchars($kat['kategori_adi']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="btn btn-secondary btn-sm" data-table-reset title="Filtreleri sıfırla">Sıfırla</button>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ARIZA KAYDI</th>
                            <th>KATEGORİ</th>
                            <th>ÖNCELİK</th>
                            <th>TALEP EDEN</th>
                            <th>TARİH</th>
                            <th>DURUM</th>
                        </tr>
                    </thead>
                    <tbody data-table-body>
                        <?php foreach ($son_kayitlar as $satir):
                            $baslik = $satir['title'] ?? ($satir['baslik'] ?? 'Başlıksız');
                            $kategori = $satir['category'] ?? ($satir['kategori'] ?? '-');
                            $oncelik = $satir['priority'] ?? ($satir['oncelik'] ?? 'Normal');
                            $sahip = $satir['requester'] ?? ($satir['talep_sahibi'] ?? 'Bilinmiyor');
                            $durum = $satir['durum'] ?? 'Beklemede';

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
                        ?>
                            <tr data-row-status="<?= htmlspecialchars($durum) ?>" data-row-category="<?= htmlspecialchars($kategori) ?>">
                                <td>
                                    <div class="ticket-cell-main">
                                        <span class="ticket-id">#<?= (int) $satir['id'] ?></span>
                                        <span class="ticket-title"><?= htmlspecialchars($baslik) ?></span>
                                    </div>
                                </td>
                                <td><span class="category-chip"><?= htmlspecialchars($kategori) ?></span></td>
                                <td><span class="priority-tag <?= $prio_class ?>"><span class="priority-dot"></span><?= htmlspecialchars($oncelik) ?></span></td>
                                <td><?= htmlspecialchars($sahip) ?></td>
                                <td class="ticket-sub"><?= $tarih ?></td>
                                <td><span class="badge <?= $badge_class ?>"><?= htmlspecialchars($durum) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <div class="empty-state" data-table-empty <?= count($son_kayitlar) > 0 ? 'hidden' : '' ?>>
                    <div class="empty-state-icon">⌕</div>
                    <strong>Kayıt bulunamadı</strong>
                    <p>Arama kriterlerinize uygun kayıt yok veya henüz arıza eklenmedi.</p>
                    <button type="button" class="btn btn-soft btn-sm" data-open-ticket-modal>Yeni Kayıt Oluştur</button>
                </div>
            </div>

            <div class="table-footer">
                <span data-table-summary><?= count($son_kayitlar) ?> kayıttan <?= count($son_kayitlar) ?> tanesi gösteriliyor</span>
                <span>Son eklenen 10 kayıt listelenmektedir</span>
            </div>
        </section>

        <footer class="workspace-footer">
            <span>© <?= date('Y') ?> ServisMasası — Teknik Operasyon Platformu</span>
            <span>Operasyonlarınızı hızlandırır ve kolaylaştırır.</span>
        </footer>
    </div>
    <?php
    return ob_get_clean();
}

// TEKNİSYENLER GÖRÜNÜMÜ OLUŞTURUCU
function teknisyenlerGorunumuOlustur(PDO $db): string {
    $sorgu = $db->query("SELECT * FROM arizalar ORDER BY id DESC");
    $tum_kayitlar = $sorgu ? $sorgu->fetchAll(PDO::FETCH_ASSOC) : [];

    $toplam = count($tum_kayitlar);
    $cozulen = 0;
    $kritik_yuksek = 0;
    $aktif_gorevler = [];

    foreach ($tum_kayitlar as $k) {
        $durum = $k['durum'] ?? 'Beklemede';
        $oncelik = $k['priority'] ?? ($k['oncelik'] ?? 'Normal');
        if ($durum === 'Çözüldü') {
            $cozulen++;
        } elseif ($durum !== 'İptal Edildi') {
            $aktif_gorevler[] = $k;
            if ($oncelik === 'Kritik' || $oncelik === 'Acil' || $oncelik === 'Yüksek') {
                $kritik_yuksek++;
            }
        }
    }

    $aktif_sayi = count($aktif_gorevler);
    $secili = $aktif_gorevler[0] ?? null;
    $saat_dilimleri = ['09:00', '10:30', '13:30', '15:00', '16:30'];

    ob_start();
    ?>
    <div class="view-wrapper" data-page-key="technicians" data-count-total="<?= $toplam ?>" data-count-pending="<?= $aktif_sayi ?>">
        <div class="page-header">
            <div class="page-header-copy">
                <p class="eyebrow"><span class="live-dot"></span> SAHA VE SERVİS EKİBİ · <?= htmlspecialchars(mb_strtoupper(turkceTarihFormatla(), 'UTF-8')) ?></p>
                <h1>Teknisyen Operasyonları</h1>
                <p>Aktif iş yükünü inceleyin, görev detaylarını görüntüleyin ve müdahale durumlarını yönetin.</p>
            </div>
            <div class="page-header-actions">
                <a href="bekleyen_isler.php" data-page="bekleyen_isler" class="btn btn-secondary">Tüm Bekleyen İşler (<?= $aktif_sayi ?>)</a>
                <button type="button" class="btn btn-primary" data-open-ticket-modal>
                    <svg viewBox="0 0 24 24"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Yeni Görev Kaydı
                </button>
            </div>
        </div>

        <section class="stats-grid" aria-label="Teknisyen özeti">
            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Toplam İş Emri</span>
                    <span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></span>
                </div>
                <div class="stat-value"><?= $toplam ?></div>
                <div class="stat-foot"><span>Servise düşen tüm görevler</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Tamamlanan</span>
                    <span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                </div>
                <div class="stat-value"><?= $cozulen ?></div>
                <div class="stat-foot"><span class="badge badge-emerald">Çözüldü</span><span>kapatılan görevler</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Aktif Görevler</span>
                    <span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
                </div>
                <div class="stat-value"><?= $aktif_sayi ?></div>
                <div class="stat-foot"><span class="badge badge-amber">Açık</span><span>müdahale kuyruğunda</span></div>
            </article>

            <article class="stat-card">
                <div class="stat-top">
                    <span class="stat-label">Kritik & Yüksek</span>
                    <span class="stat-icon icon-rose"><svg viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                </div>
                <div class="stat-value"><?= $kritik_yuksek ?></div>
                <div class="stat-foot"><span class="badge badge-rose">Öncelikli</span><span>acil müdahale bekleyen</span></div>
            </article>
        </section>

        <section class="surface-card table-card">
            <div class="table-card-head">
                <div class="card-title-group">
                    <h2>Aktif Görev Listesi</h2>
                    <span class="count-pill"><?= $aktif_sayi ?> görev</span>
                </div>
                <a href="ariza_kayitlari.php" data-page="ariza_kayitlari" class="btn btn-soft btn-sm">Tüm Kayıtları Gör →</a>
            </div>

            <div class="table-responsive">
                <?php if ($aktif_sayi > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>KAYIT NO</th>
                                <th>ARIZA BAŞLIĞI</th>
                                <th>KONUM</th>
                                <th>DURUM</th>
                                <th>ÖNCELİK</th>
                                <th style="text-align: right;">DETAY</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($aktif_gorevler as $idx => $g):
                                $g_id = (int) $g['id'];
                                $g_baslik = $g['title'] ?? ($g['baslik'] ?? 'Başlıksız');
                                $g_kategori = $g['category'] ?? ($g['kategori'] ?? '-');
                                $g_oncelik = $g['priority'] ?? ($g['oncelik'] ?? 'Normal');
                                $g_sahip = $g['requester'] ?? ($g['talep_sahibi'] ?? 'Bilinmiyor');
                                $g_konum = ($g['location'] ?? '') ?: 'Konum belirtilmedi';
                                $g_durum = $g['durum'] ?? 'Beklemede';
                                $g_aciklama = ($g['description'] ?? '') ?: 'Bu arıza kaydı için ek açıklama girilmemiş.';
                                $g_tarih_ham = $g['tarih'] ?? ($g['created_at'] ?? null);
                                $g_tarih = $g_tarih_ham ? date('d.m.Y H:i', strtotime($g_tarih_ham)) : date('d.m.Y');

                                $badge_class = ($g_durum === 'İşlemde') ? 'badge-violet' : 'badge-amber';
                                $prio_class = 'prio-normal';
                                if ($g_oncelik === 'Kritik') $prio_class = 'prio-kritik';
                                elseif ($g_oncelik === 'Yüksek') $prio_class = 'prio-yuksek';
                                elseif ($g_oncelik === 'Düşük') $prio_class = 'prio-dusuk';

                                $gorev_json = json_encode([
                                    'id' => $g_id,
                                    'title' => $g_baslik,
                                    'category' => $g_kategori,
                                    'priority' => $g_oncelik,
                                    'requester' => $g_sahip,
                                    'location' => $g_konum,
                                    'status' => $g_durum,
                                    'date' => $g_tarih,
                                    'description' => $g_aciklama
                                ], JSON_UNESCAPED_UNICODE);
                            ?>
                                <tr class="<?= $idx === 0 ? 'is-selected' : '' ?>" data-tech-select="<?= htmlspecialchars($gorev_json) ?>" style="cursor: pointer;">
                                    <td><span class="ticket-id">#<?= $g_id ?></span></td>
                                    <td><strong><?= htmlspecialchars($g_baslik) ?></strong></td>
                                    <td class="ticket-sub"><?= htmlspecialchars($g_konum) ?></td>
                                    <td><span class="badge <?= $badge_class ?>"><?= htmlspecialchars($g_durum) ?></span></td>
                                    <td><span class="priority-tag <?= $prio_class ?>"><span class="priority-dot"></span><?= htmlspecialchars($g_oncelik) ?></span></td>
                                    <td style="text-align: right;">
                                        <button type="button" class="btn btn-soft btn-sm">İncele →</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">✓</div>
                        <strong>Aktif görev bulunmuyor</strong>
                        <p>Yeni bir arıza kaydı açıldığında görev listesinde otomatik olarak görüntülenecektir.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="tech-lower-grid">
            <article class="surface-card">
                <div class="card-header card-header-bordered">
                    <div>
                        <h2>Arıza Detay İnceleyici</h2>
                        <p>Listeden seçilen görevin kapsamlı bilgileri ve hızlı durum yönetimi</p>
                    </div>
                </div>

                <div id="tech-detail-body">
                    <?php if ($secili):
                        $s_id = (int) $secili['id'];
                        $s_baslik = $secili['title'] ?? ($secili['baslik'] ?? 'Başlıksız');
                        $s_kategori = $secili['category'] ?? ($secili['kategori'] ?? '-');
                        $s_oncelik = $secili['priority'] ?? ($secili['oncelik'] ?? 'Normal');
                        $s_sahip = $secili['requester'] ?? ($secili['talep_sahibi'] ?? 'Bilinmiyor');
                        $s_konum = ($secili['location'] ?? '') ?: 'Konum belirtilmedi';
                        $s_durum = $secili['durum'] ?? 'Beklemede';
                        $s_aciklama = ($secili['description'] ?? '') ?: 'Bu arıza kaydı için ek açıklama girilmemiş.';
                        $s_tarih_ham = $secili['tarih'] ?? ($secili['created_at'] ?? null);
                        $s_tarih = $s_tarih_ham ? date('d.m.Y H:i', strtotime($s_tarih_ham)) : date('d.m.Y');
                    ?>
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
                            <div>
                                <span class="ticket-id">#<?= $s_id ?> · <?= htmlspecialchars($s_kategori) ?></span>
                                <h3 style="margin:4px 0 0; font-size:18px; font-family:var(--font-display);"><?= htmlspecialchars($s_baslik) ?></h3>
                            </div>
                            <span class="badge <?= $s_durum === 'İşlemde' ? 'badge-violet' : 'badge-amber' ?>"><?= htmlspecialchars($s_durum) ?></span>
                        </div>

                        <div class="detail-meta-grid">
                            <div class="detail-meta-item"><small>Talep Sahibi</small><span><?= htmlspecialchars($s_sahip) ?></span></div>
                            <div class="detail-meta-item"><small>Konum</small><span><?= htmlspecialchars($s_konum) ?></span></div>
                            <div class="detail-meta-item"><small>Öncelik</small><span><?= htmlspecialchars($s_oncelik) ?></span></div>
                            <div class="detail-meta-item"><small>Kayıt Tarihi</small><span><?= $s_tarih ?></span></div>
                        </div>

                        <div class="detail-desc-box"><?= nl2br(htmlspecialchars($s_aciklama)) ?></div>

                        <form method="POST" action="bekleyen_isler.php" class="inline-status-form" data-spa-form data-stay-on-page="technicians" style="width:100%; justify-content:flex-end;">
                            <input type="hidden" name="atama_ve_durum_kaydet" value="1">
                            <input type="hidden" name="ariza_id" value="<?= $s_id ?>">
                            <input type="hidden" name="priority" value="<?= htmlspecialchars($s_oncelik) ?>">
                            <select name="yeni_durum" aria-label="Durum seçin">
                                <option value="Beklemede" <?= $s_durum === 'Beklemede' ? 'selected' : '' ?>>Beklemede</option>
                                <option value="İşlemde" <?= $s_durum === 'İşlemde' ? 'selected' : '' ?>>İşlemde</option>
                                <option value="Çözüldü">Çözüldü (Kapat)</option>
                            </select>
                            <button type="submit" class="btn btn-primary btn-sm">Durumu Güncelle →</button>
                        </form>
                    <?php else: ?>
                        <div class="empty-state" style="padding: 24px 0;">
                            <p style="margin: 0;">İncelenecek aktif görev bulunmuyor.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </article>

            <article class="surface-card">
                <div class="card-header card-header-bordered">
                    <div>
                        <h2>Günlük Operasyon Planı</h2>
                        <p><?= htmlspecialchars(turkceTarihFormatla()) ?> tarihli iş akışı</p>
                    </div>
                </div>

                <?php if ($aktif_sayi > 0): ?>
                    <div class="schedule-list">
                        <?php foreach (array_slice($aktif_gorevler, 0, 5) as $i => $pl):
                            $pl_baslik = $pl['title'] ?? ($pl['baslik'] ?? 'Başlıksız');
                            $pl_durum = $pl['durum'] ?? 'Beklemede';
                            $pl_badge = ($pl_durum === 'İşlemde') ? 'badge-violet' : 'badge-amber';
                        ?>
                            <div class="schedule-row">
                                <time><?= $saat_dilimleri[$i] ?? '17:00' ?></time>
                                <span class="schedule-dot"></span>
                                <div class="schedule-info">
                                    <strong>#<?= (int) $pl['id'] ?> — <?= htmlspecialchars($pl_baslik) ?></strong>
                                    <small><?= htmlspecialchars(($pl['location'] ?? '') ?: 'Genel Saha') ?></small>
                                </div>
                                <span class="badge <?= $pl_badge ?>"><?= htmlspecialchars($pl_durum) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state" style="padding: 24px 0;">
                        <p style="margin: 0;">Bugün için planlanmış açık görev bulunmuyor.</p>
                    </div>
                <?php endif; ?>
            </article>
        </section>

        <div class="cta-banner">
            <div class="cta-banner-copy">
                <strong>Teknik Destek ve Yönetici Masası</strong>
                <span>Saha operasyonları sırasında ek yetki veya destek gerektiğinde doğrudan ulaşabilirsiniz.</span>
            </div>
            <a href="destek.php" data-page="destek" class="btn btn-primary">Destek Ekibine Ulaş →</a>
        </div>

        <footer class="workspace-footer">
            <span>© <?= date('Y') ?> ServisMasası — Teknisyen Operasyonları</span>
            <span>Görev durumları tüm panellerle anlık senkronize çalışır.</span>
        </footer>
    </div>
    <?php
    return ob_get_clean();
}

// Dış PHP modüllerini güvenli izole kapsamda çalıştırıp HTML çıktısını alan yardımcı
function hariciSayfaGorunumuGetir(string $dosya, PDO $db): string {
    if (!defined('SERVIS_PANEL_ICINDE')) {
        define('SERVIS_PANEL_ICINDE', true);
    }
    ob_start();
    include __DIR__ . '/' . $dosya;
    return ob_get_clean();
}

// Sayfa tanımları
$sayfa_haritasi = [
    'dashboard'         => ['baslik' => dilCevir('Genel Bakış'),                  'url' => 'admin.php?sayfa=dashboard&partial=1',    'dosya' => null],
    'ariza_kayitlari'   => ['baslik' => dilCevir('Tüm Arıza Kayıtları'),          'url' => 'ariza_kayitlari.php?partial=1',          'dosya' => 'ariza_kayitlari.php'],
    'bekleyen_isler'    => ['baslik' => dilCevir('Atama & Bekleyen İşler'),       'url' => 'bekleyen_isler.php?partial=1',           'dosya' => 'bekleyen_isler.php'],
    'personel_yonetimi' => ['baslik' => dilCevir('Teknik Personel & Şifreler'),   'url' => 'personel_yonetimi.php?partial=1',        'dosya' => 'personel_yonetimi.php'],
    'malzeme_talepleri'   => ['baslik' => dilCevir('Malzeme Talepleri & Duyurular'),'url' => 'malzeme_talepleri.php?partial=1',        'dosya' => 'malzeme_talepleri.php'],
    'cihaz_envanteri'     => ['baslik' => dilCevir('Cihaz Envanteri'),              'url' => 'cihaz_envanteri.php?partial=1',          'dosya' => 'cihaz_envanteri.php'],
    'bakim_takvimi'       => ['baslik' => dilCevir('Periyodik Bakım & Saha Takvimi'),'url' => 'bakim_takvimi.php?partial=1',           'dosya' => 'bakim_takvimi.php'],
    'qr_merkezi'          => ['baslik' => dilCevir('QR Kod Merkezi'),               'url' => 'qr_merkezi.php?partial=1',               'dosya' => 'qr_merkezi.php'],
    'mesajlasma'        => ['baslik' => dilCevir('1\'e 1 Mesajlaşma'),            'url' => 'admin.php?sayfa=mesajlasma&partial=1',   'dosya' => 'mesajlasma.php'],
    'raporlar'          => ['baslik' => dilCevir('Raporlar'),                     'url' => 'raporlar.php?partial=1',                 'dosya' => 'raporlar.php'],
    'sistem_loglari'    => ['baslik' => dilCevir('Genel Sistem Logları'),         'url' => 'sistem_loglari.php?partial=1',           'dosya' => 'sistem_loglari.php'],
    'technicians'       => ['baslik' => dilCevir('Operasyon İzleme'),             'url' => 'admin.php?sayfa=technicians&partial=1',  'dosya' => null],
    'destek'            => ['baslik' => dilCevir('Destek Ekibine Ulaş'),          'url' => 'destek.php?partial=1',                   'dosya' => 'destek.php'],
    'profil'            => ['baslik' => dilCevir('Profilim'),                     'url' => 'profil.php?partial=1',                   'dosya' => 'profil.php'],
    'ayarlar'           => ['baslik' => dilCevir('Kategoriler, Bölgeler & Ayarlar'), 'url' => 'ayarlar.php?partial=1',               'dosya' => 'ayarlar.php'],
    'bildirimler'       => ['baslik' => dilCevir('Bildirim Tercihleri'),          'url' => 'bildirimler.php?partial=1',              'dosya' => 'bildirimler.php'],
];

$aktif_sayfa = isset($_GET['sayfa'], $sayfa_haritasi[$_GET['sayfa']]) ? $_GET['sayfa'] : 'dashboard';
$aktif_bilgi = $sayfa_haritasi[$aktif_sayfa];

// AJAX kısmi görünüm isteği (Sekme değiştiğinde yalnızca sağ içerik döner)
$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1');
if ($is_partial) {
    if ($aktif_sayfa === 'technicians') {
        echo teknisyenlerGorunumuOlustur($db);
    } elseif ($aktif_bilgi['dosya']) {
        echo hariciSayfaGorunumuGetir($aktif_bilgi['dosya'], $db);
    } else {
        echo genelBakisGorunumuOlustur($db, $canli_kategoriler);
    }
    exit;
}

// AKTİF KULLANICININ BİLGİLERİNİ VE MENÜ SAYAÇLARINI ÇEKELİM
$kullanici_adi = $_SESSION['kullanici_adi'] ?? '';
$sorgu_kullanici = $db->prepare("SELECT * FROM kullanicilar WHERE kullanici_adi = :kadi");
$sorgu_kullanici->execute([':kadi' => $kullanici_adi]);
$aktif_kullanici = $sorgu_kullanici->fetch(PDO::FETCH_ASSOC);

$mevcut_resim = $aktif_kullanici['profil_resmi'] ?? 'default';
$gosterilen_ad = ($aktif_kullanici['ad_soyad'] ?? '') ?: $kullanici_adi;

if ($mevcut_resim == 'default' || empty($mevcut_resim)) {
    $avatar_url = "https://ui-avatars.com/api/?name=" . urlencode($gosterilen_ad) . "&background=3b82f6&color=fff&size=150&font-size=0.4";
} else {
    $avatar_url = "uploads/" . $mevcut_resim;
}

varsayilanCihazlariHazirla($db);
varsayilanPeriyodikBakimlariHazirla($db);
$nav_toplam_ariza = (int) $db->query("SELECT COUNT(*) FROM arizalar")->fetchColumn();
$nav_bekleyen_ariza = (int) $db->query("SELECT COUNT(*) FROM arizalar WHERE durum NOT IN ('Çözüldü', 'İptal Edildi')")->fetchColumn();
$nav_malzeme_bekleyen = (int) $db->query("SELECT COUNT(*) FROM technical_interventions WHERE part_request_status = 'Beklemede'")->fetchColumn();
$nav_cihaz_sayi = (int) $db->query("SELECT COUNT(*) FROM cihazlar")->fetchColumn();
$nav_bakim_yaklasan = (int) $db->query("SELECT COUNT(*) FROM periyodik_bakimlar WHERE durum = 'Aktif' AND sonraki_bakim_tarihi <= '" . date('Y-m-d', strtotime('+7 days')) . "'")->fetchColumn();
$canli_cihazlar = $db->query("SELECT cihaz_id, cihaz_kodu, cihaz_adi, kategori, marka_model, location_id, detay_konum FROM cihazlar WHERE durum != 'Kullanım Dışı' ORDER BY cihaz_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// İlk açılışta sağ panelin içeriğini doğrudan hazırla
if ($aktif_sayfa === 'technicians') {
    $ilk_icerik_html = teknisyenlerGorunumuOlustur($db);
} elseif ($aktif_bilgi['dosya']) {
    $ilk_icerik_html = hariciSayfaGorunumuGetir($aktif_bilgi['dosya'], $db);
} else {
    $ilk_icerik_html = genelBakisGorunumuOlustur($db, $canli_kategoriler);
}
?>
<!doctype html>
<html lang="tr" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#091020">
  <meta name="description" content="Teknik servis arıza ve iş emri takip paneli">
  <link rel="manifest" href="manifest.json">
  <link rel="icon" type="image/svg+xml" href="assets/img/pwa-icon.svg">
  <title><?= htmlspecialchars($aktif_bilgi['baslik']) ?> — Servis Masası</title>
  <script>
    (function() {
      var kayitliTema = localStorage.getItem('temaPref');
      if (kayitliTema === 'light' || kayitliTema === 'dark') {
        document.documentElement.setAttribute('data-theme', kayitliTema);
      }
    })();
  </script>
  <link rel="stylesheet" href="assets/css/panel.css?v=<?= filemtime(__DIR__ . '/assets/css/panel.css') ?>">
  <script>
    window.SERVIS_CONFIG = {
      dil: <?= json_encode(aktifDil()) ?>,
      aktifSayfa: <?= json_encode($aktif_sayfa) ?>,
      sayfaHaritasi: <?= json_encode($sayfa_haritasi, JSON_UNESCAPED_UNICODE) ?>
    };
  </script>
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>" defer></script>
</head>
<body>
  <div class="sidebar-backdrop" id="sidebar-backdrop"></div>

  <div class="app-shell">
    <!-- SABİT SOL MENÜ (SIDEBAR) -->
    <aside class="sidebar" id="sidebar" aria-label="Yan menü">
      <a class="brand" href="admin.php" data-page="dashboard" aria-label="ServisMasası ana sayfa">
        <span class="brand-mark">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg>
        </span>
        <span class="brand-copy">
          <strong>servis<span>masası</span></strong>
          <small>TEKNİK OPERASYON</small>
        </span>
      </a>

      <div class="workspace-label">ÇALIŞMA ALANI</div>
      <nav class="main-nav" aria-label="Ana menü">
        <a class="nav-link<?= $aktif_sayfa === 'dashboard' ? ' active' : '' ?>" href="admin.php" data-page="dashboard">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/></svg>
          <span>Genel Bakış</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'bekleyen_isler' ? ' active' : '' ?>" href="bekleyen_isler.php" data-page="bekleyen_isler">
          <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          <span>Atama & Bekleyen</span>
          <span class="nav-badge badge-warn" id="nav-count-pending"><?= $nav_bekleyen_ariza ?></span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'ariza_kayitlari' ? ' active' : '' ?>" href="ariza_kayitlari.php" data-page="ariza_kayitlari">
          <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
          <span>Arıza Kayıtları</span>
          <span class="nav-badge" id="nav-count-all"><?= $nav_toplam_ariza ?></span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'personel_yonetimi' ? ' active' : '' ?>" href="personel_yonetimi.php" data-page="personel_yonetimi">
          <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
          <span>Personel & Şifreler</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'malzeme_talepleri' ? ' active' : '' ?>" href="malzeme_talepleri.php" data-page="malzeme_talepleri">
          <svg viewBox="0 0 24 24"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
          <span>Malzeme & Duyuru</span>
          <?php if ($nav_malzeme_bekleyen > 0): ?>
            <span class="nav-badge badge-warn"><?= $nav_malzeme_bekleyen ?></span>
          <?php endif; ?>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'cihaz_envanteri' ? ' active' : '' ?>" href="cihaz_envanteri.php" data-page="cihaz_envanteri">
          <svg viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
          <span>Cihaz Envanteri</span>
          <span class="nav-badge"><?= $nav_cihaz_sayi ?></span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'bakim_takvimi' ? ' active' : '' ?>" href="bakim_takvimi.php" data-page="bakim_takvimi">
          <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          <span>Bakım & Saha Takvimi</span>
          <?php if ($nav_bakim_yaklasan > 0): ?>
            <span class="nav-badge badge-warn"><?= $nav_bakim_yaklasan ?></span>
          <?php endif; ?>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'qr_merkezi' ? ' active' : '' ?>" href="qr_merkezi.php" data-page="qr_merkezi">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 19h2v2h-2zM19 14h2v2h-2z"/></svg>
          <span>QR Kod Merkezi</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'mesajlasma' ? ' active' : '' ?>" href="mesajlasma.php" data-page="mesajlasma">
          <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
          <span>1'e 1 Mesajlaşma</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'raporlar' ? ' active' : '' ?>" href="raporlar.php" data-page="raporlar">
          <svg viewBox="0 0 24 24"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
          <span>Raporlar</span>
        </a>
        <a class="nav-link<?= $aktif_sayfa === 'sistem_loglari' ? ' active' : '' ?>" href="sistem_loglari.php" data-page="sistem_loglari">
          <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          <span>Genel Loglar</span>
        </a>
      </nav>

      <div class="sidebar-bottom">
        <div class="sidebar-help">
          <div class="sidebar-help-top">
            <div class="help-icon">?</div>
            <strong>Yardıma mı ihtiyacınız var?</strong>
          </div>
          <p>Teknik destek ekibimiz sorularınız için her zaman hazır.</p>
          <a href="destek.php" data-page="destek" class="<?= $aktif_sayfa === 'destek' ? 'active-sublink' : '' ?>">Destek ekibine ulaş <span>→</span></a>
        </div>

        <button class="profile-button" id="profile-menu-btn" type="button" aria-label="Kullanıcı menüsü">
          <img id="sidebar-avatar" src="<?= htmlspecialchars($avatar_url) ?>" alt="Profil">
          <span class="profile-copy">
            <strong id="sidebar-user-name"><?= htmlspecialchars($gosterilen_ad) ?></strong>
            <small>Servis Yöneticisi</small>
          </span>
          <span class="profile-more">···</span>
        </button>

        <div class="profile-dropdown" id="profile-dropdown">
          <a href="profil.php" data-page="profil" class="<?= $aktif_sayfa === 'profil' ? 'active-sublink' : '' ?>">
            <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            Profilime Git
          </a>
          <a href="ayarlar.php" data-page="ayarlar" class="<?= $aktif_sayfa === 'ayarlar' ? 'active-sublink' : '' ?>">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
            Sistem Ayarları
          </a>
          <a href="bildirimler.php" data-page="bildirimler" class="<?= $aktif_sayfa === 'bildirimler' ? 'active-sublink' : '' ?>">
            <svg viewBox="0 0 24 24"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
            Bildirim Tercihleri
          </a>
          <div class="divider"></div>
          <a href="cikis.php" class="logout">
            <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            Çıkış Yap
          </a>
        </div>
      </div>
    </aside>

    <!-- SAĞ DİNAMİK ÇALIŞMA ALANI -->
    <main class="main-content">
      <header class="topbar">
        <div class="topbar-left">
          <button class="mobile-menu-btn" id="mobile-menu-btn" type="button" aria-label="Menüyü aç">
            <svg viewBox="0 0 24 24"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
          </button>
          <div class="breadcrumbs">
            <span>Çalışma Alanı</span>
            <span class="crumb-divider">/</span>
            <strong id="breadcrumb-current"><?= htmlspecialchars($aktif_bilgi['baslik']) ?></strong>
          </div>
        </div>

        <div class="topbar-actions">
          <button class="btn btn-soft btn-sm pwa-topbar-btn" id="pwa-install-btn" data-pwa-install-btn type="button" hidden title="Uygulamayı Cihaza Kur">
            📲 <span>Uygulamayı Kur</span>
          </button>

          <div class="date-pill">
            <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
            <span><?= htmlspecialchars(turkceTarihFormatla()) ?></span>
          </div>

          <a class="icon-btn" href="admin.php?sayfa=<?= urlencode($aktif_sayfa) ?>&dil_degistir=<?= aktifDil() === 'en' ? 'tr' : 'en' ?>" data-no-spa="true" title="Dili değiştir (TR / EN)" aria-label="Dili değiştir (TR / EN)" style="font-size:11.5px; font-weight:800; text-decoration:none;">
            <?= strtoupper(aktifDil()) ?>
          </a>

          <button class="icon-btn" id="theme-toggle-btn" type="button" title="Temayı değiştir (Koyu / Açık)" aria-label="Temayı değiştir">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>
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

          <img class="topbar-avatar" id="topbar-avatar" src="<?= htmlspecialchars($avatar_url) ?>" data-page="profil" title="Profilim" alt="Profil">
        </div>
      </header>

      <div class="workspace-content" id="workspace-content">
        <?= $ilk_icerik_html ?>
      </div>
    </main>
  </div>

  <!-- YENİ ARIZA KAYDI MODALI -->
  <div class="modal-backdrop" id="ticket-modal" hidden>
    <section class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modal-title">
      <div class="modal-head">
        <div>
          <span class="eyebrow" style="margin-bottom: 4px;">SERVİS TALEBİ</span>
          <h2 id="modal-title">Yeni Arıza Kaydı Oluştur</h2>
          <p>Arıza detaylarını girerek anında servis kuyruğuna ekleyin.</p>
        </div>
        <button id="close-modal-btn" class="modal-close-btn" type="button" aria-label="Pencereyi kapat">×</button>
      </div>

      <form id="yeni-kayit-formu" action="api/kaydet.php" method="POST">
        <div class="form-group">
          <label class="form-label">İlgili Cihaz (İsteğe Bağlı)</label>
          <select class="form-control" name="asset_id" data-asset-picker>
            <option value="">— Cihaz Seçilmedi (Genel Arıza) —</option>
            <?php foreach ($canli_cihazlar as $ch_m): ?>
              <option
                value="<?= (int) $ch_m['cihaz_id'] ?>"
                data-category="<?= htmlspecialchars($ch_m['kategori'] ?? '') ?>"
                data-loc-id="<?= (int) ($ch_m['location_id'] ?? 0) ?>"
                data-detay-konum="<?= htmlspecialchars($ch_m['detay_konum'] ?? '') ?>"
              >
                <?= htmlspecialchars($ch_m['cihaz_kodu'] . ' — ' . $ch_m['cihaz_adi'] . (!empty($ch_m['marka_model']) ? ' (' . $ch_m['marka_model'] . ')' : '')) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Arıza Başlığı <span class="req">*</span></label>
          <input class="form-control" name="title" required maxlength="90" placeholder="Örn. Muhasebe yazıcısı kağıt sıkıştırıyor">
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label">Kategori <span class="req">*</span></label>
            <select class="form-control" name="category" id="modal-category-select" required>
              <option value="">Kategori seçin</option>
              <?php foreach ($canli_kategoriler as $kat): ?>
                <option value="<?= htmlspecialchars($kat['kategori_adi']) ?>"><?= htmlspecialchars($kat['kategori_adi']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Öncelik Seviyesi <span class="req">*</span></label>
            <select class="form-control" name="priority" required>
              <option value="Normal">Normal</option>
              <option value="Düşük">Düşük</option>
              <option value="Yüksek">Yüksek</option>
              <option value="Kritik">Kritik</option>
            </select>
          </div>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label">Talep Sahibi <span class="req">*</span></label>
            <input class="form-control" name="requester" required maxlength="60" placeholder="Ad Soyad">
          </div>
          <div class="form-group">
            <label class="form-label">Konum / Birim</label>
            <input class="form-control" name="location" maxlength="60" placeholder="Örn. 2. Kat, İnsan Kaynakları">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Arıza Açıklaması</label>
          <textarea class="form-control" name="description" rows="3" maxlength="500" placeholder="Arıza hakkında ek teknik detaylar..."></textarea>
        </div>

        <div class="form-actions-end">
          <button class="btn btn-secondary" id="cancel-modal-btn" type="button">Vazgeç</button>
          <button class="btn btn-primary" type="submit">Kaydı Oluştur →</button>
        </div>
      </form>
    </section>
  </div>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>
</body>
</html>
