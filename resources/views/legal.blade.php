<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · ROTEH APP</title>
    <style>
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Noto Sans Khmer", Roboto, sans-serif;
               background: #F5F7F5; color: #1A1A1A; line-height: 1.65; }
        main { max-width: 760px; margin: 0 auto; padding: 24px 16px 48px; }
        nav { font-size: 14px; margin-bottom: 8px; }
        article { background: #fff; border-radius: 16px; padding: 8px 22px 22px; box-shadow: 0 2px 10px rgba(0,0,0,.05); }
        h1 { color: #00B14F; font-size: 24px; line-height: 1.3; margin: 24px 0 4px; }
        h2 { font-size: 18px; margin: 26px 0 8px; }
        hr { border: 0; border-top: 1px solid #E3E7E3; margin: 36px 0 8px; }
        ul { padding-left: 22px; }
        a { color: #00B14F; }
    </style>
</head>
<body>
<main>
    <nav><a href="{{ route('account.delete') }}">Delete account · លុបគណនី</a></nav>
    <article>{!! $html !!}</article>
</main>
</body>
</html>
