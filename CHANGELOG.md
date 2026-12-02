# Release Notes for AI Alt Text 6

## 6.0.0-beta.2 - 2026-12-02

- Fixed large animated GIFs failing or holding up the queue when they ran out of memory. GIF frames are now read and rendered one at a time, which reduces memory use for long or high-resolution animations. When an animation exceeds the available memory or its frames cannot be rendered, the plugin falls back to sending the first frame and logs a warning. See [Images](https://github.com/heavymetalavo/craft-aialttext/blob/6.x/docs/images.md).

## 6.0.0-beta.1 - 2026-11-28

This is the first AI Alt Text beta for Craft 6. It carries forward the features from 5.5.0. The changes below describe the upgrade from that release.

> {tip} Requires Craft 6.0.0-beta.2 or later and PHP 8.5. Finish pending jobs before upgrading from Craft 5 because Craft rebuilds the queue table. See the [Craft 6 upgrade guide](https://craftcms.com/docs/6.x/upgrade.html).

### Control panel and configuration

- Rebuilt plugin settings using Craft 6’s native controls, including the provider fields, config override notices, prompt reset, and an expandable **Quick Start**. The settings page links directly to **AI Alt Text Bulk Actions**.
- Ported the asset editor menu, Assets index action, and bulk utility to Craft 6. Added two command palette shortcuts. **Review coverage and run bulk actions** opens the utility so you can choose a scope. **Generate for this asset** works on the open site and any sites that share its alt text, and asks before overwriting existing text.
- Moved the example plugin configuration to the Craft 6 location, `config/craft/ai-alt-text.php`. The plugin also reads legacy overrides from `config/ai-alt-text.php`, including its environment-specific settings. Values in the Craft 6 location take precedence.

### Console and queue

- Replaced Craft 5’s `./craft ai-alt-text/generate/<action>` commands with `php artisan ai-alt-text:<action>`. All five actions carry over: `stats`, `missing`, `all`, `some`, and `single`. Use the full option names in scripts, for example `--site-id`, `--batch-size`, and `--force`. See the [console commands](https://github.com/heavymetalavo/craft-aialttext/blob/6.x/docs/console-commands.md).
- Moved background generation and rate-limit retries to Craft 6’s Laravel queue. New upload jobs wait until Craft has propagated the asset and committed the save. Existing assets only get generation jobs for sites where a localized copy exists.
- Reject malformed asset and site IDs and invalid volume or path scopes. Submitting a blank or root path in the utility can no longer expand a path-specific run to the whole volume. Bulk CLI commands return a failure exit code if any assets fail during processing.

### Image and provider handling

- Reject empty or unresolved environment-variable prompts before making an AI request. Values substituted into the prompt are treated as literal text, even if they contain placeholder syntax.
- Send locally rendered animation frames as JPEGs without requesting an extra Craft transform. The animation instructions ask the model to describe visible changes in chronological order and avoid inventing movement between frames.
- Fall back to local image preparation when a download returns HTML or bytes in a different image format. Report a conversion failure when the original cannot be sent in the requested format.
- Handle malformed provider responses as readable provider errors. Debug logging truncates image data echoed in provider responses.
