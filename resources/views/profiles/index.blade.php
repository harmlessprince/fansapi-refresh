<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profiles</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #222; }
        table { border-collapse: collapse; width: 100%; }
        th, td { text-align: left; padding: .4rem .6rem; border-bottom: 1px solid #ddd; font-size: .9rem; }
        th { background: #f4f4f4; }
        .muted { color: #777; }
        .error { color: #b00020; }
    </style>
</head>
<body>
    <h1>Profiles</h1>
    <form method="get" action="{{ url('/profiles') }}">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search by username or name">
        <button type="submit">Search</button>
        @if ($search !== '') <a href="{{ url('/profiles') }}">Clear</a> @endif
    </form>

    <p class="muted">
        Read-only. {{ $total }} stored{{ $search !== '' ? ', '.$profiles->count().' match "'.$search.'"' : ($total > $profiles->count() ? ', showing the first '.$profiles->count() : '') }}.
        One profile as JSON: <code>/profiles/{username}</code>.
    </p>

    <table>
        <thead>
            <tr>
                <th>Username</th><th>Name</th><th>Likes</th><th>Revision</th>
                <th>Last success</th><th>Last error</th><th>Next refresh</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($profiles as $profile)
                <tr>
                    <td><a href="{{ url('/profiles/'.$profile->username) }}">{{ $profile->username }}</a></td>
                    <td>{{ $profile->display_name ?? '-' }}</td>
                    <td>{{ $profile->likes === null ? '-' : number_format($profile->likes) }}</td>
                    <td>{{ $profile->revision ?? '-' }}</td>
                    <td>{{ $profile->last_success_at?->toDateTimeString() ?? '-' }}</td>
                    <td class="error">{{ $profile->last_error ?? '' }}</td>
                    <td>{{ $profile->next_refresh_at?->toDateTimeString() ?? '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">{{ $search !== '' ? 'No profile matches that search.' : 'Nothing stored yet. Run php artisan migrate:fresh --seed.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
