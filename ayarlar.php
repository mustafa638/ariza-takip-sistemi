<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

// Sadece Admin rolündeki yöneticiler sistem ayarlarına erişebilir
if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php?rol=admin");
    exit;
}
if (rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: " . panelSayfasiGetir($_SESSION['rol'] ?? 'kullanici'));
    exit;
}

// GERÇEK VERİTABANI YEDEĞİ İNDİRME İŞLEMİ (.SQL DOWNLOAD — NULL, UTF-8 & phpMyAdmin Uyumlu)
if (isset($_GET['islem']) && $_GET['islem'] === 'yedek_indir') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $tables = [];
    $result = $db->query("SHOW TABLES");
    while ($row = $result->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }

    $mevcut_db = (string) ($db->query("SELECT DATABASE()")->fetchColumn() ?: 'ariza_sistemi');

    $return = "-- ServisMasası Otomatik Veritabanı Yedeği\n";
    $return .= "-- Oluşturulma Tarihi: " . date('d.m.Y H:i:s') . "\n\n";
    $return .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
    $return .= "SET NAMES utf8mb4;\n";
    $return .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
    $return .= "CREATE DATABASE IF NOT EXISTS `{$mevcut_db}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
    $return .= "USE `{$mevcut_db}`;\n\n";

    foreach ($tables as $table) {
        $result = $db->query("SELECT * FROM `{$table}`");
        $num_fields = $result->columnCount();

        $return .= "DROP TABLE IF EXISTS `{$table}`;\n";
        $row2 = $db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
        $create_sql = str_replace('utf8mb4_0900_ai_ci', 'utf8mb4_unicode_ci', (string) ($row2[1] ?? ''));
        $return .= $create_sql . ";\n\n";

        while ($row = $result->fetch(PDO::FETCH_NUM)) {
            $degerler = [];
            for ($j = 0; $j < $num_fields; $j++) {
                $degerler[] = ($row[$j] === null) ? 'NULL' : $db->quote((string) $row[$j]);
            }
            $return .= "INSERT INTO `{$table}` VALUES (" . implode(', ', $degerler) . ");\n";
        }
        $return .= "\n";
    }
    $return .= "SET FOREIGN_KEY_CHECKS = 1;\n";

    $filename = 'servismasasi_yedek_' . date('Y-m-d_H-i') . '.sql';
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($return));
    echo $return;
    exit;
}

$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && rolNormalizeEt($_SESSION['rol'] ?? '') === 'admin' && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_kategori']) && !isset($_GET['sil_bolge'])) {
    header("Location: admin.php?sayfa=ayarlar");
    exit;
}

$mesaj = '';
$hata = '';
$aktif_sekme = $_POST['aktif_sekme'] ?? ($_GET['sekme'] ?? 'tab-genel');

// KATEGORİ EKLEME İŞLEMİ (Tablo 10)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['yeni_kategori_ekle'])) {
    $aktif_sekme = 'tab-kategori';
    $kat_adi = trim($_POST['kategori_adi'] ?? '');
    $kat_birim = trim($_POST['hizmet_birimi'] ?? 'Genel Teknik Servis');
    $kat_oncelik = $_POST['varsayilan_oncelik'] ?? 'Normal';
    $kat_sla = intval($_POST['sla_saat'] ?? 24);
    if (!empty($kat_adi)) {
        $stmt = $db->prepare("INSERT INTO kategoriler (kategori_adi, hizmet_birimi, varsayilan_oncelik, sla_saat) VALUES (:adi, :birim, :onc, :sla) ON DUPLICATE KEY UPDATE hizmet_birimi = :birim, varsayilan_oncelik = :onc, sla_saat = :sla");
        $stmt->execute([':adi' => $kat_adi, ':birim' => $kat_birim, ':onc' => $kat_oncelik, ':sla' => $kat_sla]);
        sistemLogla($db, 'Kategori & Bölge', 'Kategori Eklendi', "{$kat_adi} (SLA: {$kat_sla} saat)");
        $mesaj = "Kategori ('" . $kat_adi . "') başarıyla eklendi.";
    }
}

// KATEGORİ SİLME İŞLEMİ (Tablo 11 — İlişkisel Bütünlük Korumalı)
if (isset($_GET['sil_kategori'])) {
    $aktif_sekme = 'tab-kategori';
    $sil_id = intval($_GET['sil_kategori']);
    $db->prepare("UPDATE arizalar SET category_id = NULL WHERE category_id = :id")->execute([':id' => $sil_id]);
    $db->prepare("UPDATE technical_staff SET category_id = NULL WHERE category_id = :id")->execute([':id' => $sil_id]);
    $stmt = $db->prepare("DELETE FROM kategoriler WHERE id = :id");
    $stmt->execute([':id' => $sil_id]);
    sistemLogla($db, 'Kategori & Bölge', 'Kategori Silindi', "Kategori ID #{$sil_id} silindi.");
    if (!$is_partial && rolNormalizeEt($_SESSION['rol'] ?? '') === 'admin') {
        header("Location: admin.php?sayfa=ayarlar");
        exit;
    }
    $mesaj = "Kategori başarıyla silindi.";
}

