<?php

namespace heavymetalavo\craftaialttext;

use CraftCms\Cms\Asset\Events\AssetReplaced;
use CraftCms\Cms\Cp\Events\CpAlertsResolving;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Element\Events\{ElementActionsResolving, ElementActionMenuDescriptorsResolving, ElementActionMenuItemsResolving, ElementLifecyclePropagated};
use CraftCms\Cms\Ui\Controls\{Choice, Combobox, Control, Lightswitch, Number, Table, Text, Textarea};
use CraftCms\Cms\Ui\Enums\{ChoicePresentation, ControlMode};
use CraftCms\Cms\Ui\Nodes\{Field, Group, Heading, Separator, TemplateContent};
use CraftCms\Cms\Ui\{Ui, UiContext};
use CraftCms\Cms\Plugin\Plugin;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\{Env, Html};
use CraftCms\Cms\Support\Facades\{HtmlStack, Plugins, Volumes};
use heavymetalavo\craftaialttext\Commands\{GenerateAll, GenerateMissing, GenerateSingle, GenerateSome, GenerateStats};
use heavymetalavo\craftaialttext\listeners\{AddAssetActionMenuDescriptor, AddAssetActionMenuItem, AddConfigurationAlert, QueueAltTextForNewAsset, RegenerateAltTextOnReplace, RegisterAssetElementActions, RestoreFailedJobDescription};
use heavymetalavo\craftaialttext\models\Settings;
use heavymetalavo\craftaialttext\services\{AiAltTextService, HuggingFaceService, OpenRouterService};
use heavymetalavo\craftaialttext\utilities\AiAltTextUtility;
use Illuminate\Queue\Events\JobFailed;

use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * AI Alt Text Plugin
 *
 * A Craft CMS plugin that generates alt text for images using AI vision models.
 */
class AiAltText extends Plugin
{
    public string $schemaVersion = '1.2.0';
    public bool $hasCpSettings = true;

    /**
     * @var string Permission required to run the sweeping bulk actions (generate for all/missing
     * assets across sites).
     *
     * This is the permission Craft registers automatically for the bulk actions utility
     * (`utility:` + AiAltTextUtility::id()), so one checkbox under Utilities covers both
     * viewing the utility and executing its bulk actions.
     */
    public const PERMISSION_BULK_ACTIONS = 'utility:ai-alt-text-bulk-actions';

    /**
     * @var array The reasoning effort options, shared by the OpenAI, Langdock and OpenRouter settings
     */
    private const REASONING_EFFORT_OPTIONS = [
        ['label' => 'None', 'value' => 'none'],
        ['label' => 'Minimal', 'value' => 'minimal'],
        ['label' => 'Low', 'value' => 'low'],
        ['label' => 'Medium', 'value' => 'medium'],
        ['label' => 'High', 'value' => 'high'],
        ['label' => 'Extra High', 'value' => 'xhigh'],
    ];

    public array $commands = [
        GenerateSingle::class,
        GenerateSome::class,
        GenerateMissing::class,
        GenerateAll::class,
        GenerateStats::class,
    ];

    protected array $utilities = [
        AiAltTextUtility::class,
    ];

    /**
     * Event listeners, registered by Craft's HasListeners concern.
     *
     * These have to be listener classes rather than closures: `bootPlugin()` is final as of
     * Craft 6 alpha.14, so there is no longer a hook in which to register closures.
     */
    protected array $events = [
        ElementActionsResolving::class => RegisterAssetElementActions::class,
        ElementActionMenuItemsResolving::class => AddAssetActionMenuItem::class,
        ElementActionMenuDescriptorsResolving::class => AddAssetActionMenuDescriptor::class,
        JobFailed::class => RestoreFailedJobDescription::class,
        ElementLifecyclePropagated::class => QueueAltTextForNewAsset::class,
        AssetReplaced::class => RegenerateAltTextOnReplace::class,
        CpAlertsResolving::class => AddConfigurationAlert::class,
    ];

