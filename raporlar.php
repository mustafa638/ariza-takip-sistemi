<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

$baslangic = trim($_REQUEST['baslangic'] ?? '');
$bitis = trim($_REQUEST['bitis'] ?? '');
if ($baslangic !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $baslangic)) $baslangic = '';
if ($bitis !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bitis)) $bitis = '';

$kosullar = [];
$paramlar = [];
if ($baslangic !== '') {
    $kosullar[] = "DATE(created_at) >= :bas";
    $paramlar[':bas'] = $baslangic;
}
if ($bitis !== '') {
    $kosullar[] = "DATE(created_at) <= :bit";
    $paramlar[':bit'] = $bitis;
}
$where_sql = count($kosullar) > 0 ? ('WHERE ' . implode(' AND ', $kosullar)) : '';

// --- EXCEL (CSV) ÇIKTISI ALMA İŞLEMİ (Tarih Filtreli) ---
if (isset($_GET['export']) && $_GET['export'] == 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $dosya_oneki = aktifDil() === 'en' ? 'Service_Desk_Report_' : 'Servis_Masasi_Raporu_';
    header('Content-Disposition: attachment; filename=' . $dosya_oneki . date('Y-m-d') . '.csv');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'w');
    if (aktifDil() === 'en') {
        fputcsv($output, array('ID', 'Title', 'Category', 'Priority', 'Requester', 'Status', 'Date'), ';');
    } else {
        fputcsv($output, array('ID', 'Baslik', 'Kategori', 'Oncelik', 'Talep Eden', 'Durum', 'Tarih'), ';');
    }

    $csv_sorgu = $db->prepare("SELECT * FROM arizalar {$where_sql} ORDER BY id DESC");
    $csv_sorgu->execute($paramlar);
    while ($satir = $csv_sorgu->fetch(PDO::FETCH_ASSOC)) {
        $baslik = $satir['title'] ?? ($satir['baslik'] ?? dilCevir('Başlıksız'));
        $kategori = dilCevir($satir['category'] ?? ($satir['kategori'] ?? '-'));
        $oncelik = dilCevir($satir['priority'] ?? ($satir['oncelik'] ?? 'Normal'));
        $sahip = $satir['requester'] ?? ($satir['talep_sahibi'] ?? '-');
        $durum = dilCevir($satir['durum'] ?? 'Beklemede');
        $tarih_ham = $satir['tarih'] ?? ($satir['created_at'] ?? null);
        $tarih = $tarih_ham ? date('d.m.Y H:i', strtotime($tarih_ham)) : date('d.m.Y');

        fputcsv($output, array($satir['id'], $baslik, $kategori, $oncelik, $sahip, $durum, $tarih), ';');
    }
    fclose($output);
    exit;
}

$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: admin.php?sayfa=raporlar");
    exit;
}

// --- İSTATİSTİK VERİLERİNİ ÇEKELİM ---
$veri_sorgu = $db->prepare("SELECT * FROM arizalar {$where_sql} ORDER BY id DESC");
$veri_sorgu->execute($paramlar);
$tum_kayitlar = $veri_sorgu->fetchAll(PDO::FETCH_ASSOC);

$toplam_ariza = count($tum_kayitlar);
$cozulen = 0;
$iptal_edilen = 0;
$kat_sayac = [];
$onc_sayac = [];

foreach ($tum_kayitlar as $k) {
    $durum = $k['durum'] ?? 'Beklemede';
    if ($durum === 'Çözüldü') {
        $cozulen++;
    } elseif ($durum === 'İptal Edildi') {
        $iptal_edilen++;
    }
    $kat_adi = ($k['category'] ?? ($k['kategori'] ?? '')) ?: 'Belirtilmemiş';
    $onc_adi = ($k['priority'] ?? ($k['oncelik'] ?? '')) ?: 'Normal';
    $kat_sayac[$kat_adi] = ($kat_sayac[$kat_adi] ?? 0) + 1;
    $onc_sayac[$onc_adi] = ($onc_sayac[$onc_adi] ?? 0) + 1;
}

