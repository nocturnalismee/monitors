# Audit UI/UX — monitors

Tanggal: 30 November 2026
Cakupan: 10 rute admin + halaman publik `/status` + `/login`, desktop 1440×900, mobile 390×844, tema terang & gelap.
Sifat: analisis, tanpa perubahan kode.

Tindak lanjut: **P1-1..P1-3, P2 quick wins, P2 penuh, dan P3 sudah diimplementasikan.** P1/P2 mencakup kontras, nama aksesibel, SRI, scroll Export, kartu mobile Servers/IP Reputation, brand login→admin, dan floor tipografi 12px. P3 mencakup fallback tema tanpa JS + cookie, copy/backoff SSE yang jujur, sticky Save Settings dengan indikator unsaved, hierarki CTA Export, serta kontras tema gelap (`--sv-danger`, auth muted). axe-core: 0 violation pada 20 rute di tema terang dan gelap.

## Metodologi & provenance

- **Assessment A (desain):** review terisolasi berbasis screenshot, source view/CSS, Nielsen 10 heuristic, persona, dan design specificity. Sesi `ses_dd4a8e35dffeKJqPlVlOnZKIxp`.
- **Assessment B (teknis):** axe-core (WCAG 2.0/2.1/2.2 A/AA), pengukuran DOM, uji keyboard/drawer, kontras terhitung, throttle CDP 1,6 Mbps/150 ms, dan detector Impeccable. Sesi `ses_dd4a8e35cffeys1Jv7UQ9ggAh3`.
- **Bukti:** screenshot di `/tmp/opencode/ui-audit/`, hasil axe di `/tmp/opencode/ui-audit/audit.json`, live app `http://127.0.0.1:8081`.
- **Batasan:** detector tidak mem-parse template PHP; temuan template berasal dari axe/DOM. Safari/Firefox, screen reader nyata, perangkat sentuh fisik, dan CDN outage belum diuji. Tidak ada `PRODUCT.md`; sistem visual yang ada dianggap otoritas (refinement, bukan redesign).

## Verdict

**Produk data yang kuat, shell-nya belum selesai.** Layout admin kompeten dan padat data, tetapi justru informasi paling penting — status server — terpotong di desktop 1440 dan di mobile. Navigasi mobile berupa tombol ikon mengambang tanpa nama dan tanpa manajemen fokus. Halaman login punya karakter editorial yang jelas, tetapi terpisah dari dunia admin yang masih terasa Bootstrap dengan skin.

**Design specificity:** Bootstrap 5.3 dashboard dengan skin custom; POV asli terkurung di layar login. Arah yang tepat adalah refinement: pertahankan kepadatan dan identitas gelap-teal, selesaikan pola responsif yang sudah ada di `/status`, dan satukan aksen/brand.

| Dimensi | Skor |
|---|---|
| Nielsen heuristics (A) | **24/40** |
| Accessibility (B) | **8/20** |
| Performance (B) | **8/20** |
| Theming (B) | **13/20** |
| Responsive (B) | **11/20** |
| Implementation integrity (B) | **10/20** |
| **Total teknis** | **50/100** |

Tidak ada P0 (tidak ada kehilangan data atau kebocoran). P1 di bawah adalah blocker operasional.

## Kekuatan

1. **KPI card sekaligus filter live** (`dashboard.php:143-185`): klik kartu memfilter tabel, ada timestamp live — gesture triage yang efisien.
2. **Pola mobile yang benar sudah ada di repo**: `/status` memakai kartu bertumpuk `data-label` di ≤767px (`components.css:2100-2155`), dan Alerts sudah mengadopsinya (`2941-2972`). Perbaikan tabel admin tidak perlu menemukan pola baru.
3. **Dark mode ter-token, bukan tempelan** (`tokens.css:8-48`), dengan angka tabular/mono (`components.css:224-232`) sehingga telemetri mudah dipindai.
4. **Struktur halaman detail server kuat**: KPI, donut RAM/Disk, status layanan, dan empat kartu chart memberi gambaran menyeluruh dalam satu layar.

## Temuan prioritas

### P1 — wajib sebelum dianggap selesai