    /**
     * Translates a message and substitutes `{placeholder}` parameters.
     *
     * Craft's t() can't be relied on for the substitution. It asks the Yii translator first,
     * which returns the message untouched when the plugin's category has no registered source,
     * and then falls through to Laravel's __(), which only understands `:placeholder` syntax.
     * The net effect is that `{filename}` and friends reached the UI verbatim — the queue showed
     * jobs named "Generating alt text for {filename} (ID: {id}{siteMessageSuffix})".
     *
     * Translation still goes through t(), so a translation file would be picked up; only the
     * parameter substitution is done here.
     */
    public static function t(string $message, array $params = []): string
    {
        $translated = t($message, category: 'ai-alt-text');

        if ($params === []) {
            return $translated;
        }

        $replacements = [];
        foreach ($params as $key => $value) {
            $replacements['{' . $key . '}'] = (string) $value;
        }

        return strtr($translated, $replacements);
    }

    /**
     * Returns the plugin settings, with a fallback to loading directly from the project
     * config when the Plugins service registry hasn't been populated (e.g. in the queue
     * context where Plugin::create() may fail before registerPlugin() is called).
     */
    public static function settings(): Settings
    {
        $plugin = Plugins::getPlugin('ai-alt-text');

        $settings = $plugin instanceof self ? clone $plugin->getSettings() : new Settings();

        if (!$plugin instanceof self) {
            $settings->setAttributes(app(ProjectConfig::class)->get('plugins.ai-alt-text.settings') ?? []);
        }

        $settings->setAttributes(config('craft.ai-alt-text', []));

        return $settings;
    }

    public function getSettingsResponse(): mixed
    {
        HtmlStack::css(file_get_contents(__DIR__ . '/web/assets/settings.css'), key: 'ai-alt-text-settings');
        HtmlStack::script(file_get_contents(__DIR__ . '/web/assets/settings.js'), key: 'ai-alt-text-settings-disclosure');

        return parent::getSettingsResponse();
    }

    /**
     * @inheritdoc
     */
    protected static function createSettings(): Settings
    {
        return new Settings();
    }

