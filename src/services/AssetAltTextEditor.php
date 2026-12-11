<?php

namespace heavymetalavo\craftaialttext\services;

use Craft;
use craft\elements\Asset;
use craft\events\DefineElementEditorHtmlEvent;
use craft\helpers\Html;
use heavymetalavo\craftaialttext\AiAltText;

class AssetAltTextEditor
{
    /**
     * Warns beside Alternative Text, on the asset page and in the slideout, when a generation job will save to this site.
     */
    public static function prepareEditor(DefineElementEditorHtmlEvent $event): void
    {
        $asset = $event->element;
        if ($event->static || !$asset instanceof Asset || !$asset->id || $asset->kind !== Asset::KIND_IMAGE) {
            return;
        }

        // Craft can add the slideout's namespace after rendering the field in this hook.
        $inputName = Craft::$app->getView()->namespaceInputName('alt');
        $event->html = preg_replace_callback(
            '/<textarea\b[^>]*\sname="(?:alt|' . preg_quote(Html::encode($inputName), '/') . ')"[^>]*>.*?<\/textarea>/s',
            static function(array $match) use ($asset): string {
                if (!AiAltText::getInstance()->aiAltTextService->hasQueuedGeneration($asset)) {
                    return $match[0];
                }

                $message = Craft::t('ai-alt-text', 'Alt text generation is queued or running for this asset on this site. Any alt text you save before it finishes will be overwritten.');
                return $match[0] . Html::tag('p', Html::encode($message), [
                    'class' => 'warning',
                    'data-ai-alt-text-queued' => true,
                ]);
            },
            $event->html,
            1,
        );
    }
}
