### Describe your changes
...

### [Hosting checks](https://github.com/wp-slimstat/wp-slimstat/blob/development/tests/hosting/README.md#before-every-release)

- Which requests, option writes, queries or scheduled jobs change? Include the regression test that failed before the fix, or explain why this is unrelated.
- Link the hosting CI run. For tracking inserts, migrations and report SQL, include the paired answer and counter comparison.
- For releases, record the previous tag, candidate SHA, evidence artifact and connected Jetpack activation and update checks. Flag outstanding checks explicitly.

### Submission Review Guidelines:

- I have performed a self-review of my code
- If it is a core feature, I have added thorough tests.
- Will this be part of a product update? If yes, please write one phrase about this update.
- I have reviewed my code for [security best practices](https://developer.wordpress.org/apis/security/).
- Following the above guidelines will result in quick merges and clear and detailed feedback when appropriate.
- My code follows the style guidelines of this project
- I have updated the change-log in `CHANGELOG.md`.

### Type of change

-   [ ] Fix - Fixes an existing bug
-   [ ] Add - Adds functionality
-   [ ] Update - Update existing functionality
-   [ ] Dev - Development related task
-   [ ] Tweak - A minor adjustment to the codebase
-   [ ] Performance - Address performance issues
-   [ ] Enhancement - Improvement to existing functionality
