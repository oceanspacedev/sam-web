# Bantuan dan helpdesk

Laporan sales dibuat di menu Bantuan SAM App dan disimpan di SAM Web. Helpdesk
membacanya langsung dari SAM Web lewat kontrak integrasi v1.3 (`docs/integrations/README.md`
di repo `helpdesk-web`), jadi tidak ada data yang disalin atau perlu disamakan.

## Jenis laporan

| Jenis | Disimpan sebagai | Diproses di | Hasil |
|---|---|---|---|
| Visit Manual | `outlet_requests`, tipe `MANUAL_VISIT` | Pengajuan Outlet, oleh atasan (TM) atau pemegang izin `Create:Visit` | Visit tercatat, ditandai "Dicatat lewat Visit Manual" |
| Reset Outlet | `outlet_requests`, tipe `RESET_DETAIL` | Pengajuan Outlet, oleh pemegang izin `Reset:Outlet` | Outlet direset, dengan batas reset yang sama |
| Kendala Aplikasi, saran, pertanyaan | `support_tickets` | Bantuan Sales | Percakapan dengan admin |

Dua jenis pertama memakai mesin persetujuan yang sama dengan pengajuan outlet lain,
termasuk Jalur Persetujuan, notifikasi, dan riwayatnya.

Aturan Visit Manual ada di `App\Services\OutletRequests\ManualVisits`: paling lama 7 hari
ke belakang, minimal satu foto, satu visit per outlet per hari. Visit yang sudah check-in
tetapi belum check-out dilengkapi, bukan dibuat dua kali. Jam laporan mengikuti zona HP sales
(WIB, WITA, atau WIT) dan disimpan sebagai WIB, sama dengan visit lain.

## Saat SAM Web tidak bisa dihubungi

Sales tidak perlu mengirim visit lewat WhatsApp. Begitu check-in atau check-out gagal karena
server atau koneksi, SAM App menawarkan Visit Manual dengan outlet, jam, alasan, dan foto yang
sudah terisi. Laporannya disimpan di HP dan terkirim sendiri saat aplikasi dibuka dan server kembali, lalu
muncul di helpdesk seperti laporan lain. Laporan yang sama tidak tersimpan dua kali.

Daftar outlet sales ikut disimpan di HP (`GET visit/manual-outlets`, diperbarui sekali sehari),
jadi outlet tetap bisa dicari saat server mati.

Setelah gangguan, laporan yang masuk bisa diputuskan TM masing-masing, atau langsung oleh role
yang boleh membuat visit di SAM Web (`Create:Visit`).

## Siapa yang membalas

`ViewAny:SupportTicket` membuka menu Bantuan Sales dan `Reply:SupportTicket` membalas.
Migrasi memberikannya ke role yang sudah memegang `Reset:Outlet` dan `ViewAny:OutletRequest`.
Setiap orang hanya melihat pelapor di areanya. Laporan dari helpdesk tidak punya akun SAM,
jadi hanya terlihat oleh role dengan akses penuh.

## Menghubungkan helpdesk

1. SAM Web, Bantuan Sales, tombol Helpdesk, Buat kode koneksi. Hanya untuk role dengan akses penuh.
2. Helpdesk, Integrasi, Hubungkan sistem, tempel kodenya, lalu pilih unit dan kategori.

Kode berisi kunci akses dan tampil sekali. Yang disimpan di SAM hanya hash-nya. Kode baru
menggantikan yang lama setelah 24 jam. Putuskan menghentikan semua kunci saat itu juga.

Alamat di dalam kode berasal dari `APP_URL`, jadi `APP_URL` di server harus alamat publik SAM Web.

## Yang dibaca helpdesk

Semua di `/api/helpdesk/v1`, dengan `Authorization: Bearer <kunci>`, 120 permintaan per menit.

| Endpoint | Isi |
|---|---|
| `GET categories`, `GET forms/{key}` | Kendala Aplikasi dan saran. Visit Manual dan Reset Outlet tidak ditawarkan karena perlu akun SAM |
| `POST tickets` | Laporan baru, aman dikirim ulang dengan `idempotency_key` yang sama |
| `GET tickets` | Semua laporan, dengan `q`, `status`, `refs[]`, dan jumlah per status |
| `GET tickets/{ref}` | Satu laporan. `SAM-P12` adalah pengajuan, `SAM-L12` percakapan |

SAM tidak mengirim webhook. Helpdesk selalu membaca keadaan terbaru, dan menampilkan
"Sistem tujuan belum mendukung pendaftaran webhook otomatis" saat dihubungkan.

## Urutan rilis

1. Pasang SAM Web dan jalankan migrasi `2026_12_27_000000` dan `2026_12_27_000100`.
2. Rilis SAM App versi berikutnya. Aplikasi 2.9.0 tetap jalan, tetapi belum punya form laporan dan
   menampilkan dua jenis pengajuan baru dengan nama mentahnya.
3. Hubungkan helpdesk seperti di atas. Boleh kapan saja setelah langkah 1.
