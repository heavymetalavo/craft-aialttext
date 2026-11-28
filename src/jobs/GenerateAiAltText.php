<?php

namespace heavymetalavo\craftaialttext\jobs;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Queries\Exceptions\ElementNotFoundException;
use CraftCms\Cms\Queue\Job;
use heavymetalavo\craftaialttext\AiAltText;
use heavymetalavo\craftaialttext\errors\RateLimitException;
use heavymetalavo\craftaialttext\services\AiAltTextService;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Generate Alt Text queue job
 */
class GenerateAiAltText extends Job
{
    /**
     * @var int[] Other sites that share the site's alt text, saved with the same result. A plain property with a
     * default rather than a promoted one, so a job queued before it existed still unserializes with it set.
     */
    public array $sharedSiteIds = [];

    public int $rateLimitRetries = 0;

    public function __construct(
        public int $assetId,
        public int $siteId,
        array $sharedSiteIds = [],
        public ?string $description = null,
    ) {
        parent::__construct();
        $this->sharedSiteIds = $sharedSiteIds;
    }

    /**
     * Prevent duplicate jobs for the same asset + site combination from running concurrently.
     */
    public function middleware(): array
    {
        return [...parent::middleware(), new WithoutOverlapping("{$this->assetId}-{$this->siteId}")];
    }

    /**
     * Rate-limited jobs are dispatched again with a delay. Other errors fail the job.
     *
     * @throws ElementNotFoundException
     * @throws Throwable
     */
    public function handle(): void
    {
        $service = app(AiAltTextService::class);
        $asset = Asset::find()->id($this->assetId)->siteId($this->siteId)->one();

        if (!$asset) {
            throw new ElementNotFoundException("Asset not found: $this->assetId");
        }

        if (($reason = $service->exclusionReason($asset)) !== null) {
            Log::info("Skipping alt text generation for asset $this->assetId: $reason");
            return;
        }

        $maxRetries = AiAltText::settings()->maxRateLimitRetries;

        if ($maxRetries > 0 && ($wait = $service->rateLimitWait()) > 0) {
            $this->requeue($wait, $this->rateLimitRetries);
            return;
        }

        try {
            $altText = $service->generateAltText($asset, $this->siteId, $this->sharedSiteIds);
        } catch (Throwable $e) {
            $rateLimit = RateLimitException::find($e);
            if ($rateLimit === null || $this->rateLimitRetries >= $maxRetries) {
                throw $e;
            }

            $delay = min($rateLimit->retryAfter ?? 30 * 2 ** min(7, $this->rateLimitRetries), 3600);
            $service->pauseForRateLimit($delay);
            $retry = $this->rateLimitRetries + 1;
            Log::warning("Rate limited generating alt text for asset $this->assetId, trying again in {$delay}s (retry $retry of $maxRetries): " . $e->getMessage());
            $this->requeue($delay, $retry);
            return;
        }

        Log::info("Successfully generated alt text for asset $this->assetId: " . $altText);
    }

    private function requeue(int $delay, int $rateLimitRetries): void
    {
        $job = new self($this->assetId, $this->siteId, $this->sharedSiteIds, $this->description);
        $job->rateLimitRetries = $rateLimitRetries;
        dispatch($job->delay($delay));
    }

    protected function defaultDescription(): string
    {
        return $this->description ?? 'Generate alt text';
    }
}
