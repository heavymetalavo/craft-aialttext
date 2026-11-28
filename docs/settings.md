# ⚙️ Settings

[← README](../README.md) · [Getting started](getting-started.md) · [AI providers](providers.md) · **Settings** · [Console commands](console-commands.md) · [Images](images.md) · [Costs](costs.md)

After installation, configure the plugin at **Settings → AI Alt Text**:

## 📊 Settings overview

| Setting | Description |
|---------|-------------|
| **AI Provider** | Choose between OpenAI, Anthropic, Google, Langdock, OpenRouter, Hugging Face or a custom endpoint. |
| **OpenAI/Anthropic/Google/Langdock/OpenRouter API Key, Hugging Face Token** | Your provider's API key. |
| **Model** | The AI model to use (e.g., `gpt-6-luna` or `claude-haiku-5-5`). For Google, use its Gemini name, e.g. `gemini-3.5-flash-lite`. For Langdock, use the model's name in Langdock. For OpenRouter, use its OpenRouter name, e.g. `anthropic/claude-haiku-5.5` or `openai/gpt-6-luna`. For Hugging Face, use the model's id, e.g. `deepseek-ai/DeepSeek-V4.1-Flash-1017`. |
| **Hugging Face Routing** | Hugging Face only. Which inference provider runs the model: **Default**, **Fastest**, **Cheapest** or one of the model's providers. See [Hugging Face](providers.md#hugging-face). |
| **Langdock Model Author** | Langdock only. `Anthropic` (models such as Claude) or `OpenAI` (models such as GPT). It must be the author of the model, and decides which of Langdock's compatible APIs requests are sent to. |
| **Langdock Image Detail Level** | Langdock with the `OpenAI` model author only. Works like the OpenAI image detail level, `low`, `high` or `auto`. |
| **Langdock Reasoning Effort** | Langdock with the `OpenAI` model author only. Works like **OpenAI Reasoning Effort**, see [the options below](#-openai-reasoning-effort-options). |
| **OpenRouter Routing** | OpenRouter only. **Default**, **Fastest** (`:nitro`) or **Cheapest** (`:floor`). A free model only has Default. See [OpenRouter](providers.md#openrouter). |
| **OpenRouter Image Detail Level** | OpenRouter only. Works like the OpenAI image detail level, `low`, `high`, `original` or `auto`. OpenAI and Gemini models use it, and in testing Qwen, GLM and Grok models ignored it. For Claude models it picks the size limit, as the Anthropic setting does. |
| **OpenRouter Reasoning Effort** | OpenRouter only. Works like **OpenAI Reasoning Effort**, see [the options below](#-openai-reasoning-effort-options). Only sent to OpenAI reasoning models. |
| **Custom Endpoint Base URL, API Format, API Key and Model** | Custom endpoint only, see [Custom endpoints](providers.md#custom-endpoints). |
| **OpenAI / Anthropic Image Detail Level**| How detailed the image analysis should be (controls resolution/scaling). |
| **OpenAI Reasoning Effort**| The reasoning effort level for OpenAI reasoning models. |
| **Prompt** | The instructions sent to the AI provider as the system / instruction message (example [below](#-default-prompt)). Supports `{asset.property}` and `{site.property}` variables, plus `{site.languageName}` for the language's display name (e.g. `English (United Kingdom)`). A variable that names nothing an asset or site has, such as `{asset.filenmae}`, is reported when the settings are saved. **Reset to default** fills the field with the plugin's current default prompt. |
| **Generate for new image assets (on upload or file replacement)** | Automatically generate alt text when new assets are created, or when an asset's file is replaced. On replacement, the alt text for the site the replacement was made in, and the sites that share it, is overwritten, since it describes the old image; other sites keep their existing alt text unless **Save translated results for each site** is enabled. |
| **Process SVGs** | Attempt to generate alt text for SVG files when they are uploaded or batch processed. |
| **Animation frames** | How many frames of an animated GIF or WebP to send, evenly spaced from first to last: `1` (the first frame only) to `20`, default `3`. The cost rises roughly with the number of frames, see [Costs](costs.md). `config/craft/ai-alt-text.php` can set more than 20, up to the provider's limit on images per request (e.g. 100 for Anthropic's 200k-context models). See [Images](images.md). |
| **Save translated results for each site** | Follows the asset volume's **Alternative Text Translation Method**: sites that share alt text (all sites on Not translatable, or sites in the same site group or language) get one result between them, from one request, in the language of the site it's generated for. When on, every site gets alt text. When off, only the current site and the sites that share its alt text do. |
| **Always send images as base64** | When off, the image's URL is sent first, then base64 if the provider can't download it. When on, base64 is always sent, preventing that failed first request. It can work well for local sites, or sites behind basic auth or a firewall. It only changes anything for OpenAI, Anthropic and Langdock with the OpenAI model author, as the other providers always send base64. |
| **Max rate limit retries** | How many times a queued job that hits the provider's rate limit is put back in the queue before it fails (default 5), see [Getting started](getting-started.md). Raise it for a large bulk run on an account with a daily limit. 0 turns retrying off. |
| **Excluded volumes** | No alt text is generated for assets in these volumes by any method: bulk generation, upload or file replacement, the action menu, the asset's edit page or the console commands, e.g. for a volume of staff photos. |
| **Excluded paths** | Like **Excluded volumes**, for a folder and everything in it, or for files, as a volume and a path relative to it: `staff` covers the folder and its subfolders, `*.svg` every SVG in the volume, and `*` matches any characters, including across folders (`staff/*/headshots`). Not case-sensitive, and a path can't be only `*`. The bulk actions utility and the `stats` command show excluded assets in their own count, and leave them out of the missing count and coverage, but count those that already have alt text as having it. |

## 📁 Config file

Settings can also be set in `config/craft/ai-alt-text.php`, for example to use a different provider or model in each environment. Each key is a setting's name, as listed in the plugin's [`Settings` model](../src/models/Settings.php). Use a flat array:

```php
<?php

return [
    'aiProvider' => 'openrouter',
    'openRouterApiKey' => '$OPENROUTER_API_KEY',
    'openRouterModel' => 'anthropic/claude-haiku-5.5',
];
```

Existing `config/ai-alt-text.php` files still work, including `'*'` defaults and overrides keyed by `APP_ENV`. Settings in `config/craft/ai-alt-text.php` take precedence.