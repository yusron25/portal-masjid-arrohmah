# Deploy otomatis ke cPanel (GitHub Actions)

Setiap push ke `main` (atau klik **Run workflow** di tab Actions), workflow
[`deploy.yml`](workflows/deploy.yml) akan:

1. `composer install --no-dev` (PHP 8.4) dan `npm run build` di GitHub.
2. Upload hasilnya ke `public_html` lewat **FTPS** — hanya file yang berubah sejak deploy terakhir.
3. Memanggil `https://arrohmahtridaya.com/deploy-hook.php`, yang menjalankan
   `migrate --force`, `optimize:clear`, dan `optimize` di server.
4. Mengecek halaman depan website tidak error.

Yang **tidak pernah disentuh** di server: `.env`, `storage/` (upload, log, session),
`.htaccess` root (versi PHP diatur cPanel), dan `public/storage`.
Daftar lengkap ada di [`deploy-exclude.txt`](deploy-exclude.txt).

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

Deploy **pertama** meng-upload seluruh `vendor/` (puluhan ribu file), jadi bisa makan
waktu lama. Deploy berikutnya hanya mengirim file yang berubah.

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

| Langkah gagal                | Penyebab umum                                                     |
|------------------------------|-------------------------------------------------------------------|
| Cek secrets                  | Salah satu secret belum diisi                                      |
| Upload ke public_html (FTPS) | Username/password FTP salah, atau Directory akun FTP bukan `public_html` |
| Migrate & optimize — 503     | `DEPLOY_TOKEN` belum ada di `.env` server                          |
| Migrate & optimize — 403     | Token di GitHub dan di `.env` server tidak sama                    |
| Migrate & optimize — 500     | Error Laravel; pesan lengkapnya ada di log langkah tersebut        |
