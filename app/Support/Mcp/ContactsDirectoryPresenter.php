<?php

namespace App\Support\Mcp;

use App\Mcp\Resources\ContactsResource;
use App\Mcp\Tools\ContactsDirectoryTool;
use App\Models\Company;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;

/**
 * Renders a company's customer/vendor directory as plain text for the MCP
 * server. Shared by {@see ContactsResource} and its companion
 * {@see ContactsDirectoryTool}. Each line carries the display name, roles,
 * email, active flag, and the numeric API id (see {@see ApiIdNote}).
 */
class ContactsDirectoryPresenter
{
    /**
     * @param  bool  $customers  whether the reader may view customers
     * @param  bool  $vendors  whether the reader may view vendors
     */
    public function render(Company $company, bool $customers = true, bool $vendors = true): string
    {
        $listed = implode(' & ', array_keys(array_filter(['customers' => $customers, 'vendors' => $vendors])));
        $roles = array_keys(array_filter(['is_customer' => $customers, 'is_vendor' => $vendors]));

        $contacts = Contact::query()
            ->where(fn (Builder $query) => $query->whereAny($roles, true))
            ->orderBy('display_name')
            ->get();

        if ($contacts->isEmpty()) {
            return "{$company->name} has no ".str_replace('&', 'or', $listed).' yet.';
        }

        $lines = [
            ucfirst($listed)." for {$company->name} ({$contacts->count()}):",
            ApiIdNote::forWritable('contact_id'),
            '',
        ];

        foreach ($contacts as $contact) {
            $label = $this->roleLabel($contact, $customers, $vendors);
            $email = filled($contact->email) ? " <{$contact->email}>" : '';
            $inactive = $contact->is_active ? '' : ' (inactive)';

            $lines[] = "• {$contact->display_name}".($label !== '' ? " — {$label}" : '').$email.$inactive." (API id {$contact->id})";
        }

        $lines[] = '';
        $lines[] = 'Use the find-contact tool for a single contact\'s AR/AP balance and recent activity.';

        return implode("\n", $lines);
    }

    private function roleLabel(Contact $contact, bool $customers, bool $vendors): string
    {
        $roles = [];
        if ($customers && $contact->is_customer) {
            $roles[] = 'Customer';
        }
        if ($vendors && $contact->is_vendor) {
            $roles[] = 'Vendor';
        }

        return implode(' & ', $roles);
    }
}
