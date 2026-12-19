<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Masuk · {{ config('app.name') }}</title>
    @include('layouts.assets')
</head>
<body class="login-body" style="--login-background-image: url('{{ asset('assets/pt-sanoh-factory.png') }}');">
    @yield('content')
</body>
</html>
