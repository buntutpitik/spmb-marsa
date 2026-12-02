<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kebijakan Privasi - SPMB MARSA</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#f8fafc;color:#334155;font:16px/1.75 system-ui,sans-serif}header{background:#fff;border-bottom:1px solid #e2e8f0}nav{max-width:960px;margin:auto;padding:18px 24px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}a{color:#2563eb;text-decoration:none}a:hover{text-decoration:underline}main{max-width:960px;margin:32px auto;padding:0 16px}article{background:#fff;border:1px solid #e2e8f0;border-radius:20px;padding:clamp(20px,5vw,48px)}h1{font-size:clamp(28px,5vw,40px);line-height:1.2;color:#0f172a;margin:0 0 12px}h2{font-size:21px;color:#0f172a;margin:30px 0 10px}p,ul{margin:10px 0}li{margin:6px 0}.muted{color:#64748b;font-size:14px}.contact{background:#f1f5f9;padding:20px;border-radius:12px;overflow-wrap:anywhere}footer{text-align:center;padding:24px;color:#64748b;font-size:14px}
    </style>
</head>
<body>
<header><nav><strong>SPMB {{ $school?->name ?: 'SMK Ma' . chr(39) . 'arif 9 Kebumen' }}</strong><a href="{{ route('home') }}">Kembali ke Beranda</a></nav></header>
<main>
<article>
    <h1>Kebijakan Privasi</h1>
    <p class="muted">Sistem Penerimaan Murid Baru (SPMB MARSA)</p>
    <p>Kebijakan ini menjelaskan bagaimana {{ $school?->name ?: 'SMK Ma' . chr(39) . 'arif 9 Kebumen' }} mengumpulkan, menggunakan, menyimpan, dan melindungi data pribadi dalam penyelenggaraan penerimaan murid baru.</p>
    <h2>1. Data yang Dikumpulkan</h2>
    <p>Data yang diproses dapat mencakup identitas calon murid, informasi kelahiran, alamat, nomor kontak, asal sekolah, pilihan program pendidikan, data orang tua atau wali, dokumen pendukung, serta informasi administrasi dan pembayaran daftar ulang. Sistem juga dapat mencatat informasi teknis dan aktivitas yang diperlukan untuk keamanan serta operasional layanan.</p>
    <h2>2. Tujuan Penggunaan Data</h2>
    <ul><li>Memproses pendaftaran dan verifikasi calon murid.</li><li>Mengelola seleksi, penerimaan, daftar ulang, dan pembayaran.</li><li>Menyampaikan informasi terkait proses penerimaan murid baru.</li><li>Memenuhi kebutuhan administrasi, pelaporan, keamanan, dan kewajiban hukum sekolah.</li></ul>
    <h2>3. Penggunaan WhatsApp</h2>
    <p>Apabila layanan notifikasi WhatsApp diaktifkan, sekolah dapat menggunakan WhatsApp Business Platform atau WhatsApp Cloud API dari Meta untuk menyampaikan informasi pendaftaran, hasil penerimaan, daftar ulang, dan pembayaran kepada nomor yang diberikan. Nomor tujuan, isi notifikasi yang diperlukan, identitas pesan, dan status pengiriman dapat diproses untuk menyediakan layanan tersebut.</p>
    <p>Pemrosesan oleh WhatsApp dan Meta juga tunduk pada kebijakan privasi serta ketentuan layanan masing-masing. Pengguna dapat menghubungi panitia untuk menyampaikan preferensi komunikasi atau meminta penghentian notifikasi WhatsApp.</p>
    <h2>4. Pengungkapan Data kepada Pihak Lain</h2>
    <p>Data dapat diakses oleh petugas sekolah yang berwenang dan diproses oleh penyedia layanan teknis, termasuk hosting dan layanan komunikasi, sejauh diperlukan untuk operasional SPMB. Data juga dapat disampaikan kepada pihak berwenang apabila diperlukan berdasarkan ketentuan hukum yang berlaku.</p>
    <h2>5. Keamanan Data</h2>
    <p>Sekolah menerapkan langkah pengamanan yang sesuai dengan kebutuhan sistem, termasuk pembatasan akses berdasarkan kewenangan pengguna. Tidak ada sistem elektronik yang dapat menjamin keamanan mutlak. Pengguna diharapkan menjaga kerahasiaan informasi akses dan melaporkan dugaan penyalahgunaan kepada panitia.</p>
    <h2>6. Data Pribadi Anak</h2>
    <p>Orang tua atau wali berperan dalam pemberian persetujuan yang diperlukan untuk pemrosesan data pribadi calon murid yang masih anak. Data tersebut diproses untuk kepentingan penerimaan murid dan administrasi pendidikan sesuai ketentuan yang berlaku.</p>
    <h2>7. Penyimpanan Data</h2>
    <p>Data disimpan selama diperlukan untuk tujuan penerimaan murid, administrasi pendidikan, pencatatan keuangan, penyelesaian kewajiban, dan pemenuhan ketentuan hukum. Masa penyimpanan dapat berbeda sesuai jenis data dan tujuan pemrosesan.</p>
    <h2>8. Hak Pengguna dan Penghapusan Data</h2>
    <p>Pengguna atau orang tua dan wali yang berwenang dapat mengajukan permohonan akses, koreksi, pembatasan pemrosesan, penarikan persetujuan, atau penghapusan data pribadi sesuai ketentuan yang berlaku.</p>
    <p>Permohonan diajukan melalui kontak resmi panitia SPMB. Panitia akan melakukan verifikasi identitas dan kewenangan pemohon serta meninjau permohonan berdasarkan tujuan pemrosesan dan kewajiban hukum. Data yang memenuhi syarat dapat dihapus atau dianonimkan oleh petugas berwenang.</p>
    <h2>9. Perubahan Kebijakan</h2>
    <p>Kebijakan privasi dapat diperbarui sesuai perubahan layanan, praktik pengelolaan data, dan ketentuan hukum. Versi terbaru tersedia pada halaman ini.</p>
    <h2>10. Kontak dan Permohonan Data</h2>
    <div class="contact">
        <strong>{{ $school?->name ?: 'SMK Ma' . chr(39) . 'arif 9 Kebumen' }}</strong>
        <p>Panitia SPMB MARSA</p>
        @if ($school?->address)<p>Alamat: {{ $school->address }}</p>@endif
        @if ($school?->email)<p>Email: {{ $school->email }}</p>@endif
        @if ($school?->phone)<p>Telepon: {{ $school->phone }}</p>@endif
        @if ($school?->whatsapp)<p>WhatsApp: {{ $school->whatsapp }}</p>@endif
        <p>Permohonan terkait data pribadi dapat disampaikan kepada panitia melalui kontak resmi sekolah atau secara langsung di sekolah.</p>
    </div>
</article>
</main>
<footer>SPMB MARSA - Kebijakan Privasi</footer>
</body>
</html>
