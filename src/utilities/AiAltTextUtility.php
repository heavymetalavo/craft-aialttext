<?php
namespace heavymetalavo\craftaialttext\utilities;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Support\Facades\{HtmlStack, Sites, Volumes};
use CraftCms\Cms\Utility\Utility;
use Exception;
use heavymetalavo\craftaialttext\services\AiAltTextService;
use Illuminate\Support\Facades\Log;

use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * AI Alt Text Utility
 */
class AiAltTextUtility extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return t('AI Alt Text Bulk Actions', category: 'ai-alt-text');
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'ai-alt-text-bulk-actions';
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return 'eye';
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        $assets = __DIR__ . '/../web/assets/utility/dist';
        HtmlStack::css(file_get_contents("$assets/utility.css"), key: 'ai-alt-text-utility');
        HtmlStack::script(file_get_contents("$assets/utility.js"), key: 'ai-alt-text-utility');

        $sites = Sites::getAllSites();

        $service = app(AiAltTextService::class);
        $totalAssetsWithAltTextForAllSites = 0;
        $totalAssetsWithoutAltTextForAllSites = 0;
        $totalExcludedForAllSites = 0;
        $totalExcludedWithAltForAllSites = 0;
        $siteAltTextCounts = [];

        foreach ($sites as $site) {
            $siteAltTextCounts[$site->id] = [
                'total' => 0,
                'with' => 0,
                'without' => 0,
                'excluded' => 0,
                'excludedWith' => 0,
                'coverage' => null,
            ];

            try {
                // Excluded assets are left out, as no alt text is generated for them
                $totalImageAssets = $service->withoutExcluded(Asset::find()
                    ->kind('image')
                    ->siteId($site->id))
                    ->count();

                $withAltCount = $service->withoutExcluded(Asset::find()
                    ->kind('image')
                    ->siteId($site->id)
                    ->hasAlt(true))
                    ->count();

                $withoutAltCount = $totalImageAssets - $withAltCount;
                $excludedCount = $service->countExcluded($site->id);
                $excludedWithAltCount = $service->countExcluded($site->id, null, true);

                $siteAltTextCounts[$site->id] = [
                    'total' => $totalImageAssets + $excludedCount,
                    'with' => $withAltCount,
                    'without' => $withoutAltCount,
                    'excluded' => $excludedCount,
                    'excludedWith' => $excludedWithAltCount,
                    'coverage' => $totalImageAssets > 0 ? ($withAltCount / $totalImageAssets * 100) : null,
                ];

                $totalAssetsWithAltTextForAllSites += $withAltCount;
                $totalAssetsWithoutAltTextForAllSites += $withoutAltCount;
                $totalExcludedForAllSites += $siteAltTextCounts[$site->id]['excluded'];
                $totalExcludedWithAltForAllSites += $excludedWithAltCount;
            } catch (Exception $e) {
                Log::error("Error counting assets for site {$site->name}: " . $e->getMessage());
            }
        }

        $totalForAllSites = $totalAssetsWithAltTextForAllSites + $totalAssetsWithoutAltTextForAllSites;

        // The same counts for each volume, added up across the sites like the all-sites row above
        $volumes = Volumes::getAllVolumes();
        $volumeAltTextCounts = [];

        foreach ($volumes as $volume) {
            $counts = ['with' => 0, 'without' => 0, 'excluded' => 0, 'excludedWith' => 0, 'coverage' => null];

            try {
                foreach ($sites as $site) {
                    $totalImageAssets = $service->withoutExcluded($service->withinScope(Asset::find()
                        ->kind('image')
                        ->siteId($site->id), $volume))
                        ->count();
                    $withAltCount = $service->withoutExcluded($service->withinScope(Asset::find()
                        ->kind('image')
                        ->siteId($site->id)
                        ->hasAlt(true), $volume))
                        ->count();

                    $counts['with'] += $withAltCount;
                    $counts['without'] += $totalImageAssets - $withAltCount;
                    $counts['excluded'] += $service->countExcluded($site->id, $volume);
                    $counts['excludedWith'] += $service->countExcluded($site->id, $volume, true);
                }

                $counted = $counts['with'] + $counts['without'];
                $counts['coverage'] = $counted > 0 ? ($counts['with'] / $counted * 100) : null;
            } catch (Exception $e) {
                Log::error("Error counting assets for volume {$volume->handle}: " . $e->getMessage());
            }

            $counts['total'] = $counts['with'] + $counts['without'] + $counts['excluded'];
            $volumeAltTextCounts[$volume->id] = $counts;
        }

        return template(
            'ai-alt-text/_utility',
            [
                'totalAssetsWithAltTextForAllSites' => $totalAssetsWithAltTextForAllSites,
                'totalAssetsWithoutAltTextForAllSites' => $totalAssetsWithoutAltTextForAllSites,
                'coverageForAllSites' => $totalForAllSites > 0 ? ($totalAssetsWithAltTextForAllSites / $totalForAllSites * 100) : null,
                'sites' => $sites,
                'siteAltTextCounts' => $siteAltTextCounts,
                'totalExcludedForAllSites' => $totalExcludedForAllSites,
                'totalExcludedWithAltForAllSites' => $totalExcludedWithAltForAllSites,
                'volumes' => $volumes,
                'volumeAltTextCounts' => $volumeAltTextCounts,
            ]
        );
    }
}
