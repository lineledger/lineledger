<?php

namespace App\Http\Controllers\Connect;

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Exceptions\Connect\InvalidConnectRequest;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Support\Connect\ConnectRequestValidator;
use App\Support\Connect\PendingConnectRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /connect/authorize: where another application sends a person to get an
 * API key without anyone copying one (an authorization-code flow with PKCE).
 *
 * Everything the app sent is checked first. A link that fails gets a page that
 * says why, and nothing else: the browser is never sent to an address from a
 * link that didn't pass. A link that passes is put away in the session under a
 * random id, and the person goes on to the consent screen of the organization
 * they choose, which reads it back from there. Nothing is approved here.
 *
 * A plain controller on purpose. It sits outside {company}, where a Livewire
 * page would have no tenant middleware for its updates to replay.
 */
class AuthorizeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        try {
            $connect = ConnectRequestValidator::validate($request->query());
        } catch (InvalidConnectRequest $e) {
            return response()->view('connect.invalid', ['problems' => $e->problems], Response::HTTP_BAD_REQUEST);
        }

        $user = $request->user();
        assert($user instanceof User);

        // Only where they could create this key by hand (Settings → Security).
        $companies = $user->companies()->orderBy('companies.name')->get()
            ->filter(fn (Company $company): bool => $user->permissions($company)->allows(Activity::ApiKeys, PermissionAction::Create))
            ->values();

        if ($companies->isEmpty()) {
            return response()->view('connect.none', ['connect' => $connect], Response::HTTP_FORBIDDEN);
        }

        $id = PendingConnectRequests::put($request->session(), $connect);

        if ($companies->count() === 1) {
            return redirect()->route('settings.api-keys.connect', ['company' => $companies->first()->slug, 'request' => $id]);
        }

        return response()->view('connect.choose', ['connect' => $connect, 'companies' => $companies, 'requestId' => $id]);
    }
}
