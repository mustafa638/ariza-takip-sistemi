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
$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');

if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: " . panelSayfasiGetir($_SESSION['rol'] ?? 'kullanici') . "?sayfa=bildirimler");
    exit;
}

$mesaj = '';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $email_yeni_ariza = isset($_POST['email_yeni_ariza']) ? 1 : 0;
    $email_durum_degisimi = isset($_POST['email_durum_degisimi']) ? 1 : 0;
    $email_yorum_eklendi = isset($_POST['email_yorum_eklendi']) ? 1 : 0;
    $email_acil_ariza = isset($_POST['email_acil_ariza']) ? 1 : 0;
    $email_ozet_siklik = $_POST['email_ozet_siklik'] ?? 'gunluk';
    $sesli_uyari = isset($_POST['sesli_uyari']) ? 1 : 0;
    $ses_tonu = $_POST['ses_tonu'] ?? 'chime';
    $tarayici_bildirimi = isset($_POST['tarayici_bildirimi']) ? 1 : 0;
    $sms_acil = isset($_POST['sms_acil']) ? 1 : 0;
    $sms_telefon = trim($_POST['sms_telefon'] ?? '');
    $sessiz_saatler = isset($_POST['sessiz_saatler']) ? 1 : 0;
    $sessiz_baslangic = $_POST['sessiz_baslangic'] ?? '22:00';
    $sessiz_bitis = $_POST['sessiz_bitis'] ?? '08:00';
    $haftasonu_sessiz = isset($_POST['haftasonu_sessiz']) ? 1 : 0;

    $sql = "INSERT INTO bildirim_tercihleri (
        kullanici_adi, email_yeni_ariza, email_durum_degisimi, email_yorum_eklendi, 
        email_acil_ariza, email_ozet_siklik, sesli_uyari, ses_tonu, tarayici_bildirimi, 
        sms_acil, sms_telefon, sessiz_saatler, sessiz_baslangic, sessiz_bitis, haftasonu_sessiz
    ) VALUES (
        :kadi, :e_yeni, :e_durum, :e_yorum, :e_acil, :e_ozet, :s_uyari, :s_ton, :t_bildirim,
        :sms_a, :sms_t, :ss_saat, :ss_bas, :ss_bit, :hs_sessiz
    ) ON DUPLICATE KEY UPDATE 
        email_yeni_ariza = VALUES(email_yeni_ariza),
        email_durum_degisimi = VALUES(email_durum_degisimi),
        email_yorum_eklendi = VALUES(email_yorum_eklendi),
        email_acil_ariza = VALUES(email_acil_ariza),
        email_ozet_siklik = VALUES(email_ozet_siklik),
        sesli_uyari = VALUES(sesli_uyari),
        ses_tonu = VALUES(ses_tonu),
        tarayici_bildirimi = VALUES(tarayici_bildirimi),
        sms_acil = VALUES(sms_acil),
        sms_telefon = VALUES(sms_telefon),
        sessiz_saatler = VALUES(sessiz_saatler),
        sessiz_baslangic = VALUES(sessiz_baslangic),
        sessiz_bitis = VALUES(sessiz_bitis),
        haftasonu_sessiz = VALUES(haftasonu_sessiz)";

    $stmt = $db->prepare($sql);
    $sonuc = $stmt->execute([
        ':kadi' => $kullanici_adi,
        ':e_yeni' => $email_yeni_ariza,
        ':e_durum' => $email_durum_degisimi,
        ':e_yorum' => $email_yorum_eklendi,
        ':e_acil' => $email_acil_ariza,
        ':e_ozet' => $email_ozet_siklik,
        ':s_uyari' => $sesli_uyari,
        ':s_ton' => $ses_tonu,
        ':t_bildirim' => $tarayici_bildirimi,
        ':sms_a' => $sms_acil,
        ':sms_t' => $sms_telefon,
        ':ss_saat' => $sessiz_saatler,
        ':ss_bas' => $sessiz_baslangic,
        ':ss_bit' => $sessiz_bitis,
        ':hs_sessiz' => $haftasonu_sessiz
    ]);

    if ($sonuc) {
        $mesaj = "Bildirim tercihleriniz başarıyla kaydedildi.";
    }
}

