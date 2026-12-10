{{--
  Maliyat Docs — friendly error page (shared layout)

  Used by the 403 / 404 / 419 / 429 / 500 pages in this folder.

  Deliberately plain HTML with its own few lines of style: no Vite,
  no Vue, no sign-in needed. An error page has to work even when the
  thing that broke is the app itself, so it must not depend on the app
  to draw itself.

  The "Back to Home" button points at "/", which already sends a
  signed-in person to their own dashboard (company or platform admin)
  and anyone else to the login page.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
      dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('code') | {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px; background: #f6f9fb; color: #1f2d3d;
            font-family: system-ui, -apple-system, "Segoe UI", Tahoma, "Cairo", sans-serif;
        }
        .card {
            width: 100%; max-width: 460px; text-align: center; background: #fff;
            border: 1px solid #e3eaf0; border-radius: 16px; padding: 40px 28px;
            box-shadow: 0 6px 24px rgba(15, 40, 70, .06);
        }
        .brand { font-weight: 600; color: #1D9E75; margin-bottom: 20px; font-size: 18px; }
        .code { font-size: 56px; font-weight: 700; line-height: 1; color: #1e4fa3; margin: 0 0 12px; }
        h1 { font-size: 20px; margin: 0 0 10px; }
        p { margin: 0 0 24px; color: #5b6b7b; line-height: 1.6; }
        a.home {
            display: inline-block; background: #2563eb; color: #fff; text-decoration: none;
            padding: 12px 26px; border-radius: 999px; font-weight: 600;
        }
        a.home:hover { background: #1e4fa3; }
        @media (prefers-color-scheme: dark) {
            body { background: #0f1720; color: #e6edf3; }
            .card { background: #16212c; border-color: #243241; box-shadow: none; }
            p { color: #9fb0c0; }
            .code { color: #6ea0ff; }
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">{{ config('app.name') }}</div>
        <div class="code">@yield('code')</div>
        <h1>@yield('title')</h1>
        <p>@yield('message')</p>
        <a class="home" href="{{ url('/') }}">{{ __('errors.back_home') }}</a>
    </main>
</body>
</html>
