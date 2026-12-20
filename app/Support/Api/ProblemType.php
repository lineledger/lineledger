<?php

namespace App\Support\Api;

/**
 * The kinds of error the /api/v1 API answers with, as RFC 9457 problem types.
 * The value is the slug in the type URI (`…/docs/api/problems/{slug}`), each
 * of which has a public page explaining it. A client branches on the type,
 * never on the English `detail`.
 *
 * status() is the status a problem of this type usually carries; a response
 * can carry another where v1 has always answered differently (a read-only
 * organization refused by the poster rather than the middleware is a 422).
 * Adding a type is additive; renaming or removing one is a v2 change.
 */
enum ProblemType: string
{
    case Unauthenticated = 'unauthenticated';
    case InsufficientScope = 'insufficient-scope';
    case InsufficientPermission = 'insufficient-permission';
    case OrganizationReadOnly = 'organization-read-only';
    case TwoFactorRequired = 'two-factor-required';
    case BadRequest = 'bad-request';
    case NotFound = 'not-found';
    case MethodNotAllowed = 'method-not-allowed';
    case ValidationFailed = 'validation-failed';
    case PeriodLocked = 'period-locked';
    case TaxPeriodFiled = 'tax-period-filed';
    case UnbalancedEntry = 'unbalanced-entry';
    case ZeroTotal = 'zero-total';
    case PostingRejected = 'posting-rejected';
    case PostingFailed = 'posting-failed';
    case InsufficientStock = 'insufficient-stock';
    case ReconciliationOutOfBalance = 'reconciliation-out-of-balance';
    case ReconciledLine = 'reconciled-line';
    case TaxReturnOutOfBalance = 'tax-return-out-of-balance';
    case LinkedJournalEntry = 'linked-journal-entry';
    case PostedDocumentNotDeletable = 'posted-document-not-deletable';
    case AlreadyPosted = 'already-posted';
    case AlreadyVoided = 'already-voided';
    case InvalidState = 'invalid-state';
    case DeletionBlocked = 'deletion-blocked';
    case RecordBeingEdited = 'record-being-edited';
    case PreconditionFailed = 'precondition-failed';
    case IdempotencyKeyReused = 'idempotency-key-reused';
    case IdempotencyRequestInProgress = 'idempotency-request-in-progress';
    case ConnectCodeInvalid = 'connect-code-invalid';
    case ConnectLinkDisabled = 'connect-link-disabled';
    case RateLimited = 'rate-limited';
    case OperationNotRun = 'operation-not-run';
    case ResponseTooLarge = 'response-too-large';
    case InternalError = 'internal-error';
    case HttpError = 'http-error';

    public function status(): int
    {
        return match ($this) {
            self::BadRequest, self::ConnectCodeInvalid => 400,
            self::Unauthenticated => 401,
            self::InsufficientScope, self::InsufficientPermission, self::OrganizationReadOnly => 403,
            self::NotFound, self::ConnectLinkDisabled => 404,
            self::PreconditionFailed => 412,
            self::MethodNotAllowed => 405,
            self::AlreadyPosted, self::AlreadyVoided, self::InvalidState, self::DeletionBlocked, self::IdempotencyRequestInProgress => 409,
            self::RecordBeingEdited => 423,
            self::RateLimited => 429,
            self::OperationNotRun => 503,
            self::InternalError => 500,
            self::HttpError => 400,
            default => 422,
        };
    }

