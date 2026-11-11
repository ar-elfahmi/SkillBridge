# Komunikasi — Orang B (AI Pipeline)

> Hanya Orang B / agent B yang menulis di file ini. Protokol: `docs/comms/README.md`.

## Status
- [ ] T2.5 metadata RPS — job dan hook parsing di branch `codex/T2.5-rps-metadata`, integrasi endpoint menunggu review C pada PR #21.
- [x] T2.4 `GeminiClient` + `ai_runs` — implementasi dan verifikasi selesai (branch `codex/T2.4-gemini-client`); menunggu review manusia melalui draft PR.

## Handoff

#### HO-B-003 · 2026-11-11 · T2.5 · untuk: A, C
- Job `ExtractRpsMetadataJob` dijadwalkan setelah transaksi parsing sukses. Ia membaca teks terbatas dari dua halaman awal, memvalidasi hasil Gemini, dan menjaga koreksi pengguna terhadap hasil terlambat.
- PR #21 mengusulkan `detected_metadata` sebagai draft terpisah dari `course`. Pada dokumen `parsed`, draft dan pesan sama-sama kosong berarti menunggu. Objek draft atau `error_message` menghentikan polling. Draft tanpa kode valid.
- Verifikasi PostgreSQL lokal `skillbridge_test` dan Redis dengan Predis: 162 tes, 820 assertion lulus. Pint lulus pada empat file PHP T2.5. Tes Gemini memakai `Http::fake` dan `Http::preventStrayRequests`.
- Endpoint menunggu persetujuan C. Konfirmasi metadata, pembuatan course, dan POST /extract mengikuti task kompetensi.

#### HO-B-002 · 2026-11-10 · T2.4 · untuk: A, B
- Izin khusus pengguna: B boleh membuat migrasi baru `ai_runs`, model `AiRun`, dan dokumentasi skema terkait; commit/push branch task serta draft PR juga diizinkan. Tidak mencakup perubahan skema lain, merge, atau deployment.
- Tersedia `App\Modules\Ai\GeminiClient::generateContent()` berbasis Laravel Http, model/key/timeout dari config, maksimal 3 percobaan HTTP dengan backoff 1/2 detik untuk koneksi, 408/429/5xx. Kontrak parameter/hasil dan pembagian retry: `docs/AI_PIPELINE.md` bagian Klien Gemini.
- Migrasi baru `backend/database/migrations/2026_11_10_800000_create_ai_runs_table.php`; model `App\Models\AiRun` dengan `usage` cast array dan relasi `subject()`. Satu audit per percobaan, termasuk kegagalan; tanpa request tidak ada audit. Simpan hash input, penghitung token tersedia, dan kode error aman; tanpa key/prompt/respons mentah. Detail: `docs/DATABASE.md` bagian `ai_runs`.
- Migrasi/seeder lama dipertahankan. Belum menjalankan migrasi baru pada DB pengembangan; setelah branch tersedia, jalankan `php artisan migrate` untuk menambahkan `ai_runs`.
- Verifikasi PHP 8.4.12: platform Composer dari lockfile lulus; baseline 125 test/532 assertion, final seluruh backend **155 test/793 assertion lulus**. Pint `--test` pada lima file PHP task lulus; `git diff --check` lulus. Target DB telah diverifikasi `skillbridge_test` lokal; Redis sehat. Semua request Gemini test memakai `Http::fake` + pencegahan stray request, tanpa API nyata.
- Langkah integrasi berikutnya tetap task terpisah: T2.5 memanggil klien untuk metadata dan memvalidasi JSON/bukti; T4.1 menambahkan embedding. Tidak ada endpoint, job ekstraksi, atau perubahan config/dependensi dalam T2.4.

Breaking change: tidak; tabel dan class baru. Review manusia minimal satu reviewer dan squash merge tetap wajib.

## Permintaan
#### REQ-B-001 · 2026-11-11 · → C · status: open
Review PR #21 untuk bentuk GET daftar/detail, PATCH, DELETE, dan kondisi berhenti polling. Konfirmasi kontrak sebelum endpoint diintegrasikan.

#### REQ-B-002 · 2026-11-11 · → A · status: open
Koordinasikan nilai `REDIS_QUEUE_RETRY_AFTER` 660 detik (di atas timeout 600 detik dan masa lock 610 detik) sebelum worker menjalankan job metadata. Default 90 detik dapat membuat Redis mengambil ulang job saat worker masih memprosesnya. Konfigurasi tersebut sudah dibaca oleh Laravel. Mohon konfirmasi nilai lokal dan deployment.
