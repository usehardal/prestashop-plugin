#!/usr/bin/env node
// A pull request branch is named after one Linear issue: feature/dev-1234 or
// bug/dev-1234. Dependabot may use its own branch name. Outside a pull request
// there is no head branch, and the check passes.

const isWorkBranch = (branch, author) =>
  /^(feature|bug)\/dev-\d+$/.test(branch) ||
  (branch.startsWith("dependabot/") && author === "dependabot[bot]");

export function branchProblem(branch, author = "") {
  if (!branch) return null;
  if (isWorkBranch(branch, author)) return null;
  return `Branch ${branch} should be named after its Linear issue: feature/dev-1234 or bug/dev-1234.`;
}

const problem = branchProblem(process.env.GITHUB_HEAD_REF || "", process.env.GITHUB_ACTOR || "");
if (problem) {
  console.log(`::error title=Branch name::${problem}`);
  process.exit(1);
}
