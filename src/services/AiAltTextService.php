<?php

namespace heavymetalavo\craftaialttext\services;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\MenuItemType;
use CraftCms\Cms\Element\Events\{ElementActionMenuDescriptorsResolving, ElementActionMenuItemsResolving};
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\{Elements, Images, Sites, Volumes};
use CraftCms\Cms\Support\Url;
use Exception;
use heavymetalavo\craftaialttext\AiAltText;
use heavymetalavo\craftaialttext\jobs\GenerateAiAltText as GenerateAiAltTextJob;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\{Cache, DB};
use Imagick;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * AI Alt Text Service
 *
 * Main service class for generating alt text using AI.
 * This service coordinates between the provider services and Craft CMS assets.
 */
#[Singleton]
class AiAltTextService
{
    /**
     * Generates or queues alt text for an asset, once for each group of sites that share it (see
     * sitesSharingAltText()): the current site's group straight away or as a queued job, and, when
     * Save translated results for each site is on, a queued job for each other group.
     *
     * @param Asset $asset The asset to create a job for
     * @param bool $saveCurrentSiteOffQueue Whether to process the current site off queue
     * @param int|null $currentSiteId The current site ID
     * @param bool $skipExistingJobCheck Whether to skip the check for existing jobs (useful for bulk operations)
     * @param bool $skipSaveTranslatedResultsToEachSiteSetting Whether to only do the current site's group, whatever the setting
     * @param string[]|null $existingJobs Pending job descriptions to check against (see pendingJobDescriptions()), so bulk callers can fetch them once instead of per asset
     * @return bool Whether anything was generated or queued, false if the asset was skipped
     * @throws Exception
     */
    public function createJob(Asset $asset, $saveCurrentSiteOffQueue = false, $currentSiteId = null, $skipExistingJobCheck = false, $skipSaveTranslatedResultsToEachSiteSetting = false, ?array $existingJobs = null): bool
    {
        if (($reason = $this->exclusionReason($asset)) !== null) {
            Log::info("Not generating alt text for {$asset->filename} (ID: {$asset->id}): $reason");
            return false;
        }

        if ($asset->kind !== FileKind::Image->value) {
            Log::info(AiAltText::t('{filename} (ID: {id}) is not an image', ['filename' => $asset->filename, 'id' => $asset->id]));
            return false;
        }

        // Skip SVG assets if SVG processing is off, or Craft's image driver can't read them
        if ($this->isSvg($asset) && !$this->canProcessSvgs()) {
            Log::debug("Skipping alt text generation for SVG asset {$asset->id} because SVG processing is off or Craft's image driver can't read SVGs.");
            return false;
        }

        $assetSiteId = (int)($currentSiteId ?? $asset->siteId);
        $siteGroups = $this->siteIdsBySharedAltText($asset);
        if ($assetSiteId !== $asset->siteId && !in_array($assetSiteId, array_merge(...array_values($siteGroups)), true)) {
            $assetSiteId = $asset->siteId;
        }

        $hasPlusOneSite = Sites::getAllSites()->count() > 1;

        // Check if there's already a job for this element
        if (!$skipExistingJobCheck) {
            $existingJobs ??= $this->pendingJobDescriptions();

            if ($this->hasPendingJob($existingJobs, $this->jobMarker($asset->id, $assetSiteId, $hasPlusOneSite))) {
                // Logged rather than flashed: callers report the skip themselves, and this also runs in queue jobs
                Log::info(AiAltText::t('{filename} (ID: {id}.{siteMessageSuffix}) is already being processed within an existing queued job. Please wait for the existing job to finish before attempting to process it again.', [
                    'filename' => $asset->filename,
                    'id' => $asset->id,
                    'siteMessageSuffix' => $hasPlusOneSite ? " Site: $assetSiteId." : "",
                ]));
                return false;
            }
        }

        $saveTranslatedResultsToEachSite = $skipSaveTranslatedResultsToEachSiteSetting
            ? false
            : AiAltText::settings()->saveTranslatedResultsToEachSite;

        // Sites that share alt text are generated once. The first set is the current site's, led by it.
        $siteSets = $this->sitesSharingAltText($siteGroups, $assetSiteId);
        $sharedSiteIds = array_slice(array_shift($siteSets), 1);

        if ($saveCurrentSiteOffQueue) {
            $this->generateAltText($asset, $assetSiteId, $sharedSiteIds);

            if (!$saveTranslatedResultsToEachSite) {
                return true;
            }
        }

        // Queue the current site's job unless generateAltText() already handled it off queue
        // above, in which case queueing it here would generate (and pay for) it a second time.
        if (!$saveCurrentSiteOffQueue) {
            dispatch(new GenerateAiAltTextJob(
                assetId: $asset->id,
                siteId: $assetSiteId,
                sharedSiteIds: $sharedSiteIds,
                description: $this->jobDescription($asset, $assetSiteId, $hasPlusOneSite),
            ))->afterCommit();
        }

        if (!$saveTranslatedResultsToEachSite) {
            return true;
        }

        // Queue a job for each set of *other* sites that share alt text, generated for the set's first site
        // and saved to the rest. The current site's set is always already handled above — either inline via
        // generateAltText() or by the dispatch above — so it must never be queued again here.
        foreach ($siteSets as $siteIds) {
            $siteId = array_shift($siteIds);

            // Skip sets that already have a pending job for this asset
            if ($existingJobs !== null && $this->hasPendingJob($existingJobs, $this->jobMarker($asset->id, $siteId, $hasPlusOneSite))) {
                continue;
            }

            dispatch(new GenerateAiAltTextJob(
                assetId: $asset->id,
                siteId: $siteId,
                sharedSiteIds: $siteIds,
                description: $this->jobDescription($asset, $siteId, $hasPlusOneSite),
            ))->afterCommit();
        }

        return true;
    }

