<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

$kullanici_adi = $_SESSION['kullanici_adi'];
$norm_rol = rolNormalizeEt($_SESSION['rol'] ?? 'kullanici');
$ana_panel_url = panelSayfasiGetir($norm_rol);
$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');

if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: {$ana_panel_url}?sayfa=profil");
    exit;
}

$mesaj = '';
$hata_mesaji = '';

// HESAP SİLME İŞLEMİ (Tablo 22 — İlişkisel Bütünlük Korumalı)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['hesabi_kalici_sil'])) {
    $mevcut_u = aktifKullaniciGetir($db);
    if ($mevcut_u) {
        $uid = (int) $mevcut_u['id'];
        sistemLogla($db, 'Hesap Yönetimi', 'Hesap Silindi', "{$kullanici_adi} kendi isteğiyle hesabını sildi.");
        kullaniciIliskileriniTemizle($db, $uid, $kullanici_adi);
        $db->prepare("DELETE FROM kullanicilar WHERE id = :id")->execute([':id' => $uid]);
    }
    $_SESSION = [];
    session_destroy();
    if ($is_partial) {
        echo '<script>window.location.href = "login.php";</script><div class="view-wrapper"><div class="alert success">Hesabınız silindi, yönlendiriliyorsunuz...</div></div>';
        exit;
    }
    header("Location: login.php");
    exit;
}

