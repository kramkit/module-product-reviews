# Import and export product reviews

Use the Magento CLI from an authorized operator account. Review content, reports and exports can contain personal information. Keep them in a private directory outside the Magento installation and manage copies under your retention policy. The commands create new files with owner-only permissions.

## Prepare and preview

Use a UTF-8 CSV with a header and standard double-quote escaping, or a UTF-8 JSON Lines file with one object per line. The importer processes bounded records of up to 256 KiB and uses a private temporary file plus a connection-local database table for reconciliation. Allow space for a temporary copy and grant the Magento database account permission to create temporary tables. Both preview and import check the complete input before writing native reviews. The source file stays available for correcting rejected rows.

Use the canonical fields below.

| Field | Accepted value |
| --- | --- |
| `source` and `source_id` | Stable namespace for the origin account or installation and its original review ID. Preserve leading zeroes by using a string in JSON. IDs are case-sensitive. |
| `store`, `sku` and `variant_sku` | Exact storefront store code, exact SKU assigned to that website, and an optional exact child SKU belonging to the configurable product. Magento publishes the review under `sku` and preserves the child identifier as provenance. |
| `language` | Language tag compatible with the store locale, such as `en` or `en-US` for a store configured with `en_US`. |
| `status` | `approved`, `pending` or `rejected`. Source approval becomes native pending unless the operator uses `--publish-approved` after moderation review. |
| `created_at` | RFC 3339 date and time with an explicit offset, such as `2025-06-15T11:25:00+02:00`. The ledger retains the original time and Magento stores UTC to whole seconds. |
| `nickname`, `title` and `detail` | Review author’s public name, heading and body. Keep personally identifiable content out of the input unless its transfer is authorized. |
| `rating`, `rating_min` and `rating_max` | Decimal score and known scale endpoints. Set all three for an overall score. The importer maps the two endpoints to one and five stars, interpolates the score and rounds to the nearest Magento option. Use `--rating-code` with the exact active Magento dimension code. |
| `native_votes` | Optional array of Magento dimension codes and votes, for example `[{"code":"Rating","value":4}]`. CSV uses a JSON array in a quoted cell. These votes take precedence when present so Magento exports can preserve dimensions. An unrated review can leave both rating representations empty. |
| `media_rights` and `media_urls` | Rights state `unknown`, `denied` or `granted` and optional HTTPS reference URLs as a JSON array. Review assets remain in the source system. Only the declared rights state and reference URLs are retained privately. |

An authorized service export can use its own fields. Supply a JSON mapping via `--map`. The `fields` object maps canonical names to source keys or dotted JSON paths. Use `defaults` when the corresponding source value is empty. Use `values` to translate source values before validation.

~~~json
{
  "fields": {
    "source_id": "review.id",
    "sku": "product.sku",
    "status": "review.state",
    "created_at": "review.written_at",
    "nickname": "review.public_name",
    "title": "review.title",
    "detail": "review.comment",
    "rating": "review.score"
  },
  "defaults": {
    "source": "previous-store-review-account",
    "store": "default",
    "language": "en_US",
    "rating_min": 0,
    "rating_max": 10,
    "media_rights": "unknown"
  },
  "values": {
    "status": {"published": "approved", "queued": "pending", "declined": "rejected"}
  }
}
~~~

Run the preview before applying the migration. Give each run a separate report filename.

~~~bash
bin/magento kramkit:reviews:import /srv/private/reviews.jsonl \
  --format jsonl --map /srv/private/review-map.json --rating-code Rating \
  --authorized --dry-run --report /srv/private/reviews-preview.jsonl

bin/magento kramkit:reviews:import /srv/private/reviews.jsonl \
  --format jsonl --map /srv/private/review-map.json --rating-code Rating \
  --authorized --apply --report /srv/private/reviews-applied.jsonl
~~~

