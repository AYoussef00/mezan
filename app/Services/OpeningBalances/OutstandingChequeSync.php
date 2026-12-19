<?php

namespace App\Services\OpeningBalances;

class OutstandingChequeSync extends BankItemDraft
{
    protected const KIND = 'cheque';
}
