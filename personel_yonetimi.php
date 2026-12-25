<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['sil_personel'])) {
    header("Location: admin.php?sayfa=personel_yonetimi");
    exit;
}

$mesaj = '';
$hata = '';

// 1. YENİ TEKNİK PERSONEL / HESAP EKLEME (Tablo 12 — E-Posta ve Telefon Zorunlu)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['yeni_personel_ekle'])) {
    $ad_soyad = trim($_POST['ad_soyad'] ?? '');
    $kadi = trim($_POST['kullanici_adi'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $telefon = trim($_POST['telefon'] ?? '');
    $sifre_ham = (string) ($_POST['sifre'] ?? '');
    $hesap_rolu = rolNormalizeEt($_POST['hesap_rolu'] ?? 'personel');
    $unvan = trim($_POST['staff_title'] ?? 'Teknik Servis Uzmanı');
    $uzmanlik = trim($_POST['expertise_area'] ?? 'Genel Bakım');
    $vardiya = trim($_POST['shift_hours'] ?? '08:30 - 17:30');
    $bolge = trim($_POST['service_region'] ?? 'Merkez Kampüs');
    $dil_tercihi = $_POST['dil_tercihi'] ?? 'varsayilan';
    if (!in_array($dil_tercihi, ['varsayilan', 'tr', 'en'], true)) {
        $dil_tercihi = 'varsayilan';
    }

    if ($ad_soyad === '' || $kadi === '' || $email === '' || $telefon === '' || strlen($sifre_ham) < 4) {
        $hata = "Ad soyad, kullanıcı adı, e-posta adresi, telefon numarası ve en az 4 karakterli şifre zorunludur.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = "Lütfen geçerli bir e-posta adresi girin. Tüm hesaplar için e-posta zorunludur.";
    } elseif (!telefonGecerliMi($telefon)) {
        $hata = "Lütfen geçerli bir telefon numarası girin (en az 10 rakam). Tüm hesaplar için telefon zorunludur.";
    } else {
        $var_mi = $db->prepare("SELECT id FROM kullanicilar WHERE kullanici_adi = :k OR email = :e LIMIT 1");
        $var_mi->execute([':k' => $kadi, ':e' => $email]);
        if ($var_mi->fetchColumn()) {
            $hata = "Bu kullanıcı adı veya e-posta adresi zaten sistemde kayıtlı.";
        } else {
            $hash = password_hash($sifre_ham, PASSWORD_DEFAULT);
            $ins = $db->prepare("INSERT INTO kullanicilar (kullanici_adi, sifre, ad_soyad, email, telefon, adres_birim, rol, dil_tercihi) VALUES (:k, :s, :ad, :e, :tel, :bolge, :rol, :dil)");
            $ins->execute([
                ':k' => $kadi,
                ':s' => $hash,
                ':ad' => $ad_soyad,
                ':e' => $email,
                ':tel' => $telefon,
                ':bolge' => $bolge,
                ':rol' => $hesap_rolu,
                ':dil' => $dil_tercihi
            ]);
            $yeni_uid = (int) $db->lastInsertId();

            if ($hesap_rolu === 'personel') {
                $db->prepare("INSERT INTO technical_staff (user_id, staff_title, expertise_area, shift_hours, service_region, is_available) VALUES (:uid, :unvan, :uzm, :var, :bolge, 1)")
                   ->execute([
                       ':uid' => $yeni_uid,
                       ':unvan' => $unvan,
                       ':uzm' => $uzmanlik,
                       ':var' => $vardiya,
                       ':bolge' => $bolge
                   ]);
                sistemLogla($db, 'Personel Yönetimi', 'Teknik Personel Eklendi', "{$ad_soyad} (@{$kadi}) - Uzmanlık: {$uzmanlik}");
                $mesaj = "{$ad_soyad} teknik personel kadrosuna başarıyla eklendi.";
            } elseif ($hesap_rolu === 'kullanici') {
                $musteri_kodu = 'MUS-' . str_pad((string) $yeni_uid, 4, '0', STR_PAD_LEFT);
                $db->prepare("INSERT IGNORE INTO customers (user_id, customer_code, company_or_unit_name, address_text) VALUES (:uid, :kod, :birim, :adres)")
                   ->execute([':uid' => $yeni_uid, ':kod' => $musteri_kodu, ':birim' => $bolge ?: 'Genel Birim', ':adres' => $bolge]);
                sistemLogla($db, 'Hesap Yönetimi', 'Kullanıcı Hesabı Eklendi', "{$ad_soyad} (@{$kadi}) hesabı oluşturuldu.");
                $mesaj = "{$ad_soyad} kullanıcı hesabı başarıyla oluşturuldu.";
            } else {
                sistemLogla($db, 'Hesap Yönetimi', 'Yönetici Hesabı Eklendi', "{$ad_soyad} (@{$kadi}) yönetici hesabı oluşturuldu.");
                $mesaj = "{$ad_soyad} yönetici hesabı başarıyla oluşturuldu.";
            }
        }
    }
}

// 2. KULLANICIYA / PERSONELE ŞİFRE VE ZORUNLU İLETİŞİM BİLGİSİ ATAMA (Tablo 14)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sifre_ata_islem'])) {
    $hedef_uid = (int) ($_POST['hedef_user_id'] ?? 0);
    $yeni_sifre = (string) ($_POST['atanan_sifre'] ?? '');
    $yeni_email = trim($_POST['atanan_email'] ?? '');
    $yeni_telefon = trim($_POST['atanan_telefon'] ?? '');

    if ($hedef_uid <= 0) {
        $hata = "Lütfen işlem yapılacak hesabı seçin.";
    } elseif ($yeni_email === '' || !filter_var($yeni_email, FILTER_VALIDATE_EMAIL)) {
        $hata = "Tüm hesaplar için geçerli bir e-posta adresi girilmesi zorunludur.";
    } elseif ($yeni_telefon === '' || !telefonGecerliMi($yeni_telefon)) {
        $hata = "Tüm hesaplar için geçerli bir telefon numarası girilmesi zorunludur (en az 10 rakam).";
    } elseif ($yeni_sifre !== '' && strlen($yeni_sifre) < 4) {
        $hata = "Yeni şifre belirliyorsanız en az 4 karakter olmalıdır.";
    } else {
        $eposta_cakisma = $db->prepare("SELECT id FROM kullanicilar WHERE email = :e AND id != :id LIMIT 1");
        $eposta_cakisma->execute([':e' => $yeni_email, ':id' => $hedef_uid]);
        if ($eposta_cakisma->fetchColumn()) {
            $hata = "Girdiğiniz e-posta adresi başka bir hesap tarafından kullanılıyor.";
        } else {
            $u_sorgu = $db->prepare("SELECT kullanici_adi, ad_soyad FROM kullanicilar WHERE id = :id LIMIT 1");
            $u_sorgu->execute([':id' => $hedef_uid]);
            $hedef_k = $u_sorgu->fetch(PDO::FETCH_ASSOC);

            if ($hedef_k) {
                if ($yeni_sifre !== '') {
                    $hash = password_hash($yeni_sifre, PASSWORD_DEFAULT);
                    $db->prepare("UPDATE kullanicilar SET sifre = :s, email = :e, telefon = :tel, reset_token = NULL WHERE id = :id")
                       ->execute([':s' => $hash, ':e' => $yeni_email, ':tel' => $yeni_telefon, ':id' => $hedef_uid]);
                    sistemLogla($db, 'Kullanıcı & Personel', 'Şifre & İletişim Güncellendi', "{$hedef_k['kullanici_adi']} hesabının şifre ve iletişim bilgileri güncellendi.");
                    $mesaj = ($hedef_k['ad_soyad'] ?: $hedef_k['kullanici_adi']) . " hesabının şifresi ve iletişim bilgileri güncellendi.";
                } else {
                    $db->prepare("UPDATE kullanicilar SET email = :e, telefon = :tel WHERE id = :id")
                       ->execute([':e' => $yeni_email, ':tel' => $yeni_telefon, ':id' => $hedef_uid]);
                    sistemLogla($db, 'Kullanıcı & Personel', 'İletişim Bilgisi Güncellendi', "{$hedef_k['kullanici_adi']} hesabının e-posta ve telefon bilgileri güncellendi.");
                    $mesaj = ($hedef_k['ad_soyad'] ?: $hedef_k['kullanici_adi']) . " hesabının e-posta ve telefon bilgileri güncellendi.";
                }
            }
        }
    }
}

