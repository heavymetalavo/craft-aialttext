<?php

namespace heavymetalavo\craftaialttext;

use CraftCms\Cms\Cp\CommandPalette\ActionRegistry;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use heavymetalavo\craftaialttext\Commands\{GenerateAll, GenerateMissing, GenerateSingle, GenerateSome, GenerateStats};
use heavymetalavo\craftaialttext\models\Settings;
use heavymetalavo\craftaialttext\services\CommandPaletteActions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the parts of the plugin that have to be in place before Craft loads plugins.
 *
 * Registers the plugin's console commands, CP template root, and action routes early.
 * Craft also registers them when it loads the enabled plugin. The action controller
 * checks that the plugin is enabled because the early routes are always registered.
 *
 * Laravel discovers this provider through Composer, separately from Craft's plugin class.
 */
class AiAltTextBootstrapProvider extends ServiceProvider
{
    private const HANDLE = 'ai-alt-text';

    public function register(): void
    {
        // Merge the Craft 5 and Laravel-root config locations into Craft 6's plugin config.
        // Craft loads these overrides into the settings model and preserves project config on save.
        $legacy = config('ai-alt-text', []);
        $current = config('craft.ai-alt-text', []);
        $environment = $this->app->environment();
        $overrides = array_replace($legacy, $legacy['*'] ?? [], $legacy[$environment] ?? [], $current);

        if (isset($overrides['langdockModelFamily'])) {
            $overrides['langdockModelAuthor'] ??= $overrides['langdockModelFamily'];
            unset($overrides['langdockModelFamily']);
        }

        config(['craft.ai-alt-text' => array_intersect_key($overrides, get_class_vars(Settings::class))]);
    }

    public function boot(TemplateRoots $templateRoots, ActionRegistry $actions): void
    {
        $this->registerCpTemplateRoot($templateRoots);

        if ($this->app->runningInConsole()) {
            $this->commands([
                GenerateSingle::class,
                GenerateSome::class,
                GenerateMissing::class,
                GenerateAll::class,
                GenerateStats::class,
            ]);
        }

        $this->registerActionRoutes();
        $actions->register(self::HANDLE, fn ($user, CommandPaletteActions $provider) => $provider->items($user));
    }

    /**
     * Registers `src/templates` as the control panel template root, so the bulk actions
     * utility's `ai-alt-text/_utility` resolves.
     *
     * Craft's HasViews concern registers the same directory when the plugin boots. Doing it here
     * as well means the root is in place whether or not the plugin has loaded yet, and TemplateRoots
     * keys roots by path, so the two registrations don't produce a duplicate.
     */
    private function registerCpTemplateRoot(TemplateRoots $templateRoots): void
    {
        $templateRoots->register(TemplateMode::Cp, self::HANDLE, __DIR__ . '/templates');
    }

    /**
     * Registers routes/actions.php under Craft's action-trigger prefixes.
     *
     * These fallback routes need a session, an authenticated user and CP permission.
     * The controller enforces the same permissions on routes registered by Craft.
     */
    private function registerActionRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $path = dirname(__DIR__) . '/routes/actions.php';

        if (! is_file($path)) {
            return;
        }

        $routes = $this->app->get(Routes::class);

        $prefixes = array_unique([
            $routes->joinRoutePrefix([$routes->cpActionTriggerRoutePrefix(), self::HANDLE]),
            $routes->joinRoutePrefix([$routes->actionTriggerRoutePrefix(), self::HANDLE]),
        ]);

        foreach ($prefixes as $prefix) {
            Route::middleware(['web', 'craft', 'craft.cp', 'auth', 'can:accessCp'])
                ->prefix($prefix)
                ->group($path);
        }
    }
}
