<?php

namespace App\Http\Controllers\Docs;

use App\Http\Controllers\Controller;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Contracts\View\View;

/**
 * The public page a problem type URI resolves to
 * (`/docs/api/problems/{slug}`): what the problem means and what to do. Public
 * because an integrator holding only an API key has no LineLedger sign-in. An
 * unknown slug is a 404 (enum route binding).
 */
class ApiProblemController extends Controller
{
    public function __invoke(ProblemType $problem): View
    {
        return view('docs.api-problem', [
            'problem' => $problem,
            'typeUri' => ProblemResponse::typeUri($problem),
            'others' => array_values(array_filter(ProblemType::cases(), fn (ProblemType $type): bool => $type !== $problem)),
        ]);
    }
}
