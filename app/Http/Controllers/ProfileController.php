<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

/**
 * A deliberately basic UI: list and search profiles (Scout), see one profile's attempt log,
 * queue a refresh, and start a workload. Everything here is also available as an artisan command.
 */
class ProfileController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        $profiles = $q !== ''
            ? Profile::search($q)->query(fn ($builder) => $builder->orderBy('account')->orderBy('username'))->paginate(50)
            : Profile::query()->orderBy('account')->orderBy('username')->paginate(50);

        $recent = ProfileRefreshLog::query()->with('profile:id,username')->latest('id')->limit(25)->get();

        return view('profiles.index', [
            'profiles' => $profiles->withQueryString(),
            'recent' => $recent,
            'q' => $q,
        ]);
    }

    public function show(Profile $profile): View
    {
        return view('profiles.show', [
            'profile' => $profile,
            'logs' => $profile->refreshLogs()->latest('id')->limit(100)->get(),
        ]);
    }

    public function refresh(Profile $profile): RedirectResponse
    {
        RefreshProfileJob::dispatch($profile->id, $profile->account, 'manual');

        return back()->with('status', "Refresh queued for {$profile->username}. A queued job is not a refresh: check the log below for the real outcome.");
    }

    public function workload(Request $request): RedirectResponse
    {
        $handler = $request->input('handler') === 'legacy' ? 'legacy' : 'fixed';

        Artisan::call('profiles:workload', ['--handler' => $handler]);

        return back()->with('status', trim(Artisan::output()));
    }
}