<?php

namespace App\Http\Controllers\Payroll;

use App\Enums\JurisdictionCapability;
use App\Enums\PayRunStatus;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PayRunLine;
use App\Services\Reporting\PayStatementRenderer;
use Illuminate\Http\Response;

class PrintPayStubController extends Controller
{
    public function __invoke(Company $company, PayRunLine $payRunLine, PayStatementRenderer $statements): Response
    {
        abort_unless($payRunLine->company_id === $company->id, 404);
        abort_unless($company->supports(JurisdictionCapability::Payroll), 404);

        // The statement needs calculated figures — a draft run has none yet.
        abort_if($payRunLine->payRun->status === PayRunStatus::Draft, 404, __('Calculate the pay run first.'));

        return $statements->inline($company, $payRunLine);
    }
}
