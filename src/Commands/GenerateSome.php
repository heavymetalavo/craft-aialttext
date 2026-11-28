<?php

namespace heavymetalavo\craftaialttext\Commands;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Console\CraftCommand;
use heavymetalavo\craftaialttext\services\AiAltTextService;
use Illuminate\Console\Command;

class GenerateSome extends Command
{
    use CraftCommand;
    use ProcessesAssets;

    protected $signature = 'ai-alt-text:some
        {assetIds : Comma-separated asset IDs}
        {--site-id= : Specific site ID to process (defaults to all sites)}
        {--batch-size=500 : Number of asset IDs to load per batch}
        {--force : Skip confirmation prompt even for large asset counts}';

    protected $description = 'Queue AI alt text generation for the listed image asset IDs';

    public function handle(AiAltTextService $service): int
    {
        $parts = preg_split('/\s*,\s*/', trim($this->argument('assetIds')));
        $ids = [];
        foreach ($parts as $part) {
            $id = ctype_digit($part)
                ? filter_var(ltrim($part, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($id === false) {
                $this->error('Pass the asset IDs as a comma-separated list of numbers, e.g. 71,72,83');
                return self::INVALID;
            }
            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));
        $result = $this->processAssets($service, includeWithAltText: true, onlyAssetIds: $ids);

        if ($result === self::SUCCESS) {
            $usableIds = Asset::find()->kind('image')->id($ids)->siteId($this->option('site-id') ?: '*')->ids();
            $unusableIds = array_diff($ids, $usableIds);
            if ($unusableIds) {
                $this->warn('Not image assets on the targeted site(s), so not queued: ' . implode(', ', $unusableIds));
            }
        }

        return $result;
    }
}
