# Kule MCP dashboard kapsam matrisi

Bu envanter [MCP uygulama planının](MCP_IMPLEMENTATION_PLAN.md) ilk fazını karşılar. Satırlar mevcut uygulama davranışını gelecekteki MCP karşılığına eşler. Araç adları önerilen arayüzü gösterir.

**Doğrudan** işlemler, bağlantı izni ve mevcut dashboard yetkisi varsa çalışır. **Onay** bağlantıyı kuran kullanıcının Kule'de inceleyip onayladığı işlemdir. **Kule** kullanıcının oturumunda tamamlanan işlemdir. **İstemci** ajan veya tarayıcıya ait sunum davranışıdır ve ayrı bir araç gerektirmez.

Tablolardaki backend adları `src/Features/<modül>/<özellik>` altındaki mevcut özelliklerdir. Bir satırda birden fazla davranış varsa parantezdeki koşul ilgili işleme uygulanır. Tüm işlemlerde mevcut rol, plan, kota ve kaynak kuralları geçerlidir.

## Dashboard, monitörler ve raporlar

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/dashboard` sağlık özeti, açık olay sayısı, trend, yaklaşan bakım ve nöbet | Monitoring/GetMonitors, GetIncidents, GetReportOverview, GetMaintenanceWindows, GetOnCallSchedules | Doğrudan `get_dashboard_overview`. Özetin her bölümü ilgili okuma iznine bağlı. |
| `/monitors` liste, arama, durum ve etiket filtreleri | Monitoring/GetMonitors | Doğrudan `list_monitors`. |
| `/monitors/[id]` yapılandırma, kontroller, ekran görüntüsü, olay geçmişi | Monitoring/GetMonitor, GetMonitorChecks, GetCheckScreenshot, GetIncidents | Doğrudan `get_monitor`, `get_monitor_checks`, `get_check_screenshot`, `list_incidents`. Özel ekran görüntüleri herkese açık URL ile sunulmaz. |
| Monitor uptime ve performans, saat aralığı ve rapor grafikleri | Monitoring/GetMonitorUptime, GetMonitorPerformance, GetReportOverview | Doğrudan `get_monitor_uptime`, `get_monitor_performance`, `get_report_overview`. |
| `/monitors/new` ve `/monitors/[id]/edit` oluşturma ve düzenleme | Monitoring/CreateMonitor, UpdateMonitor | Doğrudan `create_monitor`, `update_monitor`. Mevcut tür ve plan doğrulaması uygulanır. |
| Duraklatma, devam ettirme | Monitoring/PauseMonitor, ResumeMonitor | Doğrudan `pause_monitor`, `resume_monitor`. |
| Silme, toplu işlem, içe aktarma | Monitoring/DeleteMonitor, BulkUpdateMonitors, ImportMonitors | Onay `delete_monitor`, `bulk_update_monitors`, `import_monitors`. Mevcut toplu eylem listesi korunur. |
| Heartbeat ve gelen alarm kurulum bağlantılarını görüntüleme veya kopyalama | Monitoring/GetMonitor, ReceiveHeartbeat, ReceiveInboundAlert | Kule. Gizli URL'ler ve token'lar MCP çıktısına girmez. Gönderici uç noktaları entegrasyon trafiğine ayrılır. |
| `/reports` dönem, monitor, etiket ve karşılaştırma filtreleri, SLA/SLO, hata bütçeleri | Monitoring/GetReportOverview, GetSlaReport | Doğrudan `get_report_overview`, `get_sla_report`, `compare_periods`. Sıralama ve özet araçları aynı hesaplanmış veriyi kullanır. |
| CSV ve PDF indirme | Monitoring/GetReportOverview, GetSlaReport | `export_report` seçilen organizasyon ve filtreler için oturum gerektiren CSV veya PDF indirme bağlantısı oluşturur. Dosya Kule tarayıcı oturumunda indirilir. |
| Haftalık rapor e-postasını görüntüleme ve değiştirme | Monitoring/GetMonitoringSettings, UpdateMonitoringSettings | Doğrudan `get_monitoring_settings`, `update_monitoring_settings`. Yeni harici hedef ekleyen değişiklik varsa onay. |
| Kullanım ve monitor kotaları | Monitoring/GetMonitoringUsage | Doğrudan `get_monitoring_usage`. |

## Olaylar ve bakım

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/incidents`, `/incidents/[id]` liste, filtre, detay ve zaman çizelgesi | Monitoring/GetIncidents, GetIncident | Doğrudan `list_incidents`, `get_incident`, `get_incident_summary`. |
| Olayı kabul etme | Monitoring/AcknowledgeIncident, AcknowledgeIncidentByLink | Doğrudan `acknowledge_incident`. İmzalı e-posta bağlantısıyla kabul akışı Kule'de kalır. |
| Olay adını değiştirme | Monitoring/RenameIncident | Doğrudan `rename_incident` (iç olay). Onay (herkese açık sayfada görünen olayın adını değiştirme). |
| Zaman çizelgesi güncellemesi ekleme, düzenleme, silme | Monitoring/PostIncidentUpdate, EditIncidentUpdate, DeleteIncidentUpdate | Doğrudan `post_incident_update`, `edit_incident_update` (iç olay). Herkese açık içerik ekleme ve düzenleme onaylı. `delete_incident_update` onaylı. Yayın etkisi ilişkili status page üzerinden belirlenir. |
| Postmortem taslağı üretme ve kaydetme | Monitoring/DraftIncidentPostmortem, PublishPostmortem | Doğrudan `draft_postmortem` ve yayınlanmamış taslak kaydı. |
| Postmortem yayınlama, yayınlanmış metni güncelleme, yayından kaldırma veya silme | Monitoring/PublishPostmortem | Onay `publish_postmortem` ve aynı backend işleminin yayından kaldırma ve silme seçenekleri. |
| `/maintenance` liste ve detay | Monitoring/GetMaintenanceWindows, GetMaintenanceWindow | Doğrudan `list_maintenance_windows`, `get_maintenance_window`. |
| Bakım penceresi oluşturma, düzenleme, etkinleştirme/durdurma | Monitoring/CreateMaintenanceWindow, UpdateMaintenanceWindow | Doğrudan `create_maintenance_window`, `update_maintenance_window`. Toplu değişiklik onaylı. |
| Bakım penceresi silme | Monitoring/DeleteMaintenanceWindow | Onay `delete_maintenance_window`. |

