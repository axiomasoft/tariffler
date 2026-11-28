<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum FundingMode: string
{
    case None = 'none';
    case Direct = 'direct';
    case SelfPay = 'self_pay';
    case Delegated = 'delegated';
}
