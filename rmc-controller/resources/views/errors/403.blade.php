<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <title>Akses terbatas · RMC Control</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <main class="container py-5">
        <div class="card p-5 mx-auto" style="max-width: 640px">
            <div class="eyebrow mb-3">403 · Akses terbatas</div>
            <h1 class="h4">Anda tidak memiliki izin untuk halaman ini.</h1>
            <p class="text-secondary">Gunakan akun dengan role yang sesuai atau hubungi Admin.</p>
            <a href="{{ route('dashboard') }}" class="btn btn-primary align-self-start">Kembali ke dashboard</a>
        </div>
    </main>
</body>
</html>
