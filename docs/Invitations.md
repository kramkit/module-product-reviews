# Product review invitations

In Magento Admin, open Stores → Configuration → KramKit → Product Reviews & Q&A → Review Invitations and Answer Notifications. Configure each sending store view. Delivery defaults to **Off**, the invitation audience defaults to **Nobody**, and answer notifications default to disabled.

Choose **Local Test Sink** on an isolated installation to render store-scoped Magento email templates into `var/kramkit-review-mail`. The sink includes synthetic recipient addresses, the rendered subject and HTML, and live invitation codes for that test installation. Keep it on private test storage. Select **Magento Email** only after checking the sender identity, store URLs, locale, templates, consent, audience and fulfillment policy. The scheduler runs in Magento's default cron group every minute.

## Fulfillment and consent

Invite opted-in guest buyers, registered buyers, or both. Consent is recorded for a specific email channel and store view. The CLI records a reference to the merchant's consent record. Use the date, form and policy version from your consent system. Record renewed consent before clearing an opt-out. The marketing opt-out covers invitations across the installation. A global suppression covers invitations and question answer notifications.

By default, the scheduler waits until all eligible physical simple and configurable order lines have native shipment evidence. A configurable purchase is reviewed on the order's parent product. Fully cancelled or refunded lines are excluded. A partially refunded line requires shipment evidence that still establishes the retained quantity. Bundle, virtual, downloadable and custom product types are excluded. Magento reviews must be active, the original storefront product must still be visible on the order website, and the order must remain processing or complete. Registered orders also require a current account with the original contact address. A form offers up to 25 eligible order lines.

Use **Confirmed Delivery** only when your carrier or fulfillment team records delivery for the complete order. A confirmation must be at or after the last relevant shipment. The scheduler waits for the configured delay on the last eligible order line. Product-type delay overrides use pairs like `simple=7,configurable=21`. Quiet periods use the store's timezone, including daylight-saving changes. Use equal start and end values to disable the period. The cap counts invitation handoffs to that address across stores. Keep cap settings aligned across store views where the same policy applies.

An invitation covers eligible items in one order and campaign. Replayed cron runs retain the existing job. A campaign key change can invite an order again, subject to the cap and consent. The order scanner visits recent orders in bounded batches. The preview shows the current decision, item reasons, earliest contact time in UTC, and any existing job for the order and campaign. A queued job rechecks eligibility before transport. The history records queueing, rechecks that defer or skip delivery, transport status, revocation and redemption.

## Review and notification experience

The guest link contains a cryptographically random code that the storefront exchanges through POST. The code can be pasted from the message if automatic opening is unavailable. Issued codes expire after the configured number of days. A registered buyer signs in to the account that placed the order. A shopper can select eligible order lines and submit reviews in one operation. All submitted reviews and active-store rating votes are saved in native Magento moderation, with the invitation's order item stored as proof. A single successful submission uses the invitation. Refunds, cancellations and storefront availability are checked again at submission.

Optional incentive terms appear in the email and review form and are recorded with each resulting review. The same configured terms apply to all ratings. Fulfill the published incentive terms equally for every rating.

Question notifications require a registered question author's specific opt-in and an enabled store notification setting. The scheduler rechecks the published question revision, account address and global suppression. Private question and answer text stays within the signed-in account history. Invitation consent and marketing opt-outs apply only to invitations.

## Operator commands

Pass Magento order entity IDs to order commands. The preview returns the scheduled mail job ID when one exists.

```bash
bin/magento kramkit:reviews:collection preview 42
bin/magento kramkit:reviews:collection confirm-delivery 42 --at='2026-12-29 12:00:00'
bin/magento kramkit:reviews:collection consent buyer@example.invalid --store=default --evidence=consent-record-42
bin/magento kramkit:reviews:collection withdraw buyer@example.invalid --store=default
bin/magento kramkit:reviews:collection unsubscribe buyer@example.invalid
bin/magento kramkit:reviews:collection resubscribe buyer@example.invalid
bin/magento kramkit:reviews:collection suppress buyer@example.invalid
bin/magento kramkit:reviews:collection unsuppress buyer@example.invalid
bin/magento kramkit:reviews:collection run
bin/magento kramkit:reviews:collection history 123
bin/magento kramkit:reviews:collection revoke 123
bin/magento kramkit:reviews:collection retry 123
bin/magento kramkit:reviews:collection export --contact-stdin
bin/magento kramkit:reviews:collection erase --contact-stdin --confirm-erasure
```

Use `--contact-stdin` with any email command to supply the address privately through standard input. Protect export output because it includes review text and consent records.

Failures during message preparation are retried automatically. A transport error or interrupted handoff is recorded as uncertain because the provider may already have accepted it. Check SMTP or provider records. Once you have verified that it did not deliver the message, use `retry <job ID> --confirm-undelivered` to authorize another attempt and replace the previous invitation code.

The scheduler removes terminal history and its sink records after the configured retention period, extended where needed for the contact cap, scanning window and still-valid link. Consent and opt-out records persist until changed through the privacy workflow. The module stores keyed contact digests and obtains email addresses from Magento orders and customer accounts. Keep the original Magento encryption key in the deployed key history to preserve contact controls when rotating keys.

Export includes collection preferences, recorded consent, delivery decisions and native invitation reviews linked to the contact. Confirmed erasure removes that contact's review invitation consents, mail jobs, sink messages and native invitation reviews. A keyed suppression remains to prevent further contact. Use the merchant's Magento privacy process for sales orders, customer records, native reviews submitted through other entry points, and question content.
