<?php

use App\Models\Company;
use App\Models\CompanyInvitation as Invitation;
use App\Models\User;
use App\Notifications\Companies\CompanyInvitation;
use App\Notifications\Portal\PortalEmailChangedNotification;

/*
 * Mail is written in Markdown. What a user typed (a company or person's name,
 * a message) is escaped for it, so it can't become a link or a remote image in
 * mail this site sends.
 */

it('prints a name that looks like a link as text', function () {
    $company = Company::factory()->create(['name' => 'Acme [Pay now](http://evil.test)', 'brand_name' => null]);
    $inviter = User::factory()->create(['name' => '![x](http://evil.test/pixel.png)']);
    $invitation = Invitation::factory()->create(['company_id' => $company->id, 'invited_by' => $inviter->id]);

    foreach ([
        (new CompanyInvitation($invitation))->toMail((object) [])->render(),
        (new PortalEmailChangedNotification($company))->toMail((object) [])->render(),
    ] as $html) {
        expect((string) $html)->toContain('[Pay now](http://evil.test)')
            ->not->toContain('href="http://evil.test')
            ->not->toContain('src="http://evil.test');
    }
});
