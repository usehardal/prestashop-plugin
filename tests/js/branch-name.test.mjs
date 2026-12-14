import assert from "node:assert/strict";
import { branchProblem } from "../../scripts/check-branch.mjs";

let failed = 0;

function check(condition, name) {
  if (condition) {
    console.log("PASS " + name);
    return;
  }
  failed += 1;
  console.log("FAIL " + name);
}

check(branchProblem("") === null, "no branch, outside a pull request, passes");
check(branchProblem("feature/dev-5084") === null, "feature and one issue id passes");
check(branchProblem("bug/dev-12") === null, "bug and one issue id passes");
check(
  branchProblem("dependabot/npm_and_yarn/left-pad-1.0.0", "dependabot[bot]") === null,
  "a Dependabot pull request passes",
);
check(
  branchProblem("dependabot/npm_and_yarn/left-pad-1.0.0", "someone") !== null,
  "a person cannot use a dependabot branch name",
);
check(branchProblem("feature/dev-5084-prestashop-module") !== null, "extra words after the issue id fail");
check(branchProblem("feature/DEV-5084") !== null, "an uppercase issue id fails");
check(branchProblem("cursor/hardal-prestashop-module") !== null, "a branch without the issue prefix fails");
check(branchProblem("main") !== null, "main is not a work branch");

assert.match(branchProblem("feature/dev-5084-extra"), /feature\/dev-1234 or bug\/dev-1234/);

if (failed) process.exit(1);
console.log("\nbranch name checks passed");
