<?php

namespace heavymetalavo\craftaialttext\services;

use CraftCms\Cms\Support\Env;
use heavymetalavo\craftaialttext\models\Settings;

/**
 * Google API Service
 *
 * Gemini models through the Gemini API's Interactions API, with an API key from Google AI Studio. Everything
 * else (building the request, sending it, reading the response) is in InteractionsApiService.
 */
class GoogleService extends InteractionsApiService
{
    protected string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta';
    protected string $providerLabel = 'Google';

    /**
     * @inheritdoc
     */
    protected function applySettings(Settings $settings): void
    {
        $this->apiKey = Env::parse($settings->googleApiKey);
        // The settings page saves an empty field as an empty string rather than the default, so fall back to it here
        $this->model = Env::parse($settings->googleModel) ?: Settings::DEFAULT_GOOGLE_MODEL;
    }

    /**
     * @inheritdoc
     */
    protected function requestHeaders(): array
    {
        return [
            'x-goog-api-key' => $this->apiKey,
            'Content-Type' => 'application/json',
        ];
    }
}
