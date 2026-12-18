# Source data, monitored cards and queue operations

[العربية: تشغيل الطابور](OPERATIONS.md) · [العربية: بطاقات HF5](SOURCE-CARDS.md) · [Project overview](../README.md)

## Source configuration

1. In settings, enter a public HTTPS JSON endpoint and preview its fields. Preview does not persist the source or publish messages.
2. Configure up to 24 cards by selecting numeric JSON Pointer, optional label path, unit path and manual label. Review ordering; remove obsolete paths if the feed changes.
3. Choose card-only monitoring or additional numeric fields. Broad monitoring ignores time fields and designated metadata. Array indexes require the source array order to remain stable.
4. Generate a template from cards, review it, and explicitly save it. Existing templates remain in place until replaced. Avoid sensitive source fields.
5. Enable monitoring and authorized publication only after reviewing data availability and freshness.

Example paths (illustrative; actual source controls fields):

| JSON Pointer | Example measurement |
| --- | --- |
| /metals/gold/prices/average_sell | Average gold selling quote |
| /metals/silver/prices/average_sell | Average silver selling quote |
| /official_fx/mid | Official FX midpoint |

A sample format expression is `{{/metals/gold/prices/average_sell|round:2}}`. Missing/stale/unavailable values pause automatic publication; allowing degraded readings is separately configurable. The system cannot infer a price's age without reliable source metadata.

## Queue and troubleshooting

| Symptom | Review |
| --- | --- |
| Quotes available without messages | Freshness, changed monitored values, publish switch and interval |
| Waiting job | Linked worker, session, destination approval |
| Target cannot open | Verify exact destination and permitted session; use built-in diagnosis |
| Uncertain send result | Do not repeat that task automatically; later valid updates can proceed |
| Windows update unavailable | Manifest, appId, version, signature and checksum |

Use the official session and authorized recipients only. Observing an outgoing message does not establish delivery to every intended audience member.
