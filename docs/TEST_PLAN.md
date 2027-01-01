# Test plan

Written so that somebody who does not know the plugin can repeat the tests. Case numbers never change; new cases get the next free number of their group. Tick your own copy, the boxes here stay empty.

| | |
|:--|:--|
| Tester | |
| Date | |
| Plugin version | |
| Moodle, PHP, database | |
| Browser and device | |

## Automatic tests

From the Moodle root:

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite local_examreview_testsuite
```

A single test: `vendor/bin/phpunit --filter test_mark_survives_regrade local/examreview/tests/proof_test.php`. From Moodle 5.1 on the plugin lies under `public/`. A pass is a line `OK` without skipped or risky tests.

## Cases

### Base

- [ ] **TP-01 Old page.** Open the settings of a review in two tabs, save in the first, then in the second. Expected: the second is refused and says that somebody has changed the review. Automatic: `base_test`.
- [ ] **TP-02 Changed record.** Change a row of `local_examreview_log` in the database. Expected: the check of the record names the first row that does not fit. Automatic: `base_test`.
- [ ] **TP-03 Regrade after a decision.** Change a mark through a decision, then run "Regrade all" in the quiz. Expected: the decided mark and the comment stay. Automatic: `proof_test`.
