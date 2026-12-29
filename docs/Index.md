# Review score index

Magento remains the source for review approval, store assignment, text and votes. The optional score index stores the rounded mean of active storefront rating dimensions for each approved review in a store view. A score of zero represents an unrated review.

Enable **Use the Review Score Index** in Stores → Configuration → KramKit → Product Reviews & Q&A for the intended store view. The storefront uses live review scores by default, when the index is unavailable, and for shared product-family searches. The fast path covers the chronological list, literal text search and star filters for one product. It checks the visible count, review and store membership, page length and current generation. The index contains no review text or search terms. Each displayed result uses the first current detail row matching the search text. Helpful and featured order, media filters and product groups use native review data directly.

```bash
bin/magento kramkit:reviews:score-index status
bin/magento kramkit:reviews:score-index rebuild --store=default
bin/magento kramkit:reviews:score-index status --store=default
```

## Native visibility checks

Setup adds a non-unique index to the Magento `review` table on `entity_pk_value`, `entity_id`, `status_id` and `created_at`. This supports product-level checks and recent review sampling. The storefront still joins `review_store` to check the current audience. This database index is independent of the optional score index. Check available space and review write performance on a representative copy before deployment.

## Page metadata

With the index enabled, the Magento `block_html` cache can hold the approved count, rating distribution and up to 20 review IDs for a page for 90 seconds. Each store and product has one first-page slot and 16 shared slots for other requests. The key checks a fingerprint covering the build, store, product, literal term, stars, page and page size. Colliding slots are replaced. The entries contain neither customer text nor the search phrase. A confirmed zero-match text search on a product with reviews can reuse the same bounded slots for 20 seconds. Empty pages of a nonempty result, empty star selections and reads inside transactions are excluded. Rating filters and later pages without a search phrase can reuse the current unfiltered first page distribution.

The module verifies the current approval count and the store and product for each displayed review. It loads the current review text, contributions, staff replies, helpfulness and purchase evidence separately. A changed generation, changed audience size or missing page member triggers the direct query. New terms still require a literal search of the native text. A busy catalog with frequent edits can spend more time on the direct path. Measure both paths with the intended traffic mix.

## Text and topic searches

A rebuild evaluates up to eight configured phrases while aggregating approved reviews. Each review stores one bit per matching phrase. A fingerprint on the store generation binds those positions to the exact ordered phrases. Matching a configured phrase and opening the topic panel use these numbers without scanning all review text. A single pass over the product's scores supplies the matching IDs, dates and ratings for both the rating distribution and the page. The displayed rows still need matching live details, product and store membership, approval and the current generation. Changing a phrase or its position sends the search through live text until the next rebuild. Changing only a display label keeps the matching bits valid.

On a fresh indexed text search for another phrase, a common table expression produces distinct matching review identifiers, dates and scores. The rating distribution and the selected page use that same set. A cached unfiltered first page for the same generation and page size can supply the indexed total. A new term still requires its own text search. The query still reads the current text for the displayed reviews, verifies store membership and checks the active generation. Empty and out-of-range result pages keep the matching distribution.

Opening [discussion topics](Topics.md) counts public store answers live. When the current score index covers one product, the block cache has one additional slot per store and product for up to eight review counts. It holds a fingerprint of the active build, store, product and ordered phrases, the audience size and integer counts for up to 90 seconds. It stores no shopper or review text. Each hit checks the current number of approved reviews and generation. Multiple-product searches, dirty builds, disabled indexing and reads inside a transaction use the live aggregate. Changing the phrase order invalidates a match. External imports must follow the invalidation steps below.

## Refreshes and imports

A rebuild stages a complete generation for its store view and publishes it after checking that the source revision has not changed. When the source changes during a build, retry after active review or rating writes finish. Checkout and storefront reads continue to use Magento's live scores while an index is dirty. Use the status command to see the last published build time.

Magento review, rating and vote model writes invalidate the score index. The Magento rating vote resource also invalidates it when saving votes through native storefront and Admin forms. The built-in review import, erasure and rollback invalidate scores as part of their database writes. External SQL imports can bypass the Magento events. Invalidate before and after any direct write to native reviews, details, assignments, rating dimensions or votes. Pause scheduled rebuilds during the import. Rebuild the enabled stores after the import and purge affected product pages. Changes to the same number of rows can otherwise leave counts or scores stale.

```bash
bin/magento kramkit:reviews:score-index invalidate
# Complete the external import here.
bin/magento kramkit:reviews:score-index invalidate
bin/magento kramkit:reviews:score-index rebuild
```

Both paths use the same eligible rating dimensions, score rounding, store filters and literal text search. Operators can disable the index per store to compare results and measure performance on local catalog data.
