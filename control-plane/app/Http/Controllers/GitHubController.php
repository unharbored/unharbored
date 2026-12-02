<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lib\Audit\Actor;
use App\Lib\Auth\Org;
use App\Lib\GitHub\GitHub;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** Connecting a team to GitHub: the person is sent to GitHub to authorise, and comes back here with a code. */
final class GitHubController
{
    public function __construct(private readonly GitHub $github) {}

    public function connect(Request $request): RedirectResponse
    {
        Gate::authorize('connections');
        if (! GitHub::configured()) {
            return redirect('/account?tab=github')->withErrors(['github' => 'This instance has no GitHub OAuth app yet. Its administrator sets GITHUB_CLIENT_ID and GITHUB_CLIENT_SECRET.']);
        }

        return redirect()->away($this->github->authorizeUrl(Org::id(), (int) $request->user()->id, route('github.callback')));
    }

    public function callback(Request $request): RedirectResponse
    {
        Gate::authorize('connections');
        if ($request->query('error') !== null) {
            return redirect('/account?tab=github')->withErrors(['github' => 'GitHub was not connected: '.(string) $request->query('error_description', $request->query('error')).'.']);
        }
        try {
            $org = $this->github->complete((string) $request->query('state', ''), (string) $request->query('code', ''), (int) $request->user()->id);
        } catch (Throwable $e) {
            return redirect('/account?tab=github')->withErrors(['github' => $e->getMessage()]);
        }
        if ($org !== Org::id()) {
            return redirect('/account?tab=github')->withErrors(['github' => 'That link was made for another team. Switch to it and connect again.']);
        }

        return redirect('/account?tab=github')->with('status', 'GitHub connected.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        Gate::authorize('connections');
        $this->github->disconnect(Org::id(), Actor::user((string) $request->user()->id, $request->user()->email));

        return redirect('/account?tab=github')->with('status', 'GitHub disconnected. Applications already deployed keep working.');
    }
}