## Bildirimler, nöbet ve eskalasyon

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/settings/notifications` kanal listesi ve detayları | Monitoring/GetNotificationChannels, GetNotificationChannel | Doğrudan `list_notification_channels`, `get_notification_channel`. Gizli alanlar çıkarılır. |
| `/settings/notifications/new`, `/settings/notifications/[id]` oluşturma, düzenleme, test ve silme | Monitoring/CreateNotificationChannel, UpdateNotificationChannel, TestNotificationChannel, DeleteNotificationChannel | Onay `create_notification_channel`, `test_notification_channel`, `delete_notification_channel`. `update_notification_channel` hedef değiştiriyorsa onaylı, diğer düzenlemeler doğrudan. Test mevcut gönderim sınırını korur. |
| Tarayıcı push kaydı ve kaldırma | Monitoring/GetPushConfig, CreatePushSubscription, DeletePushSubscription | Kule. İzin, abonelik ve cihaz anahtarları kullanıcının tarayıcısında yönetilir. |
| `/settings/on-call` nöbet takvimleri, mevcut nöbetçi ve geçici nöbet değişiklikleri | Monitoring/GetOnCallSchedules, GetOnCallSchedule | Doğrudan `list_on_call_schedules`, `get_on_call_schedule`, `get_current_on_call`. |
| Takvim ve geçici nöbet değişikliği oluşturma veya düzenleme | Monitoring/CreateOnCallSchedule, UpdateOnCallSchedule, CreateOnCallOverride | Doğrudan `create_on_call_schedule`, `update_on_call_schedule`, `create_on_call_override`. Bildirim alıcılarını değiştiren eylemler onaylı. |
| Takvim veya geçici nöbet değişikliği silme | Monitoring/DeleteOnCallSchedule, DeleteOnCallOverride | Onay `delete_on_call_schedule`, `delete_on_call_override`. |
| Takvim bağlantısını gösterme, oluşturma, yenileme ve abonelik | Monitoring/GetOnCallIcalLink, RotateOnCallIcalToken, GetOnCallScheduleIcal | Kule. Gizli takvim URL'si ve token agent'a verilmez. |
| Eskalasyon politikaları | Monitoring/GetEscalationPolicies, GetEscalationPolicy, CreateEscalationPolicy, UpdateEscalationPolicy, DeleteEscalationPolicy | Doğrudan liste/detay. Oluşturma ve düzenleme bildirim hedefi değişiyorsa onaylı, aksi halde doğrudan. Silme onaylı. |

## Durum sayfaları

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/status-pages`, `/status-pages/[id]` liste, detay, bileşen ve görünüm | StatusPage/GetStatusPages, GetStatusPage | Doğrudan `list_status_pages`, `get_status_page`. |
| `/status-pages/new` oluşturma, mevcut sayfada başlık, açıklama, bileşenler, monitor bağlama, markalama ve görünürlük | StatusPage/CreateStatusPage, UpdateStatusPage | Doğrudan `create_status_page`, `update_status_page` (iç hazırlık). İlk yayın, görünürlüğü değiştirme veya herkese açık içeriği değiştirme onaylı. Parola Kule'de yönetilir. |
| Sayfa silme | StatusPage/DeleteStatusPage | Onay `delete_status_page`. |
| Özel alan adını ekleme, doğrulama, kaldırma | StatusPage/SetCustomDomain, VerifyCustomDomain, RemoveCustomDomain | Onay `set_status_page_domain`, `verify_status_page_domain`, `remove_status_page_domain`. DNS değişikliği kullanıcının DNS sağlayıcısında yapılır. |
| Önizleme, geçmiş, özel alan adıyla görüntüleme, badge, feed ve widget | StatusPage/GetPublicStatusPage, GetPublicStatusPageByDomain, GetStatusPageHistory, GetStatusPageBadge, GetStatusPageFeed, GetStatusPageWidget | Doğrudan, bağlantının organizasyonundaki sayfalar için mevcut görünürlük kurallarıyla durum verisi ve entegrasyon bağlantıları. |
| Abone listeleme ve kaldırma | StatusPage/GetStatusPageSubscribers, DeleteStatusPageSubscriber | Doğrudan `list_status_page_subscribers`, onay `delete_status_page_subscriber`. |
| Parolalı sayfayı açma ve ziyaretçi aboneliğini oluşturma, doğrulama veya iptal etme | StatusPage/UnlockStatusPage, SubscribeToStatusPage, ConfirmStatusPageSubscription, CancelStatusPageSubscription | Kule ziyaretçi akışı. Ziyaretçinin parolası veya e-posta token'ı agent'a verilmez. |

