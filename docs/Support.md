# Routing questions and measuring first replies

## Set up the queue

In **Stores → Configuration → KramKit → Product Reviews & Q&A → Product Page**, select a store view. Configure its [support calendar and response target](SupportCalendar.md). Leave the calendar blank for continuous coverage. Leave **Support Teams** blank to handle questions without teams.

Enter one line per team. The four fields are a permanent code, a display name, Magento Admin role IDs and product SKU prefixes.

```text
fit | Fit advice | 4,7 | TRAIL-,BOOT-
large | Large equipment | 7 | TRAIL-L
care | Customer service | * | *
returns | Returns | 9 |
```

- A new question about `TRAIL-L` goes to Large equipment. A question about `TRAIL-S` goes to Fit advice. The longest literal prefix wins. Matching is case-sensitive. The single catch-all `*` receives other SKUs. With no match, questions remain in **No Team**.
- The last line accepts manual transfers only. A role wildcard includes all permitted moderators in that team's **My Teams** view. Use numeric role IDs from **System → Permissions → User Roles**. These IDs define a filter. Store restrictions and Magento permissions still determine access to every question, including private ones.
- Use up to 32 distinct codes and 16 KB of configuration. A code starts with a lowercase ASCII letter and can contain up to 32 lowercase letters, digits, hyphens and underscores. Reserve `all`, `mine` and `none` for filters. Labels can contain up to 80 characters. Keep each prefix unique and at most 64 characters. Use commas between prefixes.
- Keep codes stable across store views and renames. Removing a code leaves its existing records under **Retired team**. Transfer any open questions before removing a team. Reusing a code attributes earlier results to the new label. A changed rule affects new submissions only. An invalid list supplied through deployment configuration disables automatic routing for that store until corrected.

## Manage a handoff

Grant **Moderate Product Questions** for the queue. Grant **Transfer Product Questions Between Teams** as well for coordinators. Answer publication, privacy actions and reporting have their own permissions.

1. Open **Marketing → Product Questions**. Choose a store and team. The counters follow those filters, the SKU fragment and the audience.
2. Claim an open question and save a draft. When there is an owner, only the owner can edit that draft. The owner or a coordinator can release the claim. A second claim or a stale revision requires reloading the page.
3. For a transfer, save the draft first. Choose **Transfer to another team** and select the destination. The transfer releases the owner, preserves the saved draft and waiting time, and records the change. A transfer does not publish a reply.
4. Publish the answer or decline the question. To withdraw a reply, return the question to pending. A new wait then starts with no individual owner. Direct changes to a published answer keep the original first-answer time and the current closure time.

## Read the report

Grant **View Question Response Report**. Open **Marketing → Question Response Report**. Select one permitted store view and, optionally, an exact SKU and a public or private audience. The report contains aggregates without question bodies, drafts, names or customer IDs. Staff with queue access can open the matching team queue when the exact SKU filter is empty.

| Measure | Interpretation |
|---|---|
| Open, overdue, unassigned, reopened and oldest wait | Current backlog across all dates. Overdue uses the current store schedule from submission or the most recent reopening. The queue shows the due time in UTC. |
| First answers | Questions first answered by the store in the selected period, credited once to the team at that time. A private answer counts. Drafts, declines and community replies do not count. |
| Within target | First answers delivered within the target, divided by first answers with a known working-time measurement. A reply at the exact deadline meets the target. An unanswered question at that instant is due. |
| Average elapsed time | Time between submission and first store answer, including time outside support hours. |
| Average working time | Time between submission and first answer inside the calendar in effect at first publication. Only measured replies contribute. Totals weight each eligible question equally. |
| Answered and declined | Currently closed questions whose current cycle closed in the period, grouped by the team responsible for closure. Reopening removes the closure from this view. |

The period includes today through the current time and the preceding 6, 29 or 89 UTC dates. Editing the schedule affects open deadlines immediately. The working time, target and team stored on the first reply stay fixed. A question that changes teams after reopening can appear under different teams for first reply and closure. Erased questions are excluded.

Upgrades retain the earliest recorded publication time and the closure of the current cycle when available. Previous team ownership and historical working hours are unknown. Those replies contribute to elapsed time only. A malformed calendar override produces a warning and uses elapsed time for open deadlines. First answers during that fallback are excluded from the measured target denominator.
