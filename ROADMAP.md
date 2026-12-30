# Roadmap

**Now: v0.1**, then v0.2 below (v0.1 is the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Settings`, `ClosedDates`, `Calendar`, `Rules`, the screen with its settings form and "Check a date", the lab clock and the worked examples W1 to W12 (F1, F2, F8); §15 question 1 is settled with a spike. Milestone 2: `Checkout\Classic`, `Checkout\Blocks`, `Checkout\Validator` (F3, F5); §15 questions 1 and 2. Milestone 3: `Order\Recorder`, `Order\Display`, `Order\Editor` (F6, F7); question 3. Milestone 4: the status header, WP-CLI, diagnostics, `Flagger`, the multisite and uninstall suites (F7, F8, §14).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

## v0.2: time slots

**After v0.1 in order, but its issues do not wait for a release.** The scope is SPEC §7 "v0.2 scope" and §8b (F9, F10); the parity rows marked **v0.2**. Time slots only: a limit on orders per day or per slot is v0.3 (below).

**Build order for v0.2:** Milestone 5: `Slots`, the slot settings and form errors, "Check a date" and WP-CLI lines, W13 to W16 (F9). Milestone 6: the slot field in classic and block checkout and its server check; §15 questions 6 (F10). Milestone 7: `_perfdd_slot` saved and shown, the editor and its record, the header rows, uninstall and multisite suites, readme and changelog (F10, §14).

## v0.3: order limits

**`priority:3` banked work (factory#1218).** Decided by Mike on issue #142 (2026-12-30). The scope is SPEC §7 "v0.3 scope" and §8c (F11); the parity row "Limit on deliveries per day". Free. The planner files the build issues.

**Build order for v0.3:** Milestone 8: `Limits`, the limit settings and form errors. Milestone 9: the counts in `perfdd_counts`, the offered dates and windows, and the second check under the lock in `Checkout\Validator`. Milestone 10: the header rows, uninstall and multisite suites, readme and changelog.
