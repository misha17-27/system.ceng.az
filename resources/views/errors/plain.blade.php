{{-- The usual layout asks the database who is signed in, and the database may be what has failed. --}}
<!doctype html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title')</title>
<link rel="icon" type="image/png" href="{{ asset('img/icon.png') }}">
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body>
<main>
<div class="empty"><h1>@yield('title')</h1><p>@yield('advice')</p><a class="btn" href="{{ url('/') }}">Yenidən yoxla</a></div>
</main>
</body>
</html>
