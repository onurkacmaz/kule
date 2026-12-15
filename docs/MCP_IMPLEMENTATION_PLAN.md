# Kule MCP Server — Uygulama Planı

## 1. Ürün vizyonu

Kule kullanıcıları ChatGPT, Claude, Cursor ve Codex üzerinden kendi raporlarını analiz ettirebilecek ve dashboard'daki tüm işlemleri başlatabilecek. Analizi kullanıcının seçtiği model yapacak. Kule içinde ayrıca bir LLM servisi kurulmayacak.

| Konu | Kesinleşen karar |
|---|---|
| Paket ve erişim | Resmî Laravel MCP, uzak sunucu, OAuth 2.1 |
| Abonelik | Geçerli, MCP içeren ücretli planlar. Sağlayıcı aboneliğinde ilk başarılı ödeme gerekir. |
| Organizasyon | Her organizasyon için ayrı bağlantı |
| Üyeler | Her üye kendi güncel rolü dahilinde bağlanabilir |
| İzinler | Her modülün okuma ve yazma izinleri bağımsız seçilir |
| Kritik işlemler | Bağlantıyı kuran kullanıcı Kule'de onaylar |
| Kimlik doğrulama ve ödeme | Kule üzerinden tamamlanır |
| Dil | Türkçe ve İngilizce |

## 2. Teknik mimari