arsort($kat_sayac);
$kat_ilk5 = array_slice($kat_sayac, 0, 5, true);
arsort($onc_sayac);

$bekleyen = max(0, $toplam_ariza - $cozulen - $iptal_edilen);
$gecerli_toplam = max(0, $toplam_ariza - $iptal_edilen);
$basari_orani = ($gecerli_toplam > 0) ? round(($cozulen / $gecerli_toplam) * 100) : 0;

// --- TEKNİSYEN PERFORMANS VE MÜŞTERİ MEMNUNİYET KARNESİ ---
$tarih_ek_a = '';
$perf_param = [];
if ($baslangic !== '') {
    $tarih_ek_a .= " AND DATE(a.created_at) >= :pbas";
    $perf_param[':pbas'] = $baslangic;
}
if ($bitis !== '') {
    $tarih_ek_a .= " AND DATE(a.created_at) <= :pbit";
    $perf_param[':pbit'] = $bitis;
}

$perf_sql = "
    SELECT k.id, k.kullanici_adi, k.ad_soyad, ts.expertise_area,
           COUNT(DISTINCT a.id) AS atanan_toplam,
           COUNT(DISTINCT CASE WHEN a.durum = 'Çözüldü' THEN a.id END) AS cozulen_toplam,
           AVG(sf.user_rating) AS ort_puan,
           AVG(CASE WHEN ti.completed_at IS NOT NULL AND a.created_at IS NOT NULL
                    THEN GREATEST(0.5, TIMESTAMPDIFF(MINUTE, a.created_at, ti.completed_at) / 60.0)
                    ELSE NULL END) AS ort_cozum_saat,
           COALESCE((SELECT SUM(a2.work_seconds) FROM arizalar a2 WHERE a2.assigned_staff_id = k.id), 0) AS toplam_iscilik_sn,
           COALESCE((SELECT SUM(t2.parca_maliyeti) FROM technical_interventions t2 WHERE t2.staff_id = k.id AND t2.part_request_status = 'Onaylandı'), 0) AS toplam_maliyet
    FROM kullanicilar k
    LEFT JOIN technical_staff ts ON ts.user_id = k.id
    LEFT JOIN arizalar a ON a.assigned_staff_id = k.id {$tarih_ek_a}
    LEFT JOIN service_forms sf ON sf.ticket_id = a.id
    LEFT JOIN technical_interventions ti ON ti.ticket_id = a.id AND ti.staff_id = k.id
    WHERE LOWER(k.rol) IN ('personel', 'teknisyen')
    GROUP BY k.id, k.kullanici_adi, k.ad_soyad, ts.expertise_area
    ORDER BY cozulen_toplam DESC, atanan_toplam DESC
";
$perf_stmt = $db->prepare($perf_sql);
$perf_stmt->execute($perf_param);
$personel_karnesi = $perf_stmt->fetchAll(PDO::FETCH_ASSOC);

