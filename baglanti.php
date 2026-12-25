<?php
/**
 * ServisMasası — Merkezi Veritabanı Bağlantı Giriş Noktası
 * Veritabanı şeması (database/database.sql) ve altyapı yardımcıları (includes/) buradan yüklenir.
 */
$host = 'localhost';
$dbname = 'ariza_sistemi';
$username = 'root';
$password = '';

require_once __DIR__ . '/database/database.php';

try {
    $db = veritabaniBaglantisiKur($host, $dbname, $username, $password);
    require_once __DIR__ . '/includes/sistem_altyapi.php';
} catch (PDOException $e) {
    http_response_code(500);
    die("Veritabanı bağlantı hatası: " . htmlspecialchars($e->getMessage()));
}
