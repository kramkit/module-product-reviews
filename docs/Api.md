# Product discussion APIs

The public read endpoints use the current store view, catalog visibility, review approval and product or variant sharing rules. The output includes separate answer and review pages, rating counts, media and product experience facets, and public knowledge entries. Use the returned media URLs to display approved files. Media access is checked again when the shopper opens the file.

## Topic counts

Use the current store's [topic configuration](Topics.md). Fetch counts on demand, separately from the discussion. Use `GET /rest/default/V1/kramkit/product-reviews/24/topics` or the query below with the `Store` header. Both support an optional `variant` product ID. Set `product_id` to the visible parent when selecting an approved child.

```graphql
query DiscussionTopics {
  kramkitProductTopics(product_id: "24") {
    label
    term
    reviews
    answers
  }
}
```

The result is a list in configuration order. Each entry has a display label, a plain text search phrase and two integer counts. Hide the selector when the list is empty. To apply a topic, pass its `term` and the same product and variant to the discussion endpoint with fresh pagination and default review filters. Preserve store scope and avoid caching topic counts across visibility changes. The storefront's draft check requires a Magento session and form key. It is separate from the public topic APIs.

## REST

Send GET to `/rest/{storeCode}/V1/kramkit/product-reviews/{productId}`. The optional query parameters are `term`, `stars`, `questions_page`, `reviews_page`, `variant`, `sort`, `media` and `prompt`. Star zero selects every rating. Sort values are `newest`, `helpful` and `featured`. Media values are `1`, `photo` and `video`. Prompt values are `fit`, `size`, `durability`, `compatibility` and `ownership`.

```http
GET /rest/default/V1/kramkit/product-reviews/24?term=laptop&stars=4&media=photo HTTP/1.1
Accept: application/json
```

Send POST to `/rest/{storeCode}/V1/kramkit/product-reviews/{productId}/participation`. The response is a JSON string receipt.

```json
{
  "action": "ask",
  "question": "Will the sleeve fit a 14-inch laptop?",
  "is_private": false,
  "notify": true
}
```

## GraphQL

Send requests to `/graphql` and set Magento's `Store` request header to the intended store view code. Use IDs for the product, variant and contribution identifiers.

```graphql
query LaptopReviews($product: ID!) {
  kramkitProductDiscussion(
    product_id: $product
    filters: {term: "laptop", stars: 4, media: "photo"}
  ) {
    answers {
      total
      items { question_id question answer }
    }
    reviews {
      total
      distribution { stars count }
      facets { media { value count } prompt { value count } }
      items {
        review_id
        title
        detail
        verified
        media { media_id kind caption url captions_url transcript }
      }
    }
  }
}
```

```graphql
mutation ReportReview($product: ID!, $review: ID!) {
  kramkitParticipate(
    product_id: $product
    input: {action: REPORT, review_id: $review, category: PRIVACY}
  ) {
    receipt
  }
}
```

## Participation and authentication

Use `Authorization: Bearer <customer-token>` for authenticated API clients. A same-origin browser using Magento customer cookies must send its current form key in the `X-Form-Key` header. Guest questions follow the store's guest-question switch. A guest browser with cookies must also provide a form key. Product and store scope come from the request, and customer identity comes from Magento's authorization context.

| REST action | GraphQL action | Input |
| --- | --- | --- |
| `ask` | `ASK` | `question`, optional `is_private` and `notify` |
| `helpful`, `unhelpful` | `HELPFUL`, `UNHELPFUL` | `review_id` |
| `report` | `REPORT` | `review_id`, `category` |
| `appeal` | `APPEAL` | `report_id`, `text` |
| `contribute` | `CONTRIBUTE` | `question_id`, `text`, `disclosure` |
| `escalate` | `ESCALATE` | `contribution_id` |

REST report categories are `spam`, `abuse`, `privacy` and `unrelated`. Use the uppercase enum values in GraphQL. Submissions follow the same ownership, moderation and rate limits as the storefront. A question receipt confirms intake for moderation. Use Magento's native review forms or APIs for native review submission. Photo and video submissions use the contribution page linked from the storefront discussion.
