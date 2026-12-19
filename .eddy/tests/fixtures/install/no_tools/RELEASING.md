@@ -8,7 +8,6 @@
 
 | Workflow | File | Runs on | Does |
 |---|---|---|---|
-| `Draft release notes` | `draft-release-notes.yml` | Every push to the default branch, which its `push` filter must include | Keeps a draft release with notes for the merged pull requests |
 | `Test` | `test.yml` | The pushed tag | Lints and tests the tagged commit |
 | `Deploy` | `deploy.yml` | `Test` passing on the tag | Waits for a reviewer of the `release` environment to approve it, and reads the deploy secrets from that environment. Then checks that the tag is a version on the default branch or a major branch and pushes the tag to the `DEPLOY_REMOTE` repository, such as Drupal.org |
 
@@ -34,9 +33,7 @@
 
 2. On the **Actions** tab, confirm that the `Test` run for the tag passes. When its `Deploy` run shows **Waiting**, open it, click **Review deployments**, select `release` and click **Approve and deploy**. The run waits only when the `release` environment has required reviewers, which a private repository gets only on a GitHub plan that offers them.
 3. Confirm that the `Deploy` run passes. The `Deploy to Remote` step shows "Tag pushed to" after the tag reaches the destination.
-4. On the **Releases** page, click **Edit** on the draft release. Select the tag you pushed, set the title to the version and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
-
-   The draft holds the changes of the default branch, so keep it for that branch. For a release from another major branch, click **Draft a new release** instead. Select the tag, set the title, click **Generate release notes** and edit the notes. Then publish the release in step 5 without clicking **Save draft**. On each push to the default branch, Release Drafter updates the newest draft and replaces its tag, title and notes.
+4. On the **Releases** page, click **Draft a new release**. Select the tag you pushed, set the title to the version, click **Generate release notes** and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
 5. Click **Publish release**.
 6. On Drupal.org, open the project's page and add a release for the tag.
 7. If `README.md` changed since the last release, check out the tag and ask Claude Code to "update the Drupal.org project page", so the page copies the README of the release. A README fix that the skill makes goes into the next release. Then replace the description of the project page with the content of `.artifacts/drupalorg-project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/installation#update-the-drupalorg-project-page) shows.
