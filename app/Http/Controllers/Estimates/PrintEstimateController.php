<?php

namespace App\Http\Controllers\Estimates;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Estimate;
use App\Services\Reporting\EstimatePdfRenderer;
use Illuminate\Http\Response;

class PrintEstimateController extends Controller
{
    public function __invoke(Company $company, Estimate $estimate, EstimatePdfRenderer $renderer): Response
    {
        abort_unless($estimate->company_id === $company->id, 404);

        return $renderer->inline($company, $estimate);
    }
}
