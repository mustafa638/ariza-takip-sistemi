<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

$secili_sekme = $_POST['giris_turu'] ?? ($_GET['rol'] ?? ($_SESSION['bekleyen_2fa']['secili_sekme'] ?? 'kullanici'));
if (!in_array($secili_sekme, ['kullanici', 'personel'], true)) {
    $secili_sekme = 'kullanici';
}

if (isset($_GET['bakim']) && $_GET['bakim'] === '1') {
    $hata = "Sistem şu anda planlı bakım modundadır. Yalnızca yöneticiler ve teknik personeller erişebilir.";
}
if (isset($_SESSION['kullanici_adi'], $_SESSION['rol']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . panelSayfasiGetir($_SESSION['rol']));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // 1) 2 Adımlı Doğrulama adımından vazgeçip giriş ekranına dönme
    if (isset($_POST['iki_adimli_iptal'])) {
        unset($_SESSION['bekleyen_2fa']);
    }
    // 2) 2 Adımlı Doğrulama kodunu tekrar gönderme
    elseif (isset($_POST['iki_adimli_tekrar_gonder'])) {
        $bekleyen = $_SESSION['bekleyen_2fa'] ?? null;
        if (!$bekleyen || empty($bekleyen['email'])) {
            unset($_SESSION['bekleyen_2fa']);
            $hata = "Doğrulama oturumu sona erdi. Lütfen tekrar giriş yapın.";
        } else {
            $gecen = time() - (int) ($bekleyen['son_gonderim'] ?? 0);
            if ($gecen < 20) {
                $bekle_sn = 20 - $gecen;
                $hata = "Yeni kod istemeden önce lütfen {$bekle_sn} saniye bekleyin.";
            } else {
                $gonderim = dogrulamaKoduOlusturVeGonder($db, $bekleyen['email'], $bekleyen['ad_soyad'], '2fa_giris', (int) $bekleyen['user_id']);
                $_SESSION['bekleyen_2fa']['bitis_zamani'] = $gonderim['bitis_zamani'];
                $_SESSION['bekleyen_2fa']['son_gonderim'] = time();
                $_SESSION['bekleyen_2fa']['test_kodu'] = $gonderim['test_kodu'];
                $basari = "Yeni 6 haneli 2FA doğrulama kodu e-posta adresinize gönderildi.";
            }
        }
    }
    // 3) 2 Adımlı Doğrulama kodunu kontrol edip oturumu açma
    elseif (isset($_POST['iki_adimli_dogrula'])) {
        $bekleyen = $_SESSION['bekleyen_2fa'] ?? null;
        if (!$bekleyen || empty($bekleyen['email'])) {
            unset($_SESSION['bekleyen_2fa']);
            $hata = "Doğrulama oturumu sona erdi. Lütfen tekrar giriş yapın.";
        } else {
            $girilen_kod = trim((string) ($_POST['dogrulama_kodu'] ?? ''));
            if ($girilen_kod === '' && isset($_POST['otp_digits']) && is_array($_POST['otp_digits'])) {
                $girilen_kod = implode('', $_POST['otp_digits']);
            }

            $kontrol_sonuc = dogrulamaKoduKontrolEt($db, $bekleyen['email'], '2fa_giris', $girilen_kod);
            if (!$kontrol_sonuc['gecerli']) {
                $hata = $kontrol_sonuc['hata'];
            } else {
                $hesap_rolu = $bekleyen['rol'];
                $uid = (int) $bekleyen['user_id'];
                $kadi = $bekleyen['kullanici_adi'];

                unset($_SESSION['bekleyen_2fa']);
                session_regenerate_id(true);
                unset($_SESSION['misafir_dil']);
                $_SESSION['user_id'] = $uid;
                $_SESSION['kullanici_adi'] = $kadi;
                $_SESSION['rol'] = $hesap_rolu;

                sistemLogla(
                    $db,
                    'Kimlik Doğrulama',
                    'Giriş Başarılı (2FA)',
                    rolEtiketiGetir($hesap_rolu) . ' olarak 2 adımlı e-posta doğrulamasıyla giriş yapıldı.',
                    $uid,
                    $kadi,
                    rolEtiketiGetir($hesap_rolu)
                );

                $hedef_giris_url = panelSayfasiGetir($hesap_rolu);
                if ($hesap_rolu === 'kullanici' && !empty($_SESSION['qr_bekleyen_asset'])) {
                    $hedef_giris_url = 'kullanici_paneli.php?sayfa=yeni_ariza&qr_asset=' . (int) $_SESSION['qr_bekleyen_asset'];
                } elseif ($hesap_rolu === 'kullanici' && !empty($_SESSION['qr_bekleyen_loc'])) {
                    $hedef_giris_url = 'kullanici_paneli.php?sayfa=yeni_ariza&qr_loc=' . (int) $_SESSION['qr_bekleyen_loc'];
                }
                header("Location: " . $hedef_giris_url);
                exit;
            }
        }
    }
    // 4) Standart Kullanıcı Adı / E-posta ve Şifre Kontrolü (Madde 7: Brute-Force Kilit Korumalı)
    else {
        $giris = trim($_POST['kullanici_adi'] ?? '');
        $sifre = (string) ($_POST['sifre'] ?? '');
        $istemci_ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $kilit_durumu = hataliGirisKontrolEt($db, $istemci_ip, $giris);
        if ($kilit_durumu['kilitli']) {
            $k_dk = (int) floor($kilit_durumu['kalan_sn'] / 60);
            $k_sn = $kilit_durumu['kalan_sn'] % 60;
            $sure_metin = $k_dk > 0 ? "{$k_dk} dk {$k_sn} sn" : "{$k_sn} saniye";
            sistemLogla($db, 'Kimlik Doğrulama', 'Brute-Force Kilidi Engelledi', "Geçici kilitli giriş denemesi reddedildi: {$giris}", null, $giris ?: 'Bilinmiyor', 'Misafir');
            $hata = "🔒 Güvenlik Kilidi: Çok fazla hatalı şifre denemesi yapıldı. Lütfen {$sure_metin} sonra tekrar deneyin.";
        } else {
        $sorgu = $db->prepare("SELECT * FROM kullanicilar WHERE kullanici_adi = :g1 OR email = :g2 LIMIT 1");
        $sorgu->execute([':g1' => $giris, ':g2' => $giris]);
        $kullanici = $sorgu->fetch(PDO::FETCH_ASSOC);

        if ($kullanici && sifreDogrulaVeYukselt($db, $kullanici, $sifre)) {
            $hesap_rolu = rolNormalizeEt($kullanici['rol'] ?? 'kullanici');

            if ($hesap_rolu === 'kullanici' && $secili_sekme !== 'kullanici') {
                sistemLogla($db, 'Kimlik Doğrulama', 'Yanlış Giriş Sekmesi', "Kullanıcı hesabı ({$kullanici['kullanici_adi']}) Personel sekmesinden giriş denedi.", (int) $kullanici['id'], $kullanici['kullanici_adi'], rolEtiketiGetir($hesap_rolu));
                $hata = "Bu hesap bir Kullanıcı hesabıdır. Giriş yapmak için lütfen 'Kullanıcı' butonunu seçin.";
            } elseif ($hesap_rolu === 'personel' && $secili_sekme !== 'personel') {
                sistemLogla($db, 'Kimlik Doğrulama', 'Yanlış Giriş Sekmesi', "Personel hesabı ({$kullanici['kullanici_adi']}) Kullanıcı sekmesinden giriş denedi.", (int) $kullanici['id'], $kullanici['kullanici_adi'], rolEtiketiGetir($hesap_rolu));
                $hata = "Bu hesap bir Personel hesabıdır. Giriş yapmak için lütfen 'Personel' butonunu seçin.";
            } elseif ($hesap_rolu === 'kullanici' && bakimModuAktifMi($db)) {
                $hata = "Sistem şu anda planlı bakım modundadır. Yalnızca yöneticiler ve teknik personeller erişebilir.";
            } else {
            girisDenemesiKaydet($db, $istemci_ip, $giris, true);
            $iki_adimli_aktif = ((int) ($kullanici['iki_adimli'] ?? 0) === 1);
            $hesap_email = trim((string) ($kullanici['email'] ?? ''));

            // Hesabın ayarlarında 2 Adımlı Doğrulama (2FA) aktifse ve geçerli e-postası varsa OTP adımına geç
            if ($iki_adimli_aktif && $hesap_email !== '' && filter_var($hesap_email, FILTER_VALIDATE_EMAIL)) {
                $ad_soyad = ($kullanici['ad_soyad'] ?? '') ?: $kullanici['kullanici_adi'];
                $gonderim = dogrulamaKoduOlusturVeGonder($db, $hesap_email, $ad_soyad, '2fa_giris', (int) $kullanici['id']);

                $_SESSION['bekleyen_2fa'] = [
                    'user_id'        => (int) $kullanici['id'],
                    'kullanici_adi'  => $kullanici['kullanici_adi'],
                    'ad_soyad'       => $ad_soyad,
                    'email'          => $hesap_email,
                    'maskeli_eposta' => $gonderim['maskeli_eposta'],
                    'rol'            => $hesap_rolu,
                    'secili_sekme'   => $secili_sekme,
                    'bitis_zamani'   => $gonderim['bitis_zamani'],
                    'son_gonderim'   => time(),
                    'test_kodu'      => $gonderim['test_kodu']
                ];

                sistemLogla(
                    $db,
                    'Kimlik Doğrulama',
                    '2FA Doğrulama Kodu Gönderildi',
                    "{$kullanici['kullanici_adi']} hesabı için e-posta 2FA doğrulaması başlatıldı.",
                    (int) $kullanici['id'],
                    $kullanici['kullanici_adi'],
                    rolEtiketiGetir($hesap_rolu)
                );
            } else {
                // 2FA kapalıysa doğrudan oturum aç
                unset($_SESSION['bekleyen_2fa']);
                session_regenerate_id(true);
                unset($_SESSION['misafir_dil']);
                $_SESSION['user_id'] = (int) $kullanici['id'];
                $_SESSION['kullanici_adi'] = $kullanici['kullanici_adi'];
                $_SESSION['rol'] = $hesap_rolu;

                sistemLogla(
                    $db,
                    'Kimlik Doğrulama',
                    'Giriş Başarılı',
                    rolEtiketiGetir($hesap_rolu) . ' olarak panele giriş yapıldı.',
                    (int) $kullanici['id'],
                    $kullanici['kullanici_adi'],
                    rolEtiketiGetir($hesap_rolu)
                );

                $hedef_giris_url = panelSayfasiGetir($hesap_rolu);
                if ($hesap_rolu === 'kullanici' && !empty($_SESSION['qr_bekleyen_asset'])) {
                    $hedef_giris_url = 'kullanici_paneli.php?sayfa=yeni_ariza&qr_asset=' . (int) $_SESSION['qr_bekleyen_asset'];
                } elseif ($hesap_rolu === 'kullanici' && !empty($_SESSION['qr_bekleyen_loc'])) {
                    $hedef_giris_url = 'kullanici_paneli.php?sayfa=yeni_ariza&qr_loc=' . (int) $_SESSION['qr_bekleyen_loc'];
                }
                header("Location: " . $hedef_giris_url);
                exit;
            }
            }
        } else {
            girisDenemesiKaydet($db, $istemci_ip, $giris, false);
            $guncel_kilit = hataliGirisKontrolEt($db, $istemci_ip, $giris);
            sistemLogla($db, 'Kimlik Doğrulama', 'Hatalı Giriş Denemesi', "Kullanıcı/E-posta: {$giris} (Deneme: {$guncel_kilit['deneme']}/5)", null, $giris ?: 'Bilinmiyor', 'Misafir');
            if ($guncel_kilit['kilitli']) {
                $hata = "🔒 Art arda 5 hatalı giriş denemesi nedeniyle girişiniz güvenlik amacıyla 5 dakika süreyle geçici olarak kilitlendi.";
            } else {
                $kalan_hak = max(1, 5 - (int) $guncel_kilit['deneme']);
                $hata = "Kullanıcı adı/e-posta veya şifre hatalı! (Kalan deneme hakkı: {$kalan_hak}/5)";
            }
        }
        }
    }
}

