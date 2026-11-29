<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Giriş · Demirtaş Yapı Market</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-stone-900 flex items-center justify-center p-4">
<form method="POST" action="{{ url('/login') }}" class="card w-full max-w-sm p-6 space-y-4">
    @csrf
    <div>
        <div class="text-lg font-bold">Demirtaş Yapı Market</div>
        <div class="text-sm text-stone-500">Ön muhasebe, stok ve saha satış</div>
    </div>
    @if ($errors->any())<div class="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800">{{ $errors->first() }}</div>@endif
    <div><label class="label" for="email">E-posta</label><input class="input" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"></div>
    <div><label class="label" for="password">Parola</label><input class="input" id="password" name="password" type="password" required autocomplete="current-password"></div>
    <label class="flex items-center gap-2 text-sm text-stone-600"><input type="checkbox" name="remember"> Beni hatırla</label>
    <button class="btn-primary w-full justify-center">Giriş yap</button>
</form>
</body>
</html>
