# Discussion search report

## Enable one store view

Open **Stores → Configuration → KramKit → Product Reviews & Q&A**. Select the store view. Enable **Product Reviews & Q&A** and **Measure Discussion Searches**, save, then refresh the configuration and page caches. The second switch is off by default. Configure [topic links](Topics.md) in the vocabulary of that store. Review the store's consent, network logging and retention requirements before collecting any measurements.

Grant **View Discussion Search Reports** to the analysts who need it. The store's **Moderator Role IDs** restriction also applies. Grant **Review and Approve Topic Suggestions** separately to allow the link to [Topic Suggestions](Recommendations.md).

## Find missing information

Open **Marketing → Discussion Searches**, choose a permitted store and optionally enter an exact SKU. The report covers the last 30 UTC dates including today. Each row is a product and topic with at least five searches. The highest numbers of empty results appear first. Use the visible evidence to decide whether to improve a product description, add a reviewed answer or change the store's configured vocabulary.

| Column | Meaning |
|---|---|
| Searches | A keyword search or topic choice that produced a rendered discussion result. A reload, a new rating filter and pagination do not count as new searches. |
| Topic clicks | The subset of searches started by selecting a configured topic link. |
| No matches | The result had no matching native reviews, store answers or published guidance under the applied filters. |
| Form openings | The shopper opened **Ask a question** from that search result. Reopening it counts once. This does not represent a posted question, a unique shopper or a sale. |

A typed phrase that exactly matches a configured phrase, ignoring case, contributes to that topic. Other phrases share **Other searches**. The measurement table stores neither the typed phrase nor a digest of an unconfigured phrase. The separate [review index](Index.md) can briefly cache a fingerprint of the complete request for search performance. Renaming a topic label preserves its history. When a configured phrase disappears, a qualifying group is shown as **Retired topic** until expiry. Separate retired groups can have the same display label.

## Collection boundaries

The standard JavaScript storefront records displayed results through an asynchronous same-origin POST. It sends a signed, single-result receipt and event type, with cookies and referrer omitted. The signed receipt expires in 30 minutes and is restricted to one store. An atomic upsert keeps retries and out-of-order events from duplicating an observation. Direct APIs, navigation without JavaScript, private draft checks, failed responses, aborted requests, Global Privacy Control and Do Not Track opt-outs do not contribute. Counts can be lower than actual activity due to blocked requests or connectivity.

The table contains a random receipt digest, UTC day, store, product, a key for a configured phrase or a shared other category, and three flags. There is no customer, email, session, browser or IP field. The ordinary search route still receives the shopper's search phrase. Configure access logs and upstream analytics separately. Anonymous counts can include automated traffic. Do not treat them as unique people.

Disabling the setting stops new writes immediately after configuration refresh. Existing rows remain visible until expiry. Magento cron removes expired rows hourly in bounded batches, including for disabled stores. The report excludes expired records even if cron falls behind. Monitor cron health. For immediate removal, back up first and have the database owner delete only the affected store's rows from the prefixed `kramkit_review_search` table.
