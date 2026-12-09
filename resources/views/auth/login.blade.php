<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Masuk Sistem &middot; Pangeran Condet</title>
    <script>
        (function () {
            try {
                var theme = localStorage.getItem('pc-theme');
                if (theme === 'dark' || theme === 'light') {
                    document.documentElement.setAttribute('data-theme', theme);
                }
            } catch (e) {}
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}?v={{ @filemtime(public_path('css/tokens.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/custom-style.css') }}?v={{ @filemtime(public_path('css/custom-style.css')) }}">
</head>
<body>
<main class="login-shell">
    <section class="login-story" aria-label="Sorotan operasional Pangeran Condet">
        <img
            src="{{ asset('images/rengginang-login.jpg') }}"
            alt=""
            aria-hidden="true"
            class="login-story-photo"
        >

        <div class="login-story-brand">
            <img src="{{ asset('images/Logo(masukakal).png') }}" alt="Logo Pangeran Condet" class="login-logo">
            <div>
                <b class="brand">Pangeran Condet</b>
                <small>Sistem Produksi &amp; Inventaris Rengginang</small>
            </div>
        </div>

        <ul class="login-pillars" aria-label="Ringkasan modul">
            <li>
                <b>Bahan baku</b>
                <span>Nota supplier &amp; batas stok minimum</span>
            </li>
            <li>
                <b>Antrean PO</b>
                <span>Urutan otomatis berdasar deadline</span>
            </li>
            <li>
                <b>Pengiriman</b>
                <span>Surat Jalan &amp; bukti serah terima</span>
            </li>
        </ul>
    </section>

    <section class="login-card" aria-labelledby="login-card-title">
        <div class="login-card-head">
            <h1 id="login-card-title">Masuk ke Sistem Inventaris</h1>
        </div>

        @if(session('success'))
            <div class="flash-banner is-success" role="status">
                <span>{{ session('success') }}</span>
            </div>
        @endif

        @if(isset($errors) && $errors->any())
            <div class="flash-banner is-error" role="alert">
                <span>{{ $errors->first() }}</span>
            </div>
        @endif

        <form action="{{ route('login.post') }}" method="POST" id="login-form" class="form-grid">
            @csrf
            <div class="form-field">
                <label class="form-label" for="username">Username atau Email</label>
                <input
                    id="username"
                    type="text"
                    name="username"
                    value="{{ old('username') }}"
                    required
                    autofocus
                    autocomplete="username"
                    placeholder="Masukkan username atau email"
                    class="form-input"
                >
            </div>

            <div class="form-field">
                <label class="form-label" for="password">Kata Sandi</label>
                <div class="login-pw-wrap">
                    <input
                        id="password"
                        type="password"
                        name="password"
                        required
                        autocomplete="current-password"
                        placeholder="Masukkan kata sandi"
                        class="form-input"
                    >
                    <button type="button" class="login-pw-toggle" onclick="togglePasswordVisibility(this)" aria-label="Tampilkan kata sandi" aria-pressed="false" title="Tampilkan kata sandi">
                        <svg class="icon-eye" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                        <svg class="icon-eye-off" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden>
                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-6.5 0-10-7-10-7a18.45 18.45 0 0 1 5.06-5.94"/>
                            <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/>
                            <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                            <line x1="2" y1="2" x2="22" y2="22"/>
                        </svg>
                    </button>
                </div>
            </div>

            <label class="form-check">
                <input type="checkbox" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                <span>Ingat sesi saya di perangkat ini</span>
            </label>

            <button type="submit" id="btn-login-submit" class="btn login-submit">Masuk sistem</button>
        </form>
    </section>
</main>

<script>
    function togglePasswordVisibility(btn) {
        var input = document.getElementById('password');
        if (!input) return;
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.querySelector('.icon-eye').hidden = show;
        btn.querySelector('.icon-eye-off').hidden = !show;
        var label = show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi';
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    }

    (function () {
        var form = document.getElementById('login-form');
        var btn = document.getElementById('btn-login-submit');
        if (!form || !btn) return;
        form.addEventListener('submit', function () {
            btn.disabled = true;
            btn.textContent = 'Memproses...';
        });
    })();
</script>
</body>
</html>