## Organizasyon, ekip ve roller

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/settings` organizasyon adı ve ayarlar, saat dilimi, sayı ve tarih biçimleri, tercihler | Tenant/GetOrganization, GetOrganizationSettings, UpdateOrganization, UpdateOrganizationSettings | Doğrudan `get_current_organization`, `get_organization_settings`, `update_organization`, `update_organization_settings`. |
| Organizasyon değiştirme, oluşturma, silme | Tenant/GetOrganizations, CreateOrganization, DeleteOrganization | Kule. Agent bağlı olduğu organizasyonda kalır. Yeni organizasyon için ayrı OAuth bağlantısı gerekir. Silme mevcut kullanıcı onayından geçer. |
| `/settings/members` üyeleri ve bekleyen davetleri görüntüleme | Tenant/GetOrganization, GetInvitations | Doğrudan `list_members`, `list_invitations`. |
| Üye ekleme, rol değiştirme, çıkarma, davet gönderme ve iptal | Tenant/AddUserToOrganization, UpdateUserRoleOnOrganization, RemoveUserFromOrganization, SendInvitation, CancelInvitation | Onay `add_member`, `update_member_role`, `remove_member`, `invite_member`, `cancel_invitation`. |
| Gelen daveti açma, kabul etme, reddetme | Tenant/GetInvitationByToken, AcceptInvitation, RejectInvitation | Kule. Davet bağlantısı ve oturumla tamamlanır. |
| `/settings/roles` roller ve izin kataloğu | Acl/GetRoles, GetRole, GetPermissions, GetPermission | Doğrudan `list_roles`, `get_role`, `list_permissions`, `get_permission`. |
| Rol oluşturma, düzenleme, silme ve izin ekleme/çıkarma | Acl/CreateRole, UpdateRole, DeleteRole, AttachPermission, DetachPermission | Onay `create_role`, `update_role`, `delete_role`, `attach_role_permission`, `detach_role_permission`. |
| Ayrı ACL uç noktaları üzerinden rol atama/geri alma veya izin tanımı yönetme | Acl/AssignToUser, RemoveFromUser, CreatePermission, UpdatePermission, DeletePermission | Ek backend yetenekleri. Kapsama alınırsa aynı ekip yetkisi onayına ve mevcut admin kurallarına tabi. Dashboard rol düzenleyicisi bu yollar üzerinden ayrı bir izin kataloğu yönetimi sunmuyor. |

## Abonelik, webhook ve denetim

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/settings/billing`, `/plans` abonelik, plan, kota ve kullanım | Subscription/GetSubscription, GetPlans, GetPlan, GetLimits, GetUsage | Doğrudan `get_subscription`, `get_available_plans`, `get_subscription_limits`, `get_usage`. |
| Plan değişikliği önizlemesi | Subscription/Subscribe (preview) | Doğrudan `preview_plan_change`. Mevcut admin denetimi uygulanır. |
| Plan değişikliği, abonelik iptali | Subscription/Subscribe, Cancel | Onay `request_plan_change`, `request_subscription_cancellation`. İşlemin ödeme kısmı Kule'de tamamlanır. |
| Ödeme portalı, checkout, `/subscriptions/success` ve `/subscriptions/cancel` dönüşleri | Subscription/OpenBillingPortal, Subscribe, PaddleWebhook, StripeWebhook, PolarWebhook | Kule. `open_billing_portal` Kule'de kullanıcıya izlenecek yolu gösterebilir. Sağlayıcı oturum URL'leri ve ödeme bilgileri agent'a aktarılmaz. Sağlayıcı webhook'ları MCP aracı olmaz. |
| `/settings/webhooks` liste, detay, olay türleri ve teslimat geçmişi | Webhooks/GetWebhooks, GetWebhook, GetWebhookEvents, GetWebhookDeliveries | Doğrudan `list_webhooks`, `get_webhook`, `list_webhook_events`, `list_webhook_deliveries`. Teslimat yükleri ve yanıtları güvenilmeyen veri olarak ele alınır, sırlar ayıklanır. |
| `/settings/webhooks/new`, `/settings/webhooks/[id]` oluşturma, düzenleme, etkinleştirme/durdurma ve silme | Webhooks/CreateWebhook, UpdateWebhook, DeleteWebhook | Oluşturma, hedef değiştirme ve silme onaylı. Hedefi değiştirmeyen düzenlemeler doğrudan. Gizli anahtarı görüntüleme, kopyalama ve yenileme Kule'de. |
| `/settings/audit-log` filtreli liste, olay kataloğu ve kayıt detayı | Audit/GetAudits, GetEvents, GetAudit | Doğrudan `list_audit_logs`, `list_audit_events`, `get_audit_log`. Mevcut admin sınırı ve hassas alan filtreleri korunur. |

