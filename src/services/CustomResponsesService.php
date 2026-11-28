<?php

namespace heavymetalavo\craftaialttext\services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Support\Env;
use Exception;
use heavymetalavo\craftaialttext\models\Settings;

/**
 * Custom Responses API Service
 *
 * A gateway at a base URL of the site's choosing that takes OpenAI's Responses API request unchanged
 * (`POST {baseUrl}/responses`), for the Custom endpoint provider with the Responses API format. Authentication is a
 * Bearer token, and `store` is left out, as only OpenAI needs it.
 */
class CustomResponsesService extends ResponsesApiService
{
    protected string $providerLabel = 'Custom endpoint';

    /**
     * @inheritdoc
     */
    protected function applySettings(Settings $settings): void
    {
        $this->apiKey = Env::parse($settings->customApiKey);
        $this->model = Env::parse($settings->customModel);
        $this->baseUrl = rtrim(trim((string)Env::parse($settings->customBaseUrl)), '/');
    }

    /**
     * Images are always sent as base64: a gateway may not be able to fetch URLs, and the retry with base64 depends on
     * OpenAI's error `type`, which a gateway may not send.
     *
     * @inheritdoc
     * @throws Exception
     */
    public function generateAltText(Asset $asset, ?int $siteId = null, bool $forceBase64 = false): string
    {
        return parent::generateAltText($asset, $siteId, true);
    }

    /**
     * @inheritdoc
     */
    protected function imageDetailLevel(): string
    {
        return 'low';
    }

    /**
     * Images are always base64 at the `low` detail level, so they're scaled to a conservative 1024px and 5MB, as a
     * gateway may forward them to a model with a 5MB limit, such as Claude.
     *
     * @inheritdoc
     */
    protected function visionTransformParams(Asset $asset): array
    {
        return $this->getVisionTransformParams($asset, maxLongEdge: 1024, maxFileSizeMb: 5);
    }

    /**
     * No reasoning setting is sent, so each model uses its own default.
     *
     * @inheritdoc
     */
    protected function reasoningEffort(): string
    {
        return '';
    }
}
