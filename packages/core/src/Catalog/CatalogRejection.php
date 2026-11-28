<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use RuntimeException;

/** @internal Rolls back an unsuccessful policy mutation before returning its business result. */
final class CatalogRejection extends RuntimeException {}