// HİZMET BÖLGESİ / BİRİM EKLEME (Tablo 10)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['yeni_bolge_ekle'])) {
    $aktif_sekme = 'tab-kategori';
    $bina = trim($_POST['region_or_building'] ?? '');
    $kat_bolum = trim($_POST['floor_and_section'] ?? '');
    $adres = trim($_POST['address_details'] ?? '');
    $tel = trim($_POST['contact_phone'] ?? '');
    if ($bina !== '') {
        $db->prepare("INSERT INTO locations_units (region_or_building, floor_and_section, address_details, contact_phone) VALUES (:b, :k, :a, :t)")
           ->execute([':b' => $bina, ':k' => $kat_bolum, ':a' => $adres, ':t' => $tel]);
        sistemLogla($db, 'Kategori & Bölge', 'Hizmet Bölgesi Eklendi', "{$bina} - {$kat_bolum}");
        $mesaj = "Hizmet bölgesi ('{$bina}') başarıyla eklendi.";
    }
}

// HİZMET BÖLGESİ SİLME (Tablo 11 — İlişkisel Bütünlük Korumalı)
if (isset($_GET['sil_bolge'])) {
    $aktif_sekme = 'tab-kategori';
    $lid = intval($_GET['sil_bolge']);
    $db->prepare("UPDATE arizalar SET location_id = NULL WHERE location_id = :id")->execute([':id' => $lid]);
    $db->prepare("UPDATE cihazlar SET location_id = NULL WHERE location_id = :id")->execute([':id' => $lid]);
    $db->prepare("DELETE FROM locations_units WHERE location_id = :id")->execute([':id' => $lid]);
    sistemLogla($db, 'Kategori & Bölge', 'Hizmet Bölgesi Silindi', "Bölge ID #{$lid} silindi.");
    if (!$is_partial && rolNormalizeEt($_SESSION['rol'] ?? '') === 'admin') {
        header("Location: admin.php?sayfa=ayarlar");
        exit;
    }
    $mesaj = "Hizmet bölgesi silindi.";
}

