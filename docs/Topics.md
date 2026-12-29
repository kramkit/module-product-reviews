# Discussion topics and the question inbox

## Use your shoppers' vocabulary

In **Stores → Configuration → KramKit → Product Reviews & Q&A**, select a store view and edit **Product Discussion Topics**. Enter up to eight lines. Use a phrase alone or a label followed by a vertical bar and the phrase. Both fields have a 100-character limit. Write each store's labels and phrases in that store's language. The entries appear on product pages, so keep internal notes out of this field.

```text
Laptop fit | laptop
Bottle storage | bottle
Adjustable straps | straps
Warranty
```

Save and refresh the configuration and product page caches. Open **Browse topics** on a product. The browser requests counts for all the phrases together. An empty setting hides the section. A topic with no results disappears when counts arrive. With scripts disabled or counts unavailable the links still work as ordinary searches.

A review counts once when its title or text contains the phrase and it is approved and visible in the store. Disabling native reviews removes that contribution. The answer count covers public, published store Q&A with matching questions or answers. Knowledge entries and community comments do not increase these counts. Counts apply to the current product or approved variant scope across all pages. They can overlap. For example, one review can mention both a laptop and a bottle.

Choosing a topic resets rating, media, experience, sort order and page numbers. A typed search keeps the current review filters and starts on page one. Use **Clear filters** to start over. The browser highlights literal matches in displayed text. Database collation may also find accent or case variants that the browser does not mark.

## Check a question before posting

Open **Ask a question**, type at least five characters, then choose **Check existing answers**. This sends the draft to the store in a form-key protected POST. The module does not save the draft, notify staff or create a question during this check. The check is unavailable for private questions. Editing the text, changing the search or selecting private mode clears the result. The separate send button remains available.

The check looks across published public questions and answers for the chosen product scope. It uses up to eight distinct words, ignores common English filler words, and gives more weight to a word found in the question. It shows up to three results. It does not infer synonyms. Short text and unmatched languages may produce no suggestions. Review application logging practices before enabling any request-body logging.

## Work through the inbox

In **Marketing → Product Questions**, choose a store view, team, SKU and audience. The four counts cover all pending questions matching that scope, across all pages the current role may access. **Overdue** follows the [support calendar](SupportCalendar.md) from submission or reopening. See [team routing and first answers](Support.md) for transfers and reporting. **Unassigned** has no owner. **Assigned to Me** uses the signed-in administrator. These views can overlap. Select a count to open its queue.

The oldest questions appear first by default. An assignment or draft leaves the question open. Publishing or rejecting removes it from the open counts. Return a published answer to pending to withdraw it. Staff suggestions consider up to 100 recent eligible answers per product and store on that page. Review each suggestion before reuse. Publication permissions, private handling and stale revision checks still apply.
