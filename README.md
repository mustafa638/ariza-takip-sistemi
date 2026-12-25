# ServisMasası — Kurumsal Teknik Servis ve Arıza Takip Sistemi

Üniversite, kampüs ve kurumsal organizasyonlar için geliştirilmiş; **Yönetici (Admin)**, **Teknik Servis Personeli** ve **Kullanıcı (Müşteri)** panellerine sahip, tek-DOM (SPA) mimarili, çok dilli (TR / EN) ve tam responsive teknik servis yönetim platformu.

## Klasör ve Dosya Mimarisi

```text
ariza_projesi/
├── database/                         # Veritabanı Katmanı
│   ├── database.sql                  # Tüm 19 ilişkisel tablo (DDL, İndeksler) ve başlangıç ayarları
│   └── database.php                  # Otomatik veritabanı kurucu, şema güncelleyici ve bütünlük motoru
├── includes/                         # Çekirdek Altyapı Servisleri
│   ├── sistem_altyapi.php            # Rol (RBAC), Bcrypt şifre güvenliği, SLA, Audit Log ve yardımcılar
│   ├── dil_destegi.php               # Merkezi Türkçe / İngilizce (TR / EN) çeviri motoru
│   └── eposta_yardimcisi.php         # SMTP istemcisi ve 6 haneli OTP / 2FA e-posta doğrulaması
├── api/                              # JSON / AJAX Arka Uç Servisleri
│   ├── bildirim_api.php              # Canlı uygulama içi bildirim zili servisi
│   ├── mesajlasma_api.php            # 1'e 1 canlı mesaj, görsel ve belge/dosya paylaşım API'si
│   └── kaydet.php                    # Arıza kaydı oluşturma uç noktası
├── assets/                           # Statik Arayüz Kaynakları
│   ├── css/panel.css                 # Birleşik karanlık/aydınlık kurumsal tasarım ve responsive stiller
│   ├── js/app.js                     # SPA yönlendirici, canlı bildirim, sohbet ve QR tarama istemcisi
│   └── img/leptop.jpg                # Karşılama ve kimlik doğrulama görseli
├── uploads/                          # Yüklenen arıza fotoğrafları, sohbet belgeleri ve profil resimleri
├── baglanti.php                      # Merkezi PDO veritabanı bağlantı başlatıcısı
├── index.php, login.php, kayit.php   # Karşılama, 3 rollü giriş (2FA destekli) ve OTP doğrulamalı kayıt
└── admin.php, personel_paneli.php, kullanici_paneli.php (+ Modül Sayfaları)
```

## Kurulum ve Başlatma (XAMPP)

1. **XAMPP Control Panel** üzerinden **Apache** ve **MySQL** servislerini başlatın.
2. Tarayıcıda `http://localhost/ariza_projesi/` adresini açın.
3. `ariza_sistemi` veritabanı ve `database/database.sql` içindeki 19 tablo ilk açılışta veri kaybı olmadan otomatik olarak hazırlanır (isteğe bağlı olarak phpMyAdmin üzerinden `database/database.sql` dosyasını manuel de içe aktarabilirsiniz).
