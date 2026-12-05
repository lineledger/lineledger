<?php

namespace App\Concerns;

use App\Models\Company;
use App\Support\Locales;
use Closure;

/**
 * Report pages: render an export in the organization's document language
 * (Settings → Organization → Document language) rather than the viewer's UI
 * language, the way invoices already go out.
 *
 * Wrap the whole export, not only the PDF call: report data such as account
 * names and calculator labels is translated when it is built, so the locale
 * must be active while the page's computed report is evaluated.
 *
 * The export skips the page's re-render. A computed report built inside the
 * document language stays cached for the rest of the request, and re-rendering
 * would show it on screen in that language; an export changes no state, so
 * the page as already rendered is still right.
 *
 * @property Company $company
 */
trait ExportsInDocumentLanguage
{
    /**
     * @template T
     *
     * @param  Closure(): T  $export
     * @return T
     */
    protected function inDocumentLanguage(Closure $export): mixed
    {
        $this->skipRender();

        return Locales::forOrganizationDocument($this->company, $export);
    }
}
