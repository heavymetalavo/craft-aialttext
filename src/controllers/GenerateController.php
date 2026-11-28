<?php

namespace heavymetalavo\craftaialttext\controllers;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\{Plugins, Sites, Volumes};
use Exception;
use heavymetalavo\craftaialttext\AiAltText;
use heavymetalavo\craftaialttext\jobs\GenerateAiAltTextForAssets;
use heavymetalavo\craftaialttext\services\AiAltTextService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Generate Controller
 *
 * Handles CP actions for generating AI alt text.
 * Routes are defined in routes/actions.php.
 */
class GenerateController
{
    use RespondsWithFlash;

    public function __construct(
        protected Request $request,
    ) {}

    /**
     * Generate AI alt text for a single asset, from its action menu. asSuccess() and asFailure() answer a JSON request
     * with the message, and the asset editor's request with a flash message and a redirect back to the asset.
     */
    public function actionSingleAsset(bool $palette = false): Response
    {
        abort_unless(Plugins::isPluginEnabled('ai-alt-text'), 404);
        abort_unless($this->request->user()?->can('accessCp'), 403);

        $positiveInteger = ['options' => ['min_range' => 1]];
        $assetId = filter_var($this->request->input('assetId'), FILTER_VALIDATE_INT, $positiveInteger);
        $siteId = filter_var($this->request->input('siteId'), FILTER_VALIDATE_INT, $positiveInteger);

        if ($assetId === false || $siteId === false) {
            return $this->asFailure(AiAltText::t('A valid asset ID and site ID are required.'));
        }

        $asset = Asset::find()->id($assetId)->siteId($siteId)->one();
        if (!$asset) {
            return $this->asFailure(t('Asset not found', category: 'ai-alt-text'));
        }

        // Check the user can save this asset (covers assets uploaded by other users too).
        // Craft has both a user model and a user element; the auth guard and craftUser() both
        // return the model, while Element::canSave() requires the element and TypeErrors on the
        // model. asElement() bridges the two. (Craft's own code pairs craftUser() with the
        // Elements service's canSave($element, $user), which does accept the model.)
        $craftUser = $this->request->craftUser();
        $user = $craftUser?->asElement();

        if ($palette) {
            $site = Sites::getSiteById($siteId, true);
            abort_unless($site && $craftUser?->can('view', $asset)
                && (!Sites::isMultiSite() || $craftUser->can("editSite:$site->uid")), 403);
        }

        if (!$user || !$asset->canSave($user)) {
            Log::warning('AI Alt Text: Permission denied', [
                'userId' => $user?->id,
                'assetId' => $assetId,
            ]);

            return $this->asFailure(t('You do not have permission to save this asset', category: 'ai-alt-text'));
        }

        if ($palette && (string)$asset->alt !== '' && !$this->request->boolean('overwrite')) {
            return $this->asFailure(AiAltText::t('This image already has alt text. Reopen the command palette and confirm replacement.'));
        }

        try {
            $service = app(AiAltTextService::class);

            if (($reason = $service->exclusionReason($asset)) !== null) {
                return $this->asFailure(AiAltText::t('Alt text was skipped for {filename}: {reason}.', ['filename' => $asset->filename, 'reason' => $reason]));
            }

            if (!$service->createJob($asset, true, skipSaveTranslatedResultsToEachSiteSetting: $palette)) {
                return $this->asFailure(t('Nothing was generated: the asset is already queued, is not an image, or is an SVG while SVG processing is off or Craft\'s image driver can\'t read SVGs', category: 'ai-alt-text'));
            }

            // This site is generated inline, but the other sites are queued when translated
            // results are saved to each site, so say so rather than imply it's all done.
            return $this->asSuccess(!$palette && $service->queuesOtherSites()
                ? t('Alt text generated. The other sites have been queued.', category: 'ai-alt-text')
                : t('Alt text generated', category: 'ai-alt-text'));
        } catch (Exception $e) {
            Log::error('Error processing alt text generation: ' . $e->getMessage());

            return $this->asFailure($e->getMessage());
        }
    }

