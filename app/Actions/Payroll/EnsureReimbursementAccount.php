<?php

namespace App\Actions\Payroll;

use App\Actions\Accounting\EnsureRoleAccount;
use App\Enums\AccountRole;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountMarker;
use App\Services\Accounting\ReimbursementAccountMarker;

/**
 * Makes sure an organization that uses Employees has the account reimbursements
 * are owed on. The setup wizard leaves it out of the chart while Employees is
 * off, so it is added when Employees is turned on later.
 */
final class EnsureReimbursementAccount
{
    public function __construct(
        private readonly PayrollAccountMarker $payroll,
        private readonly ReimbursementAccountMarker $marker,
        private readonly EnsureRoleAccount $ensure,
    ) {}

    /**
     * @return bool whether an account was created
     */
    public function handle(Company $company): bool
    {
        $this->payroll->mark((int) $company->id);
        $result = $this->marker->mark((int) $company->id);

        // One that can't be told from the others may be it: its owner has to say.
        return $result['marked'] === [] && ! $result['unclear'] && $this->ensure->handle($company, AccountRole::EmployeeReimbursements);
    }
}
