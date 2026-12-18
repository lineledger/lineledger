<?php

namespace App\Exceptions\Posting;

/**
 * A receipt (a customer payment or a sales receipt) that a deposit holds was
 * about to be voided, or to change its amount or the account it was received
 * into. The deposit's entry has already moved that money from Undeposited
 * Funds to the bank, so the change would leave the two disagreeing. Its
 * message names the deposit and says what to do first.
 */
class ReceiptOnDepositException extends PostingValidationException {}
