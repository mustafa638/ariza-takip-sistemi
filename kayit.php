<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

$kayit_tamamlandi = false;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // 1) Doğrulama adımından geri dönüp bilgileri düzenleme
    if (isset($_POST['kayit_geri_don'])) {
        if (isset($_SESSION['bekleyen_kayit'])) {
            $_SESSION['bekleyen_kayit']['aktif_adim'] = 'form';
        }
    }
    // 2) Doğrulama kodunu tekrar gönderme
    elseif (isset($_POST['kodu_tekrar_gonder'])) {
        $bekleyen = $_SESSION['bekleyen_kayit'] ?? null;
        if (!$bekleyen || empty($bekleyen['email'])) {
            $hata = "Kayıt oturumu bulunamadı. Lütfen formu tekrar doldurun.";
        } else {
            $gecen = time() - (int) ($bekleyen['son_gonderim'] ?? 0);
            if ($gecen < 20) {
                $bekle_sn = 20 - $gecen;
                $hata = "Yeni kod istemeden önce lütfen {$bekle_sn} saniye bekleyin.";
            } else {
                $gonderim = dogrulamaKoduOlusturVeGonder($db, $bekleyen['email'], $bekleyen['ad_soyad'], 'kayit');
                $_SESSION['bekleyen_kayit']['bitis_zamani'] = $gonderim['bitis_zamani'];
                $_SESSION['bekleyen_kayit']['son_gonderim'] = time();
                $_SESSION['bekleyen_kayit']['test_kodu'] = $gonderim['test_kodu'];
                $_SESSION['bekleyen_kayit']['aktif_adim'] = 'dogrulama';
                $basari = "Yeni 6 haneli doğrulama kodu e-posta adresinize gönderildi.";
            }
        }
    }
    // 3) 6 haneli e-posta doğrulama kodunu kontrol edip kaydı tamamlama
    elseif (isset($_POST['kayit_kod_dogrula'])) {
        $bekleyen = $_SESSION['bekleyen_kayit'] ?? null;
        if (!$bekleyen || empty($bekleyen['email'])) {
            $hata = "Kayıt oturumu süresi doldu. Lütfen bilgileri tekrar girin.";
        } else {
            $girilen_kod = trim((string) ($_POST['dogrulama_kodu'] ?? ''));
            if ($girilen_kod === '' && isset($_POST['otp_digits']) && is_array($_POST['otp_digits'])) {
                $girilen_kod = implode('', $_POST['otp_digits']);
            }

            $kontrol_sonuc = dogrulamaKoduKontrolEt($db, $bekleyen['email'], 'kayit', $girilen_kod);
            if (!$kontrol_sonuc['gecerli']) {
                $hata = $kontrol_sonuc['hata'];
            } else {
                // Son benzersizlik kontrolü
                $var_mi = $db->prepare("SELECT id FROM kullanicilar WHERE kullanici_adi = :kadi OR email = :email LIMIT 1");
                $var_mi->execute([':kadi' => $bekleyen['kullanici_adi'], ':email' => $bekleyen['email']]);

                if ($var_mi->rowCount() > 0) {
                    unset($_SESSION['bekleyen_kayit']);
                    $hata = "Bu e-posta veya kullanıcı adı zaten kullanımda.";
                } else {
                    $sorgu = $db->prepare("
                        INSERT INTO kullanicilar (kullanici_adi, sifre, ad_soyad, email, telefon, adres_birim, rol, dil_tercihi, eposta_dogrulandi)
                        VALUES (:kadi, :sifre, :ad_soyad, :email, :tel, :adres, 'kullanici', :dil, 1)
                    ");
                    $sonuc = $sorgu->execute([
                        ':kadi'     => $bekleyen['kullanici_adi'],
                        ':sifre'    => $bekleyen['sifre_hash'],
                        ':ad_soyad' => $bekleyen['ad_soyad'],
                        ':email'    => $bekleyen['email'],
                        ':tel'      => $bekleyen['telefon'],
                        ':adres'    => $bekleyen['adres_birim'],
                        ':dil'      => $bekleyen['dil_tercihi']
                    ]);

                    if ($sonuc) {
                        $yeni_id = (int) $db->lastInsertId();
                        $musteri_kodu = 'MUS-' . str_pad((string) $yeni_id, 4, '0', STR_PAD_LEFT);
                        $db->prepare("INSERT IGNORE INTO customers (user_id, customer_code, company_or_unit_name, address_text) VALUES (:uid, :kod, :birim, :adres)")
                           ->execute([
                               ':uid'   => $yeni_id,
                               ':kod'   => $musteri_kodu,
                               ':birim' => $bekleyen['adres_birim'] ?: 'Genel Birim',
                               ':adres' => $bekleyen['adres_birim']
                           ]);

                        sistemLogla(
                            $db,
                            'Kullanıcı Kaydı',
                            'E-Posta Doğrulamalı Üyelik',
                            "{$bekleyen['ad_soyad']} ({$bekleyen['kullanici_adi']}) e-posta doğrulamasıyla kayıt oldu.",
                            $yeni_id,
                            $bekleyen['kullanici_adi'],
                            'Kullanıcı (Müşteri)'
                        );

                        unset($_SESSION['bekleyen_kayit']);
                        $kayit_tamamlandi = true;
                        $basari = "E-posta adresiniz doğrulandı ve kaydınız başarıyla oluşturuldu! Giriş sayfasına yönlendiriliyorsunuz...";
                        header("refresh:2;url=login.php?rol=kullanici");
                    } else {
                        $hata = "Kayıt olurken bir hata oluştu!";
                    }
                }
            }
        }
    }
    // 4) İlk adım: Kayıt formunu doğrula ve e-postaya 6 haneli doğrulama kodu gönder
    else {
        $kadi = trim($_POST['kullanici_adi'] ?? '');
        $ad_soyad = trim($_POST['ad_soyad'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $telefon = trim($_POST['telefon'] ?? '');
        $adres_birim = trim($_POST['adres_birim'] ?? '');
        $sifre_ham = (string) ($_POST['sifre'] ?? '');
        $dil_tercihi = $_POST['dil_tercihi'] ?? 'varsayilan';
        if (!in_array($dil_tercihi, ['varsayilan', 'tr', 'en'], true)) {
            $dil_tercihi = 'varsayilan';
        }

        if ($kadi === '' || $ad_soyad === '' || $email === '' || $telefon === '' || strlen($sifre_ham) < 4) {
            $hata = "Lütfen ad soyad, kullanıcı adı, e-posta, telefon numarası ve en az 4 karakterli şifre alanlarını eksiksiz doldurun.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $hata = "Lütfen geçerli bir e-posta adresi girin. Tüm hesaplar için e-posta zorunludur.";
        } elseif (!telefonGecerliMi($telefon)) {
            $hata = "Lütfen geçerli bir telefon numarası girin (en az 10 rakam). Tüm hesaplar için telefon numarası zorunludur.";
        } else {
            $kontrol = $db->prepare("SELECT id FROM kullanicilar WHERE kullanici_adi = :kadi OR email = :email LIMIT 1");
            $kontrol->execute([':kadi' => $kadi, ':email' => $email]);

            if ($kontrol->rowCount() > 0) {
                $hata = "Bu e-posta veya kullanıcı adı zaten kullanımda.";
            } else {
                $sifre_hash = password_hash($sifre_ham, PASSWORD_DEFAULT);
                $gonderim = dogrulamaKoduOlusturVeGonder($db, $email, $ad_soyad, 'kayit');

                $_SESSION['bekleyen_kayit'] = [
                    'kullanici_adi' => $kadi,
                    'ad_soyad'      => $ad_soyad,
                    'email'         => $email,
                    'telefon'       => $telefon,
                    'adres_birim'   => $adres_birim,
                    'sifre_hash'    => $sifre_hash,
                    'dil_tercihi'   => $dil_tercihi,
                    'aktif_adim'    => 'dogrulama',
                    'bitis_zamani'  => $gonderim['bitis_zamani'],
                    'son_gonderim'  => time(),
                    'test_kodu'     => $gonderim['test_kodu']
                ];

                sistemLogla($db, 'Kullanıcı Kaydı', 'Doğrulama Kodu Gönderildi', "{$email} adresine kayıt doğrulama kodu üretildi.", null, $kadi, 'Misafir');
            }
        }
    }
}

$bekleyen_veri = $_SESSION['bekleyen_kayit'] ?? [];
$dogrulama_ekrani_aktif = (!$kayit_tamamlandi && ($bekleyen_veri['aktif_adim'] ?? '') === 'dogrulama' && !empty($bekleyen_veri['email']));
$kalan_sn = $dogrulama_ekrani_aktif ? max(0, (int) ($bekleyen_veri['bitis_zamani'] ?? time()) - time()) : 0;

$form_ad_soyad = $_POST['ad_soyad'] ?? ($bekleyen_veri['ad_soyad'] ?? '');
$form_kadi = $_POST['kullanici_adi'] ?? ($bekleyen_veri['kullanici_adi'] ?? '');
$form_email = $_POST['email'] ?? ($bekleyen_veri['email'] ?? '');
$form_telefon = $_POST['telefon'] ?? ($bekleyen_veri['telefon'] ?? '');
$form_adres = $_POST['adres_birim'] ?? ($bekleyen_veri['adres_birim'] ?? '');
$secili_kayit_dil = $_POST['dil_tercihi'] ?? ($bekleyen_veri['dil_tercihi'] ?? 'varsayilan');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kayıt Ol — ServisMasası</title>
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600&family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body, html {
            margin: 0; padding: 0; font-family: 'DM Sans', sans-serif;
            background: radial-gradient(circle at 30% 50%, #0d172e 0%, #030611 100%);
            color: #ffffff; min-height: 100vh; overflow-x: hidden;
        }
        .bg-watermark {
            position: fixed; width: 900px; height: 900px; opacity: 0.03;
            top: 50%; left: 50%; transform: translate(-50%, -50%); z-index: 0; pointer-events: none;
        }
        .container {
            display: flex; width: 100%; min-height: 100vh; padding: 30px 5vw;
            justify-content: space-between; align-items: center; gap: 36px; position: relative; z-index: 2;
        }
        .left-panel { width: 460px; max-width: 100%; flex: none; position: relative; z-index: 10; }
        .logo-wrap { display: flex; align-items: center; gap: 12px; margin-bottom: 36px; }
        .logo-wrap svg { width: 44px; height: 44px; color: #3b82f6; flex-shrink: 0; }
        .logo-wrap .logo-text h2 { margin: 0; font-size: 36px; font-weight: 800; letter-spacing: -1px; }
        .logo-wrap .logo-text h2 span { color: #3b82f6; }
        .logo-wrap .logo-text p { margin: 2px 0 0 2px; font-size: 12px; color: #94a3b8; letter-spacing: 3px; font-weight: 600; }
        .left-panel h1 { font-size: 46px; line-height: 1.15; margin: 0 0 18px; font-weight: 800; letter-spacing: -1px; }
        .left-panel h1 span { color: #3b82f6; }
        .left-panel > p { color: #cbd5e1; font-size: 15.5px; line-height: 1.6; margin: 0 0 32px; }
        .features { display: flex; flex-direction: column; gap: 20px; }
        .feature-item { display: flex; align-items: flex-start; gap: 16px; }
        .feature-icon {
            background: rgba(59, 130, 246, 0.1); color: #3b82f6; padding: 13px;
            border-radius: 13px; display: flex; align-items: center; justify-content: center; border: 1px solid rgba(59, 130, 246, 0.2); flex-shrink: 0;
        }
        .feature-icon svg { width: 22px; height: 22px; }
        .feature-text h4 { margin: 0 0 4px; font-size: 15.5px; font-weight: 700; }
        .feature-text p { margin: 0; font-size: 13.5px; color: #94a3b8; line-height: 1.4; }
        .mockup-image {
            position: fixed; left: 50%; top: 54%; transform: translate(-50%, -50%);
            height: 68vh; width: auto; z-index: 3; pointer-events: none; mix-blend-mode: lighten;
            -webkit-mask-image: radial-gradient(circle at center, black 55%, transparent 95%);
            mask-image: radial-gradient(circle at center, black 55%, transparent 95%);
        }
        .right-panel { width: 470px; max-width: 100%; flex: none; position: relative; z-index: 10; }
        .login-card {
            background: rgba(10, 16, 29, 0.95); backdrop-filter: blur(14px);
            border: 1px solid #1e293b; border-radius: 24px; padding: 32px 32px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.8); text-align: center;
        }
        .login-card h3 { margin: 0 0 6px; font-size: 26px; font-weight: 800; letter-spacing: -0.5px; }
        .login-card > p { color: #94a3b8; font-size: 13.5px; margin: 0 0 20px; line-height: 1.5; }
        .error { background: rgba(220, 38, 38, 0.15); color: #fca5a5; padding: 11px 14px; border-radius: 11px; margin-bottom: 16px; font-size: 13px; border: 1px solid rgba(220, 38, 38, 0.3); text-align: left; line-height: 1.45; }
        .success { background: rgba(34, 197, 94, 0.15); color: #4ade80; padding: 11px 14px; border-radius: 11px; margin-bottom: 16px; font-size: 13px; border: 1px solid rgba(34, 197, 94, 0.3); text-align: left; line-height: 1.45; }
        .row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .input-group { position: relative; margin-bottom: 13px; text-align: left; }
        .input-group svg { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #64748b; width: 17px; height: 17px; pointer-events: none; }
        .input-group input, .input-group select {
            width: 100%; padding: 13px 14px 13px 42px; background: #060b16; border: 1px solid #1e293b;
            border-radius: 12px; color: #ffffff; font-size: 14px; outline: none; transition: all 0.25s; font-family: inherit;
        }
        .input-group select option { background: #0a101d; color: #ffffff; }
        .input-group input:focus, .input-group select:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.14); }
        .auth-lang-bar {
            position: fixed; top: 18px; right: 24px; z-index: 30;
            display: inline-flex; align-items: center; gap: 4px;
            background: rgba(10, 16, 29, 0.9); border: 1px solid #1e293b; border-radius: 10px; padding: 4px;
            backdrop-filter: blur(10px);
        }
        .auth-lang-bar a {
            color: #94a3b8; text-decoration: none; font-size: 12px; font-weight: 700; padding: 5px 9px; border-radius: 7px; transition: 0.2s;
        }
        .auth-lang-bar a.active { background: #2563eb; color: #ffffff; }
        .btn-primary {
            width: 100%; padding: 14px; background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: white; border: none; border-radius: 12px; font-family: inherit;
            font-size: 15px; font-weight: 700; cursor: pointer; transition: 0.2s;
            display: flex; justify-content: center; align-items: center; gap: 10px; margin-top: 6px;
            box-shadow: 0 8px 20px rgba(37, 99, 235, 0.3);
        }
        .btn-primary:hover { transform: translateY(-1px); }
        .divider { display: flex; align-items: center; text-align: center; margin: 18px 0; color: #64748b; font-size: 13px; }
        .divider::before, .divider::after { content: ''; flex: 1; border-bottom: 1px solid #1e293b; }
        .divider::before { margin-right: 12px; } .divider::after { margin-left: 12px; }
        .btn-outline {
            display: flex; justify-content: center; align-items: center; gap: 8px; width: 100%; padding: 13px;
            background: transparent; color: #94a3b8; border: 1px solid #1e293b; border-radius: 12px;
            text-decoration: none; font-size: 14px; font-weight: 500; transition: all 0.2s; cursor: pointer; font-family: inherit;
        }
        .btn-outline span { color: #60a5fa; font-weight: 700; }
        .btn-outline:hover { background: rgba(255,255,255,0.03); border-color: #334155; color: #e2e8f0; }

        /* E-Posta Doğrulama (OTP) Paneli Stilleri */
        .step-indicator {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(59, 130, 246, 0.12); border: 1px solid rgba(59, 130, 246, 0.28);
            color: #60a5fa; font-size: 11.5px; font-weight: 700; letter-spacing: 0.08em;
            padding: 5px 12px; border-radius: 999px; margin-bottom: 14px; text-transform: uppercase;
        }
        .verify-icon-wrap {
            width: 56px; height: 56px; margin: 0 auto 14px;
            border-radius: 16px; background: rgba(59, 130, 246, 0.14);
            border: 1px solid rgba(59, 130, 246, 0.3); color: #60a5fa;
            display: grid; place-items: center;
            box-shadow: 0 10px 25px rgba(37, 99, 235, 0.2);
        }
        .verify-icon-wrap svg { width: 27px; height: 27px; }
        .email-pill {
            display: inline-flex; align-items: center; gap: 8px; max-width: 100%;
            background: #060b16; border: 1px solid #1e293b; border-radius: 999px;
            padding: 6px 14px; font-size: 13px; font-weight: 600; color: #e2e8f0;
            margin-bottom: 16px; word-break: break-all;
        }
        .local-demo-box {
            background: rgba(59, 130, 246, 0.1); border: 1px dashed rgba(96, 165, 250, 0.45);
            border-radius: 12px; padding: 10px 13px; margin-bottom: 16px;
            display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
            text-align: left; font-size: 12.5px; color: #cbd5e1;
        }
        .local-demo-box strong { color: #60a5fa; font-size: 15px; letter-spacing: 2px; }
        .fill-code-btn {
            background: rgba(59, 130, 246, 0.2); border: 1px solid rgba(96, 165, 250, 0.4);
            color: #93c5fd; border-radius: 8px; padding: 5px 10px; font-size: 12px; font-weight: 700;
            cursor: pointer; font-family: inherit; transition: 0.2s;
        }
        .fill-code-btn:hover { background: #2563eb; color: #ffffff; }
        .otp-grid {
            display: grid; grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 8px; margin: 6px 0 14px; direction: ltr;
        }
        .otp-digit {
            width: 100%; height: 54px; padding: 0; text-align: center;
            background: #060b16; border: 1.5px solid #1e293b; border-radius: 12px;
            color: #ffffff; font-size: 22px; font-weight: 800; font-family: inherit;
            outline: none; transition: all 0.2s ease;
        }
        .otp-digit:focus {
            border-color: #3b82f6; background: #0a1326;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.2); transform: translateY(-1px);
        }
        .otp-timer-row {
            display: flex; align-items: center; justify-content: center; gap: 6px;
            font-size: 13px; color: #94a3b8; margin-bottom: 14px;
        }
        .otp-timer-row strong { color: #60a5fa; font-variant-numeric: tabular-nums; }
        .verify-secondary-actions {
            display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 12px;
        }

        @media (max-width: 1340px) { .mockup-image { opacity: 0.16; } }
        @media (max-width: 1024px) {
            .mockup-image, .features { display: none; }
            .container { flex-direction: column; justify-content: center; padding: 56px 18px 34px; }
            .left-panel { width: 100%; max-width: 500px; text-align: center; }
            .logo-wrap { justify-content: center; margin-bottom: 20px; }
            .left-panel h1 { font-size: 34px; }
            .left-panel > p { margin-bottom: 0; }
            .right-panel { width: 100%; max-width: 470px; }
        }
        @media (max-width: 520px) {
            .row-2, .verify-secondary-actions { grid-template-columns: 1fr; gap: 8px; }
            .row-2 { gap: 0; }
            .login-card { padding: 24px 16px; border-radius: 20px; }
            .left-panel h1 { font-size: 28px; }
            .otp-grid { gap: 6px; }
            .otp-digit { height: 46px; font-size: 18px; border-radius: 10px; }
            .auth-lang-bar { top: 12px; right: 12px; }
        }
    </style>
</head>
<body>
    <div class="auth-lang-bar" aria-label="Dili değiştir (TR / EN)">
        <a href="kayit.php?dil_degistir=tr" class="<?= aktifDil() === 'tr' ? 'active' : '' ?>">TR</a>
        <a href="kayit.php?dil_degistir=en" class="<?= aktifDil() === 'en' ? 'active' : '' ?>">EN</a>
    </div>

    <svg class="bg-watermark" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="1"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/><circle cx="12" cy="12" r="4"/></svg>
    <img class="mockup-image" src="assets/img/leptop.jpg" alt="Dashboard Mockup">

    <div class="container">
        <div class="left-panel">
            <div class="logo-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg>
                <div class="logo-text">
                    <h2>servis<span>masası</span></h2>
                    <p>TEKNİK OPERASYON</p>
                </div>
            </div>

            <h1>Yeni müşteri<br><span>hesabı oluşturun</span></h1>
            <p>Kayıt olarak fotoğraflı arıza bildirimi açabilir, randevu saati belirleyebilir ve atanan teknisyenle birebir mesajlaşabilirsiniz.</p>

            <div class="features">
                <div class="feature-item">
                    <div class="feature-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg></div>
                    <div class="feature-text">
                        <h4>E-Posta ile Güvenli Doğrulama</h4>
                        <p>Kayıt sırasında e-posta adresinize gönderilen 6 haneli tek kullanımlık kod ile hesabınız doğrulanır.</p>
                    </div>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
                    <div class="feature-text">
                        <h4>Güvenli Şifreleme</h4>
                        <p>Tüm hesap bilgileri Bcrypt (password_hash) standardıyla korunur.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="right-panel">
            <div class="login-card">
                <?php if ($dogrulama_ekrani_aktif): ?>
                    <!-- ADIM 2: AYNI PANELDE E-POSTA DOĞRULAMA EKRANI -->
                    <div class="step-indicator">ADIM 2 / 2 · E-POSTA ONAYI</div>
                    <div class="verify-icon-wrap">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    </div>
                    <h3>E-Posta Doğrulaması</h3>
                    <p>Hesabınızı etkinleştirmek için e-posta adresinize gönderilen 6 haneli doğrulama kodunu girin.</p>

                    <div class="email-pill">
                        <span>✉️</span>
                        <span><?= htmlspecialchars($bekleyen_veri['email']) ?></span>
                    </div>

                    <?php
                        if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>";
                        if (isset($basari)) echo "<div class='success'>" . htmlspecialchars($basari) . "</div>";
                    ?>

                    <?php if (!empty($bekleyen_veri['test_kodu'])): ?>
                        <div class="local-demo-box">
                            <div>
                                <span>Yerel Test Doğrulama Kodu:</span><br>
                                <strong id="demo-otp-value"><?= htmlspecialchars($bekleyen_veri['test_kodu']) ?></strong>
                            </div>
                            <button type="button" class="fill-code-btn" id="auto-fill-otp-btn">Kodu Doldur</button>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="kayit.php" id="otp-verify-form">
                        <input type="hidden" name="kayit_kod_dogrula" value="1">
                        <input type="hidden" name="dogrulama_kodu" id="dogrulama-kodu-hidden" value="">

                        <div class="otp-grid" role="group" aria-label="6 haneli doğrulama kodu">
                            <?php for ($i = 0; $i < 6; $i++): ?>
                                <input
                                    type="text"
                                    name="otp_digits[]"
                                    class="otp-digit"
                                    inputmode="numeric"
                                    pattern="[0-9]*"
                                    maxlength="1"
                                    autocomplete="<?= $i === 0 ? 'one-time-code' : 'off' ?>"
                                    aria-label="Kod hanesi <?= $i + 1 ?>"
                                    required
                                >
                            <?php endfor; ?>
                        </div>

                        <div class="otp-timer-row">
                            <span>⏱️ Kod geçerlilik süresi:</span>
                            <strong id="otp-countdown" data-seconds="<?= (int) $kalan_sn ?>">10:00</strong>
                        </div>

                        <button type="submit" class="btn-primary">
                            <span>Doğrula ve Kaydı Tamamla</span>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        </button>
                    </form>

                    <div class="verify-secondary-actions">
                        <form method="POST" action="kayit.php" style="margin:0;">
                            <button type="submit" name="kodu_tekrar_gonder" value="1" class="btn-outline">
                                ↻ <span>Tekrar Gönder</span>
                            </button>
                        </form>
                        <form method="POST" action="kayit.php" style="margin:0;">
                            <button type="submit" name="kayit_geri_don" value="1" class="btn-outline">
                                ← Bilgileri Düzenle
                            </button>
                        </form>
                    </div>
                <?php else: ?>
                    <!-- ADIM 1: KAYIT BİLGİLERİ FORMU -->
                    <div class="step-indicator">ADIM 1 / 2 · HESAP BİLGİLERİ</div>
                    <h3>Kullanıcı Kaydı</h3>
                    <p>Bilgilerinizi eksiksiz doldurarak hemen arıza takip sistemine katılın.</p>

                    <?php
                        if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>";
                        if (isset($basari)) echo "<div class='success'>" . htmlspecialchars($basari) . "</div>";
                    ?>

                    <?php if (!$kayit_tamamlandi): ?>
                        <form method="POST" action="kayit.php" id="register-form">
                            <input type="hidden" name="kayit_baslat" value="1">
                            <div class="row-2">
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    <input type="text" name="ad_soyad" placeholder="Ad Soyad *" value="<?= htmlspecialchars($form_ad_soyad) ?>" required autocomplete="name">
                                </div>
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-3.92 7.94"/></svg>
                                    <input type="text" name="kullanici_adi" placeholder="Kullanıcı Adı *" value="<?= htmlspecialchars($form_kadi) ?>" required autocomplete="username">
                                </div>
                            </div>

                            <div class="row-2">
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>
                                    <input type="email" name="email" placeholder="E-posta *" value="<?= htmlspecialchars($form_email) ?>" required autocomplete="email">
                                </div>
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34.58 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                                    <input type="tel" name="telefon" placeholder="Telefon Numarası *" value="<?= htmlspecialchars($form_telefon) ?>" minlength="10" maxlength="20" required autocomplete="tel">
                                </div>
                            </div>

                            <div class="input-group">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                                <input type="text" name="adres_birim" placeholder="Adres / Bina / Birim Bilgisi (Örn: B Blok Kat 2)" value="<?= htmlspecialchars($form_adres) ?>" required>
                            </div>

                            <div class="row-2">
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                    <input type="password" name="sifre" placeholder="Şifre (En az 4 karakter) *" minlength="4" required autocomplete="new-password">
                                </div>
                                <div class="input-group">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                                    <select name="dil_tercihi" aria-label="Dil Tercihi">
                                        <option value="varsayilan" <?= $secili_kayit_dil === 'varsayilan' ? 'selected' : '' ?>>Dil Tercihi: Sistem Varsayılanı (Otomatik)</option>
                                        <option value="tr" <?= $secili_kayit_dil === 'tr' ? 'selected' : '' ?>>Dil Tercihi: Türkçe</option>
                                        <option value="en" <?= $secili_kayit_dil === 'en' ? 'selected' : '' ?>>Dil Tercihi: English (İngilizce)</option>
                                    </select>
                                </div>
                            </div>

                            <button type="submit" class="btn-primary">
                                E-Posta Doğrulama Kodu Gönder
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </button>
                        </form>
                    <?php endif; ?>

                    <div class="divider">zaten üye misiniz?</div>

                    <a href="login.php" class="btn-outline">
                        Hesabınız var mı? <span>Giriş Yap</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        (function() {
            const digits = Array.from(document.querySelectorAll('.otp-digit'));
            const hiddenInput = document.getElementById('dogrulama-kodu-hidden');
            const form = document.getElementById('otp-verify-form');
            const autoFillBtn = document.getElementById('auto-fill-otp-btn');
            const demoVal = document.getElementById('demo-otp-value');
            const countdownEl = document.getElementById('otp-countdown');

            if (digits.length > 0) {
                const syncHidden = () => {
                    if (hiddenInput) {
                        hiddenInput.value = digits.map((d) => d.value.replace(/\D/g, '')).join('');
                    }
                };

                digits[0].focus();

                digits.forEach((input, idx) => {
                    input.addEventListener('input', (e) => {
                        const val = e.target.value.replace(/\D/g, '');
                        if (val.length > 1) {
                            val.split('').slice(0, 6).forEach((ch, i) => {
                                if (digits[i]) digits[i].value = ch;
                            });
                            syncHidden();
                            const nextIdx = Math.min(val.length, digits.length - 1);
                            digits[nextIdx].focus();
                            return;
                        }
                        e.target.value = val;
                        syncHidden();
                        if (val && idx < digits.length - 1) {
                            digits[idx + 1].focus();
                        }
                    });

                    input.addEventListener('keydown', (e) => {
                        if (e.key === 'Backspace' && !input.value && idx > 0) {
                            digits[idx - 1].focus();
                        } else if (e.key === 'ArrowLeft' && idx > 0) {
                            digits[idx - 1].focus();
                        } else if (e.key === 'ArrowRight' && idx < digits.length - 1) {
                            digits[idx + 1].focus();
                        }
                    });

                    input.addEventListener('paste', (e) => {
                        e.preventDefault();
                        const pasted = (e.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '').slice(0, 6);
                        if (!pasted) return;
                        pasted.split('').forEach((ch, i) => {
                            if (digits[i]) digits[i].value = ch;
                        });
                        syncHidden();
                        digits[Math.min(pasted.length, digits.length) - 1].focus();
                    });
                });

                if (form) {
                    form.addEventListener('submit', syncHidden);
                }

                if (autoFillBtn && demoVal) {
                    autoFillBtn.addEventListener('click', () => {
                        const code = demoVal.textContent.replace(/\D/g, '').slice(0, 6);
                        code.split('').forEach((ch, i) => {
                            if (digits[i]) digits[i].value = ch;
                        });
                        syncHidden();
                        if (digits[5]) digits[5].focus();
                    });
                }
            }

            if (countdownEl) {
                let left = parseInt(countdownEl.dataset.seconds || '0', 10);
                const renderTimer = () => {
                    const m = String(Math.floor(left / 60)).padStart(2, '0');
                    const s = String(left % 60).padStart(2, '0');
                    countdownEl.textContent = `${m}:${s}`;
                    if (left <= 0) {
                        countdownEl.style.color = '#f87171';
                    }
                };
                renderTimer();
                const timer = setInterval(() => {
                    if (left > 0) {
                        left -= 1;
                        renderTimer();
                    } else {
                        clearInterval(timer);
                    }
                }, 1000);
            }
        })();
    </script>
</body>
</html>