## Hesap, oturum ve tarayıcı

| Dashboard alanı ve eylem | Mevcut backend özelliği | Sınıf ve MCP karşılığı |
|---|---|---|
| `/settings/security` profil görüntüleme ve ad değiştirme | Auth/GetUser, UpdateProfile | Doğrudan `get_current_user`, `update_profile` (ad). Yalnızca bağlantıyı kuran hesap. |
| E-posta veya parola değiştirme, e-posta doğrulaması ve yeniden gönderme | Auth/UpdateProfile, ChangePassword, ConfirmIdentity, EmailVerification | Kule. Mevcut parola ve kimlik doğrulama adımları uygulanır. |
| 2FA kurma, doğrulama, kapatma, kurtarma kodlarını gösterme ve yenileme | Auth/TwoFactorAuth, ConfirmIdentity | Kule. TOTP ve kurtarma kodları agent'a verilmez. |
| Giriş yöntemleri, passkey ekleme/adlandırma/silme, OAuth sağlayıcı bağlama/ayırma | Auth/SignInMethods, Passkeys, SocialLogin, ConfirmIdentity | Kule. Giriş yöntemi yönetimi ve kimlik bilgileri kullanıcı oturumuna bağlı. |
| Giriş, kayıt, parola kurtarma, oturum kapatma, sosyal giriş ve ikinci faktör | Auth/Login, Register, PasswordReset, Logout, SocialLogin, Passkeys, TwoFactorAuth | Kule. MCP OAuth bağlantısı dashboard oturumu veya kimlik doğrulama aracı sağlamaz. |
| `/settings/privacy` kişisel veri dökümünü görme/indirme, silme isteği, silme isteğini geri alma ve hemen silme | Compliance/GdprExport, GdprDownload, GdprRequestDeletion, GdprCancelDeletion, GdprDelete | Kule. Hesap düzeyindeki veriler ve silme akışları Kule oturumunda kalır. |
| Dil, tema, kenar çubuğu, tablo sıralama ve seçim, kopyalama, grafik ve yeniden yükleme | Next.js session routes, yerel arayüz durumları ve yukarıdaki okuma işlemleri | İstemci. Organizasyon ve rapor ayarları kendi satırlarında ele alınır. |
| AI & MCP bağlantı yönetimi, izinleri daraltma, iptal ve onay geçmişi | Planlanan Settings → AI & MCP ve Sanctum API'si | Kule. Agent yalnızca kendi işleminin durumunu `get_operation_status` ile okuyabilir. |

## Kapsam kontrolü

- Dashboard rotaları `kule-fe/src/app/(app)` altındaki page dosyalarından alındı. Hesap ve organizasyon geçişleri için `(auth)`, `organizations` ve `src/components/app` de incelendi.
- Veri işlemleri `src/lib/queries.ts`, ilgili bileşenlerdeki mutations ve dosya indirme çağrıları, cihaz push kodu ve backend `Routes` dosyalarıyla karşılaştırıldı.
- Caddy için TLS izin kontrolü, ödeme webhook'ları, harici heartbeat ve inbound alert alıcıları, teslimat işleri ve sistem bakımı dashboard işlemi değildir. Bir dashboard özelliğini besliyorsa ilgili satırda açıklanır.
- Uygulama testleri her doğrudan ve onaylı satır için izin, organizasyon sınırı ve mevcut REST kuralı eşliğini kontrol etmeli. Kule satırları doğru kullanıcı akışına yönlenmeli ve gizli veri döndürmemeli. Her yeni dashboard eylemi için bu matrise bir satır eklenmeli.
