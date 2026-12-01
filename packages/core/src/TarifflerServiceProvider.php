<?php

declare(strict_types=1);

namespace Tariffler\Core;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Contracts\AuthorityVerifier;

final class TarifflerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tariffler.php', 'tariffler');
        ExtensionRegistrar::builtInFor($this->app, CorePlugin::class);
        if (interface_exists(SchemaSetProvider::class)) {
            $this->app->tag([CoreSchemaSets::class], SchemaSetProvider::class);
        }
        $this->app->bindIf(AuthorityVerifier::class, static function (Container $app): AuthorityVerifier {
            $verifier = Config::get('tariffler.authority.verifier') ?? UnavailableAuthorityVerifier::class;
            if (! is_string($verifier) || $verifier === AuthorityVerifier::class || ! is_a($verifier, AuthorityVerifier::class, true)) {
                throw new InvalidArgumentException('Tariffler authority.verifier must implement AuthorityVerifier.');
            }

            return $app->make($verifier);
        });
    }

    public function boot(): void
    {
        // S21: Never auto-load vendor migrations by default in host applications.
        if (config('packman.schema.auto_load_migrations', false) === true) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }
}
