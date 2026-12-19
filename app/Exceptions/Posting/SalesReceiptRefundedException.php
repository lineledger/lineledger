<?php

namespace App\Exceptions\Posting;

/**
 * A sales receipt that has been refunded was about to be voided, or edited
 * down to less than its refunds gave back; or the credit memo of one of those
 * refunds was about to grow past what the sale took in. Either would leave the
 * customer paid back more than the sale on the books. Its message names the
 * credit memo (or the sales receipt) in the way and says what to do first.
 */
class SalesReceiptRefundedException extends PostingValidationException {}
