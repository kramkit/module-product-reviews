# Offline integration exchanges

Configure **Offline Integration Providers** at the store view under Stores → Configuration → KramKit → Product Reviews & Q&A. Enter one lowercase provider ID per line in the applicable field. An explicit entry for the store view and operation authorizes the preparation of a local exchange file. The module consults both the explicit store record and the effective configuration. Use Admin or a regular, unlocked store-scoped `config:set` command to save an opt-in.

These commands prepare local files. The merchant reviews and controls any later transfer, external verification, or publication. The module uses no provider credentials and makes no outbound requests.

Create a private directory outside the Magento installation and restrict its permissions to its owner. Use a new output filename for each command. Keep supplied input files readable only by their owner. The commands print outcome counts and write the exchange content to the protected file.

```sh
install -d -m 700 /srv/private/review-exchange
bin/magento config:set --scope=stores --scope-code=default kramkit_reviews/integrations/syndication_providers exchange-a
```

## Syndication

A snapshot contains approved native reviews for products publicly visible in that store, the store's overall star value, and any recorded incentive disclosure. Reviewer names, contact details, purchase evidence, imported reviews and uploaded media stay outside the exchange. Confirm the merchant has rights to share the selected content before running the command.

```sh
bin/magento kramkit:reviews:integration syndicate /srv/private/review-exchange/reviews-001.jsonl \
    --store=default --provider=exchange-a --authorized
bin/magento kramkit:reviews:integration syndicate /srv/private/review-exchange/reviews-002.jsonl \
    --store=default --provider=exchange-a --previous=/srv/private/review-exchange/reviews-001.jsonl \
    --authorized
```

Use the last complete snapshot that the provider successfully applied for that exact store view and provider. The new snapshot contains current review records and withdrawal records for previously included review IDs that are now ineligible. The `complete` record's counts must reconcile before using a file. Keep each provider's baseline separate. A failed preparation or an unacknowledged handoff should keep the previous successfully applied baseline available.

When ending a provider relationship, prepare a withdrawal-only exchange from its last applied snapshot. This works after disabling the provider or retiring its store view. The withdrawal file contains the previously active IDs and can be used to reconcile removal with the provider.

```sh
bin/magento kramkit:reviews:integration withdraw-syndication /srv/private/review-exchange/withdrawals.jsonl \
    --store=default --provider=exchange-a --previous=/srv/private/review-exchange/reviews-002.jsonl \
    --authorized
```

## Certificate references

Enable the provider in **Certification Providers**. A record binds the external reference and declared validity dates to the exact store review, product and review-content fingerprint. Keep this restricted record for human audit. Every file records the reference as unverified and creates no storefront badge.

```sh
bin/magento kramkit:reviews:integration record-certificate /srv/private/review-exchange/certificate.json \
    --store=default --provider=certifier-a --review=315 --reference=certificate-315 \
    --valid-from=2026-12-01 --valid-until=2027-11-30 --authorized
```

## Human review of translations

Enable the provider in **Translation Providers**. Prepare a request for a public approved store answer with a target Magento locale. The request includes the exact source revision and a digest of the scoped source and target.

```sh
bin/magento kramkit:reviews:integration request-translation /srv/private/review-exchange/request.json \
    --store=default --provider=translator-a --question=44 --target-locale=de_DE --authorized
```

Use a protected JSON file for the suggestion. Include the exact `source_digest` and `target_locale` from the request, plus the translated `question` and `answer`. Review both documents before recording a decision. Use the ID of the active Magento review publisher who made the decision. Store-view role restrictions apply.

```sh
bin/magento kramkit:reviews:integration review-translation /srv/private/review-exchange/decision.json \
    --store=default --provider=translator-a --request=/srv/private/review-exchange/request.json \
    --suggestion=/srv/private/review-exchange/suggestion.json --decision=approved --actor=7 --authorized
```

A changed or withdrawn source requires a fresh approved public source before another review. An approved record includes the reviewed text. A declined record contains only scope and decision metadata. Publication is a separate editorial decision.
