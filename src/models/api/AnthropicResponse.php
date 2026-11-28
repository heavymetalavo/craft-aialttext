<?php

namespace heavymetalavo\craftaialttext\models\api;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Support\Json;
use Exception;
use Illuminate\Support\Facades\Log;

/**
 * Anthropic Response Model
 *
 * Represents a response from the Anthropic API.
 */
class AnthropicResponse extends Component
{
    public string $outputText = '';
    public ?array $content = null;
    public ?array $error = null;
    private ?array $rawData = null;
    private string $providerLabel = 'Anthropic';

    /**
     * Names the provider in this model's messages, which read as Anthropic's unless told otherwise.
     */
    public function setProviderLabel(string $label): self
    {
        $this->providerLabel = $label;
        return $this;
    }

    /**
     * Parse the API response and populate the model properties
     */
    public function parseResponse(string $responseBody): bool
    {
        try {
            $responseData = Json::decode($responseBody);
            $this->rawData = $responseData;

            $this->outputText = '';
            $this->content = null;
            $this->error = null;

            if (isset($responseData['type']) && $responseData['type'] === 'error') {
                $errorMessage = isset($responseData['error']['message'])
                    ? $responseData['error']['message']
                    : Json::encode($responseData['error']);
                $this->setError($errorMessage, $responseData['error'] ?? null);
                return false;
            }

            if (!empty($responseData['content'])) {
                $this->content = $responseData['content'];
                foreach ($responseData['content'] as $contentBlock) {
                    if (isset($contentBlock['type']) && $contentBlock['type'] === 'text') {
                        $this->outputText = trim($contentBlock['text']);
                        break;
                    }
                }
            } else {
                Log::warning('Could not find content in ' . $this->providerLabel . ' response: ' . Json::encode($responseData));
                $this->setError('Could not parse response from ' . $this->providerLabel . ' API.');
                return false;
            }

            return $this->validate();
        } catch (Exception|\TypeError $e) {
            Log::error('Failed to parse ' . $this->providerLabel . ' response: ' . $e->getMessage());
            $this->setError('Failed to parse response: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Set an error message on the response
     */
    public function setError(string $message, ?array $details = null): void
    {
        $this->error = [
            'message' => $message,
            'details' => $details,
        ];
    }

    /**
     * Get the raw response data
     */
    public function getRawData(): ?array
    {
        return $this->rawData;
    }

    /**
     * @inheritdoc
     */
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'outputText' => ['nullable', 'string'],
        ]);
    }

    /**
     * Checks if the response contains an error.
     */
    public function hasError(): bool
    {
        return $this->error !== null;
    }

    /**
     * Gets the error message from the response.
     */
    public function getErrorMessage(): string
    {
        return $this->error['message'] ?? '';
    }

    /**
     * Gets the generated text from the response.
     */
    public function getText(): string
    {
        return $this->outputText;
    }

    /**
     * @inheritdoc
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        $data = parent::toArray($fields, $expand, $recursive);

        if ($this->error) {
            $data['error'] = $this->error;
        }

        return $data;
    }
}
