<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $giris_bilgisi = trim($_POST['giris_bilgisi'] ?? '');

    $sorgu = $db->prepare("SELECT * FROM kullanicilar WHERE kullanici_adi = :bilgi OR email = :bilgi LIMIT 1");
    $sorgu->execute([':bilgi' => $giris_bilgisi]);
    $kullanici = $sorgu->fetch(PDO::FETCH_ASSOC);

    if ($kullanici) {
        $token = bin2hex(random_bytes(32));
        $guncelle = $db->prepare("UPDATE kullanicilar SET reset_token = :token WHERE id = :id");
        $guncelle->execute([':token' => $token, ':id' => $kullanici['id']]);

        $sifirlama_linki = "sifre_sifirla.php?token=" . urlencode($token);
        $eposta_gitti = false;
        if (!empty($kullanici['email']) && filter_var($kullanici['email'], FILTER_VALIDATE_EMAIL)) {
            $protokol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $dizin = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'] ?? '/')), '/');
            $tam_url = "{$protokol}://{$host}{$dizin}/{$sifirlama_linki}";
            $html_mail = "<div style='font-family:Segoe UI,Arial,sans-serif;padding:24px;background:#0f172a;color:#f8fafc;border-radius:16px;'>"
                . "<h2>Şifre Sıfırlama Bağlantısı</h2>"
                . "<p>Hesabınızın şifresini yenilemek için aşağıdaki bağlantıya tıklayın:</p>"
                . "<p><a href='" . htmlspecialchars($tam_url) . "' style='color:#60a5fa;font-weight:700;'>" . htmlspecialchars($tam_url) . "</a></p>"
                . "</div>";
            $gonderim = smtpEpostaGonder($db, $kullanici['email'], $kullanici['ad_soyad'] ?: $kullanici['kullanici_adi'], 'Şifre Sıfırlama — ServisMasası', $html_mail);
            $eposta_gitti = !empty($gonderim['gonderildi']);
        }

        sistemLogla($db, 'Kimlik Doğrulama', 'Şifre Sıfırlama Talebi', "{$kullanici['kullanici_adi']} için sıfırlama bağlantısı üretildi.", (int) $kullanici['id'], $kullanici['kullanici_adi'], rolEtiketiGetir($kullanici['rol'] ?? 'kullanici'));

        if ($eposta_gitti) {
            $basari = "Şifre sıfırlama bağlantısı kayıtlı e-posta adresinize gönderildi.";
        } else {
            $basari = "Şifre sıfırlama bağlantısı oluşturuldu.<br><br><a href='" . htmlspecialchars($sifirlama_linki) . "' style='color:#60a5fa; font-weight:700;'>→ Yeni Şifrenizi Belirlemek İçin Tıklayın</a>";
        }
    } else {
        $hata = "Bu kullanıcı adına veya e-postaya ait bir hesap bulunamadı!";
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Şifremi Unuttum — ServisMasası</title>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body, html {
            margin: 0; padding: 0; font-family: 'DM Sans', sans-serif;
            background: radial-gradient(circle at 30% 50%, #0d172e 0%, #030611 100%);
            color: #ffffff; min-height: 100vh; display: grid; place-items: center; padding: 56px 16px 24px;
        }
        .auth-lang-bar {
            position: fixed; top: 16px; right: 20px; z-index: 30;
            display: inline-flex; align-items: center; gap: 4px;
            background: rgba(10, 16, 29, 0.9); border: 1px solid #1e293b; border-radius: 10px; padding: 4px;
        }
        .auth-lang-bar a { color: #94a3b8; text-decoration: none; font-size: 12px; font-weight: 700; padding: 5px 9px; border-radius: 7px; }
        .auth-lang-bar a.active { background: #2563eb; color: #ffffff; }
        .login-card {
            width: min(100%, 440px);
            background: rgba(10, 16, 29, 0.95); border: 1px solid #1e293b; border-radius: 24px; padding: 36px 30px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.8); text-align: center;
        }
        .logo-wrap { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 18px; }
        .logo-wrap svg { width: 32px; height: 32px; color: #3b82f6; }
        .logo-wrap h2 { margin: 0; font-size: 24px; font-weight: 800; letter-spacing: -0.5px; }
        .logo-wrap h2 span { color: #3b82f6; }
        .login-card h3 { margin: 0 0 8px; font-size: 25px; font-weight: 800; }
        .login-card > p { color: #94a3b8; font-size: 13.5px; margin: 0 0 22px; line-height: 1.55; }
        .error { background: rgba(220, 38, 38, 0.15); color: #fca5a5; padding: 12px 14px; border-radius: 11px; margin-bottom: 18px; font-size: 13.5px; border: 1px solid rgba(220, 38, 38, 0.3); text-align: left; }
        .success { background: rgba(34, 197, 94, 0.15); color: #4ade80; padding: 13px 15px; border-radius: 11px; margin-bottom: 18px; font-size: 13.5px; border: 1px solid rgba(34, 197, 94, 0.3); text-align: left; line-height: 1.5; }
        .input-group { position: relative; margin-bottom: 16px; text-align: left; }
        .input-group svg { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #64748b; width: 18px; height: 18px; pointer-events: none; }
        .input-group input {
            width: 100%; padding: 14px 14px 14px 45px; background: #060b16; border: 1px solid #1e293b;
            border-radius: 12px; color: #ffffff; font-size: 14.5px; outline: none; font-family: inherit;
        }
        .input-group input:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.14); }
        .btn-primary {
            width: 100%; padding: 14px; background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; border: none; border-radius: 12px;
            font-size: 15px; font-weight: 700; cursor: pointer; font-family: inherit;
        }
        .btn-outline {
            display: flex; justify-content: center; align-items: center; gap: 8px; width: 100%; padding: 13px;
            background: transparent; color: #94a3b8; border: 1px solid #1e293b; border-radius: 12px;
            text-decoration: none; font-size: 14px; font-weight: 500; margin-top: 16px;
        }
        .btn-outline span { color: #60a5fa; font-weight: 700; }
        @media (max-width: 480px) { .login-card { padding: 26px 18px; border-radius: 20px; } }
    </style>
</head>
<body>
    <div class="auth-lang-bar" aria-label="Dili değiştir (TR / EN)">
        <a href="sifremi_unuttum.php?dil_degistir=tr" class="<?= aktifDil() === 'tr' ? 'active' : '' ?>">TR</a>
        <a href="sifremi_unuttum.php?dil_degistir=en" class="<?= aktifDil() === 'en' ? 'active' : '' ?>">EN</a>
    </div>

    <div class="login-card">
        <div class="logo-wrap">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a5 5 0 0 0-6.4 6.4l-4.8 4.8a2.1 2.1 0 0 0 3 3l4.8-4.8a5 5 0 0 0 6.4-6.4l-3.1 3.1-3.1-3.1 3.2-3Z"/><path d="m16.2 4.8 3 3"/></svg>
            <h2>servis<span>masası</span></h2>
        </div>
        <h3>Şifremi Unuttum</h3>
        <p>Kullanıcı adınızı veya e-posta adresinizi girin, şifre yenileme bağlantısını oluşturalım.</p>

        <?php
            if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>";
            if (isset($basari)) echo "<div class='success'>$basari</div>";
        ?>

        <form method="POST" action="sifremi_unuttum.php">
            <div class="input-group">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>
                <input type="text" name="giris_bilgisi" placeholder="Kullanıcı Adı veya E-posta" required autocomplete="off">
            </div>
            <button type="submit" class="btn-primary">Sıfırlama Bağlantısı Oluştur</button>
        </form>

        <a href="login.php" class="btn-outline">Giriş sayfasına <span>Geri Dön</span></a>
    </div>
</body>
</html>
