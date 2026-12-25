<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'baglanti.php';

if (isset($_SESSION['kullanici_adi'])) {
    sistemLogla($db, 'Kimlik Doğrulama', 'Çıkış Yapıldı', 'Kullanıcı güvenli şekilde oturumunu kapattı.');
}

$_SESSION = [];
session_destroy();
header("Location: login.php");
exit;
?>
