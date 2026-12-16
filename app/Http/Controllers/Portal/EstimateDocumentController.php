<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\EstimateEmail;
use App\Services\Reporting\EstimatePdfRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class EstimateDocumentController extends Controller
{
    /**
     * The PDF behind the link in an estimate email. An expired link goes to
     * the page that says so.
     */
    public function __invoke(Company $company, string $token, EstimatePdfRenderer $renderer): Response|RedirectResponse
    {
        $email = EstimateEmail::findByToken($company, $token);

        abort_if($email?->estimate === null, 404);

        if ($email->linkExpired()) {
            return redirect()->route('portal.estimates.show', ['company' => $company->slug, 'token' => $token]);
        }

        return $renderer->inline($company, $email->estimate);
    }
}
