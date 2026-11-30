{{-- /vitals in a browser, after Laravel's /up page; anything else gets the same vitals as JSON (VitalsController) --}}
@php
    $up = $vitals['database'];
    $checked = \Illuminate\Support\Carbon::parse($vitals['timestamp']);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">

    <title>{{ $vitals['app'] }} · Vitals</title>

    {{-- No external fonts or scripts: the page shows even with a CDN down --}}
    <style>
        :root {
            color-scheme: light dark;
            --background: #f3f4f6;
            --card: #fff;
            --shadow: rgb(107 114 128 / 20%);
            --text: #111827;
            --muted: #6b7280;
            --line: #e5e7eb;
            --ok: #22c55e;
            --fail: #dc2626;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --background: #030712;
                --card: #111827;
                --shadow: rgb(0 0 0 / 50%);
                --text: #f9fafb;
                --muted: #9ca3af;
                --line: #1f2937;
            }
        }

        .ok { --state: var(--ok); }
        .fail { --state: var(--fail); }

        body {
            display: flex;
            align-items: center;
            justify-content: center;
            box-sizing: border-box;
            min-height: 100vh;
            margin: 0;
            padding: 24px;
            background: var(--background);
            color: var(--text);
            font: 16px/1.5 ui-sans-serif, system-ui, sans-serif, 'Apple Color Emoji', 'Segoe UI Emoji';
            -webkit-font-smoothing: antialiased;
        }

        main {
            display: grid;
            grid-template-columns: 12px 1fr;
            column-gap: 24px;
            box-sizing: border-box;
            width: 100%;
            max-width: 640px;
            padding: 24px 32px;
            border-radius: 8px;
            background: var(--card);
            box-shadow: 0 25px 50px -12px var(--shadow);
        }

        main > :not(.dot) {
            grid-column: 2;
        }

        .dot {
            position: relative;
            align-self: center;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: var(--state);
        }

        .dot::before {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: 50%;
            background: inherit;
            opacity: .75;
            animation: ping 1s cubic-bezier(0, 0, .2, 1) infinite;
        }

        @keyframes ping {
            75%, 100% {
                transform: scale(2);
                opacity: 0;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .dot::before {
                animation: none;
            }
        }

        .app {
            margin: 0 0 2px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            letter-spacing: .05em;
            text-transform: uppercase;
        }

        h1 {
            margin: 0;
            font-size: 20px;
            font-weight: 600;
            line-height: 28px;
        }

        .note {
            margin: 8px 0 0;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        dl {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin: 20px 0 0;
            padding-top: 20px;
            border-top: 1px solid var(--line);
        }

        @media (max-width: 560px) {
            body {
                padding: 16px;
            }

            main {
                column-gap: 20px;
                padding: 20px;
            }

            dl {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        dt {
            color: var(--muted);
            font-size: 12px;
        }

        dd {
            margin: 2px 0 0;
            font-weight: 600;
            font-variant-numeric: tabular-nums;
        }

        .led {
            display: inline-block;
            width: 8px;
            height: 8px;
            margin-right: 8px;
            border-radius: 50%;
            background: var(--state);
            vertical-align: 1px;
        }

        footer {
            margin-top: 20px;
            padding-top: 16px;
            border-top: 1px solid var(--line);
            color: var(--muted);
            font-size: 13px;
        }
    </style>
</head>
<body>
<main class="{{ $up ? 'ok' : 'fail' }}">
    <span class="dot" aria-hidden="true"></span>

    <header>
        <p class="app">{{ $vitals['app'] }}</p>
        <h1>{{ __('gemadigital::vitals.'.($up ? 'up' : 'down')) }}</h1>
        <p class="note">
            {{ __('gemadigital::vitals.received') }}

            @if (defined('LARAVEL_START'))
                {{ __('gemadigital::vitals.rendered', ['ms' => round((microtime(true) - LARAVEL_START) * 1000)]) }}
            @endif
        </p>
    </header>

    <dl>
        <div>
            <dt>Laravel</dt>
            <dd>{{ $vitals['laravel'] }}</dd>
        </div>
        <div>
            <dt>PHP</dt>
            <dd>{{ $vitals['php'] }}</dd>
        </div>
        <div>
            <dt>{{ __('gemadigital::vitals.database') }}</dt>
            <dd><span class="led" aria-hidden="true"></span>{{ __('gemadigital::vitals.'.($up ? 'connected' : 'unreachable')) }}</dd>
        </div>
    </dl>

    {{-- The vitals are cached for 5 minutes --}}
    <footer>
        <time datetime="{{ $vitals['timestamp'] }}" title="{{ $checked->toDateTimeString() }}">{{ __('gemadigital::vitals.checked', ['time' => $checked->diffForHumans(['options' => \Illuminate\Support\Carbon::JUST_NOW])]) }}</time>
    </footer>
</main>
</body>
</html>
