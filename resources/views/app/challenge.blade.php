<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <title>One quick check · Freedom Wall</title>
    <style>
        :root {
            --canvas: #f4f6f3;
            --card: #ffffff;
            --ink: #16201a;
            --muted: #5d6b62;
            --line: #e2e8e3;
            --green: #1f8a4c;
            --error: #b3261e;
            color-scheme: light dark;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --canvas: #0f1411;
                --card: #171e19;
                --ink: #e8efe9;
                --muted: #9aa8a0;
                --line: #2a342d;
                --green: #4cc07f;
                --error: #f2b8b5;
            }
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; }
        body {
            background: var(--canvas);
            color: var(--ink);
            font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            display: grid;
            place-items: center;
            padding: 24px 16px;
        }
        main {
            width: 100%;
            max-width: 380px;
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 18px;
            padding: 28px 22px;
            text-align: center;
        }
        h1 { font-size: 20px; margin: 0 0 6px; }
        p { margin: 0; color: var(--muted); }
        #widget { margin: 22px auto 12px; min-height: 65px; display: flex; justify-content: center; }
        #status { font-size: 13px; min-height: 20px; }
        #status.error { color: var(--error); }
        .mark {
            width: 44px; height: 44px; border-radius: 12px; margin: 0 auto 14px;
            background: var(--green); color: #fff; font-weight: 700; font-size: 18px;
            display: grid; place-items: center;
        }
    </style>
</head>
<body>
<main>
    <div class="mark" aria-hidden="true">FW</div>
    <h1>One quick check</h1>
    <p>This keeps bots off the wall. You only do it once on this phone.</p>
    <div id="widget"></div>
    <p id="status" role="status"></p>
</main>

<script>
    (function () {
        var siteKey = @json($siteKey);
        var status = document.getElementById('status');

        function say(text, isError) {
            status.textContent = text;
            status.className = isError ? 'error' : '';
        }

        function send(token) {
            if (window.FreedomWallApp && typeof window.FreedomWallApp.onToken === 'function') {
                say('Checked. Opening the wall…', false);
                window.FreedomWallApp.onToken(token);
            } else {
                say('Open this page from the Freedom Wall app.', true);
            }
        }

        // No key configured (local development): the server skips the check
        // too, so hand the app a placeholder and move on.
        if (!siteKey) {
            send('local-dev');
            return;
        }

        window.onFreedomWallTurnstile = function () {
            window.turnstile.render('#widget', {
                sitekey: siteKey,
                theme: 'auto',
                callback: send,
                'error-callback': function () {
                    say("The check couldn't load. Check your connection and try again.", true);
                },
                'expired-callback': function () {
                    say('That took a while. Please check the box again.', true);
                },
            });
        };

        var script = document.createElement('script');
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=onFreedomWallTurnstile&render=explicit';
        script.async = true;
        script.defer = true;
        script.onerror = function () {
            say("The check couldn't load. Check your connection and try again.", true);
        };
        document.head.appendChild(script);
    })();
</script>
</body>
</html>
