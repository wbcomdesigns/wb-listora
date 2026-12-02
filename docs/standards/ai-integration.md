# AI integration (owner decision, 2026-12-02)

Listora has no AI feature today. Any later one follows this:

- Core client only: one seam calling `wp_ai_client_prompt()` behind `wp_supports_ai()`. Provider and key come from Settings > Connectors. No own provider adapters, HTTP calls or key settings.
- Below WordPress 7.0 or with no connector: say "Needs WordPress 7.0 and an AI provider in Settings > Connectors" with a link. Never a fatal or a blank result.
- Only exception: an operation core cannot do yet makes one direct call with the Connectors key.
- An AI settings screen shows provider and model, a Test connection button and the last failure.
- Features that act on site data pass Listora abilities with `using_abilities()`.