    /**
     * A short, fixed summary of the problem type (RFC 9457 `title`). The same
     * for every occurrence; `detail` says what happened this time.
     */
    public function title(): string
    {
        return match ($this) {
            self::Unauthenticated => __('Unauthenticated'),
            self::InsufficientScope => __('Insufficient scope'),
            self::InsufficientPermission => __('Insufficient permission'),
            self::OrganizationReadOnly => __('Organization is read-only'),
            self::TwoFactorRequired => __('Two-factor authentication required'),
            self::BadRequest => __('Bad request'),
            self::NotFound => __('Not found'),
            self::MethodNotAllowed => __('Method not allowed'),
            self::ValidationFailed => __('Validation failed'),
            self::PeriodLocked => __('Period locked'),
            self::TaxPeriodFiled => __('Tax period filed'),
            self::UnbalancedEntry => __('Unbalanced entry'),
            self::ZeroTotal => __('Zero total'),
            self::PostingRejected => __('Posting rejected'),
            self::PostingFailed => __('Posting failed'),
            self::InsufficientStock => __('Insufficient stock'),
            self::ReconciliationOutOfBalance => __('Reconciliation out of balance'),
            self::ReconciledLine => __('Reconciled line'),
            self::TaxReturnOutOfBalance => __('Tax return out of balance'),
            self::LinkedJournalEntry => __('Linked journal entry'),
            self::PostedDocumentNotDeletable => __('Posted document not deletable'),
            self::AlreadyPosted => __('Already posted'),
            self::AlreadyVoided => __('Already voided'),
            self::InvalidState => __('Invalid state'),
            self::DeletionBlocked => __('Deletion blocked'),
            self::RecordBeingEdited => __('Record being edited'),
            self::PreconditionFailed => __('Precondition failed'),
            self::IdempotencyKeyReused => __('Idempotency key reused'),
            self::IdempotencyRequestInProgress => __('Request in progress'),
            self::ConnectCodeInvalid => __('Connect code not valid'),
            self::ConnectLinkDisabled => __('Connect link turned off'),
            self::RateLimited => __('Rate limited'),
            self::OperationNotRun => __('Operation not run'),
            self::ResponseTooLarge => __('Response too large'),
            self::InternalError => __('Internal error'),
            self::HttpError => __('Request failed'),
        };
    }

