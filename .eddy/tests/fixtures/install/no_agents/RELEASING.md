@@ -35,9 +35,6 @@
 3. On the **Releases** page, click **Edit** on the draft release. Select the tag you pushed, set the title to the version and edit the notes. For a tag with a suffix, select **Set as a pre-release**.
 4. Click **Publish release**.
 5. On Drupal.org, open the project's page and add a release for the tag.
-<!-- #;< DEV_AGENTS -->
-6. If `README.md` changed since the last release, ask Claude Code to "update the Drupal.org project page". Then replace the description of the project page with the content of `.logs/project-page.html`, as [Update the Drupal.org project page](https://eddy.drevops.com/deployment#update-the-drupalorg-project-page) shows.
-<!-- #;> DEV_AGENTS -->
 
 Push 1 version tag at a time, and push the tag before you publish the draft. Publishing a draft whose tag doesn't exist yet creates the tag from the default branch's tip, which `Test` never ran on.
 
