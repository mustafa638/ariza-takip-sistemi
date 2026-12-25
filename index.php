<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';
$aktif_dil_kodu = aktifDil();
$giris_yapilmis = isset($_SESSION['kullanici_adi'], $_SESSION['rol']);
$panel_hedef = $giris_yapilmis ? panelSayfasiGetir($_SESSION['rol']) : 'login.php';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Servis Masası - Teknik Operasyon Platformu</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0; padding: 0; font-family: 'DM Sans', sans-serif;
            background: radial-gradient(circle at 20% 20%, #0d172e 0%, #050a16 65%, #030611 100%);
            color: #f8fafc; min-height: 100vh; overflow-x: hidden;
        }
        .navbar {
            position: sticky; top: 0; z-index: 50;
            display: flex; justify-content: space-between; align-items: center; gap: 16px;
            padding: 16px 5%;
            background: rgba(6, 11, 22, 0.85); backdrop-filter: blur(14px);
            border-bottom: 1px solid #162238;
        }
        .navbar-brand {
            font-family: 'Manrope', sans-serif; font-size: 23px; font-weight: 800;
            text-decoration: none; color: #f8fafc; display: flex; align-items: center; gap: 10px;
        }
        .navbar-brand span { color: #3b82f6; }
        .brand-box {
            width: 38px; height: 38px; border-radius: 11px;
            background: rgba(59, 130, 246, 0.16); border: 1px solid rgba(59, 130, 246, 0.35);
            display: grid; place-items: center; color: #3b82f6;
        }
        .nav-links { display: flex; align-items: center; gap: 28px; }
        .nav-links a { color: #94a3b8; text-decoration: none; font-weight: 600; font-size: 14.5px; transition: color 0.2s; }
        .nav-links a:hover { color: #f8fafc; }
        .nav-actions { display: flex; align-items: center; gap: 10px; }
        .lang-pill {
            display: inline-flex; align-items: center; gap: 4px;
            background: #0a1222; border: 1px solid #1e293b; border-radius: 10px; padding: 4px;
            font-size: 12px; font-weight: 700;
        }
        .lang-pill a { text-decoration: none; padding: 5px 9px; border-radius: 7px; color: #94a3b8; transition: 0.2s; }
        .lang-pill a.active { background: #2563eb; color: #ffffff; }
        .login-btn {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: #ffffff; padding: 10px 20px; border-radius: 11px;
            text-decoration: none; font-weight: 700; font-size: 14px;
            display: inline-flex; align-items: center; gap: 8px;
            box-shadow: 0 6px 18px rgba(37, 99, 235, 0.3); transition: transform 0.2s;
        }
        .login-btn:hover { transform: translateY(-1px); }

        .hero {
            max-width: 1280px; margin: 0 auto; padding: 72px 5% 56px;
            display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.95fr);
            align-items: center; gap: 48px;
        }
        .hero-kicker {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(59, 130, 246, 0.14); border: 1px solid rgba(59, 130, 246, 0.3);
            color: #60a5fa; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;
            font-size: 12px; padding: 6px 14px; border-radius: 999px; margin-bottom: 20px;
        }
        .hero-content h1 {
            font-family: 'Manrope', sans-serif; font-size: 50px; line-height: 1.13;
            margin: 0 0 20px; font-weight: 800; letter-spacing: -0.03em;
        }
        .hero-content h1 span { color: #3b82f6; }
        .hero-content p { font-size: 17px; color: #94a3b8; line-height: 1.65; margin: 0 0 32px; max-width: 580px; }
        .hero-btns { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
        .cta-btn {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: #ffffff; padding: 15px 28px; border-radius: 12px; text-decoration: none;
            font-weight: 700; font-size: 15.5px; display: inline-flex; align-items: center; justify-content: center;
            box-shadow: 0 10px 26px rgba(37, 99, 235, 0.35); transition: transform 0.2s;
        }
        .cta-btn:hover { transform: translateY(-2px); }
        .cta-secondary {
            background: rgba(15, 24, 43, 0.9); border: 1px solid #1e293b; color: #e2e8f0;
            padding: 15px 24px; border-radius: 12px; text-decoration: none;
            font-weight: 600; font-size: 15px; display: inline-flex; align-items: center; justify-content: center;
            transition: border-color 0.2s, background 0.2s;
        }
        .cta-secondary:hover { border-color: #3b82f6; background: #131f36; }

        .hero-visual {
            position: relative; background: #0f182b; border: 1px solid #1c2a44;
            border-radius: 22px; padding: 14px; box-shadow: 0 25px 60px rgba(0, 0, 0, 0.55);
        }
        .hero-visual img {
            width: 100%; height: 340px; object-fit: cover; border-radius: 14px; display: block;
        }

        .section-wrap { max-width: 1280px; margin: 0 auto; padding: 40px 5% 64px; }
        .section-head { text-align: center; max-width: 640px; margin: 0 auto 36px; }
        .section-head h2 { font-family: 'Manrope', sans-serif; font-size: 30px; margin: 0 0 10px; font-weight: 800; }
        .section-head p { margin: 0; color: #94a3b8; font-size: 15px; line-height: 1.6; }

        .feature-cards {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px; align-items: stretch;
        }
        .f-card {
            background: #0f182b; border: 1px solid #1c2a44; border-radius: 18px;
            padding: 26px 24px; display: flex; flex-direction: column; gap: 12px;
            height: 100%; box-shadow: 0 8px 28px rgba(2, 6, 18, 0.38);
            transition: transform 0.2s, border-color 0.2s;
        }
        .f-card:hover { transform: translateY(-3px); border-color: #293d61; }
        .f-icon {
            width: 46px; height: 46px; border-radius: 12px;
            background: rgba(59, 130, 246, 0.14); border: 1px solid rgba(59, 130, 246, 0.3);
            color: #60a5fa; display: grid; place-items: center; font-size: 20px; flex-shrink: 0;
        }
        .f-card h3 { font-family: 'Manrope', sans-serif; font-size: 18px; margin: 0; font-weight: 700; }
        .f-card p { margin: 0; color: #94a3b8; font-size: 14px; line-height: 1.6; flex: 1; }

        .landing-footer {
            border-top: 1px solid #162238; padding: 24px 5%;
            text-align: center; color: #64748b; font-size: 13.5px;
        }

        @media (max-width: 1024px) {
            .nav-links { display: none; }
            .hero { grid-template-columns: 1fr; text-align: center; padding: 48px 5% 36px; gap: 32px; }
            .hero-content p { margin-left: auto; margin-right: auto; }
            .hero-btns { justify-content: center; }
            .feature-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .navbar { padding: 12px 4%; }
            .navbar-brand { font-size: 19px; }
            .login-btn { padding: 9px 14px; font-size: 13px; }
            .hero-content h1 { font-size: 32px; }
            .hero-content p { font-size: 15px; }
            .hero-btns { flex-direction: column; width: 100%; }
            .cta-btn, .cta-secondary { width: 100%; }
            .hero-visual img { height: 220px; }
            .feature-cards { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <a href="index.php" class="navbar-brand">
            <span class="brand-box">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg>
            </span>
            <span>servis<span>masası</span></span>
        </a>

        <div class="nav-links">
            <a href="#ozellikler">Hizmetlerimiz</a>
            <a href="#nasil-calisir">Nasıl Çalışır?</a>
            <a href="kayit.php">Kayıt Ol</a>
        </div>

        <div class="nav-actions">
            <div class="lang-pill" aria-label="Dili değiştir (TR / EN)">
                <a href="index.php?dil_degistir=tr" class="<?= $aktif_dil_kodu === 'tr' ? 'active' : '' ?>">TR</a>
                <a href="index.php?dil_degistir=en" class="<?= $aktif_dil_kodu === 'en' ? 'active' : '' ?>">EN</a>
            </div>
            <a href="<?= htmlspecialchars($panel_hedef) ?>" class="login-btn">
                <?= $giris_yapilmis ? 'Panele Dön' : 'Giriş Yap' ?>
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
            </a>
        </div>
    </nav>

    <section class="hero">
        <div class="hero-content">
            <span class="hero-kicker">Teknik Operasyon Sistemi v1.0</span>
            <h1>Arıza takibinde <br><span>yeni nesil</span> çözüm.</h1>
            <p>Üniversiteniz veya kurumunuzdaki tüm teknik arızaları tek bir merkezden toplayın, teknisyenlere atayın ve çözüm süreçlerini anlık olarak takip edin.</p>

            <div class="hero-btns">
                <a href="kayit.php" class="cta-btn">Hemen Kayıt Ol →</a>
                <a href="login.php" class="cta-secondary">Sisteme Giriş Yap</a>
            </div>
        </div>

        <div class="hero-visual">
            <img src="assets/img/leptop.jpg" alt="ServisMasası Operasyon Paneli">
        </div>
    </section>

    <section class="section-wrap" id="ozellikler">
        <div class="section-head">
            <h2>Uçtan Uca Teknik Servis Yönetimi</h2>
            <p>Kullanıcı, Teknik Personel ve Sistem Yöneticisi için özelleştirilmiş eşit ve kesintisiz çalışma alanları.</p>
        </div>

        <div class="feature-cards" id="nasil-calisir">
            <article class="f-card">
                <div class="f-icon">📷</div>
                <h3>Fotoğraflı & Randevulu Kayıt</h3>
                <p>Konum, müsaitlik saati ve kanıt fotoğrafıyla saniyeler içinde arıza bildirin, randevunuzu esnekçe yönetin.</p>
            </article>
            <article class="f-card">
                <div class="f-icon">💬</div>
                <h3>1'e 1 Canlı Mesajlaşma</h3>
                <p>Atanan teknik personel ile arıza kaydı üzerinden sayfa yenilenmeden doğrudan iletişim kurun.</p>
            </article>
            <article class="f-card">
                <div class="f-icon">📄</div>
                <h3>Resmi PDF Servis Formu & 2FA</h3>
                <p>E-posta doğrulamalı güvenli üyelik, 2 adımlı giriş koruması (2FA) ve A4 yazdırılabilir resmi PDF servis raporları.</p>
            </article>
        </div>
    </section>

    <footer class="landing-footer">
        © <?= date('Y') ?> ServisMasası — Teknik Operasyon Platformu
    </footer>

</body>
</html>
