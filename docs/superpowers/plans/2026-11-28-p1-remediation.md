# Remediasi Temuan Tinggi (P1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menutup 15 temuan P1 hasil audit 2026-11-28 — race condition data ingest/alert, idempotensi push, kebocoran data publik, spoofing IP, replay HMAC, lock worker, dan batas SSE — dengan test yang membuktikan perilaku barunya.

**Architecture:** Perbaikan dilakukan sebagai lapisan tipis di atas arsitektur yang ada: service statis baru hanya untuk logika yang perlu diuji langsung (`ServerStateService`, `SseLimiter`), migrasi SQL yang selalu disertai pembaruan `database/schema.sql`, dan perubahan minimal di controller/worker. Tidak ada refactor besar, tidak ada dependency baru, dan perilaku instalasi lama harus tetap kompatibel kecuali disebutkan eksplisit.

**Tech Stack:** PHP 8.2+ (`declare(strict_types=1)`, PDO MySQL native prepares), MySQL 8.0 (partitioning, `GET_LOCK`, `INSERT IGNORE`), Redis opsional, test script standalone di `tests/`.

**Spec:** §3 "Sumber Temuan (P1)" di dokumen ini, berasal dari audit 2026-11-28 (bagian "Temuan Tinggi P1").

---

## Global Constraints

- PHP minimum 8.2; setiap file PHP baru wajib `declare(strict_types=1);`.
- MySQL 8.0 / MariaDB yang mendukung `RANGE COLUMNS` dan `GET_LOCK`; semua query memakai named PDO parameter (`:name`), bukan interpolasi nilai.
- Tidak menambah Composer, PHPUnit, framework, atau dependency runtime baru. Test tetap script PHP standalone.
- Setiap perubahan schema **wajib** ditulis dua kali: migrasi baru di `database/migrations/YYYYMMDD_nama.sql` **dan** perubahan yang sama di `database/schema.sql` (schema canonical).
- Jangan menyentuh `backup/`, `backup-noc.developers.web.id.tar.gz`, atau `config/local.php.bak`. File tersebut tidak boleh masuk commit.
- Jangan menjalankan installer terhadap DB produksi. Test memakai DB disposable (`monitors_test`).
- Semua perilaku lama harus tetap bekerja untuk instalasi yang sudah ada; perubahan default keamanan (redaksi alert) didokumentasikan di README.
- Satu task = satu commit. Commit message memakai prefix `fix(p1-N): ...` sesuai nomor temuan.

---

## Review Focus

1. **Installer dijalankan saat `config/local.php` hilang tetapi DB sudah berisi data.** Yang diharapkan: installer menolak dan tidak menimpa settings, password admin, atau `APP_KEY`. Diuji di Task 14.
2. **Rantai proxy berisi hanya hop trusted, IPv6, atau `CF-Connecting-IP` dari remote yang tidak trusted.** Yang diharapkan: IP klien tidak bisa dipalsukan dan `isHttps` memakai hop terdekat. Diuji di Task 9.
3. **Partisi `pmin` memuat metrik terbaru, atau rollup watermark belum pernah tercatat.** Yang diharapkan: retention tidak menghapus partisi yang masih memuat data mentah belum di-rollup. Diuji di Task 6.
4. **Dua worker alert berjalan bersamaan untuk server/tipe yang sama.** Yang diharapkan: tepat satu alert dibuat, tidak deadlock, dan lock timeout tidak menyebabkan alert hilang diam-diam. Diuji di Task 4.
5. **Setelah `host`/server nonaktif difilter untuk publik, dashboard admin harus tetap melihat data lengkap.** Yang diharapkan: session login melihat `host` dan `include_inactive`, anonim tidak. Diuji di Task 7.

---

## 1. File Structure

**File baru:**

| Path | Tanggung jawab |
|---|---|
| `tests/support/assert.php` | Helper `expect(bool $condition, string $message): void` untuk test baru |
| `tests/support/db.php` | `test_db(): PDO`, `test_db_connection(): PDO`, `skip_if_no_db(string $test): void` |
| `tests/run_all.sh` | Menjalankan semua `tests/*_test.php`, merangkum PASS/FAIL/SKIP |
| `app/Services/ServerStateService.php` | Update pointer `servers.latest_metric_id` secara monotonik |
| `app/Services/Security/SseLimiter.php` | Slot lock per-user/global untuk endpoint SSE |
| `tests/latest_metric_pointer_test.php` | P1-1 |
| `tests/latest_metric_join_test.php` | P1-6 |
| `tests/alert_delivery_retry_test.php` | P1-2 |
| `tests/alert_cooldown_lock_test.php` | P1-3 |
| `tests/push_idempotency_test.php` | P1-4 |
| `tests/pmin_reclaim_test.php` | P1-5 |
| `tests/status_public_visibility_test.php` | P1-7 |
| `tests/public_alerts_redaction_test.php` | P1-8 |
| `tests/xff_client_ip_test.php` (atau perluas `proxy_trust_test.php`) | P1-9 |
| `tests/push_replay_test.php` | P1-10 |
| `tests/worker_lock_test.php` | P1-11 |
| `tests/sse_limiter_test.php` | P1-12 |
| `tests/push_disk_auth_order_test.php` | P1-13 |
| `tests/no_default_credentials_test.php` | P1-14 |

**File yang dimodifikasi (utama):** `PushController.php`, `PushDiskController.php`, `PushAuthService.php`, `AlertService.php`, `AlertDeliveryWorker.php`, `PingService.php`, `RetentionService.php`, `StatusController.php`, `LiveStreamController.php`, `EventsController.php`, `SettingsService.php`, `ProxyTrustService.php`, `WorkerService.php`, `Database.php`, `core.php`, `database/schema.sql`, `README.md`, `public/install.php`, `tests/authz_matrix.sh`, tiga script di `agents/`.

---

## 2. Sumber Temuan (P1)

| ID | Temuan | Bukti utama |
|---|---|---|
| P1-1 | `latest_metric_id` bisa mundur / `last_seen_at` stale → false `server_down` | `PushController.php:194` |
| P1-2 | Claim delivery menambah `available_at` tanpa menaikkan `attempts`; retry tak terbatas | `AlertDeliveryWorker.php:51-59` |
| P1-3 | Cek cooldown lalu insert tidak atomik → alert ganda | `AlertService.php:106-151` |
| P1-4 | Push tidak idempoten; retry menduplikasi metrik | `PushController.php:177-180` |
| P1-5 | Partisi `pmin` tidak pernah direklaim | `RetentionService.php:95-101` |
| P1-6 | Join `m.id = s.latest_metric_id` tidak bisa partition pruning | `Database.php:117-145` |
| P1-7 | `/api/status` membocorkan `host`, server nonaktif, `?id=` nonaktif | `StatusController.php:132,180,195` |
| P1-8 | Pesan alert publik tidak diredaksi secara default | `SettingsService.php:45` |
| P1-9 | `X-Forwarded-For` diambil dari token paling kiri (spoofable) | `core.php:202-235` |
| P1-10 | HMAC bisa di-replay dalam window 60 detik | `PushAuthService.php:111-118` |
| P1-11 | Lock worker di `/tmp` mode 0666, path prediktabel | `WorkerService.php:110-164` |
| P1-12 | SSE tanpa batas konkurensi dan tanpa revalidasi sesi | `LiveStreamController.php`, `EventsController.php` |
| P1-13 | `/api/push-disk` query DB sebelum autentikasi; body dibaca penuh sebelum dicek | `PushDiskController.php:41-47`, `PushAuthService.php:88-97` |
| P1-14 | Default credential `admin123` terdokumentasi; tidak ada paksaan ganti | `README.md:176-178`, `tests/authz_matrix.sh:9-11` |
| P1-15 | Tidak ada version control | tidak ada `.git/` |