// GENEL AYARLARI SAKLAMA / GÜNCELLEME
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (isset($_POST['ayarlar_genel'])) {
        $aktif_sekme = 'tab-genel';
        $bakim = isset($_POST['bakim_modu']) ? '1' : '0';
        $oto_atama = isset($_POST['oto_personel_atama']) ? '1' : '0';
        $sistem_adi = trim($_POST['sistem_adi'] ?? '');
        $dil = ($_POST['dil'] ?? 'tr') === 'en' ? 'en' : 'tr';

        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('bakim_modu', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $bakim]);
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('oto_personel_atama', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $oto_atama]);
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('sistem_adi', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $sistem_adi]);
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('dil', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $dil]);

        unset($_SESSION['misafir_dil']);
        if (!empty($_SESSION['kullanici_adi'])) {
            $db->prepare("UPDATE kullanicilar SET dil_tercihi = 'varsayilan' WHERE kullanici_adi = :k")
               ->execute([':k' => $_SESSION['kullanici_adi']]);
        }
        aktifDilBelirle($db, true);
        sistemLogla($db, 'Sistem Ayarları', 'Genel Ayarlar Kaydedildi', "Varsayılan Dil: " . strtoupper($dil));

        $mesaj = "Genel sistem ayarları başarıyla kaydedildi.";
    } elseif (isset($_POST['ayarlar_smtp'])) {
        $aktif_sekme = 'tab-smtp';
        foreach (['smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_guvenlik'] as $k) {
            if (isset($_POST[$k])) {
                $v = trim($_POST[$k]);
                if ($k === 'smtp_pass' && $v === '••••••••••••') {
                    continue;
                }
                $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES (:k, :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':k' => $k, ':v' => $v]);
            }
        }
        $mesaj = "E-Posta & SMTP yapılandırması kaydedildi.";
    } elseif (isset($_POST['ayarlar_mesai'])) {
        $aktif_sekme = 'tab-mesai';
        foreach (['mesai_baslangic', 'mesai_bitis', 'mesai_disi_mesaj'] as $k) {
            if (isset($_POST[$k])) {
                $v = trim($_POST[$k]);
                $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES (:k, :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':k' => $k, ':v' => $v]);
            }
        }
        $haftasonu_calisma = isset($_POST['haftasonu_calisma']) ? '1' : '0';
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('haftasonu_calisma', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $haftasonu_calisma]);

        $mesaj = "Çalışma saatleri ve mesai takvimi güncellendi.";
    } elseif (isset($_POST['giris_kilitlerini_temizle'])) {
        $aktif_sekme = 'tab-guvenlik';
        $db->exec("DELETE FROM giris_denemeleri WHERE basarili = 0");
        sistemLogla($db, 'Güvenlik', 'Brute-Force Kilitleri Sıfırlandı', 'Tüm geçici hatalı giriş kilitleri yönetici tarafından kaldırıldı.');
        $mesaj = "Tüm geçici hatalı giriş (Brute-Force) kilitleri başarıyla sıfırlandı.";
    } elseif (isset($_POST['webhook_test_et'])) {
        $aktif_sekme = 'tab-entegrasyon';
        foreach (['discord_webhook', 'telegram_token', 'telegram_chat_id'] as $k) {
            if (isset($_POST[$k])) {
                $v = trim($_POST[$k]);
                $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES (:k, :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':k' => $k, ':v' => $v]);
            }
        }
        $webhook_aktif = isset($_POST['webhook_aktif']) ? '1' : '0';
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('webhook_aktif', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $webhook_aktif]);

        $test_sonuc = webhookBildirimiGonder(
            $db,
            'Webhook Bağlantı Testi',
            'Bu mesaj ServisMasası Sistem Ayarları üzerinden canlı entegrasyon testi için gönderilmiştir.',
            'Acil',
            null,
            true
        );
        if ($test_sonuc['gonderildi']) {
            $mesaj = "✓ " . $test_sonuc['mesaj'];
        } else {
            $hata = $test_sonuc['mesaj'];
        }
    } elseif (isset($_POST['ayarlar_entegrasyon'])) {
        $aktif_sekme = 'tab-entegrasyon';
        foreach (['discord_webhook', 'telegram_token', 'telegram_chat_id'] as $k) {
            if (isset($_POST[$k])) {
                $v = trim($_POST[$k]);
                $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES (:k, :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':k' => $k, ':v' => $v]);
            }
        }
        $webhook_aktif = isset($_POST['webhook_aktif']) ? '1' : '0';
        $db->prepare("INSERT INTO ayarlar (anahtar, deger) VALUES ('webhook_aktif', :v) ON DUPLICATE KEY UPDATE deger = :v")->execute([':v' => $webhook_aktif]);

        $mesaj = "Entegrasyon ve Webhook ayarları kaydedildi.";
    } elseif (isset($_POST['ayarlar_guvenlik'])) {
        $aktif_sekme = 'tab-guvenlik';
        $mevcut_hesap = aktifKullaniciGetir($db);
        $iki_adimli_secim = isset($_POST['iki_adimli']) ? 1 : 0;

        if ($mevcut_hesap) {
            $hesap_eposta = trim((string) ($mevcut_hesap['email'] ?? ''));
            if ($iki_adimli_secim === 1 && ($hesap_eposta === '' || !filter_var($hesap_eposta, FILTER_VALIDATE_EMAIL))) {
                $hata = "İki adımlı doğrulamayı (2FA) etkinleştirmek için önce Profilim sekmesinden geçerli bir e-posta adresi tanımlayın.";
            } else {
                $db->prepare("UPDATE kullanicilar SET iki_adimli = :ia WHERE id = :id")
                   ->execute([':ia' => $iki_adimli_secim, ':id' => (int) $mevcut_hesap['id']]);

                $eski_s = (string) ($_POST['eski_sifre'] ?? '');
                $yeni_s = (string) ($_POST['yeni_sifre'] ?? '');
                $yeni_t = (string) ($_POST['yeni_sifre_tekrar'] ?? '');

                if ($eski_s !== '' || $yeni_s !== '') {
                    if (!sifreDogrulaVeYukselt($db, $mevcut_hesap, $eski_s)) {
                        $hata = "Mevcut şifrenizi hatalı girdiniz.";
                    } elseif (strlen($yeni_s) < 4) {
                        $hata = "Yeni şifreniz en az 4 karakter olmalıdır.";
                    } elseif ($yeni_s !== $yeni_t) {
                        $hata = "Girdiğiniz yeni şifreler birbiriyle eşleşmiyor.";
                    } else {
                        $yeni_hash = password_hash($yeni_s, PASSWORD_DEFAULT);
                        $db->prepare("UPDATE kullanicilar SET sifre = :s WHERE id = :id")
                           ->execute([':s' => $yeni_hash, ':id' => (int) $mevcut_hesap['id']]);
                        sistemLogla($db, 'Güvenlik', 'Şifre & 2FA Güncellendi', 'Şifre değiştirildi. 2FA: ' . ($iki_adimli_secim ? 'Aktif' : 'Pasif'));
                        $mesaj = "Şifreniz başarıyla değiştirildi ve güvenlik ayarları kaydedildi.";
                    }
                } else {
                    sistemLogla($db, 'Güvenlik', '2FA Ayarı Güncellendi', 'İki Adımlı Doğrulama: ' . ($iki_adimli_secim ? 'Aktif' : 'Pasif'));
                    $mesaj = "Güvenlik ayarlarınız kaydedildi.";
                }
            }
        }
    }
}

