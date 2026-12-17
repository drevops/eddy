@@ -36,7 +36,6 @@
 4. On the **Releases** page, click **Edit** on the draft release. Select the tag you pushed, set the title to the version and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
 5. Click **Publish release**.
 6. On Drupal.org, open the project's page and add a release for the tag.
-7. If `README.md` changed since the last release, ask Claude Code to "update the Drupal.org project page". Then replace the description of the project page with the content of `.artifacts/drupalorg-project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/deployment#update-the-drupalorg-project-page) shows.
 
 Push 1 version tag at a time, and push the tag before you publish the release. Publishing a release whose tag doesn't exist yet creates the tag from the default branch's tip, which `Test` never ran on.
 
