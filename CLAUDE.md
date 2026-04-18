- bu dediğim tüm düzenlemeleri WP CLI ile veya istediğin herhangi bi sistemle canlı olarak test et laragonda, ekli olan api key ler falan hepsi canlı production api leri ve hepsi çalışır durumda, istediğin gibi istek atıp çalışıp çalışmadığını test edebilirsin. bana %100 yaptım eminim diyene kadar gelme, yap, test et, emin ol, sonra tamamladım de.
- tasarımların güzel olması da önemli ayrıca. Modern, sade, anlaşılır ve temiz olması.
- yazdığın her kodda ana dil ingilizce olmalı ve çevrilebilir bir metin olmalı. 
- yazdığın tüm kodları maksimum güvenlik + maksimum performansda çalışacak şekilde yazmalısın.
- tüm yaptığın düzenlemeleri hem varyasyonlu hem basit ürünlerde çalışacak şekilde yapman lazım, genelde hep basit ürünler için yapıp geçiyorsun ama bu bi hata, mutlaka varyasyonlarda da düzgün çalışıyor olmalı.
- hem playwright mcp var şuan pc imde hem wp clı var, ikisini de istediğin gibi kullanabilirsin
Sitelerin Bilgileri :

kodlama.test → /c/laragon/www/Kodlama (login: niyht / test1234)
liv-deneme.test → /c/laragon/www/liv-deneme (login: niyht / niyht)
WP CLI:

Playwright MCP'ye Chromium browser yüklendi (browser_install)
PHP="/c/laragon/bin/php/php-8.1.10-Win32-vs16-x64/php.exe"
WP="/c/laragon/bin/wp-cli.phar"
export PATH="/c/laragon/bin/mysql/mysql-8.0.30-winx64/bin:$PATH"



BrikPanel UI Tasarim Sistemi — Prompt
Asagidaki tasarim dilini kullan. Bu Shopify Admin'den esinlenmis, minimal, modern, KOBi-dostu bir WordPress admin arayuzu tarzidir.

Renk Paleti

--bg: #f1f1f1           (sayfa arka plani, acik gri)
--card: #ffffff          (kart arka plani, beyaz)
--text: #303030          (ana metin, neredeyse siyah)
--text-secondary: #616161 (ikincil metin, koyu gri)
--text-muted: #8a8a8a   (soluk metin, placeholder'lar)
--border: #e3e3e3        (kart ve alan borderlari)
--input-border: #8a8a8a  (input borderlari, text-muted ile ayni)
--input-focus: #303030   (focus borderi, ana metin rengi)
--primary: #303030       (buton arka plani, siyaha yakin)
--primary-hover: #1a1a1a (buton hover)
--success: #1a8917       (basari yesil)
--error: #d72c0d         (hata kirmizi)
Renk felsefesi: Monokrom. Parlak renk KULLANMA. Primary bile siyaha yakin koyu gri. Renk sadece success/error durumlarinda kullanilir. Geri kalan her sey gri tonlari.

Tipografi
Font: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto (sistem fontu)
Label'lar: 0.8125rem (13px), font-weight: 600
Input text: 0.875rem (14px), font-weight: 400
Baslik (h1): 1.125rem (18px), font-weight: 600
Kucuk metin/badge: 0.75rem (12px), font-weight: 550
Satir yuksekligi: 1.5
Bosluklar
Kartlar arasi: 1rem gap (flex column)
Kart ici padding: 1.25rem 1.5rem
Input padding: 0.625rem 0.75rem
Label-input arasi: 0.375rem
Alanlar arasi (field gap): 0.75rem
Sayfa max-width: 820px, ortalanmis
Kart Yapisi
Beyaz arka plan, 0.75rem border-radius, 1px solid #e3e3e3 border
box-shadow: 0 1px 3px rgba(0,0,0,0.08) — cok hafif golge
Her mantiksal alan grubunu ayri bir kart icine koy
Kartlar dikey olarak 1rem aralikla dizilir
Inputlar
Border: 1px solid #8a8a8a, border-radius: 0.5rem
Focus: border #303030 olur + box-shadow: 0 0 0 1px #303030 (cift cizgi efekti)
Placeholder rengi: #8a8a8a
Hata durumu: border+shadow #d72c0d kirmizi
Input Group (prefix/suffix)
Dis cerceve 1px solid #8a8a8a, border-radius 0.5rem
Prefix (orn. para birimi "₺"): background: #f7f7f7, border-right: 1px solid #e3e3e3
Suffix (orn. birim "kg"): ayni ama border-left
Icteki input'un borderi YOK
Butonlar
Primary (koyu):

background: #303030, color: #fff
box-shadow: inset 0 -1px 0 rgba(0,0,0,0.2), inset 0 1px 0 rgba(255,255,255,0.1) — hafif Shopify bevel
Hover: #1a1a1a
Secondary (acik):

background: #fff, color: #303030
box-shadow: inset 0 0 0 1px #e3e3e3, 0 1px 0 rgba(0,0,0,0.05) — ince border efekti
Hover: #f7f7f7
Her iki buton: 0.8125rem font, font-weight: 550, 0.5rem border-radius, padding: 0.5rem 1rem

Toggle Switch
40px x 22px, border-radius 22px
Kapali: background: #ccc
Acik: background: #303030 (primary)
Slider: 16px beyaz daire, box-shadow: 0 1px 3px rgba(0,0,0,0.2)
Transition: 0.15s ease
Collapse/Acilir Kaparir Bolum
CSS Grid tekniği: grid-template-rows: 0fr (kapali) → 1fr (acik)
opacity: 0 → 1, transition: 0.25s cubic-bezier(.4,0,.2,1)
Ic eleman overflow: hidden ile sarili
Header
Sticky, top: 32px (WP admin bar yuksekligi)
Beyaz arka plan, alt border, hafif golge
Sol: geri butonu (ok ikonu + "Products") + sayfa basligi
Sag: aksiyon butonlari (View, Duplicate, Save, Publish)
Toast Notification
Sag ust kose, position: fixed, top: 44px, right: 20px
Basari: background: #e4f5e1, color: #1a6b15, border: 1px solid #b7e1b0
Hata: background: #fce4e4, color: #c62828, border: 1px solid #f1b0b0
Giris animasyonu: transform: translateX(110%) → translateX(0), 0.3s cubic-bezier
3.5 saniye sonra kaybolur
Gorsel Yukleme Alani (Dropzone)
border: 2px dashed #e3e3e3, border-radius 0.75rem, background #fafafa
Ortada ikon + "Drag & drop images here" + "Add images" butonu
Hover/dragover: border koyu gri olur, arka plan koyulasir
Yukleme sirasinda: 80x80 placeholder kare, icinde donen spinner (CSS @keyframes spin)