$stmt = $db->prepare("SELECT * FROM bildirim_tercihleri WHERE kullanici_adi = :kadi");
$stmt->execute([':kadi' => $kullanici_adi]);
$ayar = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ayar) {
    $ayar = [
        'email_yeni_ariza' => 1,
        'email_durum_degisimi' => 1,
        'email_yorum_eklendi' => 1,
        'email_acil_ariza' => 1,
        'email_ozet_siklik' => 'gunluk',
        'sesli_uyari' => 1,
        'ses_tonu' => 'chime',
        'tarayici_bildirimi' => 0,
        'sms_acil' => 0,
        'sms_telefon' => '',
        'sessiz_saatler' => 0,
        'sessiz_baslangic' => '22:00:00',
        'sessiz_bitis' => '08:00:00',
        'haftasonu_sessiz' => 1
    ];
}
?>
<div class="view-wrapper" data-page-key="bildirimler">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> KİŞİSEL TERCİHLER</p>
            <h1>Bildirim Tercihleri</h1>
            <p>Hangi durumlarda, hangi kanallardan ve ne sıklıkla bildirim almak istediğinizi özelleştirin.</p>
        </div>
    </div>

    <?php if (!empty($mesaj)): ?>
        <div class="alert success">✓ <?= htmlspecialchars($mesaj) ?></div>
    <?php endif; ?>

    <form action="bildirimler.php" method="POST" data-spa-form>
        <div class="equal-grid-2">
            <!-- KART 1: E-POSTA BİLDİRİMLERİ -->
            <section class="surface-card">
                <div class="card-header card-header-bordered">
                    <div>
                        <h2>📧 E-Posta Bildirim Kanalları</h2>
                        <p>Kayıtlı e-posta adresinize iletilecek otomatik uyarılar</p>
                    </div>
                </div>

                <div class="toggle-row" style="padding-top: 0;">
                    <div class="toggle-info">
                        <strong>Yeni Arıza Kaydı Oluşturulduğunda</strong>
                        <span>Sistemde yeni bir kayıt açıldığında anında bilgi verilir.</span>
                    </div>
                    <label class="switch">
                        <input type="checkbox" name="email_yeni_ariza" <?= $ayar['email_yeni_ariza'] ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                </div>

                <div class="toggle-row">
                    <div class="toggle-info">
                        <strong>Arıza Durumu Değiştiğinde</strong>
                        <span>İşlemde, Beklemede veya Çözüldü geçişlerinde e-posta gönderilir.</span>
                    </div>
                    <label class="switch">
                        <input type="checkbox" name="email_durum_degisimi" <?= $ayar['email_durum_degisimi'] ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                </div>

                <div class="toggle-row">
                    <div class="toggle-info">
                        <strong>Yeni Yorum veya Not Eklendiğinde</strong>
                        <span>Servis kaydına teknik not eklendiğinde haberdar edilirsiniz.</span>
                    </div>
                    <label class="switch">
                        <input type="checkbox" name="email_yorum_eklendi" <?= $ayar['email_yorum_eklendi'] ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                </div>

                <div class="toggle-row">
                    <div class="toggle-info">
                        <strong>Kritik / Acil Öncelikli Arızalar</strong>
                        <span>Diğer tercihler kapalı olsa dahi kritik kayıtlarda uyarı gönderilir.</span>
                    </div>
                    <label class="switch">
                        <input type="checkbox" name="email_acil_ariza" <?= $ayar['email_acil_ariza'] ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                </div>

                <div class="form-group" style="margin-top: 18px; margin-bottom: 0;">
                    <label class="form-label">Özet Rapor Gönderim Sıklığı</label>
                    <select class="form-control" name="email_ozet_siklik">
                        <option value="anlik" <?= $ayar['email_ozet_siklik'] == 'anlik' ? 'selected' : '' ?>>Anlık (Her işlemde)</option>
                        <option value="gunluk" <?= $ayar['email_ozet_siklik'] == 'gunluk' ? 'selected' : '' ?>>Günlük Özet (Her gün 18:00)</option>
                        <option value="haftalik" <?= $ayar['email_ozet_siklik'] == 'haftalik' ? 'selected' : '' ?>>Haftalık Özet (Pazartesi Sabah)</option>
                        <option value="kapali" <?= $ayar['email_ozet_siklik'] == 'kapali' ? 'selected' : '' ?>>Özet Rapor Gönderme</option>
                    </select>
                </div>
            </section>

            <!-- KART 2: SİSTEM İÇİ VE SESLİ UYARILAR + SESSİZ SAATLER -->
            <div style="display: flex; flex-direction: column; gap: 20px;">
                <section class="surface-card" style="margin-bottom: 0;">
                    <div class="card-header card-header-bordered">
                        <div>
                            <h2>🔔 Sistem İçi & Sesli Uyarılar</h2>
                            <p>Tarayıcı açıkken gösterilecek görsel ve sesli bildirimler</p>
                        </div>
                    </div>

                    <div class="toggle-row" style="padding-top: 0;">
                        <div class="toggle-info">
                            <strong>Canlı Sesli Bildirim Efekti</strong>
                            <span>Yeni bir bildirim geldiğinde seçili ses tonu çalınır.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="sesli_uyari" <?= $ayar['sesli_uyari'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>

                    <div class="toggle-row">
                        <div class="toggle-info">
                            <strong>Masaüstü Tarayıcı (Push) Bildirimleri</strong>
                            <span>Sekme arka planda olsa dahi sağ alt köşede bildirim kartı gösterilir.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="tarayici_bildirimi" <?= $ayar['tarayici_bildirimi'] ? 'checked' : '' ?> data-request-push-permission>
                            <span class="slider"></span>
                        </label>
                    </div>

                    <div class="form-group" style="margin-top: 18px; margin-bottom: 0;">
                        <label class="form-label">Uyarı Ses Tonu Seçimi</label>
                        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                            <select class="form-control" name="ses_tonu" id="ses_tonu_select" style="flex: 1; min-width: 180px;">
                                <option value="chime" <?= $ayar['ses_tonu'] == 'chime' ? 'selected' : '' ?>>🎵 Zarif Melodi (Chime)</option>
                                <option value="radar" <?= $ayar['ses_tonu'] == 'radar' ? 'selected' : '' ?>>🚨 Radar / Dijital Bip</option>
                                <option value="bell" <?= $ayar['ses_tonu'] == 'bell' ? 'selected' : '' ?>>🔔 Klasik Zil Sesi</option>
                                <option value="subtle" <?= $ayar['ses_tonu'] == 'subtle' ? 'selected' : '' ?>>💡 Yumuşak Tık Sesi</option>
                            </select>
                            <button type="button" class="btn btn-soft" data-test-sound>▶️ Sesi Test Et</button>
                        </div>
                    </div>
                </section>

                <section class="surface-card" style="margin-bottom: 0;">
                    <div class="card-header card-header-bordered">
                        <div>
                            <h2>🌙 Sessiz Saatler & SMS Uyarısı</h2>
                            <p>Mesai dışı sessiz mod ve acil durum SMS yapılandırması</p>
                        </div>
                    </div>

                    <div class="toggle-row" style="padding-top: 0;">
                        <div class="toggle-info">
                            <strong>Sessiz Saatler Modu</strong>
                            <span>Belirtilen saat aralığında acil olmayan uyarıları susturur.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="sessiz_saatler" <?= $ayar['sessiz_saatler'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>

                    <div class="toggle-row">
                        <div class="toggle-info">
                            <strong>Hafta Sonu Tamamen Sessize Al</strong>
                            <span>Cumartesi ve Pazar günleri genel bildirimleri askıya alır.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="haftasonu_sessiz" <?= $ayar['haftasonu_sessiz'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>

                    <div class="form-grid-2" style="margin-top: 16px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label">Sessiz Başlangıç</label>
                            <input type="time" class="form-control" name="sessiz_baslangic" value="<?= htmlspecialchars(substr($ayar['sessiz_baslangic'], 0, 5)) ?>">
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label">Sessiz Bitiş</label>
                            <input type="time" class="form-control" name="sessiz_bitis" value="<?= htmlspecialchars(substr($ayar['sessiz_bitis'], 0, 5)) ?>">
                        </div>
                    </div>

                    <div class="toggle-row" style="margin-top: 8px;">
                        <div class="toggle-info">
                            <strong>Kritik Kriz Durumlarında SMS Gönder</strong>
                            <span>Sistem genelini etkileyen acil kayıtlarda SMS ile bilgilendirir.</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" name="sms_acil" <?= $ayar['sms_acil'] ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                    </div>

                    <div class="form-group" style="margin-top: 14px; margin-bottom: 0;">
                        <label class="form-label">SMS Telefon Numarası</label>
                        <input type="text" class="form-control" name="sms_telefon" value="<?= htmlspecialchars($ayar['sms_telefon'] ?? '') ?>" placeholder="05XX XXX XX XX">
                    </div>
                </section>
            </div>
        </div>

        <div class="form-actions-end">
            <button type="submit" class="btn btn-primary">
                <svg viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                Bildirim Tercihlerini Kaydet
            </button>
        </div>
    </form>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Bildirim Yönetimi</span>
        <span>Tercihleriniz hesabınıza özel olarak saklanır.</span>
    </footer>
</div>
