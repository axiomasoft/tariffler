<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum DecisionReason: string
{
    case Allowed = 'allowed';
    case SelfPay = 'self_pay';
    case Delegated = 'delegated';
    case ContextRequired = 'context_required';
    case AuthorityRevoked = 'authority_revoked';
    case AuthorityUnavailable = 'authority_unavailable';
    case NoRule = 'no_rule';
    case LocalBlock = 'local_block';
    case RuleDenied = 'rule_denied';
    case AmbiguousCoverage = 'ambiguous_coverage';
    case MissingPoolBinding = 'missing_pool_binding';
    case HistoryUnavailable = 'history_unavailable';
    case UnresolvedChain = 'unresolved_chain';
}