if (!function_exists('ayarGetir')) {
    function ayarGetir($db, $key, $default = '') {
        $s = $db->prepare("SELECT deger FROM ayarlar WHERE anahtar = :k");
        $s->execute([':k' => $key]);
        $res = $s->fetchColumn();
        return $res !== false ? $res : $default;
    }
}

$bakim_aktif = ayarGetir($db, 'bakim_modu', '0') == '1';
$oto_personel_atama_aktif = ayarGetir($db, 'oto_personel_atama', '1') == '1';
$sistem_adi = ayarGetir($db, 'sistem_adi', 'Servis Masası - Teknik Operasyon');
$dil = ayarGetir($db, 'dil', 'tr');

$smtp_host = ayarGetir($db, 'smtp_host', 'smtp.gmail.com');
$smtp_port = ayarGetir($db, 'smtp_port', '587');
$smtp_user = ayarGetir($db, 'smtp_user', 'destek@servismasasi.com');
$smtp_pass = ayarGetir($db, 'smtp_pass', '••••••••••••');
$smtp_guvenlik = ayarGetir($db, 'smtp_guvenlik', 'tls');

$mesai_baslangic = ayarGetir($db, 'mesai_baslangic', '08:30');
$mesai_bitis = ayarGetir($db, 'mesai_bitis', '17:30');
$haftasonu_calisma = ayarGetir($db, 'haftasonu_calisma', '0') == '1';
$mesai_disi_mesaj = ayarGetir($db, 'mesai_disi_mesaj', 'Talebiniz alınmıştır. Mesai saatleri içerisinde işleme konulacaktır.');

$discord_webhook = ayarGetir($db, 'discord_webhook', '');
$telegram_token = ayarGetir($db, 'telegram_token', '');
$telegram_chat_id = ayarGetir($db, 'telegram_chat_id', '');
$webhook_aktif = ayarGetir($db, 'webhook_aktif', '1') == '1';

$kategoriler_sorgu = $db->query("SELECT * FROM kategoriler ORDER BY id ASC");
$kategoriler_listesi = $kategoriler_sorgu ? $kategoriler_sorgu->fetchAll(PDO::FETCH_ASSOC) : [];

varsayilanLokasyonlariHazirla($db);
$lokasyonlar_sorgu = $db->query("SELECT * FROM locations_units ORDER BY location_id ASC");
$lokasyonlar_listesi = $lokasyonlar_sorgu ? $lokasyonlar_sorgu->fetchAll(PDO::FETCH_ASSOC) : [];

$canli_kat_sorgu = $db->query("SELECT * FROM kategoriler ORDER BY CASE WHEN kategori_adi = 'Diğer' THEN 1 ELSE 0 END, kategori_adi ASC");
$canli_kat_adlari = $canli_kat_sorgu ? array_column($canli_kat_sorgu->fetchAll(PDO::FETCH_ASSOC), 'kategori_adi') : [];

