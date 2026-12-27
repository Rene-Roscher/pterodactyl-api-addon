<?php

namespace Xepare\PterodactylApiAddon;

use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Pterodactyl\Http\Middleware\TrimStrings;

class PterodactylApiAddonServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        // The Panel only skips trimming for file routes using the full server UUID, any
        // other identifier would strip whitespace from the file content.
        TrimStrings::skipWhen(fn (Request $request) => $request->is('api/client/servers/*/files/update'));
    }
}
