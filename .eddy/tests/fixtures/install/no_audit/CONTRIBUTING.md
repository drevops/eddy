@@ -264,5 +264,3 @@
 | `tags` ruleset | Only the maintain and admin roles create, move or delete a tag |
 
 Each workflow grants its jobs the access they need, so the read-only token breaks none of them. Reporters use private vulnerability reporting, as [SECURITY.md](SECURITY.md) describes.
-
-The `Audit` workflow, `audit.yml`, uploads OpenSSF Scorecard, CodeQL and Semgrep results to the **Security** tab. On a private repository, the uploads need GitHub Advanced Security.
