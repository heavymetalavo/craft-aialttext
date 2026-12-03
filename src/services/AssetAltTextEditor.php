<?php

namespace heavymetalavo\craftaialttext\services;

use Craft;
use craft\db\{Query, Table};
use craft\elements\Asset;
use craft\events\{DefineElementEditorHtmlEvent, ModelEvent};
use craft\helpers\Html;
use yii\web\Response;

class AssetAltTextEditor
{
    public static function addVersionInput(DefineElementEditorHtmlEvent $event): void
    {
        $asset = $event->element;
        $containerId = Craft::$app->getRequest()->getHeaders()->get('X-Craft-Container-Id');
        if (!$containerId || $event->static || !$asset instanceof Asset || !$asset->id || $asset->kind !== Asset::KIND_IMAGE) {
            return;
        }

        // Record the value the editor saw so saving another field cannot restore stale alt text.
        $event->html .= Html::hiddenInput('aiAltTextVersion', self::version($asset->alt), [
            'data-ai-alt-text-version' => true,
        ]);
    }

    public static function guardSave(ModelEvent $event): void
    {
        $asset = $event->sender;
        $request = Craft::$app->getRequest();
        if (!$event->isValid || !$asset->id || $asset->propagating || $request->getIsConsoleRequest() ||
            !$request->getIsCpRequest() || !$request->getHeaders()->has('X-Craft-Namespace')) {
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
        $response->on(Response::EVENT_BEFORE_SEND, static function() use ($response, $savedAltText) {
            $summary = $response->data['errorSummary'] ?? null;
            if ($response->statusCode !== 400 || !is_string($summary)) {
                return;
            }

            $summaryWarning = Html::encode(Craft::t('ai-alt-text', 'Alt text changed while this asset was open.'));
            $label = Html::tag('strong', Html::encode(Craft::t('ai-alt-text', 'Current saved alt text')), [
                'style' => ['display' => 'block'],
            ]);
            $savedText = Html::tag('span', Html::encode($savedAltText), [
                'style' => ['display' => 'block', 'white-space' => 'pre-wrap', 'overflow-wrap' => 'anywhere'],
            ]);
            $response->data['errorSummary'] = preg_replace_callback(
                '/(<a\b[^>]*\bdata-field-error-key="alt"[^>]*>).*?(<\/a>)/s',
                static fn(array $match) => $match[1] . $summaryWarning . $match[2] . $label . $savedText,
                $summary,
                1,
            );
        });
    }

    public static function version(?string $altText): string
    {
        // Treat different line endings and empty values as equivalent to avoid false conflicts.
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $altText ?? ''));
    }
}
