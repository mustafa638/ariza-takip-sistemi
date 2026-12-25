<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

$token = trim($_GET['token'] ?? ($_POST['token'] ?? ''));
$gecerli_kullanici = null;

if ($token !== '') {
    $sorgu = $db->prepare("SELECT * FROM kullanicilar WHERE reset_token = :t LIMIT 1");
    $sorgu->execute([':t' => $token]);
    $gecerli_kullanici = $sorgu->fetch(PDO::FETCH_ASSOC);
    if (!$gecerli_kullanici) {
        $hata = "Geçersiz veya süresi dolmuş şifre sıfırlama bağlantısı.";
    }
} else {
    header("Location: sifremi_unuttum.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && $gecerli_kullanici) {
    $yeni = (string) ($_POST['yeni_sifre'] ?? '');
    $tekrar = (string) ($_POST['yeni_sifre_tekrar'] ?? '');

    if (strlen($yeni) < 4) {
        $hata = "Yeni şifreniz en az 4 karakter olmalıdır.";
    } elseif ($yeni !== $tekrar) {
        $hata = "Girdiğiniz şifreler birbiriyle eşleşmiyor.";
    } else {
        $hash = password_hash($yeni, PASSWORD_DEFAULT);
        $db->prepare("UPDATE kullanicilar SET sifre = :s, reset_token = NULL WHERE id = :id")
           ->execute([':s' => $hash, ':id' => $gecerli_kullanici['id']]);

        sistemLogla($db, 'Kimlik Doğrulama', 'Şifre Sıfırlandı', "{$gecerli_kullanici['kullanici_adi']} şifresini yeniledi.", (int) $gecerli_kullanici['id'], $gecerli_kullanici['kullanici_adi'], rolEtiketiGetir($gecerli_kullanici['rol'] ?? 'kullanici'));

        $basari = "Şifreniz başarıyla güncellendi! Giriş ekranına yönlendiriliyorsunuz...";
        $gecerli_kullanici = null;
        header("refresh:2;url=login.php");
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Yeni Şifre Belirle — ServisMasası</title>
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
            background: rgba(10, 16, 29, 0.95); border: 1px solid #1e293b; border-radius: 24px; padding: 38px 32px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.8); text-align: center;
        }
        .login-card h3 { margin: 0 0 8px; font-size: 25px; font-weight: 800; }
        .login-card > p { color: #94a3b8; font-size: 13.5px; margin: 0 0 22px; line-height: 1.55; }
        .error { background: rgba(220, 38, 38, 0.15); color: #fca5a5; padding: 12px 14px; border-radius: 11px; margin-bottom: 18px; font-size: 13.5px; border: 1px solid rgba(220, 38, 38, 0.3); text-align: left; }
        .success { background: rgba(34, 197, 94, 0.15); color: #4ade80; padding: 13px 15px; border-radius: 11px; margin-bottom: 18px; font-size: 13.5px; border: 1px solid rgba(34, 197, 94, 0.3); text-align: left; }
        .input-group { margin-bottom: 14px; text-align: left; }
        .input-group input {
            width: 100%; padding: 14px 16px; background: #060b16; border: 1px solid #1e293b;
            border-radius: 12px; color: #ffffff; font-size: 14.5px; outline: none; font-family: inherit;
        }
        .input-group input:focus { border-color: #3b82f6; }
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
    </style>
</head>
<body>
    <div class="auth-lang-bar" aria-label="Dili değiştir (TR / EN)">
        <a href="sifre_sifirla.php?token=<?= urlencode($token) ?>&dil_degistir=tr" class="<?= aktifDil() === 'tr' ? 'active' : '' ?>">TR</a>
        <a href="sifre_sifirla.php?token=<?= urlencode($token) ?>&dil_degistir=en" class="<?= aktifDil() === 'en' ? 'active' : '' ?>">EN</a>
    </div>
    <div class="login-card">
        <h3>Yeni Şifre Belirle</h3>
        <p>Hesabınız için güvenli yeni bir parola girin.</p>

        <?php
            if (isset($hata)) echo "<div class='error'>" . htmlspecialchars($hata) . "</div>";
            if (isset($basari)) echo "<div class='success'>" . htmlspecialchars($basari) . "</div>";
        ?>

        <?php if ($gecerli_kullanici): ?>
            <form method="POST" action="sifre_sifirla.php">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                <div class="input-group">
                    <input type="password" name="yeni_sifre" placeholder="Yeni Şifre" minlength="4" required>
                </div>
                <div class="input-group">
                    <input type="password" name="yeni_sifre_tekrar" placeholder="Yeni Şifre (Tekrar)" minlength="4" required>
                </div>
                <button type="submit" class="btn-primary">Şifreyi Kaydet</button>
            </form>
        <?php endif; ?>

        <a href="login.php" class="btn-outline">Giriş sayfasına <span>Geri Dön</span></a>
    </div>
</body>
</html>