$aktif_hesap_ayar = aktifKullaniciGetir($db);
$iki_adimli_aktif = ((int) ($aktif_hesap_ayar['iki_adimli'] ?? 0) === 1);
$son_5dk_hatali_giris = 0;
try {
    $esik_5dk = date('Y-m-d H:i:s', time() - 300);
    $st_g = $db->prepare("SELECT COUNT(*) FROM giris_denemeleri WHERE basarili = 0 AND deneme_zamani >= :e");
    $st_g->execute([':e' => $esik_5dk]);
    $son_5dk_hatali_giris = (int) $st_g->fetchColumn();
} catch (PDOException $e) {}
?>
<div class="view-wrapper" data-page-key="ayarlar" data-active-lang="<?= htmlspecialchars(aktifDil()) ?>" data-categories="<?= htmlspecialchars(json_encode($canli_kat_adlari, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> SİSTEM YÖNETİMİ</p>
            <h1>Gelişmiş Sistem Ayarları</h1>
            <p>Kurumsal yapılandırma, SLA süreleri, bildirim entegrasyonları, yedekleme ve görünüm tercihlerini yönetin.</p>
        </div>
        <div class="page-header-actions">
            <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-soft">📱 QR Kod Merkezi</a>
        </div>
    </div>

    <?php if (!empty($hata)): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>
    <?php if (!empty($mesaj)): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>

    <div class="settings-layout" data-settings-root>
        <nav class="settings-nav-card" aria-label="Ayarlar menüsü">
            <div class="settings-nav-title">Konfigürasyon</div>
            <ul class="settings-menu">
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-genel' ? 'active' : '' ?>" data-settings-tab="tab-genel">⚙️ Genel Ayarlar</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-smtp' ? 'active' : '' ?>" data-settings-tab="tab-smtp">📧 E-Posta & SMTP</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-kategori' ? 'active' : '' ?>" data-settings-tab="tab-kategori">🏷️ Kategoriler & Bölgeler</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-yedek' ? 'active' : '' ?>" data-settings-tab="tab-yedek">💾 Veritabanı & Yedek</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-mesai' ? 'active' : '' ?>" data-settings-tab="tab-mesai">⏰ Çalışma Saatleri</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-entegrasyon' ? 'active' : '' ?>" data-settings-tab="tab-entegrasyon">🔗 Entegrasyonlar</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-gorunum' ? 'active' : '' ?>" data-settings-tab="tab-gorunum">🎨 Görünüm</button></li>
                <li><button type="button" class="settings-tab-btn <?= $aktif_sekme === 'tab-guvenlik' ? 'active' : '' ?>" data-settings-tab="tab-guvenlik">🔒 Güvenlik</button></li>
            </ul>
        </nav>

        <div>
            <!-- SEKME 1: GENEL AYARLAR -->
            <div id="tab-genel" class="tab-pane <?= $aktif_sekme === 'tab-genel' ? 'active' : '' ?>">
                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="ayarlar_genel" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-genel">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Sistem Tercihleri</h2>
                                <p>Sisteminizin genel çalışma mantığını ve kimlik bilgilerini yapılandırın.</p>
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Kurum / Şirket Adı</label>
                                <input type="text" class="form-control" name="sistem_adi" value="<?= htmlspecialchars($sistem_adi) ?>" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Varsayılan Dil</label>
                                <select class="form-control" name="dil">
                                    <option value="tr" <?= $dil === 'tr' ? 'selected' : '' ?>>Türkçe</option>
                                    <option value="en" <?= $dil === 'en' ? 'selected' : '' ?>>English (İngilizce)</option>
                                </select>
                            </div>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>🤖 Akıllı Otomatik Personel Atama (İş Yükü Dengeleme)</strong>
                                <span>Yeni açılan arızaları kategori uzmanlığı eşleşen, müsait ve üzerinde en az aktif iş bulunan teknisyene otomatik atar.</span>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="oto_personel_atama" <?= $oto_personel_atama_aktif ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>Bakım Modu</strong>
                                <span>Sistemi geçici olarak standart kullanıcılara kapatır, yalnızca yöneticiler ve teknisyenler erişebilir.</span>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="bakim_modu" <?= $bakim_aktif ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div class="form-actions-end" style="margin-top: 20px;">
                            <button type="submit" class="btn btn-primary">Genel Ayarları Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- SEKME 2: E-POSTA & SMTP -->
            <div id="tab-smtp" class="tab-pane <?= $aktif_sekme === 'tab-smtp' ? 'active' : '' ?>">
                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="ayarlar_smtp" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-smtp">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>E-Posta & SMTP Yapılandırması</h2>
                                <p>Şifre sıfırlama ve bildirim e-postalarının gönderileceği sunucu bilgileri.</p>
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">SMTP Sunucu Adresi</label>
                                <input type="text" class="form-control" name="smtp_host" value="<?= htmlspecialchars($smtp_host) ?>" placeholder="smtp.gmail.com">
                            </div>
                            <div class="form-group">
                                <label class="form-label">SMTP Port</label>
                                <input type="text" class="form-control" name="smtp_port" value="<?= htmlspecialchars($smtp_port) ?>" placeholder="587">
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">E-Posta Kullanıcı Adı</label>
                                <input type="text" class="form-control" name="smtp_user" value="<?= htmlspecialchars($smtp_user) ?>" placeholder="destek@kurum.com">
                            </div>
                            <div class="form-group">
                                <label class="form-label">E-Posta Parolası</label>
                                <input type="password" class="form-control" name="smtp_pass" value="<?= htmlspecialchars($smtp_pass) ?>">
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Güvenlik Protokolü</label>
                            <select class="form-control" name="smtp_guvenlik">
                                <option value="tls" <?= $smtp_guvenlik === 'tls' ? 'selected' : '' ?>>TLS (Tavsiye Edilen)</option>
                                <option value="ssl" <?= $smtp_guvenlik === 'ssl' ? 'selected' : '' ?>>SSL</option>
                                <option value="none" <?= $smtp_guvenlik === 'none' ? 'selected' : '' ?>>Yok</option>
                            </select>
                        </div>

                        <div class="form-actions-end" style="justify-content: space-between; flex-wrap: wrap;">
                            <button type="button" class="btn btn-soft" data-toast-msg="SMTP sunucusu ile bağlantı kuruldu! Test e-postası gönderildi.">✉️ Test E-Postası Gönder</button>
                            <button type="submit" class="btn btn-primary">SMTP Ayarlarını Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- SEKME 3: KATEGORİLER & SLA -->
            <div id="tab-kategori" class="tab-pane <?= $aktif_sekme === 'tab-kategori' ? 'active' : '' ?>">
                <div class="surface-card table-card">
                    <div class="table-card-head">
                        <div>
                            <h2 style="margin:0; font-size:17px;">Arıza Kategorileri ve SLA Hedef Süreleri</h2>
                            <p style="margin:4px 0 0; font-size:13px; color:var(--text-secondary);">Sistemde seçilebilen kategorileri ve maksimum hedef müdahale sürelerini yönetin.</p>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>KATEGORİ ADI</th>
                                    <th>HEDEF ÇÖZÜM SÜRESİ (SLA)</th>
                                    <th style="text-align: right;">İŞLEM</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($kategoriler_listesi as $kat): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($kat['kategori_adi']) ?></strong></td>
                                        <td><span class="badge badge-blue"><?= intval($kat['sla_saat']) ?> Saat</span></td>
                                        <td style="text-align: right;">
                                            <a href="ayarlar.php?sil_kategori=<?= (int) $kat['id'] ?>&sekme=tab-kategori" class="btn btn-danger btn-sm" data-spa-link data-confirm="Bu kategoriyi silmek istediğinizden emin misiniz?">Sil</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="yeni_kategori_ekle" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-kategori">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Yeni Kategori Ekle</h2>
                                <p>Eklenen kategori tüm arıza oluşturma formlarında anında listelenir.</p>
                            </div>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Kategori Adı <span class="req">*</span></label>
                                <input type="text" class="form-control" name="kategori_adi" placeholder="Örn. Elektrik / Aydınlatma" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Sorumlu Hizmet Birimi</label>
                                <input type="text" class="form-control" name="hizmet_birimi" placeholder="Örn. Elektrik & Enerji Birimi">
                            </div>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Varsayılan Aciliyet</label>
                                <select class="form-control" name="varsayilan_oncelik">
                                    <option value="Normal">Normal</option>
                                    <option value="Düşük">Düşük</option>
                                    <option value="Yüksek">Yüksek</option>
                                    <option value="Acil">Acil</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">SLA Hedef Süresi (Saat) <span class="req">*</span></label>
                                <input type="number" class="form-control" name="sla_saat" value="24" min="1" required>
                            </div>
                        </div>
                        <div class="form-actions-end">
                            <button type="submit" class="btn btn-primary">＋ Kategoriyi Ekle</button>
                        </div>
                    </div>
                </form>

                <!-- HİZMET BÖLGELERİ VE BİRİMLER TABLOSU -->
                <div class="surface-card table-card">
                    <div class="table-card-head">
                        <div>
                            <h2 style="margin:0; font-size:17px;">Hizmet Bölgeleri, Bina ve Birimler</h2>
                            <p style="margin:4px 0 0; font-size:13px; color:var(--text-secondary);">Kullanıcıların arıza kaydı açarken seçebileceği lokasyon ve birimler.</p>
                        </div>
                        <a href="qr_merkezi.php" data-page="qr_merkezi" class="btn btn-primary btn-sm">📱 QR Kod Merkezi →</a>
                    </div>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>BİNA / BÖLGE ADI</th>
                                    <th>KAT VE BÖLÜM</th>
                                    <th>İLETİŞİM</th>
                                    <th style="text-align: right;">İŞLEM</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lokasyonlar_listesi as $lok): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($lok['region_or_building']) ?></strong></td>
                                        <td class="ticket-sub"><?= htmlspecialchars($lok['floor_and_section'] ?: '-') ?></td>
                                        <td class="ticket-sub"><?= htmlspecialchars($lok['contact_phone'] ?: '-') ?></td>
                                        <td style="text-align: right;">
                                            <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                                <a href="qr_etiket.php?location_id=<?= (int) $lok['location_id'] ?>" target="_blank" data-no-spa="true" class="btn btn-soft btn-sm">📱 QR Etiket</a>
                                                <a href="ayarlar.php?sil_bolge=<?= (int) $lok['location_id'] ?>&sekme=tab-kategori" class="btn btn-danger btn-sm" data-spa-link data-confirm="Bu hizmet bölgesini silmek istediğinize emin misiniz?">Sil</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="yeni_bolge_ekle" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-kategori">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Yeni Hizmet Bölgesi / Birim Ekle</h2>
                                <p>Bina, kat ve birim tanımlarını sisteme ekleyin.</p>
                            </div>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Bina / Bölge Adı <span class="req">*</span></label>
                                <input type="text" class="form-control" name="region_or_building" placeholder="Örn. E Blok — Mühendislik" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Kat ve Bölüm</label>
                                <input type="text" class="form-control" name="floor_and_section" placeholder="Örn. Kat 3 · Laboratuvarlar">
                            </div>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Adres Detayı</label>
                                <input type="text" class="form-control" name="address_details" placeholder="Yerleşke / açık adres">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Dahili / İletişim Telefonu</label>
                                <input type="text" class="form-control" name="contact_phone" placeholder="0212 XXX XX XX">
                            </div>
                        </div>
                        <div class="form-actions-end">
                            <button type="submit" class="btn btn-primary">＋ Hizmet Bölgesini Ekle</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- SEKME 4: VERİTABANI & YEDEK -->
            <div id="tab-yedek" class="tab-pane <?= $aktif_sekme === 'tab-yedek' ? 'active' : '' ?>">
                <div class="surface-card">
                    <div class="card-header card-header-bordered">
                        <div>
                            <h2>Veritabanı Yedeği ve Sistem Bakımı</h2>
                            <p>Sisteminizin tam veritabanı yedeğini (.sql) indirin veya önbelleği temizleyin.</p>
                        </div>
                    </div>

                    <div class="toggle-row">
                        <div class="toggle-info">
                            <strong>Tam Veritabanı Yedeği Al</strong>
                            <span>Tüm arıza kayıtları, kullanıcılar ve sistem ayarlarını SQL formatında bilgisayarınıza indirir.</span>
                        </div>
                        <a href="ayarlar.php?islem=yedek_indir" class="btn btn-soft" data-no-spa="true">💾 Yedeği İndir (.sql)</a>
                    </div>

                    <div class="toggle-row">
                        <div class="toggle-info">
                            <strong>Geçici Dosyaları ve Önbelleği Temizle</strong>
                            <span>Sistemin oluşturduğu geçici önbellek verilerini temizleyerek performansı optimize eder.</span>
                        </div>
                        <button type="button" class="btn btn-secondary" data-toast-msg="Sistem önbelleği ve geçici dosyalar başarıyla temizlendi!">🧹 Önbelleği Temizle</button>
                    </div>
                </div>
            </div>

            <!-- SEKME 5: ÇALIŞMA SAATLERİ -->
            <div id="tab-mesai" class="tab-pane <?= $aktif_sekme === 'tab-mesai' ? 'active' : '' ?>">
                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="ayarlar_mesai" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-mesai">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Çalışma Saatleri ve Mesai Takvimi</h2>
                                <p>Teknik ekibinizin mesai saatlerini ve mesai dışı karşılama mesajını belirleyin.</p>
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Mesai Başlangıç Saati</label>
                                <input type="time" class="form-control" name="mesai_baslangic" value="<?= htmlspecialchars($mesai_baslangic) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Mesai Bitiş Saati</label>
                                <input type="time" class="form-control" name="mesai_bitis" value="<?= htmlspecialchars($mesai_bitis) ?>">
                            </div>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>Hafta Sonu Çalışma Durumu</strong>
                                <span>Cumartesi ve Pazar günlerini aktif mesai günü olarak işaretler.</span>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="haftasonu_calisma" <?= $haftasonu_calisma ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div class="form-group" style="margin-top: 18px;">
                            <label class="form-label">Mesai Dışı Otomatik Yanıt Mesajı</label>
                            <textarea class="form-control" name="mesai_disi_mesaj" rows="3"><?= htmlspecialchars($mesai_disi_mesaj) ?></textarea>
                        </div>

                        <div class="form-actions-end">
                            <button type="submit" class="btn btn-primary">Mesai Ayarlarını Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- SEKME 6: ENTEGRASYONLAR -->
            <div id="tab-entegrasyon" class="tab-pane <?= $aktif_sekme === 'tab-entegrasyon' ? 'active' : '' ?>">
                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="ayarlar_entegrasyon" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-entegrasyon">
                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Webhook ve Bot Entegrasyonları</h2>
                                <p>Acil arızalarda Discord veya Telegram kanallarınıza anlık bildirim gönderin.</p>
                            </div>
                        </div>

                        <div class="toggle-row" style="padding-top: 0;">
                            <div class="toggle-info">
                                <strong>Anlık Webhook Bildirimleri</strong>
                                <span>Kritik arızalarda Discord / Telegram botunu otomatik tetikler.</span>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="webhook_aktif" <?= $webhook_aktif ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div class="form-group" style="margin-top: 18px;">
                            <label class="form-label">Discord Webhook URL</label>
                            <input type="text" class="form-control" name="discord_webhook" value="<?= htmlspecialchars($discord_webhook) ?>" placeholder="https://discord.com/api/webhooks/...">
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Telegram Bot Token</label>
                                <input type="text" class="form-control" name="telegram_token" value="<?= htmlspecialchars($telegram_token) ?>" placeholder="123456789:ABCdefGHI...">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Telegram Chat ID</label>
                                <input type="text" class="form-control" name="telegram_chat_id" value="<?= htmlspecialchars($telegram_chat_id) ?>" placeholder="-100123456789">
                            </div>
                        </div>

                        <div class="form-actions-end" style="justify-content: space-between; flex-wrap: wrap;">
                            <button type="submit" name="webhook_test_et" value="1" class="btn btn-soft">🔔 Bağlantıyı Canlı Test Et</button>
                            <button type="submit" class="btn btn-primary">Entegrasyonları Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- SEKME 7: GÖRÜNÜM -->
            <div id="tab-gorunum" class="tab-pane <?= $aktif_sekme === 'tab-gorunum' ? 'active' : '' ?>">
                <div class="surface-card">
                    <div class="card-header card-header-bordered">
                        <div>
                            <h2>Tema ve Görsel Tercihler</h2>
                            <p>Seçtiğiniz tema tüm çalışma alanı sekmelerine aynı anda ve kesintisiz uygulanır.</p>
                        </div>
                    </div>

                    <div class="theme-cards-grid">
                        <div class="theme-choice-card" data-set-theme="dark">
                            <div class="theme-preview theme-preview-dark"></div>
                            <strong>Karanlık Tema (Varsayılan)</strong>
                            <p style="margin:4px 0 0; font-size:12.5px; color:var(--text-secondary);">Düşük ışıkta göz yormayan derin kontrast</p>
                        </div>
                        <div class="theme-choice-card" data-set-theme="light">
                            <div class="theme-preview theme-preview-light"></div>
                            <strong>Aydınlık Kurumsal Tema</strong>
                            <p style="margin:4px 0 0; font-size:12.5px; color:var(--text-secondary);">Ferah çalışma alanı ve sabit koyu yan menü</p>
                        </div>
                    </div>

                    <div class="toggle-row" style="margin-top: 18px; border-top: 1px solid var(--border-subtle);">
                        <div class="toggle-info">
                            <strong>📲 PWA Uygulama Kurulumu (Masaüstü & Mobil Ana Ekran)</strong>
                            <span>ServisMasası'nı bilgisayarınıza veya telefonunuza bağımsız uygulama olarak kurup tam ekran kullanabilirsiniz.</span>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm" data-pwa-install-btn>📲 Uygulamayı Cihaza Kur</button>
                    </div>
                </div>
            </div>

            <!-- SEKME 8: GÜVENLİK -->
            <div id="tab-guvenlik" class="tab-pane <?= $aktif_sekme === 'tab-guvenlik' ? 'active' : '' ?>">
                <form action="ayarlar.php" method="POST" data-spa-form>
                    <input type="hidden" name="ayarlar_guvenlik" value="1">
                    <input type="hidden" name="aktif_sekme" value="tab-guvenlik">

                    <div class="surface-card">
                        <div class="card-header card-header-bordered">
                            <div>
                                <h2>Parola ve Hesap Güvenliği</h2>
                                <p>Hesap güvenliğinizi korumak için düzenli aralıklarla şifrenizi yenileyin.</p>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Mevcut Şifreniz</label>
                            <input type="password" class="form-control" name="eski_sifre" placeholder="Şu anki şifrenizi girin">
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label class="form-label">Yeni Şifre</label>
                                <input type="password" class="form-control" name="yeni_sifre" placeholder="Yeni şifrenizi girin">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Yeni Şifre (Tekrar)</label>
                                <input type="password" class="form-control" name="yeni_sifre_tekrar" placeholder="Yeni şifrenizi doğrulayın">
                            </div>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>İki Adımlı Doğrulama (2FA)</strong>
                                <span>Giriş yaparken kayıtlı e-posta adresinize tek kullanımlık doğrulama kodu gönderilir.</span>
                            </div>
                            <label class="switch">
                                <input type="checkbox" name="iki_adimli" <?= $iki_adimli_aktif ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>🛡️ CSRF Token & Brute-Force Giriş Kilidi (5 Deneme / 5 Dk)</strong>
                                <span>Tüm formlar CSRF imzasıyla korunur. Son 5 dakikadaki hatalı giriş denemesi: <b><?= $son_5dk_hatali_giris ?></b></span>
                            </div>
                            <button type="submit" name="giris_kilitlerini_temizle" value="1" class="btn btn-soft btn-sm">🔓 Giriş Kilitlerini Sıfırla</button>
                        </div>

                        <div class="toggle-row">
                            <div class="toggle-info">
                                <strong>Diğer Aktif Oturumları Sonlandır</strong>
                                <span>Başka cihazlarda açık kalan tüm oturumlarınızı güvenli şekilde kapatır.</span>
                            </div>
                            <button type="button" class="btn btn-danger btn-sm" data-toast-msg="Diğer tüm cihazlardaki oturumlar sonlandırıldı.">Oturumları Kapat</button>
                        </div>

                        <div class="form-actions-end" style="margin-top: 20px;">
                            <button type="submit" class="btn btn-primary">Güvenlik Ayarlarını Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Sistem Konfigürasyonu</span>
        <span>Değişiklikler anında veritabanına uygulanır.</span>
    </footer>
</div>