---

## 3. Prerequisites

- [ ] **P-1: Siapkan DB test disposable.** Jalankan MySQL 8 lokal/container, buat database `monitors_test` dan user yang hanya boleh mengakses DB itu.
- [ ] **P-2: Siapkan `pdo_mysql`.** Cek `php -m | grep pdo_mysql`. Jika belum ada, install ekstensi yang cocok dengan PHP CLI (8.5) **atau** jalankan test DB di container `php:8.2-cli` dengan `docker-php-ext-install pdo_mysql`.
- [ ] **P-3: Buat config lokal development.** Salin `config/local.example.php` → `config/local.php`, isi DB test, `APP_KEY` acak development, lalu `chmod 600 config/local.php`. **Jangan** memakai kredensial dari `config/local.php.bak`.
- [ ] **P-4: Buat baseline test.** Jalankan `php tests/helpers_test.php`, `php tests/architecture_test.php`, `php tests/csp_nonce_test.php`; semuanya harus PASS sebelum perubahan apa pun.
- [ ] **P-5: Buat DB test dari `schema.sql` saat ini, sekali saja.** Jalankan `mysql ... monitors_test < database/schema.sql`. Untuk task yang menambah kolom/tabel, terapkan perubahan yang sama ke `monitors_test` secara manual (`ALTER TABLE`/`CREATE TABLE`) sebelum test. **Jangan** menjalankan seluruh `php migrate.php` di atas schema merged sampai masalah replay migrasi (P0-3) diperbaiki; file migrasi tetap dibuat untuk instalasi produksi.

---

## Task 0: Baseline repo, test harness, dan secret hygiene (P1-15)

**Files:**
- Modify: `.gitignore`
- Create: `tests/support/assert.php`, `tests/support/db.php`, `tests/run_all.sh`
- Test: `tests/worker_lock_test.php` belum ada; verifikasi manual di task ini

**Interfaces:**
- Consumes: tidak ada.
- Produces: `expect(bool $condition, string $message): void`; `test_db(): PDO`; `test_db_connection(): PDO`; perintah `bash tests/run_all.sh`.

- [ ] **Step 1: Perbaiki `.gitignore` agar tidak ada secret/backup yang bisa ter-commit**

Tambahkan baris berikut (dan hapus baris `docs/superpowers/` yang saat ini mengabaikan seluruh folder rencana):

```gitignore
# Secrets & production snapshots
config/local.php
config/local.php.bak
/backup/
/backup-*.tar.gz
/storage/backups/
/storage/locks/

# Plans must be versioned
!docs/superpowers/
!docs/superpowers/plans/
!docs/superpowers/plans/**
```

- [ ] **Step 2: Buat helper test**

`tests/support/assert.php`:

```php
<?php
declare(strict_types=1);

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL {$message}\n");
        exit(1);
    }
    echo "PASS {$message}\n";
}
```

`tests/support/db.php`:

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/bootstrap.php';

function test_db(): PDO
{
    try {
        $pdo = db();
        $pdo->query('SELECT 1');
        return $pdo;
    } catch (Throwable $e) {
        echo "SKIP database test: {$e->getMessage()}\n";
        exit(0);
    }
}

