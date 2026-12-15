<?php

namespace App\Support;

/**
 * Konten halaman Tentang. Diedit manual setiap ada perubahan aplikasi (pola sama dengan Cattleya):
 * RULES = aturan bisnis yang berlaku, CHANGELOG = riwayat perubahan, terbaru di atas.
 */
class About
{
    public const VERSION = '1.0.0';

    /**
     * Waktu kode terakhir diperbarui: waktu ref cabang aktif di .git berubah (commit lokal / git pull deploy server).
     * Null bila .git tidak terbaca.
     */
    public static function updatedAt(): ?\Illuminate\Support\Carbon
    {
        $git = (string) (config('app.git_dir') ?: base_path('.git'));
        $head = @file_get_contents($git.'/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        $files = str_starts_with($head, 'ref:') ? [$git.'/'.trim(substr($head, 4)), $git.'/packed-refs'] : [$git.'/HEAD'];

        foreach ($files as $file) {
            if (is_file($file) && ($time = @filemtime($file))) {
                return \Illuminate\Support\Carbon::createFromTimestamp($time, config('app.timezone'));
            }
        }

        return null;
    }

    public const RULES = [
        [
            'title' => 'Pasien & cabang',
            'rules' => [
                'Satu data pasien berlaku untuk semua cabang. Pasien tidak perlu mendaftar ulang saat pindah dari Batu ke Malang atau sebaliknya.',
                'No. RM = huruf awal nama + nomor urut per huruf (mis. B-043), dibuat otomatis atau diisi manual; tidak boleh dobel. NIK tidak boleh dobel; bila sudah terdaftar, cari pasien tersebut.',
                'Tanggal lahir, tempat lahir, dan telepon pasien boleh kosong (data lama); umur tampil "umur –".',
                'Telepon dan NIK selalu disamarkan. Membuka data lengkap tercatat di jejak audit.',
                'Data pasien hanya boleh dihapus (khusus Owner) bila belum pernah diperiksa dan tidak punya tindakan, tagihan/penjualan, rekam medis, order lab, atau riwayat impor. Antrean yang belum diperiksa (Menunggu/Dipanggil/Tidak hadir) dan janji temu pasien ikut terhapus setelah konfirmasi. Pasien yang sudah punya riwayat tidak bisa dihapus. Penghapusan tercatat di jejak audit.',
                'Pengguna hanya melihat data cabang yang menjadi aksesnya. Pilihan "Semua cabang" hanya untuk Owner.',
                'Peran: Owner / Administrator (semua menu), Admin / Asisten (menu operasional, absensi diri sendiri; stok hanya melihat posisi & kartu stok tanpa harga), Dokter (menu klinis, absensi diri sendiri). Menu yang boleh dibuka, diubah, dan angka keuangannya diatur Owner per peran di Pengaturan › Hak akses peran; Owner selalu akses penuh.',
            ],
        ],
        [
            'title' => 'Antrean',
            'rules' => [
                'Nomor antrean berurutan per dokter, per cabang, per hari.',
                'Pasien yang masih aktif di antrean hari ini tidak bisa didaftarkan dua kali.',
                'Antrean: Menunggu → Selesai tindakan (otomatis setelah dokter menyimpan pemeriksaan; keterangan Belum bayar/Lunas) atau Tidak hadir. Tanpa langkah Panggil.',
                'Pasien tanpa janji tetap dilayani. Bila perlu, pasien yang menunggu dialihkan ke cabang lain atau hari lain (wajib alasan): antrean hari ini dibatalkan dan diganti janji temu di tujuan.',
                'Jadwal ulang janji temu boleh ke cabang mana pun milik klinik; alasan wajib bila tanggal, jam, cabang, atau dokter berubah, dan riwayatnya tersimpan.',
                'Ganti dokter kunjungan (salah input), dengan alasan wajib. Sebelum pasien diperiksa, semua yang boleh mengubah Antrean bisa mengganti. Setelah diperiksa (sudah ada rekam medis/tagihan), khusus Owner, tanpa batas waktu, termasuk tagihan lunas. Yang ikut pindah: kunjungan (nomor antrean baru), rekam medis (versi baru), tindakan di tagihan beserta bagi hasil/gaji, dan janji kontrol dari kunjungan itu. Harga, pembayaran, kwitansi, asisten, dan order lab tetap. Tercatat di jejak audit.',
            ],
        ],
        [
            'title' => 'Rekam medis',
            'rules' => [
                'Pemeriksaan diisi dokter kunjungan (Owner boleh mengisi/mengoreksi atas nama dokter, penginput tercatat). Admin/Asisten bawaannya hanya membaca; bila Owner mencentang Rekam medis › Edit di Hak akses peran, Admin/Asisten boleh memeriksa atas nama dokter di cabang aktifnya (tindakan, harga bila Keuangan juga dicentang, diskon) dan bagi hasil tetap milik dokter kunjungan. Dokter lain hanya membaca.',
                'Tindakan yang dicatat dokter otomatis menjadi rincian tagihan di kasir, dengan harga sesuai tarif cabang saat itu.',
                'Pasien beralergi wajib dikonfirmasi alerginya sebelum dikirim ke kasir.',
                'Rekam medis tidak dihapus. Koreksi menjadi versi baru, versi lama tetap tersimpan.',
            ],
        ],
        [
            'title' => 'Kasir & kwitansi',
            'rules' => [
                'Diskon diberikan dokter penanggung jawab saat pemeriksaan, wajib beralasan, dan dibatasi persentase di Pengaturan. Admin/Asisten yang diizinkan memeriksa boleh memberi diskon di pemeriksaan dengan batas yang sama; di Kasir mereka hanya mencatat pembayaran dan mencetak kwitansi. Owner boleh memberi diskon di Kasir tanpa batas sebelum ada pembayaran.',
                'Koreksi transaksi lunas atau piutang khusus Owner lewat tombol "Edit transaksi" di rincian tagihan Kasir: harga/jumlah rincian, tambah/hapus baris, asisten pendamping, diskon, serta metode/nominal/tanggal pembayaran. Alasan koreksi wajib. Pembayaran tidak boleh melebihi total baru; bila pas, tagihan Lunas, dan bila kurang, sisanya harus dipilih menjadi piutang (jatuh tempo & catatan opsional). Stok, bahan tindakan, bagi hasil/gaji, laporan, dan nominal kwitansi ikut menyesuaikan; rekam medis disimpan sebagai versi baru dan semuanya tercatat di audit.',
                'Pembayaran boleh sebagian dan boleh memakai beberapa alat bayar sekaligus (mis. tunai + QRIS). Totalnya tidak boleh melebihi sisa tagihan. Kunjungan Selesai setelah tagihan lunas atau dijadikan piutang.',
                'Piutang: pasien boleh pulang belum lunas lewat tombol "Jadikan piutang" (bayar sebagian atau Rp0, dengan jatuh tempo & catatan opsional), oleh pengguna berizin Edit Kasir. Sisa tagihan dari hari sebelumnya juga terhitung piutang. Fee dokter tidak menunggu pelunasan.',
                'Setiap penerimaan pembayaran menerbitkan satu kwitansi, bernomor urut per cabang mulai dari "nomor awal kwitansi" di pengaturan cabang: kwitansi "Pembayaran sebagian" untuk cicilan dan kwitansi biasa untuk pelunasan.',
                'Metode bayar yang tampil di kasir mengikuti pengaturan Owner.',
            ],
        ],
        [
            'title' => 'Jadwal dokter',
            'rules' => [
                'Satu dokter hanya boleh berada di satu lokasi pada jam yang sama; jadwal bentrok ditolak.',
                'Pindah cabang sementara dan libur berlaku per tanggal dan tidak mengubah jadwal rutin.',
                'Tukar jadwal dua dokter (seret sel) hanya untuk satu tanggal, hari ini atau ke depan; janji temu boleh ikut ditukar.',
                'Absensi lokasi: satu tombol Check in → Clock out; cabang = cabang terdekat dalam radius (bawaan 25 m), shift dari jam kerja cabang, akurasi GPS ≤ batas setting (bawaan 50 m). Mode uji melewati cek lokasi & jam dan ditandai "Uji". Absen dokter = tanda hadir shift (uang duduk); absen asisten = upah per jam (mulai Desember 2026; sebelumnya upah shift) & lembur per jam penuh. Koreksi hanya oleh Owner dan tercatat di audit.',
                'Upah asisten per jam: tiap absen (pulang − masuk − lembur) dibulatkan turun ke kelipatan setting (bawaan 30 menit) × upah per jam asisten (kosong = tarif umum). Absen tanpa jam masuk/pulang memakai jam jadwal dan ditandai perkiraan.',
                'Hanya Owner dan Admin yang bisa mengubah jadwal.',
            ],
        ],
        [
            'title' => 'Keuangan',
            'rules' => [
                'Pemasukan dihitung dari pembayaran yang diterima; pengeluaran dari catatan pengeluaran per cabang.',
                'Fee dokter dihitung dari tindakan (sebelum diskon) pada tagihan lunas, setelah dikurangi biaya modal tindakan (mis. alat behel, x-ray). Biaya order lab dokter di bulan itu ikut dipotong dari fee; bila ada tindakan bertanda "Potong biaya lab", lab pasien dipotong saat tindakan itu lunas. Tindakan bertahap (gigi palsu, behel) dapat memakai pembayaran tahap awal (cetak/DP) pasien yang sama sebagai dasar fee. Prioritas tarif: khusus dokter × tindakan → tindakan → dokter → global.',
                'Dokter: gaji pokok + uang duduk per jam + fee. Asisten: gaji pokok + uang duduk per jam + fee % dari tindakan yang didampingi (dipilih dokter saat tindakan, maks 2 asisten per kunjungan, masing-masing fee penuh) + lembur per jam. Admin & staf lain: gaji pokok + lembur per jam. THR dan bonus akhir tahun diisi per orang tiap bulan.',
                'Fee dibebankan ke cabang tempat tindakan; komponen lain ke cabang utama.',
                'Mencatat gaji ke pengeluaran bisa diulang; catatan bulan yang sama diganti, tidak dobel.',
                'Pengeluaran kategori "Gaji dan bagi hasil" hanya diisi otomatis dari menu Gaji.',
            ],
        ],
        [
            'title' => 'Akun & keamanan',
            'rules' => [
                'Masuk memakai username dan kata sandi. Hak akses mengikuti peran yang aktif, bukan semua peran akun.',
                'Sesi otomatis keluar bila tidak ada aktivitas melewati batas jam di pengaturan.',
                'Perubahan penting (data pasien, tagihan, jadwal, pengaturan) tercatat di jejak audit.',
            ],
        ],
        [
            'title' => 'SATUSEHAT',
            'rules' => [
                'Bila diaktifkan Owner, setiap kunjungan yang dikirim dokter ke kasir otomatis dilaporkan ke SATUSEHAT (kunjungan + diagnosis ICD-10) dalam ±5 menit.',
                'Pasien dan dokter dicocokkan lewat NIK. Kunjungan tanpa NIK atau tanpa diagnosis ICD-10 ditandai Gagal beserta alasannya, lalu bisa dikirim ulang setelah dilengkapi.',
                'Kredensial diisi per cabang. Client Secret disimpan terenkripsi dan tidak pernah ditampilkan lagi.',
                'Gagal kirim tidak mengganggu kasir; dicoba otomatis hingga 5 kali, selanjutnya lewat tombol Kirim ulang.',
                'Koreksi rekam medis setelah terkirim belum ikut dikirim ulang ke SATUSEHAT.',
            ],
        ],
        [
            'title' => 'Google Calendar',
            'rules' => [
                'Aplikasi membuat kalender "Egao – nama dokter" per dokter dan "Egao – Semua janji temu" untuk Owner, lalu mengirim undangan ke email masing-masing (hak lihat). Cukup diterima sekali.',
                'Bila diaktifkan Owner, setiap janji temu baru/berubah masuk ke kalender dokter yang dituju (atau dokter bertugas bila dokter kosong) dan kalender Owner dalam ±1 menit.',
                'Email diganti → undangan baru dikirim dan akses email lama dicabut. Dokter nonaktif → akses dicabut, kalender tidak dihapus.',
                'Janji tanpa jam dipasang pada jam buka cabang hari itu + 1 jam, selama 1 jam. Isi acara tanpa nomor HP/NIK.',
                'Janji Batal / Tidak datang dihapus dari kalender. Ubah janji dari aplikasi, bukan dari Google Calendar.',
                'Gagal kirim tidak mengganggu penyimpanan janji; dicoba otomatis hingga 5 kali, selanjutnya lewat tombol Kirim ulang.',
                'Perubahan jadwal dokter tidak otomatis memindahkan acara; tekan "Sinkron ulang janji mendatang".',
            ],
        ],
        [
            'title' => 'Harga tindakan & jam kerja',
            'rules' => [
                'Tarif tindakan bisa berupa range (minimal–maksimal) atau satu harga. Harga tindakan bertarif range wajib diisi manual saat tindakan (tidak terisi otomatis); kirim ke kasir ditolak bila belum diisi. Harga tindakan hanya boleh diubah Dokter, Owner, dan Admin/Asisten berizin Rekam medis › Edit + Keuangan saat pemeriksaan (atau lewat Mode edit selama tagihan belum dibayar): di dalam range bebas, di atas maksimal boleh (tercatat di audit), di bawah minimal hanya bila dicentang "Tidak selesai" (atau tindakan bertanda "harga boleh di bawah standar") dengan alasan wajib. Tindakan bertarif terkunci tidak bisa diubah. Potongan harga lain hanya lewat diskon Kasir.',
                'Biaya admin ditagih di setiap tagihan pemeriksaan yang ada tindakannya (bukan penjualan langsung, tindakan Rp0/garansi, atau cicilan); pasien baru ditambah biaya pendaftaran sekali. Keduanya tidak masuk bagi hasil.',
                'Tindakan yang dikerjakan dalam beberapa kedatangan ditagih penuh di kedatangan pertama (sisa = piutang, fee dihitung penuh saat itu). Kedatangan berikutnya memakai "Lanjutan perawatan" Rp0 tanpa fee dan tanpa biaya admin.',
                'Tindakan "Garansi perawatan" bertarif Rp0 terkunci, tanpa bagi hasil dokter dan fee asisten. Tagihan kunjungan bertotal Rp0 langsung lunas dengan kwitansi Rp0.',
                'Bagi hasil dokter dihitung saat tindakan dikirim ke kasir (tidak menunggu lunas), dari harga setelah diskon dikurangi biaya modal, bahan resep, dan lab. Kenaikan/penurunan harga tercatat di jejak audit.',
                'Uang duduk dokter per shift hadir (ditandai Owner di Jadwal): kotor tindakan shift di bawah ambang → uang duduk dan fee shift itu 0; sama/lebih → fee %.',
                'Bahan resep tindakan memotong stok tiap genap 1 satuan; pecahan disimpan sebagai saldo pemakaian.',
                'Jam kerja diatur per cabang per hari (bisa dua sesi dengan istirahat). Janji di luar jam kerja hanya diberi peringatan, tidak ditolak.',
            ],
        ],
    ];

    public const CHANGELOG = [
        [
            'date' => '15 Desember 2026',
            'changes' => [
                'Pasien yang datang lagi dengan sisa tagihan lama kini diingatkan di Antrean, Pemeriksaan, dan Kasir (tombol "Lunasi sisa"). Tindakan baru "Lanjutan perawatan" Rp0 untuk kedatangan kedua, tanpa biaya admin dan tanpa fee, agar tindakan tidak tertagih dua kali.',
                'Edit transaksi (khusus Owner): bila pembayaran kurang dari total, sisanya bisa langsung dijadikan piutang lengkap dengan jatuh tempo & catatan. Tagihan yang sudah menjadi piutang juga bisa diedit.',
                'Kasir (khusus Owner): tombol "Edit transaksi" pada tagihan lunas (termasuk tab Riwayat) untuk mengoreksi harga/jumlah rincian, menambah/menghapus tindakan atau obat/barang, mengganti asisten, mengubah diskon, serta metode, nominal, dan tanggal pembayaran. Stok, bagi hasil/gaji, laporan, dan nominal kwitansi ikut berubah; bila gaji bulan itu sudah dicatat ke Pengeluaran muncul pengingat untuk mencatat ulang.',
                'Resep: daftar obat dari stok sekarang juga muncul di Mode edit (tagihan sudah dikirim ke kasir, belum dibayar). Jumlah obat dikalikan harga, dan resep yang diubah tersimpan sebagai versi baru rekam medis.',
                'Khusus Owner: obat resep dari stok masih bisa ditambah/diubah/dihapus setelah tagihan dibayar, lewat Simpan koreksi dengan peringatan. Stok dan total tagihan menyesuaikan. Bila ada kurang bayar, tagihan kembali ke Kasir sebagai bayar sebagian; bila ada kelebihan bayar, nilainya dicatat di audit untuk dikembalikan ke pasien.',
            ],
        ],
        [
            'date' => '14 Desember 2026',
            'changes' => [
                'Tombol "Ganti dokter" di Antrean dan di detail tagihan Kasir untuk memperbaiki salah pilih dokter. Kunjungan, rekam medis (versi baru), tindakan di tagihan, bagi hasil/gaji, dan janji kontrol ikut pindah ke dokter yang benar. Sebelum pasien diperiksa, Admin juga bisa mengganti; setelah diperiksa khusus Owner. Bila gaji bulan itu sudah dicatat ke Pengeluaran, muncul pengingat untuk mencatat ulang dari menu Gaji.',
            ],
        ],
        [
            'date' => '10 Desember 2026',
            'changes' => [
                'Stok: membatalkan atau mengurangi pembelian kini ikut mengeluarkan harganya dari HPP rata-rata. Bila stok jadi habis, HPP kembali 0, sehingga opname sesudahnya tidak lagi memunculkan nilai persediaan dari pembelian yang sudah batal. Baris "Batal pembelian" di Kartu stok tidak lagi tampil sebelum pembeliannya. Data lama dikoreksi otomatis saat Update database. Kolom Saldo dan Oleh di Kartu stok dirapikan.',
                'Master barang: tombol "Hapus" di tiap barang. Barang yang sudah dipakai (stok, mutasi, pembelian, tagihan, resep, resep bahan tindakan) tidak bisa dihapus; muncul peringatan berisi tempat pemakaiannya dan saran menonaktifkan barang.',
            ],
        ],
        [
            'date' => '7 Desember 2026',
            'changes' => [
                'Tindakan baru "Garansi perawatan" Rp0 (kategori Pemeriksaan, dipakai untuk semua departemen). Tarifnya terkunci, tanpa bagi hasil dokter, tanpa fee asisten, dan tanpa biaya admin.',
                'Tagihan kunjungan bertotal Rp0 (garansi atau diskon penuh) langsung lunas dengan kwitansi Rp0. Tagihan ini tidak lagi menunggu di Kasir dan tidak menjadi piutang Rp0. Obat/barang yang dibeli pasien garansi tetap ditagih seperti biasa.',
            ],
        ],
        [
            'date' => '6 Desember 2026',
            'changes' => [
                'Kasir: multi alat bayar. Satu pembayaran bisa dibagi ke beberapa metode lewat "+ Tambah alat bayar", mis. Rp100.000 tunai + Rp200.000 QRIS. Kembalian dihitung dari bagian tunai, dan rincian per metode tercetak di kwitansi.',
                'Kasir: tombol "Jadikan piutang" untuk pasien yang pulang belum lunas (bayar sebagian atau Rp0), dengan jatuh tempo dan catatan opsional. Kunjungan langsung selesai dan tagihan langsung pindah ke tab Piutang. Di tab itu piutang diurutkan menurut jatuh tempo, ada penanda "Lewat jatuh tempo", dan jatuh tempo/catatan bisa diubah.',
                'Kasir: kwitansi kini terbit di setiap pembayaran. Cicilan mendapat kwitansi "Pembayaran sebagian" berisi total tagihan, dibayar sebelumnya, dibayar kali ini, dan sisa piutang. Laporan pembayaran menampilkan nomor kwitansi per pembayaran.',
            ],
        ],
        [
            'date' => '5 Desember 2026',
            'changes' => [
                'Impor Excel data pasien lama Cabang Malang (perintah egao:sql-rekam-excel --branch=MLG): No. RM Malang tetap berformat 2A-001 sesuai berkas fisik, tempat & tanggal lahir ikut diisi, pasien diberi penanda Cabang Malang. Pasien yang sudah ada (nama mirip + telp/NIK/tanggal lahir sama) dipakai apa adanya, hanya dilengkapi data kosongnya; pasien 2A-xxx yang diinput manual dengan nomor bergeser disamakan ke No. RM Excel dan dipindah ke Cabang Malang. Semua pasien di Excel dianggap pasien lama (tanpa biaya pendaftaran). Pencarian No. RM menerima "2a-1" → 2A-001.',
                'Slip gaji (khusus Owner) kini memuat riwayat per tindakan: pasien (nama & No. RM), tindakan, dan pembagian fee. Slip dokter menambah kolom Pasien dan Klinik (harga setelah diskon − fee dokter); slip asisten kini merinci tiap tindakan yang didampingi (dokter, dasar, aturan %/nominal, fee). Kertas slip menjadi A4. Di Gaji & bagi hasil, klik baris › "Riwayat per tindakan".',
                'Pengeluaran: kategori "Gaji dan bagi hasil" kini bisa dipilih manual untuk gaji di luar sistem (mis. bulan sebelum aplikasi dipakai). Baris manual bisa diubah/dihapus dan tidak tersentuh saat "Catat ke pengeluaran" di menu Gaji; hanya baris otomatis menu Gaji yang terkunci.',
            ],
        ],
        [
            'date' => '4 Desember 2026',
            'changes' => [
                'Menu baru "Kontrol absen" (grup Operasional, Owner): per tanggal, cabang, dan shift tampil dokter & asisten yang terjadwal dibanding absennya — hadir, terlambat (menit), masih bekerja, belum clock out, belum datang, tidak hadir, dan absen di luar jadwal — plus jam dibayar & perkiraan upah per jam asisten, serta rekap upah asisten bulan berjalan.',
                'Gaji asisten kini per jam mulai Desember 2026 (bulan sebelumnya tetap upah per shift): jam pulang − masuk − lembur, dibulatkan turun ke 30 menit (bisa diubah di Tarif gaji & bagi hasil), × upah per jam per asisten (Gaji › Karyawan) atau tarif umum. Absen tanpa jam memakai jam jadwal (perkiraan). Lembur tetap terpisah. Slip gaji ikut menampilkan "Upah per jam".',
                'Menu baru "Laporan analisa" (grup Manajemen, Owner) berisi grafik: pemasukan per minggu/bulan/tahun model grafik saham (garis Total + tiap cabang saat Semua cabang, sentuh/hover untuk angka), 10 tindakan dengan pemasukan terbesar, pemasukan vs pengeluaran dengan laba kas, komposisi metode pembayaran, pemasukan tindakan per dokter, dan rata-rata pemasukan per kunjungan. Rentang tanggal bebas (maks. 5 tahun) dengan perbandingan ke periode sebelumnya.',
            ],
        ],
        [
            'date' => '3 Desember 2026',
            'changes' => [
                'Hapus pasien: tombol hapus selalu tampil untuk Owner dengan peringatan alasan bila tidak bisa dihapus. Pasien yang baru masuk antrean (belum diperiksa) atau hanya punya janji temu bisa dihapus setelah konfirmasi; antrean, janji temu, dan acara Google Calendar-nya ikut terhapus.',
                'Data pasien: Owner bisa menghapus pasien salah input/dobel lewat ikon tempat sampah, hanya bila pasien belum punya riwayat kunjungan, transaksi, janji temu, rekam medis, order lab, atau riwayat impor.',
                'Posisi stok: tombol "Impor opname" — unggah file hasil Ekspor Excel Posisi stok yang angka stoknya sudah diganti hasil hitung fisik; tampil pratinjau selisih per barang & cabang, lalu diterapkan sebagai penyesuaian opname (tercatat di Kartu stok).',
                'Menu baru "Laporan kunjungan" (grup Manajemen, Owner; bisa dibuka untuk peran lain lewat Hak akses peran) untuk analisis — pasien baru vs lama (dibanding periode sebelumnya), tren 12 bulan dengan proyeksi akhir bulan dan perkiraan bulan depan, jenis kelamin, kelompok umur, pekerjaan, perujuk, tindakan & diagnosis terbanyak, kunjungan per dokter, hari & jam tersibuk, kedatangan janji temu & kontrol, lama tunggu, serta pasien yang lama tidak kembali. Bisa diekspor ke Excel (beberapa lembar).',
            ],
        ],
        [
            'date' => '2 Desember 2026',
            'changes' => [
                'Kasir: kwitansi kini punya tombol berikon "Cetak", "PDF" (unduh), dan "Kirim WA". "Kirim WA" membuka chat WhatsApp ke nomor pasien yang tercatat berisi pesan + link unduh kwitansi (berlaku 7 hari, tanpa login, tidak berlaku untuk kwitansi batal).',
                'Kasir: tombol "Hapus transaksi" (khusus Owner) di rincian tagihan untuk menghapus SATU transaksi yang salah (tagihan, pembayaran, kwitansi, kunjungan & rekam medisnya). Stok obat/bahan dikembalikan, backup dibuat otomatis lebih dulu, dan tercatat di jejak audit. Versi terminal: "php artisan egao:hapus-transaksi" (tanpa --hapus hanya menampilkan ringkasan).',
                'Slip gaji khusus Owner: menu "Slip gaji saya" di profil dihapus dan dokter/karyawan tidak bisa membuka slip di aplikasi. Owner mencetak slip dari Gaji & bagi hasil lalu mengirimkannya.',
            ],
        ],
        [
            'date' => '1 Desember 2026',
            'changes' => [
                'Tindakan & tarif diganti sesuai Daftar Harga Perawatan Egao (sama untuk Batu dan Malang): 75 tindakan dalam 7 kategori (Pemeriksaan, Pedodonsia, Periodonsia, Konservasi, Prosthodonsia, Bedah Mulut, Orthodonsia). Tindakan yang tidak ada di daftar dinonaktifkan; riwayat tagihan tetap utuh.',
                'Obat & barang jual dari daftar harga (antibiotik, analgesik, obat kumur, Tooth Mouse, floss, odol anak, dll.) ditambahkan ke Stok dengan harga jual; stok awal 0 dan perlu diisi lewat pembelian.',
                'Impor Excel rekam medis lama Cabang Batu lewat satu file SQL (perintah egao:sql-rekam-excel): pasien baru ditambahkan, telp/NIK/alamat yang kosong dilengkapi (data terisi & nama tidak diubah), No. RM lama MR0000xx diganti sesuai Excel, No. RM bentrok diberi nomor berikutnya. Tanggal kunjungan lama tampil di detail pasien sebagai "Kunjungan lama" (tanpa tindakan/tagihan, tidak masuk laporan).',
                'Data pasien diberi penanda cabang asal (Batu/Malang): label di daftar & detail, filter "Pasien Batu/Malang", dan pilihan "Cabang pasien" di form (otomatis cabang aktif, bisa diubah). Pasien lama ditandai dari kunjungan pertama, sisanya Batu. Hanya penanda: semua cabang tetap bisa mencari dan melayani pasien mana pun.',
            ],
        ],
        [
            'date' => '28 November 2026',
            'changes' => [
                'Kasir: tombol "Edit" di tab Menunggu pembayaran membuka pemeriksaan pasien langsung dalam Mode edit (ubah tindakan, harga, barang, diskon). Hanya untuk tagihan kunjungan yang belum dibayar sama sekali dan pengguna yang berhak.',
                'Admin/Asisten bisa memeriksa pasien seperti dokter (tindakan, harga, odontogram, diagnosis, resep, diskon) bila Owner mencentang Rekam medis › Edit di Hak akses peran; mengubah harga butuh centang Keuangan juga. Bawaan tetap hanya baca. Bagi hasil tetap milik dokter kunjungan; penginput tercatat di audit.',
                'Kwitansi: kolom Petugas kini berisi nama pengguna yang mencetak kwitansi (sebelumnya penerima pembayaran terakhir).',
                'Kasir: tab baru "Riwayat" untuk mencari tagihan lunas di tanggal mana pun (nama, No. RM, nomor kwitansi) dan mencetak ulang kwitansinya.',
                'Nomor WhatsApp kini per cabang (Pengaturan › Klinik & cabang › Ubah) dan tampil di kwitansi cabang tersebut. WA di tab Aplikasi hanya cadangan bila WA cabang kosong.',
            ],
        ],
        [
            'date' => '27 November 2026',
            'changes' => [
                'Asisten pendamping boleh 2 per kunjungan (satu kotak pilihan dengan centang, maksimal 2); masing-masing asisten mendapat fee asisten penuh.',
                'Asisten pendamping kini dipilih saat tindakan (Pemeriksaan › Tindakan & tagihan) oleh dokter pemeriksa/Owner; pilihan hanya asisten cabang kunjungan (cabang utama atau berjadwal di cabang itu). Bisa diubah selama tagihan belum dibayar. Kasir hanya menampilkan nama asisten.',
                'Biaya admin Rp5.000 kini ditagih di setiap transaksi tindakan (sebelumnya sekali per pasien). Pasien baru ditambah biaya pendaftaran & kartu Rp5.000 sekali (kunjungan pertama total Rp10.000). Semua pasien yang sudah ada, termasuk impor Assist.id, dianggap pasien lama. Penjualan langsung, tindakan Rp0 (garansi), dan cicilan tidak kena biaya admin. Nominal keduanya diatur di Tarif gaji & bagi hasil.',
                'Tampilan tablet (lebar 768–1279 px): ukuran huruf dasar diperkecil agar tabel dan form tidak terpotong.',
                'Buku manual PDF per peran: unduh di Tentang aplikasi › Panduan & FAQ (Owner melihat semua manual dan bisa mengunggah/mengganti filenya; peran lain hanya manual perannya).',
                'Ubah kata sandi sendiri: menu profil kanan atas (atau menu ☰ di ponsel) › "Ubah kata sandi", wajib memasukkan kata sandi lama; tercatat di audit.',
                'Master user: daftar akun login (username, kata sandi, peran, cabang) pindah dari tab Pengaturan menjadi menu sendiri di grup Master data, khusus Owner.',
            ],
        ],
        [
            'date' => '26 November 2026',
            'changes' => [
                'Mode lihat / Mode edit tagihan: setelah dikirim ke kasir dan selama belum ada pembayaran, Dokter pemeriksa/Owner bisa menekan "✎ Edit" untuk mengubah tindakan, harga, barang, dan diskon langsung (tagihan tetap di Kasir, tercatat di audit).',
                'Tindakan & tagihan di Pemeriksaan kini seperti nota penjualan: gigi, jumlah, dan harga diketik langsung di tiap baris; "+ Tambah baris" untuk menambah tindakan.',
                'Tindakan bertarif range kini wajib diisi harganya manual oleh Dokter/Owner saat Pemeriksaan (tidak terisi otomatis). Draf boleh disimpan dulu; kirim ke kasir ditolak selama ada harga yang belum diisi.',
                'Pricelist 2024 diterapkan: Konsultasi Rp35.000, Cabut anak Rp200.000, Tambal anak Rp150.000–200.000, Scaling Rp200.000, Tambal gigi Rp250.000–500.000, PSA tunggal Rp250.000, PSA ganda (2-3 akar) Rp350.000; tindakan baru: Tambal + Cal LC, PSA 4-5 akar, PSA >5 akar, dan Pulpektomi/Pulpotomi anak (devitalisasi, preparasi, sterilisasi, pengisian).',
                'Kartu baru "Lain-lain" di halaman Periksa (di bawah Resep) untuk menjual barang selain obat, mis. odol atau sikat gigi. Barang diambil dari stok cabang, ikut ditagihkan ke kasir, stok berkurang saat lunas, tidak tercatat di rekam medis, dan tidak dihitung dalam bagi hasil. Kategori stok baru: "Barang jual".',
                'Tombol hamburger (☰) di kiri atas: di layar lebar menyembunyikan/menampilkan sidebar agar konten lebih lega (pilihan diingat di browser); di layar sempit membuka menu yang sama dengan sidebar. Bar bawah dan tombol "Lainnya" dihapus.',
                'Setelah masuk, halaman terakhir yang teringat hanya dibuka bila peran aktif boleh membukanya; selain itu langsung ke Dashboard (tidak lagi muncul 403).',
            ],
        ],
        [
            'date' => '25 November 2026',
            'changes' => [
                'Absensi satu tombol: Check in lalu Clock out tanpa memilih nama, tanggal, shift, atau cabang; tombolnya ada di header atas semua halaman. Cabang dideteksi dari lokasi terdekat, shift dari jam.',
                'Peran dirapikan menjadi 3: Owner / Administrator, Admin / Asisten (Admin dan Asisten digabung), dan Dokter. Admin/Asisten kini hanya membuka menu operasional (tanpa Laporan, Pengeluaran, Gaji, Master data); rekap & koreksi Absensi khusus Owner. Admin/Asisten tidak memeriksa pasien (rekam medis hanya baca) tetapi melihat omzet hari ini di Dashboard.',
                'Tab baru Pengaturan › Absensi: radius lokasi (bawaan 25 m), batas akurasi GPS, dan Mode uji (tanpa cek lokasi & jam). Radius tidak lagi diisi per cabang; koordinat tetap di Master › Cabang.',
                'Stok jadi grup menu sendiri "Manajemen stok": Posisi stok (baru), Kartu stok (gabungan Mutasi stok: semua mutasi, atau saldo berjalan bila satu barang dipilih), Pembelian & opname, dan Laporan jual-beli. Admin/Asisten hanya melihat posisi & kartu stok tanpa harga; pembelian, opname, dan laporan jual-beli khusus Owner.',
            ],
        ],
        [
            'date' => '24 November 2026',
            'changes' => [
                'Janji temu: tombol "Ubah" menjadi "Jadwal ulang". Jadwal ulang bisa pindah cabang, wajib alasan, riwayatnya tersimpan, dan bisa dipakai pada janji Batal/Tidak datang. Batal/Tidak datang bisa diberi alasan. Form janji punya tautan "Daftarkan pasien baru".',
                'Antrean: tombol "Alihkan" mengalihkan pasien yang menunggu ke cabang/hari lain menjadi janji temu.',
                'Diskon pindah ke dokter di halaman pemeriksaan (batas % diatur di Pengaturan › Aplikasi). Admin/Asisten di Kasir tidak lagi bisa memberi diskon; Owner tetap bisa.',
                'Tarif tindakan bisa berupa range (min–maks). Di Pemeriksaan, dokter bebas memilih harga di dalam range; di bawah minimal hanya dengan centang "Tidak selesai" + alasan.',
                'Jadwal dokter: seret sel ke dokter lain untuk tukar jadwal satu hari (janji temu bisa ikut ditukar). Tab baru "Asisten": jadwal rutin asisten dan centang hadir Shift Pagi/Sore.',
                'Menu baru Absensi: absen masuk/pulang per shift berbasis lokasi cabang untuk dokter & asisten, rekap bulanan, dan koreksi oleh Owner. Titik lokasi & radius diatur di Pengaturan › Cabang.',
                'Gaji asisten: upah per shift hadir (Pagi Rp15.000, Sore Rp20.000; bisa per asisten), lembur Rp5.000/jam dari absen pulang, ditambah fee 2%/nominal tindakan.',
                'Aturan Owner bagi hasil & gaji: fee dokter dan asisten dihitung dari tindakan menurut tanggal kunjungan (tidak lagi menunggu lunas), dari harga setelah diskon, dipotong biaya modal, bahan resep, dan lab. Perhitungan ulang bulan lama bisa berbeda dari slip yang sudah dibayar.',
                'Uang duduk dokter per shift: tandai hadir Shift 1/2 di Jadwal dokter; kotor shift < Rp100.000 → uang duduk Rp40.000 (fee shift itu 0), selain itu fee %.',
                'Master data › Tindakan: resep bahan per tindakan (takaran pecahan, stok otomatis), tarif terkunci (mis. Analisis kasus), harga boleh di bawah standar dengan alasan (mis. cabut tidak selesai), dan fee asisten nominal (mis. pasang behel/gigi palsu Rp8.000).',
                'Kasir: biaya admin & kartu Rp5.000 otomatis sekali per pasien; tab Piutang untuk tagihan cicilan/belum lunas; total piutang di Laporan. Stok: margin dan saran harga jual obat/produk.',
                'Rekam medis › Pemeriksaan dirapikan: konfirmasi alergi dan tindakan Rp0 kini satu jendela "Periksa sebelum kirim"; bar bawah menampilkan kelengkapan (keluhan, diagnosis, tindakan, alergi, resep) dan tanda "belum disimpan", dengan konfirmasi bila meninggalkan halaman; tekanan darah divalidasi (mis. 120/80); info alergi dan daftar temuan tidak lagi tampil dobel; obat di kartu tagihan diringkas satu baris. Diperbaiki: kolom gigi di "+ Tambah tindakan" kini terisi gigi yang dipilih di peta gigi.',
                'Rekam medis › Pemeriksaan lebih cepat: klik kondisi di panel gigi langsung mencatat temuan; temuan menyarankan diagnosis ICD-10 (Kalkulus K03.6, Karies K02.9, Gigi hilang K08.1, Impaksi K01.1, Sisa akar K08.3, Goyang K05.3); saran tindakan memakai nomor gigi temuan bila hanya satu gigi; evaluasi ulang dipilih lewat tombol.',
            ],
        ],
        [
            'date' => '23 November 2026',
            'changes' => [
                'Jadwal dokter › Libur / izin dengan dokter pengganti: tombol Simpan tidak lagi gagal diam-diam karena sisa isian cabang/jam yang tersembunyi; bila masih ada kesalahan, pesannya tampil di dalam jendela.',
                'Jadwal dokter dengan dua sesi sehari (mis. Jumat 10.00–13.00 dan 17.00–20.00) kini tampil lengkap di Jadwal dokter, Dashboard, Antrean, dan Janji temu; sebelumnya hanya sesi pertama.',
                'Rekam medis › Pemeriksaan: tagihan dikelompokkan Tindakan / Obat dan item baru disorot; Resep jadi kartu sendiri (cari obat dengan mengetik, label stok, tombol aturan pakai 3×1/2×1/1×1 & sesudah/sebelum makan, jumlah dihitung dari lama hari); saran tindakan dari diagnosis ICD-10 (sekali klik); konfirmasi bila ada tindakan bertarif Rp0. Diperbaiki: obat di tagihan tidak lagi muncul sebagai "Tindakan Rp0" saat kunjungan dibuka lagi.',
                'Rekam medis › Tindakan & tagihan: pilih tindakan dengan mengetik nama atau kode (daftar tersaring otomatis, bisa pakai ↑ ↓ Enter), tidak perlu menggulir daftar panjang.',
                'Data dokter: tombol Hapus untuk dokter yang belum pernah punya transaksi (kunjungan, rekam medis, tagihan, janji temu, order lab, gaji); dokter yang sudah punya data tetap hanya bisa dinonaktifkan. Dokter nonaktif ditolak di server saat dijadwalkan atau dipilih sebagai pengganti.',
                'Jadwal dokter: kisi mingguan dikelompokkan per cabang — Batu di atas, dokter yang praktik di dua cabang di tengah, Malang di bawah. Dokter tanpa jadwal tetap di blok cabang utamanya, di bagian bawah.',
                'Peran baru Asisten dan Pengaturan › Hak akses peran (Owner): atur per menu untuk Admin, Asisten, dan Dokter apakah boleh Lihat, Edit, dan melihat angka Keuangan (bila tidak, rupiah tampil Rp•••). Bawaan sama dengan sebelumnya; Owner selalu akses penuh. Izin dicek di server dan perubahan tercatat di jejak audit.',
                'Master data › Tindakan & tarif kini punya kolom cari (kode, nama, kategori) dan halaman (25 tindakan per halaman).',
                'Logo baru Egao Dental Care 2024 dipasang di sidebar, halaman masuk, ikon aplikasi (PWA/favicon), dan logo bawaan kwitansi. Warna aksen hijau & kuning disesuaikan dengan logo.',
                'Pengaturan kini hanya berisi pengaturan program (Klinik & cabang, Aplikasi, SATUSEHAT, Google Calendar, Pengguna & peran, Jejak audit). Tindakan & tarif, Kategori pengeluaran, dan Tarif gaji & bagi hasil (baru, khusus Owner) dibuka dari menu Master data. Menu Pengaturan tidak lagi tampil untuk Admin.',
                'Fee bertahap gigi palsu & behel (Owner, di Tindakan & tarif): dasar fee bisa ikut pembayaran tindakan tahap awal pasien (mis. Insersi ← Cetak, Pasang behel ← Cetak behel) dan biaya lab pasien dipotong saat tindakan akhir lunas. Rincian gaji & slip menampilkan "+ tahap awal (cetak/DP)".',
            ],
        ],
        [
            'date' => '21 November 2026',
            'changes' => [
                'Menu baru "Master data" di sidebar (bisa dibuka/tutup): Data pasien, Data dokter, Master barang, Tindakan & tarif, dan Kategori pengeluaran dikumpulkan dalam satu grup.',
                'Pengaturan › Tindakan & tarif: tombol "Impor Excel" (Owner & Admin) untuk memasukkan daftar tindakan dari Excel (mis. Data Prosedur.xlsx Assist.id) ke semua cabang atau satu cabang. Nama yang sudah ada hanya diperbarui tarifnya; yang baru dibuat dengan kode otomatis.',
                'Reset darurat kata sandi di halaman login (khusus admin): tekan Alt+F7 untuk menyingkap kolom PIN; PIN benar mereset kata sandi akun (sesuai username yang diketik) menjadi "password". Fitur mati bila LOGIN_RESET_PIN di .env kosong; setiap percobaan dicatat di jejak audit.',
            ],
        ],
        [
            'date' => '20 November 2026',
            'changes' => [
                'Integrasi Google Calendar: aplikasi membuat kalender Egao per dokter + kalender Owner dan mengirim undangan otomatis; janji temu masuk ke sana, ikut berubah/terhapus saat janji diubah/dibatalkan (Pengaturan › Google Calendar).',
                'Data dokter: kolom Email Google Calendar.',
                'Rekam medis: Dokter & Owner bisa menaikkan harga tindakan (minimal harga standar); bagi hasil ikut harga baru.',
                'Jam kerja per cabang (Pengaturan › Klinik & cabang) dengan peringatan di Janji Temu bila janji di luar jam kerja.',
                'Data pasien: No. RM berformat huruf awal nama + nomor (A-021), kolom tempat lahir, tanggal lahir & telepon boleh kosong.',
                'Impor 1.347 pasien dari Assist.id (perintah egao:import-pasien, aman dijalankan ulang).',
                'Deploy otomatis Hostinger: push ke GitHub → server menarik kode, lalu backup, migrasi, dan cache diperbarui sendiri (egao:after-deploy).',
            ],
        ],
        [
            'date' => '16 November 2026',
            'changes' => [
                'Integrasi SATUSEHAT tahap 1: Pengaturan › SATUSEHAT (kredensial per cabang, Sandbox/Production, tes koneksi), pengiriman otomatis kunjungan + diagnosis ICD-10, daftar status & kirim ulang.',
                'Data dokter: kolom NIK (untuk SATUSEHAT).',
            ],
        ],
        [
            'date' => '12 November 2026',
            'changes' => [
                'Modul Antrean, Data pasien, Kasir + kwitansi PDF, Jadwal dokter, Laporan + ekspor Excel, Pengeluaran, Gaji & bagi hasil, dan Pengaturan.',
                'Pengaturan Aplikasi untuk Owner: identitas & logo, kwitansi, metode bayar, batas diskon Admin, batas idle sesi, pemeliharaan database.',
                'Halaman Tentang aplikasi.',
                'Masuk dengan username; modul Rekam medis dan Data dokter.',
                'Antrean disederhanakan menjadi 3 tab: Menunggu, Selesai tindakan, Tidak hadir (tanpa langkah Panggil); Admin & Owner bisa mengisi pemeriksaan.',
                'Gaji per peran (Dokter, Asisten, Admin): uang duduk per jam, fee asisten dari tindakan yang didampingi, lembur per jam, biaya modal tindakan & potongan lab sebelum fee dokter, THR & bonus akhir tahun, info target omzet tahunan.',
                'Catatan pasien rujukan dokter gigi luar ("Dirujuk oleh") beserta filternya di Data pasien.',
            ],
        ],
    ];
}