$csv_qs = http_build_query(array_filter([
    'export'    => 'csv',
    'baslangic' => $baslangic,
    'bitis'     => $bitis
]));
?>
<div class="view-wrapper" data-page-key="raporlar">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> ANALİZ · SLA VE PERSONEL PERFORMANSI</p>
            <h1>Sistem Performans Raporu</h1>
            <p>Tarih aralığına göre çözüm oranlarını, kategori yoğunluklarını ve teknik personel performans karnesini inceleyin.</p>
        </div>
        <div class="page-header-actions">
            <a href="raporlar.php?<?= htmlspecialchars($csv_qs) ?>" class="btn btn-emerald" data-no-spa="true">
                <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Excel Olarak İndir (.csv)
            </a>
        </div>
    </div>

    <!-- TARİH ARALIĞI FİLTRE KARTI -->
    <section class="surface-card" style="padding: 18px 22px;">
        <form action="raporlar.php" method="POST" class="report-filter-bar" data-spa-form>
            <div class="form-group">
                <label class="form-label">Başlangıç Tarihi</label>
                <input type="date" class="form-control" name="baslangic" value="<?= htmlspecialchars($baslangic) ?>">
            </div>
            <div class="form-group">
                <label class="form-label">Bitiş Tarihi</label>
                <input type="date" class="form-control" name="bitis" value="<?= htmlspecialchars($bitis) ?>">
            </div>
            <button type="submit" class="btn btn-primary">🔍 Tarihe Göre Filtrele</button>
            <?php if ($baslangic !== '' || $bitis !== ''): ?>
                <a href="raporlar.php?partial=1" data-spa-link class="btn btn-secondary">Filtreyi Temizle</a>
            <?php endif; ?>
        </form>
    </section>

    <section class="stats-grid">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Toplam Arıza</span>
                <span class="stat-icon icon-blue"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></span>
            </div>
            <div class="stat-value"><?= $toplam_ariza ?></div>
            <div class="stat-foot"><span>Seçili dönemdeki kayıtlar</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Çözüme Kavuşan</span>
                <span class="stat-icon icon-emerald"><svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
            </div>
            <div class="stat-value" style="color: var(--emerald);"><?= $cozulen ?></div>
            <div class="stat-foot"><span>Başarıyla kapatılan talepler</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Bekleyen İşler</span>
                <span class="stat-icon icon-amber"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            </div>
            <div class="stat-value" style="color: var(--amber);"><?= $bekleyen ?></div>
            <div class="stat-foot"><span>Açık ve işlemdeki kayıtlar</span></div>
        </article>
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Çözüm Başarı Oranı</span>
                <span class="stat-icon icon-violet"><svg viewBox="0 0 24 24"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg></span>
            </div>
            <div class="stat-value">%<?= $basari_orani ?></div>
            <div class="stat-foot"><span>Genel operasyon verimliliği</span></div>
        </article>
    </section>

    <div class="charts-grid-2">
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>Donanım / Kategori Analizi</h2>
                    <p>En sık arıza bildirilen ilk 5 kategori dağılımı</p>
                </div>
            </div>

            <?php if (count($kat_ilk5) > 0): ?>
                <div class="progress-list">
                    <?php
                    $renkler = ['fill-blue', 'fill-violet', 'fill-amber', 'fill-emerald', 'fill-rose'];
                    $i = 0;
                    foreach ($kat_ilk5 as $kat_adi => $sayi):
                        $yuzde = ($toplam_ariza > 0) ? round(($sayi / $toplam_ariza) * 100) : 0;
                        $renk = $renkler[$i % count($renkler)];
                        $i++;
                    ?>
                        <div>
                            <div class="progress-row-head">
                                <span><?= htmlspecialchars($kat_adi) ?></span>
                                <span><?= (int) $sayi ?> Kayıt (%<?= $yuzde ?>)</span>
                            </div>
                            <div class="progress-track">
                                <div class="progress-bar-fill <?= $renk ?>" style="width: <?= max(4, $yuzde) ?>%;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state" style="padding: 28px 0;">
                    <p style="margin: 0;">Analiz için henüz yeterli arıza kaydı bulunmuyor.</p>
                </div>
            <?php endif; ?>
        </section>

        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>Öncelik Seviyeleri</h2>
                    <p>Aciliyet durumuna göre kayıt dağılımı</p>
                </div>
            </div>

            <?php if (count($onc_sayac) > 0): ?>
                <ul class="priority-stat-list">
                    <?php foreach ($onc_sayac as $onc_adi => $sayi):
                        $prio_class = 'prio-normal';
                        if ($onc_adi === 'Kritik' || $onc_adi === 'Acil') $prio_class = 'prio-kritik';
                        elseif ($onc_adi === 'Yüksek') $prio_class = 'prio-yuksek';
                        elseif ($onc_adi === 'Düşük') $prio_class = 'prio-dusuk';
                    ?>
                        <li class="priority-stat-item">
                            <span class="priority-stat-label <?= $prio_class ?>">
                                <span class="priority-dot"></span>
                                <?= htmlspecialchars($onc_adi) ?>
                            </span>
                            <span class="count-pill"><?= (int) $sayi ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="empty-state" style="padding: 28px 0;">
                    <p style="margin: 0;">Veri bulunamadı.</p>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- TEKNİK PERSONEL PERFORMANS VE MEMNUNİYET KARNESİ -->
    <section class="surface-card table-card">
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>🏆 Teknik Personel Performans ve Memnuniyet Karnesi</h2>
                <span class="count-pill"><?= count($personel_karnesi) ?> personel</span>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (count($personel_karnesi) > 0): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>TEKNİK PERSONEL</th>
                            <th>UZMANLIK ALANI</th>
                            <th>ATANAN / ÇÖZÜLEN</th>
                            <th>ÇÖZÜM ORANI</th>
                            <th>ORT. ÇÖZÜM SÜRESİ</th>
                            <th>MÜŞTERİ PUANI</th>
                            <th style="text-align: right;">PARÇA MALİYETİ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($personel_karnesi as $pk):
                            $p_isim = ($pk['ad_soyad'] ?: $pk['kullanici_adi']);
                            $atanan_s = (int) $pk['atanan_toplam'];
                            $cozulen_s = (int) $pk['cozulen_toplam'];
                            $oran = $atanan_s > 0 ? round(($cozulen_s / $atanan_s) * 100) : 0;
                            $ort_saat = $pk['ort_cozum_saat'] !== null ? number_format((float) $pk['ort_cozum_saat'], 1, ',', '.') . ' Saat' : '—';
                            $puan_deger = $pk['ort_puan'] !== null ? number_format((float) $pk['ort_puan'], 1) : null;
                        ?>
                            <tr>
                                <td>
                                    <div class="ticket-cell-main" style="min-width:160px;">
                                        <span class="ticket-title"><?= htmlspecialchars($p_isim) ?></span>
                                        <span class="ticket-sub">@<?= htmlspecialchars($pk['kullanici_adi']) ?></span>
                                    </div>
                                </td>
                                <td><span class="category-chip"><?= htmlspecialchars($pk['expertise_area'] ?: 'Genel Teknik Servis') ?></span></td>
                                <td><strong><?= $atanan_s ?></strong> görev · <span class="ticket-sub"><?= $cozulen_s ?> çözüldü</span></td>
                                <td>
                                    <span class="badge <?= $oran >= 70 ? 'badge-emerald' : ($oran >= 40 ? 'badge-amber' : 'badge-blue') ?>">
                                        %<?= $oran ?>
                                    </span>
                                </td>
                                <td class="ticket-sub">
                                    <div><?= htmlspecialchars($ort_saat) ?></div>
                                    <?php if ((int) ($pk['toplam_iscilik_sn'] ?? 0) > 0): ?>
                                        <div style="margin-top:3px;">⏱️ İşçilik: <?= htmlspecialchars(iscilikSuresiFormatla((int) $pk['toplam_iscilik_sn'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($puan_deger !== null): ?>
                                        <span style="color:#fbbf24; font-weight:700;">★ <?= $puan_deger ?> / 5.0</span>
                                    <?php else: ?>
                                        <span class="ticket-sub">Henüz puan yok</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right;">
                                    <strong>₺<?= number_format((float) $pk['toplam_maliyet'], 2, ',', '.') ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <p style="margin:0;">Kayıtlı teknik personel bulunamadı.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Raporlama ve Performans Analitiği</span>
        <span>CSV raporları seçili tarih aralığına ve aktif dile uyumlu olarak oluşturulur.</span>
    </footer>
</div>
