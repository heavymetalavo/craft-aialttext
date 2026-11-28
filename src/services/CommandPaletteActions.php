<?php

namespace heavymetalavo\craftaialttext\services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Cp\CommandPalette\CommandPaletteItem;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Support\Facades\{Plugins, Sites};
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Contracts\CraftUser;
use heavymetalavo\craftaialttext\AiAltText;
use heavymetalavo\craftaialttext\utilities\AiAltTextUtility;
use Illuminate\Http\Request;

class CommandPaletteActions
{
    public function __construct(
        private readonly Request $request,
        private readonly AiAltTextService $service,
        private readonly RequestedSite $requestedSite,
    ) {}

    /** @return iterable<CommandPaletteItem> */
    public function items(CraftUser $user): iterable
    {
        if (!Plugins::isPluginEnabled('ai-alt-text') || !$user->can('accessCp')) {
            return;
        }

        if ($user->can(AiAltText::PERMISSION_BULK_ACTIONS)) {
            yield (new CommandPaletteItem())
                ->id('ai-alt-text-bulk')
                ->label(AiAltText::t('AI Alt Text: Review coverage and run bulk actions'))
                ->icon('eye')
                ->href(Url::cpUrl('utilities/' . AiAltTextUtility::id()));
        }

        $asset = $this->currentAsset($user);
        if ($asset === null || $this->service->getConfigurationError() !== null
            || $this->service->exclusionReason($asset) !== null
            || ($this->service->isSvg($asset) && !$this->service->canProcessSvgs())
        ) {
            return;
        }

        $hasAltText = (string)$asset->alt !== '';
        $action = [
            'type' => 'http',
            'method' => 'POST',
            'url' => Url::actionUrl('ai-alt-text/generate/palette-asset'),
            'body' => [
                'assetId' => $asset->id,
                'siteId' => $asset->siteId,
                'overwrite' => $hasAltText,
            ],
        ];

        if ($hasAltText) {
            $action['confirm'] = AiAltText::t('Replace the existing alt text on this site and any sites that share it?');
        }

        yield (new CommandPaletteItem())
            ->id('ai-alt-text-current-asset')
            ->label(AiAltText::t('AI Alt Text: Generate for this asset'))
            ->hint($asset->getSite()->name)
            ->icon('language')
            ->action($action)
            ->reload();
    }

    private function currentAsset(CraftUser $user): ?Asset
    {
        // Craft fetches the palette actions on open. The browser's Referer identifies the editor.
        $page = parse_url($this->request->headers->get('referer', ''));
        $origin = parse_url($this->request->getSchemeAndHttpHost());
        foreach (['scheme', 'host', 'port'] as $part) {
            if (($page[$part] ?? null) !== ($origin[$part] ?? null)) {
                return null;
            }
        }

        $prefix = preg_quote(parse_url(Url::cpUrl('assets/edit'), PHP_URL_PATH), '~');
        if (!preg_match("~^$prefix/([1-9][0-9]*)(?:-[^/]+)?/?$~D", $page['path'] ?? '', $matches)) {
            return null;
        }

        parse_str($page['query'] ?? '', $query);
        if (array_intersect(['draftId', 'revisionId', 'provisional'], array_keys($query))) {
            return null;
        }

        if (array_key_exists('siteId', $query)) {
            $siteId = filter_var($query['siteId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $site = $siteId === false ? null : Sites::getSiteById($siteId, true);
        } elseif (array_key_exists('site', $query)) {
            $site = is_string($query['site']) ? Sites::getSiteByHandle($query['site'], true) : null;
        } else {
            $site = $this->requestedSite->get();
        }

        if ($site === null || (Sites::isMultiSite() && !$user->can("editSite:$site->uid"))) {
            return null;
        }

        $asset = Asset::find()->id($matches[1])->siteId($site->id)->kind(FileKind::Image->value)->one();

        return $asset && $user->can('view', $asset) && $asset->canSave($user->asElement()) ? $asset : null;
    }
}
