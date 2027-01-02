# Change history

## 1.3.1 · 2027-01-02

Use AI Assistant 0.1.2 to review **Show Review Highlights** at default, website or store-view scope. Highlights require an unfiltered discussion with at least five ratings.

The release passed 17 acceptance checks on the isolated store. See [release verification](README.md#release-verification) for the tested Magento stack.

## 1.3.1-rc.1 · 2027-01-02

Review the product discussion highlights setting from KramKit AI Assistant 0.1.2-rc.2. It is available at default, website and store-view scope. Highlights require an unfiltered discussion with at least five ratings.

Install this prerelease on staging and follow the [Assistant verification steps](README.md#review-settings-with-ai-assistant).

## 1.3.0 · 2026-12-30

- The qualification run used PHP 8.4.29. It passed clean Composer installation, schema verification, dependency injection compilation, reindexing, both en_US static deployments and all 17 shipped acceptance checks across two synthetic store views. The checks covered native reviews, moderation, public and private answers, access scope, reporting, withdrawal and cleanup.
- Package the runtime from `v1.3.0-rc.1` for the stable release. The release candidate entry below lists its features and upgrade notes.
- Use the Composer verification profile in the [installation guide](README.md), including Adobe's maintained JWT provider and applicable Magento Open Source security patches. Verify the store workflow on the intended stack before rollout.

## 1.3.0-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
- Schedule support in each store view's timezone with split shifts, local closures and daylight saving transitions. Show the current deadline and start a new wait after a question reopens.
- Route new questions by SKU prefix. Filter by team, transfer ownership with a saved draft and keep a revision history. Protect an existing claim against concurrent assignment.
- Report current backlog, first answers, elapsed and working times, target attainment and current closures by team. Migrate recorded publication times without guessing historical targets.
- Compare two variants on one configured topic, including empty results and direct links to the matching public sources.
- Limit sorted question keys before loading bodies and product labels. Use separate indexes for pending work, first replies and closures.

## 1.2.0 · 29 December 2026

- Add an opt-in, store-scoped discussion search report with minimum group size, short-lived receipts, retry protection and 30-day retention. Separate searches, topic selections, empty results and question form openings. Group indexed events before looking up catalog SKUs.
- Rank topic suggestions locally from approved reviews and published store answers. Count each original answer once, even after reuse. Require explicit store-level approval. Reject stale approvals and preserve existing phrases.
- Compare two eligible variants with live rating counts, favorable and critical examples, public answers and direct links to their sources.
- Compute the eight configured topic matches during score rebuilds. Reuse them only with a matching generation and vocabulary. Reuse the first-page distribution for rating filters and keep confirmed empty searches in the bounded cache for 20 seconds.
- Add a composite index to the native review table to accelerate live approval checks and recent review sampling. Plan maintenance time for the build on large catalogs.
- Run setup, rebuild enabled review indexes, deploy static assets and review new Admin permissions. See the [upgrade steps](README.md).

## 1.1.0 · 29 December 2026

- Add optional topic links per store view. Load separate public answer and approved review counts when shoppers open the topics. Expose the same data through REST and GraphQL.
- Preserve applied review filters on a new keyword search. Highlight matching text and let shoppers check a public draft against answers on all pages before sending it.
- Add queue totals and shortcuts for open, overdue, unassigned and personally assigned questions. Show the oldest questions first by default. Limit reusable answer candidates separately for each product and store view.
- Share the matched review set between the histogram and the page in indexed text searches. Keep the live approval, store membership and generation checks. The database schema is unchanged from 1.0.0.

## 1.0.0 · 29 December 2026

- Reduce repeated single-product searches with bounded page metadata in Magento's block cache. Keep the live approval, store, product, detail and generation checks.
- Count distinct published contributions for the requested products. Add store and product indexes for media and experience responses. Preserve the opposite filter when showing available choices.
- Skip native rating calculations when the score index serves a page. Compute matched counts and the indexed total together.
- Invalidate materialized scores inside native review imports and deletions. Allow clean rollback after rebuilding scores while protecting buyer contributions and merchant edits. Refresh enabled score indexes after the upgrade.
- Keep mail, media, indexing and external exchange opt-in. See the [upgrade notes](README.md) and [index operations](docs/Index.md).

## 1.0.0-rc.1 · 29 December 2026

Local release candidate for Magento Open Source. All opt-in services start disabled. Upgrading keeps existing question IDs, decisions and native review data.

- Explain purchase evidence, show approved configurable options, preview parent sharing and filter by the exact SKU.
- Add staff replies, transparent featuring, helpful votes, abuse reports, appeals and moderated buyer contributions.
- Separate reviewer, publisher and privacy permissions. Restrict roles by store, save drafts, assign cases, track overdue items and withdraw reused answers with their source.
- Offer private customer questions, account history, answer notifications and contact-controlled shipment or delivery invitations with a local test transport.
- Moderate photos, videos, captions and structured product experiences. Version shared store guidance and revalidate it after specification changes.
- Add REST and GraphQL, a Hyvä layout, an optional score index, source-linked rating highlights and offline provider exchanges.
- Preview, import, reconcile, erase and roll back review migrations. Generate an optional eligible product ratings feed.
- Review the installation, data responsibilities and downgrade procedure before upgrading any store.

## 0.1.0-alpha.1 · 29 December 2026

Initial local evaluation build for Magento Open Source with Luma.

- Search published store answers and approved Magento product reviews in one view.
- Browse store-specific rating distributions, filter reviews by stars and page through each source independently.
- Accept moderated product questions with store-specific guest controls, request limits and duplicate suppression.
- Filter the Admin queue by SKU, store view and status. Record publication, edits, withdrawals, declines and reopening with revision checks.
- Refresh the affected product page after a moderation decision and honor native review visibility.
