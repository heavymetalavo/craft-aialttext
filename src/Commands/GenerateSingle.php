<?php

namespace heavymetalavo\craftaialttext\Commands;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Facades\{Plugins, Sites};
use heavymetalavo\craftaialttext\services\AiAltTextService;
use Illuminate\Console\Command;

/**
 * Generate AI alt text for a single asset by ID.
 *
 * Usage: php artisan ai-alt-text:single {assetId} [--site-id=]
 */
class GenerateSingle extends Command
{
    use CraftCommand;

    protected $signature = 'ai-alt-text:single
        {assetId : The ID of the asset to process}
        {--site-id= : Site ID (defaults to primary site)}';

    protected $description = 'Generate AI alt text for a single asset';

    public function handle(AiAltTextService $service): int
    {
        if (!Plugins::isPluginEnabled('ai-alt-text')) {
            $this->error('AI Alt Text is disabled or uninstalled.');
            return self::FAILURE;
        }

        $positiveInteger = ['options' => ['min_range' => 1]];
        $assetId = filter_var($this->argument('assetId'), FILTER_VALIDATE_INT, $positiveInteger);
        if ($assetId === false) {
            $this->error('Asset ID must be a positive integer.');
            return self::INVALID;
        }

        $siteIdOption = $this->option('site-id');
        if ($siteIdOption !== null || $this->input->hasParameterOption('--site-id', true)) {
            $siteId = filter_var($siteIdOption, FILTER_VALIDATE_INT, $positiveInteger);
            if ($siteId === false || !Sites::getSiteById($siteId)) {
                $this->error('Invalid site ID.');
                return self::INVALID;
            }
        } else {
            $siteId = Sites::getCurrentSite()->id;
        }

        $this->info("Generating AI alt text for single asset...");

        $asset = Asset::find()->id($assetId)->siteId($siteId)->one();
        if (!$asset) {
            $this->error("Asset with ID {$assetId} not found for site {$siteId}");
            return self::FAILURE;
        }

        if ($asset->kind !== FileKind::Image->value) {
            $this->error("Asset {$assetId} is not an image");
            return self::FAILURE;
        }

        $this->line("Processing: {$asset->filename} (ID: {$asset->id})");

        try {
            if (($reason = $service->exclusionReason($asset)) !== null) {
                $this->warn("Alt text was skipped for {$asset->filename}: $reason.");
                return self::SUCCESS;
            }

            if (!$service->createJob($asset, true, $siteId)) {
                $this->error("Nothing was generated: the asset is already queued, is not an image, or is an SVG while SVG processing is off or Craft's image driver can't read SVGs");
                return self::FAILURE;
            }

            $this->info('Alt text generated');

            if ($service->queuesOtherSites()) {
                $this->line('The other sites have been queued.');
                $this->comment('Check the queue status with: php artisan queue:monitor');
            }

            return self::SUCCESS;
        } catch (\Exception $e) {
            $this->error("Error processing alt text generation: {$e->getMessage()}");
            return self::FAILURE;
        }
    }
}