| ID | Temuan | Bukti | Dampak | Perbaikan |
|---|---|---|---|---|
| **P1-1** | Kolom Status/Queue terpotong di desktop dan mobile; wrapper tidak bisa di-scroll keyboard | Dashboard 1205px di shell 1154px (1440); mobile 1132px di 364px; `STATUS` di x=1390–1478. Wrapper `overflow-x:auto` tanpa `tabindex`/role/nama. | Operator tidak bisa melihat DOWN vs PENDING tanpa scroll; pengguna keyboard tidak bisa mencapai kolom tersembunyi. | Pin Name+Status; pindahkan metrik sekunder ke row-expander; <768px pakai kartu `data-label` dari `/status`; wrapper `tabindex="0" role="region" aria-label="…"`. |
| **P1-2** | Toggle navigasi mobile tak bernama, tidak memindahkan fokus, dan menutupi konten | `nav.php:111-113`; `.sidebar-mobile-toggle` `components.css:1436`; `sidebar.js:85-93`. 44×44 fixed di (16,784), hanya `<i>`; axe `button-name`. Fokus tetap di toggle; `main.inert=false`; Tab masuk ke konten di belakang overlay. | Satu-satunya jalan ke Dashboard/Servers/Alerts tidak diketahui AT dan membingungkan pengguna sentuh; tombol menimpa teks/form. | Beri `aria-label="Open navigation"`; pindahkan fokus ke link pertama; trap Tab; `inert`/`aria-hidden` pada main; tambah top bar berlabel atau bottom tab 4 tujuan. |
| **P1-3** | ECharts memblokir first paint di semua halaman | `head.php:50`: 271 KB transfer / 1,03 MB decoded, 2,8 dtk pada 200 KB/s; 8 resource render-blocking. FCP/LCP ±3,0 dtk; tanpa ECharts FCP login 1,60→2,99 dtk. | Admin terasa lambat di jaringan buruk, termasuk halaman yang tidak punya chart. | Keluarkan ECharts dari `head` global; muat `defer` hanya di route chart; idealnya self-host. |

### P2 — penting, dampak nyata

| ID | Temuan | Bukti | Perbaikan |
|---|---|---|---|
| **P2-1** | Tabel admin mobile terpotong; `/export` benar-benar ter-clip | Servers 1084px di 390px; hanya Name/Host/Location terlihat. `components.css:2848` membuat `.table-responsive` `overflow:hidden`; tabel export 400px di 364px tanpa scroll. | Terapkan pola kartu `data-label` untuk servers, ip-reputation, dashboard; hapus `overflow:hidden` global; sisakan scroll horizontal hanya untuk telemetri yang memang lebar. |
| **P2-2** | Kontras dan mikrotipe gagal di state “perhatian” | Tab aktif settings **3,97:1 terang / 3,71:1 gelap** (13,6px) karena `.nav-pills` Bootstrap menang atas `components.css:1129`; kode login **2,39:1 / 2,57:1** pada 10,24px (`components.css:4220`, token `3739/3756`); badge pending/warning **4,14:1** di terang (`2514/2606`). Metadata 0,61rem/9,8px (`797,805`); 60 teks <12px di dashboard. | Naikkan kontras ke ≥4,5:1; samakan token aksen; naikkan floor metadata ke 12px; sediakan mode density/NOC. |
| **P2-3** | Nama aksesibel rusak | 12 `<i aria-label>` tanpa role (`dashboard.php:336,341,342`; `status.php:194,200,201`); input/select ip-reputation tanpa `for`/`id` (`ip_reputation.php:49-54`, axe `select-name` kritis); tombol mata login terlihat “VIEW” tetapi bernama “Show password” (`login.php:80-82`). | `aria-hidden` + teks visually-hidden, atau `role="img"`; `<label for>`; samakan visible/accessible name; target ≥24px (≥44px untuk coarse pointer). |
| **P2-4** | Dependency CDN tanpa SRI/defer | Bootstrap CSS/JS, Tabler Icons, ECharts dari `cdn.jsdelivr.net` (`head.php:35-36,50`; `footer.php:4`); tidak ada `integrity`/`crossorigin`; ECharts global. | Tambah SRI + `crossorigin`, atau self-host dengan fallback lokal; muat JS non-kritis dengan `defer`. |

### P3 — polish dan konsistensi

- **P3-1 — Theme fallback salah tanpa JS.** `head.php:25` hardcode `data-bs-theme="dark"`, tidak ada `<meta name="color-scheme">`; tanpa JS + OS terang halaman tetap gelap. FOUC dengan JS tidak tereproduksi. Tambahkan `color-scheme: light dark`, render preferensi dari cookie/server, default terang.
- **P3-2 — Pesan 429 SSE menyesatkan.** Tab dashboard ketiga mendapat `429` + `Retry-After: 30`, tetapi UI berkata “Offline | retry in 2s”, lalu retry 2/4/8 dtk dan mengabaikan header. Bedakan “kapasitas stream penuh” dari “server offline”; hormati `Retry-After`.
- **P3-3 — Dua dunia visual, tiga aksen.** Login editorial (bust, serif, mono; `login.php:40-46`, `components.css:4051`) vs admin Bootstrap biru/teal. Di admin: teal token, cyan `btn-info`, dan biru `btn-primary` (Export) bercampur. Putuskan apakah login adalah gateway brand (bawa hijau/mono/sudut persegi ke admin) atau identitas publik terpisah; satukan skala aksen.
- **P3-4 — Detail operasional.** Settings 1.700px dengan Save hanya di bawah, tanpa indikator unsaved; export punya empat CTA biru identik; format tanggal `mm/dd/yyyy` vs ISO di tabel; placeholder pencarian terpotong; “Pending” dan “No recent update” untuk state yang sama.