Laravel 13.46 backend içinde [Laravel MCP](https://laravel.com/docs/13.x/mcp) ve Passport kullanılacak.

```text
ChatGPT / Claude / Cursor / Codex
    → Streamable HTTP → https://mcp.kule.watch/mcp
    → Laravel MCP / OAuth
    → Organizasyon ve abonelik kontrolü
    → Bağlantı izinleri ve mevcut rol denetimi
    → Gerekiyorsa kullanıcı onayı
    → Tools / Resources / Prompts
    → Ortak uygulama servisleri → Kule veritabanı
```

Yeni modül mevcut feature mimarisini izleyecek.

```text
kule/src/Features/Mcp/
├── Servers/KuleServer.php
├── Tools/
│   ├── Dashboard/       Monitors/       Reports/
│   ├── Incidents/       Maintenance/    Notifications/
│   ├── OnCall/          Escalation/     StatusPages/
│   ├── Organizations/   Members/        Roles/
│   └── Billing/         Webhooks/       Audit/       Account/
├── Resources/
├── Prompts/
├── Auth/
├── Shared/
├── Infrastructure/
├── Tests/
└── McpServiceProvider.php
```

Araçlar mevcut handler ve servisleri doğrudan çağıracak. Controller içinde kalan iş kuralları ortak servislere çıkarılacak. REST ve MCP aynı doğrulama, yetki, kota ve abonelik kurallarını kullanacak. Dahili HTTP çağrısı yapılmayacak. Mevcut REST sözleşmeleri, kontroller, bildirimler ve arka plan işleri korunacak.

## 3. OAuth ve bağlantı yönetimi

1. Kullanıcı istemciye `https://mcp.kule.watch/mcp` adresini ekler.
2. İstemci OAuth keşfi üzerinden kullanıcıyı Kule'ye yönlendirir.
3. Kullanıcı mevcut giriş akışını ve gerekiyorsa 2FA veya passkey doğrulamasını tamamlar.
4. Kullanıcı organizasyonu seçer. Kule üyeliği ve ödeme uygunluğunu kontrol eder.
5. Kullanıcı modül izinlerini seçer ve bağlantıyı onaylar.
6. Authorization code ve PKCE akışı tamamlanır. İstemci bağlantıya tanımlanan haklarla çalışır.

Dashboard Sanctum kullanıyor. MCP bearer doğrulaması doğrudan Passport kaynak sunucusunda yapılıyor ve mevcut User modelinin token davranışı korunuyor. Next.js oturumundan OAuth ekranına geçiş kısa ömürlü, tek kullanımlık sunucu tarafı doğrulama biletiyle sağlanacak.

[Laravel MCP OAuth entegrasyonu](https://laravel.com/docs/13.x/mcp#authentication) için sunulan `mcp:use` kapsamının yanında ayrıntılı izinler Kule bağlantısında tutulacak. Keşif, istemci kaydı, PKCE, kaynak doğrulaması ve token yenileme [MCP yetkilendirme standardına](https://modelcontextprotocol.io/specification/latest/basic/authorization) göre doğrulanacak.

Her bağlantı bir kullanıcı, istemci, token ailesi ve tek organizasyona bağlı olacak. Aynı kullanıcı aynı istemciyi iki organizasyona ayrı ayrı bağlayabilecek. Organizasyon bağlamı doğrulanmış bağlantıdan alınacak. İstemcinin header veya parametreleri bu bağlamı değiştiremeyecek. Her çağrıda üyelik denetlenecek. Üyelik sona erdiğinde ilgili bağlantılar, bağlantı iptalinde erişim ve yenileme token'ları geçersiz kılınacak.

## 4. Abonelik ve ödeme kontrolü

Pro Monthly ve Pro Yearly planlarına `mcp-access` eklenecek. Merkezi `McpEligibility` servisi hem bağlantı kurulurken hem her çağrıda çalışacak.

| Durum | Erişim |
|---|---|
| Free, Free'ye düşürülmüş veya süresi bitmiş | Kapalı |
| Aylık veya yıllık Pro denemesi | Kapalı |
| İlk ödeme bekleniyor, başarısız veya doğrulanamıyor | Kapalı |
| Geçerli, denemesi bitmiş ve ödemesi doğrulanmış Pro | Açık |
| Elle verilmiş geçerli Pro | Açık |
| İptal edilmiş ancak ödenmiş dönem sürüyor | Dönem sonuna kadar açık |

Geçerli ücretli abonelik ve MCP plan özelliği aranır. Ödeme sağlayıcısından alınan aboneliklerde ilgili aboneliğe ait sıfırdan büyük başarılı tahsilat gerekir. Elle verilen geçerli ücretli planlarda tahsilat kaydı aranmaz. Paddle, Stripe ve Polar'ın doğrulanmış ödeme olaylarından sağlayıcıdan bağımsız ödeme kanıtı tutulacak. Tek seferlik, ilgisiz ve sıfır tutarlı ödemeler erişim sağlamayacak. Migration sonrasında mevcut müşterilerin geçmiş ödemeleri doğrulanarak kayıtlar tamamlanacak.

Free ve trial kullanıcıları ayarlar sayfasında özelliği ve açılma koşulunu görecek ancak bağlanamayacak.

## 5. Yetkilendirme modeli

| Modüller | Seçilebilir izinler |
|---|---|
| Dashboard, Reports & Analytics, Audit Logs | Ayrı ayrı okuma |
| Monitors, Incidents, Maintenance | Her modülde ayrı okuma ve yazma |
| Notification Channels, On-call, Escalation Policies | Her modülde ayrı okuma ve yazma |
| Status Pages, Organization Settings, Members, Roles & Permissions | Her modülde ayrı okuma ve yazma |
| Billing, Webhooks, Account | Her modülde ayrı okuma ve yazma |

İzinler `monitors.read`, `monitors.write` biçiminde tanımlanacak. Varsayılan seçim yalnızca dashboard, monitor, incident ve rapor okuma olacak. Kullanıcının sahip olmadığı haklar seçilemeyecek.

Etkin izin için aktif üyelik, güncel rol, bağlantı izni, plan hakkı ve mevcut iş kuralları birlikte sağlanmalı. Rol kaybı anında uygulanacak. Dashboard'dan izin azaltılabilecek. Artırmak için yeniden OAuth onayı gerekecek. `tools/list` erişilebilir araçları gösterecek ve her çağrıda yetkiler tekrar denetlenecek.

## 6. Kritik işlemler ve kullanıcı onayı

| İşlem | Davranış |
|---|---|
| Okuma, analiz, monitor oluşturma/güncelleme, duraklatma ve sürdürme | Yetki varsa otomatik |
| Incident kabulü, postmortem taslağı, bakım planlama | Yetki varsa otomatik |
| Silme, toplu değişiklik, herkese açık yayın | Kule'de onay |
| Bildirim veya webhook hedefi oluşturma/değiştirme | Kule'de onay |
| Ekip üyeliği, rol, yetki veya abonelik değişikliği | Kule'de onay |
| Kimlik doğrulama ve ödeme | Kule'de kullanıcı tamamlar |

Çakışan kurallarda daha sıkı olan uygulanacak. Örneğin staging etiketli 12 monitorün silinmesi istendiğinde araç aşağıdaki gibi yanıt verecek.

```json
{
  "status": "pending_approval",
  "operation_id": "uuid",
  "summary": "Delete 12 staging monitors",
  "affected_resources": 12,
  "approval_url": "https://kule.watch/settings/mcp/approvals/uuid",
  "expires_in": 900
}
```

Kule istemciyi, hedefleri ve değişiklikleri gösterecek. Yalnızca bağlantıyı kuran kullanıcı 15 dakika içinde onaylayabilecek. Agent onay veremeyecek. Parametreler ve hedefler sabitlenecek. Onay anında bağlantı, yetki, abonelik ve kaynak durumu yeniden kontrol edilecek. Değişmiş işlemler uygulanmayacak. İşlem yalnızca bir kez yürütülecek. İstemci sonucu `get_operation_status` ile okuyabilecek.

## 7. MCP Tools

Her araç İngilizce açıklama, doğrulanan giriş şeması, yapılandırılmış sonuç ve uygun MCP annotations içerecek.

| Alan | Araçlar |
|---|---|
| Dashboard | `get_dashboard_overview`, `get_current_organization`, `get_current_user`, `get_capabilities`, `get_operation_status` |
| Monitors | `list_monitors`, `get_monitor`, `create_monitor`, `update_monitor`, `delete_monitor`, `pause_monitor`, `resume_monitor`, `bulk_update_monitors`, `import_monitors` |
| Kontroller | `get_monitor_checks`, `get_monitor_uptime`, `get_monitor_performance`, `get_check_screenshot` |
| Raporlar | `get_report_overview`, `get_sla_report`, `compare_periods`, `get_worst_performing_monitors`, `get_incident_summary`, `get_downtime_breakdown`, `get_performance_trends`, `get_monitoring_usage`, `export_report` |
| Incidents | `list_incidents`, `get_incident`, `acknowledge_incident`, `rename_incident`, `post_incident_update`, `edit_incident_update`, `delete_incident_update`, `draft_postmortem`, `publish_postmortem` |
| Bakım | `list_maintenance_windows`, `get_maintenance_window`, `create_maintenance_window`, `update_maintenance_window`, `delete_maintenance_window` |
| Bildirimler | `list_notification_channels`, `get_notification_channel`, `create_notification_channel`, `update_notification_channel`, `delete_notification_channel`, `test_notification_channel`, `get_monitoring_settings`, `update_monitoring_settings` |
| Nöbet | `list_on_call_schedules`, `get_on_call_schedule`, `get_current_on_call`, `create_on_call_schedule`, `update_on_call_schedule`, `delete_on_call_schedule`, `create_on_call_override`, `delete_on_call_override` |
| Escalation | `list_escalation_policies`, `get_escalation_policy`, `create_escalation_policy`, `update_escalation_policy`, `delete_escalation_policy` |
| Faturalama | `get_subscription`, `get_available_plans`, `get_subscription_limits`, `get_usage`, `request_plan_change`, `request_subscription_cancellation`, `open_billing_portal` |

HTTP, API Flow, Heartbeat, Inbound Alert, TCP, DNS, Ping, SMTP, UDP, gRPC ve Browser türleri desteklenecek.

### Raporlama

`ReportBuilder`, `UptimeCalculator` ve `SloCalculator` ortak kullanılacak. Kule dönem karşılaştırması, SLA/SLO, MTTR, kesinti dağılımı ve performans eğilimlerini hesaplayacak. Agent yorumlayacak. Organizasyonun saat dilimi, tarih sınırları ve saklama süresi korunacak. Eksik veri sıfır sayılmayacak. CSV ve PDF dışa aktarma desteklenecek.

Örnek istek: “Son 30 günü önceki dönemle karşılaştır. SLA hedefini kaçıran servisleri ve iyileştirmem gereken ilk üç servisi belirle.”

```json
{
  "period": {"from":"2026-11-01","to":"2026-11-30","timezone":"Europe/Istanbul"},
  "summary": {"monitors":24,"incidents":8,"sla_breaches":3},
  "monitors": [
    {"name":"Production API","uptime_percent":99.92,"previous_uptime_percent":99.99,
     "downtime_seconds":2074,"incidents":4,"slo_target":99.95,"slo_met":false}
  ]
}
```

### Diğer dashboard işlemleri

- Durum sayfalarını listeleme, oluşturma, güncelleme ve silme. Bileşen, monitor, marka, görünüm, özel alan adı, abone ve geçmiş yönetimi.
- Organizasyon ayarları, üye listesi, davet oluşturma/iptal, üye rolleri, özel roller ve izinler. Organizasyon oluşturma ve silme güvenli Kule akışında tamamlanacak. Yeni organizasyon için ayrı ödeme uygunluğu ve OAuth bağlantısı gerekecek.
- Webhook listeleme, oluşturma, düzenleme ve silme. Desteklenen olayları görüntüleme. Audit log sorgulama ve filtreleme.
- Profil görüntüleme ve güncelleme. Şifre, passkey, 2FA, GDPR, takvim bağlantısı ve token yenileme işlemleri Kule'de tamamlanacak. Ödeme bilgileri ve sağlayıcı oturumları agent'a aktarılmayacak.

İlk fazda tüm frontend aksiyonları ve backend endpoint'leri envantere alınacak. Her dashboard işlemi doğrudan araç, onay gerektiren araç veya Kule'de tamamlanan güvenli akış olarak eşlenecek. Kapsam matrisi testlerle takip edilecek ve yeni özelliklerin geliştirme kontrol listesine eklenecek.

## 8. MCP Resources ve Prompts

| Resource | İçerik |
|---|---|
| `kule://organization` | Aktif organizasyon |
| `kule://capabilities` | Yetkiler ve özellikler |
| `kule://dashboard` | Güncel sağlık özeti |
| `kule://monitors`, `kule://monitors/{id}` | Liste ve detay |
| `kule://incidents/open` | Açık incident'lar |
| `kule://reports/summary` | Son 30 günlük rapor |
| `kule://subscription` | Abonelik ve limitler |
| `kule://on-call/current` | Aktif nöbet |

Hazır şablonlar günlük, haftalık ve aylık değerlendirmeler için `daily_health_check`, `weekly_reliability_report`, `monthly_sla_review` olacak. İnceleme ve operasyonlar için `investigate_incident`, `analyze_performance`, `prepare_postmortem`, `audit_monitoring_coverage`, `verify_deployment`, `review_alerting_configuration` sunulacak.

Aynı izinler kaynak ve şablonlarda uygulanacak. Bunları desteklemeyen istemciler temel işlemleri araçlarla yapabilecek.

## 9. Frontend ve kullanıcı deneyimi

Next.js uygulamasında **Settings → AI & MCP** (`/settings/mcp`) sayfası oluşturulacak.

```text
AI & MCP
https://mcp.kule.watch/mcp                         [Copy]
ChatGPT [Setup]   Claude [Setup]   Cursor [Setup]   Codex [Setup]

Connected applications
Claude   Acme Inc.   8 permissions   12m ago   [Manage] [Revoke]
Cursor   Acme Inc.   Read only        1h ago   [Manage] [Revoke]

Pending approvals
Delete 12 staging monitors                             [Review]

Recent activity
Claude   get_sla_report                                 12m ago
Cursor   list_monitors                                   1h ago
```

OAuth ekranında istemci adı, organizasyon seçimi, her modül için Read/Write kutuları, iptal ve yetkilendirme düğmeleri bulunacak. Bağlantı detayları, izinler, iptal, bekleyen onaylar, değişiklik önizlemesi, aktivite geçmişi ve Free/trial bilgilendirmesi sağlanacak.

Mevcut tasarım sistemi, açık/koyu tema, mobil ve masaüstü düzenleri, Türkçe ve İngilizce desteklenecek. Landing ve Features sayfalarında kullanım örnekleri, Pricing sayfasında ücretli plan ve ilk ödeme koşulu gösterilecek. Dört istemci için doğrulanmış kurulum rehberleri yayımlanacak.

## 10. Veri modeli ve API

Passport tablolarına ek olarak aşağıdaki kayıtlar oluşturulacak.

| Tablo | İçerik |
|---|---|
| `mcp_connections` | Kullanıcı, organizasyon, istemci, token ailesi, izinler ve durum |
| `mcp_approvals` | İşlem, şifrelenmiş parametreler, süre ve onay durumu |
| `mcp_tool_calls` | Araç çağrıları, sonuçlar ve süreler |
| `mcp_idempotency_keys` | Yinelenen yazma işlemlerinin önlenmesi |

Ödeme uygunluğu abonelik altyapısında tutulacak. Dashboard API'si Sanctum kullanacak.

```http
GET    /api/v1/mcp/eligibility
GET    /api/v1/mcp/connections
GET    /api/v1/mcp/connections/{id}
PATCH  /api/v1/mcp/connections/{id}
DELETE /api/v1/mcp/connections/{id}
GET    /api/v1/mcp/approvals
GET    /api/v1/mcp/approvals/{id}
POST   /api/v1/mcp/approvals/{id}/approve
POST   /api/v1/mcp/approvals/{id}/reject
GET    /api/v1/mcp/activity
```

Üyeler yalnızca kendi bağlantılarını ve onaylarını yönetebilecek. Audit yetkilileri organizasyon düzeyinde denetim kayıtlarını görebilecek.

Yapılandırılmış hata kodları:

```text
authentication_required   subscription_required   payment_required
permission_denied         connection_revoked      organization_access_revoked
resource_not_found        validation_failed       plan_limit_reached
rate_limit_exceeded       approval_required       approval_expired
operation_conflict
```

## 11. Güvenlik, performans ve gözlemlenebilirlik

- Token, API anahtarı, parola, heartbeat URL'si, webhook imza anahtarı ve hassas header'lar yanıtlardan ve loglardan çıkarılacak.
- Harici yanıtlar ve kullanıcı içerikleri güvenilmeyen veri olarak işaretlenecek. İçerikteki talimatlar yetki veya işlem onayı sağlamayacak.
- SSRF ve URL doğrulaması korunacak. Sorgular organizasyonla sınırlandırılacak. Agent kendi yetkisini artıramayacak.
- Kritik işlemlerde parametre bütünlüğü ve tek kullanımlık onay uygulanacak. Yazma tekrarları mükerrer sonuç üretmeyecek.
- Listeler varsayılan 25, en fazla 100 kayıtla sayfalanacak. Ham kontroller yalnızca istek üzerine getirilecek. Hesaplanmış özetler ve kısa araç açıklamaları kullanılacak.
- Her araç çağrısına plan kotası ve hız sınırı uygulanacak. Tek HTTP isteğindeki çoklu çağrılar ayrı sayılacak.
- Organizasyon, kullanıcı, istemci, bağlantı, araç, etkilenen kaynak, sonuç, süre, onay ve zaman kaydedilecek. Hassas giriş ve çıkışlar saklanmayacak. Mevcut audit log'da AI kaynağı ayırt edilecek.

## 12. Deployment

Docker ve Caddy kullanılacak. `mcp.kule.watch` için DNS, TLS ve ayrı host tanımlanacak. Yalnızca MCP ile gerekli OAuth yolları yayınlanacak. Dahili API kısıtları korunacak. Passport anahtarları güvenli ve kalıcı saklanacak. Staging ve production ayrılacak. Proxy timeout ve streaming doğrulanacak. Süresi dolan onay ve token kayıtları temizlenecek. Özellik bağımsız kapatılabilecek.

Önerilen ortam değişkenleri:

```dotenv
MCP_ENABLED=false
MCP_HOST=mcp.kule.watch
MCP_APPROVAL_TTL_MINUTES=15
MCP_ACTIVITY_RETENTION_DAYS=90
```

## 13. Test ve kabul kriterleri

**Backend (Pest)**

- OAuth yetkilendirme, token yenileme, iptal ve Sanctum regresyonları.
- Organizasyon izolasyonu, aynı kullanıcının farklı bağlantıları, rol ve üyelik kaybı, modül bazlı okuma/yazma.
- Free, trial, ilk tahsilat, başarısız, sıfır veya ilgisiz ödeme, plan düşürme ve dönem sonu.
- Eksik, başka kullanıcıya ait, süresi dolmuş, değiştirilmiş veya yeniden kullanılan onaylar. Mükerrer yazma denemeleri.
- Hassas veri filtreleri, REST ve MCP rapor eşliği, her araç için başarılı, hatalı ve yetkisiz çağrılar.

**Frontend (Vitest)**

Organizasyon seçimi, OAuth izinleri, ödeme uygunluğu, bağlantı yönetimi ve iptali, onay ekranları ve aktivite geçmişi test edilecek. İki dil, mobil/masaüstü ve açık/koyu tema kontrol edilecek.

**İstemci uyumluluğu**

MCP Inspector ile protokol doğrulanacak. Aşağıdaki her hücre gerçek istemcide doğrulanmadan tamamlanmış sayılmayacak. Doğrulanamayan özellikler destekleniyor olarak duyurulmayacak. İstemci bazlı adımlar ve güncel tablo: [MCP istemci kurulum rehberleri](MCP_CLIENT_SETUP.md).

| Senaryo | ChatGPT | Claude | Cursor | Codex |
|---|---|---|---|---|
| OAuth bağlantısı | ☐ | ☐ | ☐ | ☐ |
| Araç keşfi | ☐ | ☐ | ☐ | ☐ |
| Monitor listeleme | ☐ | ☐ | ☐ | ☐ |
| Rapor analizi | ☐ | ☐ | ☐ | ☐ |
| Monitor oluşturma | ☐ | ☐ | ☐ | ☐ |
| Kritik işlem onayı | ☐ | ☐ | ☐ | ☐ |
| Token yenileme | ☐ | ☐ | ☐ | ☐ |
| Bağlantı iptali | ☐ | ☐ | ☐ | ☐ |
| Kaynak ve prompt kullanımı | ☐ | ☐ | ☐ | ☐ |

## 14. Uygulama fazları

Faz 1 çıktısı [dashboard kapsam matrisi](MCP_CAPABILITY_MATRIX.md).

### Geliştirme durumu

- Kapsam matrisi hazır. Next.js ayar ekranı ve Sanctum API'si bağlantı kayıtlarını ve monitor silme onaylarını yönetiyor.
- İlk dört araç uygulama katmanında hazır. `list_monitors` ve `get_monitor` güvenli alanları döndürüyor. `get_report_overview` ve `get_sla_report` ortak rapor servislerini kullanıyor. Her çağrıda bağlantı, rol kapsamı, abonelik ve çağrı sınırı denetleniyor. Araçlar Laravel MCP üzerinden kayıtlı.
- Kule oturumunu OAuth adımına taşıyan 60 saniyelik tek kullanımlık bilet ve ilk araçların izin seçimi uygulama katmanında hazır. Passport akışı bileti tarayıcıya bağlı çerez ve Kule origin denetimiyle tüketiyor. Dashboard oturumu ve token’ı MCP sunucusuna taşınmıyor.
- Ücretli erişim için doğrulanmış ödemeler kaydediliyor. Mevcut müşteriler için `php artisan subscriptions:reconcile-mcp-payments --dry-run` komutu sağlayıcı geçmişini kayıt yazmadan kontrol eder. İsteğe bağlı `--organization=<uuid>` bir organizasyonla sınırlar.
- Laravel MCP ve Passport kurulu. HTTP testi OAuth keşfini, PKCE onayını, token yenilemeyi, SLA çağrısını ve iptali doğruluyor. ChatGPT, Claude, Cursor ve Codex ile gerçek tarayıcı testleri ve üretim yayını açık.
- İlk yayın kapısı dört okuma aracıyla sınırlı. Diğer dashboard işlemleri kapsam matrisine göre sonraki araçlar olarak eklenir.
- Faz 12 tamamlandı: 9 kaynak (`organization`, `capabilities`, `dashboard`, `monitors`, `monitor`, `open-incidents`, `reports/summary`, `subscription`, `on-call/current`), 9 hazır prompt ve `get_capabilities` aracı kayıtlı. Kaynaklar yalnız `read` yetkili, onay gerektirmeyen işlemleri temsil eden rotaları kullanıyor; izin, organizasyon/kullanıcı kapsamı, rol, iptal edilmiş bağlantı ve ödeme uygunluğu her çağrıda denetleniyor. `tests/Feature/Mcp/ResourcePromptTest.php` ve `OAuthMcpHttpTest.php` kayıt, listeleme, izin daraltma, kapsam, hata kodları ve prompt doğrulamasını kapsıyor.
- Faz 13 dokümantasyonu hazırlandı: [MCP istemci kurulum rehberleri](MCP_CLIENT_SETUP.md) ChatGPT, Claude, Cursor ve Codex için resmi istemci belgelerine göre adım adım anlatıyor. Gerçek istemcilerle ve MCP Inspector ile uçtan uca doğrulama yapılmadı; uyumluluk tablosu bu nedenle açık bırakıldı.
- Faz 14 tamamlandı: Pazarlama ana sayfası, özellikler sayfası, fiyatlandırma sayfası ve plan özellik listesi AI & MCP'yi gösteriyor; ücretli plan ve ilk başarılı ödeme koşulu her yerde açıkça belirtiliyor. `McpExamples` bileşeni iki dilde örnek istekleri ve çalıştırdıkları araçları listeliyor; Vitest ve tip kontrolü geçiyor.
- Faz 15 otomatik doğrulaması: tam backend paketi (1467 test, 6902 doğrulama; PHP 8.5 PDO uyarıları nedeniyle 1456 test "deprecated" etiketiyle raporlandı, çıkış kodu 0), tam frontend paketi (61 dosya, 371 test), `tsc --noEmit`, eslint ve `next build` bu ortamda geçti. Production deployment, gerçek istemci testleri ve MCP Inspector doğrulaması bu ortamda yapılamadı; buna bağlı kutular açık.

| Faz | Çalışma | Tamamlanma kriteri |
|---|---|---|
| 1 | Dashboard envanteri ve kapsam matrisi | Tüm işlemler sınıflandırılmış |
| 2 | Laravel MCP ve Passport | Inspector bağlantısı çalışıyor |
| 3 | OAuth ve organizasyon izolasyonu | Güvenli bağlantı tamamlanmış |
| 4 | Abonelik ve ilk ödeme | Yalnızca uygun organizasyonlar erişebiliyor |
| 5 | Modül izinleri ve audit | Yetki ve izolasyon testleri geçiyor |
| 6 | Okuma araçları ve analiz | Kullanıcı kendi raporlarını analiz ettirebiliyor |
| 7 | Dashboard MCP yönetimi | Bağlantılar yönetilebiliyor |
| 8 | Kritik işlem onayları | Güvenli yazma akışı tamamlanmış |
| 9 | Monitoring ve incident yazma araçları | Operasyonlar gerçekleştirilebiliyor |
| 10 | Bildirimler, nöbet, escalation ve durum sayfaları | Monitoring kapsamı tamamlanmış |
| 11 | Organizasyon, billing, webhooks ve hesap | Dashboard kapsam matrisi eksiksiz |
| 12 | Resources ve Prompts | Hazır analiz akışları kullanılabiliyor |
| 13 | İstemci entegrasyonları ve dokümantasyon | Dört kurulum rehberi hazır |
| 14 | Marketing ve pricing | Ürün özelliği görünür |
| 15 | Güvenlik, regresyon ve production deployment | Yayın kriterleri sağlanmış |

## 15. Tamamlanma kontrol listesi

- [ ] Laravel MCP ile uzak sunucu production ortamında çalışıyor.
- [ ] ChatGPT, Claude, Cursor ve Codex entegrasyonları doğrulanmış.
- [x] Her organizasyon için bağımsız OAuth bağlantısı kurulabiliyor. (HTTP testleri: keşif, DCR, PKCE, token, iptal)
- [x] Free ve trial organizasyonları MCP kullanamıyor. (ödeme uygunluğu testleri)
- [x] İlk başarılı ödeme sonrasında uygun aboneliklere erişim otomatik açılıyor. (sağlayıcı webhook ve uygunluk testleri)
- [x] Her üye kendi rolü dahilinde bağlantı kurabiliyor. (rol kapsamı ve bağlantı yönetimi testleri)
- [x] Modül bazında okuma ve yazma izinleri seçilebiliyor. (onay ve izin daraltma testleri)
- [ ] Dashboard işlemlerinin bire bir eşliği doğrulandı. İşlem kataloğu ve testler mevcut. Mevcut dashboard özeti, durum sayfası önizlemeleri ve ekran görüntüsü akışları ayrıca karşılaştırılacak.
- [ ] Raporlar AI agent tarafından analiz edilebiliyor. (araçlar test edildi; gerçek istemci doğrulanmadı)
- [x] Kritik işlemleri bağlantıyı kuran kullanıcı onaylıyor. (onay testleri: kapsam, süre, değişmiş parametre, tek kullanım)
- [x] Kimlik doğrulama ve ödeme Kule üzerinden tamamlanıyor. (OAuth ve webhook testleri)
- [x] Bağlantılar dashboard üzerinden iptal edilebiliyor. (bağlantı yönetimi testleri)
- [x] Hassas veriler agent'a aktarılmıyor. (filtre ve projeksiyon testleri)
- [x] Mevcut dashboard ve REST API davranışları korunuyor. (tam backend ve frontend regresyon paketleri geçti)
- [x] Backend, frontend ve entegrasyon testleri geçiyor.
- [x] Türkçe ve İngilizce kullanıcı deneyimi tamamlanmış. (mesaj eşliği ve iki dilli bileşen testleri)
- [ ] Kurulum dokümantasyonu ve production yapılandırması hazır. (dosyalar hazır; production doğrulaması yapılmadı)
