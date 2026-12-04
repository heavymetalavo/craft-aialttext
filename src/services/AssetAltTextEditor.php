<?php

namespace heavymetalavo\craftaialttext\services;

use Craft;
use craft\db\{Query, Table};
use craft\elements\Asset;
use craft\events\{DefineElementEditorHtmlEvent, ModelEvent};
use craft\helpers\Html;
use craft\web\CpScreenResponseBehavior;
use heavymetalavo\craftaialttext\AiAltText;
use yii\web\Response;

class AssetAltTextEditor
{
    public static function prepareEditor(DefineElementEditorHtmlEvent $event): void
    {
        $asset = $event->element;
        if ($event->static || !$asset instanceof Asset || !$asset->id || $asset->kind !== Asset::KIND_IMAGE) {
            return;
        }

        // Keep the original version when Craft redisplays submitted values after a failed save.
        $request = Craft::$app->getRequest();
        $submittedVersion = $request->getIsPost() ? $request->getBodyParam('aiAltTextVersion') : null;
        $version = is_string($submittedVersion) ? $submittedVersion : self::version($asset->alt);
        $event->html .= Html::hiddenInput('aiAltTextVersion', $version, [
            'data-ai-alt-text-version' => true,
        ]);

        // Craft can add the slideout's namespace after rendering the field in this hook.
        $inputName = Craft::$app->getView()->namespaceInputName('alt');
        $event->html = preg_replace_callback(
            '/<textarea\b[^>]*\sname="(?:alt|' . preg_quote(Html::encode($inputName), '/') . ')"[^>]*>.*?<\/textarea>/s',
            static function(array $match) use ($asset): string {
                if (!AiAltText::getInstance()->aiAltTextService->hasQueuedGeneration($asset)) {
                    return $match[0];
                }

                $message = Craft::t('ai-alt-text', 'Alt text generation is queued or running for this site. It may replace alt text you save before it finishes.');
                return $match[0] . Html::tag('p', Html::encode($message), [
                    'class' => 'warning',
                    'data-ai-alt-text-queued' => true,
                ]);
            },
            $event->html,
            1,
        );
    }

    public static function guardSave(ModelEvent $event): void
    {
        $asset = $event->sender;
        $request = Craft::$app->getRequest();
        if (!$event->isValid || !$asset->id || $asset->propagating || $request->getIsConsoleRequest() ||
            !$request->getIsCpRequest()) {
            return;
        }

        $seenVersion = $request->getBodyParam('aiAltTextVersion');
        if (!is_string($seenVersion) || !is_string($request->getBodyParam('alt'))) {
            return;
        }

        // The event's asset already contains the submitted edits. Read from the primary so a
        // lagging replica cannot hide an alt text update from the conflict check.
        $savedAltText = Craft::$app->getDb()->useMaster(static fn() => (new Query())->select('alt')->from(Table::ASSETS_SITES)
            ->where(['assetId' => $asset->id, 'siteId' => $asset->siteId])->scalar());
        if ($savedAltText === false) {
            return;
        }

        $savedVersion = self::version($savedAltText);
        if ($seenVersion === $savedVersion || self::version($asset->alt) === $savedVersion) {
            return;
        }

        $event->isValid = false;
        if ($savedAltText === null || $savedAltText === '') {
            $asset->addError('alt', Craft::t('ai-alt-text', 'The saved alt text was cleared while this asset was open. To keep it empty, clear this field and save again.'));
            return;
        }

        $asset->addError('alt', Craft::t('ai-alt-text', 'Alt text changed while this asset was open. Review the saved value in the error summary. To keep it, copy it into this field and save again.'));

        // Put the saved value below the summary's field link so it stays selectable and
        // keeps the asterisks and line breaks that inline field errors can lose.
        $response = Craft::$app->getResponse();
        $response->on(Response::EVENT_BEFORE_SEND, static function() use ($response, $savedAltText): void {
            $summary = $response->data['errorSummary'] ?? null;
            if ($response->statusCode === 400 && is_string($summary)) {
                $response->data['errorSummary'] = self::withSavedAltText($summary, $savedAltText);
                return;
            }

            // The full-page editor rerenders with the submitted model instead of returning JSON.
            $screen = $response->getBehavior(CpScreenResponseBehavior::NAME);
            if ($screen instanceof CpScreenResponseBehavior && $screen->errorSummary !== null) {
                $summary = $screen->errorSummary;
                $screen->errorSummary(static fn() => self::withSavedAltText(is_callable($summary) ? $summary() : $summary, $savedAltText));
            }
        });
    }

    private static function withSavedAltText(string $summary, string $savedAltText): string
    {
        $summaryWarning = Html::encode(Craft::t('ai-alt-text', 'Alt text changed while this asset was open.'));
        $label = Html::tag('strong', Html::encode(Craft::t('ai-alt-text', 'Current saved alt text')), [
            'style' => ['display' => 'block'],
        ]);
        $savedText = Html::tag('span', Html::encode($savedAltText), [
            'style' => ['display' => 'block', 'white-space' => 'pre-wrap', 'overflow-wrap' => 'anywhere'],
        ]);

        return preg_replace_callback(
            '/(<a\b[^>]*\bdata-field-error-key="alt"[^>]*>).*?(<\/a>)/s',
            static fn(array $match) => $match[1] . $summaryWarning . $match[2] . $label . $savedText,
            $summary,
            1,
        );
    }

    public static function version(?string $altText): string
    {
        // Treat different line endings and empty values as equivalent to avoid false conflicts.
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $altText ?? ''));
    }
}
