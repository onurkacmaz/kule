# Kule MCP istemci kurulum rehberleri

Kule'nin uzak MCP sunucusu Streamable HTTP üzerinden `https://mcp.kule.watch/mcp`
adresinde yayınlanır. Kimlik doğrulama OAuth 2.0 (yetkilendirme kodu + PKCE) ile
yapılır; istemciler Dynamic Client Registration (`/oauth/register`) üzerinden
kaydolabilir. Kule, sunucu adresini `/.well-known/oauth-protected-resource/mcp`
ve `/.well-known/oauth-authorization-server` üzerinden duyurur.

> **Doğrulama durumu:** Bu sayfadaki adımlar istemcilerin resmi dokumentasyonuna
> göre (Aralık 2026) hazırlanmıştır. Gerçek ChatGPT, Claude, Cursor ve Codex
> hesaplarıyla uçtan uca bağlantı testi bu depoda henüz yapılmamıştır; aşağıdaki
> uyumluluk tablosu bu nedenle açık bırakılmıştır. Bir istemcide bağlantı
> kurduğunuzda ilgili hücreleri doğrulama tarihiyle işaretleyin.

## Başlamadan önce

- Organizasyon MCP içeren geçerli bir ücretli planda olmalı. Ödeme sağlayıcısı üzerinden alınan planlarda ilk başarılı tahsilat gerekir. Elle verilen ücretli planlar da uygundur. Free ve deneme planlarında MCP kapalıdır.
- Bağlantıyı kuran kullanıcı organizasyonun üyesi olmalıdır; izinler kullanıcının
  rolüyle sınırlıdır.
- Onay ekranında organizasyon ve modül izinleri (Read/Write) seçilir. Yazma
  işlemleri kritik olduğunda Kule üzerinden ayrıca onaylanır.
- Arayüz adımları istemci sürümüne göre biraz değişebilir. İstemci OAuth
  bağlantısını başlattığında Kule oturum açma/onay ekranına yönlenirsiniz.

## ChatGPT

1. ChatGPT web'de [Plugins](https://chatgpt.com/plugins) sayfasını açın.
2. Artı düğmesine basın ve **Add custom MCP server** seçin.
3. Bir ad girin (örneğin `Kule`) ve **Connection** altındaki **Server URL**
   alanına `https://mcp.kule.watch/mcp` yazın.
4. **Authentication** için OAuth seçeneğini kullanın.
5. Risk uyarısını okuyup onay kutusunu işaretleyin ve **Create as a plugin**
   seçeneğine basın.
6. Eklentiyi kişisel eklentilerinizde açıp **Install** edin.
7. Yeni bir sohbette `@` yazıp eklentiyi seçerek bir araç çağırtın.

Çalışma alanı politikaları (örneğin yönetici kısıtları) ve eski **Developer
Mode** akışı hesabınıza göre farklılık gösterebilir. Eski akışta **Settings →
Apps → Create** üzerinden aynı sunucu URL'si eklenir.

## Claude

### Pro ve Max (bireysel)

1. **Customize → Connectors** sayfasını açın.
2. **+ Add → Add custom connector** seçeneğine basın.
3. Bir ad girin ve uzak MCP sunucu URL'si olarak
   `https://mcp.kule.watch/mcp` yazın.
4. Claude'un algıladığı kimlik doğrulama ayarını **OAuth** olarak bırakın.
5. OAuth istemcisi için Claude'un kendi kimliğini (CIMD) veya otomatik
   kaydı (DCR) seçebilirsiniz; Kule ikisini de kabul eder.
6. **Add** düğmesiyle kaydettikten sonra bağlantıyı onaylayın ve Kule
   ekranında organizasyon/izin seçimini tamamlayın.

### Team ve Enterprise

1. Organizasyon sahibi **Organization settings → Connectors** sayfasından
   **Add → Custom → Web** ile aynı URL'yi ekler.
2. Üyeler daha sonra [Connectors](https://claude.ai/customize/connectors)
   sayfasından bağlantıyı kendi hesaplarıyla onaylar.

## Cursor

Cursor uzak MCP sunucularını `mcp.json` içinden ya da **Customize → MCPs**
ekranından yönetir.

1. **Customize → MCPs** ekranını açın veya proje kökünde `.cursor/mcp.json`
   (yalnızca bu proje) ya da `~/.cursor/mcp.json` (tüm projeler) dosyasını
   oluşturun.
2. Aşağıdaki kaydı ekleyin:

   ```json
   {
     "mcpServers": {
       "kule": {
         "url": "https://mcp.kule.watch/mcp"
       }
     }
   }
   ```

3. Kaydettikten sonra **Customize → MCPs** bölümünde `kule` sunucusunun
   etkin olduğunu doğrulayın; gerekirse Cursor'ı yeniden başlatın.
4. İlk kullanımda Cursor OAuth akışını başlatır (DCR + PKCE). Tarayıcıda Kule
   onay ekranını tamamlayın ve izinleri seçin.

Sunucu ilk istekte `401` ve OAuth metadata döndürdüğü için `.cursor/mcp.json`
içinde ayrıca API anahtarı veya `headers` tanımlamaya gerek yoktur.

## Codex

Codex, MCP sunucularını `~/.codex/config.toml` (veya güvenilen projelerde
`.codex/config.toml`) içinde `[mcp_servers.<ad>]` tablosu olarak tutar.

### CLI

```bash
codex mcp add kule --url https://mcp.kule.watch/mcp
codex mcp login kule
```

`codex mcp login kule` tarayıcıda OAuth oturumu açar. Tarayıcı olmayan bir
terminalde `--no-browser` ekleyip yazdırılan adresi başka bir tarayıcıda
açabilirsiniz. Bağlantıyı `codex mcp list` ile kontrol edin.

### config.toml

```toml
[mcp_servers.kule]
url = "https://mcp.kule.watch/mcp"
```

### ChatGPT masaüstü uygulaması

**Settings → MCP servers → Add server** ekranında sunucu adını `Kule`, türü
**Streamable HTTP**, URL'yi `https://mcp.kule.watch/mcp` seçin; kaydettikten
sonra **Authenticate** ile oturum açın.

## Uyumluluk tablosu

Gerçek istemci testi yapılmadan aşağıdaki hücreler işaretlenmez. Kule tarafında
protokol akışı (keşif, DCR, PKCE, token yenileme, araç/kaynak/şablon/prompt
listeleme, izin daraltma, iptal) otomatik HTTP testleriyle doğrulanır; bu
istemcilerin kendi davranışları ayrıca test edilmelidir.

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

MCP Inspector ile uçtan uca protokol doğrulaması da gerçek bir dağıtım ortamı
gerektirdiğinden henüz çalıştırılmamıştır.

## Sorun giderme

- **Ödeme/erişim hatası:** Organizasyonun ücretli planda olduğundan ve ilk
  ödemenin başarıyla kaydedildiğinden emin olun. Free ve trial kapalıdır.
- **İzin hatası:** Onay ekranında seçilen izinler ile kullanıcının rolü birlikte
  uygulanır. Daha fazla izin gerekirse bağlantıyı yeniden yetkilendirin.
- **Bağlantı iptali:** Bağlantı Kule'de **Settings → AI & MCP** ekranından
  iptal edilir; iptal edilen bağlantının token'ları bir sonraki istekte
  reddedilir. İstemcide eski kaydı silip yeniden bağlanın.
- **Kaynak/prompt desteği:** Bazı istemciler MCP Resources ve Prompts
  özelliklerini göstermez. Bu durumda temel iş akışlarını araçlar üzerinden
  yürütmek mümkündür.
