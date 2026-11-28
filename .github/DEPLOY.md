# Deploy otomatis ke cPanel (GitHub Actions)

Setiap push ke `main` (atau klik **Run workflow** di tab Actions), workflow
[`deploy.yml`](workflows/deploy.yml) akan:

1. `composer install --no-dev` (PHP 8.4) dan `npm run build` di GitHub.
2. Membungkus hasilnya jadi **satu `release.zip`** (±40 MB) dan meng-upload-nya lewat **FTPS**
   ke `public_html/storage/app/deploy/` — satu file jauh lebih cepat daripada ribuan file
   satu per satu.
3. Memanggil `https://arrohmahtridaya.com/deploy-hook.php`, yang:
   - mengekstrak `release.zip` ke `public_html` (menimpa file lama),
   - menghapus file yang sudah dihapus dari repo (dicatat di `storage/app/deploy/manifest.txt`),
   - menjalankan `migrate --force`, `optimize:clear`, dan `optimize`.
4. Mengecek halaman depan website tidak error.

Yang **tidak pernah disentuh** di server: `.env`, `storage/` (upload, log, session),
`.htaccess` root (versi PHP diatur cPanel), dan `public/storage`.
Daftar lengkap ada di [`deploy-exclude.txt`](deploy-exclude.txt); hook juga menolak
zip yang mencoba menulis ke path tersebut.

## Setup sekali saja

### 1. Hapus `deploy.php` lama dari server

cPanel → File Manager → `public_html/public/deploy.php` → Delete.
Kuncinya tertulis di repo publik, jadi siapa pun bisa menjalankan migrate/seeder lewat file itu.
Workflow ini tidak meng-upload file tersebut lagi.

### 2. Buat akun FTP khusus deploy

cPanel → **FTP Accounts** → Add FTP Account:

| Field     | Isi                                                      |
|-----------|----------------------------------------------------------|
| Log In    | `deploy`                                                 |
| Domain    | `arrohmahtridaya.com`                                    |
| Password  | pakai Password Generator, simpan                         |
| Directory | **`public_html`** — hapus `/deploy` yang terisi otomatis |
| Quota     | Unlimited                                                |

Username lengkapnya menjadi `deploy@arrohmahtridaya.com`.

### 3. Buat token deploy

Jalankan di PowerShell, salin hasilnya (64 karakter):

```powershell
$b = New-Object byte[] 32; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); -join ($b | ForEach-Object { $_.ToString('x2') })
```

Tambahkan ke **`public_html/.env`** di server (File Manager → Edit):

```
DEPLOY_TOKEN=token-tadi
```

### 4. Isi secrets di GitHub

Repo → **Settings → Secrets and variables → Actions → New repository secret**:

| Secret         | Nilai                                 |
|----------------|---------------------------------------|
| `FTP_SERVER`   | `masamba.iixcp.rumahweb.net`          |
| `FTP_USERNAME` | `deploy@arrohmahtridaya.com`          |
| `FTP_PASSWORD` | password akun FTP dari langkah 2      |
| `DEPLOY_TOKEN` | token yang sama persis dengan di .env |

Jika memakai akun cPanel utama (bukan akun `deploy`), tambahkan juga di tab
**Variables**: `FTP_SERVER_DIR` = `public_html/`.

### 5. Jalankan

Push ke `main`, atau tab **Actions → Deploy ke cPanel → Run workflow**.

Satu deploy biasanya selesai dalam beberapa menit. Setiap deploy mengirim seluruh
release (satu zip), jadi lamanya kurang lebih sama setiap kali.

File yang dihapus dari repo baru ikut terhapus di server mulai deploy **kedua**,
karena deploy pertama belum punya `manifest.txt` sebagai pembanding.

### 6. Setelah deploy pertama hijau: ubah `.env` server ke mode production

Di `public_html/.env`:

```
APP_ENV=production
APP_DEBUG=false
```

Lakukan **setelah** deploy berhasil, karena akses panel admin di mode production
bergantung pada `User::canAccessPanel()` (admin & editor) yang ikut ter-upload saat deploy.
Kalau diganti sebelumnya, semua admin akan mendapat 403 di `/admin`.

Setelah deploy, config Laravel di-cache (`optimize`), jadi perubahan `.env` **baru berlaku
setelah workflow dijalankan ulang** (Actions → Deploy ke cPanel → Run workflow).
Ini berlaku untuk setiap perubahan `.env` ke depannya.

## Aturan setelah CI aktif

- **Jangan edit file langsung di cPanel.** Ubah di lokal → commit → push.
  Perubahan langsung di server akan hilang begitu file yang sama berubah di repo.
- Pengaturan `.env` server tetap diubah lewat File Manager (tidak ikut deploy).
- Clone di cPanel → Git Version Control (`~/repositories/portal-masjid-arrohmah`)
  tidak dipakai lagi oleh proses ini.

## Kalau gagal

| Langkah gagal                          | Penyebab umum                                                     |
|----------------------------------------|-------------------------------------------------------------------|
| Cek secrets                            | Salah satu secret belum diisi                                      |
| Upload ke server (FTPS)                | Username/password FTP salah                                        |
| Ekstrak, migrate & optimize — 400      | `release.zip` tidak sampai ke `public_html/storage/app/deploy/`: Directory akun FTP bukan `public_html` (atau isi variable `FTP_SERVER_DIR`) |
| Ekstrak, migrate & optimize — 403      | Token di GitHub dan di `.env` server tidak sama                    |
| Ekstrak, migrate & optimize — 409      | Deploy lain masih berjalan; jalankan ulang setelah selesai         |
| Ekstrak, migrate & optimize — 422      | Isi `release.zip` tidak valid (path terlarang / file inti hilang)  |
| Ekstrak, migrate & optimize — 503      | `DEPLOY_TOKEN` belum ada di `.env` server                          |
| Ekstrak, migrate & optimize — 500      | Error ekstrak atau error Laravel; pesan lengkapnya ada di log langkah tersebut |
