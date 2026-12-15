<?php

/**
 * @file
 * Answer the GitHub API requests of the installer in the install recording.
 *
 * 'update-assets.php' serves this router with the PHP built-in server and
 * points 'INSTALL_GITHUB_API_URL' at it, so the recording shows the GitHub
 * questions and their report without a token or a repository on GitHub. It
 * stands for 'your-org/your_extension', a repository that exists, holds
 * commits and has none of the settings yet.
 */

declare(strict_types=1);

$repository = 'repos/your-org/your_extension';

$responses = [
  'GET user' => [200, ['login' => 'your-org', 'id' => 1]],
  'GET ' . $repository => [
    200,
    [
      'private' => FALSE,
      'default_branch' => '1.x',
      'allow_merge_commit' => TRUE,
      'allow_squash_merge' => TRUE,
      'allow_rebase_merge' => TRUE,
      'squash_merge_commit_title' => 'COMMIT_OR_PR_TITLE',
      'squash_merge_commit_message' => 'COMMIT_MESSAGES',
      'allow_auto_merge' => FALSE,
      'allow_update_branch' => FALSE,
      'delete_branch_on_merge' => FALSE,
      'has_issues' => TRUE,
      'has_wiki' => TRUE,
      'has_projects' => TRUE,
      'has_discussions' => FALSE,
      'security_and_analysis' => ['secret_scanning' => ['status' => 'disabled'], 'secret_scanning_push_protection' => ['status' => 'disabled']],
    ],
  ],
  'GET ' . $repository . '/branches?per_page=1' => [200, [['name' => '1.x']]],
  'PATCH ' . $repository => [200, []],
  'GET ' . $repository . '/labels?per_page=100&page=1' => [200, [['name' => 'bug', 'color' => 'd73a4a', 'description' => "Something isn't working"]]],
  'POST ' . $repository . '/labels' => [201, []],
  'GET ' . $repository . '/vulnerability-alerts' => [404, ['message' => 'Vulnerability alerts are disabled.']],
  'PUT ' . $repository . '/vulnerability-alerts' => [204, NULL],
  'GET ' . $repository . '/private-vulnerability-reporting' => [200, ['enabled' => FALSE]],
  'PUT ' . $repository . '/private-vulnerability-reporting' => [204, NULL],
  'GET ' . $repository . '/actions/permissions/workflow' => [200, ['default_workflow_permissions' => 'write']],
  'PUT ' . $repository . '/actions/permissions/workflow' => [204, NULL],
  // The read after the write would need state, so the setting is already on.
  'GET ' . $repository . '/immutable-releases' => [200, ['enabled' => TRUE, 'enforced_by_owner' => FALSE]],
  'GET ' . $repository . '/environments/release' => [404, ['message' => 'Not Found']],
  'PUT ' . $repository . '/environments/release' => [200, []],
  'GET ' . $repository . '/environments/release/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => []]],
  'POST ' . $repository . '/environments/release/deployment-branch-policies' => [200, []],
  'GET ' . $repository . '/environments/canary' => [404, ['message' => 'Not Found']],
  'PUT ' . $repository . '/environments/canary' => [200, []],
  'GET ' . $repository . '/environments/canary/deployment-branch-policies?per_page=100&page=1' => [200, ['branch_policies' => []]],
  'POST ' . $repository . '/environments/canary/deployment-branch-policies' => [200, []],
  // The list after the writes would need state, so it holds both environments.
  'GET ' . $repository . '/environments?per_page=100&page=1' => [200, ['total_count' => 2, 'environments' => [['name' => 'release'], ['name' => 'canary']]]],
  'GET ' . $repository . '/actions/secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
  'GET ' . $repository . '/environments/release/secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
  'GET ' . $repository . '/environments/canary/secrets?per_page=100&page=1' => [200, ['total_count' => 0, 'secrets' => []]],
  'GET ' . $repository . '/rulesets?includes_parents=false&per_page=100&page=1' => [200, []],
  'POST ' . $repository . '/rulesets' => [201, []],
];

$key = $_SERVER['REQUEST_METHOD'] . ' ' . ltrim((string) $_SERVER['REQUEST_URI'], '/');
[$status, $body] = $responses[$key] ?? [404, ['message' => 'Not Found']];

http_response_code($status);
header('Content-Type: application/json');

if ($body !== NULL) {
  echo json_encode($body);
}