// PROFİL GÜNCELLEME İŞLEMLERİ
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['resim_kaldir'])) {
        $guncelle = $db->prepare("UPDATE kullanicilar SET profil_resmi = 'default' WHERE kullanici_adi = :kadi");
        $guncelle->execute([':kadi' => $kullanici_adi]);
        sistemLogla($db, 'Profil', 'Fotoğraf Kaldırıldı', 'Profil fotoğrafı sıfırlandı.');
        $mesaj = "Profil fotoğrafı başarıyla kaldırıldı.";
    } else {
        $ad_soyad = trim($_POST['ad_soyad'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $telefon = trim($_POST['telefon'] ?? '');
        $adres_birim = trim($_POST['adres_birim'] ?? '');
        $dil_tercihi = $_POST['dil_tercihi'] ?? 'varsayilan';
        if (!in_array($dil_tercihi, ['varsayilan', 'tr', 'en'], true)) {
            $dil_tercihi = 'varsayilan';
        }
        $iki_adimli = isset($_POST['iki_adimli']) ? 1 : 0;

        if ($ad_soyad === '') {
            $hata_mesaji = "Lütfen ad ve soyadınızı girin.";
        } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $hata_mesaji = "Tüm hesaplar için geçerli bir e-posta adresi girilmesi zorunludur.";
        } elseif ($telefon === '' || !telefonGecerliMi($telefon)) {
            $hata_mesaji = "Tüm hesaplar için geçerli bir telefon numarası girilmesi zorunludur (en az 10 rakam).";
        } else {
            $eposta_kontrol = $db->prepare("SELECT id FROM kullanicilar WHERE email = :email AND kullanici_adi != :kadi LIMIT 1");
            $eposta_kontrol->execute([':email' => $email, ':kadi' => $kullanici_adi]);
            if ($eposta_kontrol->fetchColumn()) {
                $hata_mesaji = "Bu e-posta adresi sistemde başka bir hesap tarafından kullanılmaktadır.";
            }
        }

        if ($hata_mesaji === '') {
            $parametreler = [
                ':ad_soyad' => $ad_soyad,
                ':email' => $email,
                ':tel' => $telefon,
                ':adres' => $adres_birim,
                ':dil' => $dil_tercihi,
                ':iki_adimli' => $iki_adimli,
                ':kadi' => $kullanici_adi
            ];

            $resim_guncelleme = "";
            if (isset($_FILES['profil_resmi']) && $_FILES['profil_resmi']['error'] == 0) {
                $hedef_klasor = "uploads/";
                if (!is_dir($hedef_klasor)) mkdir($hedef_klasor);

                $dosya_uzantisi = strtolower(pathinfo($_FILES['profil_resmi']['name'], PATHINFO_EXTENSION));
                if (in_array($dosya_uzantisi, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $yeni_resim_adi = uniqid() . "_profil." . $dosya_uzantisi;
                    $hedef_dosya = $hedef_klasor . $yeni_resim_adi;

                    if (move_uploaded_file($_FILES['profil_resmi']['tmp_name'], $hedef_dosya)) {
                        $resim_guncelleme = ", profil_resmi = :resim";
                        $parametreler[':resim'] = $yeni_resim_adi;
                    }
                }
            }

            $sql = "UPDATE kullanicilar SET ad_soyad = :ad_soyad, email = :email, telefon = :tel, adres_birim = :adres, dil_tercihi = :dil, iki_adimli = :iki_adimli $resim_guncelleme WHERE kullanici_adi = :kadi";
            $guncelle = $db->prepare($sql);
            if ($guncelle->execute($parametreler)) {
                unset($_SESSION['misafir_dil']);
                aktifDilBelirle($db, true);
                $u_row = aktifKullaniciGetir($db);
                if ($u_row && $norm_rol === 'kullanici') {
                    $db->prepare("UPDATE customers SET company_or_unit_name = :b, address_text = :a WHERE user_id = :uid")
                       ->execute([':b' => $adres_birim ?: 'Genel Birim', ':a' => $adres_birim, ':uid' => $u_row['id']]);
                }
                // Personel ise vardiya / uzmanlık güncellemesi de varsa işle
                if ($u_row && $norm_rol === 'personel' && isset($_POST['expertise_area'])) {
                    $uzm = trim($_POST['expertise_area'] ?? '');
                    $var = trim($_POST['shift_hours'] ?? '08:30 - 17:30');
                    $musait = isset($_POST['is_available']) ? 1 : 0;
                    $db->prepare("UPDATE technical_staff SET expertise_area = :u, shift_hours = :v, service_region = :b, is_available = :m WHERE user_id = :uid")
                       ->execute([':u' => $uzm, ':v' => $var, ':b' => $adres_birim ?: 'Merkez', ':m' => $musait, ':uid' => $u_row['id']]);
                }
                sistemLogla($db, 'Profil', 'Profil Güncellendi', 'Kişisel ve zorunlu iletişim bilgileri güncellendi.');
                $mesaj = "Profil ve iletişim bilgileriniz başarıyla güncellendi.";
            }
        }
    }
}

$kullanici = aktifKullaniciGetir($db) ?: [];
$gosterilen_ad = ($kullanici['ad_soyad'] ?? '') ?: $kullanici_adi;
$rol_etiketi = rolEtiketiGetir($kullanici['rol'] ?? $norm_rol);
$avatar_url = kullaniciAvatarUrl($kullanici, $gosterilen_ad);
$mevcut_dil_tercihi = $kullanici['dil_tercihi'] ?? 'varsayilan';
if (!in_array($mevcut_dil_tercihi, ['varsayilan', 'tr', 'en'], true)) {
    $mevcut_dil_tercihi = 'varsayilan';
}

$personel_detay = null;
if ($norm_rol === 'personel' && !empty($kullanici['id'])) {
    $ps = $db->prepare("SELECT * FROM technical_staff WHERE user_id = :uid LIMIT 1");
    $ps->execute([':uid' => $kullanici['id']]);
    $personel_detay = $ps->fetch(PDO::FETCH_ASSOC);
}
?>
<div class="view-wrapper" data-page-key="profil" data-active-lang="<?= htmlspecialchars(aktifDil()) ?>" data-avatar-url="<?= htmlspecialchars($avatar_url) ?>" data-display-name="<?= htmlspecialchars($gosterilen_ad) ?>">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> HESAP YÖNETİMİ</p>
            <h1>Profil ve İletişim Bilgilerim</h1>
            <p>Kişisel bilgilerinizi, telefon numaranızı, birim/adres bilgilerinizi ve profil fotoğrafınızı yönetin.</p>
        </div>
    </div>

    <?php if (hesapIletisimEksikMi($kullanici) && empty($hata_mesaji)): ?>
        <div class="alert error">⚠️ Hesabınızda zorunlu e-posta adresi veya telefon numarası eksik! Lütfen aşağıdaki zorunlu alanları doldurup kaydedin.</div>
    <?php endif; ?>
    <?php if (!empty($hata_mesaji)): ?>
        <div class="alert error">! <?= htmlspecialchars($hata_mesaji) ?></div>
    <?php endif; ?>
    <?php if (!empty($mesaj)): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>

    <form action="profil.php" method="POST" enctype="multipart/form-data" data-spa-form>
        <div class="profile-grid">
            <section class="surface-card profile-avatar-card" style="margin-bottom: 0;">
                <div class="profile-avatar-ring">
                    <img id="profil-onizleme" src="<?= htmlspecialchars($avatar_url) ?>" alt="Profil Fotoğrafı">
                </div>
                <h3><?= htmlspecialchars($gosterilen_ad) ?></h3>
                <p class="handle">@<?= htmlspecialchars($kullanici_adi) ?></p>
                <span class="badge badge-blue" style="margin-bottom: 20px;"><?= htmlspecialchars($rol_etiketi) ?></span>

                <div class="profile-photo-actions">
                    <label for="profil-file-input" class="btn btn-primary" style="cursor: pointer; width: 100%;">
                        📷 Yeni Fotoğraf Seç
                    </label>
                    <input id="profil-file-input" type="file" name="profil_resmi" accept="image/png, image/jpeg, image/jpg, image/webp" style="display: none;" data-profile-file-input>

                    <button type="submit" name="resim_kaldir" value="1" class="btn btn-danger" style="width: 100%;" data-confirm="Profil fotoğrafınızı kaldırmak istediğinize emin misiniz?">
                        Fotoğrafı Kaldır
                    </button>
                </div>
            </section>

            <section class="surface-card" style="margin-bottom: 0;">
                <div class="card-header card-header-bordered">
                    <div>
                        <h2>Kişisel, İletişim ve Birim Bilgileri</h2>
                        <p>Bu bilgiler arıza kayıtlarında ve teknik servis formlarında kullanılır.</p>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Kullanıcı Adı</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars($kullanici_adi) ?>" readonly>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Yetki Rolü</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars($rol_etiketi) ?>" readonly>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Adınız Soyadınız <span class="req">*</span></label>
                        <input type="text" class="form-control" name="ad_soyad" value="<?= htmlspecialchars($kullanici['ad_soyad'] ?? '') ?>" placeholder="Ad Soyad" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">E-Posta Adresi <span class="req">*</span></label>
                        <input type="email" class="form-control" name="email" value="<?= htmlspecialchars($kullanici['email'] ?? '') ?>" placeholder="ornek@kurum.com" required>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">İletişim Telefonu <span class="req">*</span></label>
                        <input type="tel" class="form-control" name="telefon" value="<?= htmlspecialchars($kullanici['telefon'] ?? '') ?>" placeholder="05XX XXX XX XX" minlength="10" maxlength="20" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Adres / Bina / Birim Bilgisi</label>
                        <input type="text" class="form-control" name="adres_birim" value="<?= htmlspecialchars($kullanici['adres_birim'] ?? '') ?>" placeholder="Örn: B Blok Kat 2 Oda 204">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Dil Tercihi</label>
                    <select class="form-control" name="dil_tercihi">
                        <option value="varsayilan" <?= $mevcut_dil_tercihi === 'varsayilan' ? 'selected' : '' ?>>Sistem Varsayılanı (Otomatik)</option>
                        <option value="tr" <?= $mevcut_dil_tercihi === 'tr' ? 'selected' : '' ?>>Türkçe</option>
                        <option value="en" <?= $mevcut_dil_tercihi === 'en' ? 'selected' : '' ?>>English (İngilizce)</option>
                    </select>
                </div>

                <div class="toggle-row" style="margin-bottom: 14px;">
                    <div class="toggle-info">
                        <strong>🔒 İki Adımlı Doğrulama (E-Posta ile 2FA)</strong>
                        <span>Giriş yaparken kayıtlı e-posta adresinize tek kullanımlık doğrulama kodu gönderilir.</span>
                    </div>
                    <label class="switch">
                        <input type="checkbox" name="iki_adimli" <?= (($kullanici['iki_adimli'] ?? 0) == 1) ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                </div>

                <?php if ($norm_rol === 'personel'): ?>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label class="form-label">Uzmanlık Alanı</label>
                            <input type="text" class="form-control" name="expertise_area" value="<?= htmlspecialchars($personel_detay['expertise_area'] ?? 'Genel Teknik Servis') ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Vardiya Saatleri</label>
                            <input type="text" class="form-control" name="shift_hours" value="<?= htmlspecialchars($personel_detay['shift_hours'] ?? '08:30 - 17:30') ?>">
                        </div>
                    </div>

                    <div class="toggle-row" style="margin-bottom: 14px;">
                        <div class="toggle-info">
                            <strong>Görev Müsaitlik Durumu (Aktif / Müsait)</strong>
                            <span>Kapatıldığında yöneticilere sahada/meşgul olduğunuz bilgisi gösterilir.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="is_available" <?= (($personel_detay['is_available'] ?? 1) == 1) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                <?php endif; ?>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-emerald">Değişiklikleri Kaydet</button>
                </div>
            </section>
        </div>
    </form>

    <!-- HESAP SİLME KARTI (Tablo 22) -->
    <section class="surface-card" style="margin-top: 24px; border-color: var(--rose-border);">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;">
            <div>
                <h2 style="margin: 0 0 4px; font-size: 16px; color: var(--rose);">Hesabımı Kalıcı Olarak Sil</h2>
                <p style="margin: 0; font-size: 13px; color: var(--text-secondary);">Hesabınızı sildiğinizde oturumunuz kapatılır ve kullanıcı profiliniz kalıcı olarak kaldırılır.</p>
            </div>
            <form action="profil.php" method="POST" data-spa-form>
                <button type="submit" name="hesabi_kalici_sil" value="1" class="btn btn-danger" data-confirm="Hesabınızı kalıcı olarak silmek istediğinize emin misiniz? Bu işlem geri alınamaz.">
                    🗑️ Hesabımı Sil
                </button>
            </form>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Hesap ve Güvenlik</span>
        <span>Bilgileriniz güvenli oturum koruması altındadır.</span>
    </footer>
</div>
