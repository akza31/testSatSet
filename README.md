# SATUSEHAT Multi-Module Tester

Aplikasi web sederhana berbasis PHP untuk menguji dan menjalankan request API **SATUSEHAT FHIR R4** tanpa menggunakan Postman. Aplikasi mendukung beberapa koleksi Postman dalam format JSON atau JavaScript dan menyediakan proxy internal untuk mengirim request ke SATUSEHAT.

## Fitur

- Mendapatkan OAuth2 access token menggunakan client credentials.
- Memuat koleksi request dari folder `collections/`.
- Mendukung upload koleksi `.json` atau `.js` langsung dari browser.
- Mengelola variabel collection secara manual atau melalui auto-capture.
- Menyaring request berdasarkan nama, URL, dan HTTP method.
- Menampilkan status HTTP, waktu respons, URL final, dan isi response.
- Menyimpan access token dan variabel dalam session PHP.
- Tidak menampilkan `SATUSEHAT_CLIENT_SECRET` pada informasi environment.

## Koleksi Tersedia

| File | Modul |
|---|---|
| `collections/pelayanan-igd.json` | Pelayanan IGD |
| `collections/pelayanan-rajal.json` | Pelayanan Rawat Jalan |
| `collections/pelayanan-ranap.json` | Pelayanan Rawat Inap |
| `collections/klaim_bpjs.json` | Klaim BPJS-K |

## Persyaratan

- PHP 8.0 atau lebih baru.
- Ekstensi PHP `cURL`.
- Web server Apache atau PHP built-in server.
- Client ID, client secret, dan organization ID SATUSEHAT.
- XAMPP direkomendasikan untuk penggunaan lokal pada Windows.

## Instalasi dengan XAMPP

1. Tempatkan folder proyek ini di:

   ```text
   C:\xampp\htdocs\testSatSet
   ```

2. Aktifkan ekstensi `curl` pada `php.ini` XAMPP bila belum aktif.

3. Jalankan Apache dari XAMPP Control Panel.

4. Buka aplikasi melalui:

   ```text
   http://localhost/testSatSet/
   ```

### Menjalankan dengan PHP Built-in Server

Di folder proyek, jalankan:

```powershell
php -S localhost:8080
```

Kemudian buka:

```text
http://localhost:8080/
```

## Konfigurasi

Salin atau ubah file `.env` di root proyek:

```env
SATUSEHAT_AUTH_URL=https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1
SATUSEHAT_BASE_URL=https://api-satusehat-stg.dto.kemkes.go.id/fhir-r4/v1
SATUSEHAT_CLIENT_ID=isi_client_id_anda
SATUSEHAT_CLIENT_SECRET=isi_client_secret_anda
SATUSEHAT_ORG_ID=isi_organization_id_anda
```

Untuk lingkungan produksi, ubah URL ke endpoint production SATUSEHAT yang sesuai dan gunakan credential lingkungan produksi.

## Cara Menggunakan

1. Isi seluruh nilai pada `.env`.
2. Buka aplikasi di browser.
3. Klik **Get Access Token** untuk mengambil token OAuth2.
4. Pilih salah satu modul pada dropdown **Pilih Modul**.
5. Gunakan pencarian atau filter HTTP method untuk menemukan request.
6. Klik request yang ingin dijalankan.
7. Periksa atau ubah:
   - method;
   - URL;
   - headers JSON;
   - body JSON/raw.
8. Klik **Kirim**.

Variabel dapat diisi pada panel **Variabel Collection**. Variabel ditulis dalam format `{{nama_variabel}}` pada URL, header, atau body.

Contoh:

```text
{{base_url}}/Patient/{{Patient_id}}
```

## Variabel Bawaan

Beberapa variabel yang disediakan aplikasi antara lain:

- `base_url`
- `auth_url`
- `Org_id`
- `org_id`
- `organization_id`
- `token`
- `Patient_id`
- `Patient_Name`
- `Practitioner_id`
- `Practitioner_Name`
- `Encounter_id`
- `Location_IGD`
- `Location_RT`
- `Location_RTK`
- `Location_RR`
- `Location_RO`
- `Divisi_id`
- `Pelayanan_id`
- `ServiceRequest_Pengantar`

Nilai variabel lain dapat ditambahkan atau diperbarui melalui panel variabel di antarmuka.

## Membuat atau Menambah Koleksi

Letakkan file koleksi Postman `.json` atau `.js` ke folder:

```text
collections/
```

Struktur collection yang dikenali adalah format Postman Collection V2/V2.1:

```json
{
  "item": [
    {
      "name": "Nama Request",
      "request": {
        "method": "GET",
        "header": [],
        "url": {
          "raw": "{{base_url}}/Patient"
        },
        "body": {
          "raw": ""
        }
      }
    }
  ]
}
```

Nama folder dan request dapat disusun dalam nested folder seperti format Postman Collection pada umumnya.

Koleksi juga dapat diunggah langsung dari browser menggunakan kontrol upload file tanpa disimpan ke folder `collections/`.

## Endpoint Internal Aplikasi

Aplikasi menggunakan endpoint internal berbasis parameter `action`:

| Endpoint | Fungsi |
|---|---|
| `?action=env` | Membaca status environment dan variabel session |
| `?action=token` | Mendapatkan access token melalui `POST` |
| `?action=modules` | Menampilkan daftar koleksi |
| `?action=load&file=<nama>` | Memuat satu file koleksi |
| `?action=run` | Mengirim request proxy melalui `POST` |
| `?action=setvar` | Menyimpan variabel ke session melalui `POST` |

## Struktur Folder

```text
testSatSet/
├── index.php       # Aplikasi web, proxy API, dan antarmuka
├── .env            # Konfigurasi credential dan endpoint
├── LICENSE         # Lisensi GNU GPL v3
└── collections/    # Koleksi request Postman
    ├── klaim_bpjs.json
    ├── pelayanan-igd.json
    ├── pelayanan-rajal.json
    └── pelayanan-ranap.json
```

## Keamanan

- Jangan commit `.env` atau credential production ke repository.
- Jangan menyebarkan access token yang muncul pada response atau session.
- Gunakan `SATUSEHAT_CLIENT_SECRET` yang khusus untuk lingkungan Anda.
- Batasi akses aplikasi jika dipasang pada server yang dapat dijangkau jaringan publik.
- Jalankan pengujian terhadap data dan environment staging sebelum menggunakan production.

## Lisensi

Proyek ini dilisensikan di bawah [GNU General Public License v3.0](LICENSE).

## Kontak & Konsultasi
email : akzhapro31@gmail.com
telegram : @akzha31
