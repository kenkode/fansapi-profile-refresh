<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profiles</title>
    <style>
        body { font: 14px/1.5 system-ui, sans-serif; margin: 24px; color: #1f2328; }
        table { border-collapse: collapse; width: 100%; margin: 12px 0 28px; }
        th, td { text-align: left; padding: 6px 10px; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
        th { background: #f6f8fa; }
        .bad { color: #b42318; font-weight: 600; }
        .ok { color: #067647; }
        .status { background: #eff8ff; border: 1px solid #b2ddff; padding: 10px; white-space: pre-wrap; }
        form.inline { display: inline; }
        a { color: #175cd3; }
    </style>
</head>
<body>
    <h1>Profiles</h1>

    @if (session('status'))
        <div class="status">{{ session('status') }}</div>
    @endif

    <p>
        <form class="inline" method="get" action="{{ route('profiles.index') }}">
            <input name="q" value="{{ $q }}" placeholder="Search username or name">
            <button>Search</button>
        </form>
        &nbsp;|&nbsp; Start workload:
        <form class="inline" method="post" action="{{ route('profiles.workload') }}">
            @csrf <input type="hidden" name="handler" value="legacy"><button>Legacy (broken)</button>
        </form>
        <form class="inline" method="post" action="{{ route('profiles.workload') }}">
            @csrf <input type="hidden" name="handler" value="fixed"><button>Fixed</button>
        </form>
        &nbsp;|&nbsp; <a href="/horizon">Horizon</a>
    </p>

    <table>
        <tr>
            <th>Account</th><th>Username</th><th>Likes</th><th>Revision</th>
            <th>Last synced</th><th>Last attempt</th><th>Last outcome</th><th>Failures</th><th></th>
        </tr>
        @forelse ($profiles as $p)
            <tr>
                <td>{{ $p->account }}</td>
                <td><a href="{{ route('profiles.show', $p) }}">{{ $p->username }}</a></td>
                <td class="{{ $p->likes === 0 ? 'bad' : '' }}">{{ $p->likes === null ? '—' : number_format($p->likes) }}</td>
                <td>{{ $p->revision ?? '—' }}</td>
                <td>{{ $p->last_synced_at?->diffForHumans() ?? 'never' }}</td>
                <td>{{ $p->last_attempted_at?->diffForHumans() ?? 'never' }}</td>
                <td class="{{ in_array($p->last_outcome, ['updated', 'verified_unchanged', 'stale_ignored']) ? 'ok' : 'bad' }}">{{ $p->last_outcome ?? '—' }}</td>
                <td>{{ $p->consecutive_failures }}</td>
                <td>
                    <form class="inline" method="post" action="{{ route('profiles.refresh', $p) }}">
                        @csrf <button>Refresh</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="9">No profiles yet. Run <code>php artisan profiles:fetch</code> or start a workload.</td></tr>
        @endforelse
    </table>

    <p>
        Page {{ $profiles->currentPage() }} of {{ $profiles->lastPage() }} ({{ $profiles->total() }} profiles)
        @if ($profiles->previousPageUrl()) &nbsp;<a href="{{ $profiles->previousPageUrl() }}">&larr; Previous</a> @endif
        @if ($profiles->nextPageUrl()) &nbsp;<a href="{{ $profiles->nextPageUrl() }}">Next &rarr;</a> @endif
    </p>

    <h2>Latest attempts</h2>
    <table>
        <tr><th>Time</th><th>Profile</th><th>Handler</th><th>HTTP</th><th>Outcome</th><th>Response likes / rev</th><th>Stored likes / rev</th><th>Wait ms</th><th>Message</th></tr>
        @foreach ($recent as $log)
            <tr>
                <td>{{ $log->created_at?->format('H:i:s') }}</td>
                <td>{{ $log->profile?->username }}</td>
                <td>{{ $log->handler }}</td>
                <td>{{ $log->http_status }}</td>
                <td class="{{ in_array($log->outcome, ['updated', 'verified_unchanged', 'stale_ignored']) ? 'ok' : 'bad' }}">{{ $log->outcome }}</td>
                <td>{{ $log->response_likes ?? '—' }} / {{ $log->response_revision ?? '—' }}</td>
                <td>{{ $log->stored_likes ?? '—' }} / {{ $log->stored_revision ?? '—' }}</td>
                <td>{{ $log->queue_wait_ms ?? '—' }}</td>
                <td>{{ $log->message }}</td>
            </tr>
        @endforeach
    </table>
</body>
</html>