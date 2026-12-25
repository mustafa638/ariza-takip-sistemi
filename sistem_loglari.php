<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (!isset($_SESSION['kullanici_adi']) || rolNormalizeEt($_SESSION['rol'] ?? '') !== 'admin') {
    header("Location: login.php?rol=admin");
    exit;
}

$is_partial = isset($_GET['partial']) || (($_SERVER['HTTP_X_SERVIS_PARTIAL'] ?? '') === '1') || defined('SERVIS_PANEL_ICINDE');
if (!$is_partial && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header("Location: admin.php?sayfa=sistem_loglari");
    exit;
}

$loglar = $db->query("SELECT * FROM system_logs ORDER BY log_id DESC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
$moduller = $db->query("SELECT DISTINCT action_module FROM system_logs ORDER BY action_module ASC")->fetchAll(PDO::FETCH_COLUMN);
?>
<div class="view-wrapper" data-page-key="sistem_loglari">
    <div class="page-header">
        <div class="page-header-copy">
            <p class="eyebrow"><span class="live-dot"></span> GÜVENLİK VE DENETİM İZİ</p>
            <h1>Genel Sistem Logları (Audit Logs)</h1>
            <p>Giriş/çıkış hareketleri, arıza bildirimleri, personel atamaları, durum değişimleri, mesajlar ve PDF servis formu işlemlerini denetleyin.</p>
        </div>
    </div>

    <section class="surface-card table-card" data-filterable-table>
        <div class="table-card-head">
            <div class="card-title-group">
                <h2>Sistem Denetim Kayıtları</h2>
                <span class="count-pill" data-table-count><?= count($loglar) ?> kayıt</span>
            </div>
        </div>

        <div class="table-toolbar">
            <label class="search-input-wrap">
                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" data-table-search placeholder="Kullanıcı, işlem türü, detay veya IP ara..." aria-label="Loglarda ara">
            </label>
            <div class="filter-group">
                <label class="filter-pill">
                    <span>Rol:</span>
                    <select data-table-status aria-label="Role göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <option value="Admin (Sistem Yöneticisi)">Admin</option>
                        <option value="Teknik Servis Personeli">Personel</option>
                        <option value="Kullanıcı (Müşteri)">Kullanıcı</option>
                        <option value="Misafir">Misafir</option>
                    </select>
                </label>
                <label class="filter-pill">
                    <span>Modül:</span>
                    <select data-table-category aria-label="Modüle göre filtrele">
                        <option value="Tümü">Tümü</option>
                        <?php foreach ($moduller as $mod): ?>
                            <option value="<?= htmlspecialchars($mod) ?>"><?= htmlspecialchars($mod) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="button" class="btn btn-secondary btn-sm" data-table-reset>Sıfırla</button>
            </div>
        </div>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>LOG NO</th>
                        <th>TARİH & SAAT</th>
                        <th>KULLANICI & ROL</th>
                        <th>MODÜL</th>
                        <th>İŞLEM TÜRÜ</th>
                        <th>AÇIKLAMA DETAYI</th>
                        <th>IP ADRESİ</th>
                    </tr>
                </thead>
                <tbody data-table-body>
                    <?php foreach ($loglar as $lg):
                        $rol_str = $lg['user_role'] ?? 'Kullanıcı (Müşteri)';
                        $rol_badge = 'badge-blue';
                        if (stripos($rol_str, 'Admin') !== false) $rol_badge = 'badge-violet';
                        elseif (stripos($rol_str, 'Personel') !== false) $rol_badge = 'badge-emerald';
                        elseif (stripos($rol_str, 'Misafir') !== false) $rol_badge = 'badge-rose';
                    ?>
                        <tr data-row-status="<?= htmlspecialchars($rol_str) ?>" data-row-category="<?= htmlspecialchars($lg['action_module']) ?>">
                            <td><span class="ticket-id">#<?= (int) $lg['log_id'] ?></span></td>
                            <td class="ticket-sub"><?= date('d.m.Y H:i:s', strtotime($lg['created_at'])) ?></td>
                            <td>
                                <div class="ticket-cell-main" style="min-width: 150px;">
                                    <span class="ticket-title"><?= htmlspecialchars($lg['kullanici_adi'] ?: 'Sistem') ?></span>
                                    <span><span class="badge <?= $rol_badge ?>"><?= htmlspecialchars($rol_str) ?></span></span>
                                </div>
                            </td>
                            <td><span class="category-chip"><?= htmlspecialchars($lg['action_module']) ?></span></td>
                            <td><strong><?= htmlspecialchars($lg['action_type']) ?></strong></td>
                            <td style="max-width: 340px; white-space: normal;" class="ticket-sub"><?= htmlspecialchars($lg['action_details'] ?? '-') ?></td>
                            <td class="ticket-sub"><?= htmlspecialchars($lg['ip_address'] ?? '127.0.0.1') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="empty-state" data-table-empty <?= count($loglar) > 0 ? 'hidden' : '' ?>>
                <div class="empty-state-icon">🛡️</div>
                <strong>Eşleşen log kaydı bulunamadı</strong>
                <p>Filtre kriterlerini sıfırlayarak tüm sistem hareketlerini görüntüleyebilirsiniz.</p>
            </div>
        </div>

        <div class="table-footer">
            <span data-table-summary><?= count($loglar) ?> kayıttan <?= count($loglar) ?> tanesi gösteriliyor</span>
            <span>Son 250 işlem kaydı gerçek zamanlı listelenmektedir</span>
        </div>
    </section>

    <footer class="workspace-footer">
        <span>© <?= date('Y') ?> ServisMasası — Denetim ve İzleme Modülü</span>
        <span>Tüm kritik işlemler IP ve zaman damgasıyla kayıt altına alınır.</span>
    </footer>
</div>
