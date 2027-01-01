<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Updating Yeha Transport</title>
    <style>
        html, body { margin: 0; min-height: 100%; background: #fafafa; color: #171717; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
        .wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; box-sizing: border-box; }
        .card { width: min(460px, 100%); padding: 28px; border: 1px solid #e5e5e5; border-radius: 14px; background: #fff; box-shadow: 0 8px 30px rgba(0, 0, 0, 0.05); display: flex; flex-direction: column; gap: 12px; }
        h1 { margin: 0; font-size: 18px; }
        p { margin: 0; font-size: 14px; line-height: 1.5; color: #525252; }
        button { align-self: flex-start; margin-top: 4px; padding: 10px 18px; border: 0; border-radius: 8px; background: #d97706; color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; }
        button:hover { background: #b45309; }
        details { font-size: 12px; color: #737373; }
        summary { cursor: pointer; }
        code { display: block; margin-top: 6px; padding: 8px; border-radius: 6px; background: #f5f5f5; white-space: pre-wrap; word-break: break-word; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card" role="alert">
            <h1>Yeha Transport is updating</h1>
            <p>Some application files are temporarily unavailable while deployment finishes. Your account and data are safe. Reload in a moment; if this persists, contact your administrator.</p>
            <button type="button" onclick="window.location.reload()">Reload page</button>
            @if (! empty($missing))
                <details>
                    <summary>Missing assets</summary>
                    <code>{{ implode("\n", $missing) }}</code>
                </details>
            @endif
        </div>
    </div>
</body>
</html>