function test_db_connection(): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
```

- [ ] **Step 3: Buat runner test**

`tests/run_all.sh` harus:
- melakukan `for test in tests/*_test.php; do php "$test"; done`;
- menghitung PASS/FAIL/SKIP dari exit code dan output;
- exit 1 jika ada FAIL;
- tidak menyembunyikan SKIP.

- [ ] **Step 4: Inisialisasi git dan verifikasi tidak ada secret**

```bash
git init
git add -A
git status --porcelain
git ls-files | grep -E '(^config/local\.php$|local\.php\.bak|^backup/|backup-.*\.tar\.gz|^storage/)' || true
```

Expected: `git ls-files` tidak menampilkan satu pun secret/backup. Jika muncul, perbaiki `.gitignore` sebelum commit.

- [ ] **Step 5: Commit baseline**

```bash
git add .gitignore tests/support tests/run_all.sh docs/superpowers/plans/2026-11-28-p1-remediation.md
git commit -m "chore: baseline repo, test harness, and secret hygiene (P1-15)"
```

---

## Task 1: Pointer `latest_metric_id` monotonik dan `last_seen_at` benar (P1-1)

**Files:**
- Create: `app/Services/ServerStateService.php`
- Create: `database/migrations/20261128_add_latest_metric_recorded_at.sql`
- Modify: `database/schema.sql` (`servers`), `app/Controllers/Api/PushController.php:166-212`
- Test: `tests/latest_metric_pointer_test.php`

**Interfaces:**
- Consumes: `db()`, `db_exec_count()`.
- Produces:
  - kolom `servers.latest_metric_recorded_at DATETIME NULL`;
  - `ServerStateService::touchLatestMetric(int $serverId, int $metricId, string $recordedAt): bool` — `true` jika pointer diperbarui, `false` jika metrik lebih lama/lebih kecil.

- [ ] **Step 1: Tulis test yang gagal**

`tests/latest_metric_pointer_test.php`:

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

$pdo = test_db();
$name = 'p1-1-' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $name]);
$sid = (int) $pdo->lastInsertId();

try {
    expect(ServerStateService::touchLatestMetric($sid, 100, '2026-11-28 10:00:00') === true, 'pointer moved to first metric');
    expect(ServerStateService::touchLatestMetric($sid, 99, '2026-11-28 09:59:00') === false, 'older metric cannot move pointer back');

    $row = db_one('SELECT latest_metric_id, latest_metric_recorded_at, last_seen_at FROM servers WHERE id = :id', [':id' => $sid]);
    expect((int) $row['latest_metric_id'] === 100, 'latest_metric_id stays at newest id');
    expect($row['latest_metric_recorded_at'] === '2026-11-28 10:00:00', 'recorded_at matches newest metric');
    expect($row['last_seen_at'] === '2026-11-28 10:00:00', 'last_seen_at matches newest metric');
} finally {
    $pdo->prepare('DELETE FROM servers WHERE id = :id')->execute([':id' => $sid]);
}
```

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/latest_metric_pointer_test.php`
Expected: FAIL karena class `ServerStateService` belum ada.

- [ ] **Step 3: Tambah kolom dan backfill**

Migrasi `20261128_add_latest_metric_recorded_at.sql`:

```sql
ALTER TABLE servers
    ADD COLUMN latest_metric_recorded_at DATETIME NULL AFTER latest_metric_id;

UPDATE servers s
JOIN metrics m ON m.id = s.latest_metric_id
SET s.latest_metric_recorded_at = m.recorded_at
WHERE s.latest_metric_id IS NOT NULL
  AND s.latest_metric_recorded_at IS NULL;
```

Tambahkan kolom yang sama ke `database/schema.sql` pada definisi `servers` (setelah `latest_metric_id`).

- [ ] **Step 4: Implementasikan `ServerStateService::touchLatestMetric`**

SQL yang harus dihasilkan:

```sql
UPDATE servers
SET latest_metric_id = :mid,
    latest_metric_recorded_at = :recorded_at,
    last_seen_at = GREATEST(COALESCE(last_seen_at, :recorded_at2), :recorded_at3)
WHERE id = :sid
  AND (latest_metric_id IS NULL OR latest_metric_id < :mid2)
```

Gunakan `db_exec_count()` dan kembalikan `> 0`. Semua parameter named; `:recorded_at2`/`:recorded_at3` boleh diikat ke nilai yang sama.

- [ ] **Step 5: Ubah `PushController` agar memakai satu `$recordedAt` untuk insert dan pointer**

- Sebelum transaksi: `$recordedAt = date('Y-m-d H:i:s');`
- INSERT metrics: ganti `, NOW())` menjadi `, :recorded_at)` dan tambahkan parameter.
- Ganti blok update pointer dengan `ServerStateService::touchLatestMetric($serverId, $metricId, $recordedAt)`.
- **Hapus** `try/catch` yang menelan error update. Jika update melempar exception, transaksi di-rollback dan response 500 — metrik tidak boleh tersimpan tanpa pointer yang konsisten.
- Return `recorded_at` memakai `$recordedAt`.

- [ ] **Step 6: Jalankan test dan test lama**

Run: `php tests/latest_metric_pointer_test.php && php tests/architecture_test.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Services/ServerStateService.php app/Controllers/Api/PushController.php \
  database/migrations/20261128_add_latest_metric_recorded_at.sql database/schema.sql \
  tests/latest_metric_pointer_test.php
git commit -m "fix(p1-1): make latest metric pointer monotonic and keep timestamps consistent"
```

---

## Task 2: Join metrik terbaru bisa partition pruning (P1-6)

**Files:**
- Modify: `app/Repositories/Database.php:117-145`
- Test: `tests/latest_metric_join_test.php`

**Interfaces:**
- Consumes: `servers.latest_metric_recorded_at` dari Task 1.
- Produces: `Database::latestMetricJoinSql(string $serverAlias = 's', string $metricAlias = 'm'): string` tetap signature lama, tetapi menghasilkan `AND m.recorded_at = s.latest_metric_recorded_at` bila kedua kolom ada.

- [ ] **Step 1: Tulis test yang gagal**

Test harus:
1. membuat server + dua metrik di partisi berbeda: satu `recorded_at = '2026-07-01 00:00:00'` (masuk `pmin`), satu `NOW()` (masuk `pmax`);
2. set `servers.latest_metric_id`/`latest_metric_recorded_at` ke metrik terbaru;
3. memastikan lookup server berupa const access (pakai literal integer yang sudah divalidasi di `WHERE s.id = {$sid}`, bukan placeholder yang bisa membuat `s` unresolved);
4. menjalankan `EXPLAIN SELECT s.id, s.name, m.cpu_load FROM servers s {old join} WHERE s.id = {$sid}`, cari baris dengan `table` = `m` (case-insensitive), expect `type=ref` dan `int key_len === 8`;
5. menjalankan `EXPLAIN` untuk join baru (`... AND m.recorded_at = s.latest_metric_recorded_at`), cari baris `m`, expect `type=const`, `key=PRIMARY`, `int key_len === 13`;
6. menambahkan komentar bahwa EXPLAIN tetap menyebut `pmin`/`pmax` — pruning tidak bisa memakai nilai dari tabel lain saat optimasi; gain-nya adalah const PK lookup + pemilihan partisi saat eksekusi. **Kolom `partitions` tidak di-assert.**

Gunakan `test_db()` dan bersihkan data di `finally` (metrik dulu, lalu server).

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/latest_metric_join_test.php`
Expected: FAIL karena join masih hanya `m.id = s.latest_metric_id`, sehingga baris `m` masih `type=ref`/`key_len=8` dan `latest_metric_join_sql()` belum memuat `recorded_at`.

- [ ] **Step 3: Ubah `latestMetricJoinSql`**

- Deteksi kedua kolom (`latest_metric_id`, `latest_metric_recorded_at`) dalam satu query `information_schema`.
- Jika keduanya ada: `LEFT JOIN metrics {$m} ON {$m}.id = {$s}.latest_metric_id AND {$m}.recorded_at = {$s}.latest_metric_recorded_at`.
- Jika hanya `latest_metric_id`: perilaku lama.
- Cache hasil di static property terpisah; jangan query `information_schema` tiap request.

- [ ] **Step 4: Jalankan test dan test status**

Run: `php tests/latest_metric_join_test.php && php tests/status_threshold_test.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Repositories/Database.php tests/latest_metric_join_test.php
git commit -m "fix(p1-6): include recorded_at in latest metric join for partition pruning"
```

---

## Task 3: Retry alert delivery dengan attempt dan backoff (P1-2)

**Files:**
- Create: `database/migrations/20261128_alert_delivery_failed_at.sql`
- Modify: `database/schema.sql` (`alert_delivery_queue`), `app/Console/Workers/AlertDeliveryWorker.php`
- Test: `tests/alert_delivery_retry_test.php`

**Interfaces:**
- Consumes: tabel `alert_delivery_queue`.
- Produces:
  - kolom `failed_at DATETIME NULL`;
  - `AlertDeliveryWorker::claim(int $queueId): bool`;
  - `AlertDeliveryWorker::markDelivered(int $queueId): void`;
  - `AlertDeliveryWorker::markFailed(int $queueId, string $error): void`;
  - `AlertDeliveryWorker::nextDelaySeconds(int $attempts): int` → 60, 300, 900, 3600.

- [ ] **Step 1: Tulis test yang gagal**

Test:
1. insert satu baris queue dengan `attempts=0` milik alert uji;
2. panggil `claim($id)` lalu `markFailed($id, 'smtp down')`, ulangi lima kali; setiap kali set `available_at = NOW() - INTERVAL 1 MINUTE` agar bisa diklaim lagi;
3. expect `attempts` menjadi 5 dan `failed_at` terisi setelah `markFailed` kelima;
4. expect `claim($id)` keenam mengembalikan `false`;
5. expect `markDelivered($id)` pada baris `failed_at` terisi tidak mengubah status;
6. expect `nextDelaySeconds(1..4)` = 60, 300, 900, 3600.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/alert_delivery_retry_test.php`
Expected: FAIL karena `failed_at` dan `claim()` belum ada.

- [ ] **Step 3: Tambah kolom + index**

Migrasi:

```sql
ALTER TABLE alert_delivery_queue
    ADD COLUMN failed_at DATETIME NULL AFTER delivered_at,
    ADD INDEX idx_alert_queue_terminal (failed_at, delivered_at, available_at);
```

Tambahkan definisi yang sama ke `database/schema.sql`.

- [ ] **Step 4: Ubah claim dan hasil worker**

- Query kandidat: `WHERE delivered_at IS NULL AND failed_at IS NULL AND available_at <= NOW() AND attempts < 5`.
- `claim()`: `UPDATE ... SET attempts = attempts + 1, available_at = NOW() + INTERVAL 10 MINUTE, last_error = 'claimed' WHERE id = :id AND delivered_at IS NULL AND failed_at IS NULL AND attempts < 5`; return `db_exec_count() > 0`.
- `markDelivered()`: `UPDATE ... SET delivered_at = NOW() WHERE id = :id AND failed_at IS NULL`.
- `markFailed()`: baca `attempts`; jika `attempts >= 5` → `failed_at = NOW(), last_error = :error`; selain itu `available_at = NOW() + INTERVAL {nextDelaySeconds(attempts)} SECOND`.
- **Jangan** menambah `attempts` di `markDelivered()`/`markFailed()`; satu-satunya kenaikan terjadi di `claim()`.

- [ ] **Step 5: Jalankan test**

Run: `php tests/alert_delivery_retry_test.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Console/Workers/AlertDeliveryWorker.php database/migrations/20261128_alert_delivery_failed_at.sql \
  database/schema.sql tests/alert_delivery_retry_test.php
git commit -m "fix(p1-2): bound alert delivery retries with attempts and backoff"
```

---

## Task 4: Pembuatan alert dan state ping atomik (P1-3)

**Files:**
- Modify: `app/Services/AlertService.php:100-155`, `app/Services/PingService.php:256-308`
- Test: `tests/alert_cooldown_lock_test.php`

**Interfaces:**
- Consumes: `db()`, `db_exec()`, `db_exec_count()`.
- Produces:
  - `AlertService::create(...): ?int` — mengembalikan `alert_logs.id` atau `null` jika cooldown/lock gagal;
  - `AlertService::alertLockName(int $serverId, string $alertType): string` — `alert:` diikuti 40 karakter pertama `hash('sha256', $serverId . ':' . $alertType)`, agar tetap di bawah batas 64 karakter `GET_LOCK`.

- [ ] **Step 1: Tulis test yang gagal**

Test dengan **dua koneksi PDO** (`test_db_connection()`):
1. Buat server uji (karena `alert_logs.server_id` punya FK) dan dapatkan `$sid`.
2. Koneksi A: `SELECT GET_LOCK(AlertService::alertLockName($sid, 'test_type'), 2)` → 1.
3. Koneksi B: panggil `AlertService::create($sid, 'test_type', 'warning', 't', 'm')` → harus `null` (tidak membuat alert).
4. Release lock A.
5. Panggil create lagi → mengembalikan int; panggil kedua kali dalam cooldown → `null`.
6. Bersihkan alert dan server uji di `finally`.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/alert_cooldown_lock_test.php`
Expected: FAIL karena create mengembalikan `void` dan tidak memakai lock.

- [ ] **Step 3: Implementasikan lock di `AlertService::create`**

- Ubah return type menjadi `?int`.
- Sebelum cek cooldown: `SELECT GET_LOCK(:name, 2)`; jika hasil bukan `1`, tulis warning berisi server/type ke log worker dan return `null` (worker lain sedang membuat alert yang sama, jadi ini bukan kehilangan alert).
- Jalankan `inCooldown()` **di dalam lock**.
- Insert alert + queue seperti sekarang; simpan `lastInsertId()`.
- Di `finally`: `SELECT RELEASE_LOCK(:name)`.
- Semua caller yang mengabaikan return tetap kompatibel.

- [ ] **Step 4: Buat update state ping atomik**

Di jalur yang membaca state lalu menulis `ping_monitor_states`:
- `beginTransaction()`;
- `SELECT ... FROM ping_monitor_states WHERE monitor_id = :id FOR UPDATE` (buat baris jika belum ada, dengan `INSERT ... ON DUPLICATE KEY UPDATE monitor_id = monitor_id`);
- hitung status baru, update;
- `commit()`, rollback di `catch`.

- [ ] **Step 5: Jalankan test**

Run: `php tests/alert_cooldown_lock_test.php && php tests/ping_check_test.php`
Expected: PASS (test ping memerlukan DB).

- [ ] **Step 6: Commit**

```bash
git add app/Services/AlertService.php app/Services/PingService.php tests/alert_cooldown_lock_test.php
git commit -m "fix(p1-3): serialize alert creation and ping state updates"
```

---

## Task 5: Idempotensi push dengan `X-Sample-Id` (P1-4)

**Files:**
- Create: `app/Services/IngestService.php`, `database/migrations/20261128_ingest_dedup.sql`
- Modify: `database/schema.sql`, `app/Controllers/Api/PushController.php`, `app/Services/RetentionService.php`, `agents/monitoring-agent.sh`, `agents/monitoring-agent-cpanel-mail.sh`, `agents/agent-disk-health.sh`
- Test: `tests/push_idempotency_test.php`

**Interfaces:**
- Consumes: `$_SERVER['HTTP_X_SAMPLE_ID']`, `ServerStateService` (Task 1).
- Produces:
  - tabel `ingest_dedup(server_id INT NOT NULL, sample_id CHAR(64) NOT NULL, received_at DATETIME NOT NULL, PRIMARY KEY(server_id, sample_id), INDEX idx_ingest_dedup_received(received_at))`;
  - `App\Services\IngestService::recordSample(int $serverId, array $metricValues, ?string $sampleId): array` — mengembalikan `['metric_id' => int, 'duplicate' => bool, 'recorded_at' => string]` (`recorded_at` = nilai yang benar-benar ditulis INSERT; untuk duplikat `metric_id = 0` dan `recorded_at` = timestamp respons tanpa tulis DB); melempar `InvalidArgumentException` untuk `sample_id` tidak valid.

- [ ] **Step 1: Tulis test yang gagal**

Test memanggil `IngestService::recordSample()` (lihat Step 3) dua kali dengan `sample_id` sama:
- expect metrik bertambah 1 dan hasil kedua `duplicate === true`;
- `sample_id` berbeda → bertambah 2;
- `sample_id` tidak valid (`../../x`) → `InvalidArgumentException`;
- `sample_id = null` → dua-duanya masuk (backward compatible).

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/push_idempotency_test.php`
Expected: FAIL karena tabel dan header belum ada.

- [ ] **Step 3: Tambah tabel + validasi**

Migrasi dan `schema.sql`:

```sql
CREATE TABLE IF NOT EXISTS ingest_dedup (
    server_id INT NOT NULL,
    sample_id CHAR(64) NOT NULL,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (server_id, sample_id),
    INDEX idx_ingest_dedup_received (received_at)
) ENGINE=InnoDB;
```

Buat `app/Services/IngestService.php` dan pindahkan INSERT metrik + update pointer dari `PushController` ke `recordSample()`:
- validasi `sample_id` dengan `/^[A-Za-z0-9._:-]{8,64}$/`; jika tidak valid → `InvalidArgumentException`;
- jika `sample_id !== null`: `INSERT IGNORE INTO ingest_dedup ...`; jika `db_exec_count() === 0` → return `['metric_id' => 0, 'duplicate' => true, 'recorded_at' => <timestamp respons>]` tanpa insert metrik;
- INSERT metrics dengan `recorded_at` dari parameter/`date()`, lalu `ServerStateService::touchLatestMetric()`;
- pertahankan logika kolom opsional (`ingest_lag_ms`, `panel_profile`, network/mail) dan sanitasi nilai yang sekarang ada di `PushController`; service tidak boleh menerima nilai mentah tanpa clamp;
- commit/rollback dalam service; `PushController` hanya memanggil service dan memetakan `InvalidArgumentException` → 400, `duplicate` → 200 `{status:'ok', duplicate:true}`.
- Baca header di controller: `$_SERVER['HTTP_X_SAMPLE_ID'] ?? null`.

- [ ] **Step 4: Update agent**

Di ketiga script, buat ID **di dalam fungsi per-siklus** (`run_once()` / `main()`), bukan di level file — `daemon_loop` memanggil fungsi itu di subshell tiap siklus, jadi ID level file akan dipakai ulang selamanya dan semua push berikutnya ditolak sebagai duplikat. Override replay memakai nama berbeda (`MONITORS_SAMPLE_ID`), karena `local SAMPLE_ID` akan menutupi variabel global bernama sama:

```bash
new_sample_id() {
  if [[ -n "${MONITORS_SAMPLE_ID:-}" ]]; then
    printf '%s' "${MONITORS_SAMPLE_ID}"
    return 0
  fi
  printf '%s-%s-%s' "$(date -u +%Y%m%dT%H%M%SZ)" "$$" "${RANDOM}"
}

# di dalam run_once() / main():
local SAMPLE_ID
SAMPLE_ID="$(new_sample_id)"
```

Tambahkan header ke setiap panggilan curl: `-H "X-Sample-Id: $SAMPLE_ID"`. Pastikan retry manual dalam run yang sama memakai ID yang sama. Dijaga oleh `tests/agent_sample_id_test.sh`.

- [ ] **Step 5: Bersihkan data dedup lama**

Di `RetentionService::cleanup()`, tambahkan (batched 5000):

```sql
DELETE FROM ingest_dedup WHERE received_at < NOW() - INTERVAL 2 DAY LIMIT 5000
```

- [ ] **Step 6: Jalankan test**

Run: `php tests/push_idempotency_test.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Services/IngestService.php app/Controllers/Api/PushController.php app/Services/RetentionService.php \
  database/migrations/20261128_ingest_dedup.sql database/schema.sql \
  agents/monitoring-agent.sh agents/monitoring-agent-cpanel-mail.sh agents/agent-disk-health.sh \
  tests/push_idempotency_test.php
git commit -m "fix(p1-4): deduplicate push samples with X-Sample-Id"
```

---

## Task 6: Reklamasi partisi `pmin` yang aman (P1-5)

**Files:**
- Create: `database/migrations/20261128_rollup_state.sql`
- Modify: `database/schema.sql`, `app/Services/RetentionService.php:90-150, 290-310`, `app/Console/Workers/RollupWorker.php`
- Test: `tests/pmin_reclaim_test.php`

**Interfaces:**
- Consumes: `metrics_is_partitioned()`, `db_exec()`, `latest_metric_recorded_at`, `rollup_state`.
- Produces:
  - tabel `rollup_state(bucket_seconds INT PRIMARY KEY, last_recorded_at DATETIME NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)`;
  - `RollupWorker::recordWatermark(int $bucketSeconds, string $cutoff): void`;
  - `RetentionService::reclaimPminPartition(string $cutoff): bool` — `true` hanya jika watermark rollup aman dan satu partisi lama berhasil dipisah/di-drop.

- [ ] **Step 1: Lakukan spike SQL di DB disposable (wajib sebelum coding)**

Di `monitors_test`, buat tabel uji dengan layout partisi yang sama, lalu verifikasi **dua kasus**:

```sql
-- Kasus A: seluruh isi pmin lebih tua dari cutoff (cutoff > batas atas pmin)
ALTER TABLE metrics_test TRUNCATE PARTITION pmin;

-- Kasus B: cutoff masih di dalam rentang pmin (cutoff < batas atas pmin)
ALTER TABLE metrics_test
  REORGANIZE PARTITION pmin INTO (
    PARTITION pmin_old VALUES LESS THAN ('2026-07-15 00:00:00'),
    PARTITION pmin VALUES LESS THAN ('2026-08-01 00:00:00')
  );
ALTER TABLE metrics_test DROP PARTITION pmin_old;
```

Catat di commit message/PR: kedua perintah berhasil, data di bawah cutoff terhapus, data di atas cutoff tetap ada, dan `pmin` tetap ada sebagai penampung. Jika MySQL menolak, hentikan task dan desain ulang sebelum lanjut. (Hasil: berhasil di MariaDB 12.3; batas `pmin` menjadi `'2026-08-01 00:00:00'`. Catatan: cutoff bertimestamp tidak bisa dipisah dari batas yang hanya tanggal — `partition pmin overlaps the previous one` — sehingga implementasi membuka ulang batas tanggal sebagai `00:00:00` lebih dulu.)

- [ ] **Step 2: Tulis test yang gagal**

Test:
1. pada DB uji, pastikan `metrics` terpartisi;
2. insert metrik dengan `recorded_at` lama (di `pmin`) dan terbaru;
3. **Review Focus:** pastikan `rollup_state` kosong → `reclaimPminPartition($cutoff)` harus `false`;
4. isi `rollup_state` dengan `last_recorded_at` lebih lama dari cutoff → tetap `false`;
5. set `servers.latest_metric_recorded_at` ke metrik lama → `reclaimPminPartition()` harus `false` dan metrik lama masih ada;
6. reset pointer ke metrik baru, isi watermark `>= cutoff` → panggil `reclaimPminPartition($cutoff)`, expect metrik lama hilang dan metrik baru tetap ada.

Test membuat tabel disposable dengan **bentuk produksi**: batas `pmin` hanya tanggal (`VALUES LESS THAN ('2026-08-01')`, sama seperti literal di `schema.sql`), lalu menguji **kedua cabang** pada fixture itu — cutoff di dalam pmin (`2026-07-15`) → REORGANIZE/reopen + DROP, dan cutoff ≥ `2026-08-01` → TRUNCATE. DDL tidak dijalankan pada `metrics` bersama karena satu reclaim permanen membuat layout fixture tidak bisa dipakai lagi oleh test berikutnya.

API produksi tetap sempit: `reclaimPminPartition(string $cutoff): bool` (pinned ke `metrics`) memanggil `private static reclaimPminForTable(string $table, string $cutoff): bool`. Test mencapai body tersebut lewat `ReflectionMethod`; tidak ada nama tabel test di `app/`. `metrics_is_partitioned()` tidak berubah (tanpa argumen, hanya `metrics`) dan memakai `private static table_is_partitioned(string $table): bool`.

- [ ] **Step 3: Jalankan test untuk memastikan gagal**

Run: `php tests/pmin_reclaim_test.php`
Expected: FAIL karena method belum ada.

- [ ] **Step 4: Tambah watermark rollup**

Migrasi dan `schema.sql`:

```sql
CREATE TABLE IF NOT EXISTS rollup_state (
    bucket_seconds INT NOT NULL PRIMARY KEY,
    last_recorded_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
```

Di `RollupWorker`, setelah agregasi satu bucket sukses (`aggregateLevel()` return): `INSERT INTO rollup_state (bucket_seconds, last_recorded_at) VALUES (:b, :c) ON DUPLICATE KEY UPDATE last_recorded_at = GREATEST(last_recorded_at, VALUES(last_recorded_at))`, dipanggil lewat `RollupWorker::recordWatermark(int $bucketSeconds, string $cutoff): void` (public static) untuk setiap level.

- [ ] **Step 5: Implementasikan `reclaimPminPartition`**

- Ambil `PARTITION_DESCRIPTION` (`batas_atas`) untuk `pmin` dari `information_schema.PARTITIONS`.
- **Watermark gate = bucket 300 saja.** Baca `SELECT last_recorded_at FROM rollup_state WHERE bucket_seconds = 300`; jika `NULL` atau `< cutoff` → return `false` (data mentah di bawah cutoff belum tentu aman di-rollup). Jangan `SELECT MIN(last_recorded_at) FROM rollup_state`: baris 3600/86400 punya cutoff yang memang lebih tua, dan akan memblokir reclaim selamanya. Watermark dicatat setelah level 300 (mentah → history 5m) sukses; baris 3600/86400 dicatat hanya untuk observability.
- Tanpa `pmin` → return `false`.
- **Pengecekan pointer tampilan pakai MIN, bukan MAX.** `SELECT MIN(latest_metric_recorded_at) FROM servers WHERE latest_metric_recorded_at IS NOT NULL`; jika hasilnya bukan `NULL` dan `< cutoff` → return `false`. Satu server yang masih menampilkan metrik lebih tua dari cutoff harus mempertahankan datanya. Timestamp ini otoritatif karena `ServerStateService::touchLatestMetric()` (Task 1) menulis `latest_metric_recorded_at` dalam UPDATE yang sama dengan `latest_metric_id`; join `servers` → `metrics` by id tidak dipakai karena tidak bisa partition pruning.
- Validasi input: `DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $cutoff)` dan bandingkan hasil `format()` dengan input (jangan `substr` input yang malformed).
- Jika tidak ada baris di bawah cutoff di dalam `pmin` → return `false` tanpa DDL (idempoten).
- Jika `batas_atas <= cutoff`: seluruh isi `pmin` sudah tua → `ALTER TABLE metrics TRUNCATE PARTITION pmin` (pertahankan partisi sebagai penampung).
- Jika `cutoff < batas_atas`: `REORGANIZE PARTITION pmin INTO (pmin_reclaim < cutoff_date, pmin < batas_atas)` lalu `DROP PARTITION pmin_reclaim`. Batas yang hanya berupa tanggal (`'2026-08-01'` pada instalasi baru) dibuka ulang sebagai `'2026-08-01 00:00:00'` — RANGE COLUMNS membandingkan DATETIME dengan DATE secara nilai, jadi himpunan baris tidak berubah; tanpa ini, cutoff bertimestamp tidak akan pernah bisa dipisah (`partition pmin overlaps the previous one`).
- Return `true` hanya jika DDL reclaim benar-benar dijalankan.
- Jangan jalankan jika `metrics` bukan partitioned; `batas_atas` harus divalidasi (`^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$`) lalu di-escape sebagai literal tanggal, bukan input mentah.

- [ ] **Step 6: Panggil dari `cleanup()` sebelum drop partisi harian**

Urutan: rollup (worker terpisah) → `reclaimPminPartition($cutoff)` → `retention_drop_metrics_partitions($cutoff)`. Jika reclaim gagal, drop harian tetap boleh jalan (partisi harian tidak berisi pmin). Tambahkan `metrics_pmin_reclaimed` (bool) ke array hasil `run_core_retention_cleanup()`.

- [ ] **Step 7: Jalankan test**

Run: `php tests/pmin_reclaim_test.php && php tests/retention_purge_test.php`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add app/Services/RetentionService.php app/Console/Workers/RollupWorker.php \
  database/migrations/20261128_rollup_state.sql database/schema.sql \
  tests/pmin_reclaim_test.php
git commit -m "fix(p1-5): reclaim old pmin partition only after rollup watermark"
```

---

## Task 7: Filter data publik `/api/status` (P1-7)

**Files:**
- Modify: `app/Controllers/Api/StatusController.php:120-200`
- Test: `tests/status_public_visibility_test.php`, `tests/api_smoke.sh`

**Interfaces:**
- Consumes: `is_logged_in()`, `current_user()`.
- Produces: `StatusController::filterPublicRow(array $row, bool $authenticated): array` — menghapus `host` bila `false`.

- [ ] **Step 1: Tulis test yang gagal**

Test unit:
- `filterPublicRow(['id'=>1,'host'=>'10.0.0.1','name'=>'x'], false)` tidak memiliki key `host`;
- dengan `true`, `host` tetap ada.

Test integrasi (di `api_smoke.sh`):
- anonim `GET /api/status?id=<inactive_id>` → 404;
- anonim `GET /api/status?include_inactive=1` tidak memuat server nonaktif;
- login admin → `host` ada dan `include_inactive=1` bekerja.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/status_public_visibility_test.php`
Expected: FAIL karena method belum ada.

- [ ] **Step 3: Implementasikan filter dan filter SQL**

- `$authenticated = is_logged_in();`
- Untuk anonim: paksa `active = 1`; abaikan `include_inactive`; `?id=` nonaktif → 404.
- Sebelum response, jalankan `filterPublicRow($row, $authenticated)` untuk single dan list.
- Jangan menghapus field lain (`name`, `location`, `provider` tetap seperti desain status publik).

- [ ] **Step 4: Jalankan test**

Run: `php tests/status_public_visibility_test.php`
Expected: PASS. Jika server lokal tersedia, jalankan `BASE_URL=... bash tests/api_smoke.sh`.

- [ ] **Step 5: Commit**

```bash
git add app/Controllers/Api/StatusController.php tests/status_public_visibility_test.php tests/api_smoke.sh
git commit -m "fix(p1-7): hide host and inactive servers from anonymous status API"
```

---

## Task 8: Redaksi pesan alert publik secara default (P1-8)

**Files:**
- Create: `database/migrations/20261128_redact_public_alerts_default.sql`
- Modify: `app/Services/SettingsService.php:45`, `public/install.php` (`defaultAppSettings`), `README.md`
- Test: `tests/public_alerts_redaction_test.php`

**Interfaces:**
- Consumes: `setting_get('public_alerts_redact_message')`.
- Produces: default `'1'` untuk instalasi baru; migrasi mengubah nilai `'0'` yang ada menjadi `'1'`.

- [ ] **Step 1: Tulis test yang gagal**

Test:
- hapus baris setting dari DB uji, lalu `SettingsService::all()['public_alerts_redact_message'] === '1'`;
- panggil `PublicAlertsController` (atau fungsi redaksi) untuk alert uji; message yang dikembalikan adalah teks redaksi, bukan message asli.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/public_alerts_redaction_test.php`
Expected: FAIL karena default masih `'0'`.

- [ ] **Step 3: Ubah default dan migrasi**

- `SettingsService` default → `'1'`.
- Installer `defaultAppSettings()` → `'1'`.
- Migrasi:

```sql
UPDATE app_settings
SET setting_value = '1'
WHERE setting_key = 'public_alerts_redact_message'
  AND setting_value = '0';
```

- README: catat bahwa alert publik kini diredaksi secara default dan cara mengubahnya.

- [ ] **Step 4: Jalankan test**

Run: `php tests/public_alerts_redaction_test.php && php tests/settings_storage_test.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/SettingsService.php public/install.php README.md \
  database/migrations/20261128_redact_public_alerts_default.sql \
  tests/public_alerts_redaction_test.php
git commit -m "fix(p1-8): redact public alert messages by default"
```

---

## Task 9: Ambil IP klien dari hop proxy yang benar (P1-9)

**Files:**
- Modify: `app/Services/Security/ProxyTrustService.php`, `app/Support/Globals/core.php:202-235`
- Test: `tests/proxy_trust_test.php`

**Interfaces:**
- Consumes: `REMOTE_ADDR`, `HTTP_X_FORWARDED_FOR`, `HTTP_CF_CONNECTING_IP`, `TRUSTED_PROXIES`.
- Produces: `ProxyTrustService::clientIp(string $remoteAddr, array $forwardedFor, ?string $cfConnectingIp): string`.

- [ ] **Step 1: Tambah test yang gagal**

Tambahkan ke `tests/proxy_trust_test.php`:
- remote tidak trusted + XFF palsu → hasil `REMOTE_ADDR`;
- remote trusted + XFF `1.2.3.4, 203.0.113.9` → `203.0.113.9` (token paling kanan yang tidak trusted);
- remote trusted + XFF semua trusted → token paling kiri;
- `CF-Connecting-IP` valid + remote trusted → nilai CF;
- `CF-Connecting-IP` dari remote tidak trusted → diabaikan;
- IPv6 (`2001:db8::1`) diproses benar;
- `isHttps` memakai token XFP paling kanan.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/proxy_trust_test.php`
Expected: FAIL pada kasus XFF kanan.

- [ ] **Step 3: Implementasikan `clientIp`**

- Jika `isTrustedProxy($remoteAddr)` false → return `$remoteAddr`.
- Jika `cfConnectingIp` valid dan remote trusted → return CF.
- Iterasi `forwardedFor` dari kanan ke kiri: lewati IP trusted; kembalikan IP valid pertama yang tidak trusted.
- Jika semua trusted, kembalikan elemen paling kiri yang valid; fallback remote.
- Validasi dengan `filter_var(..., FILTER_VALIDATE_IP)`.

- [ ] **Step 4: Delegasikan `get_client_ip()`**

`get_client_ip()` memanggil `ProxyTrustService::clientIp()`; hapus parsing XFF lokal. Pastikan `TRUST_PROXY_HEADERS` benar-benar dibaca: jika `'0'`, langsung return `REMOTE_ADDR`.

- [ ] **Step 5: Perbaiki `isHttps`**

Gunakan token XFP paling kanan (hop terdekat) yang merupakan `http`/`https`; jangan menerima `https` dari token kiri yang bisa dikirim klien.

- [ ] **Step 6: Jalankan test**

Run: `php tests/proxy_trust_test.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Services/Security/ProxyTrustService.php app/Support/Globals/core.php tests/proxy_trust_test.php
git commit -m "fix(p1-9): resolve client IP from nearest untrusted proxy hop"
```

---

## Task 10: Cegah replay HMAC (P1-10)

**Files:**
- Create: `database/migrations/20261128_push_replay.sql`
- Modify: `database/schema.sql`, `app/Services/PushAuthService.php:100-125`, `app/Services/RetentionService.php`
- Test: `tests/push_replay_test.php`

**Interfaces:**
- Consumes: `X-Server-Signature`, `server_id` hasil autentikasi.
- Produces: `PushAuthService::registerReplay(int $serverId, string $signature): bool` — `false` jika signature sudah pernah dipakai.

- [ ] **Step 1: Tulis test yang gagal**

- `registerReplay(1, 'abc...')` pertama → `true`;
- panggilan kedua dengan signature sama → `false`;
- signature berbeda → `true`;
- cleanup menghapus baris kedaluwarsa.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/push_replay_test.php`
Expected: FAIL karena method dan tabel belum ada.

- [ ] **Step 3: Tambah tabel**

```sql
CREATE TABLE IF NOT EXISTS push_replay (
    server_id INT NOT NULL,
    signature_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (server_id, signature_hash),
    INDEX idx_push_replay_expires (expires_at)
) ENGINE=InnoDB;
```

- [ ] **Step 4: Daftarkan signature setelah HMAC valid**

- `hash('sha256', $signature)`.
- `INSERT INTO push_replay ... expires_at = NOW() + INTERVAL 120 SECOND`.
- Tangkap duplicate key (`23000`) → return `false`; error lain → log dan return `false` (fail closed).
- Di `authenticate()`, jika `false` → `json_response(['error' => 'Replayed request'], 409)`.
- Hanya aktif jika request memakai signature.

- [ ] **Step 5: Cleanup**

`RetentionService::cleanup()`: `DELETE FROM push_replay WHERE expires_at < NOW() - INTERVAL 1 HOUR LIMIT 5000`.

- [ ] **Step 6: Jalankan test**

Run: `php tests/push_replay_test.php && php tests/push_hmac_test.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Services/PushAuthService.php app/Services/RetentionService.php \
  database/migrations/20261128_push_replay.sql database/schema.sql tests/push_replay_test.php
git commit -m "fix(p1-10): reject replayed HMAC push requests"
```

---

## Task 11: Lock worker di direktori aman (P1-11)

**Files:**
- Modify: `app/Services/WorkerService.php:100-170`
- Test: `tests/worker_lock_test.php`

**Interfaces:**
- Consumes: `MONITORS_BASE_DIR`, `storage/`.
- Produces: `WorkerService::lockDirectory(): string` — default `MONITORS_BASE_DIR/storage/locks`, override `MONITORS_LOCK_DIR`.

- [ ] **Step 1: Tulis test yang gagal**

- `lockDirectory()` mengembalikan path di bawah `storage/`, bukan `sys_get_temp_dir()`;
- direktori dibuat mode `0750`;
- file lock mode `0640`;
- jika path lock adalah symlink, `worker_acquire_lock()` mengembalikan `false` dan tidak menulis target;
- dua proses tidak bisa memegang lock yang sama.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/worker_lock_test.php`
Expected: FAIL karena lokasi lock masih `/tmp`.

- [ ] **Step 3: Implementasikan direktori lock**

- `lockDirectory()`: gunakan `MONITORS_LOCK_DIR` bila diset, selain itu `MONITORS_BASE_DIR . '/storage/locks'`.
- Buat dengan `mkdir(0750, true)`; `chmod 0750`.
- Tolak `is_link($path)` dan file non-regular (`is_file` + `lstat` mode).
- `fopen('c')`; `chmod 0640`; `flock(LOCK_EX | LOCK_NB)`.
- Tetap jangan `unlink` saat release (hindari bug inode/flock).
- Hapus atau tandai deprecated parameter `staleSeconds` yang tidak dipakai; jangan biarkan parameter menyesatkan.

- [ ] **Step 4: Jalankan test**

Run: `php tests/worker_lock_test.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/WorkerService.php tests/worker_lock_test.php
git commit -m "fix(p1-11): move worker locks to private storage directory"
```

---

## Task 12: Batasi konkurensi SSE dan revalidasi sesi (P1-12)

**Files:**
- Create: `app/Services/Security/SseLimiter.php`
- Modify: `app/Controllers/Api/LiveStreamController.php`, `app/Controllers/Api/EventsController.php`, `app/Services/AuthService.php`
- Test: `tests/sse_limiter_test.php`

**Interfaces:**
- Consumes: `storage/rate-limit/`, `$_SESSION`.
- Produces:
  - `SseLimiter::acquire(int $userId, int $maxPerUser = 2, int $maxGlobal = 20): ?callable` — closure release atau `null`;
  - `AuthService::sessionIsValid(): bool` — cek idle/absolute/UA tanpa redirect.

- [ ] **Step 1: Tulis test yang gagal**

- acquire 1 dan 2 untuk user yang sama → closure;
- acquire ke-3 → `null`;
- setelah release, acquire berhasil lagi;
- `sessionIsValid()` false jika `last_activity_at` lebih tua dari idle timeout, atau `login_at` lebih tua dari absolute timeout, atau User-Agent berubah.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/sse_limiter_test.php`
Expected: FAIL karena class/method belum ada.

- [ ] **Step 3: Implementasikan `SseLimiter`**

- Direktori `storage/rate-limit/sse/` (buat 0750).
- Slot per user: file `user-<userId>-<slot>.lock`, `flock(LOCK_EX|LOCK_NB)`.
- Slot global: `global-<slot>.lock`, maksimum 20.
- Coba slot 1..max; jika keduanya didapat, return closure yang melepas keduanya.
- Jika tidak dapat, lepas yang sempat didapat dan return `null`.
- Jangan `unlink` file lock (alasan sama seperti worker lock); file kecil dan dipakai ulang.

- [ ] **Step 4: Pasang di controller SSE**

- Sebelum header SSE: `$release = SseLimiter::acquire((int) current_user()['id']);` jika `null` → HTTP 429 + `Retry-After: 30`, lalu exit.
- Bungkus loop dengan `try/finally { $release(); }`.
- Di setiap iterasi/cycle: `if (!AuthService::sessionIsValid()) { echo "event: expired\ndata: {}\n\n"; break; }`.
- Pastikan `session_write_close()` tetap dipanggil sebelum stream.

- [ ] **Step 5: Jalankan test**

Run: `php tests/sse_limiter_test.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Security/SseLimiter.php app/Controllers/Api/LiveStreamController.php \
  app/Controllers/Api/EventsController.php app/Services/AuthService.php tests/sse_limiter_test.php
git commit -m "fix(p1-12): cap concurrent SSE streams and revalidate session"
```

---

## Task 13: Autentikasi sebelum query DB di push-disk + batas body (P1-13)

**Files:**
- Modify: `app/Controllers/Api/PushDiskController.php:35-60`, `app/Services/PushAuthService.php:80-100`
- Test: `tests/push_disk_auth_order_test.php`

**Interfaces:**
- Consumes: `PushAuthService::authenticate()`.
- Produces: `PushAuthService::readBody($stream, int $maxBytes): string` — membaca maksimum `maxBytes + 1`, melempar `RuntimeException` bila lebih.

- [ ] **Step 1: Tulis test yang gagal**

- request tanpa token ke `/api/push-disk` → 403/401, **bukan** 503;
- body melebihi batas (termasuk chunked tanpa Content-Length) → 413;
- `readBody()` tidak pernah mengembalikan string lebih dari `maxBytes`.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/push_disk_auth_order_test.php`
Expected: FAIL karena urutan masih query DB dulu / body dibaca penuh.

- [ ] **Step 3: Ubah urutan di `PushDiskController`**

- Pindahkan `PushAuthService::authenticate()` ke paling awal setelah pengecekan method/content-type.
- Baru setelah auth sukses panggil `dbTableExists()`.
- Hapus perbedaan respons 503 untuk request tanpa token.

- [ ] **Step 4: Ganti pembacaan body**

Gunakan `fopen('php://input', 'rb')` + `stream_get_contents($fp, $maxBytes + 1)`; jika `strlen > $maxBytes` → 413. Jangan memakai `file_get_contents('php://input')` tanpa batas.

- [ ] **Step 5: Jalankan test**

Run: `php tests/push_disk_auth_order_test.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Controllers/Api/PushDiskController.php app/Services/PushAuthService.php \
  tests/push_disk_auth_order_test.php
git commit -m "fix(p1-13): authenticate push-disk before DB probes and cap body reads"
```

---

## Task 14: Hapus default credential dan amankan installer (P1-14)

**Files:**
- Modify: `public/install.php`, `README.md`, `tests/authz_matrix.sh`
- Test: `tests/no_default_credentials_test.php`

**Interfaces:**
- Consumes: form installer.
- Produces: installer mewajibkan `admin_username` (3–50) dan `admin_password` (min 12, konfirmasi); tidak ada nilai default.

- [ ] **Step 1: Tulis test yang gagal**

- `grep -R "admin123" README.md tests public app` tidak menemukan hasil;
- handler installer menolak password < 12 dan password tanpa konfirmasi;
- **Review Focus:** jika `config/local.php.bak` ada atau tabel `users` sudah berisi data, installer berhenti dengan pesan "already installed" dan tidak menulis apa pun.

- [ ] **Step 2: Jalankan test untuk memastikan gagal**

Run: `php tests/no_default_credentials_test.php`
Expected: FAIL karena README masih memuat `admin123`.

- [ ] **Step 3: Ubah installer**

- Tambah field username/password/confirm; validasi panjang; hash dengan `password_hash(..., PASSWORD_BCRYPT, ['cost' => 12])`.
- Hapus pembuatan user default.
- Perluas guard `isAlreadyInstalled()`: cek `config/local.php`, `config/local.php.bak`, dan `SELECT COUNT(*) FROM users` (jika DB bisa dihubungi). Jika salah satu ada → tampilkan error dan jangan lanjut.
- Jangan menimpa `app_settings` atau `APP_KEY` pada instalasi yang sudah ada.
- Perbaiki teks sukses agar hanya mengklaim auto-delete jika `unlink()` benar-benar berhasil.

- [ ] **Step 4: Perbarui README dan authz test**

- Hapus kredensial default; jelaskan bahwa installer meminta password admin.
- `tests/authz_matrix.sh` membaca `TEST_ADMIN_USER` dan `TEST_ADMIN_PASS`; jika kosong, cetak instruksi dan exit 2 (bukan memakai `admin123`).

- [ ] **Step 5: Jalankan test**

Run: `php tests/no_default_credentials_test.php && php -l public/install.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add public/install.php README.md tests/authz_matrix.sh tests/no_default_credentials_test.php
git commit -m "fix(p1-14): require admin credentials at install and remove documented defaults"
```

---

## 4. Self-Review Checklist

- [ ] Setiap P1 (1–15) punya task: 1→Task 1, 2→Task 3, 3→Task 4, 4→Task 5, 5→Task 6, 6→Task 2, 7→Task 7, 8→Task 8, 9→Task 9, 10→Task 10, 11→Task 11, 12→Task 12, 13→Task 13, 14→Task 14, 15→Task 0.
- [ ] Setiap task memiliki test yang gagal lebih dulu, perintah run, implementasi, run pass, dan commit.
- [ ] Tidak ada test yang hanya mencetak PASS saat driver DB tidak ada; gunakan `test_db()` yang mencetak `SKIP`.
- [ ] Nama fungsi/kolom konsisten: `latest_metric_recorded_at`, `touchLatestMetric`, `reclaimPminPartition`, `registerReplay`, `lockDirectory`, `sessionIsValid`, `SseLimiter::acquire`.
- [ ] Review Focus memiliki test di Task 14 (installer), Task 9 (proxy), Task 6 (pmin), Task 4 (alert concurrency), Task 7 (status auth).
- [ ] `database/schema.sql` diperbarui untuk setiap migrasi.
- [ ] Tidak ada secret yang masuk git; `config/local.php.bak` dan arsip backup diabaikan.

---

## 5. Execution Handoff

Setelah plan ini disetujui, jalankan task berurutan 0 → 14. Task 1 dan 2 saling bergantung (kolom `latest_metric_recorded_at`), Task 6 memerlukan spike SQL lebih dulu, dan Task 14 sebaiknya dikerjakan setelah semua perubahan schema selesai agar installer menguji schema final.

**Rekomendasi eksekusi:** **Subagent-driven** — 15 task menyentuh jalur data panas dan schema yang sama, sehingga reviewer independen per task lebih aman daripada satu sesi panjang. Jika dipilih Native, wajib ada satu review akhir menyeluruh sebelum merge.
