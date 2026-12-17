<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $profile->username }}</title>
    <style>
        body { font: 14px/1.5 system-ui, sans-serif; margin: 24px; color: #1f2328; }
        table { border-collapse: collapse; width: 100%; margin: 12px 0 28px; }
        th, td { text-align: left; padding: 6px 10px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        th { background: #f6f8fa; white-space: nowrap; }
        .bad { color: #b42318; font-weight: 600; }
        .ok { color: #067647; }
        .status { background: #eff8ff; border: 1px solid #b2ddff; padding: 10px; }
        pre { background: #f6f8fa; padding: 12px; overflow: auto; max-height: 400px; }
        a { color: #175cd3; }
    </style>
</head>
<body>
    <p><a href="{{ route('profiles.index') }}">&larr; All profiles</a></p>
    <h1>{{ $profile->username }}</h1>

    @if (session('status'))
        <div class="status">{{ session('status') }}</div>
    @endif

    <table>
        <tr><th>Account</th><td>{{ $profile->account }}</td></tr>
        <tr><th>Name</th><td>{{ $profile->name ?? '—' }}</td></tr>
        <tr><th>Likes</th><td class="{{ $profile->likes === 0 ? 'bad' : '' }}">{{ $profile->likes === null ? '—' : number_format($profile->likes) }}</td></tr>
        <tr><th>Revision</th><td>{{ $profile->revision ?? '—' }}</td></tr>
        <tr><th>Last synced (data confirmed)</th><td>{{ $profile->last_synced_at ?? 'never' }}</td></tr>
        <tr><th>Last attempt</th><td>{{ $profile->last_attempted_at ?? 'never' }}</td></tr>
        <tr><th>Last outcome</th><td>{{ $profile->last_outcome ?? '—' }}</td></tr>
        <tr><th>Last error</th><td>{{ $profile->last_error ?? '—' }}</td></tr>
        <tr><th>Consecutive failures</th><td>{{ $profile->consecutive_failures }}</td></tr>
        <tr><th>Next refresh</th><td>{{ $profile->next_refresh_at ?? '—' }}</td></tr>
    </table>

    <form method="post" action="{{ route('profiles.refresh', $profile) }}">
        @csrf <button>Queue refresh</button>
    </form>

    <h2>Attempt log</h2>
    <table>
        <tr><th>Time</th><th>Handler</th><th>Attempt</th><th>HTTP</th><th>Outcome</th><th>Response likes / rev</th><th>Stored likes / rev</th><th>Wait ms</th><th>Took ms</th><th>Message</th></tr>
        @forelse ($logs as $log)
            <tr>
                <td>{{ $log->created_at?->format('Y-m-d H:i:s') }}</td>
                <td>{{ $log->handler }}</td>
                <td>{{ $log->attempt }}</td>
                <td>{{ $log->http_status }}</td>
                <td class="{{ in_array($log->outcome, ['updated', 'verified_unchanged', 'stale_ignored']) ? 'ok' : 'bad' }}">{{ $log->outcome }}</td>
                <td>{{ $log->response_likes ?? '—' }} / {{ $log->response_revision ?? '—' }}</td>
                <td>{{ $log->stored_likes ?? '—' }} / {{ $log->stored_revision ?? '—' }}</td>
                <td>{{ $log->queue_wait_ms ?? '—' }}</td>
                <td>{{ $log->duration_ms ?? '—' }}</td>
                <td>{{ $log->message }}</td>
            </tr>
        @empty
            <tr><td colspan="10">No attempts yet.</td></tr>
        @endforelse
    </table>

    @if ($profile->raw_payload)
        <h2>Raw payload (last valid response)</h2>
        <pre>{{ json_encode($profile->raw_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
    @endif
</body>
</html>