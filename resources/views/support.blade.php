<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Bantuan - SAM</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        
        :root {
            --bg-primary: #0f0f11;
            --bg-secondary: #18181b;
            --bg-tertiary: #27272a;
            --text-primary: #fafafa;
            --text-secondary: #a1a1aa;
            --text-muted: #71717a;
            --accent: #f59e0b;
            --accent-hover: #d97706;
            --accent-light: #fbbf24;
            --border: #27272a;
            --font-sans: ui-sans-serif, system-ui, sans-serif, "Apple Color Emoji", "Segoe UI Emoji";
            --font-mono: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Monaco, Consolas, monospace;
        }

        @media (prefers-color-scheme: light) {
            :root {
                --bg-primary: #ffffff;
                --bg-secondary: #f4f4f5;
                --bg-tertiary: #e4e4e7;
                --text-primary: #18181b;
                --text-secondary: #52525b;
                --text-muted: #a1a1aa;
                --border: #e4e4e7;
            }
        }

        html { 
            font-family: var(--font-sans); 
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
        }
        
        body {
            background: var(--bg-primary);
            color: var(--text-primary);
            min-height: 100vh;
            padding: 2rem 1rem;
        }

        .container {
            max-width: 48rem;
            margin: 0 auto;
            background: var(--bg-primary);
        }

        h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
            letter-spacing: -0.025em;
        }

        .last-updated {
            font-size: 0.875rem;
            color: var(--text-muted);
            margin-bottom: 2rem;
            font-family: var(--font-mono);
        }

        h2 {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--accent);
            margin-top: 2.5rem;
            margin-bottom: 1rem;
            padding-bottom: 0.5rem;
            border-bottom: 1px solid var(--border);
        }

        h3 {
            font-size: 1.125rem;
            font-weight: 600;
            color: var(--text-primary);
            margin-top: 1.5rem;
            margin-bottom: 0.75rem;
        }

        p {
            margin-bottom: 1rem;
            color: var(--text-secondary);
        }

        ul {
            margin-bottom: 1.5rem;
            padding-left: 1.5rem;
            color: var(--text-secondary);
        }

        li {
            margin-bottom: 0.5rem;
        }

        strong {
            color: var(--text-primary);
            font-weight: 600;
        }

        .faq dt {
            font-weight: 600;
            color: var(--text-primary);
            margin-top: 1.25rem;
        }

        .faq dd {
            margin: 0.25rem 0 0;
            color: var(--text-secondary);
        }

        .divider {
            height: 1px;
            background: var(--border);
            margin: 3rem 0;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .divider::after {
            content: 'ENGLISH';
            background: var(--bg-primary);
            padding: 0 1rem;
            color: var(--text-muted);
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.1em;
        }

        .contact-box {
            background: var(--bg-secondary);
            border: 1px solid var(--border);
            padding: 1.5rem;
            border-radius: 0.75rem;
            margin-top: 2rem;
        }

        .contact-box p {
            margin-bottom: 0;
        }

        a {
            color: var(--accent);
            text-decoration: none;
            transition: color 0.15s ease;
        }

        a:hover {
            color: var(--accent-hover);
        }

        /* Responsive adjustments */
        @media (max-width: 640px) {
            h1 { font-size: 1.75rem; }
            h2 { font-size: 1.25rem; }
            .container { padding: 0; }
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>Bantuan SAM</h1>
        <div class="last-updated">SAM (Sales Assistant Mobile) &middot; PT Media Selular Indonesia</div>

        <p><strong>SAM (Sales Assistant Mobile)</strong> membantu tim sales mencatat kunjungan outlet, mendaftarkan outlet baru, dan memantau rencana kunjungan. Akun SAM dibuat oleh perusahaan Anda; tidak ada pendaftaran mandiri, iklan, atau pembelian di dalam aplikasi.</p>

        <div class="contact-box">
            <p><strong>Hubungi Dukungan</strong></p>
            <p>Email: <a href="mailto:irfan@completeselular.com?subject=Bantuan%20SAM">irfan@completeselular.com</a></p>
            <p>Sertakan nama, nomor HP/username akun, versi aplikasi (menu Informasi Aplikasi), dan tangkapan layar masalahnya. Kami membalas pada hari kerja.</p>
        </div>

        <h2>Pertanyaan Umum</h2>
        <dl class="faq">
            <dt>Bagaimana cara mendapatkan akun?</dt>
            <dd>Akun dibuat oleh admin atau atasan Anda di perusahaan. Hubungi admin SAM di kantor Anda bila belum memiliki akun.</dd>

            <dt>Saya lupa kata sandi.</dt>
            <dd>Minta admin SAM di perusahaan Anda untuk mengatur ulang kata sandi, atau kirim email ke alamat di atas.</dd>

            <dt>Check-in ditolak karena di luar radius outlet.</dt>
            <dd>Pastikan GPS aktif dan izin lokasi untuk SAM diizinkan, lalu coba lagi di dekat outlet. Bila lokasi outlet di sistem keliru, laporkan ke admin.</dd>

            <dt>Izin kamera atau lokasi tidak sengaja ditolak.</dt>
            <dd>Buka Pengaturan &rarr; SAM, lalu aktifkan Kamera dan Lokasi. Izin lokasi hanya dipakai saat aplikasi digunakan, tidak di latar belakang.</dd>

            <dt>Bagaimana menghapus akun dan data saya?</dt>
            <dd>Kirim email ke alamat di atas dengan subjek "Permintaan Penghapusan Akun SAM". Rinciannya ada di <a href="{{ url('/privacy-policy') }}">Kebijakan Privasi</a>.</dd>
        </dl>

        <div class="divider"></div>

        <h1>SAM Support</h1>
        <p><strong>SAM (Sales Assistant Mobile)</strong> helps sales teams record outlet visits, register new outlets, and follow visit plans. Accounts are issued by your company; there is no self sign-up, advertising, or in-app purchase.</p>

        <div class="contact-box">
            <p><strong>Contact Support</strong></p>
            <p>Email: <a href="mailto:irfan@completeselular.com?subject=SAM%20Support">irfan@completeselular.com</a></p>
            <p>Include your name, phone number or username, app version, and a screenshot of the issue. We reply on business days.</p>
        </div>

        <p style="margin-top: 2rem;">Account deletion and data handling: see our <a href="{{ url('/privacy-policy') }}">Privacy Policy</a>.</p>
    </div>
</body>
</html>
