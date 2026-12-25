<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';
if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

$ana_panel_hedef = panelSayfasiGetir($_SESSION['rol'] ?? 'kullanici');
$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: {$ana_panel_hedef}?sayfa=destek");
    exit;
}

if (!$is_partial): ?>
<!DOCTYPE html>
<html lang="tr" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Destek Ekibine Ulaş — ServisMasası</title>
    <script>
        (function() {
            var t = localStorage.getItem('temaPref');
            if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <link rel="stylesheet" href="assets/css/panel.css?v=<?= filemtime(__DIR__ . '/assets/css/panel.css') ?>">
</head>
<body>
    <header class="standalone-bar">
        <a href="kullanici_paneli.php" class="brand" style="margin: 0; padding: 0;">
            <span class="brand-mark"><svg viewBox="0 0 24 24"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg></span>
            <span class="brand-copy"><strong>servis<span>masası</span></strong><small>DESTEK MERKEZİ</small></span>
        </a>
        <a href="kullanici_paneli.php" class="btn btn-secondary btn-sm">← Panele Dön</a>
    </header>
    <main class="workspace-content">
<?php endif; ?>

<div class="view-wrapper" data-page-key="destek">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> YARDIM & İLETİŞİM</p>
            <h1>Destek Ekibine Ulaşın</h1>
            <p>Sistemle ilgili teknik sorularınız, önerileriniz veya acil destek talepleriniz için bizimle iletişime geçin.</p>
        </div>
    </div>

    <div class="support-grid">
        <section class="surface-card" style="margin-bottom: 0;">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>Destek Talep Formu</h2>
                    <p>Formu doldurduğunuzda ekibimiz en kısa sürede e-posta adresinize dönüş yapacaktır.</p>
                </div>
            </div>

            <div id="support-form-feedback" hidden></div>

            <!-- KANKİ DİKKAT: Buradaki action URL'sini Formspree'den aldığın linkle değiştireceksin! -->
            <form action="https://formspree.io/f/mdeapprl" method="POST" data-external-support-form>
                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Adınız Soyadınız <span class="req">*</span></label>
                        <input type="text" class="form-control" name="Ad_Soyad" value="<?= htmlspecialchars($_SESSION['kullanici_adi']) ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">E-Posta Adresiniz <span class="req">*</span></label>
                        <input type="email" class="form-control" name="Email" placeholder="ornek@kurum.com" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Konu <span class="req">*</span></label>
                    <input type="text" class="form-control" name="Konu" placeholder="Örn: Panelde yetkilendirme veya bildirim sorunu" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Mesajınız <span class="req">*</span></label>
                    <textarea class="form-control" name="Mesaj" rows="5" placeholder="Yaşadığınız durumu veya talebinizi detaylıca paylaşın..." required></textarea>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-primary">
                        Mesajı Gönder
                        <svg viewBox="0 0 24 24"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                    </button>
                </div>
            </form>
        </section>

        <aside class="info-stack">
            <div class="info-tile">
                <strong>⚡ Hızlı Müdahale (SLA)</strong>
                <p>Kritik seviyedeki sistem bildirimlerine ortalama 2 saat, standart destek taleplerine ise aynı iş günü içerisinde yanıt verilir.</p>
            </div>
            <div class="info-tile">
                <strong>🕘 Çalışma Saatleri</strong>
                <p>Teknik destek masamız hafta içi 08:30 – 17:30 saatleri arasında aktif olarak hizmet vermektedir.</p>
            </div>
            <div class="info-tile">
                <strong>💡 İpucu</strong>
                <p>Donanım veya ofis içi arıza kaydı açmak için üst menüdeki <b>Yeni Arıza Kaydı</b> butonunu doğrudan kullanabilirsiniz.</p>
            </div>
        </aside>
    </div>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Yardım Masası</span>
        <span>7/24 kesintisiz talep kaydı aktiftir.</span>
    </footer>
</div>

<?php if (!$is_partial): ?>
    </main>
</body>
</html>
<?php endif; ?>
