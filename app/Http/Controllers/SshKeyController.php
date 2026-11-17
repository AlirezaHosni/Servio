<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSshKeyRequest;
use App\Http\Resources\SshKeyResource;
use App\Models\SshKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class SshKeyController extends Controller
{
    public function index(Request $request): Response
    {
        // Query through the user's relation = automatically only MY keys.
        $keys = $request->user()->sshKeys()->withCount('servers')->latest()->get();

        return Inertia::render('SshKeys/Index', [
            // ->resolve() turns the resource into a plain array (without the {"data": ...} wrapper).
            'keys' => SshKeyResource::collection($keys)->resolve(),
        ]);
    }

    public function store(StoreSshKeyRequest $request): RedirectResponse
    {
        $request->user()->sshKeys()->create([
            'name' => $request->validated('name'),
            // private_key (passphrase removed) + public_key + fingerprint, computed during
            // validation. The passphrase itself is never stored.
            ...$request->parsedKey,
        ]);

        Inertia::flash('success', 'SSH key added.');

        return to_route('ssh-keys.index');
    }

    public function destroy(SshKey $sshKey): RedirectResponse
    {
        Gate::authorize('delete', $sshKey);

        // The DB would refuse anyway (restrictOnDelete); a nice message is better than a 500 error.
        if ($sshKey->servers()->exists()) {
            Inertia::flash('error', "\"{$sshKey->name}\" is still used by a server. Remove those servers first.");

            return back();
        }

        $sshKey->delete();
        Inertia::flash('success', 'SSH key deleted.');

        return to_route('ssh-keys.index');
    }
}
