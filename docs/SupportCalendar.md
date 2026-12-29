# Product question support calendar

In Magento Admin, go to **Stores → Configuration → KramKit → Product Reviews & Q&A → Product Page**. Choose the scope to configure, then enter your **Support Calendar** and set **Alert After Hours**. Magento applies the effective calendar and timezone of the store view where the question was submitted.

For example, to open on weekdays with a lunch break and close on two dates, enter the following rules.

```text
Mon-Fri 09:00-12:00
Mon-Fri 13:00-17:00
2027-01-01
2027-12-24
```

- Use one rule per line. Enter one weekday or a Monday-to-Sunday range using `Mon`, `Tue`, `Wed`, `Thu`, `Fri`, `Sat` and `Sun`.
- Use 24-hour times in `HH:MM` format. Use `24:00` for a closing time at the end of the day. For an overnight shift, enter a rule for each side of midnight.
- Enter additional rules for split shifts. Intervals can meet at the same time. Each weekday's intervals must be free of overlaps.
- Enter a date in `YYYY-MM-DD` format to close the whole store-local day, including any regularly scheduled hours. Dates apply in the specified year. A calendar containing only dates stays open around the clock on all other days.
- Leave the calendar blank to count elapsed time around the clock, including weekends and holidays. An invalid value supplied outside the Admin save form falls back to elapsed hours.

With a calendar configured, the `overdue_hours` setting counts open hours from submission or the most recent reopening for pending work. The [first-reply report](Support.md) always measures from submission. For example, with a weekday schedule of 09:00–17:00 and a two-hour threshold, a question created Friday at 16:00 becomes overdue Monday at 10:00, assuming Monday is open. A question becomes overdue at the exact deadline, including at closing time. When clocks change, skipped local times contribute no open time and both occurrences of a repeated open time count.

The custom calendar accepts up to 512 rules and 16,384 bytes. The configured business-hours threshold is limited to 8,760 hours.