    /**
     * Queue alt text generation for all image assets without existing alt text.
     */
    public function actionGenerateAssetsWithoutAltText(): RedirectResponse
    {
        return $this->queueBulkGeneration(false);
    }

    /**
     * Queue alt text generation for ALL image assets.
     */
    public function actionGenerateAllAssets(): RedirectResponse
    {
        return $this->queueBulkGeneration(true);
    }

    /**
     * Queues a batched job per site that fans out into one job per asset, so the request returns
     * immediately whatever the number of assets.
     *
     * @param bool $includeExisting Whether to include assets that already have alt text
     */
    private function queueBulkGeneration(bool $includeExisting): RedirectResponse
    {
        abort_unless(Plugins::isPluginEnabled('ai-alt-text'), 404);

        // The routes are POST-only, so a GET is rejected with a 405 before reaching here.
        abort_unless($this->request->user()?->can('accessCp'), 403);
        // Require permission to run bulk actions
        abort_unless($this->request->user()?->can(AiAltText::PERMISSION_BULK_ACTIONS), 403);

        $redirect = redirect(cp_url('utilities/ai-alt-text-bulk-actions'));

        // Refuse up front rather than queueing jobs that would each fail with the same error
        $service = app(AiAltTextService::class);
        $configurationError = $service->getConfigurationError();

        if ($configurationError !== null) {
            $this->flashError($configurationError);
            return $redirect;
        }

        $siteId = null;
        $siteName = null;

        if ($this->request->has('siteId')) {
            $siteId = filter_var($this->request->input('siteId'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $site = $siteId === false ? null : Sites::getSiteById($siteId);

            if ($site === null) {
                $this->flashError(AiAltText::t('Invalid site ID.'));
                return $redirect;
            }

            $sites = [$site];
            $siteName = $site->name;
        } else {
            $sites = Sites::getAllSites()->all();
        }

        $volumeUid = $this->request->input('volumeUid');
        $path = $this->request->input('path');
        $volume = is_string($volumeUid) && $volumeUid !== '' ? Volumes::getVolumeByUid($volumeUid) : null;
        if ($this->request->has('volumeUid') && $volume === null) {
            $this->flashError(AiAltText::t('Invalid volume.'));
            return $redirect;
        }

        if ($this->request->has('path')) {
            if (!is_string($path) && $path !== null) {
                $this->flashError(AiAltText::t('Invalid path.'));
                return $redirect;
            }

            $path = trim($path ?? '', "/ \t");
            $error = $volume ? $service->scopePathError($path) : AiAltText::t('Choose a volume for the path.');
            if ($error !== null) {
                $this->flashError($error);
                return $redirect;
            }
        }

        try {
            foreach ($sites as $site) {
                dispatch(new GenerateAiAltTextForAssets(
                    siteId: $site->id,
                    includeExisting: $includeExisting,
                    allSites: $siteId === null,
                    volumeId: $volume?->id,
                    path: $path,
                ));
            }
        } catch (Exception $e) {
            Log::error('Error queueing bulk alt text generation: ' . $e->getMessage());
            $this->flashError(AiAltText::t('Error: {message}', ['message' => $e->getMessage()]));
            return $redirect;
        }

        if ($volume) {
            $scope = $volume->handle . ($path !== null ? "/$path" : '');
            $message = $siteName !== null
                ? AiAltText::t('Queueing alt text generation for {scope} on site {site}. Watch the queue for progress.', ['scope' => $scope, 'site' => $siteName])
                : AiAltText::t('Queueing alt text generation for {scope} across all sites. Watch the queue for progress.', ['scope' => $scope]);
        } else {
            $message = $siteName !== null
                ? AiAltText::t('Queueing alt text generation for site {site}. Watch the queue for progress.', ['site' => $siteName])
                : AiAltText::t('Queueing alt text generation across all sites. Watch the queue for progress.');
        }

        session()->flash('cp-notification-notice', [$message, ['icon' => 'info', 'iconLabel' => t('Notice')]]);

        return $redirect;
    }

    /**
     * Flashes an error notification for the control panel.
     */
    private function flashError(string $message): void
    {
        session()->flash('cp-notification-error', [$message, ['icon' => 'alert', 'iconLabel' => t('Error')]]);
    }
}