Report entries contain source line numbers. Held rows include their source content for review. Reconciliation distinguishes imported rows, planned rows, exact repeats, identity conflicts and validation failures. Conflicting valid payloads for the same source ID in one file are all held. Replaying a completed import with identical options preserves the Magento IDs and counts. A changed payload needs an explicit migration decision. Import writes one transaction per accepted row. If a command is interrupted, retain its run ID and reconcile its completed rows before applying again.

Source provenance remains an unverified import, even when the native moderation state is approved. The importer leaves the native customer reference empty and makes no purchase, reviewer or incentive claims.

## Roll back a run

~~~bash
bin/magento kramkit:reviews:rollback <run-id> \
  --authorized --report /srv/private/rollback-preview.jsonl

bin/magento kramkit:reviews:rollback <run-id> \
  --authorized --apply --report /srv/private/rollback-applied.jsonl
~~~

Rollback checks the stored native snapshot against the review, text, visibility assignments and rating votes. It also checks supported module dependencies and database foreign keys. Rows changed after import or associated with dependent content are reported for review. Handle third-party records that have no foreign key under the operator’s local migration procedure. Successful rollback recalculates native review summaries and allows reimport of the same source identity.

Return codes are `0` for a completed command without held rows, `2` for useful output with rejected, conflicting, missing or refused records, and `1` for an operation failure.

## Export or erase review data

~~~bash
bin/magento kramkit:reviews:export /srv/private/portable-reviews.jsonl \
  --authorized --store default --namespace main-magento-store

bin/magento kramkit:reviews:export /srv/private/customer-reviews.csv \
  --authorized --store default --namespace main-magento-store --customer-id 42 --format csv
~~~

An export requires a storefront scope. Filter by native `--review-id` or `--customer-id` for an individual request. Imported guest records can be looked up through the private apply report using the source identifier. Use the same origin namespace across repeated exports. The JSON Lines format preserves the original review strings and supports migration to another installation. Spreadsheet-safe CSV prefixes a single quote when a cell could be evaluated as a formula. Export one store view at a time and plan explicit mapping when a review was shared across views. The export includes native review text, moderation state, rating dimensions and recorded migration metadata. Use the respective module workflows for questions, outreach, media and other conversation data.

Confirm ownership and authority before erasing an imported review and its original provenance.

~~~bash
bin/magento kramkit:reviews:erase previous-store-review-account 174 \
  --authorized --confirm-erase
~~~

Erasure refuses content with dependent records so the operator can review and resolve those records under their privacy process. It retains a digest of the source identifier as a replay-suppression tombstone. Apply authorized retention or erasure to corresponding exports, reconciliation reports and source-system records separately.

## Prepare a Google Product Ratings XML file

Use this optional local export after enrolling as an eligible direct publisher and verifying that your Magento SKUs exactly equal the offer IDs published by your catalog product feed. KramKit ProductFeed continues to own catalog offers. KramKit ProductReviews provides the separate product review file. Confirm there is one review-feed publisher for the destination. Merchants working with an approved review aggregator should submit product reviews through that aggregator. [Product Ratings policies](https://support.google.com/merchants/answer/6098512)

~~~bash
bin/magento kramkit:reviews:google-feed /srv/private/product-ratings.xml \
  --store default --publisher "Example Merchant" --authorized \
  --eligible-direct-publisher --sku-is-offer-id --rating-code Rating
~~~

The exporter reads approved native reviews across star values in one active store view. It requires a visible catalog product, HTTPS product and review URLs for the configured host, and an active native overall vote. Specify the true overall dimension if several review dimensions exist. Imported reviews of unverified origin are held. Known incentive evidence recorded by the module is disclosed. Include any external incentive evidence when reviewing program eligibility. Check the exclusion counts, confirm that public links resolve, validate the XML against Google’s schema and check that the file represents the full eligible set for the account before submitting. Google treats the uploaded file as a replacement feed. [XML feed schema](https://developers.google.com/product-review-feeds/schema/) · [Merchant Center data source requirements](https://support.google.com/merchants/answer/14622359)
