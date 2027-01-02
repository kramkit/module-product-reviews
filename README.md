# KramKit Product Reviews & Q&A

> [Guided demo](https://kramkit.com/extensions/product-reviews/#demo) · [Screenshots](https://kramkit.com/extensions/product-reviews/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/product-reviews/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=product-reviews)

**1.3.1 · Stable release · Magento Open Source**

Search product questions, approved Magento reviews and merchant guidance on a product page. Buyers can narrow the evidence to a variant, rating, photo, video or product experience. Compare two eligible variants on the same topic. Route questions by SKU, account for working hours and compare first replies with current team workloads. A store team can find search gaps and approve locally suggested topics. Support staff can reuse store answers, handle reports and keep private conversations in customer accounts.

Magento owns native reviews, product ratings and their moderation. Existing catalog reviews remain in place. The module uses Magento's own translations, store scopes and identity system. External exchange, review mail, media, score indexing, highlights and purchased option labels require configuration.

## Release verification

Release checks used a fresh Magento Open Source 2.4.8-p5 installation with Adobe patches, `magento/magento-jwt-framework` 2.0.3, PHP 8.4, MySQL 8.4, OpenSearch 3.10.1 and Composer 2.11.4. The checks used Magento Admin and Luma on an isolated store with seven KramKit modules. The isolated acceptance run passed 17 checks.

Composer blocked dependency resolution on a clean Magento Open Source 2.4.9 installation under its security policy for `predis/predis`. Composer security enforcement stayed enabled.

## Review settings with AI Assistant

The Assistant is optional. To test this integration on staging, install the matching packages together from the Magento root. Follow the upgrade and cache steps below. Grant only the required Assistant and native configuration permissions. You can review settings locally without an AI account.

```sh
composer require kramkit/module-product-reviews:1.3.1 kramkit/module-ai-assistant:^0.1.3 kramkit/module-core:0.1.2 --with-dependencies
```

KramKit AI Assistant 0.1.3 can help you review **Show Review Highlights** at default, website or store-view scope. Highlights link shoppers to contrasting experiences on an unfiltered product discussion with at least five ratings.

On staging, choose a test scope in Magento configuration. In **Assistant → Settings**, select **Product Reviews & Q&A**, then preview and apply a highlight change. Compare an eligible product discussion with one below the rating threshold. Check the highlights and source links on the eligible discussion, undo the plan and verify the previous display.

## Install or upgrade

The Composer release verification profile uses Magento Open Source 2.4.8-p5 with PHP 8.4, `magento/magento-jwt-framework:2.0.3`, and the applicable Adobe Open Source security patches. Follow Adobe's [patch verification guidance](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-50927) and apply the [separate security hotfix](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146) for this platform. Keep Composer security checks enabled. Verify the dependency lock and exercise your catalog and theme on the intended stack. The read query uses a common table expression. Video support requires local FFmpeg and FFprobe. Review the [media limits](docs/Media.md) before enabling uploads.

The 1.3.0 qualification run used PHP 8.4.29. It passed clean Composer installation, schema verification, dependency injection compilation, reindexing, both en_US static deployments and all 17 shipped acceptance checks across two synthetic store views. The checks covered native reviews, moderation, public and private answers, access scope, reporting, withdrawal and cleanup.

Start on an isolated copy. Back up the database, application configuration, code, native ratings and media. Verify a restore. Pause the module's mail jobs while replacing files. From the Magento root, run `composer require kramkit/module-product-reviews:1.3.1` after configuring that platform. For an archive installation, extract it to `app/code/KramKit/ProductReviews`, with `registration.php` immediately under that directory. Keep one copy of the module. If an existing optimized Composer class map includes Magento's `generated/code` directory, rebuild the autoloader without class-map optimization before changing the module state or running setup. With default Composer settings, use `composer dump-autoload`. Otherwise adjust the build's optimization setting first. Check that the map no longer contains generated proxies. Magento can remove these files during either operation.

From the Magento root run the following as the filesystem owner.

~~~sh
bin/magento module:enable KramKit_ProductReviews
bin/magento setup:upgrade
bin/magento setup:db:status
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html full_page
~~~

In production builds, enable Composer's optimized autoloader after code generation. Run `composer dump-autoload --optimize` from the Magento root if the build does not already do so. Refresh the PHP workers through the store's normal deployment process, especially when timestamp validation is off.

For products with thousands of reviews, enable and rebuild the [review score index](docs/Index.md). Check both indexed response times and live performance during invalidation. The index remains optional and the live path reads current Magento votes.

Upgrading from 1.2.0 adds question routing, waiting times, first-reply measurements and three indexes to the module's question table. Setup records team codes in the moderation log and reads previous decisions in batches of 2,000 questions. Rehearse the upgrade with a backup and allow time and disk space for the index builds. Existing stores keep continuous coverage and ungrouped questions by default. Review the [team and reporting permissions](docs/Support.md), configure working hours per store and redeploy frontend and Admin static assets. Existing approved topics are available for comparison.

Upgrading from 1.1.0 adds a store-scoped table for optional anonymous search measurements and two fields on the module's score tables. Setup also builds a composite index on Magento's `review` table for product, entity type, approval status and creation time, even if the optional score index is off. Check existing indexes and allow disk space and maintenance time for both tables. Rehearse the change on a catalog of production size. If the score index is enabled, run the [rebuild](docs/Index.md) for each enabled store after setup. Existing builds use live text for topics until rebuilt. The measurement setting starts off. Grant the two new permissions only to the staff who need them.

For installations coming from 1.0.0 or 1.1.0, review [topic links and moderation views](docs/Topics.md) per store view. Use a clean static asset build for each active theme, including Admin. Check that both the discussion script and stylesheet match the new build, refresh static signing and clear Magento and external page caches. Topic browsing stays hidden when the topic list is blank.

Upgrading from 1.0.0-rc.1 adds indexes to the media and experience response tables. Allow time for the index builds on large stores. When using the optional [review score index](docs/Index.md), rebuild it after setup and check its status before reopening the store. The module still defaults to live Magento scores.

An upgrade from 0.1.0-alpha.1 adds tables and columns declaratively. Pre-existing public questions stay public and pending questions stay pending. Earlier questions have no linked account. Check the [change history](CHANGELOG.md) and reassign permissions before reopening the queue.

## First store view

1. Under **Stores → Configuration → KramKit → Product Reviews & Q&A**, select a test store. Enable **Product Reviews & Q&A**. Leave guest submissions off unless the store accepts them. Native review visibility still follows the catalog setting.
2. Grant **Moderate Product Questions** to reviewers. Publishers also need **Publish Answers and Moderate Reviews**. Grant **Redact and Erase Questions** separately. Restrict store access by listing permitted numeric role IDs on each store view that needs a restriction. Blank role lists accept any administrator with the relevant permission. Grant configuration access separately.
3. Open a product and select **Questions & Answers**. Search a word from a native review. Try a star filter. Filtering ratings leaves store answers visible. Helpful order uses two positive and two negative prior votes. Featured order is explicit. Newest is the default.
4. Submit a question, then open **Marketing → Product Questions**. Filter by SKU, assign it, save a draft and publish. Check the product again in a signed-out session. Withdraw the answer and check search and the product page.
5. Repeat with a private question. Only its author can read the reply under **My Questions and Reports**. Every status change is revision-checked. An agent must reload a stale case. A redaction replaces the question and removes its answers. Erasure removes the content and owner link while retaining a decision record.
6. In **Marketing → Review Moderation**, read the evidence reason, reply or feature the review and resolve reports. The shopper who reported a review can appeal a dismissal once. Resolve the report here and use Magento's review workflow to change review visibility. A report on a buyer contribution sends it for review. A moderator decides whether to withdraw it.

## What a verification label means

An account review needs the same customer, website and product ID, an order placed by the review date and fulfilled quantity after cancellations. An invitation binds the review to the redeemed order item and store. Physical items require shipment and virtual items require invoicing. Orders must be processing, complete or closed. Guest email matches, sibling products, unfulfilled items and records from the migration workflow cannot establish a purchase. Administrative review imports through other extensions require their own provenance review before linking customer IDs.

A refund leaves the historical purchase visible. Admin distinguishes a fully refunded purchase from a fulfilled purchase. The label makes no claim about current ownership or satisfaction. Purchase-related public fields exclude customer and order identifiers. With **Show Purchased Options**, a single confirmed configurable child can display its ordered attribute labels. Ambiguous histories omit the label. The option list excludes custom free-text fields. Merchants must review which attributes can be shared. Incentive disclosures are stored with invitation reviews and displayed alongside them.

**Show Review Highlights** describes the active store's rating sample. It abstains below five ratings. It links separately to the lowest and highest available bands, including minority criticism. The confidence label describes sample size. It makes no prediction about other buyers. The feature uses live rating counts and sends no text to a model.

## Variant scope

By default only the exact product is searched. Review the parent name, store, child SKUs and count using the first command. Use the returned fingerprint only for the exact set you approve. The last command revokes sharing.

~~~sh
bin/magento kramkit:reviews:family 24 1
bin/magento kramkit:reviews:family 24 1 "$REVIEWED_FINGERPRINT"
bin/magento kramkit:reviews:family 24 1 off
~~~

Approval lets the parent show eligible child reviews and public answers with their SKU. Children never inherit siblings. A changed roster or label requires a new preview. Check the storefront after product changes and purge any separate page caches. Guide entries follow their own explicit product approvals.

## Operating guides

- [Find searches without a match and review collection limits](docs/Insights.md)
- [Generate, review and approve topic suggestions](docs/Recommendations.md)
- [Compare two approved product variants by topic](docs/Comparison.md)
- [Route questions, hand off drafts and measure first answers](docs/Support.md)
- [Configure support hours and local closures](docs/SupportCalendar.md)
- [Shopper topics, answer suggestions and the moderation queue](docs/Topics.md)
- [Review invitations, consent, answer notices and retries](docs/Invitations.md)
- [Photos, video, shopper experience and withdrawal](docs/Media.md)
- [Versioned product guidance and translated editions](docs/Knowledge.md)
- [Import verification, rollback, data export and Google Product Ratings](docs/Migration.md)
- [REST and GraphQL examples](docs/Api.md)
- [Scoring, invalidation and rebuilding](docs/Index.md)
- [Opt-in provider exchanges](docs/Integrations.md)

Leave page rating markup under one existing theme or structured data owner. This extension adds no duplicate Product aggregate or QAPage markup. Use one active review feed publisher per catalog. The Google export creates a local file. The merchant must review identifier mapping, eligibility and account approval before distribution.

## Data and removal

Public forms accept plain text. Keep personal information out of public questions and encourage customers to use private questions where appropriate. Search phrases may appear in server logs. Customer-submitted content persists until withdrawal, erasure or a related entity deletion. Configure the collection retention window separately. Keep any files and reports containing personal data in protected storage. Cron and CLI require the same database, encryption key history and deployment configuration as the web application.

The following commands export customer-authored questions, buyer answers, reports, votes and contributions, then illustrate separate confirmed erasure. The export can contain base64 media and private question text. Protect standard output. Erasure also withdraws copies of the customer's published source answers. Execute the separate collection, migration and native Magento workflows for the same person where applicable. Use an authorized privacy operator and the verified customer ID.

~~~sh
umask 077
bin/magento kramkit:reviews:privacy 42 > "$PRIVATE_DIRECTORY/customer-42.json"
bin/magento kramkit:reviews:privacy 42 --erase=42
~~~

For a reversible stop, turn off collection, drain or revoke outstanding jobs, export records and disable the storefront feature. For a code rollback, restore the matching code, database and settings from a tested backup and reconcile any later native orders, ratings and deliveries. Disabling a declarative module and running setup can remove its tables and the additional review index. For permanent removal, verify exports and restore capability first, disable the module on a copy, run setup, rebuild deployment assets and compare native reviews, votes and summaries. Remove module code only after checking the result. Keep external delivery, suppression and deletion records in the merchant's privacy process.

## Qualification

Run the focused unit suite from an installation with Magento's development dependencies.

~~~sh
php vendor/bin/phpunit --no-configuration --bootstrap app/bootstrap.php app/code/KramKit/ProductReviews/Test/Unit
~~~

Run the [isolated acceptance harness](Test/Acceptance/README.md) with a disposable catalog and test accounts. Validate installation, store visibility, private account access, theme integration, caching, mail transport, media processing and recovery on the intended stack. Version 1.3.0 was qualified locally with synthetic fixtures. Confirm response times on the intended hardware before a production rollout. Restricted catalogs, custom approval extensions and third-party services require deployment-specific validation.
