---
name: verify-ledger
description: "Check that every sister's balance is still correct to the cent after a change. Use when a change touches how weeks, shares, payments or sisters are added, edited or deleted, how the share is split, Sister::outstandingTotal(), the balance in the share email or SMS, the export/import commands, or the grocery_weeks / grocery_shares / payments / sisters schema."
---

# Verify the ledger

## The promise

**Property:** after any sequence of adding or deleting sisters, adding or editing weeks, and recording or deleting payments, every sister's balance equals, to the cent, `floor(total / 3)` whole dollars for each week she was on the list when it was added (at the week's current total), minus everything she has paid. An export followed by an import keeps every balance.

**Harm if broken:** a sister is told to send the wrong amount, by the dashboard, the email or the text, or a restore from backup silently changes what people owe.

## How it is checked

PHP has no verifier that runs on this code, so the check generates inputs and runs them through the real code. `tests/Feature/LedgerPropertyTest.php` drives the real Livewire `dashboard` component through random 25-step sequences of actions. It keeps its own ledger in integer cents, with no floats and no SQL, and after every step it checks:

- `Sister::outstandingTotal()` for every sister (the same number the dashboard cards and the email show)
- the balance quoted in each SMS sent by `addWeek`
- `grocery_weeks.share_amount`, and that each week's `grocery_shares` rows charge exactly the expected sisters at that amount

At the end of each run it exports with `app:export-data`, empties the four tables, imports with `app:import-data`, and checks everything again.

Week totals are weighted toward the edges of `floor(total / 3)`: under $3, a multiple of $3 minus one cent, exactly a multiple, plus one cent, and close to the `decimal(10,2)` maximum.

## Run it

```
php artisan test --compact tests/Feature/LedgerPropertyTest.php
```

That runs 30 seeds in about 7 seconds. Other ways to run it:

- `LEDGER_SEED=17 php artisan test --compact tests/Feature/LedgerPropertyTest.php` replays one failing seed.
- `LEDGER_RUNS=300 php artisan test --compact tests/Feature/LedgerPropertyTest.php` runs a deeper search. Do this before merging a change to the money logic.

## Does your change touch it?

Run the check if your diff touches any file in the coverage table, a migration for those four tables, or the SMS or email balance wording.

| Code | What the check covers |
| --- | --- |
| `resources/views/components/⚡dashboard.blade.php` | `addWeek`, `updateWeek`, `recordPayment`, `deletePayment`, `saveSister` (create), `deleteSister`, the SMS balance text |
| `app/Models/Sister.php` | `outstandingTotal()` |
| `app/Console/Commands/ExportData.php` | JSON export of the four tables |
| `app/Console/Commands/ImportData.php` | JSON import into empty tables |
| `database/migrations/*grocery_shares*`, `*payments*` | `cascadeOnDelete` from sister and week |

**Last confirmed in sync at commit `1c8c22c`.** To see whether covered code changed since then, run `git diff 1c8c22c -- 'resources/views/components/⚡dashboard.blade.php' app/Models/Sister.php app/Console/Commands database/migrations`. Move this commit forward only after you have read the changed code and confirmed that the oracle and the actions in the test still describe it.

## Reading a failure

A failure prints the seed, the step, and the list of actions that led to it, such as `add sister 1`, `add week of 300.01 with 2 sisters`, or `edit week 3 to 12.00`. Replay it with `LEDGER_SEED`.

Next, decide whether the app is wrong or the oracle is wrong:

- **Real bug:** the app did something a sister would call wrong. She was charged for a week she wasn't on, an edit left old share amounts, a payment vanished after an import, or a text quoted a different balance than the dashboard. Report it in those words, with the steps. Do not change the test to make it pass.
- **Modeling error:** the app changed on purpose, and the oracle still encodes the old rule. One example is splitting by the number of sisters instead of a fixed 3. Another is charging sisters who are added later for earlier weeks. Confirm with the user that the new rule is intended, then update the oracle (`expectedBalanceCents`, `addWeek`, `deleteSister` in the test) and the property sentence above together.
- **Harness error:** the test called a component method or property that was renamed. Fix the call and keep the check unchanged.

## Changing the verification

When you add a new action that moves money (for example, editing a payment or adding a sister to an existing week), add it to `takeRandomAction` and to the oracle. Then break the new code on purpose and confirm that the check fails before you trust it. Breaks known to be caught: removing the `$week->shares()->update(...)` line in `updateWeek`, swapping `floor` for `round` in `addWeek`, and skipping the `payments` table in `ImportData`.

## Not covered

- Inputs are bounded: 25 steps per run, 30 seeds by default. A pass is strong evidence, not a proof for every sequence.
- Amounts are generated with at most 2 decimals. Validation accepts more, such as a payment of `10.005`. SQLite stores that as-is, so the balance and the payment list could disagree by a cent.
- `updateWeek` saves the week and then its shares without a transaction. A crash between the two writes is not exercised. Shares are what balances use, so only the "each: $X" label could go stale.
- Editing a sister, the CSV export, the email body rendering (it calls the same `outstandingTotal()`), and concurrent requests from two browsers.
- Tests run on SQLite, as production does. A MySQL deploy would round decimals differently on insert.
