<?php

namespace heavymetalavo\craftaialttext\services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Support\Json;
use Exception;
use GuzzleHttp\Exception\{GuzzleException, RequestException};
use heavymetalavo\craftaialttext\AiAltText;
use heavymetalavo\craftaialttext\errors\RateLimitException;
use heavymetalavo\craftaialttext\models\api\{ChatCompletionsRequest, ChatCompletionsResponse};
use heavymetalavo\craftaialttext\models\Settings;
use Illuminate\Support\Facades\Log;

/**
 * Chat Completions API Service
 *
 * The base for every provider that serves the Chat Completions API (`POST {baseUrl}/chat/completions`), the format
 * OpenAI introduced and many hosts and model makers copied. It builds the request, sends it, reads the response and
 * generates the alt text, as ResponsesApiService does for the Responses API and MessagesApiService for the Messages API.
 *
 * A provider extends it to say where it lives (`baseUrl`), which settings it reads (`applySettings()`,
 * `imageDetailLevel()`) and what to call itself in log lines and messages (`providerLabel`). It can also adjust the
 * places where hosts differ: image sizing (`visionTransformParams()`) and the headers it sends (`extraHeaders()`).
 *
 * Hosts differ most in their error bodies. One whose errors carry `type: invalid_request_error` when it can't fetch an
 * image URL has the request retried with the image as base64. A host that doesn't, or that ignores image URLs it
 * can't fetch rather than failing, sends base64 from the start, as HuggingFaceService does.
 */
abstract class ChatCompletionsApiService extends ApiService
{
    /**
     * @var string The API key, read from the plugin settings by applySettings().
     */
    protected string $apiKey;

    /**
     * @var string The model name, as the provider names it, read from the plugin settings by applySettings().
     */
    protected string $model;

    /**
     * @var string The provider's base URL without a trailing slash, such as `https://router.huggingface.co/v1`. The
     * request goes to `{baseUrl}/chat/completions`. Set by the provider's default or by applySettings().
     */
    protected string $baseUrl;

    /**
     * Headers to send beside the authorization, for a host that takes extras.
     *
     * @return array<string, string>
     */
    protected function extraHeaders(): array
    {
        return [];
    }

    /**
     * Constructor
     *
     * Initializes the service with the API key and model from the plugin settings.
     *
         */
    public function __construct()
    {
        $this->applySettings(AiAltText::settings());
        parent::__construct();
    }

    /**
     * Reads the API key and model from the plugin settings, and sets the base URL if it depends on them.
     */
    abstract protected function applySettings(Settings $settings): void;

    /**
     * The `detail` value (`low`, `high` or `auto`) used for images larger than 512px on either side.
     * Smaller images are sent as `low`, the request model's default.
     */
    abstract protected function imageDetailLevel(): string;

    /**
     * Sends a request to the Chat Completions API
     *
     * This method handles the communication with the API, including:
     * - API call execution
     * - Response parsing
     * - Error handling
     *
     * @param array $requestData The request data to send
     * @return ChatCompletionsResponse The response, which carries the error if the call failed. This method doesn't throw.
     */
    protected function sendRequest(array $requestData): ChatCompletionsResponse
    {
        $requestStartedAt = null;

        try {
            $url = $this->baseUrl . '/chat/completions';
            $this->logRequest($url, $requestData);

            $requestStartedAt = microtime(true);
            $response = $this->client->post($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                    ...$this->extraHeaders(),
                ],
                'json' => $requestData,
            ]);

            $responseBody = (string)$response->getBody();
            $this->logResponse($url, $response->getStatusCode(), $responseBody, microtime(true) - $requestStartedAt);

            // Create response model and parse the response
            $responseModel = (new ChatCompletionsResponse())->setProviderLabel($this->providerLabel);
            if (!$responseModel->parseResponse($responseBody)) {
                // If parsing failed, make sure we have an error message
                if (!$responseModel->hasError()) {
                    $responseModel->setError('Failed to parse ' . $this->providerLabel . ' API response');
                }
                $errorMsg = 'Response parsing failed: ' . $responseModel->getErrorMessage();
                Log::warning($errorMsg);
            }

            // Make sure the response model is valid
            if (!$responseModel->validate()) {
                $errorMsg = 'Response validation failed: ' . Json::encode($responseModel->errors()->toArray());
                Log::warning($errorMsg);
                // Set error if not already set
                if (!$responseModel->hasError()) {
                    $responseModel->setError($errorMsg);
                }
            }

