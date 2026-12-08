# Roadmap

Planned work, not yet scheduled or promised. Shipped changes are in [CHANGELOG.md](CHANGELOG.md).

## Platform support

- **Craft 6.** In progress on `feature/craft-6`, tested against Craft 6 alpha.

## Under consideration

- **Excluding assets by where they're used.** Skipping assets related to entries in chosen sections, in bulk generation and on file replacement. It can't apply to a new upload, which isn't related to an entry until the entry is saved, and an asset used in several sections would need a setting for whether one match is enough, so it was left out of the first version of excluding assets. Putting such images in their own folder and excluding that already works.
- **Excluding sites.** An **Excluded sites** setting, listed after **Excluded paths** and **Excluded volumes**, so no alt text is generated for a site by any method. It's held back by sites that share alt text: they're generated once and saved to all of them, so an excluded site can sit in a group with sites that aren't. The options are to drop the excluded site from its group, so the others are still generated but never saved to it, or to skip the whole group. On a volume whose **Alternative Text Translation Method** is Not translatable every site shares one stored value, so dropping a site from the group wouldn't stop it getting the text. Skipping the group would, but would stop generation for every site on those volumes.
- **Model suggestions for other providers.** OpenRouter's and Hugging Face's model fields now suggest image-capable models from their public models APIs. See whether the Anthropic, OpenAI, Google and Langdock model fields can do the same. Unlike those two, Anthropic's and OpenAI's model lists need an API key, which the settings page would have to read (it may be an environment variable) and cope with failing, and each list would need to say which models take images, or be filtered some other way. Langdock's would need checking.
- **Estimated prices when choosing a model.** Show what each model would roughly cost per alt text, or per 1,000 images, as it's chosen in the settings, so the price of a choice is clear before anything is generated. OpenRouter's and Hugging Face's suggestions already show a price per million input tokens, which could be turned into a per-image estimate from the image token counts in [Costs](docs/costs.md). The other providers have no prices API, so their figures would have to come from the plugin, and be kept up to date.
- **Updating Alternative Text in place on the asset page.** In a slideout, **Generate AI Alt Text** updates the **Alternative Text** field without reloading. On the asset page it reloads instead, so the browser asks whether to leave when there are unsaved edits. Leaving loses those edits. Staying keeps the old alt text in the field, and saving then replaces the generated text with it. The asset page could update its field the same way the slideout does.
