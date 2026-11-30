<?php

namespace App\Enums;

enum LedgerEntryType: string
{
    case WelcomeCredit = 'welcome_credit';
    case Purchase = 'purchase';
    case GenerationCharge = 'generation_charge';
}