            return $responseModel;

        } catch (Exception $e) {
            if ($requestStartedAt !== null) {
                Log::debug(sprintf(
                    '%s API request failed after %.3fs',
                    $this->providerLabel,
                    microtime(true) - $requestStartedAt
                ));
            }

            $errorResponse = new ChatCompletionsResponse();

            // Check if this is a Guzzle exception with a response
            if ($e instanceof RequestException && $e->hasResponse()) {
                // Get the response body and parse it
                $responseBody = (string) $e->getResponse()->getBody();
                $errorData = json_decode($responseBody, true);
                $errorData = is_array($errorData) ? $errorData : [];

                // Some hosts answer 429 when the account is out of credit (`insufficient_quota`), which waiting
                // won't fix, so that fails straight away rather than being retried as a rate limit
                $outOfCredit = in_array('insufficient_quota', [$errorData['error']['code'] ?? null, $errorData['error']['type'] ?? null], true);
                if ($e->getResponse()->getStatusCode() === 429 && !$outOfCredit) {
                    $errorResponse->rateLimitedFor = RateLimitException::retryAfter($e->getResponse()) ?? 0;
                }

                // Extract just the error message from the response. Some hosts report errors as a flat
                // {"message": "..."} or {"error": "..."} rather than an error object.
                $apiErrorMessage = (is_array($errorData['error'] ?? null) ? ($errorData['error']['message'] ?? null) : ($errorData['error'] ?? null))
                    ?? $errorData['message'] ?? null;
                if (is_string($apiErrorMessage)) {
                    $errorMsg = $this->providerLabel . ' API error: ' . $apiErrorMessage;
                    Log::error($this->providerLabel . ' API error: ' . trim($responseBody));

                    $errorResponse->setError($errorMsg, is_array($errorData['error'] ?? null) ? $errorData['error'] : null);
                    return $errorResponse;
                }

                // A body that isn't JSON, such as an HTML error page from a proxy in front of the API, is shown as plain
                // text with its status, rather than as Guzzle's message with the page's markup in it
                $bodyText = trim(preg_replace('/\s+/', ' ', strip_tags($responseBody)));
                if ($bodyText !== '') {
                    Log::error($this->providerLabel . ' API error: ' . mb_strimwidth($bodyText, 0, 500, '…'));

                    $errorResponse->setError(sprintf('%s API error (HTTP %d): %s', $this->providerLabel, $e->getResponse()->getStatusCode(), mb_strimwidth($bodyText, 0, 200, '…')));
                    return $errorResponse;
                }
            }

            // Fall back to generic error handling
            Log::error($this->providerLabel . ' API request failed: ' . $e->getMessage());

            $errorResponse->setError($e->getMessage());
            return $errorResponse;
        }
    }

    /**
     * The transform that scales an image to the model's limits before it is sent. This is the sizing for OpenAI's
     * models, which suits any host serving them. A host that serves other authors' models can override it to size
     * their images the way those models need.
     *
     * OpenAI Vision: max 2048px long edge (API handles short edge scaling internally), max 512MB payload, max 1536 patches.
     * Patch budget based on detail:high tiling — each 512px tile costs 170 tokens + 85 base.
     */
    protected function visionTransformParams(Asset $asset): array
    {
        return $this->getVisionTransformParams($asset, maxLongEdge: 2048, maxFileSizeMb: 512, maxPatches: 1536);
    }

    /**
     * Generates alt text for an asset using a vision model through the Chat Completions API
     *
     * This method:
     * - Creates the necessary request structure with text prompt and image
     * - Sends the request to the provider
     * - Processes the response
     * - Handles any errors that occur during the process
     *
     * @param Asset $asset The asset to generate alt text for
     * @param int|null $siteId The site the alt text is for, which sets the language of the prompt's site variables
     * @param bool $forceBase64 Send the image as base64 instead of a URL the provider has to fetch
     * @return string The generated alt text, or an empty string if the asset is skipped or the model returned no text
     * @throws GuzzleException
     * @throws Exception If the request is invalid or the provider returns an error
     */
    public function generateAltText(Asset $asset, ?int $siteId = null, bool $forceBase64 = false): string
    {
        // Validate image support using the parent base service method
        if (!$this->validateImageSupport($asset)) {
            return '';
        }

        // Set by flattenTransparency() if this image's transparent areas are filled
        $this->transparencyFill = null;

        $transformParams = $this->visionTransformParams($asset);

        // Detect animation and SVG on the original file before choosing the output format.
        $isAnimated = $this->isAnimated($asset);
        $isSvg = app(AiAltTextService::class)->isSvg($asset);
        // Transparent images are flattened here, as models don't reliably see transparency, see getFlattenedBase64()
        $flattenedBase64 = ($isAnimated || $isSvg) ? null : $this->getFlattenedBase64($asset, $transformParams);

        // Animated frames and images with a flattened background are rendered here as JPEGs.
        // Looking up a Craft transform's MIME type can queue an unused transform.
        $mimeType = match (true) {
            $isAnimated || $flattenedBase64 !== null => 'image/jpeg',
            $isSvg => 'image/' . $this->convertedFormat(),
            default => $asset->getMimeType($transformParams ?: null),
        };

        if (!$this->isAcceptedMimeType($mimeType)) {
            throw new Exception("Asset transform produced unsupported MIME type: $mimeType. Supported formats are: " . implode(', ', self::ACCEPTED_MIME_TYPES));
        }

        // Animated images, SVGs and transparent images are rendered here and sent as base64.
        $useBase64 = $forceBase64 || AiAltText::settings()->sendImagesAsBase64
            || $isAnimated || $isSvg || $flattenedBase64 !== null;
        $imageUrl = $useBase64 ? null : $this->getTransformedUrl($asset, $transformParams);

        // If we have a URL, resolve root-relative URLs to the site base; leave absolute URLs as-is
        if (!empty($imageUrl)) {
            $imageUrl = $this->resolveAssetUrl($asset, $imageUrl);
        }

        $imageUrls = [$imageUrl];

        // If no public URL is available, or base64 is forced
        if (!$imageUrl) {
            $base64Images = match (true) {
                $flattenedBase64 !== null => [$flattenedBase64],
                $isAnimated => $this->getFramesBase64($asset, $transformParams),
                $isSvg => [$this->getSvgBase64($asset, $transformParams)],
                default => [$this->getAssetBase64String($asset, $transformParams)],
            };
            // Replace URL with data strings
            $imageUrls = array_map(fn(string $base64Image) => "data:$mimeType;base64,$base64Image", $base64Images);
            $imageUrl = $imageUrls[0];
        }

        // Use the configured detail level for images over 512px on either side. Smaller images keep the request
        // model's default, `low`.
        $width = $asset->getWidth();
        $height = $asset->getHeight();
        $detail = null;
        if ($width > 512 || $height > 512) {
            $detail = $this->imageDetailLevel();
        }

        $prompt = $this->resolvePrompt($asset, $siteId);

        // Log asset info for debugging
        Log::info('Generating alt text with ' . $this->providerLabel . ' for asset: ' . $asset->filename . ' (' . (str_starts_with($imageUrl, 'data:') ? substr($imageUrl, 0, 30) . '…' : $imageUrl) . ')');

        // Create and populate the request model
        $request = new ChatCompletionsRequest();
        $request->model = $this->model;
        $request->setInstructions($prompt)
            ->setPrompt($this->generateTrigger(count($imageUrls)))
            ->setImageUrls($imageUrls);

        // Only set detail if the image is large enough
        if ($detail !== null) {
            $request->setDetail($detail);
        }

        // Validate the request
        if (!$request->validate()) {
            throw new Exception('Invalid request: ' . Json::encode($request->errors()->toArray()));
        }

        // Send the request
        $response = $this->sendRequest($request->toArray());

        // Check for errors from the API
        if ($response->hasError()) {
            $errorDetails = $response->error['details'] ?? null;
            $isBase64 = strpos($imageUrl, 'data:') === 0;

            if ($errorDetails && isset($errorDetails['type']) && $errorDetails['type'] === 'invalid_request_error' && !$forceBase64 && !$isBase64) {
                Log::warning('Can access the asset URL, but the provider could not, forcing base64 fallback');
                return $this->generateAltText($asset, $siteId, true);
            }

            if ($response->rateLimitedFor !== null) {
                throw new RateLimitException($response->getErrorMessage(), $response->rateLimitedFor ?: null);
            }

            throw new Exception($response->getErrorMessage());
        }

        // If output is empty, log and return empty string
        if (empty($response->outputText)) {
            Log::warning('No alt text was generated for asset: ' . $asset->filename);
            return '';
        }

        return $response->getText();
    }
}