    /**
     * Handles an asset in a bulk run for its group of sites that share alt text (see siteIdsBySharedAltText()),
     * so the group costs one request at most:
     *
     * - In a run for missing alt text, alt text a site in the group already has is copied to the ones without.
     * - Otherwise one job is queued, generating for one site and saving to the group. In an all-sites run
     *   that's the group's first site, and the group's other sites are skipped.
     *
     * @param Asset $asset The asset, on the site the run reached it on
     * @param bool $includeExisting Whether the run includes assets that already have alt text
     * @param bool $allSites Whether the run covers every site, rather than just the asset's
     * @param string[]|null $existingJobs Pending job descriptions for the duplicate-job check
     * @return string `queued`, `copied`, `excluded`, or `skipped` when an earlier site sharing its alt text handles
     * it, a job is already queued, or the asset isn't eligible
     * @throws Exception
     */
    public function createBulkJob(Asset $asset, bool $includeExisting, bool $allSites, ?array $existingJobs = null): string
    {
        if (($reason = $this->exclusionReason($asset)) !== null) {
            Log::info("Skipping {$asset->filename} (ID: {$asset->id}) in a bulk run: $reason");
            return 'excluded';
        }

        $siteIds = $this->siteIdsBySharedAltText($asset)[$this->sharedAltTextKey($asset)];

        if (!$includeExisting) {
            $siteAssets = collect(Asset::find()->id($asset->id)->siteId($siteIds)->all())->keyBy('siteId');
            // In site order, so the alt text copied is the first site's that has some
            $existingAltText = collect($siteIds)->map(fn(int $siteId) => $siteAssets[$siteId]->alt ?? null)->filter()->first();

            if ($existingAltText !== null) {
                foreach ($siteAssets as $siteAsset) {
                    if (empty($siteAsset->alt)) {
                        $siteAsset->alt = $existingAltText;

                        if (!Elements::saveElement($siteAsset, true, false)) {
                            throw new Exception("Failed to copy alt text for asset: {$siteAsset->filename} (site {$siteAsset->siteId})");
                        }
                    }
                }

                return 'copied';
            }
        }

        if ($allSites && $siteIds[0] !== $asset->siteId) {
            return 'skipped';
        }

        // The caller has already chosen the sites, so skip the saveTranslatedResultsToEachSite fan-out
        return $this->createJob($asset, false, $asset->siteId, false, true, $existingJobs) ? 'queued' : 'skipped';
    }

    /**
     * The regular expression for an excluded path, which can use `*` for any characters, including across folders, and
     * matches the path itself, or, as a folder, everything in it, ignoring case.
     * e.g. `staff*` matches `staff/amy.jpg` and `staffing/bob.jpg`, and `*.svg` matches every SVG.
     */
    private static function pathPatternRegex(string $pattern): string
    {
        return '~^' . strtr(preg_quote($pattern, '~'), ['\\*' => '.*']) . '(?:/.*)?$~iu';
    }

