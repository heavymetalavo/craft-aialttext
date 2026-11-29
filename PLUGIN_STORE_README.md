# 🤖 💬 AI Alt Text

**README** · [Getting started](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/getting-started.md) · [AI providers](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/providers.md) · [Settings](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/settings.md) · [Console commands](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/console-commands.md) · [Images](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/images.md) · [Costs](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/costs.md)

![AI Alt Text, for Anthropic, OpenAI, Google, OpenRouter, Hugging Face, Langdock and custom endpoints, on Craft 5, Craft 4 (lite) and Craft 6 (beta). A photo of a polar bear waving, with Generate AI Alt Text chosen from its action menu and the English (US) alt text below: "A young polar bear standing upright on snow, raising one paw as if waving toward the camera, with a gray sky behind it." Features: accessibility, SEO, bulk actions, exclusions, animations and multi-site.](https://raw.githubusercontent.com/heavymetalavo/craft-aialttext/5.x/docs/images/banner.png)

Write alt text for every image on your Craft site with AI: one click, in bulk, or as images are uploaded, in each site's language.

🚨 **New in 5.5:** Google, Hugging Face and custom endpoint providers, excluding volumes and folders, and bulk generation for one volume or folder.  
🚨 **New in 5.3:** OpenRouter support, with hundreds of vision models behind one API key.  
🚨 **New in 5.2:** Langdock support, for Claude and GPT models hosted in the EU.

[Plugin Store](https://plugins.craftcms.com/ai-alt-text?craft5) | [GitHub Repository](https://github.com/heavymetalavo/craft-aialttext)

## ✨ What you get

- **Any vision model, one key.** Use Anthropic, OpenAI or Google directly, Langdock (hosted in the EU), OpenRouter, which offers over 300 image-capable models, including Claude, GPT, Gemini, Grok, Qwen and DeepSeek, or Hugging Face for open-weight models. Switching model is one setting. Through OpenRouter, OpenAI and Anthropic models are supported, and more than 50 others worked in our tests. See [AI providers](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/providers.md).
- **Pennies for a whole library.** With our top pick, `claude-haiku-5-5`, alt text for 1,000 images costs about 23 cents, or about 6 cents with `gpt-6-luna`. [Compare models](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/costs.md).
- **Every site's language.** Alt text is written in the site's language, and can be saved to each site of a multi-site install.
- **One click, in bulk, or automatically.** From an asset's action menu, for selected assets, from the bulk actions utility, on upload or file replacement, or from the [command line](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/console-commands.md). Bulk work runs through Craft's queue, where failed jobs can be retried.
- **Awkward images handled.** Large images are scaled to each provider's limits, SVG, AVIF, HEIC and HEIF are converted, animated GIFs and WebPs are sent as a few frames so the motion can be described, and private volumes are sent as base64. See [Images](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/images.md).
- **Your prompt, your rules.** Edit the instructions sent to the AI, with `{asset.*}` and `{site.*}` variables. See [Settings](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/settings.md#-default-prompt).
- **Permissions built in.** Bulk generation has its own utility permission, and single assets follow the asset's own save permission.

![How it works, in four steps. 1, triggered: on upload or file replacement, from an asset's action menu, for selected assets, from the bulk actions utility (all sites, a volume or a folder) or the command line. 2, prepared: SVG, AVIF, HEIC and HEIF are converted to WebP, animated GIFs and WebPs are sent as 3 frames, and large images are scaled to the provider's limits. 3, described: sent with your prompt to a vision model through Anthropic, OpenAI, Google, Hugging Face, Langdock, OpenRouter or a custom endpoint, which writes the alt text in the site's language. 4, saved: written to the asset's native alt field for that site and the sites that share it, and to your other sites if you choose. A single asset is generated straight away, everything else runs through Craft's queue where failed jobs can be retried and rate-limited jobs wait and try again, and excluded volumes and paths are skipped.](https://raw.githubusercontent.com/heavymetalavo/craft-aialttext/5.x/docs/images/how-it-works.png)

## 🎬 Video walkthrough

[![Watch the AI Alt Text plugin walkthrough on YouTube](https://web-extract.constantcontact.com/v1/thumbnail?url=https://img.youtube.com/vi/Kp0OQVfd4iw/hqdefault.jpg)](https://youtu.be/Kp0OQVfd4iw)

## 🚀 Quick start

Craft CMS 5.0.0 or later (running Craft 4? [Use the 4.x branch](https://github.com/heavymetalavo/craft-aialttext/blob/4.x/README.md)), PHP 8.2 or later, and an API key for Anthropic, OpenAI, Google, Langdock, OpenRouter, Hugging Face or a custom endpoint.

```sh
composer require heavymetalavo/craft-aialttext
./craft plugin/install ai-alt-text
```

1. Choose a provider and add its API key under **Settings → AI Alt Text**, see [AI providers](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/providers.md).
2. Add the native `alt` field to your asset volumes' field layouts, see [Field requirements](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/getting-started.md#-field-requirements).
3. Generate alt text from an asset's action menu, the bulk actions utility, on upload or from the command line.

Then use it in your templates:

```twig
<img src="{{ asset.url }}" alt="{{ asset.alt ?: asset.title }}">
```

## 📚 Documentation

- [Getting started](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/getting-started.md) - requirements, installation, the `alt` field, generating alt text, troubleshooting
- [AI providers](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/providers.md) - API keys for Anthropic, OpenAI, Google, Langdock, OpenRouter, Hugging Face and custom endpoints, and choosing a model
- [Settings](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/settings.md) - every setting, the default prompt, image detail, reasoning effort and permissions
- [Console commands](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/console-commands.md) - stats, missing, all, some and single
- [Images](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/images.md) - supported file types, scaling and conversion, private volumes and limitations
- [Costs](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/costs.md) - estimated cost per alt text by model, and avoiding unexpected charges

## ⚠️ Disclaimer

We've taken some steps to try prevent unexpected costs with default plugin settings (e.g. detail: `low` and suggested small models such as `claude-haiku-5-5`) though we take no responsibility for excessive API token usage that may result from mistakes, bugs, or security vulnerabilities within this plugin so use at your own risk. See [Avoiding unexpected charges](https://github.com/heavymetalavo/craft-aialttext/blob/5.x/docs/costs.md#-avoiding-unexpected-charges).

## 🙋 Support

If you encounter any issues or have questions, please submit them on [GitHub](https://github.com/heavymetalavo/craft-aialttext/issues).
