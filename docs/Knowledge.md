# Published product knowledge

Use the knowledge library to reuse approved answers drawn from your product documentation. Each source version records the English question, answer, source reference and the Magento attributes on which the answer depends. A source can serve multiple products. A staff member separately reviews and approves each exact product and store view. Translations and overrides have their own text, approval and history.

## Version a source

Run the commands from the Magento installation with authorization for the selected stores. Use your active Magento admin user ID for the decision record.

~~~bash
bin/magento kramkit:reviews:knowledge source --authorized --actor 7 \
  --expected-revision 0 \
  --question "What is the frame made from?" \
  --answer "The frame uses 6061 aluminium." \
  --note "Manufacturer product sheet, revision 4" \
  --attribute material --attribute description
~~~

Keep the returned entry ID. To revise it, supply `--entry` and the current `--expected-revision` with the new source content. Previous versions remain in history. Editions must be approved against the new source version before they resume publication.

## Preview and approve an edition

~~~bash
bin/magento kramkit:reviews:knowledge preview --authorized --entry 12 \
  --store default --sku TRAIL-24 --sku TRAIL-32
~~~

Preview identifies each affected SKU, the current store and source revisions, tracked specifications and why an edition is ready, unavailable or due for review. Check the product and source facts together. Copy the specifications digest from the exact product and store view you reviewed.

~~~bash
bin/magento kramkit:reviews:knowledge publish --authorized --entry 12 \
  --source-revision 1 --expected-revision 0 --actor 7 \
  --store default --sku TRAIL-24 --kind original \
  --spec-digest <digest-from-preview> --note "Checked manufacturer specifications"
~~~

For an English store, `--kind original` uses the approved source text. Use `--kind translation` with explicitly approved local question and answer text when publishing a translation. Use `--kind override` with both text fields for a store-specific variation. Treat a local edition as store-bound. Every additional store, parent or child SKU requires its own approval.

If a tracked value, its translated option label, the store locale or the source revision changes, the affected edition is held from the storefront and API. Product saves, catalog imports and mass attribute changes invalidate involved pages. Inspect the latest preview and approve a new local revision when the answer is valid for the current specifications.

## Review history and withdraw

~~~bash
bin/magento kramkit:reviews:knowledge history --authorized --entry 12 \
  --product-id 27 --store-id 1 --after 0

bin/magento kramkit:reviews:knowledge withdraw --authorized --entry 12 \
  --product-id 27 --store-id 1 --expected-revision 2 --actor 7 \
  --note "The local warranty wording is being revised"
~~~

Supply both IDs to review or withdraw a local edition. Use `--after` to continue scoped revision history. The local audit trail records its source revision, approved content and facts, operator and decision note. To withdraw the shared source and all its editions, omit the product and store IDs and use the current source revision in `--expected-revision`.