    /**
     * The IDs of a volume's assets whose path matches a path pattern, as a subquery, in SQL. The same rule as
     * pathPatternRegex(): the path itself, or as a folder, everything in it.
     */
    private function pathMatchIds(int $volumeId, string $pattern): Builder
    {
        $like = mb_strtolower(strtr($pattern, ['!' => '!!', '%' => '!%', '_' => '!_', '*' => '%']));
        $query = DB::table(Table::ASSETS . ' as a')
            ->select('a.id')
            ->join(Table::VOLUMEFOLDERS . ' as f', 'f.id', '=', 'a.folderId')
            ->where('a.volumeId', $volumeId);
        $grammar = $query->getGrammar();
        $folder = "COALESCE(" . $grammar->wrap('f.path') . ", '')";
        $filename = $grammar->wrap('a.filename');
        $assetPath = DB::connection()->getDriverName() === 'sqlite'
            ? "LOWER($folder || $filename)"
            : "LOWER(CONCAT($folder, $filename))";

        return $query->where(function(Builder $query) use ($assetPath, $like) {
            $query->whereRaw("$assetPath LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("$assetPath LIKE ? ESCAPE '!'", [$like . '/%']);
        });
    }

    /**
     * Limits an asset query to one volume, or to a path in it, for a bulk run of just that part of the library. A path
     * is written, and matched, like an excluded path: a folder and everything in it, or files, with `*` for any
     * characters. It doesn't override the Excluded assets settings, see withoutExcluded().
     *
     * @param string|null $path A path in the volume, already checked by scopePathError()
     */
    public function withinScope(AssetQuery $query, Volume $volume, ?string $path = null): AssetQuery
    {
        $query->volumeId($volume->id);
        $pattern = trim($path ?? '', "/ \t");

        if ($pattern !== '') {
            $query->whereIn('assets.id', $this->pathMatchIds($volume->id, $pattern));
        }

        return $query;
    }

    /**
     * Why a path for withinScope() can't be used, or null if it can, by the rules for an excluded path.
     */
    public function scopePathError(string $path): ?string
    {
        $path = trim($path, "/ \t");

        if ($path === '') {
            return AiAltText::t('Enter a path.');
        }

        if (trim($path, '*/') === '') {
            return AiAltText::t('A path needs some text besides `*`. Leave it out to process the whole volume.');
        }

        if (preg_match('~(^|/)\.\.?(/|$)~', $path)) {
            return AiAltText::t('Paths are relative to the volume, without `.` or `..` parts.');
        }

        return null;
    }

    /**
     * Leaves the assets in excluded volumes and at excluded paths out of an asset query, in SQL, so coverage figures can count
     * what generation can reach. The same rules as exclusionReason().
     */
    public function withoutExcluded(AssetQuery $query): AssetQuery
    {
        $settings = AiAltText::settings();

        $volumeIds = [];
        foreach ($settings->excludedVolumes as $uid) {
            if ($volume = Volumes::getVolumeByUid($uid)) {
                $volumeIds[] = $volume->id;
            }
        }

        if ($volumeIds) {
            $query->whereNotIn('assets.volumeId', $volumeIds);
        }

        foreach ($settings->excludedPaths as $row) {
            $pattern = trim($row['path'] ?? '', "/ \t");
            $volume = Volumes::getVolumeByUid($row['volumeUid'] ?? '');

            if ($pattern === '' || !$volume) {
                continue;
            }

            $query->whereNotIn('assets.id', $this->pathMatchIds($volume->id, $pattern));
        }

        return $query;
    }

    /**
     * How many image assets on a site the Excluded volumes and Excluded paths settings leave out of the coverage
     * figures, in one volume if given, and only those that already have alt text if $withAlt.
     */
    public function countExcluded(int $siteId, ?Volume $volume = null, bool $withAlt = false): int
    {
        $settings = AiAltText::settings();

        if (empty($settings->excludedVolumes) && empty($settings->excludedPaths)) {
            return 0;
        }

        $all = Asset::find()->kind(FileKind::Image->value)->siteId($siteId);

        if ($volume) {
            $this->withinScope($all, $volume);
        }

        if ($withAlt) {
            $all->hasAlt(true);
        }

        return $all->count() - $this->withoutExcluded(clone $all)->count();
    }

    /**
     * Why no alt text is generated for an asset under the Excluded assets settings, or null if it isn't excluded.
     * This covers every way of generating: bulk runs, upload and file replacement, and generating for chosen assets.
     *
     * - Its volume is an excluded volume.
     * - Its path in the volume matches an excluded path: a volume and a path in it, e.g. `staff`, for a folder and
     *   everything in it, or `*.svg`, for files. `*` is a wildcard for any characters, including across folders.
     *
     * @return string|null The reason, e.g. `its volume is excluded`
     */
    public function exclusionReason(Asset $asset): ?string
    {
        $settings = AiAltText::settings();
        if ((!$settings->excludedVolumes && !$settings->excludedPaths) || !$asset->getVolumeId()) {
            return null;
        }

        $volume = $asset->getVolume();

        if (in_array($volume->uid, $settings->excludedVolumes, true)) {
            return "its volume ($volume->handle) is excluded";
        }

        // A broken folder ID means no path exclusion, rather than an error that could fail an upload
        try {
            // e.g. `staff/sub/amy.jpg` for a file in the sub folder of the staff folder, and `amy.jpg` in the root
            $path = ltrim(($asset->getFolder()->path ?? '') . $asset->getFilename(), '/');
        } catch (RuntimeException) {
            $path = null;
        }

        foreach ($settings->excludedPaths as $row) {
            $pattern = trim($row['path'] ?? '', "/ \t");
            if ($path !== null && $pattern !== '' && ($row['volumeUid'] ?? null) === $volume->uid
                && preg_match(self::pathPatternRegex($pattern), $path)
            ) {
                return "it matches the excluded path ($volume->handle/$pattern)";
            }
        }

        return null;
    }

    /**
     * @return int[]
     */
    private function supportedSiteIds(Asset $asset): array
    {
        $supported = [];
        foreach ($asset->getSupportedSites() as $site) {
            if (is_int($site)) {
                $supported[] = $site;
            } elseif ($site['propagate'] ?? true) {
                $supported[] = $site['siteId'];
            }
        }
        // Use Craft's site order so a bulk run and the sharing group agree on which site goes first.
        return Sites::getAllSites()->pluck('id')->intersect($supported)->values()->all() ?: [$asset->siteId];
    }

    /**
     * The asset's sites, in sets that share alt text (see siteIdsBySharedAltText()). The current
     * site's set comes first, led by the current site.
     *
     * @param int[][] $siteGroups
     * @return int[][] Site IDs
     */
    private function sitesSharingAltText(array $siteGroups, int $currentSiteId): array
    {
        $currentSet = [$currentSiteId];
        $otherSets = [];

        foreach ($siteGroups as $siteIds) {
            if (in_array($currentSiteId, $siteIds, true)) {
                $currentSet = [$currentSiteId, ...array_diff($siteIds, [$currentSiteId])];
            } else {
                $otherSets[] = $siteIds;
            }
        }

        return [$currentSet, ...$otherSets];
    }

    /**
     * The asset's site IDs, by the alt text they share: the same key under the volume's Alternative
     * Text Translation Method (see sharedAltTextKey()). Keyed by that, with the sites in site order, e.g.
     * `['en-GB' => [5], 'de-DE' => [4], 'fr-FR' => [6, 8]]` on a volume set to Translate for each language,
     * where sites 6 and 8 are both French.
     *
     * @return int[][]
     */
    private function siteIdsBySharedAltText(Asset $asset): array
    {
        $siteAssets = Asset::find()->id($asset->id)->site('*')->status(null)->indexBy('siteId')->all();
        $siteAssets[$asset->siteId] = $asset;
        // Older assets can be missing from sites that their volume currently propagates to.
        $localized = array_values(array_intersect($this->supportedSiteIds($asset), array_keys($siteAssets)));

        if ($asset->getVolume()->altTranslationMethod === TranslationMethod::None) {
            return [$this->sharedAltTextKey($asset) => $localized];
        }

        $siteIds = [];
        foreach ($localized as $siteId) {
            $siteIds[$this->sharedAltTextKey($siteAssets[$siteId])][] = $siteId;
        }

        return $siteIds;
    }

    /**
     * The key shared by the sites that share an asset's alt text, for the asset on one of them: Craft's
     * alt translation key, so for example every site in a site group, or every site on a Not translatable
     * volume, shares one alt text, in the language of the site it's generated for.
     */
    private function sharedAltTextKey(Asset $siteAsset): string
    {
        return $siteAsset->getAltTranslationKey();
    }

    /**
     * The descriptions of the jobs in the queue that haven't finished, failed or been cancelled, for the
     * duplicate-job check in createJob().
     *
     * @return string[]
     */
    public function pendingJobDescriptions(): array
    {
        return app(JobProgress::class)->getJobInfo()
            ->reject(fn($job) => in_array($job->status, [JobStatus::Failed, JobStatus::Cancelled], true))
            ->pluck('description')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Whether any of the pending job descriptions ends with the given marker. The untranslated marker is
     * always the end of the description (see jobDescription()), so a translation or a filename can't
     * affect the match, and "ID: 1" can't match "ID: 12".
     *
     * @param string[] $descriptions
     */
    private function hasPendingJob(array $descriptions, string $marker): bool
    {
        foreach ($descriptions as $description) {
            if (str_ends_with($description, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The untranslated, machine-matchable end of a queued job's description, which the
     * duplicate-job check in createJob() compares against. The site is only named on multisite installs.
     */
    private function jobMarker(int $assetId, int $siteId, bool $multiSite): string
    {
        return " (ID: $assetId." . ($multiSite ? " Site: $siteId." : '') . ')';
    }

    /**
     * A queued job's description: translated text, then the untranslated marker.
     */
    private function jobDescription(Asset $asset, int $siteId, bool $multiSite): string
    {
        return AiAltText::t('Generating alt text for {filename}', [
            'filename' => $asset->filename,
        ]) . $this->jobMarker($asset->id, $siteId, $multiSite);
    }

    /**
     * Whether createJob() queues jobs for sites other than the one it was called for, so callers
     * that generate the current site inline can say the rest is still pending.
     */
    public function queuesOtherSites(): bool
    {
        return Sites::isMultiSite()
            && AiAltText::settings()->saveTranslatedResultsToEachSite;
    }

    /**
     * Returns a message describing what's missing from the provider configuration, or null if
     * generation can proceed. A missing or unrecognised provider must never fall through to OpenAI.
     */
    public function getConfigurationError(): ?string
    {
        $settings = AiAltText::settings();
        $provider = Env::parse($settings->aiProvider);
        $prompt = Env::parse($settings->prompt);

        if (!is_string($prompt) || trim($prompt) === '') {
            return AiAltText::t('The Prompt setting must resolve to non-empty text.');
        }

        if ($provider === '' || $provider === null) {
            return AiAltText::t('No AI provider is configured. Choose one in the AI Alt Text plugin settings.');
        }

        if (!in_array($provider, ['openai', 'anthropic', 'google', 'langdock', 'openrouter', 'huggingface', 'custom'], true)) {
            return AiAltText::t('"{provider}" is not a supported AI provider. Choose OpenAI, Anthropic, Google, Langdock, OpenRouter, Hugging Face or a custom endpoint in the AI Alt Text plugin settings.', ['provider' => $provider]);
        }

        // An empty Google model uses the default one, see GoogleService, so it's never missing
        [$label, $apiKey, $model] = match ($provider) {
            'anthropic' => ['Anthropic', $settings->anthropicApiKey, $settings->anthropicModel],
            'google' => ['Google', $settings->googleApiKey, \heavymetalavo\craftaialttext\models\Settings::DEFAULT_GOOGLE_MODEL],
            'langdock' => ['Langdock', $settings->langdockApiKey, $settings->langdockModel],
            'openai' => ['OpenAI', $settings->openAiApiKey, $settings->openAiModel],
            'openrouter' => ['OpenRouter', $settings->openRouterApiKey, $settings->openRouterModel],
            'huggingface' => ['Hugging Face', $settings->huggingFaceApiKey, $settings->huggingFaceModel],
            'custom' => ['Custom endpoint', $settings->customApiKey, $settings->customModel],
        };

        $apiKey = Env::parse($apiKey);

        if ($apiKey === '' || $apiKey === null) {
            return AiAltText::t('No API key is configured for the {provider} provider. Add one in the AI Alt Text plugin settings.', ['provider' => $label]);
        }

        if ($provider === 'custom' && !preg_match('#^https?://#i', (string)Env::parse($settings->customBaseUrl))) {
            return AiAltText::t('The custom endpoint needs a base URL starting with https:// or http://. Add one in the AI Alt Text plugin settings.');
        }

        if ($provider === 'custom' && !in_array(Env::parse($settings->customApiFormat), ['responses', 'messages', 'chat-completions', 'interactions'], true)) {
            return AiAltText::t('The custom endpoint API format must be the Responses API, the Messages API, the Chat Completions API or the Interactions API. Choose one in the AI Alt Text plugin settings.');
        }

        // Without this the request is built and refused, with an error that reads "Model cannot be blank"
        $model = Env::parse($model);

        if ($model === '' || $model === null) {
            return AiAltText::t('No model is configured for the {provider} provider. Set one in the AI Alt Text plugin settings.', ['provider' => $label]);
        }

        if ($provider === 'langdock' && !in_array(Env::parse($settings->langdockModelAuthor), ['anthropic', 'openai'], true)) {
            return AiAltText::t('The Langdock Model Author must be Anthropic or OpenAI. Choose one in the AI Alt Text plugin settings.');
        }

        return null;
    }

    /**
     * How many seconds jobs for the configured provider and model should wait before sending another request, because
     * one of them hit its rate limit, see pauseForRateLimit(). 0 if they needn't.
     */
    public function rateLimitWait(): int
    {
        $until = Cache::get($this->rateLimitCacheKey(), false);

        return $until === false ? 0 : max(0, (int)$until - time());
    }

    /**
     * Makes jobs for the configured provider and model wait before sending another request, so a bulk run doesn't keep
     * hitting a rate limit and slows to the rate the account allows. Shared through Craft's cache, so it reaches every
     * queue worker.
     *
     * An existing pause that would last longer is kept, so a later rate limit never shortens it.
     *
     * @param int $seconds How long to wait
     */
    public function pauseForRateLimit(int $seconds): void
    {
        $seconds = max($seconds, $this->rateLimitWait());
        Cache::put($this->rateLimitCacheKey(), time() + $seconds, $seconds);
    }

    /**
     * The cache key of a rate limit pause: one per provider and model, as limits apply per model on OpenRouter.
     */
    private function rateLimitCacheKey(): string
    {
        $settings = AiAltText::settings();
        $provider = (string)Env::parse($settings->aiProvider);
        $model = match ($provider) {
            'anthropic' => $settings->anthropicModel,
            'google' => $settings->googleModel,
            'langdock' => $settings->langdockModel,
            'openai' => $settings->openAiModel,
            'openrouter' => $settings->openRouterModel,
            'huggingface' => $settings->huggingFaceModel,
            'custom' => $settings->customModel,
            default => '',
        };

        return 'ai-alt-text:rate-limit-pause:' . md5($provider . ':' . Env::parse($model));
    }

    /**
     * Returns the service for the configured provider. Only call once getConfigurationError() is null.
     * An unrecognised provider throws an UnhandledMatchError rather than falling back to OpenAI.
     */
    private function getProviderService(): ApiService
    {
        $settings = AiAltText::settings();

        return match (Env::parse($settings->aiProvider)) {
            'anthropic' => app(AnthropicService::class),
            'google' => app(GoogleService::class),
            'langdock' => Env::parse($settings->langdockModelAuthor) === 'openai'
                ? app(LangdockOpenAiService::class)
                : app(LangdockAnthropicService::class),
            'openai' => app(OpenAiService::class),
            'openrouter' => app(OpenRouterService::class),
            'huggingface' => app(HuggingFaceService::class),
            'custom' => match (Env::parse($settings->customApiFormat)) {
                'messages' => app(CustomMessagesService::class),
                'chat-completions' => app(CustomChatCompletionsService::class),
                'interactions' => app(CustomInteractionsService::class),
                default => app(CustomResponsesService::class),
            },
        };
    }

    /**
     * Generates alt text for an asset using AI, then saves it to the asset and the sites that share it.
     *
     * @param Asset $asset The asset to generate alt text for
     * @param int|null $siteId The site ID
     * @param int[] $sharedSiteIds Other sites that share the site's alt text, saved with the same result
     * @return string The generated alt text
     * @throws Exception If the asset is invalid or alt text generation fails
     */
    public function generateAltText(Asset $asset, ?int $siteId = null, array $sharedSiteIds = []): string
    {
        if ($asset->kind !== FileKind::Image->value) {
            throw new Exception('Asset must be an image');
        }

        $error = $this->getConfigurationError();

        if ($error !== null) {
            throw new Exception($error);
        }

        $altText = $this->getProviderService()->generateAltText($asset, $siteId);

        if (empty($altText)) {
            throw new Exception('Empty alt text generated for asset: ' . $asset->filename);
        }

        // The site and the sites sharing its alt text are saved in one transaction, so if any save
        // fails - a validation error, a veto from another plugin, a DB problem - they all keep their
        // previous alt text, rather than some sites having the new value and some not.
        DB::transaction(function() use ($asset, $altText, $sharedSiteIds) {
            $asset->alt = $altText;

            Log::info("Saving AI alt text for asset {$asset->id}");

            // Not propagated, so only the sites that share its alt text get it, saved below.
            if (!Elements::saveElement($asset, true, false)) {
                throw new Exception('Failed to save alt text for asset: ' . $asset->filename);
            }

            foreach ($sharedSiteIds as $sharedSiteId) {
                $sharedAsset = Asset::find()->id($asset->id)->siteId($sharedSiteId)->one();

                // Skip sites the asset has left since the job was queued
                if (!$sharedAsset) {
                    continue;
                }

                $sharedAsset->alt = $altText;

                if (!Elements::saveElement($sharedAsset, true, false)) {
                    throw new Exception("Failed to save alt text for asset: {$asset->filename} (site $sharedSiteId)");
                }
            }
        });

        Log::info('Successfully saved alt text for asset: ' . $asset->filename);
        return $altText;
    }

    /**
     * Whether SVGs get alt text: the Process SVGs setting is on and Craft uses the Imagick image driver, which
     * getSvgBase64() renders them with. GD can't read SVGs.
     */
    public function canProcessSvgs(): bool
    {
        return AiAltText::settings()->processSvgs && $this->canReadSvgs();
    }

    public function canReadSvgs(): bool
    {
        return Images::getIsImagick() && Imagick::queryFormats('SVG') !== [];
    }

    /**
     * Determines if an asset is an SVG file.
     */
    public function isSvg(Asset $asset): bool
    {
        return $asset->getMimeType() === 'image/svg+xml';
    }

    /**
     * Determines if an asset is an AVIF file.
     */
    public function isAvif(Asset $asset): bool
    {
        return $asset->getMimeType() === 'image/avif';
    }

    /**
     * Determines if an asset is a HEIC/HEIF file.
     */
    public function isHeic(Asset $asset): bool
    {
        return in_array($asset->getMimeType(), ['image/heic', 'image/heif'], true);
    }

    /**
     * Adds a "Generate AI Alt Text" button to the per-asset action dropdown menu.
     */
    public function handleAssetActionMenuItems(ElementActionMenuItemsResolving $event): void
    {
        $asset = $event->element;

        if (!$asset instanceof Asset || $asset->kind !== 'image') {
            return;
        }

        $event->items[] = [
            'type' => MenuItemType::Button,
            // Derived from the asset and site rather than mt_rand(), so two assets on one page can't share an ID
            'id' => sprintf('action-generate-ai-alt-%s-%s', $asset->id, $asset->siteId),
            'icon' => 'language',
            'label' => t('Generate AI Alt Text', category: 'ai-alt-text'),
            // Posted to the controller by the control panel's action menu: Craft 6 beta.1 no longer loads jQuery or
            // the legacy Craft JS, so the item can't wire up a script of its own
            'action' => 'ai-alt-text/generate/single-asset',
            'params' => [
                'assetId' => $asset->id,
                'siteId' => $asset->siteId,
            ],
        ];
    }

    /**
     * Adds a "Generate AI Alt Text" item to an asset's action menu in the Inertia editor, which reads descriptors
     * that name a behavior rather than the menu items handleAssetActionMenuItems() adds.
     */
    public function handleAssetActionMenuDescriptors(ElementActionMenuDescriptorsResolving $event): void
    {
        $asset = $event->element;

        if (!$asset instanceof Asset || $asset->kind !== 'image') {
            return;
        }

        $event->items[] = [
            'label' => t('Generate AI Alt Text', category: 'ai-alt-text'),
            'icon' => 'language',
            'behavior' => [
                'type' => 'submit',
                'actionUrl' => Url::actionUrl('ai-alt-text/generate/single-asset'),
                'params' => [
                    'assetId' => $asset->id,
                    'siteId' => $asset->siteId,
                ],
            ],
        ];
    }
}
