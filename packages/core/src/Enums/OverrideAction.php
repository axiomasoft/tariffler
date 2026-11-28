<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum OverrideAction: string
{
    case LocalBlock = 'local_block';
    case NarrowLimit = 'narrow_limit';
    case ReplaceRule = 'replace_rule';
}