    /**
     * The settings page, built with Craft's control panel forms.
     *
     * Only the chosen AI provider's fields are shown. The provider and Langdock Model Author fields
     * are reactive, so changing either posts the form back here, to be rebuilt for the new value.
     * A provider set from an environment variable shows its fields when the variable resolves to a
     * known provider, and every provider's fields when it doesn't. Hidden fields aren't posted, and
     * saving applies the posted values on top of the stored settings, so a hidden provider's
     * settings are kept.
     *
     * @inheritdoc
     */
    public function settingsUi(UiContext $context = new UiContext()): ?Ui
    {
        $config = config('craft.ai-alt-text', []);
        $values = array_replace($context->values['settings'] ?? [], $config);
        // An environment variable that isn't set parses to null
        $provider = (string) Env::parse($values['aiProvider'] ?? '');
        $author = (string) Env::parse($values['langdockModelAuthor'] ?? '');
        $isShown = fn(string $value, array $known, string $chosen) => !in_array($chosen, $known, true) || $chosen === $value;
        $providerOptions = [
            ['label' => 'Anthropic', 'value' => 'anthropic'],
            ['label' => 'OpenAI', 'value' => 'openai'],
            ['label' => 'Google', 'value' => 'google'],
            ['label' => 'Langdock', 'value' => 'langdock'],
            ['label' => 'OpenRouter', 'value' => 'openrouter'],
            ['label' => 'Hugging Face', 'value' => 'huggingface'],
            ['label' => self::t('Custom endpoint'), 'value' => 'custom'],
        ];
        $providers = array_column($providerOptions, 'value');

        $envTriggers = SelectOptions::getEnvTextExpanderTriggers();
        $envOptions = SelectOptions::getEnvSuggestions();
        $envTip = t('Type `$` to choose an environment variable.');
        $envText = fn(string $path) => Text::make($path)->textExpanderTriggers($envTriggers);
        $envSelect = fn(string $path, array $options) => Combobox::make($path)->options([...$options, ...$envOptions])->showAllOnEmpty();

        $field = static function(string $label, Control $control, ?string $warning = null) use ($config): Field {
            $key = (string)((array)$control->path())[0];
            if (array_key_exists($key, $config)) {
                $control->value($config[$key])->mode(ControlMode::ReadOnly);
                $configWarning = self::t('Set by the plugin config file. Change it there.');
                $warning = $warning === null ? $configWarning : $configWarning . ' ' . $warning;
            }

            return Field::make(self::t($label), $control)->warning($warning);
        };

        // Fetch suggestions only for the visible provider, including on Craft's reactive refresh.
        $openRouterModels = $provider === 'openrouter' ? app(OpenRouterService::class)->visionModelSuggestions()[0]['data'] ?? [] : [];
        $huggingFaceModels = $provider === 'huggingface' ? app(HuggingFaceService::class)->visionModelSuggestions()[0]['data'] ?? [] : [];
        $suggestionOptions = fn(array $suggestions) => array_map(
            fn(array $suggestion) => ['value' => $suggestion['name'], 'label' => $suggestion['name'], 'data' => ['hint' => $suggestion['hint']]],
            $suggestions
        );
        $routing = [
            ['label' => self::t('Default'), 'value' => ''],
            ['label' => self::t('Fastest'), 'value' => 'fastest'],
            ['label' => self::t('Cheapest'), 'value' => 'cheapest'],
        ];
        $hfModel = explode(':', (string)Env::parse($values['huggingFaceModel'] ?? ''), 2)[0];
        $hfProviders = array_column($huggingFaceModels, 'providers', 'name')[$hfModel] ?? [];
        $volumeOptions = Volumes::getAllVolumes()->map(fn($volume) => ['label' => $volume->name, 'value' => $volume->uid])->values()->all();

        return Ui::make([
            TemplateContent::make('quick-start', template('ai-alt-text/_settings-intro', templateMode: TemplateMode::Cp))->trusted(),

            Separator::make('settings-separator'),
            Heading::make('settings-heading', self::t('Settings')),

            $field('AI Provider', $envSelect('aiProvider', $providerOptions)->reactive())
                ->instructions(self::t("Choose which AI service to use for generating alt text. Only the chosen provider's settings are shown below."))
                ->tip($envTip),

            Group::make('provider-anthropic', [
                $field('Anthropic API Key', $envText('anthropicApiKey')->placeholder('$ANTHROPIC_API_KEY'))
                    ->instructions(self::t('The API key from your [Anthropic Console account](https://console.anthropic.com/)'))
                    ->tip($envTip),
                $field('Anthropic Model', $envText('anthropicModel')->placeholder('claude-haiku-5-5'))
                    ->instructions(self::t('The Anthropic model to use. [See available models list](https://docs.anthropic.com/en/docs/about-claude/models). E.g., `claude-haiku-5-5`.')),
                $field('Anthropic Image Detail Level', $envSelect('anthropicImageDetailLevel', [
                    ['label' => 'Low (500px x 500px)', 'value' => 'low'],
                    ['label' => 'Medium (1000px x 1000px)', 'value' => 'medium'],
                    ['label' => 'High (1568px x 1568px)', 'value' => 'high'],
                ]))
                    ->instructions(self::t('Pre-scale the image to reduce [token cost and latency](https://platform.claude.com/docs/en/build-with-claude/vision#evaluate-image-size).')),
            ])
                ->label(self::t('Anthropic Settings'))
                ->hidden(!$isShown('anthropic', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-openai', [
                $field('OpenAI API Key', $envText('openAiApiKey')->placeholder('$OPENAI_API_KEY'))
                    ->instructions(self::t('The API key from your Open AI account'))
                    ->tip($envTip),
                $field('OpenAI Model', $envText('openAiModel')->placeholder('gpt-6-luna'))
                    ->instructions(self::t('The OpenAI model used to generate the response. To find out which models are capable of vision OpenAI suggest to look [on the models page](https://platform.openai.com/docs/models) E.g., `gpt-6-luna`.')),
                $field('OpenAI Image Detail Level', $envSelect('openAiImageInputDetailLevel', [
                    ['label' => 'Low - Fast, low-cost (512px x 512px)', 'value' => 'low'],
                    ['label' => 'High - Standard high-fidelity understanding', 'value' => 'high'],
                    ['label' => 'Original - Large, dense, spatially sensitive images (gpt-5.4+)', 'value' => 'original'],
                    ['label' => 'Auto - Let the model choose', 'value' => 'auto'],
                ]))
                    ->instructions(self::t('Controls the [detail level](https://developers.openai.com/api/docs/guides/images-vision#choose-an-image-detail-level) OpenAI uses to process the image. Large images are also pre-scaled to stay within API limits. `low` is fastest and cheapest.')),
                $field('OpenAI Reasoning Effort', $envSelect('openAiReasoningEffort', self::REASONING_EFFORT_OPTIONS))
                    ->instructions(self::t('Controls the [reasoning effort](https://developers.openai.com/api/docs/guides/reasoning#reasoning-effort) value when using models that support reasoning like `o*` (e.g., `o1`) and `gpt-5*`. Lower effort favors speed and lower token usage. Which values work depends on the model: `gpt-5` models (like `gpt-5-nano` and `gpt-5-mini`) accept `minimal` but not `none` or `xhigh`, while newer models (like `gpt-6-luna`) accept `none` and `xhigh` but not `minimal`. `low` works on both.')),
            ])
                ->label(self::t('OpenAI Settings'))
                ->hidden(!$isShown('openai', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-google', [
                $field('Google API Key', $envText('googleApiKey')->placeholder('$GOOGLE_AI_API_KEY'))
                    ->instructions(self::t('An API key from [Google AI Studio](https://aistudio.google.com/api-keys).'))
                    ->tip($envTip),
                $field('Google Model', $envText('googleModel')->placeholder(Settings::DEFAULT_GOOGLE_MODEL))
                    ->instructions(self::t('A [Gemini model](https://ai.google.dev/gemini-api/docs/models) with image input. Leave it empty to use the default.')),
            ])
                ->label(self::t('Google Settings'))
                ->hidden(!$isShown('google', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-langdock', [
                $field('Langdock API Key', $envText('langdockApiKey')->placeholder('$LANGDOCK_API_KEY'))
                    ->instructions(self::t('An API key from your [Langdock workspace](https://docs.langdock.com/en/developer/overview/api-introduction). One key works for both model authors.'))
                    ->tip($envTip),
                $field('Langdock Model Author', $envSelect('langdockModelAuthor', [
                    ['label' => 'Anthropic (e.g. Claude)', 'value' => 'anthropic'],
                    ['label' => 'OpenAI (e.g. GPT)', 'value' => 'openai'],
                ])->reactive())
                    ->instructions(self::t('The author of the model below, so requests go to the matching Langdock API: `Anthropic` for models such as Claude, or `OpenAI` for models such as GPT. Only these two model authors are supported. If you choose an environment variable, it must resolve to `anthropic` or `openai`.')),
                $field('Langdock Model', $envText('langdockModel'))
                    ->instructions(self::t('The model to use, as named in Langdock. It must have vision capabilities and come from the model author above. See how to list the models in your workspace for the [Anthropic](https://docs.langdock.com/en/developer/completion-api/anthropic) or [OpenAI](https://docs.langdock.com/en/developer/completion-api/openai-responses) API.')),
                Group::make('langdock-author-openai', [
                    $field('Langdock Image Detail Level', $envSelect('langdockImageInputDetailLevel', [
                        ['label' => 'Low - Fast, low-cost (512px x 512px)', 'value' => 'low'],
                        ['label' => 'High - Standard high-fidelity understanding', 'value' => 'high'],
                        ['label' => 'Auto - Let the model choose (may use more tokens)', 'value' => 'auto'],
                    ]))
                        ->instructions(self::t('Controls the [detail level](https://developers.openai.com/api/docs/guides/images-vision#choose-an-image-detail-level) used to process the image. Large images are also pre-scaled to stay within API limits. `low` is fastest and cheapest.')),
                    $field('Langdock Reasoning Effort', $envSelect('langdockReasoningEffort', self::REASONING_EFFORT_OPTIONS))
                        ->instructions(self::t('Controls the [reasoning effort](https://developers.openai.com/api/docs/guides/reasoning#reasoning-effort) value when using models that support reasoning like `o*` (e.g., `o1`) and `gpt-5*`. Lower effort favors speed and lower token usage. Which values work depends on the model: `gpt-5` models (like `gpt-5-nano` and `gpt-5-mini`) accept `minimal` but not `none` or `xhigh`, while newer models (like `gpt-6-luna`) accept `none` and `xhigh` but not `minimal`. `low` works on both.')),
                ])
                    ->hidden(!$isShown('openai', ['anthropic', 'openai'], $author))
                    ->dependsOn('langdockModelAuthor'),
            ])
                ->label(self::t('Langdock Settings'))
                ->hidden(!$isShown('langdock', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-openrouter', [
                $field('OpenRouter API Key', $envText('openRouterApiKey')->placeholder('$OPENROUTER_API_KEY'))
                    ->instructions(self::t('An API key from your [OpenRouter account](https://openrouter.ai/keys). The account needs credit.'))
                    ->tip($envTip),
                $field('OpenRouter Model', $envSelect('openRouterModel', $suggestionOptions($openRouterModels))->placeholder('anthropic/claude-haiku-5.5'))
                    ->instructions(self::t("The model's name on OpenRouter, which starts with the model's author, e.g. `anthropic/claude-haiku-5.5` (our top pick) or `google/gemini-3.5-flash-lite`. Choose a suggested vision model with its input price, or type a model ID. [Browse vision models](https://openrouter.ai/models?input_modalities=image&output_modalities=text).")),
                $field('OpenRouter Routing', $envSelect('openRouterRouting', $routing))
                    ->instructions(self::t('Choose the fastest provider, the cheapest provider, or let OpenRouter choose. Free models use the default.')),
                $field('OpenRouter Image Detail Level', $envSelect('openRouterImageInputDetailLevel', [
                    ['label' => 'Low - Fast, low-cost (512px x 512px)', 'value' => 'low'],
                    ['label' => 'High - Standard high-fidelity understanding', 'value' => 'high'],
                    ['label' => 'Original - Large, dense, spatially sensitive images (gpt-5.4+)', 'value' => 'original'],
                    ['label' => 'Auto - Let the model choose (may use more tokens)', 'value' => 'auto'],
                ]))
                    ->instructions(self::t('Controls the [detail level](https://openrouter.ai/docs/guides/overview/multimodal/image-understanding) used to process the image. Large images are also pre-scaled to stay within API limits. `low` is fastest and cheapest. OpenAI and Gemini models use it, and in testing Qwen, GLM and Grok models ignored it. For Claude models it picks the size limit, as the Anthropic setting does.')),
                $field('OpenRouter Reasoning Effort', $envSelect('openRouterReasoningEffort', self::REASONING_EFFORT_OPTIONS))
                    ->instructions(self::t('Controls the [reasoning effort](https://openrouter.ai/docs/api_reference/responses/reasoning) value when using OpenAI models that support reasoning like `o*` (e.g., `o1`) and `gpt-5*`. Lower effort favors speed and lower token usage. Which values work depends on the model: `gpt-5` models (like `gpt-5-nano`) accept `minimal` but not `none`, while newer models (like `gpt-6-luna`) accept `none` but, directly with OpenAI, not `minimal` (OpenRouter accepted it). `low` works on both. Other models are sent no reasoning setting.')),
            ])
                ->label(self::t('OpenRouter Settings'))
                ->hidden(!$isShown('openrouter', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-huggingface', [
                $field('Hugging Face Token', $envText('huggingFaceApiKey')->placeholder('$HF_TOKEN'))
                    ->instructions(self::t('A [fine-grained token](https://huggingface.co/settings/tokens/new?ownUserPermissions=inference.serverless.write&tokenType=fineGrained) with permission to make calls to Inference Providers.'))
                    ->tip($envTip),
                $field('Hugging Face Model', $envSelect('huggingFaceModel', $suggestionOptions($huggingFaceModels))->reactive())
                    ->instructions(self::t('Choose a suggested vision model with its cheapest input price, or enter any model ID.')),
                Group::make('huggingface-model-routing', [
                    $field('Hugging Face Routing', $envSelect('huggingFaceRouting', [...$routing, ...$suggestionOptions($hfProviders)]))
                        ->instructions(self::t('Let the router choose, prioritize speed or price, or select a provider that serves this model.')),
                ])->dependsOn('huggingFaceModel'),
            ])
                ->label(self::t('Hugging Face Settings'))
                ->hidden(!$isShown('huggingface', $providers, $provider))
                ->dependsOn('aiProvider'),

            Group::make('provider-custom', [
                $field('Custom Endpoint Base URL', $envText('customBaseUrl')->placeholder('https://gateway.example.com/v1'))
                    ->instructions(self::t('The base URL without the API path at the end. Images are always sent as base64.')),
                $field('Custom Endpoint API Format', $envSelect('customApiFormat', [
                    ['label' => 'Responses API (OpenAI)', 'value' => 'responses'],
                    ['label' => 'Messages API (Anthropic)', 'value' => 'messages'],
                    ['label' => 'Chat Completions API', 'value' => 'chat-completions'],
                    ['label' => 'Interactions API (Google)', 'value' => 'interactions'],
                ])),
                $field('Custom Endpoint API Key', $envText('customApiKey')->placeholder('$CUSTOM_AI_API_KEY'))->tip($envTip),
                $field('Custom Endpoint Model', $envText('customModel'))
                    ->instructions(self::t('The model ID used by the endpoint. It must accept images.')),
            ])
                ->label(self::t('Custom Endpoint Settings'))
                ->hidden(!$isShown('custom', $providers, $provider))
                ->dependsOn('aiProvider'),

            Separator::make('generation-separator'),

            $field('Prompt', Textarea::make('prompt')->rows(8)->placeholder(Settings::DEFAULT_PROMPT))
                ->instructions(self::t('Sent to the AI provider as the system / instruction message. The field supports simple Asset Model and Site Model property values using `{asset.property}` and `{site.property}`. Consider `{site.languageName}` for the site\'s language display name (e.g. `English (United Kingdom)`) which can help with translations on non-english sites. Checkout [the docs](https://github.com/heavymetalavo/craft-aialttext/blob/6.x/docs/settings.md#-default-prompt) for the most up to date suggestion prompt template.')),
            ...(array_key_exists('prompt', $config) ? [] : [TemplateContent::make('reset-prompt', Html::tag('button', Html::encode(self::t('Reset to default')), [
                'type' => 'button',
                'class' => 'btn small',
                'data-aat-default-prompt' => Settings::DEFAULT_PROMPT,
            ]))->trusted()]),
            $field('Generate for new image assets (on upload or file replacement)', Lightswitch::make('generateForNewAssets'))
                ->instructions(self::t('If enabled, the plugin will automatically generate alt text when an image asset is created (on upload) or its file is replaced. On replacement, the alt text for the site the replacement was made in, and the sites that share it, is overwritten, since it describes the old image; other sites keep their existing alt text unless Save translated results for each site is enabled. Note that Craft fills alt text in from an image\'s embedded IPTC/XMP caption when one is present, and the generated text replaces it — leave this off if your photographers caption their images.')),
            $field('Process SVGs', Lightswitch::make('processSvgs'), app(AiAltTextService::class)->canReadSvgs()
                ? null : self::t("SVGs are skipped unless Craft uses Imagick with SVG support."))
                ->instructions(self::t('Attempt to generate alt text for SVG files when they are uploaded or batch processed.')),
            $field('Animation frames', Number::make('animationFrames')->min(1)->max(array_key_exists('animationFrames', $config) ? null : 20)->step(1))
                ->instructions(self::t('How many frames of a GIF or WebP to send, evenly spaced from first to last. Each frame is an image of its own. If the image driver only reads the first frame, only that frame is sent.')),
            $field('Always send images as base64', Lightswitch::make('sendImagesAsBase64'))
                ->instructions(self::t("When off, the provider receives the image URL first, then base64 if it can't download it. When on, the provider receives base64 on the first request.")),
            $field('Max rate limit retries', Number::make('maxRateLimitRetries')->min(0)->step(1))
                ->instructions(self::t("Retries for queued jobs that hit the provider's rate limit. Set to 0 to turn them off.")),
            $field('Save translated results for each site', Lightswitch::make('saveTranslatedResultsToEachSite'))
                ->instructions(self::t("Follows the asset volume's **Alternative Text Translation Method**: sites that share alt text (all sites on Not translatable, or sites in the same site group or language) get one result between them, from one request, in the language of the site it's generated for. When on, every site gets alt text. When off, only the current site and the sites that share its alt text do.")),

            Separator::make('exclusions-separator'),
            Heading::make('excluded-assets-heading', self::t('Excluded assets')),
            $field('Excluded volumes', Choice::make('excludedVolumes')->options($volumeOptions)->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions(self::t('Assets in these volumes are skipped by all generation methods.')),
            $field('Excluded paths', Table::make('excludedPaths')->columns([
                'volumeUid' => ['heading' => self::t('Volume'), 'type' => 'select', 'options' => $volumeOptions],
                'path' => ['heading' => self::t('Path'), 'type' => 'singleline', 'placeholder' => 'staff'],
            ])->allowAdd()->allowDelete()->addRowLabel(self::t('Add a path')))
                ->instructions(self::t('Paths are relative to the volume. A folder matches everything in it, and * matches any characters, including across folders. For example, `staff` or `*.svg`.')),
        ]);
    }
}