// 3. TEKNİK PERSONEL SİLME (Tablo 13)
if (isset($_GET['sil_personel'])) {
    $sil_uid = (int) $_GET['sil_personel'];
    $p_bul = $db->prepare("SELECT kullanici_adi, ad_soyad FROM kullanicilar WHERE id = :id AND LOWER(rol) IN ('personel', 'teknisyen') LIMIT 1");
    $p_bul->execute([':id' => $sil_uid]);
    $silinecek = $p_bul->fetch(PDO::FETCH_ASSOC);

    if ($silinecek) {
        kullaniciIliskileriniTemizle($db, $sil_uid, (string) ($silinecek['kullanici_adi'] ?? ''));
        $db->prepare("DELETE FROM kullanicilar WHERE id = :uid")->execute([':uid' => $sil_uid]);

        sistemLogla($db, 'Personel Yönetimi', 'Teknik Personel Silindi', "{$silinecek['ad_soyad']} (@{$silinecek['kullanici_adi']}) kaydı silindi.");
        $mesaj = "Teknik personel kaydı sistemden kaldırıldı.";
    }
    if (!$is_partial) {
        header("Location: admin.php?sayfa=personel_yonetimi");
        exit;
    }
}

// Personelleri ve aktif görev sayılarını çekelim
$personeller_sql = "
    SELECT k.id, k.kullanici_adi, k.ad_soyad, k.email, k.telefon,
           ts.staff_title, ts.expertise_area, ts.shift_hours, ts.service_region, ts.is_available,
           (SELECT COUNT(*) FROM arizalar a WHERE a.assigned_staff_id = k.id AND a.durum NOT IN ('Çözüldü', 'İptal Edildi')) AS aktif_is,
           (SELECT COUNT(*) FROM arizalar a WHERE a.assigned_staff_id = k.id AND a.durum = 'Çözüldü') AS cozulen_is
    FROM kullanicilar k
    LEFT JOIN technical_staff ts ON ts.user_id = k.id
    WHERE LOWER(k.rol) IN ('personel', 'teknisyen')
    ORDER BY k.id DESC
