<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum AuthorityHeadKind: string
{
    case Stream = 'stream';
    case Subject = 'subject';
}
