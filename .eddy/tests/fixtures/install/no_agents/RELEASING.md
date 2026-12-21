@@ -21,7 +21,6 @@
 - The maintain or admin role on the repository. The `tags` ruleset lets only those roles create a version tag.
 - The repository settings that [Configure the GitHub repository](https://eddy.drevops.com/installation#configure-the-github-repository) applies.
 - Deployment set up, as [Deployment secrets and variables](#deployment-secrets-and-variables) describes. Without the `DEPLOY_REMOTE` secret, the `Deploy` run skips the push.
-- A README that describes the release. If the extension changed since the last release, ask Claude Code to "update the README" and merge the result before you tag, so the project page in step 7 copies the README of the tag.
 
 ## Release a version
 
@@ -39,7 +38,6 @@
    The draft holds the changes of the default branch, so keep it for that branch. For a release from another major branch, click **Draft a new release** instead. Select the tag, set the title, click **Generate release notes** and edit the notes. Then publish the release in step 5 without clicking **Save draft**. On each push to the default branch, Release Drafter updates the newest draft and replaces its tag, title and notes.
 5. Click **Publish release**.
 6. On Drupal.org, open the project's page and add a release for the tag.
-7. If `README.md` changed since the last release, check out the tag and ask Claude Code to "update the Drupal.org project page", so the page copies the README of the release. A README fix that the skill makes goes into the next release. Then replace the description of the project page with the content of `.artifacts/drupalorg-project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/installation#update-the-drupalorg-project-page) shows.
 
 Push 1 version tag at a time, and push the tag before you publish the release. Publishing a release whose tag doesn't exist yet creates the tag from the default branch's tip, which `Test` never ran on.
 
