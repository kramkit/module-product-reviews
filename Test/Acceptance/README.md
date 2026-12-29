# Product Reviews and Q&A acceptance

Run this CLI harness against a disposable Magento Open Source 2.4.9 installation in developer mode. Use an isolated database, **off** email transport, and synthetic accounts and product data. Keep the disposable installation disconnected from external integrations while running the checks.

Prepare the following fixtures before running the harness.

- Install and enable KramKit Product Reviews. Enable Product Reviews and Q&A and Magento native reviews in two active storefront store views.
- Choose one enabled, visible product available in both store views and note its Magento product entity ID.
- Create two synthetic customer accounts that can use the primary store. Note their customer entity IDs.
- Use an existing approved native review for the selected product that is visible in the primary store only among the two test stores. Give it a distinct title and choose a second customer who did not author the review. Note the native review ID.
- Use an active, dedicated Magento Admin test user with **Moderate Product Questions**, **Publish Answers and Moderate Reviews**, **Transfer Product Questions Between Teams**, **View Question Response Report**, and an allowed role in the primary store. Note its user ID. The harness authenticates through Magento using the test user's actual password.

Run the harness from the module directory. Replace the database, installation path and all IDs with fixture values. The options require explicit isolation confirmation and verify the actual connected database before writes.

```bash
php Test/Acceptance/run.php \
  --confirm-isolated \
  --root=/path/to/disposable-magento \
  --database=isolated_reviews_test \
  --store=1 --other-store=2 --product=1 \
  --customer=1 --other-customer=2 --review=1 --admin=1 \
  < /path/to/protected-test-admin-password
```

Supply the password as a single line on standard input. Use a protected source owned by the operator and keep credentials out of the command line, repository and logs.

The harness uses Magento's native review resource and the module's storefront and moderation services. It checks approved and pending review visibility, literal search with the score index and live query, transaction isolation for cached pages, derived scores and protected dependencies during migration checks, withdrawal after an index build, publication and withdrawal, stale revisions, question assignment and drafts, store and customer isolation, Magento ACL and store-role restrictions, and one effective helpfulness vote per customer. It also checks that no email was queued. Topic checks use temporary configuration and a duplicate native detail row. They verify literal counts and pagination. The harness follows one assigned question through the personal queue and checks public discovery before publication, after publication, after withdrawal and after a private reply.

The 17 checks cover team routing, transfer, first-answer timing, reopening and the response report alongside the existing review workflows. The harness also rebuilds the score index with overlapping literal topics and duplicate details. It exercises disabled measurement, the minimum report volume, replayed and out-of-order notifications, store access and expiry of permission to record a previously issued receipt. A second question reuses the first answer. The suggestion sample must include only its original and exclude private and withdrawn material. No topic configuration changes are saved.

Database writes, including the test Admin login record, run inside transactions that roll back. The final checks verify that the synthetic questions and native review disappeared and that the prior vote state was restored. The CLI Admin session is closed. Magento may advance auto-increment counters or invalidate fixture cache entries during the run.