## Persona red flags

- **SRE on-call pukul 03.00 di ponsel:** status/aksi di luar layar, navigasi berupa kotak mengambang tanpa label, badge severity justru paling rendah kontras.
- **Layar NOC / wall display:** metadata 9,8–12px tidak terbaca dari jarak; tidak ada mode kiosk/large-type.
- **Admin pertama kali:** “Panel: generic”, “Queue”, “NET”, dan banner worker 8 item mengasumsikan kosakata domain; Settings panjang satu kolom.
- **Keyboard/screen reader:** toggle tanpa nama, `VIEW` tidak cocok dengan nama aksesibel, 12 ikon salah memakai `aria-label`.

## Rencana perbaikan yang disarankan

**Quick wins (±1 hari, dampak besar):**
1. `aria-label` + manajemen fokus/inert untuk drawer; `aria-hidden` pada ikon dekoratif.
2. Perbaiki kontras tab settings, kode login, badge terang; naikkan floor teks ke 12px.
3. `label for` untuk ip-reputation; samakan nama tombol mata login.
4. Pindahkan ECharts dari `head` global ke route chart dengan `defer`.
5. Tambah SRI/`crossorigin` atau self-host.
6. Perbaiki copy + `Retry-After` untuk 429 SSE.

**Struktural (±3–5 hari):**
1. Terapkan pola kartu `data-label` di dashboard/servers/ip-reputation; sticky Name+Status untuk desktop lebar.
2. Top bar mobile berlabel (brand + Menu) dan drawer `<dialog>`/focus trap; hentikan tombol mengambang menimpa konten.
3. Satukan aksen (teal sebagai primary; hapus cyan/biru Bootstrap yang bersaing) dan tentukan arah brand login↔admin.
4. Sticky save bar + indikator unsaved di Settings; rapikan hierarki CTA export.

**Kriteria selesai yang disarankan:**
- axe: 0 critical/serious; tidak ada kontrol tanpa nama.
- Drawer dapat dibuka/ditutup keyboard, fokus masuk dan kembali, Escape bekerja.
- Tidak ada konten ter-clip pada 320px; tabel sempit menjadi kartu.
- LCP mobile 4G < 2,5 dtk; ECharts tidak dimuat di halaman non-chart.
- Semua teks ≥12px (kecuali legal), target sentuh ≥44px.

## Pertanyaan untuk pemilik produk

1. Apakah login editorial (bust/serif/mono) adalah identitas brand yang disengaja, atau template yang tertinggal? Jika disengaja, apakah admin harus mewarisi hijau/mono/sudut persegi?
2. Berapa proporsi triage yang terjadi di ponsel? Mobile first-class (baca + aksi) atau read-only?
3. Apakah 9,8–12px adalah pilihan density untuk inventaris besar/layar NOC, atau boleh dinaikkan dan ditambah mode wall-display?
4. Prioritas berikutnya: perbaiki P1 saja, P1+P2, atau lanjut sampai design-system pass?

## Lampiran

- **Per halaman (axe desktop/mobile):** login 3/3; dashboard 3/3; servers 2/3; server-detail 0/0; alerts 1/1; settings 1/2; status 2/2; ping 0/1; ip-reputation 1/1 (select-name kritis); export 0/1 (button-name mobile).
- **Transfer/request (throttle 1,6 Mbps):** login 651 KB/17; dashboard 854 KB/30; status 787 KB/24.
- **Detector:** 11 temuan — 10 `overused-font` (satu keluarga Inter berulang per `@font-face`) dan 1 advisory `codex-grid-background` (`components.css:287`); template PHP tidak diparse.
- **False positive:** FOUC dengan JS tidak tereproduksi; skip link bekerja; `.text-secondary` kontras 7,24:1/6,55:1 (masalahnya ukuran); dark badge 6,05:1; 10 peringatan font adalah satu isu, bukan sepuluh.
- **Screenshot kunci:** `dashboard-desktop.png`, `dashboard-mobile.png`, `servers-mobile.png`, `status-mobile.png`, `drawer-open-mobile.png`, `login-desktop.png`.