$bekleyen_2fa = $_SESSION['bekleyen_2fa'] ?? null;
$iki_adimli_ekrani_aktif = (!empty($bekleyen_2fa) && !empty($bekleyen_2fa['email']));
$kalan_2fa_sn = $iki_adimli_ekrani_aktif ? max(0, (int) ($bekleyen_2fa['bitis_zamani'] ?? time()) - time()) : 0;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#091020">
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/svg+xml" href="assets/img/pwa-icon.svg">
    <title>Giriş Yap — ServisMasası</title>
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
            display: flex; width: 100%; min-height: 100vh; padding: 32px 5vw;
            justify-content: space-between; align-items: center; gap: 36px;
            position: relative; z-index: 2;
        }

        .left-panel { width: 470px; max-width: 100%; flex: none; position: relative; z-index: 10; }

        .logo-wrap { display: flex; align-items: center; gap: 12px; margin-bottom: 40px; }
        .logo-wrap svg { width: 44px; height: 44px; color: #3b82f6; flex-shrink: 0; }
        .logo-wrap .logo-text h2 { margin: 0; font-size: 36px; font-weight: 800; letter-spacing: -1px; }
        .logo-wrap .logo-text h2 span { color: #3b82f6; }
        .logo-wrap .logo-text p { margin: 2px 0 0 2px; font-size: 12px; color: #94a3b8; letter-spacing: 3px; font-weight: 600; }

        .left-panel h1 { font-size: 46px; line-height: 1.15; margin: 0 0 18px; font-weight: 800; letter-spacing: -1px; }
        .left-panel h1 span { color: #3b82f6; }
        .left-panel > p { color: #cbd5e1; font-size: 15.5px; line-height: 1.6; margin: 0 0 34px; }

        .features { display: flex; flex-direction: column; gap: 22px; }
        .feature-item { display: flex; align-items: flex-start; gap: 18px; }
        .feature-icon {
            background: rgba(59, 130, 246, 0.1); color: #3b82f6; padding: 14px;
            border-radius: 14px; display: flex; align-items: center; justify-content: center;
            border: 1px solid rgba(59, 130, 246, 0.2); flex-shrink: 0;
        }
        .feature-icon svg { width: 22px; height: 22px; }
        .feature-text h4 { margin: 0 0 4px; font-size: 15.5px; font-weight: 700; color: #ffffff; }
        .feature-text p { margin: 0; font-size: 13.5px; color: #94a3b8; line-height: 1.45; }

        .handwritten-note {
            margin-top: 28px;
            font-family: 'Caveat', cursive; color: #3b82f6; font-size: 25px; line-height: 1.15;
            transform: rotate(-4deg); display: inline-block;
        }

        .mockup-image {
            position: fixed; left: 50%; top: 54%; transform: translate(-50%, -50%);
            height: 70vh; width: auto; z-index: 3; pointer-events: none;
            mix-blend-mode: lighten;
            -webkit-mask-image: radial-gradient(circle at center, black 55%, transparent 95%);
            mask-image: radial-gradient(circle at center, black 55%, transparent 95%);
        }

        .right-panel { width: 460px; max-width: 100%; flex: none; position: relative; z-index: 10; }

        .login-card {
            background: rgba(10, 16, 29, 0.94);
            backdrop-filter: blur(14px);
            border: 1px solid #1e293b; border-radius: 24px; padding: 36px 34px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.8); text-align: center;
        }

        .login-card h3 { margin: 0 0 8px; font-size: 27px; font-weight: 800; letter-spacing: -0.5px; }
        .login-card > p { color: #94a3b8; font-size: 14px; margin: 0 0 22px; line-height: 1.55; }

        /* 2 Giriş Rolü Sekme Seçici */
        .role-tabs {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 6px;
            padding: 5px;
            background: #060b16;
            border: 1px solid #1e293b;
            border-radius: 14px;
            margin-bottom: 22px;
        }

        .role-tab-btn {
            padding: 10px 6px;
            border: 0;
            border-radius: 10px;
            background: transparent;
            color: #94a3b8;
            font-family: inherit;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }

        .role-tab-btn span.role-emoji { font-size: 15px; line-height: 1; }
        .role-tab-btn:hover { color: #f8fafc; background: rgba(148, 163, 184, 0.08); }
        .role-tab-btn.active {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: #ffffff;
            box-shadow: 0 4px 14px rgba(37, 99, 235, 0.35);
        }

        .error {
            background: rgba(220, 38, 38, 0.15); color: #fca5a5; padding: 12px 14px;
            border-radius: 12px; margin-bottom: 18px; font-size: 13.5px;
            border: 1px solid rgba(220, 38, 38, 0.32); text-align: left; line-height: 1.45;
        }
        .success {
            background: rgba(34, 197, 94, 0.15); color: #4ade80; padding: 12px 14px;
            border-radius: 12px; margin-bottom: 18px; font-size: 13.5px;
            border: 1px solid rgba(34, 197, 94, 0.32); text-align: left; line-height: 1.45;
        }

        .input-group { position: relative; margin-bottom: 16px; text-align: left; }
        .input-group svg.field-icon { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #64748b; width: 19px; height: 19px; pointer-events: none; }
        .input-group input {
            width: 100%; padding: 15px 46px 15px 46px; background: #060b16; border: 1px solid #1e293b;
            border-radius: 13px; color: #ffffff; font-size: 14.5px; outline: none; transition: all 0.25s; font-family: inherit;
        }
        .input-group input:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.14); }
        .eye-btn {
            position: absolute; right: 12px; top: 50%; transform: translateY(-50%);
            background: transparent; border: 0; color: #64748b; cursor: pointer;
            padding: 6px; display: grid; place-items: center; border-radius: 8px;
        }
        .eye-btn:hover { color: #cbd5e1; }
        .eye-btn svg { width: 19px; height: 19px; }

        .options { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; font-size: 13.5px; gap: 8px; flex-wrap: wrap; }
        .options label { display: flex; align-items: center; gap: 8px; color: #cbd5e1; cursor: pointer; }
        .options input[type="checkbox"] { accent-color: #3b82f6; width: 16px; height: 16px; cursor: pointer; }
        .options a { color: #60a5fa; text-decoration: none; font-weight: 600; }

        .btn-primary {
            width: 100%; padding: 15px; background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            color: white; border: none; border-radius: 13px; font-family: inherit;
            font-size: 15.5px; font-weight: 700; cursor: pointer; transition: transform 0.15s, box-shadow 0.15s;
            display: flex; justify-content: center; align-items: center; gap: 10px;
            box-shadow: 0 8px 22px rgba(37, 99, 235, 0.32);
        }
        .btn-primary:hover { transform: translateY(-1px); box-shadow: 0 12px 26px rgba(37, 99, 235, 0.42); }

        .divider { display: flex; align-items: center; text-align: center; margin: 22px 0; color: #64748b; font-size: 13px; }
        .divider::before, .divider::after { content: ''; flex: 1; border-bottom: 1px solid #1e293b; }
        .divider::before { margin-right: 14px; } .divider::after { margin-left: 14px; }

        .btn-outline {
            display: flex; justify-content: center; align-items: center; gap: 8px; width: 100%; padding: 14px;
            background: transparent; color: #94a3b8; border: 1px solid #1e293b; border-radius: 13px;
            text-decoration: none; font-size: 14px; font-weight: 500; transition: all 0.2s; cursor: pointer; font-family: inherit;
        }
        .btn-outline span { color: #60a5fa; font-weight: 700; }
        .btn-outline:hover { background: rgba(255,255,255,0.03); border-color: #334155; color: #e2e8f0; }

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

        /* 2 Adımlı E-Posta Doğrulama (2FA) Paneli Stilleri */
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
            font-size: 13px; color: #94a3b8; margin-bottom: 16px;
        }
        .otp-timer-row strong { color: #60a5fa; font-variant-numeric: tabular-nums; }
        .verify-secondary-actions {
            display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 12px;
        }

        /* Tam Responsive Uyumluluk */
        @media (max-width: 1340px) {
            .mockup-image { opacity: 0.18; height: 56vh; }
        }
        @media (max-width: 1024px) {
            .mockup-image { display: none; }
            .container { flex-direction: column; justify-content: center; padding: 56px 20px 36px; }
            .left-panel { width: 100%; max-width: 520px; text-align: center; }
            .logo-wrap { justify-content: center; margin-bottom: 24px; }
            .left-panel h1 { font-size: 36px; }
            .features { display: none; }
            .handwritten-note { display: none; }
            .left-panel > p { margin-bottom: 8px; }
            .right-panel { width: 100%; max-width: 460px; }
        }
        @media (max-width: 480px) {
            .container { padding: 50px 14px 24px; gap: 20px; }
            .left-panel h1 { font-size: 28px; }
            .login-card { padding: 26px 16px; border-radius: 20px; }
            .role-tab-btn { font-size: 11.5px; padding: 9px 4px; }
            .otp-grid { gap: 6px; }
            .otp-digit { height: 46px; font-size: 18px; border-radius: 10px; }
            .verify-secondary-actions { grid-template-columns: 1fr; gap: 8px; }
            .auth-lang-bar { top: 12px; right: 12px; }
        }
    </style>
</head>
<body>
    <div class="auth-lang-bar" aria-label="Dili değiştir (TR / EN)">
        <a href="login.php?rol=<?= urlencode($secili_sekme) ?>&dil_degistir=tr" class="<?= aktifDil() === 'tr' ? 'active' : '' ?>">TR</a>
        <a href="login.php?rol=<?= urlencode($secili_sekme) ?>&dil_degistir=en" class="<?= aktifDil() === 'en' ? 'active' : '' ?>">EN</a>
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

            <h1>Arıza takibi artık<br><span>daha kolay!</span></h1>
            <p>Kullanıcı, Teknik Personel ve Yönetici panelleriyle arıza bildirimlerini, birebir iletişimi ve PDF servis formlarını tek merkezden yönetin.</p>

            <div class="features">
                <div class="feature-item">
                    <div class="feature-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg></div>
                    <div class="feature-text">
                        <h4>Fotoğraflı & Randevulu Kayıt</h4>
                        <p>Konum, müsaitlik saati ve kanıt fotoğrafıyla hızlıca arıza bildirin.</p>
                    </div>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></div>
                    <div class="feature-text">
                        <h4>1'e 1 Canlı Mesajlaşma</h4>
                        <p>Atanan teknik personel ile arıza kaydı üzerinden doğrudan konuşun.</p>
                    </div>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg></div>
                    <div class="feature-text">
                        <h4>Resmi PDF Servis Formu</h4>
                        <p>Tamamlanan onarımları puanlayın ve PDF servis fişi olarak indirin.</p>
                    </div>
                </div>
            </div>

            <div class="handwritten-note">
                Daha iyi bir hizmet için<br>teknolojiyi kullanıyoruz...
            </div>
        </div>

        <div class="right-panel">
            <div class="login-card">
                <?php if ($iki_adimli_ekrani_aktif): ?>
                    <!-- AYNI PANELDE 2 ADIMLI E-POSTA DOĞRULAMA (2FA) EKRANI -->
                    <div class="step-indicator">🔒 İKİ ADIMLI DOĞRULAMA (2FA)</div>
                    <div class="verify-icon-wrap">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>
                    </div>
                    <h3>Güvenlik Doğrulaması</h3>
                    <p>Hesabınızda 2 adımlı doğrulama aktif. Girişi tamamlamak için e-posta adresinize gönderilen 6 haneli kodu girin.</p>

                    <div class="email-pill">
                        <span>✉️</span>
                        <span><?= htmlspecialchars($bekleyen_2fa['maskeli_eposta'] ?? epostaMaskele($bekleyen_2fa['email'])) ?></span>
                    </div>

                    <?php
                        if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>";
                        if (isset($basari)) echo "<div class='success'>" . htmlspecialchars($basari) . "</div>";
                    ?>

                    <?php if (!empty($bekleyen_2fa['test_kodu'])): ?>
                        <div class="local-demo-box">
                            <div>
                                <span>Yerel Test 2FA Kodu:</span><br>
                                <strong id="demo-otp-value"><?= htmlspecialchars($bekleyen_2fa['test_kodu']) ?></strong>
                            </div>
                            <button type="button" class="fill-code-btn" id="auto-fill-otp-btn">Kodu Doldur</button>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="login.php" id="otp-verify-form">
                        <input type="hidden" name="iki_adimli_dogrula" value="1">
                        <input type="hidden" name="dogrulama_kodu" id="dogrulama-kodu-hidden" value="">

                        <div class="otp-grid" role="group" aria-label="6 haneli güvenlik kodu">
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
                            <strong id="otp-countdown" data-seconds="<?= (int) $kalan_2fa_sn ?>">10:00</strong>
                        </div>

                        <button type="submit" class="btn-primary">
                            <span>Doğrula ve Giriş Yap</span>
                            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        </button>
                    </form>

                    <div class="verify-secondary-actions">
                        <form method="POST" action="login.php" style="margin:0;">
                            <button type="submit" name="iki_adimli_tekrar_gonder" value="1" class="btn-outline">
                                ↻ <span>Tekrar Gönder</span>
                            </button>
                        </form>
                        <form method="POST" action="login.php" style="margin:0;">
                            <button type="submit" name="iki_adimli_iptal" value="1" class="btn-outline">
                                ← Girişe Dön
                            </button>
                        </form>
                    </div>
                <?php else: ?>
                    <!-- STANDART GİRİŞ EKRANI -->
                    <h3 id="login-title">Sisteme Giriş Yap</h3>
                    <p id="login-subtitle">Rolünüze uygun giriş türünü seçerek devam edin.</p>

                    <?php if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>"; ?>

                    <form method="POST" action="login.php" id="login-form">
                        <input type="hidden" name="giris_turu" id="giris-turu-input" value="<?= htmlspecialchars($secili_sekme) ?>">

                        <div class="role-tabs" role="tablist" aria-label="Giriş rolü seçimi">
                            <button type="button" class="role-tab-btn <?= $secili_sekme === 'kullanici' ? 'active' : '' ?>" data-role="kullanici" data-label="Kullanıcı Girişi" data-desc="Arıza kaydı oluşturmak ve takip etmek için giriş yapın.">
                                <span class="role-emoji">👤</span>
                                <span>Kullanıcı</span>
                            </button>
                            <button type="button" class="role-tab-btn <?= $secili_sekme === 'personel' ? 'active' : '' ?>" data-role="personel" data-label="Personel Girişi" data-desc="Atanan arızaları ve teknik müdahaleleri yönetmek için giriş yapın.">
                                <span class="role-emoji">🛠️</span>
                                <span>Personel</span>
                            </button>
                        </div>

                        <div class="input-group">
                            <svg class="field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            <input type="text" name="kullanici_adi" placeholder="Kullanıcı Adı veya E-posta" value="<?= htmlspecialchars($_POST['kullanici_adi'] ?? '') ?>" required autocomplete="username">
                        </div>

                        <div class="input-group">
                            <svg class="field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <input type="password" name="sifre" id="login-password" placeholder="Şifre" required autocomplete="current-password">
                            <button type="button" class="eye-btn" id="toggle-password" aria-label="Şifreyi göster/gizle">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>

                        <div class="options">
                            <label><input type="checkbox" checked> Beni hatırla</label>
                            <a href="sifremi_unuttum.php">Şifremi Unuttum?</a>
                        </div>

                        <button type="submit" class="btn-primary" id="submit-btn-text">
                            <span>Giriş Yap</span>
                            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </button>
                    </form>

                    <div class="divider">veya</div>

                    <a href="kayit.php" class="btn-outline">
                        Müşteri hesabınız yok mu? <span>Hemen Kayıt Ol</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        (function() {
            const roleButtons = document.querySelectorAll('.role-tab-btn');
            const roleInput = document.getElementById('giris-turu-input');
            const titleEl = document.getElementById('login-title');
            const subEl = document.getElementById('login-subtitle');

            function sekmeUygula(btn) {
                if (!btn || !roleInput || !titleEl || !subEl) return;
                roleButtons.forEach((b) => b.classList.toggle('active', b === btn));
                roleInput.value = btn.dataset.role;
                titleEl.textContent = btn.dataset.label;
                subEl.textContent = btn.dataset.desc;
            }

            roleButtons.forEach((btn) => {
                btn.addEventListener('click', () => sekmeUygula(btn));
            });

            const aktifBtn = document.querySelector('.role-tab-btn.active');
            if (aktifBtn) sekmeUygula(aktifBtn);

            const passInput = document.getElementById('login-password');
            const eyeBtn = document.getElementById('toggle-password');
            if (eyeBtn && passInput) {
                eyeBtn.addEventListener('click', () => {
                    passInput.type = passInput.type === 'password' ? 'text' : 'password';
                });
            }

            // 2FA 6 Haneli OTP Kutucukları & Sayaç
            const digits = Array.from(document.querySelectorAll('.otp-digit'));
            const hiddenInput = document.getElementById('dogrulama-kodu-hidden');
            const otpForm = document.getElementById('otp-verify-form');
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
                            digits[Math.min(val.length, digits.length - 1)].focus();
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

                if (otpForm) {
                    otpForm.addEventListener('submit', syncHidden);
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