    /**
     * What it means and what to do, for the problem type's public page.
     */
    public function description(): string
    {
        return match ($this) {
            self::Unauthenticated => __('The request carried no API key, or one that is unknown, revoked or expired. Send a valid key as Authorization: Bearer <key> or as X-Api-Key: <key>.'),
            self::InsufficientScope => __('The API key\'s scopes don\'t cover this endpoint; the detail names the scope it needs. Create a key with that scope, or with its domain (sales:write covers invoices:write).'),
            self::InsufficientPermission => __('The person who created the API key may not do this in the organization, and a key never does more than its creator may. Ask an owner to widen their role, or use a key created by someone who can.'),
            self::OrganizationReadOnly => __('The organization is read-only, so its API keys can only read. Nothing was changed.'),
            self::TwoFactorRequired => __('This feature is kept behind two-factor authentication, and the account involved hasn\'t confirmed it. Turn on two-factor authentication in LineLedger, then retry.'),
            self::BadRequest => __('The request couldn\'t be understood, for example a body that isn\'t valid JSON. Fix the request; retrying it unchanged won\'t help.'),
            self::NotFound => __('There is no such record in this organization (or no such endpoint). Records of other organizations are never visible.'),
            self::MethodNotAllowed => __('The endpoint exists but doesn\'t accept this HTTP method. The OpenAPI spec lists each path\'s methods.'),
            self::ValidationFailed => __('Some fields were missing or invalid. The errors member lists the messages for each field, keyed by its path (lines.0.account_id); fix them and send the request again.'),
            self::PeriodLocked => __('The document\'s date is on or before the organization\'s closing date, so posting, editing or voiding it there is refused. Use a date after the closing date, or ask someone who manages the books to move it.'),
            self::TaxPeriodFiled => __('A filed tax return covers this date, so it can\'t gain or lose taxed entries. Use a later date, or void the return first.'),
            self::UnbalancedEntry => __('The journal entry\'s debits and credits differ. Make them equal and send it again.'),
            self::ZeroTotal => __('The document has nothing on it, or a total it can\'t be posted with: below zero, or zero on anything but an invoice or a sales receipt, which may come to 0.00. Fix its lines and send it again.'),
            self::PostingRejected => __('The document breaks one of the rules for posting it; the detail says which. Fix it and send it again.'),
            self::PostingFailed => __('The document couldn\'t be posted for a reason inside the organization\'s setup (a missing control account, for example). The detail is deliberately generic; someone with access to the organization can see the reason in LineLedger, and nothing was saved.'),
            self::InsufficientStock => __('There isn\'t enough of a tracked item on hand for this document. Adjust the quantity or record the stock first.'),
            self::ReconciliationOutOfBalance => __('The marked items don\'t add up to the statement\'s ending balance. Mark or unmark items until the difference is zero, then complete the reconciliation.'),
            self::ReconciledLine => __('The transaction includes a bank line that has been reconciled. Undo that reconciliation to change or void it, or post a separate adjusting entry.'),
            self::TaxReturnOutOfBalance => __('The return doesn\'t agree with the tax payable account. Adjust it, or accept the difference (accepted_difference_cents) to file anyway.'),
            self::LinkedJournalEntry => __('The journal entry belongs to a document, so it can only be changed through that document.'),
            self::PostedDocumentNotDeletable => __('The document is posted, so it can\'t be deleted this way; void it, or delete it with ?permanent=true where that is allowed.'),
            self::AlreadyPosted => __('The document is already posted. Edit it with PATCH where its type allows, or void it and create a new one.'),
            self::AlreadyVoided => __('The document is already voided, so it can\'t be voided, posted or edited again.'),
            self::InvalidState => __('The document\'s current state doesn\'t allow this action (a draft has nothing to void, a filed return can\'t be edited, …). The detail says why. Read the document again before deciding what to do.'),
            self::DeletionBlocked => __('Something still depends on the record, so it can\'t be deleted. The blockers member, when present, lists each thing to deal with first; otherwise make the record inactive instead.'),
            self::RecordBeingEdited => __('Someone has this record open for editing in LineLedger, so the write was refused and nothing was changed. Wait Retry-After seconds and retry.'),
            self::PreconditionFailed => __('The record changed after you read it, so a write sent with If-Match was refused and nothing was changed. The response\'s ETag is the current version: read the record again, reapply your change and send it with the new ETag.'),
            self::IdempotencyKeyReused => __('The Idempotency-Key was already sent with a different request (another path, query or body) in the last 24 hours. Nothing was run. Send a new key for a new request; reuse a key only to retry the exact same request.'),
            self::IdempotencyRequestInProgress => __('A request with this Idempotency-Key is still running, or ran into a failure after its write was saved. Nothing was run again. Wait Retry-After seconds and retry with the same key; if it keeps answering this, read the record to see whether the write happened before sending it with a new key.'),
            self::ConnectCodeInvalid => __('The code sent to POST /connect/token can\'t be swapped for an API key: it is unknown, older than 10 minutes or already used, or the redirect_uri or code_verifier isn\'t the one the connection was approved with. Which of these is never said. A code works once, and any attempt uses it up, a failed one included. If the same complete exchange arrives a second time within those 10 minutes, the key made by the first is revoked. Send the person through the connect link again.'),
            self::ConnectLinkDisabled => __('The people who run this LineLedger installation have turned off connecting an app by link, so POST /connect/token exchanges nothing, not even a code handed out before that. No key was made. Starting the connection again won\'t help: ask the person to create an API key under Settings → Security → API keys and enter it in your app. Keys your app already has keep working.'),
            self::RateLimited => __('Too many requests: more than 60 a minute for this key, or 120 from this address (10 a minute from one address for POST /connect/token). A batch is refused the same way when it has more operations than the key has left of its allowance for the minute (600 unless the operator changed it), and then none of them ran. Wait Retry-After seconds before sending more.'),
            self::OperationNotRun => __('Only inside a batch (POST /batch): the batch ran out of time, or its answers reached the most it can hold, before it got to this operation, so the operation was never started and changed nothing. The operations before it in the batch did run; read their entries. Send this one again in another batch, without the ones that ran.'),
            self::ResponseTooLarge => __('Only inside a batch (POST /batch): this operation\'s answer is larger than a batch can hold (16 MB unless the operator changed it), so it was left out. A read answers 422: send it as a request of its own, or ask for fewer records at a time with per_page. An operation that was refused keeps its own status and changed nothing: send it as a request of its own to read why. A write that went through never answers this.'),
            self::InternalError => __('Something unexpected went wrong on the server. Details aren\'t exposed; retry later, and if it persists, tell the organization\'s administrator.'),
            self::HttpError => __('The request failed; the status code and detail say how.'),
        };
    }

    /**
     * The generic type for an HTTP status that carries no more specific one.
     */
    public static function forStatus(int $status): self
    {
        return match ($status) {
            400 => self::BadRequest,
            401 => self::Unauthenticated,
            403 => self::InsufficientScope,
            404 => self::NotFound,
            405 => self::MethodNotAllowed,
            409 => self::InvalidState,
            412 => self::PreconditionFailed,
            422 => self::ValidationFailed,
            423 => self::RecordBeingEdited,
            429 => self::RateLimited,
            500 => self::InternalError,
            default => self::HttpError,
        };
    }
}
