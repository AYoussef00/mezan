<?php

namespace App\Services\OpeningBalances;

class DepositInTransitSync extends BankItemDraft
{
    protected const KIND = 'deposit';
}