";
$personel_listesi = $db->query($personeller_sql)->fetchAll(PDO::FETCH_ASSOC);

// Şifre ve iletişim atama için tüm kullanıcılar ve personeller
$tum_hesaplar = $db->query("SELECT id, kullanici_adi, ad_soyad, email, telefon, rol FROM kullanicilar ORDER BY rol ASC, kullanici_adi ASC")->fetchAll(PDO::FETCH_ASSOC);

$kategoriler_uzm = $db->query("SELECT kategori_adi FROM kategoriler ORDER BY kategori_adi ASC")->fetchAll(PDO::FETCH_COLUMN);
?>
<div class="view-wrapper" data-page-key="personel_yonetimi">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> EKİP VE YETKİ YÖNETİMİ</p>
            <h1>Teknik Personel & Şifre Yönetimi</h1>
            <p>Teknik servis personellerini yönetin, uzmanlık alanlarını tanımlayın ve hesaplara güvenli şifre ataması yapın.</p>
        </div>
    </div>

    <?php if ($mesaj !== ''): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>
    <?php if ($hata !== ''): ?>
        <div class="alert error">! <?= htmlspecialchars($hata) ?></div>
    <?php endif; ?>

    <!-- Personel Kadro Tablosu -->
    <section class="surface-card table-card">
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>Görevli Teknik Personeller</h2>
                <span class="count-pill"><?= count($personel_listesi) ?> personel</span>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (count($personel_listesi) > 0): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>PERSONEL & İLETİŞİM</th>
                            <th>UZMANLIK & UNVAN</th>
                            <th>VARDİYA & BÖLGE</th>
                            <th>DURUM</th>
                            <th>AKTİF / ÇÖZÜLEN</th>
                            <th style="text-align: right;">İŞLEM</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($personel_listesi as $p):
                            $p_ad = ($p['ad_soyad'] ?? '') ?: $p['kullanici_adi'];
                            $musait = ($p['is_available'] ?? 1) == 1;
                        ?>
                            <tr>
                                <td>
                                    <div class="ticket-cell-main">
                                        <span class="ticket-title"><?= htmlspecialchars($p_ad) ?> <small style="font-weight:500; color:var(--text-muted);">(@<?= htmlspecialchars($p['kullanici_adi']) ?>)</small></span>
                                        <span class="ticket-sub">
                                            ✉️ <?= htmlspecialchars(($p['email'] ?? '') ?: 'Eksik E-posta') ?>
                                            · 📞 <?= htmlspecialchars(($p['telefon'] ?? '') ?: 'Eksik Telefon') ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <span class="category-chip"><?= htmlspecialchars($p['expertise_area'] ?: 'Genel Teknik') ?></span>
                                    <div class="ticket-sub" style="margin-top:4px;"><?= htmlspecialchars($p['staff_title'] ?: 'Teknisyen') ?></div>
                                </td>
                                <td>
                                    <div><?= htmlspecialchars($p['shift_hours'] ?: '08:30 - 17:30') ?></div>
                                    <div class="ticket-sub"><?= htmlspecialchars($p['service_region'] ?: 'Merkez') ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $musait ? 'badge-emerald' : 'badge-amber' ?>">
                                        <?= $musait ? 'Müsait' : 'Sahada / Meşgul' ?>
                                    </span>
                                </td>
                                <td>
                                    <strong><?= (int) $p['aktif_is'] ?></strong> aktif · <span class="ticket-sub"><?= (int) $p['cozulen_is'] ?> çözüldü</span>
                                </td>
                                <td>
                                    <div style="display:flex; justify-content:flex-end;">
                                        <a href="personel_yonetimi.php?sil_personel=<?= (int) $p['id'] ?>" class="btn btn-danger btn-sm" data-spa-link data-confirm="<?= htmlspecialchars($p_ad) ?> personel kaydını silmek istediğinize emin misiniz?">Sil</a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <strong>Kayıtlı teknik personel bulunmuyor</strong>
                    <p>Aşağıdaki formu kullanarak yeni teknik servis personeli ekleyebilirsiniz.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <div class="split-grid-2">
        <!-- Yeni Teknik Personel / Hesap Ekleme Formu -->
        <section class="surface-card">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>➕ Yeni Teknik Personel / Hesap Ekle</h2>
                    <p>Tüm hesaplar için e-posta adresi ve telefon numarası girilmesi zorunludur.</p>
                </div>
            </div>

            <form action="personel_yonetimi.php" method="POST" data-spa-form>
                <input type="hidden" name="yeni_personel_ekle" value="1">

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Adı Soyadı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="ad_soyad" placeholder="Örn: Can Yıldız" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kullanıcı Adı <span class="req">*</span></label>
                        <input type="text" class="form-control" name="kullanici_adi" placeholder="Örn: canyildiz" required>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">E-Posta Adresi <span class="req">*</span></label>
                        <input type="email" class="form-control" name="email" placeholder="can@servismasasi.com" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">İletişim Telefonu <span class="req">*</span></label>
                        <input type="tel" class="form-control" name="telefon" placeholder="05XX XXX XX XX" minlength="10" maxlength="20" required>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Hesap Rolü <span class="req">*</span></label>
                        <select class="form-control" name="hesap_rolu" required>
                            <option value="personel">Teknik Servis Personeli</option>
                            <option value="kullanici">Kullanıcı (Müşteri)</option>
                            <option value="admin">Admin (Sistem Yöneticisi)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Uzmanlık Alanı <span class="req">*</span></label>
                        <select class="form-control" name="expertise_area" required>
                            <?php foreach ($kategoriler_uzm as $ku): ?>
                                <option value="<?= htmlspecialchars($ku) ?>"><?= htmlspecialchars($ku) ?></option>
                            <?php endforeach; ?>
                            <option value="Elektrik & Tesisat">Elektrik & Tesisat</option>
                            <option value="Genel Bakım & Onarım">Genel Bakım & Onarım</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Unvan</label>
                        <input type="text" class="form-control" name="staff_title" value="Kıdemli Teknik Uzman">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Çalışma Vardiyası</label>
                        <input type="text" class="form-control" name="shift_hours" value="08:30 - 17:30">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Görev Bölgesi / Birim</label>
                    <input type="text" class="form-control" name="service_region" value="Tüm Bloklar / Merkez">
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">Başlangıç Giriş Şifresi <span class="req">*</span></label>
                        <input type="password" class="form-control" name="sifre" minlength="4" placeholder="En az 4 karakterli şifre" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Dil Tercihi</label>
                        <select class="form-control" name="dil_tercihi">
                            <option value="varsayilan">Sistem Varsayılanı (Otomatik)</option>
                            <option value="tr">Türkçe</option>
                            <option value="en">English (İngilizce)</option>
                        </select>
                    </div>
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-primary">Hesabı Kaydet →</button>
                </div>
            </form>
        </section>

        <!-- Şifre ve Zorunlu İletişim Güncelleme Formu -->
        <section class="surface-card" style="margin-bottom: 0;">
            <div class="card-header card-header-bordered">
                <div>
                    <h2>🔑 Hesap Şifre & İletişim Bilgisi Güncelle</h2>
                    <p>Seçilen hesabın e-posta, telefon ve giriş şifresini güvenli olarak yönetin.</p>
                </div>
            </div>

            <form action="personel_yonetimi.php" method="POST" data-spa-form>
                <input type="hidden" name="sifre_ata_islem" value="1">

                <div class="form-group">
                    <label class="form-label">Hesap Seçin <span class="req">*</span></label>
                    <select class="form-control" name="hedef_user_id" data-account-picker required>
                        <option value="" data-email="" data-telefon="">Kullanıcı veya Personel seçin...</option>
                        <?php foreach ($tum_hesaplar as $th):
                            $rol_kisa = rolEtiketiGetir($th['rol']);
                            $isim = ($th['ad_soyad'] ?? '') ?: $th['kullanici_adi'];
                            $eksik_etiket = hesapIletisimEksikMi($th) ? ' ⚠️ [Eksik İletişim]' : '';
                        ?>
                            <option
                                value="<?= (int) $th['id'] ?>"
                                data-email="<?= htmlspecialchars($th['email'] ?? '') ?>"
                                data-telefon="<?= htmlspecialchars($th['telefon'] ?? '') ?>"
                            >
                                <?= htmlspecialchars($isim . " (@{$th['kullanici_adi']}) — " . $rol_kisa . $eksik_etiket) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid-2">
                    <div class="form-group">
                        <label class="form-label">E-Posta Adresi <span class="req">*</span></label>
                        <input type="email" class="form-control" name="atanan_email" id="atanan-email-input" placeholder="ornek@servismasasi.com" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">İletişim Telefonu <span class="req">*</span></label>
                        <input type="tel" class="form-control" name="atanan_telefon" id="atanan-telefon-input" placeholder="05XX XXX XX XX" minlength="10" maxlength="20" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Yeni Şifre (Değiştirmek için doldurun)</label>
                    <input type="password" class="form-control" name="atanan_sifre" minlength="4" placeholder="Şifreyi değiştirmek istemiyorsanız boş bırakın">
                </div>

                <div class="form-actions-end">
                    <button type="submit" class="btn btn-emerald">Bilgileri Güncelle ve Kaydet</button>
                </div>
            </form>
        </section>
    </div>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — İnsan Kaynakları & Yetkilendirme</span>
        <span>Tüm şifreler password_hash (Bcrypt) ile şifrelenerek saklanır.</span>
    </footer>
</div>
