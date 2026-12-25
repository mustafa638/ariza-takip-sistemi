<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi'])) {
    header("Location: login.php");
    exit;
}

$aktif_u = aktifKullaniciGetir($db);
$uid = (int) ($aktif_u['id'] ?? 0);
$kadi = $_SESSION['kullanici_adi'];
$norm_rol = rolNormalizeEt($_SESSION['rol'] ?? 'kullanici');
$ana_panel = panelSayfasiGetir($norm_rol);

$is_partial = isset($_GET['partial']) || isset($_POST['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: {$ana_panel}?sayfa=mesajlasma");
    exit;
}

$secili_conv_istek = (int) ($_GET['conv_id'] ?? 0);

// DOĞRUDAN 1'E 1 SOHBET BAŞLATMA (Tüm Roller İçin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['yeni_dogrudan_sohbet'])) {
    $hedef_kisi = (int) ($_POST['hedef_kisi_id'] ?? 0);
    if ($hedef_kisi > 0 && $hedef_kisi !== $uid) {
        $olusan_cid = dogrudanSohbetKanaliHazirla($db, $uid, $hedef_kisi);
        if ($olusan_cid) {
            $secili_conv_istek = $olusan_cid;
        }
    }
}

// 1) Kullanıcının rolüne göre personel atanmış arıza sohbetlerini bul
if ($norm_rol === 'personel') {
    $ariza_sorgu = $db->prepare("
        SELECT a.*, m.ad_soyad AS karsi_ad, m.kullanici_adi AS karsi_kadi
        FROM arizalar a
        LEFT JOIN kullanicilar m ON m.id = a.customer_id
        WHERE a.assigned_staff_id = :uid AND a.durum != 'İptal Edildi'
        ORDER BY a.id DESC
    ");
    $ariza_sorgu->execute([':uid' => $uid]);
} elseif ($norm_rol === 'admin') {
    $ariza_sorgu = $db->query("
        SELECT a.*, p.ad_soyad AS karsi_ad, p.kullanici_adi AS karsi_kadi
        FROM arizalar a
        LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
        WHERE a.assigned_staff_id IS NOT NULL
        ORDER BY a.id DESC
    ");
} else {
    $ariza_sorgu = $db->prepare("
        SELECT a.*, p.ad_soyad AS karsi_ad, p.kullanici_adi AS karsi_kadi
        FROM arizalar a
        LEFT JOIN kullanicilar p ON p.id = a.assigned_staff_id
        WHERE (a.customer_id = :uid OR a.requester = :kadi)
          AND a.assigned_staff_id IS NOT NULL
          AND a.durum != 'İptal Edildi'
        ORDER BY a.id DESC
    ");
    $ariza_sorgu->execute([':uid' => $uid, ':kadi' => $kadi]);
}

$atanmis_arizalar = $ariza_sorgu->fetchAll(PDO::FETCH_ASSOC);

if ($norm_rol === 'personel') {
    foreach ($atanmis_arizalar as &$ar_ref) {
        if (empty($ar_ref['karsi_ad']) && empty($ar_ref['karsi_kadi']) && !empty($ar_ref['requester'])) {
            $mb = musteriBilgisiGetir($db, $ar_ref);
            if (!empty($mb)) {
                $ar_ref['karsi_ad'] = $mb['ad_soyad'] ?? '';
                $ar_ref['karsi_kadi'] = $mb['kullanici_adi'] ?? '';
            }
        }
    }
    unset($ar_ref);
}

$konusmalar = [];
foreach ($atanmis_arizalar as $ar) {
    $cid = sohbetKanaliniHazirla($db, (int) $ar['id']);
    if ($cid) {
        $okunmamis_sorgu = $db->prepare("SELECT COUNT(*) FROM chat_messages WHERE conversation_id = :cid AND sender_user_id != :uid AND is_read = 0");
        $okunmamis_sorgu->execute([':cid' => $cid, ':uid' => $uid]);
        $ar['conversation_id'] = $cid;
        $ar['unread_count'] = (int) $okunmamis_sorgu->fetchColumn();
        $ar['is_direct'] = false;
        $konusmalar[] = $ar;
    }
}

// 2) Doğrudan 1'e 1 açılmış sohbet kanallarını (ticket_id < 0) da listeye ekle
if ($norm_rol === 'admin') {
    $dogrudan_sorgu = $db->query("
        SELECT c.*,
               u1.ad_soyad AS u1_ad, u1.kullanici_adi AS u1_kadi, u1.rol AS u1_rol,
               u2.ad_soyad AS u2_ad, u2.kullanici_adi AS u2_kadi, u2.rol AS u2_rol
        FROM chat_conversations c
        LEFT JOIN kullanicilar u1 ON u1.id = c.customer_user_id
        LEFT JOIN kullanicilar u2 ON u2.id = c.staff_user_id
        WHERE c.ticket_id < 0
        ORDER BY c.conversation_id DESC
    ");
    $dogrudan_satirlar = $dogrudan_sorgu ? $dogrudan_sorgu->fetchAll(PDO::FETCH_ASSOC) : [];
} else {
    $dogrudan_sorgu = $db->prepare("
        SELECT c.*,
               u1.ad_soyad AS u1_ad, u1.kullanici_adi AS u1_kadi, u1.rol AS u1_rol,
               u2.ad_soyad AS u2_ad, u2.kullanici_adi AS u2_kadi, u2.rol AS u2_rol
        FROM chat_conversations c
        LEFT JOIN kullanicilar u1 ON u1.id = c.customer_user_id
        LEFT JOIN kullanicilar u2 ON u2.id = c.staff_user_id
        WHERE c.ticket_id < 0 AND (c.customer_user_id = :uid OR c.staff_user_id = :uid)
        ORDER BY c.conversation_id DESC
    ");
    $dogrudan_sorgu->execute([':uid' => $uid]);
    $dogrudan_satirlar = $dogrudan_sorgu->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($dogrudan_satirlar as $ds) {
    $cid = (int) $ds['conversation_id'];
    $u1_id = (int) $ds['customer_user_id'];
    $u1_isim = ($ds['u1_ad'] ?: $ds['u1_kadi']) ?: 'Kullanıcı';
    $u2_isim = ($ds['u2_ad'] ?: $ds['u2_kadi']) ?: 'Kullanıcı';

    if ($u1_id === $uid) {
        $muhatap_ad = $u2_isim;
        $muhatap_rol = rolEtiketiGetir($ds['u2_rol'] ?? '');
    } elseif ((int) $ds['staff_user_id'] === $uid) {
        $muhatap_ad = $u1_isim;
        $muhatap_rol = rolEtiketiGetir($ds['u1_rol'] ?? '');
    } else {
        $muhatap_ad = "{$u1_isim} ↔ {$u2_isim}";
        $muhatap_rol = '1\'e 1 Doğrudan Sohbet';
    }

    $okunmamis_sorgu = $db->prepare("SELECT COUNT(*) FROM chat_messages WHERE conversation_id = :cid AND sender_user_id != :uid AND is_read = 0");
    $okunmamis_sorgu->execute([':cid' => $cid, ':uid' => $uid]);

    $konusmalar[] = [
        'id'              => (int) $ds['ticket_id'],
        'conversation_id' => $cid,
        'title'           => "{$muhatap_ad} ile 1'e 1 Görüşme",
        'karsi_ad'        => $muhatap_ad,
        'karsi_kadi'      => '',
        'location'        => $muhatap_rol,
        'durum'           => 'Doğrudan',
        'unread_count'    => (int) $okunmamis_sorgu->fetchColumn(),
        'is_direct'       => true
    ];
}

// 3) Yeni 1'e 1 sohbet başlatılabilecek kişiler listesi (Role uygun)
if ($norm_rol === 'kullanici') {
    $rehber_sorgu = $db->prepare("SELECT id, kullanici_adi, ad_soyad, rol FROM kullanicilar WHERE id != :uid AND LOWER(rol) IN ('admin', 'personel', 'teknisyen') ORDER BY rol ASC, ad_soyad ASC");
    $rehber_sorgu->execute([':uid' => $uid]);
} else {
    $rehber_sorgu = $db->prepare("SELECT id, kullanici_adi, ad_soyad, rol FROM kullanicilar WHERE id != :uid ORDER BY rol ASC, ad_soyad ASC");
    $rehber_sorgu->execute([':uid' => $uid]);
}
$rehber_kisiler = $rehber_sorgu->fetchAll(PDO::FETCH_ASSOC);

$secili_ticket = (int) ($_GET['ticket_id'] ?? 0);
$aktif_konusma = null;
foreach ($konusmalar as $kn) {
    if ($secili_conv_istek > 0 && (int) $kn['conversation_id'] === $secili_conv_istek) {
        $aktif_konusma = $kn;
        break;
    }
    if ($secili_ticket > 0 && (int) $kn['id'] === $secili_ticket) {
        $aktif_konusma = $kn;
        break;
    }
}
if (!$aktif_konusma && count($konusmalar) > 0) {
    $aktif_konusma = $konusmalar[0];
}

if ($norm_rol === 'admin') {
    $sayfa_alt_aciklama = 'Tüm arıza kanallarında veya doğrudan 1\'e 1 görüşmelerde mesaj, fotoğraf ve kurumsal belge paylaşın.';
} elseif ($norm_rol === 'personel') {
    $sayfa_alt_aciklama = 'Müşteri ve yöneticilerle birebir yazışın; teknik tutanak, belge, dosya veya onarım fotoğrafı gönderin.';
} else {
    $sayfa_alt_aciklama = 'Teknik servis ekibi ve yönetimle birebir görüşün; arıza fotoğrafı, belge veya dosya paylaşın.';
}
?>
<div class="view-wrapper" data-page-key="mesajlasma">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> DOĞRUDAN İLETİŞİM & DOSYA PAYLAŞIM HATTI</p>
            <h1>1'e 1 Canlı Mesajlaşma</h1>
            <p><?= htmlspecialchars($sayfa_alt_aciklama) ?></p>
        </div>
    </div>

    <?php if (count($rehber_kisiler) > 0): ?>
        <section class="surface-card" style="padding: 16px 20px; margin-bottom: 18px;">
            <form action="mesajlasma.php" method="POST" data-spa-form class="direct-chat-bar">
                <input type="hidden" name="yeni_dogrudan_sohbet" value="1">
                <div class="direct-chat-copy">
                    <strong>💬 Yeni 1'e 1 Sohbet & Dosya Paylaşımı Başlat</strong>
                    <span>Listeden kişi seçerek doğrudan özel sohbet kanalı açabilir ve belge gönderebilirsiniz.</span>
                </div>
                <div class="direct-chat-controls">
                    <select class="form-control" name="hedef_kisi_id" required aria-label="Sohbet edilecek kişiyi seçin">
                        <option value="">Kişi / Birim seçin...</option>
                        <?php foreach ($rehber_kisiler as $rk):
                            $rk_isim = ($rk['ad_soyad'] ?? '') ?: $rk['kullanici_adi'];
                            $rk_rol = rolEtiketiGetir($rk['rol'] ?? '');
                        ?>
                            <option value="<?= (int) $rk['id'] ?>">
                                <?= htmlspecialchars("{$rk_isim} (@{$rk['kullanici_adi']}) — {$rk_rol}") ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-soft" style="white-space: nowrap;">Sohbeti Aç →</button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <?php if (count($konusmalar) > 0 && $aktif_konusma): ?>
        <div class="chat-shell" data-chat-root data-active-conv="<?= (int) $aktif_konusma['conversation_id'] ?>">
            <!-- Sol: Konuşma Listesi -->
            <aside class="surface-card chat-sidebar-card">
                <div class="card-header card-header-bordered" style="margin-bottom: 12px;">
                    <div>
                        <h2>Aktif Sohbetler</h2>
                        <p><?= count($konusmalar) ?> aktif sohbet kanalı</p>
                    </div>
                </div>

                <div class="chat-thread-list">
                    <?php foreach ($konusmalar as $kn):
                        $secili_mi = ((int) $kn['conversation_id'] === (int) $aktif_konusma['conversation_id']);
                        $karsi_isim = ($kn['karsi_ad'] ?? '') ?: (($kn['karsi_kadi'] ?? '') ?: ($kn['requester'] ?? 'Muhatap'));
                        $baslik = $kn['title'] ?? ($kn['baslik'] ?? 'Arıza Kaydı');
                        $dogrudan_mi = !empty($kn['is_direct']) || (int) $kn['id'] <= 0;
                        $ust_etiket = $dogrudan_mi ? '💬 1\'e 1 Sohbet' : ('#' . (int) $kn['id']);
                    ?>
                        <button
                            type="button"
                            class="chat-thread-btn <?= $secili_mi ? 'active' : '' ?>"
                            data-chat-thread
                            data-conv-id="<?= (int) $kn['conversation_id'] ?>"
                            data-ticket-id="<?= (int) $kn['id'] ?>"
                            data-is-direct="<?= $dogrudan_mi ? '1' : '0' ?>"
                            data-title="<?= htmlspecialchars($baslik) ?>"
                            data-partner="<?= htmlspecialchars($karsi_isim) ?>"
                            data-location="<?= htmlspecialchars(($kn['location'] ?? '') ?: 'Genel Konum') ?>"
                        >
                            <div style="display:flex; justify-content:space-between; align-items:center; width:100%; gap:8px;">
                                <span class="ticket-id"><?= htmlspecialchars($ust_etiket) ?></span>
                                <?php if ($kn['unread_count'] > 0): ?>
                                    <span class="nav-badge badge-warn" data-unread-pill><?= $kn['unread_count'] ?> yeni</span>
                                <?php else: ?>
                                    <span class="ticket-sub"><?= htmlspecialchars($kn['durum'] ?? '') ?></span>
                                <?php endif; ?>
                            </div>
                            <strong class="chat-thread-title"><?= htmlspecialchars($baslik) ?></strong>
                            <span class="ticket-sub">👤 <?= htmlspecialchars($karsi_isim) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </aside>

            <!-- Sağ: Sohbet Penceresi -->
            <section class="surface-card chat-window-card" id="chat-window-card">
                <?php
                    $akt_dogrudan = !empty($aktif_konusma['is_direct']) || (int) $aktif_konusma['id'] <= 0;
                    $akt_ust_etiket = $akt_dogrudan
                        ? ('💬 1\'e 1 Sohbet · ' . (($aktif_konusma['location'] ?? '') ?: 'Doğrudan İletişim'))
                        : ('#' . (int) $aktif_konusma['id'] . ' · ' . (($aktif_konusma['location'] ?? '') ?: 'Genel Konum'));
                ?>
                <div class="chat-window-head">
                    <div>
                        <span class="ticket-id" id="chat-head-ticket"><?= htmlspecialchars($akt_ust_etiket) ?></span>
                        <h2 id="chat-head-title" style="margin:2px 0 0; font-size:17px;"><?= htmlspecialchars($aktif_konusma['title'] ?? 'Arıza Kaydı') ?></h2>
                    </div>
                    <span class="badge badge-emerald" id="chat-head-partner">
                        <?= htmlspecialchars((($aktif_konusma['karsi_ad'] ?? '') ?: ($aktif_konusma['karsi_kadi'] ?? '')) ?: ($aktif_konusma['requester'] ?? 'Muhatap')) ?>
                    </span>
                </div>

                <div class="chat-messages-stream" id="chat-messages-stream">
                    <div class="ticket-sub" style="text-align:center; padding:24px 0;">Mesajlar yükleniyor...</div>
                </div>

                <div class="chat-photo-preview-bar" id="chat-photo-preview" hidden>
                    <span id="chat-photo-name">📎 Dosya seçildi</span>
                    <button type="button" class="btn btn-danger btn-sm" id="chat-photo-clear-btn">Kaldır</button>
                </div>

                <form class="chat-compose-bar" id="chat-compose-form" action="api/mesajlasma_api.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="conversation_id" id="chat-conv-input" value="<?= (int) $aktif_konusma['conversation_id'] ?>">

                    <label class="chat-attach-btn" for="chat-file-input" title="Belge veya Dosya Gönder (PDF, Word, Excel, ZIP, TXT, Görsel)" aria-label="Belge veya Dosya Gönder">
                        <svg viewBox="0 0 24 24"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                        <span>Belge / Dosya</span>
                    </label>
                    <input
                        type="file"
                        name="chat_attachment"
                        id="chat-file-input"
                        accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.rtf,.odt,.ods,.zip,.rar,.7z,image/*"
                        style="display:none;"
                    >

                    <label class="chat-attach-label" for="chat-photo-input" title="Fotoğraf Gönder" aria-label="Fotoğraf Gönder">
                        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                    </label>
                    <input type="file" name="chat_photo" id="chat-photo-input" accept="image/png, image/jpeg, image/jpg, image/webp, image/gif" style="display:none;">

                    <input type="text" class="form-control" name="message_text" id="chat-message-input" placeholder="Mesajınızı yazın, 📎 belge veya 📷 fotoğraf ekleyin..." maxlength="1000" autocomplete="off">

                    <button type="submit" class="btn btn-primary">
                        Gönder
                        <svg viewBox="0 0 24 24"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                    </button>
                </form>

                <div class="chat-format-hint">
                    📎 Desteklenen formatlar: PDF, Word, Excel, PowerPoint, TXT, CSV, ZIP, RAR ve Görseller (Maks. 15 MB · Sürükle-bırak destekli)
                </div>
            </section>
        </div>
    <?php else: ?>
        <section class="surface-card">
            <div class="empty-state">
                <div class="empty-state-icon">💬</div>
                <strong>Henüz aktif sohbet kanalı bulunmuyor</strong>
                <p>Yukarıdaki kişi seçiciden hemen yeni bir 1'e 1 sohbet başlatabilir ve belge/dosya paylaşabilirsiniz.</p>
            </div>
        </section>
    <?php endif; ?>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — 1'e 1 Güvenli İletişim ve Belge Paylaşım Altyapısı</span>
        <span>Mesajlar ve belgeler Fetch API / AJAX ile sayfa yenilenmeden iletilir.</span>
    </footer>
</div>
