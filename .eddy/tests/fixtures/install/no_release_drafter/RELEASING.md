@@ -8,7 +8,6 @@
 
 | Workflow | File | Runs on | Does |
 |---|---|---|---|
-| `Draft release notes` | `draft-release-notes.yml` | Every push to a branch in its `push` filter, which must include the default branch | Keeps a draft release with notes for the merged pull requests |
 | `Test` | `test.yml` | The pushed tag | Lints and tests the tagged commit |
 | `Deploy` | `deploy.yml` | `Test` passing on the tag | Checks that the tag is a version on the default branch, then pushes the tag to the `DEPLOY_REMOTE` repository, such as Drupal.org |
 
@@ -32,7 +31,7 @@
    ```
 
 2. On the **Actions** tab, confirm that the `Test` and `Deploy` runs for the tag pass. The `Deploy to Remote` step shows "Tag pushed to" after the tag reaches the destination.
-3. On the **Releases** page, click **Edit** on the draft release. Select the tag you pushed, set the title to the version and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
+3. On the **Releases** page, click **Draft a new release**. Select the tag you pushed, set the title to the version, click **Generate release notes** and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
 4. Click **Publish release**.
 5. On Drupal.org, open the project's page and add a release for the tag.
 6. If `README.md` changed since the last release, ask Claude Code to "update the Drupal.org project page". Then replace the description of the project page with the content of `.logs/project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/deployment#update-the-drupalorg-project-page) shows.
